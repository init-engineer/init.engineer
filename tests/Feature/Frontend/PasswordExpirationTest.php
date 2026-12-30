<?php

namespace Tests\Feature\Frontend;

use App\Domains\Auth\Models\User;
use Tests\TestCase;

/**
 * Class PasswordExpirationTest.
 *
 * @extends TestCase
 */
class PasswordExpirationTest extends TestCase
{
    public function test_a_user_can_access_the_password_expired()
    {
        config(['boilerplate.access.user.password_expires_days' => 30]);

        $user = User::factory()->create();

        $this->actingAs($user);

        $this->get('/password/expired')->assertOk();
    }

    public function test_a_user_with_an_expired_password_cannot_access_dashboard()
    {
        $user = User::factory()->passwordExpired()->create();

        $this->actingAs($user);

        $response = $this->get('/dashboard')->assertRedirect('/password/expired');

        $response->assertSessionHas('flash_warning', __('Your password has expired. We require you to change your password every :days days for security purposes.', [
            'days' => config('boilerplate.access.user.password_expires_days'),
        ]));
    }

    public function test_a_user_with_an_expired_password_cannot_access_account()
    {
        $user = User::factory()->passwordExpired()->create();

        $this->actingAs($user);

        $response = $this->get('/account')->assertRedirect('/password/expired');

        $response->assertSessionHas('flash_warning', __('Your password has expired. We require you to change your password every :days days for security purposes.', [
            'days' => config('boilerplate.access.user.password_expires_days'),
        ]));
    }

    public function test_password_expiration_update_requires_validation()
    {
        $this->actingAs(User::factory()->create());

        $response = $this->patch('/password/expired');

        $response->assertSessionHasErrors(['current_password', 'password']);
    }

    public function test_incorrect_current_password_does_not_reset_the_expiration_clock(): void
    {
        $user = User::factory()->passwordExpired()->create(['password' => 'current-test-password']);
        $this->actingAs($user)->patch('/password/expired', [
            'current_password' => 'wrong-password',
            'password' => 'OC4Nzu270N!QBVi%U%qX',
            'password_confirmation' => 'OC4Nzu270N!QBVi%U%qX',
        ])->assertSessionHas('flash_danger', __('That is not your old password.'));

        $this->assertSame($user->password, $user->fresh()->password);
        $this->get('/account')->assertRedirect('/password/expired');
    }

    public function test_a_user_can_update_their_expired_password()
    {
        $user = User::factory()->passwordExpired()->create();

        $this->actingAs($user);

        $this->get('/account')->assertRedirect('/password/expired');

        $response = $this->patch('/password/expired', [
            'current_password' => 'secret',
            'password' => 'OC4Nzu270N!QBVi%U%qX',
            'password_confirmation' => 'OC4Nzu270N!QBVi%U%qX',
        ])->assertRedirect('/account');

        $response->assertSessionHas('flash_success', __('Password successfully updated.'));

        $this->get('/account')->assertOk();
    }
}
