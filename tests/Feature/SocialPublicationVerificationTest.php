<?php

namespace Tests\Feature;

use App\Domains\Auth\Models\User;
use App\Domains\Social\Events\Cards\ArticleCreated;
use App\Domains\Social\Events\Cards\PictureCreated;
use App\Domains\Social\Jobs\Publish\BskyPublishJob;
use App\Domains\Social\Jobs\Publish\DiscordPublishJob;
use App\Domains\Social\Jobs\Publish\FacebookPublishJob;
use App\Domains\Social\Jobs\Publish\PlurkPublishJob;
use App\Domains\Social\Jobs\Publish\TelegramPublishJob;
use App\Domains\Social\Jobs\Publish\TumblrPublishJob;
use App\Domains\Social\Jobs\Publish\TwitterPublishJob;
use App\Domains\Social\Jobs\Push\FacebookPushCommentJob;
use App\Domains\Social\Jobs\Push\PlurkPushCommentJob;
use App\Domains\Social\Jobs\Push\TwitterPushCommentJob;
use App\Domains\Social\Models\Cards;
use App\Domains\Social\Models\Platform;
use App\Domains\Social\Notifications\Frontend\PublishNotification;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class SocialPublicationVerificationTest extends TestCase
{
    private User $author;
    private Cards $card;

    public function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Notification::fake();
        Queue::fake();
        // Keep seeded posts outside both scheduling windows and avoid quiet hours.
        $this->travelTo(now('Asia/Taipei')->addDays(30)->setTime(12, 0));
        $this->author = User::factory()->user()->unconfirmed()->create();
        $this->card = Cards::create([
            'model_type' => User::class, 'model_id' => $this->author->id,
            'content' => 'Synthetic pending submission', 'active' => false,
        ]);
    }

    public function test_admin_approval_and_manual_dispatch_check_the_author_before_writing(): void
    {
        $this->platform(Platform::ACTION_NOTIFICATION);
        $this->platform(Platform::ACTION_PUBLISH);
        $this->loginAsAdmin();
        $path = "/api/social/cards/{$this->card->id}/voting/1";
        $this->postJson($path)->assertForbidden()->assertJsonStructure(['message']);
        foreach (['platform', 'notification', 'mark/1'] as $action) {
            $this->patchJson("/admin/social/cards/{$this->card->id}/$action")->assertForbidden();
        }
        event(new ArticleCreated($this->card));
        event(new PictureCreated($this->card));
        $this->assertFalse($this->card->fresh()->isActive());
        $this->assertFalse($this->card->reviews()->exists());
        Notification::assertNothingSent();
        Queue::assertNothingPushed();

        $this->author->markEmailAsVerified();
        $this->postJson($path)->assertOk()->assertJsonPath('count.yes', 1);
        $this->assertTrue($this->card->fresh()->isActive());
        Notification::assertSentToTimes($this->card, PublishNotification::class, 1);
        Queue::assertPushed(FacebookPublishJob::class, 1);
    }

    public function test_votes_still_count_but_scheduled_approval_waits_for_verification(): void
    {
        $this->platform(Platform::ACTION_PUBLISH);
        foreach (User::factory()->user()->count(10)->create() as $voter) {
            $this->actingAs($voter)->postJson("/api/social/cards/{$this->card->id}/voting/1")->assertOk();
        }
        $this->assertSame(10, $this->card->reviews()->count());
        $this->runCommand('social:reviews-publish');
        $this->assertFalse($this->card->fresh()->isActive());
        Notification::assertNothingSent();
        Queue::assertNothingPushed();

        $this->author->markEmailAsVerified();
        $this->runCommand('social:reviews-publish');
        $this->assertTrue($this->card->fresh()->isActive());
        Queue::assertPushed(FacebookPublishJob::class, 1);
        Notification::assertSentToTimes($this->card, PublishNotification::class, 1);
    }

    public function test_quiet_hours_defer_review_without_failing_the_command(): void
    {
        $this->preparePassingReview();
        $this->travelTo(now()->setTime(21, 0));
        $this->assertReviewDeferred();
        $this->travelTo(now()->addDay()->setTime(9, 59, 59));
        $this->assertReviewDeferred();

        $this->travel(1)->second();
        $this->runCommand('social:reviews-publish');
        $this->assertTrue($this->card->fresh()->isActive());
        Notification::assertSentToTimes($this->card, PublishNotification::class, 1);
        Queue::assertPushed(FacebookPublishJob::class, 1);
    }

    public function test_recent_publication_defers_review_through_the_full_cooldown_without_failing(): void
    {
        $this->preparePassingReview();
        Cards::create([
            'model_type' => User::class, 'model_id' => $this->author->id,
            'content' => 'Recently approved', 'active' => true,
        ]);
        $this->travel(120)->minutes();
        $this->assertReviewDeferred();

        $this->travel(1)->second();
        $this->runCommand('social:reviews-publish');
        $this->runCommand('social:reviews-publish');
        $this->assertTrue($this->card->fresh()->isActive());
        $this->assertSame(10, $this->card->reviews()->count());
        Notification::assertSentToTimes($this->card, PublishNotification::class, 1);
        Queue::assertPushed(FacebookPublishJob::class, 1);
    }

    private function preparePassingReview(): void
    {
        $this->platform(Platform::ACTION_PUBLISH);
        $this->author->markEmailAsVerified();
        foreach (User::factory()->user()->count(10)->create() as $voter) {
            $this->card->reviews()->create(['model_type' => User::class, 'model_id' => $voter->id, 'point' => 1]);
        }
    }

    private function assertReviewDeferred(): void
    {
        $this->runCommand('social:reviews-publish');
        $this->assertFalse($this->card->fresh()->isActive());
        Notification::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_scheduled_notification_and_republication_skip_unverified_authors(): void
    {
        $this->card->update(['active' => true]);
        foreach ([Platform::ACTION_PUBLISH, Platform::ACTION_NOTIFICATION] as $action) {
            $platform = $this->platform($action);
            $link = Cards::firstOrFail()->platformCards()->create([
                'platform_id' => $platform->id, 'platform_type' => $platform->type,
            ]);
            $link->forceFill(['created_at' => now()->subDay(), 'updated_at' => now()->subDay()])->save();
        }

        $this->runCommand('social:platform-card-notification');
        $this->runCommand('social:platform-card-publish');
        Queue::assertNothingPushed();
        $this->author->markEmailAsVerified();
        $this->runCommand('social:platform-card-notification');
        $this->runCommand('social:platform-card-publish');
        Queue::assertPushed(FacebookPublishJob::class, 2);
    }

    public function test_workers_recheck_an_address_changed_after_queueing_before_any_delivery(): void
    {
        $this->author->markEmailAsVerified();
        $this->card->update(['active' => true]);
        $this->card->load('model');
        $platform = $this->platform(Platform::ACTION_PUBLISH);
        $link = $this->card->platformCards()->create([
            'platform_id' => $platform->id, 'platform_type' => $platform->type,
        ]);
        $discord = Platform::create([
            'name' => 'Fake delivery', 'type' => Platform::TYPE_DISCORD, 'active' => true,
            'action' => Platform::ACTION_PUBLISH,
            'config' => ['webhook' => 'https://example.test/notify', 'discord_id' => '1', 'channel_id' => '2'],
        ]);
        Http::fake(['https://example.test/*' => Http::response(['id' => '123'])]);
        $job = new DiscordPublishJob($this->card, $discord);
        $this->author->update(['email' => 'changed@example.test']);
        $logCount = DB::table('activity_log')->count();
        $job->handle();
        foreach ([BskyPublishJob::class, FacebookPublishJob::class, PlurkPublishJob::class,
            TelegramPublishJob::class, TumblrPublishJob::class, TwitterPublishJob::class] as $class) {
            (new $class($this->card, $platform))->handle();
        }
        foreach ([FacebookPushCommentJob::class, PlurkPushCommentJob::class, TwitterPushCommentJob::class] as $class) {
            (new $class($platform, $link, 'Test message'))->handle();
        }
        Http::assertNothingSent();
        Queue::assertNothingPushed();
        $this->assertDatabaseCount('activity_log', $logCount);
        $this->assertSame(1, $this->card->platformCards()->count());

        $this->author->markEmailAsVerified();
        $job->handle();
        Http::assertSentCount(1);
        $this->assertTrue($this->card->platformCards()->where('platform_id', $discord->id)->exists());
    }

    private function platform(string $action): Platform
    {
        return Platform::create([
            'name' => 'Test '.$action, 'type' => Platform::TYPE_FACEBOOK, 'action' => $action, 'active' => true,
        ]);
    }

    private function runCommand(string $command): void
    {
        // These legacy commands echo their progress directly.
        ob_start();
        try {
            $this->assertSame(0, Artisan::call($command));
        } finally {
            ob_end_clean();
        }
    }
}
