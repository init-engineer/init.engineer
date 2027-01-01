<?php

namespace Tests\Feature;

use App\Domains\Auth\Events\User\UserLoggedIn;
use App\Domains\Auth\Http\Middleware\TwoFactorAuthenticationStatus;
use App\Domains\Auth\Models\User;
use App\Http\Livewire\Frontend\TwoFactorAuthentication as EnrollTwoFactor;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\OtherDeviceLogout;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Laragear\TwoFactor\Models\TwoFactorAuthentication;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialUser;
use League\OAuth1\Client\Credentials\TemporaryCredentials;
use Livewire\Livewire;
use Tests\TestCase;

class TwoFactorUpgradeTest extends TestCase
{
    public function test_legacy_secret_and_recovery_code_state_survive_encryption_and_a_retry(): void
    {
        config(['database.connections.legacy' => ['driver' => 'sqlite', 'database' => ':memory:']]);
        DB::usingConnection('legacy', function () {
            require_once database_path('migrations/2020_10_19_000001_create_two_factor_authentications_table.php');
            (new \CreateTwoFactorAuthenticationsTable())->up();
            $secret = TwoFactorAuthentication::generateRandomSecret();
            $codes = [['code' => Str::random(8), 'used_at' => null], ['code' => Str::random(8), 'used_at' => '2026-01-01']];
            $table = DB::table('two_factor_authentications');
            $table->insert([
                'authenticatable_id' => 13, 'authenticatable_type' => User::class,
                'label' => 'Test', 'shared_secret' => $secret, 'enabled_at' => now(),
                'recovery_codes' => json_encode($codes, JSON_THROW_ON_ERROR),
            ]);

            $migration = require database_path('migrations/2026_12_26_000003_encrypt_two_factor_credentials.php');
            $migration->up();
            $migration->up();

            $stored = $table->first();
            $this->assertSame($secret, Crypt::decryptString($stored->shared_secret));
            $this->assertSame($codes, json_decode(Crypt::decryptString($stored->recovery_codes), true));
            $factor = TwoFactorAuthentication::firstOrFail();
            $this->assertTrue($factor->isEnabled());
            $this->assertSame($secret, $factor->shared_secret);
            $this->assertSame($codes, $factor->recovery_codes->all());
        });
    }

    public function test_enrollment_requires_confirmation_and_disabling_requires_a_fresh_code(): void
    {
        $this->withMiddleware(TwoFactorAuthenticationStatus::class);
        $user = User::factory()->user()->create();
        $this->actingAs($user)->get('/account/2fa/enable')->assertOk();
        $user->refresh();
        $this->assertFalse($user->hasTwoFactorEnabled());
        Livewire::test(EnrollTwoFactor::class)
            ->set('code', $user->makeTwoFactorCode())
            ->call('validateCode')->assertRedirect(route('frontend.auth.account.2fa.show'));

        $this->assertTrue($user->fresh()->hasTwoFactorEnabled());
        $this->get('/account/2fa/enable')->assertRedirect('/account/2fa/recovery');
        $this->get('/account/2fa/recovery')->assertOk();
        $this->delete('/account/2fa', ['code' => 'invalid'])->assertSessionHasErrors('code');
        $this->assertTrue($user->fresh()->hasTwoFactorEnabled());
        $this->travel(90)->seconds();
        $this->delete('/account/2fa', ['code' => $user->fresh()->makeTwoFactorCode()])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertFalse($user->fresh()->hasTwoFactorEnabled());
    }

