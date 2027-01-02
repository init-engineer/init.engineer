<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Match CacheManager::createDatabaseDriver, including when config is cached.
        $store = config('cache.stores.database');
        $schema = Schema::connection($store['lock_connection'] ?? $store['connection'] ?? null);
        $name = $store['lock_table'] ?? 'cache_locks';

        if ($schema->hasTable($name)) {
            if (!$schema->hasColumns($name, ['key', 'owner', 'expiration'])
                || !$schema->hasIndex($name, ['key'], 'unique')) {
                throw new RuntimeException('Check the existing database cache lock table and its unique key.');
            }

            return;
        }

        $schema->create($name, function (Blueprint $table) {
            $table->string('key', 255)->primary();
            $table->string('owner', 255);
            $table->bigInteger('expiration')->index();
        });
    }

    public function down(): void
    {
        // The table may predate this migration or hold live locks during rollback.
    }
};
