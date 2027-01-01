<?php

namespace Tests\Feature;

use App\Rules\Captcha;
use App\Services\RiskChallenge;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class RiskChallengeTest extends TestCase
{
    private const URL = 'https://www.google.com/recaptcha/api/siteverify';
    private const TOKEN = 'g-recaptcha-response';
    private const SUCCESS = ['success' => true, 'hostname' => 'example.test'];
    private RiskChallenge $gate;

    public function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        config([
            'app.url' => 'https://example.test',
            'boilerplate.access.captcha.registration' => false,
            'boilerplate.access.captcha.configs.site_key' => 'public-test',
            'boilerplate.access.captcha.configs.secret_key' => 'private-test',
        ]);
        $this->gate = app(RiskChallenge::class);
    }

    private function body(array $data = []): Request
    {
        return Request::create('/form', 'POST', $data);
    }

    public function test_default_is_observation_even_after_the_trial_with_no_challenge_or_external_request(): void
    {
        $this->travel(8)->days();
        $request = $this->body([self::TOKEN => 'unsolicited']);
        $registration = $this->gate->registration($request, true, true, 2);
        $this->assertSame(['registration_burst' => 'observe', 'repeated_excess' => 'observe'], $registration->matches);
        $this->assertSame('observed', $registration->outcome);
        $this->assertNull($registration->rejection());
        $this->assertSame(['abnormal_resend' => 'observe'], $this->gate->resend($request, true, 0)->matches);
        $this->assertSame(['first_submission' => 'observe'], $this->gate->submission($request, true, true, true, 0)->matches);
        Http::assertNothingSent();
    }

    public function test_switches_are_independent_and_only_non_ip_signals_on_target_actions_can_enforce(): void
    {
        config(['risk_challenge' => array_fill_keys(array_keys(config('risk_challenge')), 'enforce')]);
        $request = $this->body(['highRisk' => true, 'actorOverages' => 10, 'captcha_status' => false]);
        $this->assertSame('clear', $this->gate->registration($request, true, false, 1)->outcome);
        $this->assertSame('clear', $this->gate->registration($request, false, true, 0)->outcome);
        $this->assertSame('clear', $this->gate->resend($request, false, 0)->outcome);
        $this->assertSame('required', $this->gate->registration($request, true, true, 0)->outcome);
        $this->assertSame('required', $this->gate->resend($request, true, 0)->outcome);
        $this->assertSame('required', $this->gate->resend($request, false, 2)->outcome);
        foreach ([[false, true, true], [true, false, true], [true, true, false]] as [$new, $first, $risk]) {
            $this->assertSame('clear', $this->gate->submission($request, $new, $first, $risk, 0)->outcome);
        }
        $this->assertSame('required', $this->gate->submission($request, true, true, true, 0)->outcome);
        config(['risk_challenge.first_submission' => 'off', 'risk_challenge.repeated_excess' => 'observe']);
        $decision = $this->gate->submission($request, true, true, true, 2);
        $this->assertSame(['repeated_excess' => 'observe'], $decision->matches);
        $this->assertNull($decision->rejection());
        $this->assertSame('required', $this->gate->resend($request, true, 2)->outcome);
        config(['risk_challenge' => array_fill_keys(array_keys(config('risk_challenge')), 'off')]);
        $this->assertSame([], $this->gate->registration($request, true, true, 2)->matches);
        $this->assertSame('clear', $this->gate->resend($request, true, 3)->outcome);
        $this->assertSame('clear', $this->gate->submission($request, true, true, true, 3)->outcome);
        Http::assertNothingSent();
    }

    public function test_gate_before_writes_handles_json_and_form_posts_without_flashing_content_or_exempting_other_checks(): void
    {
        config(['risk_challenge.first_submission' => 'enforce', 'risk_challenge.repeated_excess' => 'enforce']);
        Http::fake([self::URL => Http::sequence()
            ->push(self::SUCCESS)
            ->push(['success' => false, 'error-codes' => ['timeout-or-duplicate']])
            ->push(self::SUCCESS)]);
        $writes = 0;
        Route::post('/test-challenge', function (Request $request) use (&$writes) {
            $decision = $this->gate->submission($request, true, true, true, 2);
            if ($stop = $decision->rejection()) {
                return $stop;
            }
            if ($request->boolean('simulate_quota_exhausted')) {
                return response()->json([], 429);
            }

            return response()->json(['writes' => ++$writes], 201);
        })->middleware('web');

        $draft = ['content' => 'private draft', 'email' => 'synthetic@example.test'];
        $this->postJson('/test-challenge?g-recaptcha-response=ignored', $draft)
            ->assertStatus(422)->assertJson(['code' => 'risk_challenge', 'status' => 'required', 'site_key' => 'public-test'])
            ->assertDontSee('private draft')->assertDontSee('synthetic@example.test')->assertDontSee('first_submission')
            ->assertSessionMissing('_old_input');
        $this->assertSame(0, $writes);
        $body = $draft + [self::TOKEN => 'one-use'];
        $this->postJson('/test-challenge', $body)->assertCreated();
        $this->post('/test-challenge', $body)->assertStatus(422)->assertJsonPath('status', 'expired_or_duplicate');
        $this->post('/test-challenge', ['simulate_quota_exhausted' => true, self::TOKEN => 'fresh'])->assertStatus(429);
        $this->assertSame(1, $writes);
        Http::assertSentCount(3);
        Http::assertSentInOrder(array_map(fn ($token) => fn (ClientRequest $r) => $r->method() === 'POST'
            && $r->url() === self::URL && $r->isForm()
            && $r->data() === ['secret' => 'private-test', 'response' => $token], ['one-use', 'one-use', 'fresh']));
        Mail::assertNothingSent();
        Notification::assertNothingSent();
    }

    public function test_bad_or_missing_keys_and_non_string_or_oversize_tokens_do_not_contact_provider(): void
    {
        config(['risk_challenge.abnormal_resend' => 'enforce']);
        foreach ([['bad'], 7, '  ', str_repeat('x', 4097)] as $token) {
            $this->assertSame('invalid', $this->gate->resend($this->body([self::TOKEN => $token]), true, 0)->outcome);
        }
        foreach (['site_key', 'secret_key'] as $key) {
            $path = 'boilerplate.access.captcha.configs.'.$key;
            $old = config($path);
            config([$path => ' ']);
            $decision = $this->gate->resend($this->body([self::TOKEN => 'abc']), true, 0);
            $this->assertSame('misconfigured', $decision->outcome);
            $this->assertSame(503, $decision->rejection()->getStatusCode());
            $this->assertNull($decision->rejection()->getData()->site_key);
            config([$path => $old]);
        }
        Http::assertNothingSent();
    }

    public static function failures(): iterable
    {
        yield 'invalid' => [['success' => false, 'error-codes' => ['invalid-input-response']], 200, 'invalid'];
        yield 'expired' => [['success' => false, 'error-codes' => ['timeout-or-duplicate']], 200, 'expired_or_duplicate'];
        yield 'secret rejected' => [['success' => false, 'error-codes' => ['invalid-input-secret']], 200, 'misconfigured'];
        yield 'wrong host' => [['success' => true, 'hostname' => 'elsewhere.test'], 200, 'unavailable'];
        yield 'host omitted' => [['success' => true], 200, 'unavailable'];
        yield 'string true' => [['success' => 'true', 'hostname' => 'example.test'], 200, 'unavailable'];
        yield 'conflicting result' => [self::SUCCESS + ['error-codes' => ['bad-request']], 200, 'unavailable'];
        yield 'malformed' => ['not-json', 200, 'unavailable'];
        yield 'service outage' => [self::SUCCESS, 503, 'unavailable'];
        yield 'connection timed out' => [null, 0, 'unavailable'];
    }

    #[DataProvider('failures')]
    public function test_provider_failures_are_explicit_and_never_pass(array|string|null $result, int $http, string $outcome): void
    {
        config(['risk_challenge.registration_burst' => 'enforce']);
        Http::fake([self::URL => $http ? Http::response($result, $http) : Http::failedConnection('timeout')]);
        $decision = $this->gate->registration($this->body([self::TOKEN => 'private-token']), true, true, 1);
        $this->assertSame($outcome, $decision->outcome);
        $response = $decision->rejection();
        $this->assertSame(in_array($outcome, ['invalid', 'expired_or_duplicate']) ? 422 : 503, $response->getStatusCode());
        $this->assertStringNotContainsString('private-', $response->getContent());
    }

    public function test_existing_registration_validation_is_consumed_once_and_a_client_cannot_claim_its_result(): void
    {
        config(['risk_challenge.registration_burst' => 'enforce', 'boilerplate.access.captcha.registration' => true]);
        Http::fake([self::URL => Http::response(self::SUCCESS)]);
        $input = [self::TOKEN => 'registration-token', Captcha::class => 'example.test'];
        $this->assertNotNull($this->gate->registration($this->body($input), true, true, 0)->rejection());
        Route::post('/test-registration', function (Request $request) {
            $request->validate([self::TOKEN => Captcha::rules('registration')]);

            return $this->gate->registration($request, true, true, 0)->rejection() ?? response()->noContent();
        });
        $this->postJson('/test-registration')->assertUnprocessable()->assertJsonValidationErrors(self::TOKEN);
        $this->postJson('/test-registration', $input)->assertNoContent();
        Http::assertSentCount(1);
    }

    public function test_blade_only_opts_in_for_relevant_enforcement_and_preserves_existing_registration_widget(): void
    {
        $partial = 'frontend.auth.includes.risk-challenge';
        $register = ['action' => 'registration'];
        $resend = ['action' => 'resend'];
        $this->view($partial, $register)->assertDontSee('data-risk-challenge')->assertDontSee('recaptcha');
        $this->view($partial, $resend)->assertDontSee('data-risk-challenge');
        config(['boilerplate.access.captcha.registration' => true, 'risk_challenge.abnormal_resend' => 'enforce']);
        $this->view($partial, $register)->assertSee('data-captcha-sitekey')->assertDontSee('data-risk-challenge');
        $this->view($partial, $resend)->assertSee('data-risk-challenge')->assertDontSee('public-test');
        config(['risk_challenge.registration_burst' => 'enforce']);
        $this->view($partial, $register)->assertSee('data-registration-sitekey')->assertDontSee('private-test')
            ->assertDontSee('data-captcha-sitekey');
        config(['boilerplate.access.captcha.registration' => false]);
        $this->view($partial, $register)->assertSee('data-risk-challenge')->assertDontSee('public-test');
        config(['boilerplate.access.captcha.login' => true]);
        $this->view($partial, ['action' => 'login'])->assertSee('data-captcha-sitekey')->assertDontSee('data-risk-challenge');
        Http::assertNothingSent();
    }
}
