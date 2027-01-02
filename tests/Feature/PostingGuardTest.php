<?php

namespace Tests\Feature;

use App\Domains\Auth\Models\User;
use App\Domains\Auth\Notifications\Frontend\VerifyEmail;
use App\Domains\Social\Models\Cards;
use App\Domains\Social\Services\CardsService;
use App\Domains\Social\Services\CommentsService;
use App\Domains\Social\Services\Posting\PostingAttempt as Attempt;
use App\Domains\Social\Services\Posting\PostingGuard;
use App\Domains\Social\Services\Posting\PostingResult;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class PostingGuardTest extends TestCase
{
    private User $actor;
    private PostingGuard $guard;
    private int $writes = 0;

    public function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        Notification::fake();
        $this->travelTo(now()->setDate(2027, 1, 2)->startOfDay());
        $this->actor = User::factory()->user()->unconfirmed()->create();
        $this->guard = app(PostingGuard::class);
    }

    private function mode(string $mode, string ...$rules): void
    {
        foreach ($rules ?: array_keys(config('posting_guard.rules')) as $name) {
            config(["posting_guard.rules.$name.mode" => $mode]);
        }
    }

    private function send(Attempt $attempt, ?string $key = null): PostingResult
    {
        return $this->guard->run($this->actor, $attempt, function () use ($attempt) {
            $this->writes++;

            return $attempt->subjectId ?? $this->writes;
        }, $key);
    }

    public function test_default_observation_never_escalates_or_changes_the_write(): void
    {
        $rules = config('posting_guard.rules');
        $this->assertSame('enforce', $rules['repeated_reply']['mode']);
        unset($rules['repeated_reply']);
        $this->assertSame(['observe'], array_values(array_unique(array_column($rules, 'mode'))));
        $this->travel(8)->days();
        $attempt = Attempt::comment('立即加入限時免費優惠方案 https://example.test/offer', 101);
        $this->send($attempt);
        $second = $this->send($attempt)->decision;
        $this->assertEqualsCanonicalizing(['comment_gap', 'duplicate_comment'], $second->observed);
        $this->assertSame([], $second->riskSignals);
        $this->assertNull($second->rejection());
        $this->assertSame(1, Cache::get('posting:2027-01-10:observe:duplicate_comment'));
        $this->send(Attempt::comment($attempt->text, 102));
        $third = $this->send(Attempt::comment($attempt->text, 103))->decision;
        $this->assertContains('repeated_destination', $third->observed);
        $this->assertSame([], $third->reviewReasons);
        $this->assertSame([], $third->riskSignals);
        $this->assertSame(4, $this->writes);
        Notification::assertNothingSent();
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_disabled_rules_and_inspection_leave_no_state(): void
    {
        $this->mode('off');
        $attempt = Attempt::comment('限時免費領取禮物 LINE ID: sampleuser', 1);
        $this->assertFalse($this->guard->inspect($this->actor, $attempt)->rejected());
        $this->send($attempt);
        $this->assertSame([], $this->send($attempt)->decision->observed);
        $this->assertDatabaseCount('social_posting_events', 0);
        $this->assertSame(2, $this->writes);
    }

    public function test_missing_observation_storage_cannot_block_or_repeat_a_write_or_hide_an_application_error(): void
    {
        // Simulate an unavailable observer without DDL committing the MySQL test transaction.
        DB::connection()->beforeExecuting(static function ($sql) {
            if (str_contains($sql, 'social_posting_events')) {
                throw new RuntimeException('Observer unavailable');
            }
        });
        $attempt = Attempt::comment('既有留言不受影響', 2);
        $this->assertFalse($this->guard->inspect($this->actor, $attempt)->rejected());
        $this->assertSame(1, $this->send($attempt)->id);
        $this->assertSame(1, $this->writes);
        $this->expectExceptionMessage('Real write failure');
        $this->guard->run($this->actor, $attempt, fn () => throw new RuntimeException('Real write failure'));
    }

    public function test_new_account_uses_shared_article_and_picture_windows_and_rejected_attempts_do_not_charge(): void
    {
        $this->mode('enforce');
        $this->send(Attempt::post('第一篇投稿'));
        $this->send(Attempt::post('第二篇投稿', hash('sha256', 'image')));
        $key = (string) Str::uuid();
        $next = Attempt::post('第三篇投稿');
        $response = $this->send($next, $key)->decision->rejection();
        $this->assertSame(429, $response->getStatusCode());
        $this->assertSame('3600', $response->headers->get('Retry-After'));
        $this->assertSame(3600, $response->getData()->retry_after);
        $this->assertTrue($response->getData()->preserve_input);
        $this->assertStringContainsString('秒後再試', $response->getData()->message);
        $this->assertStringNotContainsString('new_post_hour', $response->getContent());
        $this->travel(3599)->seconds();
        $this->assertSame(1, $this->send($next, $key)->decision->retryAfter);
        $this->travel(1)->second();
        $this->assertSame(3, $this->send($next, $key)->id);
        $this->send(Attempt::post('第四篇投稿'));
        $this->travel(1)->hour();
        $this->send(Attempt::post('第五篇投稿'));
        $this->assertSame(22 * 3600, $this->send(Attempt::post('第六篇投稿'))->decision->retryAfter);
        $this->assertSame(5, $this->writes);
        $this->assertSame(5, DB::table('social_posting_events')->where('kind', 'post')->count());
    }

    public function test_24_hour_transition_caps_retry_and_carries_successes_into_the_regular_window(): void
    {
        $this->mode('enforce');
        $this->travel(86399)->seconds();
        $this->send(Attempt::post('A'));
        $this->send(Attempt::post('B'));
        $this->assertSame(1, $this->send(Attempt::post('C'))->decision->retryAfter);
        $this->travel(1)->second();
        foreach (['C', 'D', 'E'] as $text) {
            $this->assertFalse($this->send(Attempt::post($text))->decision->rejected());
        }
        $this->assertSame(3599, $this->send(Attempt::post('F'))->decision->retryAfter);
        $this->assertSame(5, $this->writes);
    }

    public function test_regular_rolling_day_and_hour_at_a_frozen_clock(): void
    {
        $this->mode('enforce');
        $this->travel(1)->day();
        for ($hour = 0; $hour < 3; $hour++) {
            for ($i = 0; $i < 5; $i++) {
                $this->assertFalse($this->send(Attempt::post("$hour-$i"))->decision->rejected());
            }
            $this->assertTrue($this->send(Attempt::post('超過上限'))->decision->rejected());
            $this->travel(1)->hour();
        }
        $this->assertSame(21 * 3600, $this->send(Attempt::post('滾動日'))->decision->retryAfter);
        $this->travel(21)->hours();
        $this->assertSame(16, $this->send(Attempt::post('滾動日'))->id);
    }

    public static function commentLimits(): array
    {
        return [[0, 5, 15], [24, 15, 5]];
    }

    #[DataProvider('commentLimits')]
    public function test_comments_and_replies_share_the_same_gap_and_volume(int $age, int $limit, int $gap): void
    {
        $this->mode('enforce');
        $this->travel($age)->hours();
        for ($i = 0; $i < $limit; $i++) {
            $attempt = Attempt::comment("測試留言 $i", 100 + $i, $i % 2 ? 'parent' : null);
            $this->assertFalse($this->send($attempt)->decision->rejected());
            if ($i === 0) {
                $this->travel(1)->microsecond();
                $this->assertSame($gap, $this->send(Attempt::comment('其他留言', 99, 'reply'))->decision->retryAfter);
                $this->travel(-1)->microsecond();
            }
            $this->travel($gap)->seconds();
        }
        $next = Attempt::comment('下一則留言', 3);
        $wait = 300 - $limit * $gap;
        $this->assertSame($wait, $this->send($next)->decision->retryAfter);
        $this->travel($wait)->seconds();
        $this->assertSame($limit + 1, $this->send($next)->id);
    }

    public function test_mode_is_per_rule_and_account_identity_is_independent_of_channel_or_display(): void
    {
        $this->mode('enforce', 'comment_gap');
        $this->mode('off', 'duplicate_comment');
        $attempt = Attempt::comment('同樣的匿名留言', 7);
        $this->send($attempt);
        $second = $this->guard->run($this->actor->fresh(), $attempt, fn () => $this->fail('Must not write.'));
        $this->assertSame(['new_comment_gap'], $second->decision->observed);
        $this->assertSame(['comment_gap'], $second->decision->riskSignals);
        $this->assertSame(5, $second->decision->retryAfter);
        $other = User::factory()->user()->create();
        $this->assertSame(12, $this->guard->run($other, $attempt, fn () => 12)->id);
        $this->travel(5)->seconds();
        $this->assertSame(2, $this->send($attempt)->id);
    }

    public function test_web_and_api_share_the_same_account_limit_without_blocking_a_shared_address(): void
    {
        $this->mode('enforce', 'new_post_hour');
        $handler = function (Request $request) {
            $result = $this->guard->run($request->user(), Attempt::post($request->input('content')), fn () => ++$this->writes);

            return $result->decision->rejection() ?? response()->json(['id' => $result->id]);
        };
        foreach (['web', 'api'] as $channel) {
            Route::post("/posting-test/$channel", $handler)->middleware([$channel, 'auth']);
        }
        $this->actingAs($this->actor)->post('/posting-test/web', ['content' => '匿名投稿甲'])->assertOk();
        $this->postJson('/posting-test/api', ['content' => '匿名投稿乙'])->assertOk();
        $this->postJson('/posting-test/api', ['content' => '匿名投稿丙 private@example.test'])
            ->assertStatus(429)->assertHeader('Retry-After', '3600')->assertJsonPath('preserve_input', true)
            ->assertDontSee('private@example.test')->assertDontSee('new_post_hour');
        $this->actingAs(User::factory()->user()->create())->post('/posting-test/web', ['content' => '匿名投稿丁'])->assertOk();
        $this->assertSame(3, $this->writes);
    }

    public function test_operation_receipts_are_scoped_to_the_account_and_expire_at_the_boundary(): void
    {
        $key = (string) Str::uuid();
        $attempt = Attempt::comment('保留原本的操作識別碼', 11);
        $this->assertSame(1, $this->send($attempt, $key)->id);
        $other = User::factory()->user()->create();
        $this->assertSame(5, $this->guard->run($other, $attempt, fn () => 5, $key)->id);
        $this->travel(599)->seconds();
        $this->assertTrue($this->send($attempt, $key)->replayed);
        $this->travel(1)->second();
        $this->assertSame(2, $this->send($attempt, $key)->id);
    }

    public function test_short_duplicates_are_scoped_to_card_reply_and_media_and_do_not_extend_the_window(): void
    {
        $this->mode('enforce', 'duplicate_comment', 'duplicate_post');
        $attempt = Attempt::comment('測試 相同留言', 9);
        $this->send($attempt);
        $this->assertSame(30, $this->send(Attempt::comment("  測試\t 相同留言 ", 9))->decision->retryAfter);
        $this->assertSame(2, $this->send(Attempt::comment($attempt->text, 9, 'parent'))->id);
        $this->assertSame(3, $this->send(Attempt::comment($attempt->text, 10))->id);
        $this->send(Attempt::post('相同投稿'));
        $this->assertSame(30, $this->send(Attempt::post('相同投稿'))->decision->retryAfter);
        $this->assertSame(5, $this->send(Attempt::post('相同投稿', hash('sha256', 'picture')))->id);
        $this->travel(29)->seconds();
        $this->assertSame(1, $this->send($attempt)->decision->retryAfter);
        $this->travel(1)->second();
        $this->assertSame(6, $this->send($attempt)->id);
    }

    public function test_resend_only_counts_successful_operations_and_preserves_the_existing_throttle(): void
    {
        $this->mode('enforce', 'resend_hour');
        $write = function () {
            $this->actor->sendEmailVerificationNotification();

            return 0;
        };
        $run = fn ($key = null) => $this->guard->run($this->actor, Attempt::resend(), $write, $key);
        $key = (string) Str::uuid();
        $run($key);
        $this->assertTrue($run($key)->replayed);
        $run();
        $run();
        $this->assertSame(3600, $run()->decision->retryAfter);
        $this->travel(1)->hour();
        $this->assertFalse($run()->decision->rejected());
        Notification::assertSentToTimes($this->actor, VerifyEmail::class, 4);
        $route = app('router')->getRoutes()->getByName('frontend.auth.verification.resend');
        $this->assertContains('throttle:6,1', $route->gatherMiddleware());
    }

    public function test_rollback_retry_and_receipt_replay_wrap_real_local_service_writes(): void
    {
        $this->mode('enforce');
        $key = (string) Str::uuid();
        $attempt = Attempt::post('測試操作失敗以及重試');
        $write = fn () => app(CardsService::class)->store([
            'model_id' => $this->actor->id, 'content' => $attempt->text,
            'config' => ['type' => 'article'], 'picture' => [], 'ip_address' => null, 'user_agent' => null,
        ])->id;
        $before = Cards::count();
        try {
            $this->guard->run($this->actor, $attempt, function () use ($write) {
                $write();
                throw new RuntimeException('Failed local write');
            }, $key);
            $this->fail('The exception should propagate.');
        } catch (RuntimeException $e) {
            $this->assertSame('Failed local write', $e->getMessage());
        }
        $this->assertSame($before, Cards::count());
        $this->assertDatabaseCount('social_posting_events', 0);
        $first = $this->guard->run($this->actor, $attempt, $write, $key);
        $again = $this->guard->run($this->actor->fresh(), $attempt, $write, $key);
        $this->assertTrue($again->replayed);
        $this->assertSame($first->id, $again->id);
        $this->assertSame($before + 1, Cards::count());
        $this->assertSame(409, $this->send(Attempt::post('不同內容'), $key)->decision->rejection()->getStatusCode());
        $comment = Attempt::comment('匿名測試留言', $first->id);
        $save = fn () => app(CommentsService::class)->store(['card_id' => $first->id, 'comments' => $comment->text])->id;
        $id = (string) Str::uuid();
        $this->guard->run($this->actor, $comment, $save, $id);
        $this->assertTrue($this->guard->run($this->actor, $comment, $save, $id)->replayed);
        $this->assertSame(1, Cards::findOrFail($first->id)->comments()->count());
        $this->assertSame(2, DB::table('social_posting_events')->whereIn('kind', ['post', 'comment'])->count());
    }

    public function test_purge_and_reversible_schema_do_not_touch_existing_records(): void
    {
        $this->send(Attempt::post('限時免費加入聯絡我們 https://example.test/promo'), (string) Str::uuid());
        $this->assertDatabaseCount('social_posting_events', 4);
        $this->travel(30)->seconds();
        $this->assertSame(1, PostingGuard::prune());
        $this->travel(570)->seconds();
        $this->assertSame(2, PostingGuard::prune());
        $this->assertDatabaseCount('social_posting_events', 1);
        $this->travel(1)->day();
        $this->assertSame(1, PostingGuard::prune());
        $migration = require database_path('migrations/2027_01_02_000149_create_social_posting_events.php');
        $migration->down();
        $this->assertFalse(Schema::hasTable('social_posting_events'));
        $this->assertTrue($this->actor->fresh()->is($this->actor));
        $migration->up();
        $this->assertDatabaseCount('social_posting_events', 0);
    }
}
