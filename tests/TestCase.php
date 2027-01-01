<?php

namespace Tests;

use App\Domains\Auth\Http\Middleware\TwoFactorAuthenticationStatus;
use App\Domains\Auth\Models\Role;
use App\Domains\Auth\Models\User;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Foundation\Testing\Attributes\Seed;

/**
 * Class TestCase.
 *
 * @extends BaseTestCase
 */
// Seed before opening the per-test transaction. MySQL TRUNCATE implicitly commits it otherwise.
#[Seed]
abstract class TestCase extends BaseTestCase
{
    use CreatesApplication,
        RefreshDatabase;

    /**
     * @return void
     */
    public function setUp(): void
    {
        parent::setUp();

        // Keep password validation offline. Only the external breach lookup is stubbed.
        $this->mock(\Illuminate\Contracts\Validation\UncompromisedVerifier::class)
            ->shouldReceive('verify')->andReturn(true);

        $this->withoutMiddleware(RequirePassword::class);
        $this->withoutMiddleware(TwoFactorAuthenticationStatus::class);
    }

    /**
     * @return Role
     */
    protected function getAdminRole(): Role
    {
        return Role::find(1);
    }

    /**
     * @return User
     */
    protected function getMasterAdmin(): User
    {
        return User::find(1);
    }

    /**
     * @param bool $admin = false
     */
    protected function loginAsAdmin($admin = false)
    {
        if (!$admin) {
            $admin = $this->getMasterAdmin();
        }

        $this->actingAs($admin);

        return $admin;
    }

    /**
     * ...
     */
    protected function logout()
    {
        return auth()->logout();
    }
}
