<?php

namespace Tests\Feature;

use App\Domains\Auth\Models\User;
use App\Domains\Auth\Notifications\Frontend\VerifyEmail;
use App\Domains\Auth\Services\UserService;
use App\Domains\Social\Events\Cards\ArticleCreated;
use App\Domains\Social\Events\Cards\PictureCreated;
use App\Domains\Social\Jobs\Publish\FacebookPublishJob;
use App\Domains\Social\Models\Cards;
use App\Domains\Social\Models\Comments;
use App\Domains\Social\Models\Platform;
use App\Domains\Social\Services\Image\ImagesGenerator;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Socialite\Two\User as SocialUser;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SocialSubmissionVerificationTest extends TestCase
{
    private const CONTENT = 'A synthetic submission long enough for both forms.';

    private Cards $card;

    public function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        Storage::fake();

        $this->card = Cards::create([
            'model_type' => User::class, 'model_id' => 1, 'content' => 'Existing card', 'active' => true,
        ]);
        $this->card->comments()->create(['comment_id' => 'parent', 'content' => 'Existing comment']);
        Platform::create([
            'name' => 'Test notifications', 'type' => Platform::TYPE_FACEBOOK,
            'action' => Platform::ACTION_NOTIFICATION, 'active' => true,
        ]);

        $generator = $this->mock(ImagesGenerator::class);
        $generator->shouldReceive('content', 'theme', 'font')->andReturnSelf();
        $generator->shouldReceive('build')->andReturn(['picture' => 'sample.png', 'ads' => ['result' => false]]);
    }

    public static function submissions(): iterable
    {
        foreach (['article', 'picture', 'comment', 'reply'] as $entry) {
            yield "new $entry" => [$entry, true];
            yield "existing $entry" => [$entry, false];
        }
    }

    #[DataProvider('submissions')]
    public function test_email_accounts_must_verify_before_writing(string $entry, bool $new): void
    {
        if ($new) {
            $credentials = ['email' => 'member@sample.edu.test', 'password' => 'Qf!7pG6*rX9kZ0m2'];
            $this->post('/register', $credentials + [
                'name' => 'Test Member', 'terms' => '1', 'password_confirmation' => $credentials['password'],
                'email_verified_at' => now(),
            ])->assertSessionHasNoErrors()->assertRedirect();
            $user = User::whereEmail($credentials['email'])->sole();
            Notification::assertSentTo($user, VerifyEmail::class);
            $this->post('/login', $credentials)->assertSessionHasNoErrors();
            $this->assertAuthenticatedAs($user);
            Notification::fake();
        } else {
            $user = User::factory()->user()->unconfirmed()->create([
                'created_at' => now()->subYears(2), 'password_changed_at' => now(),
            ]);
            $this->actingAs($user);
        }

        $this->assertFalse($user->hasVerifiedEmail());
        $this->assertRejected($entry);
        $this->post('/email/resend')->assertSessionHas('resent');
        $link = Notification::sent($user, VerifyEmail::class)->sole()->toMail($user)->actionUrl;
        $this->get($link)->assertRedirect();
        $this->assertTrue($user->fresh()->hasVerifiedEmail());

        if ($new) {
            $this->submit($entry)->assertForbidden()->assertJsonPath('code', 'registration_wait');
            $this->travel(168)->hours();
        }

        if (in_array($entry, ['article', 'picture'], true)) {
            $this->get("/cards/publish/$entry")->assertOk()->assertSee("<publish-$entry", false);
        }
        $response = $this->submit($entry)->assertSuccessful();
        if (in_array($entry, ['article', 'picture'], true)) {
            $card = Cards::findOrFail($response->json('data.id'));
            $this->assertSame($user->id, $card->model_id);
            $this->assertFalse($card->isActive());
            $this->assertSame($entry, $card->config['type']);
            Queue::assertPushed(FacebookPublishJob::class, 1);
            if ($entry === 'picture') {
                $this->assertCount(1, Storage::allFiles('private/cards/custom'));
                $this->assertSame([], Storage::allFiles('public'));
            }
        } else {
            $comment = Comments::findOrFail($response->json('data.id'));
            $this->assertSame((string) $user->id, (string) $comment->user_id);
            $this->assertSame($this->card->id, $comment->card_id);
            Queue::assertNothingPushed();
        }
    }

    public function test_guests_and_inactive_sessions_cannot_write(): void
    {
        $this->get('/cards/publish/article')->assertRedirect('/login');
        $this->getJson("/api/social/cards/{$this->card->id}/comments")->assertOk();
        foreach (['article', 'picture', 'comment', 'reply'] as $entry) {
            $this->submit($entry)->assertUnauthorized();
        }
        $this->actingAs(User::factory()->user()->inactive()->create());
        foreach (['article', 'picture', 'comment', 'reply'] as $entry) {
            $this->submit($entry)->assertForbidden();
        }
        Queue::assertNothingPushed();
        Notification::assertNothingSent();
    }

    public function test_browsing_and_resend_remain_available_before_verification(): void
    {
        $this->actingAs(User::factory()->user()->unconfirmed()->create());
        foreach (['article', 'picture'] as $type) {
            $this->get("/cards/publish/$type")->assertRedirect('/email/verify')->assertSessionHas('flash_warning');
        }
        $this->post('/api/social/cards/publish/article')->assertRedirect('/email/verify');
        $this->get('/email/verify')->assertOk()->assertSee(route('frontend.auth.verification.resend'));
        $this->get("/cards/show/{$this->card->id}")->assertOk()->assertSee('<comments-list', false)
            ->assertDontSee('<comments-reply', false)->assertSee(route('frontend.auth.verification.notice'));
        $this->getJson("/api/social/cards/{$this->card->id}/comments")->assertOk()
            ->assertJsonPath('data.0.content', 'Existing comment');
        $this->postJson('/api/social/cards/publish/picture', [])->assertForbidden();
        $this->postJson("/api/social/cards/{$this->card->id}/comments", [])->assertForbidden();
        $this->card->update(['blockade' => true]);
        $this->submit('comment')->assertNotFound();
    }

    public function test_social_verification_must_belong_to_the_current_address(): void
    {
        $profile = (new SocialUser)->map(['id' => 'test-provider', 'email' => 'verified@example.test'])
            ->setRaw(['email' => 'verified@example.test', 'email_verified' => true]);
        $user = app(UserService::class)->registerProvider($profile, 'google');
        $this->actingAs($user);
        $this->submit('comment')->assertForbidden()->assertJsonPath('code', 'registration_wait');
        $this->travel(168)->hours();
        $this->submit('comment')->assertSuccessful();
        config(['boilerplate.access.user.change_email' => true]);
        $oldLink = (new VerifyEmail)->toMail($user)->actionUrl;
        $this->patch('/profile/update', ['name' => 'Example', 'email' => 'changed@example.test'])
            ->assertSessionHasNoErrors();
        $this->get($oldLink);
        $this->assertFalse(app(UserService::class)->registerProvider($profile, 'google')->hasVerifiedEmail());
        Notification::fake();
        $this->assertRejected('article');
        $this->assertRejected('comment');
    }

    public function test_binding_or_a_legacy_timestamp_alone_does_not_grant_access(): void
    {
        $provider = ['provider' => 'github', 'provider_id' => 'bound'];
        $user = User::factory()->user()->unconfirmed()->create($provider);
        $this->actingAs($user);
        $this->assertRejected('picture');
        $missing = User::factory()->user()->create(['provider' => 'github', 'provider_id' => 'legacy', 'email' => null]);
        $this->actingAs($missing);
        $this->assertRejected('reply');
    }

    public function test_admin_address_change_invalidates_verification_even_for_an_existing_session(): void
    {
        $user = User::factory()->user()->create();
        $this->loginAsAdmin();
        $this->patch("/admin/auth/user/{$user->id}", [
            'type' => User::TYPE_USER, 'name' => 'Renamed', 'email' => $user->email,
        ])->assertSessionHasNoErrors();
        $this->assertTrue($user->fresh()->hasVerifiedEmail());
        $this->patch("/admin/auth/user/{$user->id}", [
            'type' => User::TYPE_USER, 'name' => $user->name, 'email' => 'replacement@example.test',
        ])->assertSessionHasNoErrors();
        $this->assertNull($user->fresh()->email_verified_at);
        $this->actingAs($user);
        $this->assertRejected('comment');
    }

    private function assertRejected(string $entry): void
    {
        $cards = Cards::withTrashed()->count();
        $comments = Comments::withTrashed()->count();
        $ads = DB::table('social_cards_ads')->count();
        Event::fakeFor(function () use ($entry) {
            $this->submit($entry)->assertForbidden()
                ->assertJsonPath('code', 'email_verification_required')
                ->assertJsonPath('redirect', route('frontend.auth.verification.notice'))
                ->assertJsonPath('message', __('Verify your email address before submitting a post or comment.'));
            Event::assertNotDispatched(ArticleCreated::class);
            Event::assertNotDispatched(PictureCreated::class);
        }, [ArticleCreated::class, PictureCreated::class]);
        $this->assertDatabaseCount('social_cards', $cards);
        $this->assertDatabaseCount('social_comments', $comments);
        $this->assertDatabaseCount('social_cards_ads', $ads);
        app(ImagesGenerator::class)->shouldNotHaveReceived('content');
        $this->assertSame([], Storage::allFiles());
        Notification::assertNothingSent();
        Queue::assertNothingPushed();
        Mail::assertNothingOutgoing();
        Http::assertNothingSent();
    }

    private function submit(string $entry): TestResponse
    {
        $data = [
            'content' => self::CONTENT, 'anonymous' => true, 'model_id' => 1, 'user_id' => 1,
            'email_verified_at' => now(), 'verified' => true,
        ];

        return match ($entry) {
            'article' => $this->postJson('/api/social/cards/publish/article', $data + [
                'config' => ['theme' => 'black-green', 'font' => 'auraka'],
            ]),
            'picture' => $this->post('/api/social/cards/publish/picture', $data + [
                'picture' => UploadedFile::fake()->image('sample.png', 10, 10),
            ], ['Accept' => 'application/json']),
            // CommentsReply and ordinary comments use the same endpoint.
            'comment', 'reply' => $this->postJson("/api/social/cards/{$this->card->id}/comments", $data + [
                'comments' => 'Test comment', 'reply' => $entry === 'reply' ? 'parent' : null,
            ]),
        };
    }
}
