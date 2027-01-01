<?php

namespace Tests\Feature;

use App\Domains\Auth\Models\User;
use App\Domains\Social\Events\Cards\ArticleCreated;
use App\Domains\Social\Events\Cards\PictureCreated;
use App\Domains\Social\Jobs\Comments\FacebookCommentJob;
use App\Domains\Social\Jobs\Comments\FacebookCommentsJob;
use App\Domains\Social\Jobs\Publish\DiscordPublishJob;
use App\Domains\Social\Jobs\Publish\FacebookPublishJob;
use App\Domains\Social\Jobs\Push\FacebookPushCommentJob;
use App\Domains\Social\Models\Cards;
use App\Domains\Social\Models\ModerationCase;
use App\Domains\Social\Models\Platform;
use App\Domains\Social\Notifications\Frontend\PublishNotification;
use App\Domains\Social\Services\CardsService;
use App\Domains\Social\Services\Moderation\ModerationGate;
use App\Domains\Social\Services\Moderation\ReviewService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class SocialDeliveryTest extends TestCase
{
    private User $author;
    private Cards $card;
    private Platform $publish;
    private Platform $notify;

    public function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Notification::fake();
        Http::preventStrayRequests();
        $this->travelTo(now('Asia/Taipei')->addDays(30)->setTime(12, 0));
        $this->author = User::factory()->user()->create();
        $this->card = Cards::create([
            'model_type' => User::class, 'model_id' => $this->author->id,
            'content' => 'Synthetic post', 'active' => false,
        ]);
        $this->publish = $this->discord(Platform::ACTION_PUBLISH);
        $this->notify = $this->discord(Platform::ACTION_NOTIFICATION);
    }

    private function discord(string $action): Platform
    {
        return Platform::create([
            'name' => 'Synthetic ' . $action, 'type' => Platform::TYPE_DISCORD,
            'active' => true, 'action' => $action,
            'config' => ['webhook' => 'https://example.test/' . $action, 'discord_id' => '1', 'channel_id' => '2'],
        ]);
    }

    public function test_crowd_review_permits_a_notification_but_never_publication(): void
    {
        Http::fake(['https://example.test/notification*' => Http::response(['id' => '123'])]);
        $this->loginAsAdmin();
        $this->patchJson("/admin/social/cards/{$this->card->id}/platform")->assertForbidden();
        $this->card->sendPublishNotification();
        (new DiscordPublishJob($this->card, $this->publish))->handle();
        Notification::assertNothingSent();
        Http::assertNothingSent();
        Queue::assertNothingPushed();
        event(new PictureCreated($this->card));
        event(new ArticleCreated($this->card));
        Queue::assertPushed(DiscordPublishJob::class, 1);
        $job = Queue::pushed(DiscordPublishJob::class)->sole();
        $job->handle();
        unserialize(serialize($job))->handle();
        Http::assertSentCount(1);
        $this->assertSame($this->notify->id, $this->card->platformCards()->sole()->platform_id);
    }

    public function test_a_stale_job_cannot_publish_after_moderation_or_an_administrative_change(): void
    {
        $this->card->update(['active' => true]);
        $job = new DiscordPublishJob($this->card, $this->publish);
        $notice = new DiscordPublishJob($this->card, $this->notify);
        $case = app(ModerationGate::class)->hold($this->card, ['risk']);
        foreach (ModerationCase::RESTRICTED as $state) {
            $case->update(['state' => $state]);
            $job->handle();
            unserialize(serialize($notice))->handle();
            $this->card->sendPublishNotification();
            event(new ArticleCreated($this->card));
            $this->assertFalse($this->card->canBePublished());
        }
        $case->update(['state' => 'cleared']);
        $this->card->fresh()->update(['blockade' => true]);
        $job->handle();
        $this->card->fresh()->update(['blockade' => false, 'active' => false]);
        $job->handle();
        $this->card->fresh()->update(['active' => true]);
        $this->publish->fresh()->update(['active' => false]);
        $job->handle();
        $this->publish->fresh()->update(['active' => true, 'action' => Platform::ACTION_NOTIFICATION]);
        unserialize(serialize($job))->handle();
        $this->card->fresh()->delete();
        $notice->handle();
        Http::assertNothingSent();
        Notification::assertNothingSent();
        Queue::assertNothingPushed();
        $this->assertDatabaseCount('social_delivery_claims', 0);
    }

    public function test_suspension_on_a_different_post_stops_votes_from_publishing_and_blocks_schedules(): void
    {
        $other = $this->card->replicate();
        $other->save();
        $admin = $this->loginAsAdmin();
        $case = app(ModerationGate::class)->hold($other, ['risk']);
        $review = app(ReviewService::class);
        $token = $review->preview($case, $admin)->first()['token'];
        $review->decide($case, $admin, [$token], 'suspend', 'ad');
        $this->postJson("/api/social/cards/{$this->card->id}/voting/1")->assertForbidden();
        $this->patchJson("/admin/social/cards/{$this->card->id}/mark/1")->assertForbidden();
        $this->assertFalse($this->card->fresh()->active);
        $this->assertFalse($this->card->reviews()->exists());
        $this->card->update(['active' => true]);
        $this->card->sendPublishNotification();
        (new DiscordPublishJob($this->card, $this->publish))->handle();
        ob_start();
        try {
            foreach (['social:platform-card-notification', 'social:platform-card-publish'] as $command) {
                $this->assertSame(0, Artisan::call($command));
            }
        } finally {
            ob_end_clean();
        }
        Http::assertNothingSent();
        Queue::assertNothingPushed();
        Notification::assertNothingSent();
        $review->resolve($case->fresh()->action_id, $admin, 'mistake', true);
        $this->assertTrue($this->card->canBePublished());
        Queue::assertNothingPushed();
    }

    public function test_competing_approvals_and_reactivation_send_one_email_and_one_post(): void
    {
        Http::fake(['https://example.test/publish*' => Http::response(['id' => '123'])]);
        $this->loginAsAdmin();
        $path = "/api/social/cards/{$this->card->id}/voting/1";
        $this->postJson($path)->assertOk()->assertJsonPath('count.yes', 1);
        $this->actingAs(User::factory()->admin()->create())->postJson($path)
            ->assertOk()->assertJsonPath('count.yes', 2);
        $this->card->sendPublishNotification();
        Queue::assertPushed(DiscordPublishJob::class, 1);
        Notification::assertSentToTimes($this->card, PublishNotification::class, 1);
        $job = Queue::pushed(DiscordPublishJob::class)->sole();
        $job->handle();
        $service = app(CardsService::class);
        $service->mark($this->card, false);
        $service->mark($this->card, true);
        $this->card->platformCards()->sole()->delete();
        (new DiscordPublishJob($this->card, $this->publish))->handle();
        Http::assertSentCount(1);
        $this->assertDatabaseCount('social_delivery_claims', 2);
    }

    public function test_a_lost_acknowledgement_cannot_duplicate_a_remote_post(): void
    {
        $this->card->update(['active' => true]);
        $job = new DiscordPublishJob($this->card, $this->publish);
        $calls = 0;
        Http::fake(function () use (&$calls, $job) {
            ++$calls;
            if ($calls === 1) {
                // A second worker arrives while the first request is in flight.
                unserialize(serialize($job))->handle();
                throw new ConnectionException('Synthetic timeout');
            }

            return Http::response(['id' => 'unexpected']);
        });
        try {
            $job->handle();
            $this->fail('Expected the synthetic transport exception.');
        } catch (ConnectionException $e) {
            $this->assertSame('Synthetic timeout', $e->getMessage());
        }
        $job->handle();
        $this->loginAsAdmin();
        $this->patch("/admin/social/cards/{$this->card->id}/platform")->assertRedirect();
        Queue::assertNothingPushed();
        $this->assertSame(1, $calls);
        $this->assertDatabaseCount('social_delivery_claims', 1);
        $this->assertSame(0, $this->card->platformCards()->count());
    }

    public function test_an_intervening_hold_stops_delivery_after_a_preparatory_http_call(): void
    {
        $this->card->update(['active' => true]);
        $platform = $this->facebook();
        Http::fake(['https://graph.facebook.com/*' => function () {
            app(ModerationGate::class)->hold($this->card, ['risk']);

            return Http::response(['access_token' => 'synthetic']);
        }]);
        (new FacebookPublishJob($this->card, $platform))->handle();
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->method() === 'GET');
        $this->assertDatabaseCount('social_delivery_claims', 0);
    }

    public function test_promotion_and_fetch_require_an_active_visible_card_and_a_current_link(): void
    {
        $platform = $this->facebook();
        $link = $this->card->platformCards()->create([
            'platform_id' => $platform->id, 'platform_type' => $platform->type,
            'platform_string_id' => '123', 'active' => true,
        ]);
        $job = new FacebookPushCommentJob($platform, $link, 'Synthetic promotion');
        $job->handle();
        $this->card->update(['active' => true]);
        $case = app(ModerationGate::class)->hold($this->card, ['risk']);
        $job->handle();
        (new FacebookCommentsJob($platform, $link))->handle();
        (new FacebookCommentJob($platform, $link, '1', '123', 'synthetic'))->handle();
        $case->update(['state' => 'cleared']);
        $link->fresh()->update(['active' => false]);
        $job->handle();
        Http::assertNothingSent();
        Queue::assertNothingPushed();
        $link->fresh()->update(['active' => true]);
        Http::fake(['https://graph.facebook.com/*' => Http::response(['id' => '123'])]);
        $job->handle();
        $job->handle();
        Http::assertSentCount(1);
        $this->assertStringNotContainsString('Synthetic', DB::table('social_delivery_claims')->sole()->purpose);
    }

    private function facebook(): Platform
    {
        return Platform::create([
            'name' => 'Synthetic Facebook', 'type' => Platform::TYPE_FACEBOOK,
            'action' => Platform::ACTION_PUBLISH, 'active' => true,
            'config' => ['user_id' => '1', 'access_token' => 'synthetic', 'pages_name' => 'synthetic'],
        ]);
    }

    public function test_two_processes_approve_and_deliver_one_time(): void
    {
        $file = storage_path('framework/testing/publication-'.Str::uuid().'.sqlite');
        touch($file);
        $env = [
            'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)), 'APP_ENV' => 'testing',
            'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $file, 'DATABASE_URL' => false, 'DB_URL' => false,
            'CACHE_DRIVER' => 'array', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array',
            'MAIL_MAILER' => 'array', 'QUEUE_CONNECTION' => 'sync', 'LOG_CHANNEL' => 'null',
        ];
        $processes = [];
        $worker = fn ($step) => new Process([PHP_BINARY, 'tests/Fixtures/publication-worker.php', $step], base_path(), $env);
        try {
            $worker('prepare')->mustRun();
            foreach (['0', '1'] as $index) {
                $process = $worker($index);
                $process->setTimeout(20)->start();
                $processes[] = $process;
            }
            $totals = [0, 0, 0];
            foreach ($processes as $process) {
                $this->assertSame(0, $process->wait(), $process->getErrorOutput().$process->getOutput());
                foreach (json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR) as $key => $count) {
                    $totals[$key] += $count;
                }
            }
            $this->assertSame([1, 1, 1], $totals, 'One approval email, one queued job and one HTTP request');
        } finally {
            foreach ($processes as $process) {
                $process->stop();
            }
            foreach ([$file, $file.'.0', $file.'.1', $file.'.go0', $file.'.go1'] as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
        }
    }
}
