<?php

namespace Tests\Feature\Frontend;

use App\Domains\Auth\Models\User;
use App\Domains\Auth\Notifications\Frontend\VerifyEmail;
use App\Domains\Auth\Services\UserService;
use App\Exceptions\GeneralException;
use App\Exceptions\ReportableException;
use App\Http\Livewire\Backend\UsersTable;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Notification;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialUser;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AccountSecurityTest extends TestCase
{
    public function test_profile_names_must_be_strings(): void
    {
        config(['boilerplate.access.user.change_email' => true]);
        $user = User::factory()->user()->create();
        $this->actingAs($user)->from('/account')->patch('/profile/update', ['name' => ['Alex'], 'email' => [$user->email]])
            ->assertSessionHasErrors(['name', 'email']);
        $this->get('/account')->assertOk()->assertSee($user->name);
    }

    public function test_translated_names_are_plain_text_in_admin_views(): void
    {
        $name = 'Alex <Team> & 帳戶';
        $user = User::factory()->user()->create(['name' => $name]);
        $admin = $this->getMasterAdmin();
        $admin->update(['name' => $name]);
        $this->actingAs($admin)->get('/admin/dashboard')->assertOk()
            ->assertSee(__('Welcome :Name', ['name' => $name]))->assertDontSee($name, false);
        $this->get("/admin/auth/user/{$user->id}/password/change")->assertOk()
            ->assertSee(__('Change Password for :name', ['name' => $name]))->assertDontSee($name, false);
    }

    public function test_impersonation_banner_escapes_profile_name_in_each_locale(): void
    {
        $name = 'Alex <Team> & 帳戶';
        $user = User::factory()->user()->create();
        $this->actingAs($user)->patch('/profile/update', ['name' => $name, 'email' => $user->email])
            ->assertSessionHasNoErrors();
        $this->actingAs($user->fresh())->withSession([app('impersonate')->getSessionKey() => $this->getMasterAdmin()->id]);
        foreach (['en', 'zh-TW'] as $locale) {
            app()->setLocale($locale);
            $this->view('includes.partials.logged-in-as')
                ->assertSee(__('You are currently logged in as :name.', ['name' => $name]))
                ->assertDontSee($name, false)
                ->assertSee(route('impersonate.leave'));
        }
    }

    public function test_failed_password_changes_never_flash_credentials(): void
    {
        foreach (['/password/update', '/password/expired'] as $path) {
            $factory = User::factory()->user();
            $user = ($path === '/password/expired' ? $factory->passwordExpired() : $factory)->create();
            $this->actingAs($user)->patch($path, [
                'current_password' => 'not-the-current-password',
                'password' => 'OC4Nzu270N!QBVi%U%qX',
                'password_confirmation' => 'OC4Nzu270N!QBVi%U%qX',
            ])->assertSessionHas('flash_danger', __('That is not your old password.'));
            $this->assertSame([], session()->getOldInput());
            $this->assertSame($user->password, $user->fresh()->password);
        }
    }

    public function test_exception_redirects_keep_safe_fields_without_credentials(): void
    {
        $safe = ['name' => 'Example', 'email' => 'member@example.test'];
        $sensitive = array_fill_keys([
            '_token', 'current_password', 'old_password', 'password', 'password_confirmation',
            '2fa_code', 'g-recaptcha-response', 'token', 'code', 'oauth_token', 'oauth_verifier',
            'access_token', 'access_token_secret', 'consumer_app_key', 'consumer_app_secret', 'webhook',
        ], 'private');
        request()->merge($safe + $sensitive);
        foreach ([new GeneralException('Try again'), new ReportableException('Try again')] as $exception) {
            $exception->render(request());
            $this->assertSame($safe, session()->getOldInput());
        }
    }

    public function test_social_login_without_email_can_complete_local_verification(): void
    {
        Notification::fake();
        $this->socialCallback('github', null);
        $user = User::where('provider_id', 'social-123')->firstOrFail();
        $this->assertAuthenticatedAs($user);
        $this->assertNull($user->email);
        $this->assertNull($user->email_verified_at);
        Notification::assertNothingSent();
        $this->get('/account')->assertRedirect('/email/verify');
        $this->get('/email/verify')->assertOk()->assertSee('name="email"', false);
        $this->from('/email/verify')->post('/email/resend', ['email' => ['invalid']])->assertSessionHasErrors('email');
        $this->get('/email/verify')->assertOk();
        $this->post('/email/resend', ['email' => $this->getMasterAdmin()->email])->assertSessionHasErrors('email');
        $this->post('/email/resend', ['email' => 'not-an-email'])->assertSessionHasErrors('email');
        $this->post('/email/resend', ['email' => 'member@example.test'])->assertSessionHas('resent');
        $user->refresh();
        $this->assertSame('member@example.test', $user->email);
        $this->assertFalse($user->hasVerifiedEmail());
        $this->get('/account')->assertRedirect('/email/verify');

        $notification = Notification::sent($user, VerifyEmail::class)->sole();
        $this->get($notification->toMail($user)->actionUrl)->assertRedirect();
        $this->assertTrue($user->fresh()->hasVerifiedEmail());
        $this->get('/account')->assertOk();
        $this->post('/email/resend', ['email' => 'different@example.test']);
        $this->assertSame('member@example.test', $user->fresh()->email);
    }

    public function test_only_an_unverified_social_address_can_be_corrected_and_old_links_stop_working(): void
    {
        Notification::fake();
        config(['boilerplate.access.user.change_email' => true]);
        $this->socialCallback('facebook', 'typo@example.test');
        $user = auth()->user();
        $oldLink = Notification::sent($user, VerifyEmail::class)->sole()->toMail($user)->actionUrl;
        $this->get('/email/verify')->assertOk()->assertSee('name="email"', false);
        $this->post('/email/resend', ['email' => 'correct@example.test'])->assertSessionHas('resent');
        $this->assertSame('correct@example.test', $user->fresh()->email);
        $this->get($oldLink);
        $this->assertFalse($user->fresh()->hasVerifiedEmail());
        $this->get(Notification::sent($user, VerifyEmail::class)->last()->toMail($user)->actionUrl);
        $this->assertTrue($user->fresh()->hasVerifiedEmail());
        $this->post('/email/resend', ['email' => 'different@example.test']);
        $this->assertSame('correct@example.test', $user->fresh()->email);
    }

    public function test_resend_cannot_change_an_address_when_email_changes_are_disabled(): void
    {
        Notification::fake();
        config(['boilerplate.access.user.change_email' => false]);
        $this->socialCallback('facebook', 'original@example.test');
        $this->get('/email/verify')->assertDontSee('name="email"', false);
        $this->post('/email/resend', ['email' => 'different@example.test'])->assertSessionHas('resent');
        $this->assertSame('original@example.test', auth()->user()->fresh()->email);
    }

    public function test_legacy_verified_filter_matches_the_account_badge(): void
    {
        $user = User::factory()->user()->create(['name' => 'No Email Legacy', 'provider' => 'github', 'provider_id' => 'legacy', 'email' => null]);
        $this->loginAsAdmin();
        Livewire::test(UsersTable::class)
            ->set('search', $user->name)
            ->set('selected.verified', 'yes')->assertSee(__('No results found.'))
            ->set('selected.verified', 'no')->assertSee($user->name);
    }

    public function test_legacy_missing_email_timestamp_does_not_grant_verified_access(): void
    {
        Notification::fake();
        $user = User::factory()->user()->create(['provider' => 'github', 'provider_id' => 'social-123', 'email' => null]);
        $this->socialCallback('github', null);
        $this->assertAuthenticatedAs($user);
        $this->assertFalse($user->isVerified());
        $this->get('/account')->assertRedirect('/email/verify');
        $this->post('/email/resend', ['email' => 'legacy@example.test'])->assertSessionHas('resent');
        $this->assertNull($user->fresh()->email_verified_at);
        $this->get('/account')->assertRedirect('/email/verify');
    }

    public static function socialProfiles(): array
    {
        return [
            'GitHub primary verified address' => ['github', [], true],
            'Bitbucket confirmed primary address' => ['bitbucket', [], true],
            'Google verified address' => ['google', ['email_verified' => true], true],
            'Google unverified address' => ['google', ['email_verified' => false], false],
            'Google string claim' => ['google', ['email_verified' => 'false'], false],
            'Google different address' => ['google', ['email_verified' => true, 'email' => 'other@example.test'], false],
            'Facebook profile badge' => ['facebook', ['verified' => true], false],
            'No email claim' => ['linkedin', [], false],
        ];
    }

    #[DataProvider('socialProfiles')]
    public function test_only_trusted_provider_email_is_marked_verified(string $provider, array $raw, bool $verified): void
    {
        Notification::fake();
        $this->socialCallback($provider, 'social@example.test', $raw);
        $user = User::where('provider_id', 'social-123')->firstOrFail();
        $this->assertAuthenticatedAs($user);
        $this->assertSame($verified, $user->hasVerifiedEmail());
        if ($verified) {
            Notification::assertNothingSent();
            $this->get('/account')->assertOk();
        } else {
            Notification::assertSentTo($user, VerifyEmail::class);
            $this->get('/account')->assertRedirect('/email/verify');
        }
    }

    public function test_social_login_preserves_the_verified_address_of_an_existing_linked_user(): void
    {
        $user = User::factory()->user()->create(['provider' => 'github', 'provider_id' => 'social-123']);
        $this->socialCallback('github', null);
        $this->assertAuthenticatedAs($user);
        $this->assertSame($user->email, $user->fresh()->email);
        $this->get('/account')->assertOk();
    }

    public function test_social_login_cannot_claim_an_existing_account_by_email(): void
    {
        $user = User::factory()->user()->create();
        $this->socialCallback('google', $user->email, ['email_verified' => true]);
        $this->assertGuest();
        $this->assertNull($user->fresh()->provider_id);
        $this->assertDatabaseMissing('users', ['provider_id' => 'social-123']);
    }

    public function test_invalid_provider_address_requires_local_verification(): void
    {
        Notification::fake();
        $this->socialCallback('github', 'not-an-address');
        $this->assertNull(auth()->user()->email);
        $this->assertNull(auth()->user()->email_verified_at);
        Notification::assertNothingSent();
        $this->get('/account')->assertRedirect('/email/verify');
    }

    public function test_socialite_drivers_filter_unverified_primary_emails_before_registration(): void
    {
        $profiles = [
            'github' => [
                ['id' => 'gh-id', 'node_id' => 'node', 'login' => 'member', 'avatar_url' => null],
                [['primary' => true, 'verified' => false, 'email' => 'github@example.test']],
            ],
            'bitbucket' => [
                ['uuid' => 'bb-id', 'username' => 'member'],
                ['values' => [['type' => 'email', 'is_primary' => true, 'is_confirmed' => false, 'email' => 'bb@example.test']]],
            ],
        ];
        foreach ($profiles as $driver => [$profile, $emails]) {
            $client = new Client(['handler' => new MockHandler([
                new Response(200, [], json_encode($profile + ['email' => 'public@example.test'])),
                new Response(200, [], json_encode($emails)),
            ])]);
            $identity = Socialite::driver($driver)->setHttpClient($client)->userFromToken('test-token');
            $this->assertNull($identity->getEmail());
            $user = app(UserService::class)->registerProvider($identity, $driver);
            $this->assertNull($user->email_verified_at);
            $this->assertSame('member', $user->name);
        }
    }

    private function socialCallback(string $provider, ?string $email, array $raw = []): void
    {
        config(["services.$provider.active" => true]);
        $profile = (new SocialUser())->setRaw($raw + ['email' => $email])
            ->map(['id' => 'social-123', 'email' => $email, 'name' => 'Member']);
        Socialite::shouldReceive('driver')->once()->with($provider)->andReturnSelf();
        Socialite::shouldReceive('user')->once()->andReturn($profile);
        $this->get("/login/$provider/callback")->assertRedirect();
    }
}
