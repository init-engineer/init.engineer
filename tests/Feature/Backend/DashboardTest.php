<?php

namespace Tests\Feature\Backend;

use App\Domains\Auth\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Class DashboardTest.
 *
 * @extends TestCase
 */
class DashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_unauthenticated_users_cant_access_admin_dashboard()
    {
        $this->get('/admin/dashboard')->assertRedirect('/login');
    }

    public function test_not_authorized_users_cant_access_admin_dashboard()
    {
        $this->actingAs(User::factory()->user()->create());

        $response = $this->get('/admin/dashboard');

        $response->assertRedirect('/');

        $response->assertSessionHas('flash_danger', __('You do not have access to do that.'));
    }

    public function test_admin_can_access_admin_dashboard()
    {
        $this->loginAsAdmin();

        $this->get('/admin/dashboard')->assertOk();
    }
}
