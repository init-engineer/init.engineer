<?php

namespace Tests\Feature\Frontend;

use App\Domains\Auth\Models\User;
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
}
