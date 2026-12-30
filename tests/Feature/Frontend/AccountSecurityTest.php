<?php

namespace Tests\Feature\Frontend;

use App\Domains\Auth\Models\User;
use App\Exceptions\GeneralException;
use App\Exceptions\ReportableException;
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
}
