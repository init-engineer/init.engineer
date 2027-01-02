<?php

namespace Tests\Feature;

use App\Domains\Auth\Models\User;
use App\Domains\Social\Jobs\Publish\PlurkPublishJob;
use App\Domains\Social\Models\Cards;
use App\Domains\Social\Models\Platform;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PlatformScheduleTest extends TestCase
{
    private Cards $card;

    public function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->travelTo(now('Asia/Taipei')->addDays(30)->setTime(10, 0));
        Platform::query()->update(['active' => false]);
        $this->card = Cards::create([
            'model_type' => User::class, 'model_id' => User::factory()->user()->create()->id,
            'content' => 'Synthetic', 'active' => true, 'picture' => ['local' => 'private/cards/test.jpg'],
        ]);
    }

    public static function actions(): array
    {
        return [['publish'], ['notification']];
    }

    private function runPlatform(string $action): int
    {
        ob_start();
        try {
            return Artisan::call("social:platform-card-$action");
        } finally {
            ob_end_clean();
        }
    }

    #[DataProvider('actions')]
    public function test_quiet_hours_queue_failure_and_reentry(string $action): void
    {
        Platform::create([
            'name' => 'Synthetic', 'type' => 'discord', 'action' => $action, 'active' => true,
            'config' => ['webhook' => 'https://example.test', 'channel_id' => '1', 'discord_id' => '2'],
        ]);
        config(['queue.default' => 'null']);
        $ten = now('Asia/Taipei');
        foreach ([9, 21] as $hour) {
            $this->travelTo($ten->copy()->setTime($hour, 0));
            $this->assertSame(0, $this->runPlatform($action));
            $this->assertStringContainsString('勿擾', Artisan::output());
        }
        $this->travelTo($ten);
        $this->assertSame(1, $this->runPlatform($action));
        $this->assertDatabaseCount('social_delivery_claims', 0);
        config(['queue.default' => 'database']);
        $this->assertSame(0, $this->runPlatform($action));
        $this->card->replicate()->save();
        $this->assertSame(0, $this->runPlatform($action));
        $this->assertDatabaseCount('jobs', 1);
        Http::assertNothingSent();
    }

    public static function badUploads(): array
    {
        return [
            'missing' => [[]], 'empty' => [['full' => '']], 'null' => [['full' => null]],
            'integer' => [['full' => 123]], 'array' => [['full' => []]], 'boolean' => [['full' => true]],
            'malformed' => [['full' => 'invalid']], 'timeout' => [null],
            'http error' => [['full' => 'https://example.test/photo.jpg'], 503],
        ];
    }

    private function plurk(bool $fakeQueue = true): PlurkPublishJob
    {
        if ($fakeQueue) {
            Queue::fake();
        }
        Storage::fake('local')->put('private/cards/test.jpg', 'synthetic');
        $platform = Platform::create([
            'name' => 'Synthetic', 'type' => 'plurk', 'action' => 'publish', 'active' => true,
            'config' => array_fill_keys(['consumer_app_key', 'consumer_app_secret', 'access_token', 'access_token_secret'], 'fake'),
        ]);

        return new PlurkPublishJob($this->card, $platform);
    }

    public function test_failed_worker_cannot_replay_an_unconfirmed_plurk_upload(): void
    {
        config(['queue.default' => 'database']);
        $this->plurk(fakeQueue: false);
        Http::fake(['*' => Http::response(['error' => 'synthetic-marker'], 200)]);
        $this->assertSame(0, $this->runPlatform('publish'));
        $work = fn () => Artisan::call('queue:work database --once --queue=highest --sleep=0 --tries=1');
        $work();
        $failure = DB::table('failed_jobs')->sole();
        $this->assertStringNotContainsString('synthetic-marker', $failure->exception);
        $this->assertDatabaseHas('social_delivery_claims', [
            'status' => 'unknown', 'http_status' => 200, 'attempts' => 1, 'retry_at' => null,
        ]);
        Artisan::call('queue:retry', ['id' => [$failure->uuid]]);
        $this->assertDatabaseCount('jobs', 1);
        $work();
        $this->assertSame(0, $this->runPlatform('publish'));
        $this->assertDatabaseCount('jobs', 0);
        Http::assertSentCount(1);
    }

    #[DataProvider('badUploads')]
    public function test_plurk_does_not_replay_unconfirmed_upload(?array $body, int $status = 200): void
    {
        $job = $this->plurk();
        $calls = 0;
        Http::fake(function () use (&$calls, $body, $status) {
            ++$calls;

            return $body === null ? throw new ConnectionException('Synthetic') : Http::response($body, $status);
        });
        try {
            $job->handle();
        } catch (ConnectionException) {
            $this->assertNull($body);
        }
        unserialize(serialize($job))->handle();
        $this->assertSame(1, $calls);
        $this->assertDatabaseHas('social_delivery_claims', ['status' => 'unknown', 'attempts' => 1, 'retry_at' => null]);
        $this->assertSame(0, $this->card->platformCards()->count());
        Queue::assertNothingPushed();
    }

    public function test_lost_plurk_post_response_does_not_repeat_either_write(): void
    {
        $job = $this->plurk();
        $requests = [];
        Http::fake(function ($request) use (&$requests) {
            $requests[] = basename(parse_url($request->url(), PHP_URL_PATH));
            if (count($requests) === 1) {
                return Http::response(['full' => 'https://example.test/image.jpg']);
            }

            throw new ConnectionException('Synthetic timeout');
        });
        try {
            $job->handle();
            $this->fail('Expected the synthetic timeout.');
        } catch (ConnectionException $exception) {
            $this->assertSame('Synthetic timeout', $exception->getMessage());
        }
        $this->travel(3)->hours();
        unserialize(serialize($job))->handle();
        $this->assertSame(0, $this->runPlatform('publish'));
        $this->assertSame(['uploadPicture', 'plurkAdd'], $requests);
        $this->assertDatabaseHas('social_delivery_claims', [
            'status' => 'unknown', 'attempts' => 1, 'retry_at' => null,
        ]);
        $this->assertSame(0, $this->card->platformCards()->count());
        Queue::assertNothingPushed();
    }

    public function test_plurk_rechecks_card_after_upload(): void
    {
        $job = $this->plurk();
        Http::fake(function () {
            $this->card->update(['blockade' => true]);

            return Http::response(['full' => 'https://example.test/test.jpg']);
        });
        $job->handle();
        Http::assertSentCount(1);
        $this->assertSame('unknown', DB::table('social_delivery_claims')->sole()->status);
        Queue::assertNothingPushed();
    }

    public function test_only_a_refused_upload_can_restart_the_entire_plurk_job(): void
    {
        $job = $this->plurk();
        Http::fakeSequence()
            ->push([], 429)
            ->push(['full' => 'https://example.test/test.jpg'])
            ->push([], 429);
        $job->handle();
        $this->travel(2)->minutes();
        $job->handle();
        $this->travel(2)->minutes();
        $job->handle();
        Http::assertSentCount(3);
        $this->assertDatabaseHas('social_delivery_claims', [
            'status' => 'rejected', 'http_status' => 429, 'attempts' => 2, 'retry_at' => null,
        ]);
        $this->assertSame(0, $this->card->platformCards()->count());
        Queue::assertNothingPushed();
    }
}
