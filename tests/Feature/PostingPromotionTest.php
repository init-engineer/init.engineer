<?php

namespace Tests\Feature;

use App\Domains\Auth\Models\User;
use App\Domains\Social\Services\Posting\PostingAttempt as Attempt;
use App\Domains\Social\Services\Posting\PostingDecision;
use App\Domains\Social\Services\Posting\PostingGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PostingPromotionTest extends TestCase
{
    private const COPY = '新朋友快來加入限時免費領取體驗禮物 ';

    private User $actor;
    private PostingGuard $guard;
    private int $nextId = 100;

    public function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        Http::preventStrayRequests();
        Notification::fake();
        Queue::fake();
        $this->actor = User::factory()->user()->create();
        $this->guard = app(PostingGuard::class);
        config(['posting_guard.rules.repeated_destination.mode' => 'enforce']);
    }

    private function submit(Attempt $attempt): PostingDecision
    {
        $result = $this->guard->run($this->actor, $attempt, fn () => $attempt->subjectId ?? ++$this->nextId);
        $this->assertFalse($result->decision->rejected());

        return $result->decision;
    }

    public static function sameTargets(): array
    {
        return [
            'path and query' => ['https://Offers.test/abc/?id=42&utm_source=first', 'http://offers.test/abc?id=42', 'offers.test/abc?utm_content=last&id=42'],
            'line' => ['LINE ID：@offer_123', 'Line: offer_123', "ＬＩＮＥ：of\u{200B}fer_123"],
            'telegram' => ['TG: @offer_123', 'telegram ID: offer_123', 'Telegram @offer_123'],
            'mail' => ['sales+offer@example.test', 'Sales+offer@example.test', 'sales+offer@example.test'],
            'phone' => ['0912-345-678', '+886 912 345 678', '0912345678'],
        ];
    }

    #[DataProvider('sameTargets')]
    public function test_third_distinct_card_and_later_are_held_with_only_actionable_signals(string $a, string $b, string $c): void
    {
        $this->assertSame([], $this->submit(Attempt::comment(self::COPY.$a, 1))->reviewReasons);
        $this->assertSame([], $this->submit(Attempt::comment(self::COPY.$b, 2, 'reply'))->reviewReasons);
        $attempt = Attempt::comment('新朋友快來加入限時免費領取體驗禮物哦！ '.$c, 3);
        $before = DB::table('social_posting_events')->count();
        $signals = $this->guard->inspect($this->actor, $attempt);
        $this->assertSame(['repeated_destination'], $signals->riskSignals);
        $this->assertSame($before, DB::table('social_posting_events')->count());
        $key = (string) Str::uuid();
        $write = function (PostingDecision $decision) {
            $this->assertSame(['repeated_destination'], $decision->reviewReasons);

            return 103;
        };
        $result = $this->guard->run($this->actor, $attempt, $write, $key);
        $this->assertSame(['repeated_destination'], $result->decision->reviewReasons);
        $replay = $this->guard->run($this->actor, $attempt, fn () => $this->fail('No second review.'), $key);
        $this->assertTrue($replay->replayed);
        $this->assertSame($result->decision->reviewReasons, $replay->decision->reviewReasons);
        $this->assertSame(['repeated_destination'], $this->submit(Attempt::post(self::COPY.$a))->reviewReasons);
        $stored = json_encode(DB::table('social_posting_events')->get(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        foreach ([self::COPY, $a, $b, $c, 'offer_123', 'offers.test', '0912345678', 'sales+offer', $key] as $value) {
            $this->assertStringNotContainsString($value, $stored);
        }
        Http::assertNothingSent();
        Notification::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_new_posts_are_distinct_and_editing_an_existing_card_cannot_inflate_the_count(): void
    {
        $text = self::COPY.'https://example.test/deal';
        $this->submit(Attempt::post('原來沒有連結'));
        foreach ([1, 2, 3] as $i) {
            $this->assertSame([], $this->submit(Attempt::post($text, editId: 101))->reviewReasons);
        }
        $this->assertSame([], $this->submit(Attempt::comment($text, 101))->reviewReasons);
        $this->assertSame([], $this->submit(Attempt::post($text))->reviewReasons);
        $this->assertSame(['repeated_destination'], $this->submit(Attempt::post($text))->reviewReasons);
        $this->assertSame(3, DB::table('social_posting_events')->where('kind', 'post')->count());
    }

    public function test_edit_adds_or_removes_a_destination_and_rechecks_without_charging_a_new_comment(): void
    {
        $text = self::COPY.'LINE ID: offer_123';
        $this->submit(Attempt::comment($text, 1));
        $this->submit(Attempt::comment($text, 2));
        $this->submit(Attempt::comment('純文字留言', 3));
        $edit = Attempt::comment($text, 3, editId: 103);
        $this->assertSame(['repeated_destination'], $this->submit($edit)->reviewReasons);
        $this->submit(Attempt::comment('連結已經移除', 2, editId: 102));
        $this->assertSame([], $this->submit($edit)->reviewReasons);
        $this->assertSame(2, DB::table('social_posting_events')->where('kind', 'signal_comment')->count());
        $this->assertSame(3, DB::table('social_posting_events')->where('kind', 'comment')->count());
    }

    public function test_ten_minute_window_and_account_isolation_are_independent_of_cleanup(): void
    {
        $text = self::COPY.'https://example.test/get';
        $this->submit(Attempt::comment($text, 1));
        $this->travel(1)->second();
        $this->submit(Attempt::comment($text, 2));
        $this->travel(598)->seconds();
        $third = Attempt::comment($text, 3);
        $other = User::factory()->user()->create();
        $this->assertSame([], $this->guard->inspect($other, $third)->riskSignals);
        $this->assertSame(['repeated_destination'], $this->guard->inspect($this->actor, $third)->riskSignals);
        $this->travel(1)->second();
        $this->assertSame([], $this->guard->inspect($this->actor, $third)->riskSignals);
        $this->assertSame([], $this->submit($third)->reviewReasons);
    }

    public static function nonMatches(): array
    {
        $a = 'https://example.test/a';
        $b = 'https://example.test/b';
        $c = 'https://example.test/c';

        return [
            'bare links' => [[$a, $a, $a]],
            'different paths' => [[self::COPY.$a, self::COPY.$b, self::COPY.$c]],
            'different queries' => [[self::COPY.$a.'?id=1', self::COPY.$a.'?id=2', self::COPY.$a.'?id=3']],
            'different handles' => [[self::COPY.'LINE: offer01', self::COPY.'LINE: offer02', self::COPY.'LINE: offer03']],
            'no common target' => [[self::COPY.$a, self::COPY.$b, self::COPY.$a.' '.$b]],
            'unrelated prose' => [['有關資料庫遷移的文件 '.$a, '我的帳號已經無法登入 '.$a, '前端畫面佈局需要修正 '.$a]],
            'same text only' => [array_fill(0, 3, self::COPY)],
            'server log' => [array_fill(0, 3, '2027-01-02 12:30:00 [INFO] GET '.$a.' connect failed')],
            'exception' => [array_fill(0, 3, 'RuntimeException: failed to fetch missing resource '.$a)],
            'error message' => [array_fill(0, 3, '錯誤訊息：連結伺服器失敗，請稍後重試 '.$a)],
            'http failure' => [array_fill(0, 3, '404 Not Found '.$a)],
            'log line' => [array_fill(0, 3, 'LOG: connection refused '.$a)],
            'code' => [array_fill(0, 3, 'const callbackEndpoint = "'.$a.'";')],
            'fenced code' => [array_fill(0, 3, "以下是我的測試內容\n\x60\x60\x60\n".self::COPY.$a."\n\x60\x60\x60")],
        ];
    }

    #[DataProvider('nonMatches')]
    public function test_protected_examples_do_not_trigger_review(array $messages): void
    {
        config(['posting_guard.rules.destination_burst.mode' => 'enforce', 'posting_guard.rules.bulk_promotion.mode' => 'enforce']);
        foreach ($messages as $i => $message) {
            $this->assertSame([], $this->submit(Attempt::comment($message, $i + 1))->reviewReasons);
        }
    }

    public function test_burst_and_single_bulk_promotion_require_solicitation_and_can_run_without_similarity(): void
    {
        config([
            'posting_guard.rules.repeated_destination.mode' => 'off',
            'posting_guard.rules.destination_burst.mode' => 'enforce',
            'posting_guard.rules.bulk_promotion.mode' => 'observe',
        ]);
        $links = ' https://example.test/a https://example.test/b https://example.test/c https://example.test/d';
        $this->assertSame([], $this->submit(Attempt::post('這裡有幾份不同的參考資料'.$links))->reviewReasons);
        foreach (['加入抽獎只要五分鐘', '快來領取限量好禮', '想報名的朋友看這邊', '聯絡我們購買商品'] as $i => $copy) {
            $this->assertSame([], $this->submit(Attempt::comment($copy.' https://example.test/a', $i + 1))->reviewReasons);
        }
        $result = $this->submit(Attempt::comment(self::COPY.$links, 5));
        $this->assertSame(['destination_burst'], $result->reviewReasons);
        $this->assertContains('bulk_promotion', $result->observed);
        config(['posting_guard.rules.bulk_promotion.mode' => 'enforce', 'posting_guard.rules.destination_burst.mode' => 'off']);
        $this->assertSame(['bulk_promotion'], $this->submit(Attempt::post(self::COPY.$links))->reviewReasons);
    }
}
