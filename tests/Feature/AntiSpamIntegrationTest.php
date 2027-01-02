<?php

namespace Tests\Feature;

use App\Domains\Auth\Models\User;
use App\Domains\Social\Events\Cards\ArticleCreated;
use App\Domains\Social\Events\Cards\PictureCreated;
use App\Domains\Social\Models\Cards;
use App\Domains\Social\Models\Comments;
use App\Domains\Social\Models\ModerationCase;
use App\Domains\Social\Services\Image\ImagesGenerator;
use App\Domains\Social\Services\Moderation\ModerationGate;
use App\Domains\Social\Services\Moderation\ReviewService;
use App\Domains\Social\Services\Moderation\SourceRules;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class AntiSpamIntegrationTest extends TestCase
{
    private const SUBMIT = '/api/social/cards/publish/';
    private const CONTENT = '這篇測試投稿只有合成文字與聯絡資訊，請勿用於真實服務。LINE:sample_offer';
    private const VERIFY = 'https://www.google.com/recaptcha/api/siteverify';

    private User $user;
    private array $headers;

    public function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Notification::fake();
        Http::preventStrayRequests();
        Storage::fake('local');
        Event::fake([ArticleCreated::class, PictureCreated::class]);
        $this->user = User::factory()->user()->create(['created_at' => now()->subHours(169)]);
        $this->actingAs($this->user);
        $this->headers = ['Accept' => 'application/json', 'Idempotency-Key' => (string) Str::uuid()];
        $rules = app(SourceRules::class);
        $rules->classify('contact', $rules->digest('contact', 'line:sample_offer'), 'malicious', 'ad', 1);
        config([
            'app.url' => 'http://localhost',
            'boilerplate.access.captcha.configs.site_key' => 'synthetic',
            'boilerplate.access.captcha.configs.secret_key' => 'synthetic',
            'risk_challenge.first_submission' => 'enforce',
        ]);
    }

    private function card(): Cards
    {
        return Cards::create([
            'model_type' => User::class, 'model_id' => 1, 'active' => true, 'content' => '測試文章',
        ]);
    }

    private function article(string $content = self::CONTENT): array
    {
        return ['content' => $content, 'config' => ['theme' => 'black-green', 'font' => 'auraka']];
    }

    public function test_observation_cannot_trigger_challenge_or_hide_and_receipt_replay_preserves_quota(): void
    {
        $generator = $this->mock(ImagesGenerator::class);
        $generator->shouldReceive('content', 'theme', 'font')->andReturnSelf();
        $generator->shouldReceive('build')->once()->andReturn(['picture' => 'demo.png', 'ads' => ['result' => false]]);
        $url = self::SUBMIT.'article';
        $post = $this->article();
        $id = $this->postJson($url, $post, $this->headers)->assertCreated()->json('data.id');
        $this->postJson($url, $post, $this->headers)->assertOk()->assertJsonPath('replayed', true)->assertJsonPath('data.id', $id);
        $this->postJson($url, $this->article(self::CONTENT.' changed'), $this->headers)->assertConflict();
        $this->assertDatabaseCount('social_moderation_cases', 0);
        $this->assertDatabaseHas('social_moderation_counts', ['kind' => 'contact', 'mode' => 'observe', 'hits' => 1]);
        $this->assertSame(1, DB::table('social_posting_events')->where('kind', 'post')->count());
        Event::assertDispatchedTimes(ArticleCreated::class, 1);
        Http::assertNothingSent();
        config(['posting_guard.rules.post_hour.mode' => 'enforce', 'posting_guard.rules.post_hour.limit' => 1]);
        $this->post(self::SUBMIT.'picture', ['content' => self::CONTENT, 'picture' => UploadedFile::fake()->image('sample.png')],
            ['Accept' => 'application/json'])->assertStatus(429)->assertHeader('Retry-After');
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_first_picture_challenge_private_media_recheck_release_and_stale_receipt(): void
    {
        config(['social_moderation.sources.contact' => 'enforce']);
        $url = self::SUBMIT.'picture';
        $data = ['content' => self::CONTENT, 'picture' => UploadedFile::fake()->image('test.png', 9, 9)];
        $this->post($url, $data, $this->headers)->assertUnprocessable()->assertJsonPath('status', 'required');
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertDatabaseCount('social_posting_events', 0);
        Http::fake([self::VERIFY => Http::response(['success' => true, 'hostname' => 'localhost'])]);
        $this->post($url, $data + ['g-recaptcha-response' => 'passed'], $this->headers)
            ->assertAccepted()->assertJsonPath('status', 'held')->assertJsonMissingPath('data')->assertDontSee('sample_offer');
        $this->post($url, $data, $this->headers)->assertAccepted()->assertJsonMissingPath('data');
        $card = Cards::withoutGlobalScope('moderation')->where('model_id', $this->user->id)->sole();
        $this->assertNull(Cards::find($card->id));
        $this->assertCount(1, Storage::disk('local')->allFiles());
        $this->assertEmpty(Storage::disk('local')->allFiles('public'));
        $this->get($card->getPicture())->assertNotFound();
        $this->get('/cards/show/'.$card->id)->assertDontSee('sample_offer');
        foreach (['links', 'comments'] as $route) {
            $this->getJson("/api/social/cards/$card->id/$route")->assertRedirect()->assertDontSee('sample_offer');
        }
        $case = ModerationCase::sole();
        $admin = $this->loginAsAdmin();
        $preview = app(ReviewService::class)->preview($case, $admin)->first();
        $selection = ['selected' => [$preview['token']], 'decision' => 'approve', 'reason' => 'legit'];
        $this->user->update(['email' => 'changed@example.test']);
        $this->postJson('/admin/social/moderation/'.$case->id, $selection)->assertUnprocessable();
        $this->get($card->getPicture())->assertNotFound();
        $this->user->markEmailAsVerified();
        $this->post('/admin/social/moderation/'.$case->id, $selection)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertFalse(Cards::findOrFail($card->id)->isActive());
        $this->get($card->getPicture())->assertOk()->assertHeader('Content-Type', 'image/png');
        app(ModerationGate::class)->hold($card, ['risk']);
        $this->get($card->getPicture())->assertNotFound();
        $this->actingAs($this->user)->post($url, $data, $this->headers)->assertAccepted()->assertJsonMissingPath('data');
        Http::assertSentCount(1);
        Event::assertNotDispatched(PictureCreated::class);
        Queue::assertNothingPushed();
        Notification::assertNothingSent();
    }

    public function test_challenge_is_not_a_grant_after_revocation_or_a_quota_change(): void
    {
        config(['social_moderation.sources.contact' => 'enforce', 'posting_guard.rules.post_hour.mode' => 'enforce']);
        $calls = 0;
        Http::fake([self::VERIFY => function () use (&$calls) {
            if (++$calls === 1) {
                User::whereKey($this->user->id)->update(['email_verified_at' => null]);
            } else {
                config(['posting_guard.rules.post_hour.limit' => 1]);
                DB::table('social_posting_events')->insert([
                    'kind' => 'post', 'actor_id' => $this->user->id,
                    'occurred_us' => now()->subSecond()->format('Uu'), 'expires_us' => now()->addHour()->format('Uu'),
                ]);
            }

            return Http::response(['success' => true, 'hostname' => 'localhost']);
        }]);
        $this->mock(ImagesGenerator::class)->shouldNotReceive('content');
        $data = $this->article() + ['g-recaptcha-response' => 'token'];
        $this->postJson(self::SUBMIT.'article', $data, $this->headers)->assertForbidden();
        $this->postJson(self::SUBMIT.'article', $data, $this->headers)->assertStatus(429);
        $this->assertDatabaseCount('social_moderation_cases', 0);
        $this->assertDatabaseCount('social_posting_events', 0);
        Event::assertNotDispatched(ArticleCreated::class);
    }

    public function test_cross_card_held_reply_never_serializes_and_replay_does_not_duplicate(): void
    {
        config(['posting_guard.rules.repeated_destination.mode' => 'enforce']);
        $data = ['comments' => '立即免費加入優惠活動，請點擊 https://example.test/promo'];
        foreach ([$this->card(), $this->card()] as $card) {
            $this->postJson("/api/social/cards/$card->id/comments", $data)->assertCreated();
        }
        $card = $this->card();
        $url = "/api/social/cards/$card->id/comments";
        $this->postJson($url, $data + ['reply' => 'thread'])->assertNotFound();
        $card->comments()->create(['content' => 'parent', 'comment_id' => 'thread']);
        for ($i = 0; $i < 2; ++$i) {
            $this->postJson($url, $data + ['reply' => 'thread'], $this->headers)
                ->assertAccepted()->assertJsonMissingPath('data')->assertDontSee('promo');
        }
        $this->getJson($url)->assertJsonCount(0, 'data.0.replys')->assertDontSee('promo');
        $this->assertSame(1, Comments::where('card_id', $card->id)->where('reply', 'thread')->count());
        $this->assertSame(['repeat_link'], ModerationCase::sole()->signals['reasons']);
        $this->assertSame(3, DB::table('social_posting_events')->where('kind', 'comment')->count());
        Http::assertNothingSent();
    }

    public function test_legacy_admin_form_cannot_bypass_checks_or_publish_a_blocked_post(): void
    {
        $this->loginAsAdmin();
        $this->get(route('admin.social.cards.create'))->assertRedirectToRoute('frontend.social.cards.publish.article');
        $count = Cards::count();
        $this->postJson(route('admin.social.cards.store'), $this->article())->assertUnprocessable();
        $this->assertSame($count, Cards::count());
        $card = $this->card();
        $card->update(['blockade' => true, 'content' => self::CONTENT]);
        $this->get('/cards/show/'.$card->id)->assertOk()->assertDontSee('sample_offer')->assertDontSee('gallery-slideshow');
        Queue::assertNothingPushed();
    }

    public function test_restriction_failure_rolls_back_the_file_card_quota_and_receipt_together(): void
    {
        config(['social_moderation.sources.contact' => 'enforce', 'risk_challenge.first_submission' => 'off']);
        $initial = Cards::withoutGlobalScope('moderation')->count();
        DB::connection()->beforeExecuting(static function ($sql) {
            if (str_starts_with($sql, 'insert into') && str_contains($sql, 'social_moderation_cases')) {
                abort(503);
            }
        });
        $this->post(self::SUBMIT.'picture', [
            'content' => self::CONTENT, 'picture' => UploadedFile::fake()->image('rollback.png'),
        ], $this->headers)->assertStatus(503);
        $this->assertSame($initial, Cards::withoutGlobalScope('moderation')->count());
        $this->assertDatabaseCount('social_posting_events', 0);
        $this->assertEmpty(Storage::disk('local')->allFiles());
        Event::assertNotDispatched(PictureCreated::class);
        Queue::assertNothingPushed();
    }

    public function test_admin_edit_reopens_review_without_charging_or_changing_author_and_votes(): void
    {
        config(['social_moderation.sources.contact' => 'enforce']);
        $this->loginAsAdmin();
        $card = $this->card();
        $card->update(['model_id' => $this->user->id]);
        $vote = $card->reviews()->create(['model_type' => User::class, 'model_id' => 1, 'point' => 1]);
        $case = ModerationCase::create(ModerationCase::keyFor($card) + ['state' => 'cleared']);
        $this->patchJson(route('admin.social.cards.update', $card), ['content' => self::CONTENT], $this->headers)
            ->assertAccepted()->assertJsonMissingPath('data');
        $this->assertFalse(app(ModerationGate::class)->allows($card));
        $this->assertSame('held', $case->fresh()->state);
        $this->assertSame($this->user->id, $card->fresh()->model_id);
        $this->assertTrue($card->reviews()->whereKey($vote)->exists());
        $this->assertDatabaseMissing('social_posting_events', ['kind' => 'post']);
        Queue::assertNothingPushed();
    }
}
