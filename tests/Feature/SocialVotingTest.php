<?php

namespace Tests\Feature;

use App\Domains\Auth\Models\User;
use App\Domains\Social\Jobs\Publish\DiscordPublishJob;
use App\Domains\Social\Models\Cards;
use App\Domains\Social\Models\Platform;
use App\Domains\Social\Models\Reviews;
use App\Domains\Social\Notifications\Frontend\PublishNotification;
use App\Domains\Social\Services\Moderation\ModerationGate;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class SocialVotingTest extends TestCase
{
    private Cards $card;
    private string $path;

    public function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->card = Cards::create([
            'model_type' => User::class, 'model_id' => User::factory()->user()->create()->id,
            'content' => 'Voting fixture', 'active' => false,
        ]);
        $this->path = "/api/social/cards/{$this->card->id}";
    }

    public function test_a_long_mobile_user_agent_does_not_prevent_a_vote(): void
    {
        $agent = 'Mozilla/5.0 '.str_repeat('Mobile WebView ', 15);
        $this->actingAs(User::factory()->user()->create())
            ->postJson("$this->path/voting/1", [], ['User-Agent' => $agent])->assertOk();
        $this->assertSame(substr($agent, 0, 191), $this->card->reviews()->sole()->user_agent);
    }

    public function test_retries_return_the_saved_choice_and_never_change_the_vote(): void
    {
        Notification::fake();
        $this->actingAs(User::factory()->user()->unconfirmed()->create());
        $this->getJson("$this->path/voted")->assertExactJson(['voted' => false]);
        $saved = ['voted' => true, 'selector' => false, 'count' => ['yes' => 0, 'no' => 1]];
        foreach ([0, 0, 1] as $choice) {
            $this->postJson("$this->path/voting/$choice")->assertOk()->assertExactJson($saved);
        }
        $this->getJson("$this->path/voted")->assertExactJson($saved);
        $this->assertSame(-1, $this->card->reviews()->sole()->point);
        $this->actingAs(User::factory()->user()->create())->postJson("$this->path/voting/1")
            ->assertExactJson(['voted' => true, 'selector' => true, 'count' => ['yes' => 1, 'no' => 1]]);
        $this->assertFalse($this->card->fresh()->active);
        Queue::assertNothingPushed();
        Notification::assertNothingSent();
    }

    public function test_failed_approval_email_does_not_mask_the_vote_or_skip_publication(): void
    {
        Platform::create([
            'name' => 'Test delivery', 'type' => Platform::TYPE_DISCORD,
            'action' => Platform::ACTION_PUBLISH, 'active' => true,
        ]);
        $admin = User::factory()->admin()->create();
        $admin->createTwoFactorAuth();
        $admin->enableTwoFactorAuth();
        $this->actingAs($admin->fresh());
        $attempts = 0;
        Event::listen(NotificationSending::class, function ($event) use (&$attempts) {
            if ($event->notification instanceof PublishNotification) {
                $attempts++;
                throw new \RuntimeException('Synthetic mail failure');
            }
        });
        Log::spy();

        foreach ([1, 2] as $attempt) {
            $this->postJson("$this->path/voting/1")->assertOk()
                ->assertJsonPath('selector', true)->assertJsonPath('count.yes', 1);
            $this->assertTrue($this->card->fresh()->active);
            $this->assertSame(1, $this->card->reviews()->count());
            Queue::assertPushed(DiscordPublishJob::class, 1);
        }
        $this->card->sendPublishNotification();
        $this->assertSame(1, $attempts);
        $this->assertDatabaseHas('social_delivery_claims', ['card_id' => $this->card->id, 'purpose' => 'approval']);
        Log::shouldHaveReceived('error')->once()->withArgs(fn ($message, $context) =>
            $context === ['card_id' => $this->card->id, 'exception_type' => \RuntimeException::class]
        );
    }

    public function test_a_failed_review_write_rolls_back_approval_and_schedules_nothing(): void
    {
        Notification::fake();
        $this->loginAsAdmin();
        Reviews::creating(fn () => throw new \RuntimeException('Synthetic write failure'));
        $this->postJson("$this->path/voting/1")->assertRedirect();
        $this->assertFalse($this->card->fresh()->active);
        $this->assertFalse($this->card->reviews()->exists());
        Notification::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_review_rows_include_only_the_viewers_allowed_vote_state(): void
    {
        $voter = User::factory()->user()->create();
        $this->actingAs($voter)->postJson("$this->path/voting/0")->assertOk();
        $this->assertRow(['point' => '-1', 'yes' => '0', 'no' => '1']);
        $this->actingAs(User::factory()->user()->create());
        $this->assertRow([]);
        $this->actingAs($this->getMasterAdmin());
        $this->assertRow(['yes' => '0', 'no' => '1']);
    }

    public function test_guest_inactive_and_held_card_votes_do_not_write(): void
    {
        $this->get('/cards/review')->assertRedirect(route('frontend.auth.login'));
        $this->postJson("$this->path/voting/1")->assertUnauthorized();
        $this->actingAs(User::factory()->user()->inactive()->create())
            ->postJson("$this->path/voting/1")->assertForbidden();
        app(ModerationGate::class)->hold($this->card, ['risk']);
        $this->actingAs(User::factory()->user()->create());
        $this->get('/cards/review')->assertOk()->assertDontSee('Voting fixture');
        $this->postJson("$this->path/voting/1")->assertRedirect();
        $this->assertFalse($this->card->reviews()->exists());
    }

    private function assertRow(array $attributes): void
    {
        $html = $this->get('/cards/review')->assertOk()->getContent();
        $dom = new \DOMDocument();
        $dom->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
        $row = (new \DOMXPath($dom))->query('//review-button[@cid="'.$this->card->id.'"]')->item(0);
        $this->assertNotNull($row);
        foreach (['point', 'yes', 'no'] as $key) {
            $this->assertSame($attributes[$key] ?? null, $row->hasAttribute($key) ? $row->getAttribute($key) : null);
        }
    }
}
