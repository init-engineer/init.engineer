<?php

namespace Tests\Feature\Frontend;

use App\Domains\Auth\Models\User;
use Tests\TestCase;

/**
 * Class DashboardTest.
 *
 * @extends TestCase
 */
class DashboardTest extends TestCase
{
    public function test_only_authenticated_users_can_access_their_account()
    {
        $this->get('/dashboard')->assertRedirect('/login');

        $this->actingAs(User::factory()->user()->create());

        $this->get('/dashboard')->assertOk();
    }
}
