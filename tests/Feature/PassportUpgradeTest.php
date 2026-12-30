<?php

namespace Tests\Feature;

use App\Domains\Auth\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Laravel\Passport\Client;
use Laravel\Passport\ClientRepository;
use Tests\TestCase;

class PassportUpgradeTest extends TestCase
{
    public function test_existing_integer_clients_keep_their_owners_and_secrets_are_hashed_once(): void
    {
        config([
            'database.connections.legacy' => ['driver' => 'sqlite', 'database' => ':memory:'],
            'passport.connection' => 'legacy',
            'passport.storage.database.connection' => 'legacy',
        ]);
        require_once database_path('migrations/2016_06_01_000004_create_oauth_clients_table.php');
        (new \CreateOauthClientsTable())->up();
        $clients = DB::connection('legacy')->table('oauth_clients');
        $plaintext = Str::random(40);
        $hashed = Hash::make(Str::random(40));
        $clients->insert([
            [
                'id' => 12, 'user_id' => 12, 'name' => 'Owned app', 'secret' => $plaintext,
                'provider' => null, 'redirect' => 'https://example.test/a,https://example.test/b',
                'personal_access_client' => false, 'password_client' => false, 'revoked' => false,
            ],
            [
                'id' => 21, 'user_id' => null, 'name' => 'Old personal client', 'secret' => $hashed,
                'provider' => 'users', 'redirect' => 'http://localhost',
                'personal_access_client' => true, 'password_client' => false, 'revoked' => true,
            ],
        ]);
        $migration = require database_path('migrations/2026_12_26_000002_upgrade_passport_clients.php');
        $migration->up();
        $migration->up();

        $client = Client::findOrFail(12);
        $this->assertSame(User::class, $client->owner_type);
        $this->assertSame(12, $client->owner_id);
        $this->assertSame(['https://example.test/a', 'https://example.test/b'], $client->redirect_uris);
        $this->assertSame(['authorization_code', 'refresh_token'], $client->grant_types);
        $this->assertTrue(Hash::check($plaintext, $client->secret));

        $personal = Client::findOrFail(21);
        $this->assertSame(['personal_access'], $personal->grant_types);
        $this->assertTrue($personal->revoked);
        $this->assertSame($hashed, $personal->secret);
    }

    public function test_personal_token_with_matching_integer_ids_can_be_issued_verified_and_revoked(): void
    {
        $options = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
        $windowsConfig = dirname(PHP_BINARY).'/extras/ssl/openssl.cnf';
        if (PHP_OS_FAMILY === 'Windows' && is_file($windowsConfig)) {
            $options['config'] = $windowsConfig;
        }

        $pair = openssl_pkey_new($options);
        $this->assertNotFalse($pair);
        $this->assertTrue(openssl_pkey_export($pair, $private, null, $options));
        config([
            'passport.private_key' => $private,
            'passport.public_key' => openssl_pkey_get_details($pair)['key'],
        ]);

        $user = $this->getMasterAdmin();
        $client = app(ClientRepository::class)->createPersonalAccessGrantClient('Local test', 'users');
        $this->assertSame($user->getKey(), $client->getKey());
        $this->assertTrue(Hash::check($client->plainSecret, $client->secret));

        $issued = $user->createToken('Integration test');
        $request = request();
        $request->headers->set('Authorization', 'Bearer '.$issued->accessToken);
        $this->assertTrue(Auth::guard('passport')->user()?->is($user));
        $this->assertTrue($issued->token->revoke());
        Auth::forgetGuards();
        $this->assertNull(Auth::guard('passport')->user());
        $this->assertFalse(Route::has('passport.token'));
        $this->assertSame('session', config('auth.guards.api.driver'));
    }
}
