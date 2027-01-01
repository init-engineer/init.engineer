<?php

namespace Tests\Feature;

use App\Domains\Auth\Http\Middleware\TwoFactorAuthenticationStatus;
use App\Domains\Auth\Models\User;
use App\Domains\Social\Models\Cards;
use App\Domains\Social\Models\Comments;
use App\Domains\Social\Models\ModerationCase;
use App\Domains\Social\Services\Moderation\ModerationGate;
use App\Domains\Social\Services\Moderation\ReviewService;
use App\Domains\Social\Services\Moderation\SourceRules;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SocialModerationTest extends TestCase
{
    private const ADMIN = '/admin/social/moderation';
    private ModerationGate $gate;
    private User $author;
    private Cards $card;

    public function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        Notification::fake();
        $this->gate = app(ModerationGate::class);
        $this->author = User::factory()->user()->create();
        $this->card = $this->card();
    }

    private function card(bool $active = true): Cards
    {
        return Cards::create([
            'content' => '技術文章 https://docs.example.test/demo <script>example</script>',
            'model_type' => User::class, 'model_id' => $this->author->id,
            'active' => $active, 'blockade' => false,
        ]);
    }

    private function comment(?string $reply = null): Comments
    {
        return $this->card->comments()->create([
            'content' => $reply ? '測試回覆' : '測試留言', 'reply' => $reply,
            'platform_id' => 1, 'comment_id' => $reply ? 'child' : 'thread',
            'user_id' => $this->author->id, 'user_name' => 'private-name', 'created_at' => now(),
        ]);
    }

    private function report(Cards|Comments $row): ModerationCase
    {
        $suffix = $row instanceof Cards ? '' : '/comments/' . $row->id;
        $id = $row instanceof Cards ? $row->id : $row->card_id;
        $this->actingAs(User::factory()->user()->create())
            ->postJson("/api/social/cards/$id$suffix/report", ['reason' => 'ad'])
            ->assertOk()->assertExactJson(['reported' => true, 'duplicate' => false]);

        return ModerationCase::where(ModerationCase::keyFor($row))->sole();
    }

    private function selection(ModerationCase $case, Cards|Comments ...$rows): array
    {
        $this->loginAsAdmin();
        $preview = app(ReviewService::class)->preview($case, auth()->user());

        return collect($rows)->map(function ($row) use ($preview) {
            $key = ModerationCase::keyFor($row);
            $token = $preview->pluck('token')->first(fn ($value) => str_starts_with((string) $value, $key['kind'] . ':' . $row->id . ':'));
            $this->assertNotNull($token);

            return $token;
        })->all();
    }

    private function decide(ModerationCase $case, string $decision, Cards|Comments ...$rows): int
    {
        $selected = $this->selection($case, ...$rows);
        $this->post(self::ADMIN . '/' . $case->id, compact('selected', 'decision') + ['reason' => 'ad'])
            ->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('flash_success');

        return $case->fresh()->action_id;
    }

    private function undo(int $action)
    {
        $this->loginAsAdmin();

        return $this->post(self::ADMIN . "/actions/$action", ['resolution' => 'undo', 'reason' => 'mistake']);
    }

    public function test_only_signed_in_members_report_and_only_social_admins_can_review_or_modify(): void
    {
        $url = "/api/social/cards/{$this->card->id}/report";
        $this->postJson($url, ['reason' => 'ad'])->assertUnauthorized();
        $this->actingAs($this->author)->postJson($url, ['reason' => 'arbitrary text'])->assertUnprocessable();
        $case = $this->report($this->card);
        foreach ([$this->author, User::factory()->admin()->create()] as $user) {
            $this->actingAs($user);
            $this->get(self::ADMIN)->assertRedirect();
            $this->get(self::ADMIN . '/' . $case->id)->assertRedirect();
            $this->post(self::ADMIN . '/' . $case->id)->assertSessionHas('flash_danger');
            $this->post(self::ADMIN . '/sources')->assertSessionHas('flash_danger');
            $this->post(self::ADMIN . '/actions/1')->assertSessionHas('flash_danger');
        }
        $this->assertDatabaseCount('social_moderation_actions', 0);
        $this->assertDatabaseCount('social_moderation_sources', 0);
        $this->withMiddleware(TwoFactorAuthenticationStatus::class);
        config(['boilerplate.access.user.admin_requires_2fa' => true]);
        $this->loginAsAdmin();
        $this->get(self::ADMIN)->assertRedirect('/account/2fa/enable');
    }

    public function test_many_reports_change_priority_only_and_do_not_record_identity_or_raw_input(): void
    {
        $case = $this->report($this->card);
        $other = $this->report($this->card());
        $url = "/api/social/cards/{$this->card->id}/report";
        foreach (array_keys(ModerationCase::REPORTS) as $reason) {
            $this->actingAs(User::factory()->user()->create());
            $this->postJson($url, ['reason' => $reason, 'note' => 'secret@example.test'])->assertJsonPath('duplicate', false);
            $this->postJson($url, ['reason' => 'other'])->assertJsonPath('duplicate', true);
        }
        $this->assertDatabaseCount('social_moderation_reports', 7);
        $this->assertDatabaseCount('social_moderation_actions', 0);
        $this->assertTrue($this->gate->mayPublish($this->card));
        $this->assertFalse($this->gate->suspended($this->author));
        $this->assertSame(['case_id', 'reporter', 'reason', 'created_at'], Schema::getColumnListing('social_moderation_reports'));
        $this->loginAsAdmin();
        $this->get(self::ADMIN)->assertOk()->assertSeeInOrder(['6 人檢舉', '1 人檢舉'])
            ->assertDontSee($this->author->email)->assertDontSee('secret@example.test');
        $this->get(self::ADMIN . '/' . $case->id)->assertOk()->assertSee('同批預覽')->assertDontSee($this->author->email)
            ->assertDontSee('docs.example.test')->assertDontSee('<script>example</script>', false);
        $this->get("/cards/show/{$this->card->id}")->assertOk()->assertSee('rel="noopener noreferrer ugc nofollow"', false)
            ->assertSee('&lt;script&gt;', false)->assertDontSee($this->author->email);
        $this->decide($case, 'approve', $this->card);
        $this->assertTrue($this->gate->allows($this->card));
        $this->assertSame('open', $other->fresh()->state);
    }

    public function test_replies_parent_and_foreign_card_are_checked_and_hidden_rows_never_serialize(): void
    {
        $parent = $this->comment();
        $child = $this->comment('thread');
        $this->report($parent);
        $case = $this->report($child);
        $url = "/api/social/cards/{$this->card->id}/comments";
        $other = $this->card();
        $this->postJson("/api/social/cards/{$other->id}/comments/{$child->id}/report", ['reason' => 'ad'])->assertNotFound();
        $this->assertDatabaseCount('social_moderation_reports', 2);
        $this->decide($case, 'hide', $child);
        $this->getJson($url)->assertJsonCount(1, 'data')->assertJsonCount(0, 'data.0.replys');
        $this->assertFalse($this->gate->allows($child));
        $parent->update(['blockade' => true]);
        $this->getJson($url)->assertJsonCount(0, 'data');
        $this->undo($case->fresh()->action_id)->assertSessionHas('flash_success');
        $this->postJson("$url/{$child->id}/report", ['reason' => 'ad'])->assertNotFound();
        $this->assertFalse($this->gate->allows($child));
        $this->assertDatabaseHas('social_comments', ['id' => $child->id, 'content' => '測試回覆']);
    }

    public function test_hold_is_separate_from_crowd_review_and_approval_never_dispatches(): void
    {
        $card = $this->card(false);
        $case = $this->gate->hold($card, ['repeat_link', 'unsafe@example.test'], [
            ['kind' => 'contact', 'value' => 'LINE:secret_handle'],
        ]);
        $this->assertFalse($this->gate->mayNotify($card));
        $this->assertFalse($this->gate->mayPublish($card));
        $this->assertFalse(Cards::whereKey($card->id)->exists());
        $this->assertSame(['repeat_link'], $case->signals['reasons']);
        $this->assertStringNotContainsString('secret_handle', $case->toJson());
        $this->assertStringNotContainsString('unsafe@', $case->toJson());
        $this->actingAs($this->author);
        $this->get("/cards/show/{$card->id}")->assertRedirect()->assertDontSee('技術文章');
        $this->getJson("/api/social/cards/{$card->id}/comments")->assertRedirect();
        $this->postJson("/api/social/cards/{$card->id}/voting/1")->assertRedirect();
        $this->assertFalse($card->reviews()->exists());
        $action = $this->decide($case, 'approve', $card);
        $this->assertTrue($this->gate->allows($card));
        $this->assertFalse($this->gate->mayPublish($card));
        $this->getJson("/api/social/cards/{$card->id}/comments")->assertOk();
        $this->undo($action)->assertSessionHas('flash_success');
        $this->assertFalse($this->gate->allows($card));
        $this->assertFalse($card->fresh()->active);
        $action = $this->decide($case, 'reject', $card);
        $this->undo($action)->assertSessionHas('flash_success');
        $this->assertSame('held', $case->fresh()->state);
        $this->assertFalse($this->gate->allows($card));
        Queue::assertNothingPushed();
        Notification::assertNothingSent();
        Mail::assertNothingSent();
    }

    public function test_batch_preview_is_bound_to_content_operator_scope_and_local_accounts(): void
    {
        $case = $this->report($this->card);
        $comment = $this->comment();
        $external = $this->comment();
        $external->update(['comment_id' => 'remote', 'platform_id' => null, 'content' => 'remote identity']);
        $foreign = $this->card();
        $foreign->update(['model_id' => User::factory()->user()->create()->id, 'content' => 'another author']);
        $selected = $this->selection($case, $this->card, $comment);
        $this->get(self::ADMIN . '/' . $case->id)->assertOk()->assertDontSee('remote identity')
            ->assertDontSee('another author')->assertDontSee('private-name');
        $url = self::ADMIN . '/' . $case->id;
        $data = ['decision' => 'hide', 'reason' => 'ad'];
        $this->postJson($url, $data + ['selected' => [$selected[0], 'card:' . $foreign->id . ':' . str_repeat('0', 64)]])
            ->assertUnprocessable();
        $comment->update(['content' => 'changed after preview']);
        $this->postJson($url, compact('selected') + $data)->assertUnprocessable();
        $this->assertDatabaseCount('social_moderation_actions', 0);
        $this->assertTrue($this->gate->allows($this->card));
        $action = $this->decide($case, 'suspend', $this->card, $comment);
        $this->assertFalse($this->gate->allows($this->card));
        $this->assertTrue($this->gate->suspended($this->author));
        $this->assertTrue($this->gate->allows($foreign));
        $this->assertDatabaseCount('social_moderation_actions', 2);
        $this->actingAs($this->author)->postJson("/api/social/cards/{$foreign->id}/comments", ['comments' => '不可發言'])->assertForbidden();
        $this->postJson('/api/social/cards/publish/article')->assertForbidden();
        $this->postJson('/api/social/cards/publish/picture')->assertForbidden();
        $this->undo($action)->assertSessionHas('flash_success');
        // Undoing one of several suspensions cannot release the post while another is in effect.
        $this->assertFalse($this->gate->allows($this->card));
        $this->assertSame('held', $case->fresh()->state);
        $this->assertTrue($this->gate->suspended($this->author));
        $this->assertFalse($this->gate->allows($comment));
        $this->assertFalse($this->gate->allows($external));
        $this->travel(25)->hours();
        $this->assertFalse($this->gate->suspended($this->author));
        $this->decide($case->fresh(), 'approve', $this->card);
        $this->assertTrue($this->gate->allows($external));
        $this->assertFalse($this->gate->allows($comment));
    }

    public function test_cancellation_and_undo_never_publish_deleted_inactive_or_separately_blocked_rows(): void
    {
        $card = $this->card(false);
        $case = $this->report($card);
        $action = $this->decide($case, 'cancel', $card);
        $this->assertFalse($this->gate->allows($card));
        $this->undo($action)->assertSessionHas('flash_success');
        $this->assertFalse($this->gate->mayPublish($card));
        $this->assertFalse($card->fresh()->active);
        $this->undo($action)->assertStatus(409);
        $action = $this->decide($case, 'hide', $card);
        $card->update(['blockade' => true, 'blockade_remarks' => 'existing removal']);
        $this->undo($action)->assertSessionHas('flash_success');
        $this->assertFalse($this->gate->allows($card));
        $this->assertSame('existing removal', $card->fresh()->blockade_remarks);
        $case = $this->report($this->card);
        $action = $this->decide($case, 'hide', $this->card);
        $this->card->delete();
        $this->undo($action)->assertNotFound();
        $this->get(self::ADMIN . '/' . $case->id)->assertOk()->assertSee('原內容已刪除')->assertDontSee('復原這筆處置');
        $this->assertSoftDeleted($this->card);
        $this->assertDatabaseHas('social_moderation_actions', ['id' => $action, 'undone_at' => null]);
    }

    public function test_only_owner_can_appeal_once_and_review_history_survives_reversal(): void
    {
        $case = $this->report($this->card);
        $action = $this->decide($case, 'hide', $this->card);
        $url = "/cards/appeals/$action";
        $this->actingAs(User::factory()->user()->create())->post($url, ['appeal' => 'technical'])->assertNotFound();
        $this->actingAs($this->author)->get('/cards/appeals')->assertOk()->assertSee('送出申訴');
        $this->post($url, ['appeal' => 'technical'])->assertSessionHas('flash_success');
        $this->post($url, ['appeal' => 'context'])->assertStatus(409);
        $this->loginAsAdmin();
        $this->get(self::ADMIN)->assertOk()->assertSee('有申訴');
        $this->post(self::ADMIN . "/actions/$action", ['resolution' => 'uphold', 'reason' => 'ad'])->assertSessionHas('flash_success');
        $this->assertFalse($this->gate->allows($this->card));
        $this->undo($action)->assertSessionHas('flash_success');
        $this->assertDatabaseHas('social_moderation_actions', [
            'id' => $action, 'appeal' => 'technical', 'actor_id' => 1, 'upheld_by' => 1,
            'undone_by' => 1, 'undo_reason' => 'mistake', 'reason' => 'ad',
        ]);
        $this->assertTrue($this->gate->allows($this->card));
    }

    public function test_source_matching_modes_are_independent_and_never_fetch_or_store_raw_sources(): void
    {
        $rules = app(SourceRules::class);
        $this->loginAsAdmin();
        $url = self::ADMIN . '/sources';
        foreach (['domain' => 'code.example.test', 'url' => 'https://code.example.test/Ab?ref=secret', 'contact' => 'TG:private_handle'] as $kind => $value) {
            $this->post($url, compact('kind', 'value') + ['classification' => 'malicious', 'reason' => 'ad'])
                ->assertSessionHas('flash_success');
            $this->assertStringNotContainsString($value, DB::table('social_moderation_sources')->get()->toJson());
        }
        $this->get($url)->assertOk()->assertDontSee('private_handle')->assertDontSee('ref=secret');
        $text = 'https://CODE.example.test/Ab?ref=secret Telegram:private_handle';
        $this->assertFalse($rules->assess($text)['hold']);
        $this->travel(8)->days();
        $this->assertFalse($rules->assess($text)['hold']);
        $this->assertDatabaseCount('social_moderation_counts', 6);
        $this->assertDatabaseCount('social_moderation_cases', 0);
        config(['social_moderation.sources' => ['domain' => 'enforce', 'contact' => 'off', 'url' => 'enforce']]);
        $this->assertSame(['source_url'], $rules->assess($text)['reasons']);
        $this->assertFalse($rules->assess('https://code.example.test/other')['hold']);
        $this->assertFalse($rules->assess('code.example.test')['hold']);
        $this->assertTrue($rules->assess('code.example.test', [], true)['hold']);
        $this->assertFalse($rules->assess('example@code.example.test', [], true)['hold']);
        $this->assertFalse($rules->assess('https://code.example.test/ab?ref=secret')['hold']);
        $this->assertSame(['source_domain'], $rules->assess('https://code.example.test/other', [], true)['reasons']);
        $this->assertFalse($rules->assess('https://code.example.test.other.test/Ab?ref=secret')['hold']);
        config(['social_moderation.sources.contact' => 'enforce', 'social_moderation.sources.url' => 'observe']);
        $this->assertSame(['source_contact'], $rules->assess($text)['reasons']);
        foreach (['trusted', 'unknown'] as $classification) {
            $this->post($url, compact('classification') + ['kind' => 'contact', 'value' => 'TG:private_handle', 'reason' => 'legit']);
            $this->assertFalse($rules->assess($text)['hold']);
        }
        $this->assertDatabaseCount('social_moderation_source_changes', 5);
        $this->assertNull($rules->digest('domain', '127.0.0.1'));
        $this->assertNull($rules->digest('url', 'http://[::1]/a'));
        $this->assertNull($rules->digest('url', 'https://code.example.test'));
        $this->assertNull($rules->digest('url', 'javascript:alert(1)'));
        $this->assertNull($rules->digest('url', 'https://user@code.example.test/a'));
        $this->post($url, ['value' => 'TG:private_handle'])->assertSessionHasErrors()->assertSessionMissing('_old_input.value');
        Http::assertNothingSent();
    }

    public function test_undo_preserves_the_decision_time_and_unicode_card_data(): void
    {
        $text = '繁體中文 🚀';
        $this->card->update(['content' => $text, 'config' => ['caption' => $text]]);
        $this->travelTo(now()->subHour()->startOfSecond());
        $created = now()->toDateTimeString();
        $action = $this->decide($this->report($this->card), 'hide', $this->card);
        $this->travelBack();
        $this->undo($action)->assertSessionHas('flash_success');

        $this->assertDatabaseHas('social_moderation_actions', ['id' => $action, 'created_at' => $created]);
        $this->assertSame($text, $this->card->refresh()->content);
        $this->assertSame($text, $this->card->config['caption']);
    }

    public function test_migration_can_roll_back_without_touching_legacy_records(): void
    {
        $comment = $this->comment();
        $this->report($comment);
        $migration = require database_path('migrations/2027_01_02_000151_create_social_moderation_tables.php');
        $migration->down();
        $this->assertFalse(Schema::hasTable('social_moderation_cases'));
        $this->assertDatabaseHas('social_cards', ['id' => $this->card->id]);
        $this->assertDatabaseHas('social_comments', ['id' => $comment->id]);
        $migration->up();
        $this->assertTrue($this->gate->allows($comment));
    }

    public function test_source_to_comment_hold_and_independent_reply_release(): void
    {
        $this->loginAsAdmin();
        $rules = app(SourceRules::class);
        $rules->classify('contact', $rules->digest('contact', 'LINE:synthetic'), 'malicious', 'ad', 1);
        config(['social_moderation.sources.contact' => 'enforce']);
        $parent = $this->comment();
        $reply = $this->comment('thread');
        $reply->update(['content' => 'LINE:synthetic private@example.test 192.0.2.1 2001:db8::ab']);
        $result = $rules->assess($reply->content);
        $this->assertTrue($result['hold']);
        $case = $this->gate->hold($reply, $result['reasons'], $result['sources']);
        $url = "/api/social/cards/{$this->card->id}/comments";
        $this->getJson($url)->assertJsonCount(0, 'data.0.replys')->assertDontSee('synthetic');
        $this->postJson("$url/{$reply->id}/report", ['reason' => 'ad'])->assertNotFound();
        $this->assertFalse($this->gate->mayNotify($reply));
        $this->get(self::ADMIN . '/' . $case->id)->assertOk()->assertSee('惡意聯絡帳號')
            ->assertSee('上層留言')->assertDontSee('synthetic')->assertDontSee('private@example.test')
            ->assertDontSee('192.0.2.1')->assertDontSee('2001:db8::ab')->assertDontSee('private-name');
        $this->gate->hold($parent, ['duplicate']);
        $this->getJson($url)->assertJsonCount(0, 'data');
        $this->decide($case, 'approve', $reply);
        $this->assertFalse($this->gate->allows($reply));
        $this->assertDatabaseCount('social_moderation_reports', 0);
        Notification::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_undo_does_not_revalidate_a_form_or_remove_a_later_hold(): void
    {
        $case = $this->report($this->card);
        $selected = $this->selection($case, $this->card);
        $action = $this->decide($case, 'hide', $this->card);
        $this->undo($action)->assertSessionHas('flash_success');
        $this->postJson(self::ADMIN . '/' . $case->id, compact('selected') + ['decision' => 'hide', 'reason' => 'ad'])
            ->assertUnprocessable();
        $later = $this->decide($case, 'hide', $this->card);
        $this->undo($action)->assertStatus(409);
        $this->assertFalse($this->gate->mayPublish($this->card));
        $this->card->update(['active' => false]);
        $this->undo($later)->assertSessionHas('flash_success');
        $this->assertFalse($this->gate->allows($this->card));
        $this->assertFalse($this->card->fresh()->active);
        $this->assertSame('held', $case->fresh()->state);
    }
}
