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

    public function test_blocked_card_does_not_expose_comments_or_links_or_accept_writes(): void
    {
        $card = $this->card(active: true, blocked: true);
        $this->link($card);
        $card->comments()->create(['comment_id' => 'c-1', 'content' => 'old comment']);
        $path = "/api/social/cards/{$card->id}";
        $this->get(route('frontend.social.cards.show', ['id' => $card->id]))->assertOk()
            ->assertDontSee('<card-tag-list', false)->assertDontSee('<comments-list', false);
        $this->getJson("$path/comments")->assertNotFound()->assertDontSee('old comment');
        $this->getJson("$path/links")->assertNotFound()->assertDontSee('example.test/post');
        $this->actingAs(User::factory()->user()->create())
            ->postJson("$path/comments", ['comments' => 'new comment'])->assertNotFound();
        $this->postJson("$path/comments", [])->assertNotFound();
        $this->assertSame(1, $card->comments()->count());
        $this->actingAs($this->getMasterAdmin())->getJson("$path/comments")->assertNotFound();
    }

    public function test_blocked_cards_cannot_be_republished_by_voting(): void
    {
        $card = $this->card(blocked: true);
        $this->enablePublishing();
        $this->actingAs($this->verifiedAdmin())->postJson("/api/social/cards/{$card->id}/voting/1")
            ->assertNotFound();
        $this->assertFalse($card->fresh()->isActive());
        $this->assertFalse($card->reviews()->exists());
        Notification::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_pending_cards_allow_comments_and_only_published_cards_show_links(): void
    {
        $card = $this->card();
        $this->link($card);
        $path = "/api/social/cards/{$card->id}";
        $this->getJson("$path/links")->assertNotFound();
        $this->getJson("$path/comments")->assertOk();
        $this->postJson("$path/comments", ['comments' => 'member only'])->assertUnauthorized();
        $this->actingAs(User::factory()->user()->create(['created_at' => now()->subDays(8)]))
            ->postJson("$path/comments", ['comments' => 'member comment'])->assertSuccessful();
        $this->getJson("$path/comments")->assertOk()->assertJsonPath('data.0.content', 'member comment');
        $card->update(['active' => true]);
        $this->getJson("$path/links")->assertOk()->assertJsonPath('data.0.url', 'https://example.test/post');
    }

    public function test_replies_are_isolated_even_when_two_cards_share_a_comment_identifier(): void
    {
        $card = $this->card(active: true);
        $blocked = $this->card(active: true, blocked: true);
        $card->comments()->create(['comment_id' => 'thread', 'content' => 'visible parent']);
        $card->comments()->create(['reply' => 'thread', 'content' => 'visible reply']);
        $blocked->comments()->create(['reply' => 'thread', 'content' => 'other reply']);

        $this->getJson("/api/social/cards/{$card->id}/comments")->assertOk()
            ->assertJsonCount(1, 'data.0.replys')->assertJsonPath('data.0.replys.0.content', 'visible reply')
            ->assertDontSee('other reply');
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

    private function link(Cards $card): void
    {
        $card->platformCards()->create([
            'platform_type' => Platform::TYPE_LOCAL, 'platform_id' => 1,
            'platform_url' => 'https://example.test/post',
        ]);
    }
}
