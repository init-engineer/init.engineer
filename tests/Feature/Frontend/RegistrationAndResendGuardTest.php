<?php

namespace Tests\Feature\Frontend;

use App\Domains\Auth\Models\User;
use App\Domains\Auth\Notifications\Frontend\VerifyEmail;
use App\Domains\Social\Services\Posting\PostingAttempt;
use App\Domains\Social\Services\Posting\PostingGuard;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

final class RegistrationAndResendGuardTest extends TestCase
{
    private const URL = 'https://www.google.com/recaptcha/api/siteverify';
    private const PASS = ['success' => true, 'hostname' => 'localhost'];
    private const TOKEN = 'g-recaptcha-response';

    public function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        config([
            'app.url' => 'http://localhost',
            'boilerplate.access.captcha.configs.site_key' => 'test-site',
            'boilerplate.access.captcha.configs.secret_key' => 'test-secret',
            'boilerplate.access.user.change_email' => true,
        ]);
    }

    private function registration(int $index): array
    {
        return [
            'name' => 'Test member',
            'email' => "member$index@sample.edu.test",
            'password' => 'Qf!7pG6*rX9kZ0m2',
            'password_confirmation' => 'Qf!7pG6*rX9kZ0m2',
            'terms' => '1',
        ];
    }

    public function test_burst_needs_session_corroboration_and_a_receipt_never_creates_or_notifies_twice(): void
    {
        config(['risk_challenge.registration_burst' => 'enforce']);
        Http::fake([self::URL => Http::response(self::PASS)]);
        $cookie = config('session.cookie');
        $session = Str::random(40);
        $this->withCredentials()->withCookie($cookie, $session);
        $this->postJson('/register', $this->registration(1) + ['burst' => true, 'actorOverages' => 99])->assertCreated();
        $this->postJson('/register', $this->registration(2))->assertCreated();
        $this->withCookie($cookie, Str::random(40))->postJson('/register', $this->registration(3))->assertCreated();
        $this->withCookie($cookie, $session);
        $header = ['Idempotency-Key' => (string) Str::uuid()];
        $input = $this->registration(4);
        $this->postJson('/register', $input, $header)->assertUnprocessable()->assertJsonPath('status', 'required');
        $this->assertDatabaseMissing('users', ['email' => $input['email']]);
        Http::assertNothingSent();
        $this->postJson('/register', $input + [self::TOKEN => 'one-use'], $header)->assertCreated();
        $this->postJson('/register', $input, $header)->assertCreated()->assertExactJson([]);
        $this->postJson('/register', $this->registration(5), $header)->assertConflict();
        $user = User::whereEmail($input['email'])->sole();
        $this->assertFalse($user->hasVerifiedEmail());
        $this->assertGuest();
        Notification::assertSentToTimes($user, VerifyEmail::class, 1);
        $this->assertSame(0, app(PostingGuard::class)->resends($user));
        Http::assertSentCount(1);
    }

    public function test_original_registration_captcha_is_mandatory_and_reused_only_for_that_request(): void
    {
        config(['risk_challenge.registration_burst' => 'enforce', 'boilerplate.access.captcha.registration' => true]);
        Http::fake([self::URL => Http::response(self::PASS)]);
        $this->withCredentials()->withCookie(config('session.cookie'), Str::random(40));
        $this->postJson('/register', $this->registration(1))->assertJsonValidationErrors(self::TOKEN);
        $this->postJson('/register?g-recaptcha-response=ignored', $this->registration(1))->assertJsonValidationErrors(self::TOKEN);
        foreach ([1, 2, 3] as $i) {
            $this->postJson('/register', $this->registration($i) + [self::TOKEN => "synthetic-$i"])->assertCreated();
        }
        Http::assertSentCount(3);
        $this->assertSame(1, Cache::get('challenge:'.now()->toDateString().':enforce:registration_burst:verified'));
    }

    public function test_guest_excess_uses_successes_only_and_expires_without_using_burst_observations(): void
    {
        config(['risk_challenge.registration_burst' => 'off', 'risk_challenge.repeated_excess' => 'enforce']);
        $this->withCredentials()->withCookie(config('session.cookie'), Str::random(40));
        $this->postJson('/register', ['terms' => '1'])->assertUnprocessable();
        foreach ([1, 2, 3, 4] as $i) {
            $this->postJson('/register', $this->registration($i))->assertCreated();
        }
        $this->postJson('/register', $this->registration(5))->assertUnprocessable()->assertJsonPath('status', 'required');
        $this->travel(10)->minutes();
        $this->postJson('/register', $this->registration(5))->assertCreated();
        Http::assertNothingSent();
    }

    public function test_burst_observation_stays_passive_and_disabling_signals_does_not_disable_validation(): void
    {
        $this->withCredentials()->withCookie(config('session.cookie'), Str::random(40));
        foreach ([1, 2, 3] as $i) {
            $this->postJson('/register', $this->registration($i) + [self::TOKEN => 'ignored'])->assertCreated();
        }
        $count = 'challenge:'.now()->toDateString().':observe:registration_burst:observed';
        $this->assertSame(1, Cache::get($count));
        config(['risk_challenge.registration_burst' => 'off', 'risk_challenge.repeated_excess' => 'off']);
        $this->postJson('/register', $this->registration(4))->assertCreated();
        $this->postJson('/register', $this->registration(4))->assertJsonValidationErrors('email');
        $this->assertSame(1, Cache::get($count));
        Http::assertNothingSent();
    }

    public function test_resend_rechecks_the_target_and_quotas_without_double_charging_a_retry(): void
    {
        config(['posting_guard.rules.resend_hour.mode' => 'enforce', 'risk_challenge.abnormal_resend' => 'enforce']);
        Http::fake([self::URL => Http::sequence()
            ->push(['success' => false, 'error-codes' => ['timeout-or-duplicate']])
            ->push(self::PASS)]);
        $user = User::factory()->unconfirmed()->create([
            'email' => 'initial@example.test', 'provider' => 'facebook', 'provider_id' => 'sample',
        ]);
        $this->actingAs($user);
        $this->postJson('/email/resend', ['abnormalAccountResend' => true])->assertAccepted();
        $this->postJson('/email/resend')->assertAccepted();
        $header = ['Idempotency-Key' => (string) Str::uuid()];
        $edit = ['email' => 'changed@example.test'];
        $this->postJson('/email/resend', $edit, $header)->assertUnprocessable()->assertJsonPath('status', 'required');
        $this->postJson('/email/resend', $edit + [self::TOKEN => 'expired'], $header)
            ->assertUnprocessable()->assertJsonPath('status', 'expired_or_duplicate');
        $this->assertSame('initial@example.test', $user->fresh()->email);
        $this->assertSame(2, app(PostingGuard::class)->resends($user));
        $this->postJson('/email/resend', $edit + [self::TOKEN => 'ok'], $header)->assertAccepted();
        $this->postJson('/email/resend', $edit, $header)->assertAccepted();
        $this->postJson('/email/resend', $edit, $header)->assertTooManyRequests()->assertHeader('Retry-After', '60');
        $this->travel(1)->minute();
        $this->postJson('/email/resend', ['email' => 'different@example.test'], $header)->assertConflict();
        $this->postJson('/email/resend', ['email' => 'different@example.test', self::TOKEN => 'unused'])
            ->assertTooManyRequests()->assertHeader('Retry-After', '3540');
        $this->assertSame('changed@example.test', $user->fresh()->email);
        $this->assertFalse($user->fresh()->hasVerifiedEmail());
        $this->assertSame(3, app(PostingGuard::class)->resends($user));
        Notification::assertSentToTimes($user, VerifyEmail::class, 3);
        Http::assertSentCount(2);
        $this->assertStringNotContainsString('example.test', DB::table('social_posting_events')->get()->toJson());
    }

    public function test_observed_resends_do_not_feed_enforced_excess_and_a_verified_account_is_skipped(): void
    {
        config(['risk_challenge.repeated_excess' => 'enforce']);
        $user = User::factory()->unconfirmed()->create();
        $this->actingAs($user);
        foreach (range(1, 5) as $i) {
            $this->postJson('/email/resend', [self::TOKEN => 'unused'])->assertAccepted();
        }
        $this->assertSame(0, app(PostingGuard::class)->overages($user));
        $this->assertSame(3, Cache::get('challenge:'.now()->toDateString().':observe:abnormal_resend:observed'));
        $user->fresh()->markEmailAsVerified();
        $this->postJson('/email/resend')->assertNoContent();
        $this->assertSame(5, app(PostingGuard::class)->resends($user));
        Notification::assertSentToTimes($user, VerifyEmail::class, 5);
        Http::assertNothingSent();
    }

    public function test_actual_excess_across_actions_only_counts_distinct_over_limit_operations(): void
    {
        config(['posting_guard.rules.comment_gap.mode' => 'enforce', 'risk_challenge.repeated_excess' => 'enforce']);
        $user = User::factory()->create();
        $guard = app(PostingGuard::class);
        $write = fn (string $id) => $guard->run($user, PostingAttempt::comment('sample', 1), fn () => 1, $id);
        $write((string) Str::uuid());
        $id = (string) Str::uuid();
        $this->assertTrue($write($id)->decision->rejected());
        $this->assertTrue($write($id)->decision->rejected());
        $this->assertSame(1, $guard->overages($user));
        $this->assertTrue($write((string) Str::uuid())->decision->rejected());
        $user->update(['email' => 'updated@example.test']);
        $this->actingAs($user)->postJson('/email/resend')->assertUnprocessable()->assertJsonPath('status', 'required');
        Notification::assertNothingSent();
        $this->travel(5)->seconds();
        $this->postJson('/email/resend')->assertAccepted();
        Notification::assertSentToTimes($user, VerifyEmail::class, 1);
    }

    public function test_captcha_does_not_override_a_concurrent_account_change_or_stale_verification_url(): void
    {
        config(['posting_guard.rules.resend_hour.mode' => 'off', 'risk_challenge.abnormal_resend' => 'enforce']);
        $user = User::factory()->unconfirmed()->create();
        $this->actingAs($user);
        $this->postJson('/email/resend')->assertAccepted();
        $this->postJson('/email/resend')->assertAccepted();
        $link = Notification::sent($user, VerifyEmail::class)->first()->toMail($user)->actionUrl;
        Http::fake([self::URL => function () use ($user) {
            $user->fresh()->update(['active' => false]);

            return Http::response(self::PASS);
        }]);
        $this->postJson('/email/resend', [self::TOKEN => 'ok'])->assertForbidden();
        $this->assertSame(2, app(PostingGuard::class)->resends($user));
        Notification::assertSentToTimes($user, VerifyEmail::class, 2);
        $user->fresh()->update(['email' => 'changed@example.test']);
        $this->get($link);
        $this->assertFalse($user->fresh()->hasVerifiedEmail());
    }
}
