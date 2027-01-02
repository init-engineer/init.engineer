<?php

namespace Tests\Feature;

use App\Domains\Auth\Models\User;
use App\Domains\Social\Jobs\Comments\FacebookCommentJob;
use App\Domains\Social\Jobs\Comments\FacebookCommentsJob;
use App\Domains\Social\Jobs\Publish\DiscordPublishJob;
use App\Domains\Social\Jobs\Publish\TelegramPublishJob;
use App\Domains\Social\Models\Cards;
use App\Domains\Social\Models\Platform;
use App\Domains\Social\Services\CardDelivery;
use App\Domains\Social\Services\Moderation\ModerationGate;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PlatformOperationsTest extends TestCase
{
    private const CONFIG = ['discord_id' => '1', 'channel_id' => '2', 'webhook' => 'https://example.test/fake'];

    public function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->travelTo(now('Asia/Taipei')->addDays(30)->setTime(12, 0));
        Platform::query()->update(['active' => false]);
    }

    private function card(): Cards
    {
        return Cards::create([
            'model_type' => User::class, 'model_id' => User::factory()->user()->create()->id,
            'content' => 'Synthetic', 'active' => true, 'picture' => ['local' => 'private/cards/test.jpg'],
        ]);
    }

    private function platform(string $type = 'discord', mixed $config = self::CONFIG): Platform
    {
        return Platform::create([
            'name' => 'Synthetic', 'type' => $type, 'action' => 'publish', 'active' => true, 'config' => $config,
        ]);
    }

    public function test_admin_round_trip_and_disabled_creation(): void
    {
        Queue::fake();
        $this->loginAsAdmin();
        $base = '/admin/social/platform';
        $input = ['name' => 'Synthetic', 'type' => 'discord'] + self::CONFIG;
        $this->post($base, $input + ['action' => 'notification', 'active' => '1'])->assertSessionHas('flash_success');
        $p = Platform::where('name', 'Synthetic')->sole();
        $this->assertSame('notification', $p->action);
        $this->assertEquals(self::CONFIG, $p->config);
        $this->assertTrue($p->active);
        $card = $this->card();
        $delivery = app(CardDelivery::class);
        $this->assertFalse($delivery->schedule($card->id, 'publish'));
        $this->assertTrue($delivery->schedule($card->id, 'notification'));
        $this->patch("$base/$p->id", ['action' => 'inaction', 'channel_id' => '3'] + $input)->assertSessionHas('flash_success');
        $this->assertFalse($p->refresh()->active);
        $this->assertSame('inaction', $p->action);
        $this->assertSame('3', $p->config['channel_id']);
        $this->post($base, $input + ['action' => 'publish'])->assertSessionHas('flash_success');
        $this->assertFalse(Platform::latest('id')->first()->active);
        $this->postJson($base, ['type' => 'bsky', 'action' => 'publish'] + $input)->assertUnprocessable();
    }

    public function test_ambiguous_legacy_config_is_editable_but_cannot_send(): void
    {
        Queue::fake();
        $this->loginAsAdmin();
        $p = $this->platform(config: json_encode(self::CONFIG));
        $this->get("/admin/social/platform/$p->id/edit")->assertOk()->assertSee(self::CONFIG['webhook']);
        $this->assertFalse(app(CardDelivery::class)->schedule($this->card()->id, 'publish'));
        Queue::assertNothingPushed();
        $this->patch("/admin/social/platform/$p->id", [
            'name' => 'Reviewed', 'type' => 'discord', 'action' => 'inaction', 'active' => '1',
        ] + self::CONFIG)->assertSessionHas('flash_success');
        $this->assertEquals(self::CONFIG, $p->refresh()->config);
        $this->assertSame('inaction', $p->action);
        Queue::assertNothingPushed();
    }

    public function test_database_worker_delays_rejected_post_then_delivers_only_once(): void
    {
        config(['queue.default' => 'database']);
        $p = $this->platform();
        $card = $this->card();
        Http::fakeSequence()->push(['retry_after' => 2.1], 429, ['Retry-After' => '5'])->push(['id' => '123']);
        $d = app(CardDelivery::class);
        $this->assertTrue($d->schedule($card->id, 'publish'));
        $this->assertFalse($d->schedule($card->id, 'publish'));
        $work = fn () => Artisan::call('queue:work database --once --queue=highest --sleep=0 --tries=3');
        $work();
        $this->assertDatabaseHas('social_delivery_claims', ['status' => 'rejected', 'attempts' => 1]);
        $this->travel(4)->seconds();
        $work();
        Http::assertSentCount(1);
        $this->assertDatabaseCount('jobs', 1);
        $this->travel(2)->seconds();
        $work();
        (new DiscordPublishJob($card, $p))->handle();
        Http::assertSentCount(2);
        $this->assertDatabaseHas('social_delivery_claims', ['attempts' => 2, 'status' => 'sent']);
        $this->assertSame(1, $card->platformCards()->count());
        $this->assertDatabaseCount('jobs', 0);
        $this->assertFalse($d->schedule($card->id, 'publish'));
    }

    public function test_telegram_manual_retry_is_delayed_and_bounded(): void
    {
        Storage::fake('local')->put('private/cards/test.jpg', 'synthetic');
        $this->loginAsAdmin();
        $p = $this->platform('telegram', ['pages_name' => 'demo', 'chat_id' => '42', 'access_token' => 'synthetic-token']);
        $card = $this->card();
        $path = "/admin/social/cards/$card->id/platform";
        Http::fake(['*' => Http::response(['ok' => false, 'error_code' => 429, 'parameters' => ['retry_after' => 120]], 429)]);
        (new TelegramPublishJob($card, $p))->handle();
        $this->patch($path)->assertSessionHas('flash_warning')->assertSessionMissing('flash_success');
        Http::assertSentCount(1);
        for ($i = 0; $i < 3; ++$i) {
            $this->travel(121)->seconds();
            $this->patch($path)->assertSessionHas('flash_warning');
        }
        Http::assertSentCount(3);
        $this->assertStringNotContainsString('synthetic-token', json_encode(DB::table('social_delivery_claims')->sole()));
        $this->assertSame(0, $card->platformCards()->count());
    }

    public function test_ambiguous_response_and_legacy_claim_are_never_replayed(): void
    {
        Queue::fake();
        $card = $this->card();
        $p = $this->platform();
        Http::fake(['*' => Http::response(['id' => 'misleading'], 503)]);
        $job = new DiscordPublishJob($card, $p);
        $job->handle();
        $this->travel(1)->hour();
        $job->handle();
        Http::assertSentCount(1);
        $this->assertSame(0, $card->platformCards()->count());
        $this->assertDatabaseHas('social_delivery_claims', ['status' => 'unknown']);
        $other = $this->platform();
        DB::table('social_delivery_claims')->insert([
            'card_id' => $card->id, 'platform_id' => $other->id, 'purpose' => 'post', 'claimed_at' => now(),
        ]);
        $this->loginAsAdmin();
        $this->patch("/admin/social/cards/$card->id/platform")->assertSessionHas('flash_warning');
        Queue::assertNothingPushed();
    }

    public function test_poll_visits_latest_skips_holds_holes_and_empty_handlers_then_wraps(): void
    {
        Queue::fake();
        $cmd = 'social:platform-comments-update';
        Cards::query()->delete();
        Artisan::call($cmd);
        Queue::assertNothingPushed();
        $fb = $this->platform('facebook', ['user_id' => '1', 'access_token' => 'fake', 'pages_name' => 'demo']);
        $discord = $this->platform();
        $first = $this->card();
        $this->card()->delete();
        $held = $this->card();
        $penultimate = $this->card();
        $last = $this->card();
        foreach ([$first, $held, $penultimate, $last] as $card) {
            foreach ([$fb, $discord] as $p) {
                $card->platformCards()->create([
                    'platform_id' => $p->id, 'platform_type' => $p->type,
                    'platform_string_id' => (string) $card->id, 'active' => true,
                ]);
            }
        }
        app(ModerationGate::class)->hold($held, ['risk']);
        Cache::put($cmd.':index', $first->id);
        foreach ([$penultimate->id, $last->id, $first->id, $penultimate->id] as $next) {
            Artisan::call($cmd);
            $this->assertSame($next, Cache::get($cmd.':index'));
        }
        Queue::assertPushed(FacebookCommentsJob::class, 4);
        Queue::assertCount(4);
    }

    public function test_delivery_ignores_config_key_order_but_rejects_changed_values_and_types(): void
    {
        $platform = $this->platform();
        $snapshot = $platform->fresh();
        $platform->config = array_reverse($snapshot->config, true);
        $this->assertSame($snapshot->deliveryConfig(), $platform->deliveryConfig());
        foreach ([1, '2'] as $value) {
            $platform->config = ['discord_id' => $value] + self::CONFIG;
            $this->assertNotSame($snapshot->deliveryConfig(), $platform->deliveryConfig());
        }
    }

    public function test_missing_facebook_text_does_not_break_a_page_or_orphan_replies(): void
    {
        $card = $this->card();
        $p = $this->platform('facebook', ['user_id' => '1', 'access_token' => 'fake', 'pages_name' => 'demo']);
        $link = $card->platformCards()->create([
            'platform_id' => $p->id, 'platform_type' => 'facebook', 'platform_string_id' => '123', 'active' => true,
        ]);
        $job = new FacebookCommentJob($p, $link, '1', '123', 'fake');
        $row = ['created_time' => now()->toDateTimeString()];
        $page = ['data' => [
            ['id' => 'missing'] + $row,
            ['id' => 'root', 'message' => 'Parent', 'comments' => ['data' => [
                ['id' => 'empty', 'message' => ' '] + $row,
                ['id' => 'child', 'message' => 'Reply'] + $row,
            ]]] + $row,
        ]];
        $updated = $page;
        unset($updated['data'][1]['message']);
        $updated['data'][1]['comments']['data'][1]['message'] = 'Updated';
        Http::fakeSequence()->push($page)->push($page)->push($updated);
        $job->handle();
        $job->handle();
        $job->handle();
        $this->assertSame('Updated', $card->comments()->where('comment_id', 'child')->sole()->content);
        $this->assertSame('Parent', $card->comments()->where('comment_id', 'root')->sole()->content);
        $this->assertSame(2, $card->comments()->count());
        $this->assertSame('root', $card->comments()->where('comment_id', 'child')->sole()->reply);
    }

    public static function providers(): array
    {
        return [
            'telegram' => ['telegram', null, ['ok' => true, 'result' => ['message_id' => 123]]],
            'tumblr' => ['tumblr', null, ['response' => ['id_string' => '123']]],
            'facebook' => ['facebook', ['access_token' => 'fake'], ['post_id' => '42_123']],
            'twitter' => ['twitter', ['media_id_string' => '123'], ['id_str' => '123']],
            'plurk' => ['plurk', ['full' => 'https://example.test/fake.jpg'], ['plurk_id' => 123]],
        ];
    }

    #[DataProvider('providers')]
    public function test_other_destinations_record_rejection_and_success(string $type, ?array $prepare, array $success): void
    {
        Queue::fake();
        Storage::fake('local')->put('private/cards/test.jpg', 'synthetic');
        $p = $this->platform($type, [
            'pages_name' => 'demo', 'user_id' => '42', 'chat_id' => '42', 'access_token' => 'fake',
            'access_token_secret' => 'fake', 'consumer_app_key' => 'fake', 'consumer_app_secret' => 'fake',
        ]);
        $job = 'App\\Domains\\Social\\Jobs\\Publish\\'.ucfirst($type).'PublishJob';
        $sequence = Http::fakeSequence();
        foreach ([false, true] as $ok) {
            $card = $this->card();
            if ($prepare && (! $ok || $type !== 'facebook')) {
                $sequence->push($prepare);
            }
            $sequence->push($ok ? $success : ['error' => 'synthetic'], $ok ? 200 : 403);
            $command = new $job($card, $p);
            $command->handle();
            unserialize(serialize($command))->handle();
            $this->assertSame((int) $ok, $card->platformCards()->count());
            $this->assertDatabaseHas('social_delivery_claims', [
                'card_id' => $card->id, 'status' => $ok ? 'sent' : 'rejected', 'attempts' => 1, 'retry_at' => null,
            ]);
        }
        $this->assertTrue($sequence->isEmpty());
    }

    public function test_retries_recheck_moderation_revision_and_quiet_hours(): void
    {
        $card = $this->card();
        $p = $this->platform();
        $job = new DiscordPublishJob($card, $p);
        Http::fake(['*' => Http::response(['retry_after' => 1], 429)]);
        $job->handle();
        $this->travel(10)->hours();
        $job->handle();
        $this->travel(14)->hours();
        $case = app(ModerationGate::class)->hold($card, ['risk']);
        $job->handle();
        $case->update(['state' => 'cleared']);
        $p->update(['config' => ['channel_id' => '456'] + self::CONFIG]);
        unserialize(serialize($job))->handle();
        $p->update(['config' => self::CONFIG, 'action' => 'notification']);
        (new DiscordPublishJob($card, $p))->handle();
        Http::assertSentCount(1);
        $this->assertDatabaseCount('social_delivery_claims', 1);
    }

    public function test_regenerated_image_invalidates_a_stale_claim_and_a_delayed_retry(): void
    {
        $card = $this->card();
        $platform = $this->platform();
        $previous = $card->fresh();
        $revision = fn ($letter) => [
            'type' => 'article', 'display_image' => 'private/cards/images/'.str_repeat($letter, 64).'.jpeg',
        ];
        $card->update(['config' => $revision('a')]);
        $this->assertFalse(app(CardDelivery::class)->claim($previous, $platform, 'post'));

        Http::fake(['*' => Http::response(['retry_after' => 1], 429)]);
        $job = new DiscordPublishJob($card, $platform);
        $job->handle();
        $this->travel(1)->minute();
        $card->update(['config' => $revision('b')]);
        $job->handle();
        Http::assertSentCount(1);
        $this->assertDatabaseHas('social_delivery_claims', ['status' => 'rejected', 'attempts' => 1]);
    }

    public function test_queue_refusal_does_not_report_success_or_keep_a_lock(): void
    {
        $this->loginAsAdmin();
        $card = $this->card();
        $this->platform();
        config(['queue.default' => 'null']);
        $this->patch("/admin/social/cards/$card->id/platform")->assertSessionHas('flash_warning');
        config(['queue.default' => 'database']);
        $this->patch("/admin/social/cards/$card->id/platform")->assertSessionHas('flash_success');
        $this->assertDatabaseCount('jobs', 1);
    }

    public function test_conflicting_response_cannot_be_retried(): void
    {
        $card = $this->card();
        $p = $this->platform();
        $job = new DiscordPublishJob($card, $p);
        Http::fake(['*' => Http::response(['id' => '123', 'retry_after' => 1], 429)]);
        $job->handle();
        $this->travel(1)->hour();
        $job->handle();
        Http::assertSentCount(1);
        $this->assertDatabaseHas('social_delivery_claims', ['status' => 'unknown', 'retry_at' => null]);
    }

    public function test_worker_transport_error_stays_private_and_closed_on_queue_retry(): void
    {
        config(['queue.default' => 'database']);
        $card = $this->card();
        $this->platform();
        $calls = 0;
        Http::fake(function () use (&$calls) {
            ++$calls;

            throw new \Illuminate\Http\Client\ConnectionException('synthetic-sensitive-url');
        });
        app(CardDelivery::class)->schedule($card->id, 'publish');
        $work = fn () => Artisan::call('queue:work database --once --queue=highest --sleep=0 --tries=1');
        $work();
        $this->assertDatabaseHas('social_delivery_claims', ['status' => 'unknown']);
        $this->assertStringNotContainsString('synthetic-sensitive-url', DB::table('failed_jobs')->sole()->exception);
        Artisan::call('queue:retry all');
        $work();
        $this->assertSame(1, $calls);
    }

    public function test_invalid_success_body_and_invalid_wait_never_reopen_the_slot(): void
    {
        $p = $this->platform();
        Http::fakeSequence()->push([], 200)->push(['retry_after' => 'unknown'], 429);
        foreach (['unknown', 'rejected'] as $state) {
            $card = $this->card();
            $job = new DiscordPublishJob($card, $p);
            $job->handle();
            $this->travel(1)->hour();
            $job->handle();
            $this->assertDatabaseHas('social_delivery_claims', [
                'card_id' => $card->id, 'status' => $state, 'retry_at' => null, 'attempts' => 1,
            ]);
        }
        Http::assertSentCount(2);
    }

    public function test_preparation_failure_is_not_a_successful_post(): void
    {
        $p = $this->platform('facebook', ['user_id' => '1', 'access_token' => 'fake', 'pages_name' => 'demo']);
        $card = $this->card();
        Http::fakeSequence()->push(['error' => 'denied'], 403);
        $delivery = app(CardDelivery::class);
        $this->assertFalse($delivery->schedule($card->id, 'publish'));
        $this->assertFalse($delivery->schedule($card->id, 'publish'));
        Http::assertSentCount(1);
        $this->assertDatabaseHas('social_delivery_claims', [
            'platform_id' => $p->id, 'status' => 'rejected', 'http_status' => 403, 'retry_at' => null,
        ]);
        $this->loginAsAdmin();
        $this->get("/admin/social/cards/$card->id")->assertOk()->assertSee('HTTP 403')->assertSee('已停止重試');
    }

    public function test_exhausted_worker_failure_survives_queue_retry_without_another_request(): void
    {
        config(['queue.default' => 'database']);
        $card = $this->card();
        $this->platform();
        Http::fake(['*' => Http::response(['retry_after' => 10, 'message' => 'private-marker'], 429)]);
        app(CardDelivery::class)->schedule($card->id, 'publish');
        $work = fn () => Artisan::call('queue:work database --once --queue=highest --sleep=0 --tries=3');
        for ($i = 0; $i < 3; ++$i) {
            $work();
            $this->travel(12)->seconds();
        }
        $this->assertDatabaseCount('jobs', 0);
        $this->assertStringNotContainsString('private-marker', DB::table('failed_jobs')->sole()->exception);
        Artisan::call('queue:retry all');
        $work();
        Http::assertSentCount(3);
        $this->assertDatabaseHas('social_delivery_claims', ['status' => 'rejected', 'attempts' => 3, 'retry_at' => null]);
        $this->assertFalse(app(CardDelivery::class)->schedule($card->id, 'publish'));
    }
}
