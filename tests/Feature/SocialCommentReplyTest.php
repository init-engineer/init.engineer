<?php

namespace Tests\Feature;

use App\Domains\Auth\Http\Middleware\TwoFactorAuthenticationStatus;
use App\Domains\Auth\Models\User;
use App\Domains\Social\Models\Cards;
use App\Domains\Social\Models\Comments;
use App\Domains\Social\Services\CommentsService;
use App\Domains\Social\Services\Moderation\ModerationGate;
use App\Domains\Social\Services\Moderation\SourceRules;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SocialCommentReplyTest extends TestCase
{
    private Cards $card;
    private string $url;

    public function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        $this->card = $this->newCard();
        $this->url = "/api/social/cards/{$this->card->id}/comments";
    }

    private function newCard(): Cards
    {
        return Cards::create([
            'model_type' => User::class, 'model_id' => 1, 'active' => true, 'content' => 'Example article',
        ]);
    }

    private function createRoot(): int
    {
        $created = $this->actingAs(User::factory()->user()->create(['created_at' => now()->subDays(8)]))
            ->postJson($this->url, ['comments' => 'First comment'])->assertCreated()
            ->assertJsonMissingPath('data.comment_id')->assertJsonMissingPath('data.user_id');

        return $this->getJson($this->url)->assertOk()
            ->assertJsonPath('data.0.id', $created->json('data.id'))
            ->assertJsonPath('data.0.can_reply', true)
            ->assertJsonMissingPath('data.0.comment_id')->assertJsonMissingPath('data.0.user_id')
            ->json('data.0.id');
    }

    public function test_list_id_can_be_used_to_reply_reload_and_report_without_exposing_internal_keys(): void
    {
        $parent = $this->createRoot();
        $this->actingAs(User::factory()->user()->create(['created_at' => now()->subDays(8)]));
        $body = ['comments' => 'A local reply', 'parent_id' => $parent];
        $headers = ['Idempotency-Key' => (string) Str::uuid()];
        $child = $this->postJson($this->url, $body, $headers)->assertCreated()->json('data.id');
        $this->postJson($this->url, $body, $headers)->assertOk()->assertJsonPath('replayed', true);
        $listed = $this->getJson($this->url)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $parent)->assertJsonCount(1, 'data.0.replys')
            ->assertJsonPath('data.0.replys.0.id', $child)->assertJsonPath('data.0.replys.0.content', 'A local reply')
            ->assertJsonMissingPath('data.0.replys.0.reply')->assertJsonMissingPath('data.0.replys.0.user_id')
            ->assertJsonMissingPath('data.0.replys.0.comment_id')->json('data.0.replys.0.id');
        $this->postJson($this->url, ['comments' => 'Not a root', 'parent_id' => $listed])->assertNotFound();
        $this->assertSame(2, $this->card->comments()->count());
        $this->actingAs(User::factory()->user()->create());
        foreach ([false, true] as $duplicate) {
            $this->postJson("$this->url/$listed/report", ['reason' => 'ad'])
                ->assertOk()->assertExactJson(['reported' => true, 'duplicate' => $duplicate]);
        }
    }

    public function test_imported_root_preserves_legacy_keys_and_local_authorship_without_conflicting_targets(): void
    {
        $member = User::factory()->user()->create(['created_at' => now()->subDays(8)]);
        $this->actingAs($member);
        // A numeric platform key is still a legacy string, never a local database id.
        $legacy = '9876543210123456789';
        $import = app(CommentsService::class)->registerComment([
            'card_id' => $this->card->id, 'platform_id' => null, 'user_id' => (string) $member->id,
            'comment_id' => $legacy, 'content' => 'Imported comment',
        ]);
        $parent = $this->getJson($this->url)->assertOk()->assertDontSee($legacy)->json('data.0.id');
        $headers = ['Idempotency-Key' => (string) Str::uuid()];
        $body = ['comments' => 'Same reply text'];
        $child = $this->postJson($this->url, $body + ['parent_id' => (string) $parent], $headers)
            ->assertCreated()->json('data.id');
        $this->postJson($this->url, $body + ['reply' => $legacy], $headers)
            ->assertOk()->assertJsonPath('replayed', true)->assertJsonPath('data.id', $child);
        $this->postJson($this->url, ['comments' => 'Legacy reply', 'reply' => $legacy])->assertCreated();
        $this->getJson($this->url)->assertJsonCount(2, 'data.0.replys')->assertDontSee($legacy);
        $this->assertNull(app(ModerationGate::class)->owner($import->fresh()));
        $this->assertSame($member->id, app(ModerationGate::class)->owner(Comments::findOrFail($child)));
        $this->postJson($this->url, $body + ['parent_id' => $parent, 'reply' => $legacy])->assertUnprocessable();
        $this->postJson($this->url, $body + ['parent_id' => $parent, 'reply' => 'other'])->assertUnprocessable();
        $this->postJson($this->url, $body + ['reply' => (string) $parent])->assertNotFound();
        $this->assertSame(3, $this->card->comments()->count());
    }

    public function test_duplicate_import_keys_cannot_attach_a_local_reply_to_multiple_roots(): void
    {
        foreach (['First platform', 'Second platform'] as $content) {
            app(CommentsService::class)->registerComment([
                'card_id' => $this->card->id, 'comment_id' => 'remote-42', 'content' => $content,
            ]);
        }
        $parent = $this->getJson($this->url)->assertOk()
            ->assertJsonPath('data.0.can_reply', false)->assertJsonPath('data.1.can_reply', false)
            ->json('data.0.id');
        $this->actingAs(User::factory()->user()->create(['created_at' => now()->subDays(8)]))
            ->postJson($this->url, ['comments' => 'Ambiguous reply', 'parent_id' => $parent])->assertNotFound();
        $this->assertSame(2, $this->card->comments()->count());
    }

    public function test_public_reply_still_goes_through_source_review_and_is_not_listed_while_held(): void
    {
        $parent = $this->createRoot();
        $rules = app(SourceRules::class);
        $rules->classify('contact', $rules->digest('contact', 'line:sample_offer'), 'malicious', 'ad', 1);
        config(['social_moderation.sources.contact' => 'enforce']);
        $this->postJson($this->url, ['comments' => 'LINE:sample_offer', 'parent_id' => $parent])
            ->assertAccepted()->assertJsonPath('status', 'held')->assertJsonMissingPath('data');
        $this->getJson($this->url)->assertJsonCount(1, 'data')->assertJsonCount(0, 'data.0.replys')
            ->assertDontSee('sample_offer');
        $this->assertSame(1, $this->card->comments()->whereNotNull('reply')->count());
    }

    public function test_invalid_wrong_card_and_unavailable_parents_never_create_top_level_comments(): void
    {
        $parent = $this->createRoot();
        $row = Comments::findOrFail($parent);
        $body = ['comments' => 'Rejected reply'];
        foreach ([0, -1, null, '', true, [], 'bad', 1.25] as $invalid) {
            $this->postJson($this->url, $body + ['parent_id' => $invalid])->assertUnprocessable();
        }
        $target = $body + ['parent_id' => $parent];
        $other = $this->newCard();
        $this->postJson("/api/social/cards/{$other->id}/comments", $target)->assertNotFound();
        $this->assertSame(0, $other->comments()->count());
        $this->postJson($this->url, $body + ['parent_id' => $parent + 1])->assertNotFound();
        $this->actingAs(User::factory()->user()->create(['email_verified_at' => null]))
            ->postJson($this->url, $target)->assertForbidden();
        $this->actingAs(User::factory()->user()->create(['created_at' => now()->subDays(8)]));
        $this->card->update(['blockade' => true]);
        $this->postJson($this->url, $target)->assertNotFound();
        $this->card->update(['blockade' => false]);
        foreach ([['active' => false], ['blockade' => true], ['comment_id' => null], ['comment_id' => '']] as $change) {
            $old = $row->only(array_keys($change));
            $row->update($change);
            $this->postJson($this->url, $target)->assertNotFound();
            $row->update($old);
        }
        $row->delete();
        $this->postJson($this->url, $target)->assertNotFound();
        $row->restore();
        app(ModerationGate::class)->hold($row, ['risk']);
        $this->postJson($this->url, $target)->assertNotFound();
        $this->getJson($this->url)->assertJsonCount(0, 'data');
        $this->assertSame(1, $this->card->comments()->withTrashed()->count());
    }

    public static function blockadeEndpoints(): iterable
    {
        yield ['cards'];
        yield ['comments'];
    }

    #[DataProvider('blockadeEndpoints')]
    public function test_draft_blockade_refuses_even_two_factor_admins_without_changes(string $kind): void
    {
        $parent = $this->createRoot();
        $id = $kind === 'cards' ? $this->card->id : $parent;
        $url = "/api/social/$kind/$id/blockade";
        $this->postJson($url)->assertRedirect(route('frontend.index'));
        $this->logout();
        $this->postJson($url)->assertUnauthorized();
        $this->withMiddleware(TwoFactorAuthenticationStatus::class);
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->postJson($url)->assertRedirect('/account/2fa/enable');
        $admin->createTwoFactorAuth();
        $admin->enableTwoFactorAuth();
        $this->actingAs($admin->fresh())->postJson($url)->assertGone()->assertJsonStructure(['message']);
        $this->getJson($this->url)->assertOk()->assertJsonPath('data.0.id', $parent);
        $this->assertDatabaseCount('social_moderation_actions', 0);
        $this->assertDatabaseCount('social_moderation_cases', 0);
        Queue::assertNothingPushed();
        Notification::assertNothingSent();
    }
}
