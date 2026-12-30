<?php

namespace Tests\Feature;

use App\Domains\Auth\Models\User;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class UpgradeSecurityTest extends TestCase
{
    public function test_registration_only_uses_the_validated_identity_fields(): void
    {
        $this->post('/register', $this->registration() + [
            'type' => User::TYPE_ADMIN, 'provider' => 'github',
            'provider_id' => '1791', 'email_verified_at' => '2026-01-01', 'active' => false,
        ])->assertSessionHasNoErrors();

        $user = User::whereEmail('account-test@gmail.com')->firstOrFail();
        $this->assertSame(User::TYPE_USER, $user->type);
        $this->assertNull($user->provider);
        $this->assertNull($user->provider_id);
        $this->assertNull($user->email_verified_at);
        $this->assertTrue($user->isActive());
    }

    public function test_captcha_requirement_is_controlled_by_the_server(): void
    {
        config(['boilerplate.access.captcha.login' => true, 'boilerplate.access.captcha.registration' => true]);
        Http::fake(['www.google.com/recaptcha/api/siteverify' => Http::response(['success' => false])]);
        $this->get('/login')->assertOk()->assertSee('data-captcha-sitekey');
        $this->post('/register', $this->registration() + ['captcha_status' => 'false'])
            ->assertSessionHasErrors('g-recaptcha-response');
        $credentials = ['email' => 'john@example.com', 'password' => 'secret', 'captcha_status' => 'false'];
        $this->post('/login', $credentials)->assertSessionHasErrors('g-recaptcha-response');
        Http::assertNothingSent();
        $this->post('/login', $credentials + ['g-recaptcha-response' => 'invalid'])
            ->assertSessionHasErrors('g-recaptcha-response');
        Http::assertSentCount(1);
        $this->assertGuest();
    }

    public function test_password_history_is_checked_only_after_reset_token_validation(): void
    {
        $user = User::factory()->user()->create(['password' => ']EqZL4}zBT']);
        $this->post('/password/reset', [
            'email' => $user->email,
            'token' => 'invalid',
            'password' => ']EqZL4}zBT',
            'password_confirmation' => ']EqZL4}zBT',
        ])->assertSessionHasErrors('email')->assertSessionDoesntHaveErrors('password');
    }

    public function test_local_password_checks_reject_common_and_account_derived_passwords(): void
    {
        foreach (['password', 'aaaaaaaaaaaa', '123456789', 'account-test0123!'] as $value) {
            $this->post('/register', array_replace($this->registration(), [
                'password' => $value, 'password_confirmation' => $value,
            ]))->assertSessionHasErrors('password');
        }

        $this->assertDatabaseMissing('users', ['email' => 'account-test@gmail.com']);
    }

    public function test_login_only_accepts_local_redirects_and_configured_social_providers(): void
    {
        config(['services.github.active' => false]);
        $this->get('/login/github')->assertNotFound();
        foreach (['https://example.test', '//example.test', '/\\example.test'] as $target) {
            $this->get('/login?redirect='.rawurlencode($target))->assertSessionMissing('url.intended');
        }
        $this->get('/login?redirect=%2Fcards')->assertSessionHas('url.intended', '/cards');
    }

    public function test_monitoring_ui_and_api_require_their_existing_privileges(): void
    {
        $paths = ['/monitor/jobs', '/admin/log-viewer', '/admin/log-viewer/api/files'];
        foreach ($paths as $path) {
            $this->get($path)->assertRedirect();
        }

        $this->actingAs(User::factory()->user()->create());
        foreach ($paths as $path) {
            $this->get($path)->assertRedirect();
        }

        $this->actingAs(User::factory()->admin()->create());
        $this->get('/admin/log-viewer')->assertRedirect();
        $this->get('/admin/log-viewer/api/files')->assertRedirect();

        $this->loginAsAdmin();
        $this->get('/monitor/jobs')->assertOk();
        $this->get('/admin/log-viewer')->assertOk();
        $this->patch('/monitor/jobs/monitors/retry/1')->assertNotFound();
    }

    public function test_cors_allows_only_configured_credentialed_origins(): void
    {
        $preflight = ['Access-Control-Request-Method' => 'POST'];
        $this->options('/api/social/cards/1/voting/1', [], $preflight + ['Origin' => 'https://example.test'])
            ->assertHeaderMissing('Access-Control-Allow-Origin');
        $this->options('/api/social/cards/1/voting/1', [], $preflight + ['Origin' => 'https://init.engineer'])
            ->assertHeader('Access-Control-Allow-Origin', 'https://init.engineer')
            ->assertHeader('Access-Control-Allow-Credentials', 'true');
    }

    public function test_breached_password_verifier_can_reject_an_otherwise_strong_password(): void
    {
        $this->mock(\Illuminate\Contracts\Validation\UncompromisedVerifier::class)
            ->shouldReceive('verify')->once()->andReturn(false);
        $this->post('/register', $this->registration())->assertSessionHasErrors('password');
        $this->assertDatabaseMissing('users', ['email' => 'account-test@gmail.com']);
    }

    private function registration(): array
    {
        return [
            'name' => 'Account Test', 'email' => 'account-test@gmail.com',
            'password' => 'OC4Nzu270N!QBVi%U%qX', 'password_confirmation' => 'OC4Nzu270N!QBVi%U%qX',
            'terms' => '1',
        ];
    }
}
