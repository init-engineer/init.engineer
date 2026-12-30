<?php

namespace Tests\Feature\Frontend;

use App\Domains\Auth\Models\User;
use App\Domains\Auth\Services\UserService;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Class RegistrationTest.
 *
 * @extends TestCase
 */
class RegistrationTest extends TestCase
{
    public function test_the_register_route_exists()
    {
        $this->get('/register')->assertOk();
    }

    public function test_registration_requires_validation()
    {
        $response = $this->post('/register');

        $response->assertSessionHasErrors(['name', 'email', 'password', 'terms']);
    }

    public function test_email_must_be_unique()
    {
        User::factory()->create(['email' => 'john@example.com']);

        $response = $this->post('/register', [
            'name' => 'John Doe',
            'email' => 'john@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);

        $response->assertSessionHasErrors('email');
    }

    public function test_password_must_be_confirmed()
    {
        $response = $this->post('/register', [
            'name' => 'John Doe',
            'email' => 'john@example.com',
            'password' => 'password',
        ]);

        $response->assertSessionHasErrors('password');
    }

    public function test_passwords_must_be_equivalent()
    {
        $response = $this->post('/register', [
            'name' => 'John Doe',
            'email' => 'john@example.com',
            'password' => 'password',
            'password_confirmation' => 'not_the_same',
        ]);

        $response->assertSessionHasErrors('password');
    }

    public function test_user_registration_can_be_disabled()
    {
        config(['boilerplate.access.user.registration' => false]);

        $this->get('/register')->assertStatus(404);
    }

    /** @test */
    // public function a_user_can_register_an_account()
    // {
    //     $this->post('/register', [
    //         'name' => 'John Doe',
    //         'email' => 'john@example.com',
    //         'password' => 'OC4Nzu270N!QBVi%U%qX',
    //         'password_confirmation' => 'OC4Nzu270N!QBVi%U%qX',
    //         'terms' => '1',
    //     ])->assertRedirect(route(homeRoute()));

    //     $user = resolve(UserService::class)
    //         ->where('email', 'john@example.com')
    //         ->firstOrFail();

    //     $this->assertSame($user->name, 'John Doe');
    //     $this->assertTrue(Hash::check('OC4Nzu270N!QBVi%U%qX', $user->password));
    // }

    public function test_a_user_cant_register_an_account_if_they_dont_accept_the_terms()
    {
        $response = $this->post('/register', [
            'name' => 'John Doe',
            'email' => 'john@example.com',
            'password' => 'OC4Nzu270N!QBVi%U%qX',
            'password_confirmation' => 'OC4Nzu270N!QBVi%U%qX',
        ]);

        $response->assertSessionHasErrors(['terms']);
    }
}
