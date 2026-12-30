<?php

namespace Tests\Feature;

use App\Domains\Auth\Models\User;
use Tests\TestCase;

class UpgradeSecurityTest extends TestCase
{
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
}
