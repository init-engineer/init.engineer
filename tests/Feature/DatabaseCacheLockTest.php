<?php

namespace Tests\Feature;

use App\Domains\Auth\Models\User;
use App\Domains\Social\Jobs\Publish\FacebookPublishJob;
use App\Domains\Social\Jobs\Publish\PlurkPublishJob;
use App\Domains\Social\Models\Cards;
use App\Domains\Social\Models\Platform;
use Illuminate\Bus\UniqueLock;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DatabaseCacheLockTest extends TestCase
{
    public function test_upgrade_uses_the_configured_lock_store_and_preserves_an_existing_owner(): void
    {
        config([
            'database.connections.values' => ['driver' => 'sqlite', 'database' => ':memory:'],
            'database.connections.locks' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => 'site_'],
            'cache.stores.database.connection' => 'values',
            'cache.stores.database.lock_connection' => 'locks',
            'cache.stores.database.lock_table' => 'mutexes',
            'cache.stores.database.prefix' => 'test_',
        ]);
        $migration = require database_path('migrations/2027_01_02_000177_create_database_cache_locks.php');
        $migration->up();
        $this->assertFalse(Schema::connection('values')->hasTable('mutexes'));
        $lock = Cache::store('database')->lock('existing', 600);
        $this->assertTrue($lock->get());
        $migration->down();
        $migration->up();
        $this->assertTrue($lock->isOwnedByCurrentProcess());
        $this->assertSame('test_existing', DB::connection('locks')->selectOne('SELECT key FROM site_mutexes')->key);

        config(['cache.stores.database.lock_connection' => null]);
        $migration->up();
        $this->assertTrue(Schema::connection('values')->hasIndex('mutexes', ['key'], 'primary'));
    }

    public function test_an_incompatible_existing_table_stops_the_upgrade_without_replacing_it(): void
    {
        config([
            'database.connections.legacy' => ['driver' => 'sqlite', 'database' => ':memory:'],
            'cache.stores.database.lock_connection' => 'legacy',
        ]);
        $db = DB::connection('legacy');
        $db->statement('CREATE TABLE cache_locks (key TEXT, owner TEXT, expiration INTEGER)');
        $db->table('cache_locks')->insert(['key' => 'existing']);
        $migration = require database_path('migrations/2027_01_02_000177_create_database_cache_locks.php');
        try {
            $migration->up();
            $this->fail('A lock needs a unique key.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('unique key', $e->getMessage());
        }
        $this->assertSame('existing', $db->table('cache_locks')->sole()->key);
    }

    private function publication(): array
    {
        Http::preventStrayRequests();
        $this->loginAsAdmin();
        $this->withoutExceptionHandling();
        $card = Cards::create([
            'model_type' => User::class, 'model_id' => User::factory()->user()->create()->id,
            'content' => 'Synthetic post', 'active' => true,
        ]);
        $platform = Platform::create([
            'name' => 'Synthetic Facebook', 'type' => Platform::TYPE_FACEBOOK,
            'action' => Platform::ACTION_PUBLISH, 'active' => true,
            'config' => ['user_id' => '1', 'access_token' => 'synthetic', 'pages_name' => 'synthetic'],
        ]);
        config(['cache.default' => 'database', 'queue.default' => 'database']);
        $this->app->forgetInstance('cache.store');

        return [$card, $platform, "/admin/social/cards/{$card->id}/platform"];
    }

    public function test_admin_dispatch_uses_one_database_lock_and_does_not_resend_after_a_lost_ack(): void
    {
        [$card, $platform, $path] = $this->publication();
        $key = Cache::getPrefix().UniqueLock::getKey(new FacebookPublishJob($card, $platform));
        $this->patch($path)->assertRedirect(route('admin.social.cards.show', $card))->assertSessionHas('flash_success');
        $this->assertDatabaseHas('cache_locks', ['key' => $key]);
        $this->patch($path)->assertRedirect()->assertSessionHas('flash_warning')->assertSessionMissing('flash_success');
        $this->assertSame(FacebookPublishJob::class, json_decode(DB::table('jobs')->sole()->payload)->displayName);
        Http::assertNothingSent();

        Cache::put('facebook_access_token_1', 'synthetic', 60);
        $requests = 0;
        Http::fake(['https://graph.facebook.com/*' => function () use (&$requests) {
            ++$requests;
            throw new ConnectionException('Synthetic timeout');
        }]);
        $queue = Queue::connection('database');
        $job = $queue->pop('highest');
        try {
            $job->fire();
            $this->fail('Expected the synthetic timeout.');
        } catch (\RuntimeException $e) {
            $this->assertSame("Platform delivery failed for card {$card->id}, platform {$platform->id}", $e->getMessage());
            $job->release(0);
        }
        $this->assertDatabaseHas('cache_locks', ['key' => $key]);
        $queue->pop('highest')->fire();
        $this->assertDatabaseMissing('cache_locks', ['key' => $key]);
        $this->patch($path)->assertRedirect()->assertSessionHas('flash_warning');
        $this->assertDatabaseCount('jobs', 0);
        $this->assertSame(1, $requests);
        $this->assertDatabaseHas('social_delivery_claims', [
            'card_id' => $card->id, 'platform_id' => $platform->id, 'purpose' => 'post',
        ]);
        $this->assertSame(0, $card->platformCards()->count());
    }

    public function test_failed_queue_insert_is_visible_and_releases_only_its_own_lock(): void
    {
        [$card, $platform, $path] = $this->publication();
        $platform->update(['type' => Platform::TYPE_PLURK]);
        $other = Cache::lock('unrelated', 600);
        $this->assertTrue($other->get());
        config([
            'queue.default' => 'unavailable',
            'queue.connections.unavailable' => ['table' => 'missing_test_queue'] + config('queue.connections.database'),
        ]);
        Log::spy();
        $this->patch($path)->assertRedirect(route('admin.social.cards.show', $card))
            ->assertSessionHas('flash_warning')->assertSessionMissing('flash_success');
        Log::shouldHaveReceived('warning')->once()->with('Platform dispatch failed', [
            'card_id' => $card->id, 'platform_id' => $platform->id,
            'action' => Platform::ACTION_PUBLISH, 'reason' => QueryException::class,
        ]);
        $this->assertTrue($other->isOwnedByCurrentProcess());
        $this->assertDatabaseMissing('cache_locks', [
            'key' => Cache::getPrefix().UniqueLock::getKey(new PlurkPublishJob($card, $platform)),
        ]);
        $this->assertDatabaseCount('jobs', 0);
        config(['queue.default' => 'database']);
        $this->patch($path)->assertRedirect()->assertSessionHas('flash_success');
        $this->assertSame(PlurkPublishJob::class, json_decode(DB::table('jobs')->sole()->payload)->displayName);
        Http::assertNothingSent();
    }
}