    public function test_only_valid_credentials_can_start_a_password_challenge(): void
    {
        $user = $this->protectedUser();
        $this->get('/register')->assertOk()->assertDontSee('2fa_code');
        $this->get('/login')->assertOk()->assertDontSee('2fa_code');
        $this->post('/login', ['email' => $user->email, 'password' => Str::random()])
            ->assertRedirect('/login')->assertSessionHasErrors('email')
            ->assertSessionMissing('login_challenge')->assertSessionMissing('_old_input.password');
        $this->get('/login/verify')->assertRedirect('/login');
        $this->post('/login/verify', ['2fa_code' => $user->makeTwoFactorCode()])->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_enabled_accounts_need_the_second_factor_for_password_login(): void
    {
        $user = $this->protectedUser();
        Event::fake([Login::class, UserLoggedIn::class]);
        $cookie = auth()->guard()->getRecallerName();
        $this->get('/login?redirect=%2Faccount');
        $this->post('/login', $this->credentials($user) + ['remember' => '1', '2fa_code' => $user->makeTwoFactorCode()])
            ->assertRedirect('/login/verify')->assertCookieMissing($cookie)
            ->assertSessionMissing('auth.password_confirmed_at');
        $this->assertSame(['user', 'factor', 'changed', 'remember', 'expires'], array_keys(session('login_challenge')));
        $this->get('/login/verify')->assertOk()->assertSee('2fa_code')
            ->assertDontSee('name="password"', false)->assertDontSee('name="email"', false);
        $this->post('/login/verify', ['2fa_code' => 'invalid'])
            ->assertRedirect('/login/verify')->assertSessionHasErrors('2fa_code')
            ->assertSessionMissing('_old_input.2fa_code')->assertCookieMissing($cookie);
        $this->assertGuest();
        Event::assertNotDispatched(Login::class);
        Event::assertNotDispatched(UserLoggedIn::class);
        $this->assertNull($user->fresh()->last_login_at);

        $this->post('/login/verify', ['2fa_code' => $user->makeTwoFactorCode()])
            ->assertRedirect('/account')->assertCookie($cookie)->assertSessionHas('auth.password_confirmed_at')
            ->assertSessionMissing('url.intended')->assertSessionMissing('login_challenge');
        $this->assertAuthenticatedAs($user);
        Event::assertDispatchedTimes(Login::class, 1);
        Event::assertDispatchedTimes(UserLoggedIn::class, 1);
    }

    public function test_cancel_expiry_and_switching_accounts_discard_the_challenge(): void
    {
        $user = $this->protectedUser();
        $this->post('/login', $this->credentials($user))->assertRedirect('/login/verify');
        $this->get('/login')->assertSessionMissing('login_challenge');
        $this->post('/login/verify', ['2fa_code' => $user->makeTwoFactorCode()])->assertRedirect('/login');
        $this->post('/login', $this->credentials($user))->assertRedirect('/login/verify');
        $this->get('/register')->assertSessionMissing('login_challenge');
        $this->post('/login', $this->credentials($user))->assertRedirect('/login/verify');
        $this->travel(5)->minutes();
        $this->post('/login/verify', ['2fa_code' => $user->makeTwoFactorCode()])
            ->assertRedirect('/login')->assertSessionMissing('login_challenge');
        $this->assertGuest();

        $this->post('/login', $this->credentials($user))->assertRedirect('/login/verify');
        $this->post('/login', [])->assertSessionHasErrors('email')->assertSessionMissing('login_challenge');
        $this->post('/login', $this->credentials($user))->assertRedirect('/login/verify');
        $other = User::factory()->user()->create();
        $this->post('/login', ['email' => $other->email, 'password' => 'secret'])
            ->assertRedirect('/dashboard')->assertSessionMissing('login_challenge');
        $this->assertAuthenticatedAs($other);
    }

    public function test_account_restrictions_are_rechecked_before_completing_login(): void
    {
        $user = $this->protectedUser();
        $this->post('/login', $this->credentials($user))->assertRedirect('/login/verify');
        $user->update(['active' => false]);
        $this->post('/login/verify', ['2fa_code' => $user->makeTwoFactorCode()])
            ->assertRedirect('/login')->assertSessionMissing('login_challenge');
        $this->post('/login', $this->credentials($user))->assertRedirect('/login')->assertSessionMissing('login_challenge');
        $user->update(['active' => true]);
        $this->post('/login', $this->credentials($user))->assertRedirect('/login/verify');
        $user->update(['password_changed_at' => now()]);
        $this->get('/login/verify')->assertRedirect('/login')->assertSessionMissing('login_challenge');
        $this->post('/login', $this->credentials($user))->assertRedirect('/login/verify');
        $user->disableTwoFactorAuth();
        $this->post('/login/verify')->assertRedirect('/login')->assertSessionMissing('login_challenge');
        $this->assertGuest();
    }

    public function test_admin_without_a_factor_still_has_to_enroll_before_backend_access(): void
    {
        config(['boilerplate.access.user.admin_requires_2fa' => true]);
        $this->withMiddleware(TwoFactorAuthenticationStatus::class);
        $admin = User::factory()->admin()->create();
        $this->post('/login', ['email' => $admin->email, 'password' => 'secret'])
            ->assertRedirect('/admin/dashboard')->assertSessionMissing('login_challenge');
        $this->assertAuthenticatedAs($admin);
        $this->get('/admin/dashboard')->assertRedirect('/account/2fa/enable');
    }

    public function test_password_and_second_factor_share_login_throttling(): void
    {
        $user = $this->protectedUser();
        $this->post('/login', ['email' => $user->email, 'password' => Str::random()])->assertSessionHasErrors('email');
        $this->post('/login', $this->credentials($user))->assertRedirect('/login/verify');
        for ($i = 0; $i < 4; $i++) {
            $this->post('/login/verify', ['2fa_code' => 'invalid'])->assertSessionHasErrors('2fa_code');
        }
        $this->postJson('/login/verify', ['2fa_code' => $user->makeTwoFactorCode()])->assertTooManyRequests();
        $this->assertGuest();
        $this->travel(61)->seconds();
        $this->post('/login/verify', ['2fa_code' => $user->makeTwoFactorCode()])->assertRedirect();
        $this->assertAuthenticatedAs($user);
    }

    public function test_single_login_does_not_require_resubmitting_the_password(): void
    {
        config(['boilerplate.access.user.single_login' => true]);
        Event::fake([OtherDeviceLogout::class]);
        $user = $this->protectedUser();
        $this->post('/login', $this->credentials($user))->assertRedirect('/login/verify');
        Event::assertNotDispatched(OtherDeviceLogout::class);
        $this->post('/login/verify', ['2fa_code' => $user->makeTwoFactorCode()])->assertRedirect();
        $this->assertAuthenticatedAs($user);
        $this->assertTrue($user->password !== $user->fresh()->password);
        Event::assertDispatchedTimes(OtherDeviceLogout::class, 1);
    }

    public function test_a_recovery_code_can_only_be_used_once(): void
    {
        $user = $this->protectedUser();
        $code = ['2fa_code' => $user->getRecoveryCodes()->first()['code']];
        $this->post('/login', $this->credentials($user))->assertRedirect('/login/verify');
        $this->post('/login/verify', $code);
        $this->assertAuthenticatedAs($user);
        $this->logout();
        $this->post('/login', $this->credentials($user))->assertRedirect('/login/verify');
        $this->post('/login/verify', $code)->assertSessionHasErrors('2fa_code');
        $this->assertGuest();
    }

    public function test_first_social_login_does_not_store_a_blank_password_or_history(): void
    {
        config(['services.github.active' => true, 'boilerplate.access.user.password_history' => 3]);
        $profile = (new SocialUser())->map(['id' => '2468', 'email' => 'social@example.test', 'name' => 'Social Test']);
        Socialite::shouldReceive('driver')->once()->with('github')->andReturnSelf();
        Socialite::shouldReceive('user')->once()->andReturn($profile);

        $this->get('/login/github/callback')->assertRedirect();
        $user = User::where('provider', 'github')->where('provider_id', '2468')->firstOrFail();
        $this->assertAuthenticatedAs($user);
        $this->assertNull($user->password);
        $this->assertFalse($user->passwordHistories()->exists());
        config(['boilerplate.access.user.password_expires_days' => 5]);
        $this->travel(6)->days();
        $this->get('/account')->assertOk();
    }

    public function test_twitter_credentials_survive_json_session_only_until_the_callback(): void
    {
        config(['services.twitter.active' => true]);
        $user = User::factory()->user()->create(['provider' => 'twitter', 'provider_id' => '1234']);
        $secret = Str::random(32);
        $this->get('/login/twitter/callback')->assertForbidden();
        Socialite::shouldReceive('driver')->twice()->with('twitter')->andReturnSelf();
        Socialite::shouldReceive('redirect')->once()->andReturnUsing(function () use ($secret) {
            $temporary = new TemporaryCredentials();
            $temporary->setIdentifier('test-id');
            $temporary->setSecret($secret);
            session()->put('oauth.temp', $temporary);

            return redirect()->away('https://example.test/authorize');
        });
        Socialite::shouldReceive('user')->once()->andReturnUsing(function () use ($secret, $user) {
            $credentials = session('oauth.temp');
            $this->assertInstanceOf(TemporaryCredentials::class, $credentials);
            $this->assertSame('test-id', $credentials->getIdentifier());
            $this->assertSame($secret, $credentials->getSecret());

            return (new \Laravel\Socialite\One\User())->map(['id' => '1234', 'email' => $user->email]);
        });

        $this->get('/login/twitter')->assertRedirect('https://example.test/authorize')
            ->assertSessionMissing('oauth.temp')->assertSessionHas('twitter_credentials', ['test-id', $secret]);
        $this->get('/login/twitter/callback')->assertRedirect()
            ->assertSessionMissing('twitter_credentials')->assertSessionMissing('oauth.temp');
        $this->assertAuthenticatedAs($user);
    }

    public function test_social_login_completes_only_after_the_bound_challenge_is_confirmed(): void
    {
        $user = $this->protectedUser();
        config(['services.github.active' => true]);
        $user->forceFill(['provider' => 'github', 'provider_id' => '13579'])->save();
        $profile = (new SocialUser())->map(['id' => '13579', 'email' => $user->email, 'name' => 'Test']);
        Socialite::shouldReceive('driver')->once()->with('github')->andReturnSelf();
        Socialite::shouldReceive('user')->once()->andReturn($profile);

        $this->get('/login?redirect=%2Fcards')->assertSessionHas('url.intended', '/cards');
        $this->post('/login', $this->credentials($user))->assertRedirect('/login/verify');
        $this->get('/login/github/callback')->assertRedirect('/login/two-factor')->assertSessionMissing('login_challenge');
        $this->assertGuest();
        $this->get('/login/two-factor')->assertOk()->assertSee('2fa_code');
        $this->post('/login/two-factor', ['2fa_code' => $user->makeTwoFactorCode()])
            ->assertRedirect('/cards')->assertSessionMissing('social_challenge')->assertSessionMissing('url.intended');
        $this->assertAuthenticatedAs($user);
    }

    public function test_expired_social_challenge_cannot_complete_login(): void
    {
        $user = $this->protectedUser();
        $this->withSession(['social_challenge' => [
            'user' => $user->id, 'provider' => $user->provider, 'provider_id' => (string) $user->provider_id,
            'expires' => now()->subMinute()->timestamp,
        ]])->post('/login/two-factor', ['2fa_code' => $user->makeTwoFactorCode()])
            ->assertRedirect('/login')->assertSessionMissing('social_challenge');
        $this->assertGuest();
    }

    public function test_password_reset_does_not_sign_in_a_two_factor_account(): void
    {
        $user = $this->protectedUser();
        $this->post('/password/reset', [
            'email' => $user->email, 'token' => Password::createToken($user),
            'password' => 'OC4Nzu270N!QBVi%U%qX', 'password_confirmation' => 'OC4Nzu270N!QBVi%U%qX',
        ])->assertRedirect('/login')->assertSessionHasNoErrors();
        $this->assertGuest();
    }

    private function credentials(User $user): array
    {
        return ['email' => $user->email, 'password' => ']EqZL4}zBT'];
    }

    private function protectedUser(): User
    {
        $user = User::factory()->create(['password' => ']EqZL4}zBT']);
        $user->createTwoFactorAuth();
        $user->enableTwoFactorAuth();

        return $user->fresh();
    }
}
