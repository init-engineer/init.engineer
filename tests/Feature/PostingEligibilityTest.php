<?php

namespace Tests\Feature;

use App\Domains\Auth\Models\User;
use App\Domains\Social\Models\Cards;
use App\Domains\Social\Models\Platform;
use App\Domains\Social\Services\Image\ImagesGenerator;
use App\Domains\Social\Services\Posting\PostingEligibility;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class PostingEligibilityTest extends TestCase
{
    private const URL = '/api/social/cards/';
    private const CONTENT = '新會員測試投資招攬，保證獲利私訊我 LINE: sample_offer';

    public function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        Storage::fake('local');
        $this->travelTo(now('Asia/Taipei')->setDate(2027, 1, 1)->setTime(23, 59, 59));
    }

    public function test_seven_full_days_before_new_local_writes_including_external_thread_and_image(): void
    {
        $this->assertSame('Asia/Taipei', config('app.timezone'));
        $member = User::factory()->user()->create(['created_at' => '2026-12-26 00:00:00', 'timezone' => 'America/New_York']);
        $this->actingAs($member);
        $card = Cards::create(['model_type' => User::class, 'model_id' => 1, 'content' => '測試文章', 'active' => true]);
        $external = Platform::create(['type' => 'facebook', 'name' => 'Synthetic', 'action' => 'publish', 'active' => true]);
        $parent = $card->comments()->create(['comment_id' => '123', 'platform_id' => $external->id, 'content' => '既有留言']);
        $cards = Cards::withoutGlobalScope('moderation')->count();
        $this->mock(ImagesGenerator::class)->shouldNotReceive('content');
        $this->get('/cards/show/'.$card->id)->assertOk();
        $this->get(self::URL.$card->id.'/comments')->assertOk();
        foreach (['article', 'picture'] as $type) {
            $this->get('/cards/publish/'.$type)->assertOk()->assertSee("<publish-$type", false);
        }
        $this->getJson(self::URL.'eligibility')->assertOk()->assertJsonPath('restriction.remaining_seconds', 1)
            ->assertJsonPath('restriction.available_at', '2027-01-02T00:00:00+08:00');
        $headers = ['Accept' => 'application/json', 'Idempotency-Key' => (string) Str::uuid()];
        $url = self::URL.$card->id.'/comments';
        $data = ['comments' => self::CONTENT, 'created_at' => '2020-01-01', 'remaining_seconds' => 0];
        foreach (['off', 'observe', 'enforce'] as $mode) {
            config(['social_moderation.solicitation' => $mode, 'risk_challenge.first_submission' => $mode]);
            foreach ([
                [self::URL.'publish/article', ['content' => self::CONTENT]],
                [self::URL.'publish/picture', ['content' => self::CONTENT, 'picture' => UploadedFile::fake()->image('sample.png')]],
                [$url, $data], [$url, $data + ['reply' => '123']], [$url, $data + ['parent_id' => $parent->id]],
            ] as [$path, $body]) {
                $this->post($path, $body, $headers)->assertForbidden()->assertJsonPath('code', 'registration_wait')
                    ->assertJsonPath('preserve_input', true)->assertJsonPath('remaining_seconds', 1)
                    ->assertJsonPath('available_at', '2027-01-02T00:00:00+08:00');
            }
        }
        $this->assertSame($cards, Cards::withoutGlobalScope('moderation')->count());
        $this->assertSame(1, $card->comments()->count());
        foreach (['social_posting_events', 'social_moderation_cases', 'social_moderation_actions', 'social_moderation_counts'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        $this->assertSame([], Storage::disk('local')->allFiles());
        Queue::assertNothingPushed();
        Notification::assertNothingSent();
        Mail::assertNothingOutgoing();
        Http::assertNothingSent();
        $this->travel(1)->second();
        $this->getJson(self::URL.'eligibility')->assertExactJson(['restriction' => null]);
        $this->postJson($url, $data + ['parent_id' => $parent->id], $headers)->assertAccepted()->assertJsonPath('status', 'held');
        $this->travel(1)->second();
        $this->postJson($url, ['comments' => '正常技術討論文字'])->assertCreated();
    }

    public function test_private_current_account_clock_and_unchanged_voting(): void
    {
        $this->getJson(self::URL.'eligibility')->assertUnauthorized();
        $member = User::factory()->user()->create();
        $mature = User::factory()->user()->create(['created_at' => now()->subDays(9)]);
        $this->actingAs($member);
        $response = $this->getJson(self::URL.'eligibility')->assertOk()->assertJsonPath('restriction.remaining_seconds', 604800);
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $this->assertTrue($response->headers->hasCacheControlDirective('private'));
        $card = Cards::create(['model_type' => User::class, 'model_id' => $mature->id, 'content' => '測試文章', 'active' => false]);
        $this->postJson(self::URL.$card->id.'/voting/1')->assertSuccessful();
        $this->actingAs($mature)->getJson(self::URL.'eligibility')->assertExactJson(['restriction' => null]);
        $this->travel(604741)->seconds();
        $this->actingAs($member)->getJson(self::URL.'eligibility')->assertJsonPath('restriction.remaining_seconds', 59);
    }

    public function test_missing_future_or_invalid_time_cannot_grant_permission(): void
    {
        $member = User::factory()->user()->create();
        $this->actingAs($member);
        foreach ([null, now()->addDay()->toDateTimeString()] as $time) {
            DB::table('users')->where('id', $member->id)->update(['created_at' => $time]);
            $this->postJson(self::URL.'publish/article', [])->assertForbidden()->assertJsonPath('code', 'registration_time_unknown')
                ->assertJsonPath('available_at', null)->assertJsonPath('remaining_seconds', null);
        }
        foreach (['0000-00-00 00:00:00', '1999-02-30 00:00:00', 'invalid'] as $raw) {
            $member->setRawAttributes(['created_at' => $raw], true);
            $this->assertNull(PostingEligibility::availableAt($member));
        }
    }
}
