<?php

namespace Tests\Feature;

use App\Domains\Auth\Http\Middleware\TwoFactorAuthenticationStatus;
use App\Domains\Auth\Models\User;
use App\Domains\Social\Jobs\Publish\FacebookPublishJob;
use App\Domains\Social\Models\Cards;
use App\Domains\Social\Models\Platform;
use App\Domains\Social\Notifications\Frontend\PublishNotification;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class SocialCardSecurityTest extends TestCase
{
    public function setUp(): void
    {
        parent::setUp();
        $this->withMiddleware(TwoFactorAuthenticationStatus::class);
        config([
            'boilerplate.access.user.admin_requires_2fa' => true,
            'boilerplate.access.user.password_expires_days' => 30,
        ]);
        Notification::fake();
        Queue::fake();
    }

    public function test_an_admin_without_two_factor_cannot_approve(): void
    {
        $this->assertApprovalDenied($this->getMasterAdmin(), '/account/2fa/enable');
    }

    public function test_disabling_the_web_admin_prompt_does_not_relax_the_publication_api(): void
    {
        config(['boilerplate.access.user.admin_requires_2fa' => false]);
        $this->assertApprovalDenied($this->getMasterAdmin(), '/account/2fa/enable');
    }

    public function test_an_admin_with_an_expired_password_cannot_approve(): void
    {
        $admin = $this->verifiedAdmin();
        $admin->forceFill(['password_changed_at' => now()->subDays(31)])->save();
        $this->assertApprovalDenied($admin, '/password/expired');
    }

    public function test_approval_publishes_and_records_only_the_selected_card_once(): void
    {
        $card = $this->card();
        $other = $this->card(active: true);
        $other->forceFill(['updated_at' => now()->addMinute()])->save();
        $this->enablePublishing();
        $admin = $this->verifiedAdmin();

        $this->actingAs($admin);
        foreach ([1, 2] as $attempt) {
            $this->postJson("/api/social/cards/{$card->id}/voting/1")
                ->assertOk()->assertJsonPath('count.yes', 1);
        }
        $this->assertTrue($card->fresh()->isActive());
        $this->assertSame(1, $card->reviews()->where('model_id', $admin->id)->count());
        $this->assertFalse($other->reviews()->exists());
        Notification::assertSentToTimes($card, PublishNotification::class, 1);
        Queue::assertPushed(FacebookPublishJob::class, 1);
    }

    public function test_regular_votes_and_an_admin_no_vote_do_not_require_approval_or_publish(): void
    {
        $card = $this->card();
        $this->enablePublishing();
        $this->actingAs(User::factory()->user()->create())->postJson("/api/social/cards/{$card->id}/voting/1")
            ->assertOk()->assertJsonPath('count.yes', 1);
        $this->actingAs($this->getMasterAdmin())->postJson("/api/social/cards/{$card->id}/voting/0")
            ->assertOk()->assertJsonPath('count.no', 1);
        $this->assertFalse($card->fresh()->isActive());
        Notification::assertNothingSent();
        Queue::assertNothingPushed();
    }

    private function assertApprovalDenied(User $user, string $destination): void
    {
        $card = $this->card();
        $this->enablePublishing();
        $path = "/api/social/cards/{$card->id}/voting/1";
        $this->actingAs($user)->postJson($path)->assertForbidden()->assertJsonPath('redirect', url($destination));
        $this->post($path)->assertRedirect($destination);
        $this->assertFalse($card->fresh()->isActive());
        $this->assertFalse($card->reviews()->exists());
        Notification::assertNothingSent();
        Queue::assertNothingPushed();
    }

    private function verifiedAdmin(): User
    {
        $admin = User::factory()->admin()->create();
        $admin->createTwoFactorAuth();
        $admin->enableTwoFactorAuth();

        return $admin->fresh();
    }

    private function card(bool $active = false, bool $blocked = false): Cards
    {
        return Cards::create([
            'model_type' => User::class, 'model_id' => User::factory()->user()->create()->id,
            'content' => 'A test card', 'active' => $active, 'blockade' => $blocked,
        ]);
    }

    private function enablePublishing(): void
    {
        Platform::create([
            'name' => 'Test publishing', 'type' => Platform::TYPE_FACEBOOK,
            'action' => Platform::ACTION_PUBLISH, 'active' => true,
        ]);
    }
}
