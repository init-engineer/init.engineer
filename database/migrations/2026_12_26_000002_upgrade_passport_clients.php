<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function getConnection(): ?string
    {
        return config('passport.connection');
    }

    public function up(): void
    {
        $schema = Schema::connection($this->getConnection());
        $db = DB::connection($this->getConnection());

        // Retain integer identifiers and all legacy metadata. New clients use Passport 13's columns.
        if (! $schema->hasColumn('oauth_clients', 'grant_types')) {
            $schema->table('oauth_clients', function (Blueprint $table) {
                $table->nullableMorphs('owner');
                $table->text('redirect_uris')->nullable();
                $table->text('grant_types')->nullable();
                $table->string('secret', 255)->nullable()->change();
                $table->text('redirect')->nullable()->change();
                $table->boolean('personal_access_client')->default(false)->change();
                $table->boolean('password_client')->default(false)->change();
            });
        }

        if (! $schema->hasColumn('oauth_clients', 'user_id')) {
            return;
        }

        // A non-null grant_types also marks a row already converted on an interrupted run.
        $db->table('oauth_clients')->whereNull('grant_types')->chunkById(100, function ($clients) use ($db) {
            foreach ($clients as $client) {
                $provider = $client->provider ?: config('auth.guards.api.provider');
                $ownerType = $client->user_id ? config("auth.providers.$provider.model") : null;
                if ($client->user_id && ! $ownerType) {
                    throw new RuntimeException("Unknown owner provider for Passport client {$client->id}.");
                }

                $redirects = $client->redirect ? explode(',', $client->redirect) : [];
                $grants = match (true) {
                    (bool) $client->personal_access_client => ['personal_access'],
                    (bool) $client->password_client => ['password', 'refresh_token'],
                    $redirects !== [] => ['authorization_code', 'refresh_token'],
                    ! $client->user_id && $client->secret !== null => ['client_credentials'],
                    default => [],
                };

                $secret = $client->secret;
                if ($secret !== null && ! Hash::isHashed($secret)) {
                    $secret = Hash::make($secret);
                }

                $db->table('oauth_clients')->where('id', $client->id)->update([
                    'owner_type' => $ownerType,
                    'owner_id' => $client->user_id,
                    'redirect_uris' => json_encode($redirects, JSON_THROW_ON_ERROR),
                    'grant_types' => json_encode($grants, JSON_THROW_ON_ERROR),
                    'secret' => $secret,
                ]);
            }
        });

        // Passport chooses its legacy relationship when a user_id column is present.
        $schema->table('oauth_clients', function (Blueprint $table) {
            $table->renameColumn('user_id', 'legacy_user_id');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Hashed Passport secrets are irreversible. Restore the pre-upgrade backup.');
    }
};
