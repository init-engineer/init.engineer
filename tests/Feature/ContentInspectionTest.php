<?php

namespace Tests\Feature;

use App\Domains\Auth\Models\User;
use App\Domains\Social\Events\Cards\ArticleCreated;
use App\Domains\Social\Events\Cards\PictureCreated;
use App\Domains\Social\Jobs\Comments\FacebookCommentJob;
use App\Domains\Social\Jobs\Comments\PlurkCommentsJob;
use App\Domains\Social\Models\Cards;
use App\Domains\Social\Models\Comments;
use App\Domains\Social\Models\ModerationCase;
use App\Domains\Social\Models\Platform;
use App\Domains\Social\Services\CardDelivery;
use App\Domains\Social\Services\Image\ImagesGenerator;
use App\Domains\Social\Services\Moderation\ModerationGate;
use App\Domains\Social\Services\Moderation\ReviewService;
use App\Domains\Social\Services\Moderation\SourceRules;
use Illuminate\Http\Client\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ContentInspectionTest extends TestCase
{
    private const PROMO = '獨家投資群保證獲利，穩賺不賠，現在就私訊加入 LINE ID: sample_offer';
    private const PITCH = '在家兼職每天輕鬆日賺三千，無需經驗，現在私訊我領取名額！';
    private const INVITE = '歡迎私訊我領取免費體驗活動的詳細說明';
    private const BASE = '/api/social/cards/publish/';
    private const ADMIN = '/admin/social/moderation';

    private User $author;
    private Cards $card;
    private string $url;

    public function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        Http::preventStrayRequests();
        Notification::fake();
        Queue::fake();
        Storage::fake('local');
        $this->author = User::factory()->user()->create(['created_at' => now()->subDays(8)]);
        $this->actingAs($this->author);
        $this->card = $this->card();
        $this->url = "/api/social/cards/{$this->card->id}/comments";
    }

    private function card(): Cards
    {
        return Cards::create([
            'model_type' => User::class, 'model_id' => $this->author->id,
            'content' => '測試技術文章', 'active' => true,
        ]);
    }

    private function headers(): array
    {
        return ['Accept' => 'application/json', 'Idempotency-Key' => (string) Str::uuid()];
    }

    public static function samples(): array
    {
        return [
            'ad: investment contact' => [self::PROMO, 'solicit_chat'],
            'ad: single URL' => ['限時特價五折，現在立即下單購買 https://offers.test/one', 'solicit_url'],
            'ad: fullwidth and spaces' => ["保 證 獲 利！輕鬆賺錢，私 訊 Ｌ　Ｉ－ＮＥ：＠ｓａｍｐｌｅ＿ｏｆｆｅｒ", 'solicit_chat'],
            'ad: internal separators' => ["免.審.核 貸 款 立 即 申 辦，請加 T\u{200B}G：@synthetic_88", 'solicit_chat'],
            'ad: spaced web address' => ['首儲送好禮，線上娛樂城立即註冊 ｈｔｔｐｓ：／／casino ． test／join', 'solicit_url'],
            'ad: pure text inducement' => [self::PITCH, 'solicit_text'],
            'ad: reply call' => ['限量投資內線，保證收益每週翻倍，留言+1我帶你賺錢', 'solicit_text'],
            'ad: English' => ['Guaranteed profits on your investment! Join now https://deals.test/invite', 'solicit_url'],
            'ad: short commercial' => ['代購特價，私訊下單 LINE: shop_77', 'solicit_chat'],
            'ad: first-time single contact' => ['投資保證獲利，穩賺不賠，聯絡 sample@example.test', 'solicit_chat'],
            'ad: invitation before handle' => ['貸款免審核，保證過件，請加 LINE：loan_demo', 'solicit_chat'],
            'ad: address is not a log prefix' => ['首儲送好禮，現在立即註冊 https://casino.info/join', 'solicit_url'],
            'ad: strong plain text' => ['保證獲利，無需本金，名額有限，私訊了解詳情', 'solicit_text'],
            'control: job search' => ['找後端工程師工作，履歷作品 https://github.com/example/demo，歡迎私訊我。', null],
            'control: job opening' => ['公司徵才，全端工程師可遠端，薪資面議，歡迎私訊 LINE: tech_jobs', null],
            'control: one keyword' => ['如何用 PHP 計算限時折扣和訂單金額？', null],
            'control: one URL' => ['https://offers.test/one', null],
            'control: free tutorial' => ['免費教學與技術交流，歡迎加入討論 https://learn.test/tutorial', null],
            'control: fraud classifier' => ['詐騙分類模型怎麼處理誤判？想一起討論請私訊 LINE: tech_chat', null],
            'control: workplace warning' => ['求職風險提醒，若有人要你私訊辦理免審核貸款，請勿上當。', null],
            'control: warning without quotation marks' => ['詐騙示警，保證獲利私訊 LINE: offer_55 是騙人的，請勿上當。', null],
            'control: technical contact' => ['請教 LINE ID: sample_offer 發送通知時的 OAuth 設定，能否私訊討論？', null],
            'control: GitHub' => ['這個免費開源套件歡迎加入討論，點擊 https://github.com/org/project/issues/1', null],
            'control: code' => ["測試字串範例\n\x60\x60\x60php\n".self::PROMO."\n\x60\x60\x60", null],
            'control: troubleshooting' => ["追蹤錯誤用的多份文件\nERROR https://docs.test/1 https://docs.test/2\nGET https://docs.test/3 https://docs.test/4", null],
            'control: ad report' => ['檢舉廣告，對方貼了「'.self::PROMO.'」，請管理員處理。', null],
            'control: scam warning' => ["詐騙示警，請勿上當！\n> ".self::PITCH, null],
            'control: example in a question' => ['想請教如何過濾「限時特價五折，立即下單 https://offers.test/one」這類廣告？', null],
            'control: URL terms only' => ['文件範例 https://docs.test/discount/buy-now?ad=guaranteed-profits', null],
            'control: technical code literal' => ['const text = "保證獲利，立即私訊 LINE: example_handle";', null],
            'control: shop implementation' => ['開發購物車，限時特價的訂單無法下單，重現步驟 https://github.com/org/shop/issues/55', null],
            'control: add to cart' => ['代購網站加入購物車的流程怎麼做？參考 https://github.com/org/shop', null],
            'control: report link' => ['有人在私訊發免審核貸款廣告 https://spam.test/a，這是詐騙，請大家小心。', null],
            'control: work discussion' => ['遇到薪資打八折，想請教同業如何處理，歡迎私訊 LINE: work_help', null],
        ];
    }

    #[DataProvider('samples')]
    public function test_first_comment(string $body, ?string $reason): void
    {
        config(['risk_challenge.first_submission' => 'enforce']);
        $response = $this->postJson($this->url, ['comments' => $body], $this->headers());
        $response->assertStatus($reason ? 202 : 201);
        $this->assertSame($body, $this->card->comments()->sole()->content);
        if ($reason) {
            $response->assertJsonPath('status', 'held')->assertJsonMissingPath('data');
            $this->assertSame([$reason], ModerationCase::sole()->signals['reasons']);
            $this->getJson($this->url)->assertJsonCount(0, 'data');
        } else {
            $this->assertDatabaseCount('social_moderation_cases', 0);
            $this->getJson($this->url)->assertJsonPath('data.0.content', $body);
        }
        Http::assertNothingSent();
    }

    public function test_distinct_threads_on_one_card_are_not_distinct_cards(): void
    {
        config(['posting_guard.rules.repeated_destination.mode' => 'enforce']);
        $parents = [];
        foreach (range(1, 3) as $id) {
            $parents[] = $this->card->comments()->create(['content' => '討論串', 'comment_id' => "root$id"]);
        }
        foreach ([0, 0, 1, 2] as $step => $parent) {
            $body = self::INVITE.($step === 3 ? '哦！' : '。');
            $this->postJson($this->url, ['comments' => $body, 'parent_id' => $parents[$parent]->id], $this->headers())
                ->assertStatus($step === 3 ? 202 : 201);
        }
        $this->assertSame(['repeat_reply'], ModerationCase::sole()->signals['reasons']);
    }

    public function test_mixed_article_comment_and_reply_hold_only_on_third_distinct_card(): void
    {
        config(['posting_guard.rules.repeated_destination.mode' => 'enforce']);
        $text = '免費社群分享本週活動說明及相關資訊，歡迎參加 '.str_repeat('活動', 3);
        $article = ['content' => $text.' https://events.test/join', 'config' => ['theme' => 'black-green', 'font' => 'auraka']];
        $this->generator();
        $this->postJson(self::BASE.'article', $article, $this->headers())->assertCreated();
        $this->postJson($this->url, ['comments' => $text.' https://events.test/join?utm_source=t'], $this->headers())->assertCreated();
        $card = $this->card();
        $parent = $card->comments()->create(['content' => '討論串', 'comment_id' => 'another']);
        $this->postJson("/api/social/cards/{$card->id}/comments", [
            'comments' => $text.'！ ｈｔｔｐｓ：／／events ． test／join', 'parent_id' => $parent->id,
        ], $this->headers())->assertAccepted();
        $this->assertSame(['repeat_link'], ModerationCase::sole()->signals['reasons']);
    }

    public function test_thread_signal_is_scoped_to_author_time_and_mode_and_requires_a_pitch(): void
    {
        $second = User::factory()->user()->create(['created_at' => now()->subDays(8)]);
        $parents = [];
        foreach (range(1, 4) as $id) {
            $parents[] = $this->card->comments()->create(['content' => '討論串', 'comment_id' => "thread$id"]);
        }
        $write = function ($index, $body = self::INVITE) use ($parents) {
            return $this->postJson($this->url, ['comments' => $body, 'parent_id' => $parents[$index]->id], $this->headers());
        };
        $write(0)->assertCreated();
        $write(1)->assertCreated();
        $this->actingAs($second);
        $write(2)->assertCreated();
        $this->actingAs($this->author);
        $this->travel(600)->seconds();
        $write(2)->assertCreated();
        foreach (range(0, 3) as $i) {
            $write($i, '可以私訊我一起討論 GitHub 這項改動 https://github.com/org/example')->assertCreated();
        }
        $write(1)->assertCreated();
        foreach (['observe', 'off'] as $mode) {
            config(['posting_guard.rules.repeated_reply.mode' => $mode]);
            $write(0)->assertCreated();
        }
        $this->assertDatabaseCount('social_moderation_cases', 0);
        config(['posting_guard.rules.repeated_reply.mode' => 'enforce', 'social_moderation.solicitation' => 'off']);
        $write(3)->assertAccepted();
        $this->assertSame(['repeat_reply'], ModerationCase::sole()->signals['reasons']);
    }

    public function test_volume_alone_is_a_retry_and_never_an_ad_case(): void
    {
        config(['posting_guard.rules.comment_window.mode' => 'enforce', 'posting_guard.rules.comment_gap.mode' => 'enforce']);
        $data = ['comments' => '請問如何設定編譯環境？'];
        foreach (range(1, 15) as $i) {
            $this->postJson($this->url, $data, $this->headers())->assertCreated();
            $this->postJson($this->url, $data, $this->headers())->assertStatus(429)->assertHeader('Retry-After', $i < 15 ? 5 : 230);
            $this->travel(5)->seconds();
        }
        $headers = $this->headers();
        $this->postJson($this->url, $data, $headers)->assertStatus(429)->assertHeader('Retry-After', 225);
        $this->travel(225)->seconds();
        $this->postJson($this->url, $data, $headers)->assertCreated();
        $this->postJson($this->url, $data, $headers)->assertOk()->assertJsonPath('replayed', true);
        $this->assertSame(16, $this->card->comments()->count());
        $this->assertDatabaseCount('social_moderation_cases', 0);
    }

    public function test_modes_weak_signals_and_known_sources_are_independent(): void
    {
        $this->assertSame('enforce', config('social_moderation.solicitation'));
        $this->postJson($this->url, ['comments' => '限時特價詳情 https://demo.test/product'])->assertCreated();
        $this->assertDatabaseHas('social_moderation_counts', ['kind' => 'weak_offer', 'mode' => 'observe', 'hits' => 1]);
        foreach (['observe', 'off'] as $mode) {
            config(['social_moderation.solicitation' => $mode]);
            $this->postJson($this->url, ['comments' => self::PROMO], $this->headers())->assertCreated();
        }
        $this->assertDatabaseHas('social_moderation_counts', ['kind' => 'solicit_chat', 'mode' => 'observe', 'hits' => 1]);
        $this->assertDatabaseCount('social_moderation_cases', 0);
        $rules = app(SourceRules::class);
        $rules->classify('contact', $rules->digest('contact', 'LINE:sample_offer'), 'malicious', 'ad', 1);
        config(['social_moderation.sources.contact' => 'enforce']);
        $this->postJson($this->url, ['comments' => self::PROMO], $this->headers())->assertAccepted();
        $this->assertSame(['source_contact'], ModerationCase::sole()->signals['reasons']);
        Http::assertNothingSent();
    }

    public function test_local_reply_to_external_root_uses_one_receipt_and_can_be_restored(): void
    {
        [$platform, $link] = $this->platform('facebook');
        $root = $this->card->comments()->create([
            'content' => '技術問題', 'platform_id' => $platform->id, 'platform_card_id' => $link->id, 'comment_id' => '12345',
        ]);
        $headers = $this->headers();
        foreach ([['parent_id' => $root->id], ['reply' => '12345']] as $target) {
            $this->postJson($this->url, $target + ['comments' => self::PROMO], $headers)
                ->assertAccepted()->assertJsonMissingPath('data');
        }
        $this->getJson($this->url)->assertJsonCount(0, 'data.0.replys');
        $reply = $this->card->comments()->where('reply', '12345')->sole();
        $this->assertSame($this->author->id, app(ModerationGate::class)->owner($reply));
        $this->assertSame(1, DB::table('social_posting_events')->where('kind', 'comment')->count());
        $case = ModerationCase::sole();
        $this->decide($case, 'reject');
        $this->getJson($this->url)->assertJsonCount(0, 'data.0.replys');
        $this->post(self::ADMIN.'/actions/'.$case->fresh()->action_id, ['resolution' => 'undo', 'reason' => 'mistake'])
            ->assertSessionHas('flash_success');
        $this->assertSame('held', $case->fresh()->state);
        $this->decide($case->fresh(), 'approve');
        $this->getJson($this->url)->assertJsonPath('data.0.replys.0.content', self::PROMO);
        Queue::assertNothingPushed();
        Notification::assertNothingSent();
    }

    public static function formats(): array
    {
        return [['article'], ['picture']];
    }

    #[DataProvider('formats')]
    public function test_held_card_replay_review_and_original_crowd_visibility(string $format): void
    {
        Event::fake([ArticleCreated::class, PictureCreated::class]);
        if ($format === 'article') {
            $this->generator();
        }
        $body = ['content' => self::PROMO] + ($format === 'article'
            ? ['config' => ['theme' => 'black-green', 'font' => 'auraka']]
            : ['picture' => UploadedFile::fake()->image('test.png')]);
        $headers = $this->headers();
        foreach ([1, 2] as $attempt) {
            $this->post(self::BASE.$format, $body, $headers)->assertAccepted()->assertJsonMissingPath('data');
        }
        $case = ModerationCase::sole();
        $card = Cards::withoutGlobalScope('moderation')->findOrFail($case->target_id);
        $this->assertSame(1, DB::table('social_posting_events')->where('kind', 'post')->count());
        $this->assertNull(Cards::find($card->id));
        $this->get('/')->assertDontSee('sample_offer');
        $this->get('/cards')->assertOk()->assertDontSee('sample_offer');
        $this->get('/cards/review')->assertOk()->assertDontSee('sample_offer');
        $this->get('/cards/show/'.$card->id)->assertDontSee('sample_offer');
        $this->getJson("/api/social/cards/$card->id/comments")->assertRedirect();
        $delivery = app(CardDelivery::class);
        foreach ([Platform::ACTION_NOTIFICATION, Platform::ACTION_PUBLISH] as $action) {
            $this->assertNull($delivery->eligible($card->id, $action));
            $this->assertFalse($delivery->schedule($card->id, $action));
        }
        $this->get(self::ADMIN)->assertRedirect();
        $records = DB::table('social_posting_events')->get()->toJson().$case->toJson();
        $this->assertStringNotContainsString('sample_offer', $records);
        $this->assertStringNotContainsString($this->author->email, $records);
        $this->assertStringNotContainsString(self::PROMO, $records);
        $this->decide($case, 'approve');
        $this->assertFalse(Cards::findOrFail($card->id)->isActive());
        $this->assertNull($delivery->eligible($card->id, Platform::ACTION_PUBLISH));
        // Returned to the crowd-review section, not the published feed.
        $this->get('/')->assertSeeInOrder(['最新收到的投稿', 'sample_offer']);
        $this->get('/cards')->assertOk()->assertDontSee('sample_offer');
        $this->get('/cards/show/'.$card->id)->assertOk()->assertSee('sample_offer');
        Event::assertNotDispatched(ArticleCreated::class);
        Event::assertNotDispatched(PictureCreated::class);
        Queue::assertNothingPushed();
        Notification::assertNothingSent();
    }

    public function test_ad_added_by_edit_rechecks_and_restores_active_card_with_votes(): void
    {
        $this->loginAsAdmin();
        $vote = $this->card->reviews()->create(['model_type' => User::class, 'model_id' => 1, 'point' => 1]);
        $this->patchJson(route('admin.social.cards.update', $this->card), ['content' => self::PROMO], $this->headers())
            ->assertAccepted()->assertJsonMissingPath('data');
        $this->assertFalse(app(ModerationGate::class)->allows($this->card));
        $this->decide(ModerationCase::sole(), 'approve');
        $this->assertTrue(app(ModerationGate::class)->mayPublish($this->card));
        $this->assertTrue($this->card->reviews()->whereKey($vote)->exists());
        $this->assertDatabaseMissing('social_posting_events', ['kind' => 'post']);
        Queue::assertNothingPushed();
    }

    public function test_weak_observation_cannot_trigger_first_submission_challenge_or_hold(): void
    {
        $this->actingAs(User::factory()->user()->create(['created_at' => now()->subHours(169)]));
        config(['risk_challenge.first_submission' => 'enforce']);
        $this->generator();
        $this->postJson(self::BASE.'article', [
            'content' => '教學網站分析團購與促銷的關係，這個月可讀到完整資料 https://demo.test/economics',
            'config' => ['theme' => 'black-green', 'font' => 'auraka'],
        ], $this->headers())->assertCreated();
        $this->assertDatabaseHas('social_moderation_counts', ['kind' => 'weak_offer', 'mode' => 'observe', 'hits' => 1]);
        $this->assertDatabaseCount('social_moderation_cases', 0);
        Http::assertNothingSent();
    }

    private function decide(ModerationCase $case, string $decision): void
    {
        $admin = $this->loginAsAdmin();
        $this->get(self::ADMIN)->assertOk()->assertSee('防廣告待審');
        $this->get(self::ADMIN.'/'.$case->id)->assertOk()->assertSee('商業招攬及聯絡導流')->assertDontSee('sample_offer');
        $token = app(ReviewService::class)->preview($case, $admin)->first()['token'];
        $this->post(self::ADMIN.'/'.$case->id, [
            'selected' => [$token], 'decision' => $decision, 'reason' => $decision === 'approve' ? 'legit' : 'ad',
        ])->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('flash_success');
    }

    private function platform(string $type): array
    {
        $platform = Platform::create([
            'name' => 'Synthetic', 'type' => $type, 'active' => true, 'action' => 'publish',
            'config' => ['user_id' => '1', 'access_token' => 'fake', 'pages_name' => 'demo',
                'access_token_secret' => 'fake', 'consumer_app_key' => 'fake', 'consumer_app_secret' => 'fake'],
        ]);
        $link = $this->card->platformCards()->create([
            'platform_id' => $platform->id, 'platform_type' => $type, 'platform_string_id' => '123', 'active' => true,
        ]);

        return [$platform, $link];
    }

    public function test_facebook_new_reply_and_changed_root_are_local_holds_without_local_identity(): void
    {
        [$platform, $link] = $this->platform('facebook');
        $job = new FacebookCommentJob($platform, $link, '1', '123', 'fake');
        $page = ['data' => [['id' => 'root', 'message' => '正常問題', 'comments' => ['data' => [
            ['id' => 'child', 'message' => self::PROMO],
        ]]]]];
        $updated = $page;
        $updated['data'][0]['message'] = self::PROMO;
        $updated['data'][0]['comments']['data'][0]['message'] = self::PITCH;
        Http::fakeSequence()->push($page)->push($page)->push($updated);
        $job->handle();
        $this->getJson($this->url)->assertJsonCount(0, 'data.0.replys');
        $this->decide(ModerationCase::sole(), 'approve');
        $job->handle();
        $this->getJson($this->url)->assertJsonCount(1, 'data.0.replys');
        $job->handle();
        $this->getJson($this->url)->assertJsonCount(0, 'data');
        $this->assertSame(2, ModerationCase::where('state', 'held')->count());
        $this->assertSame(2, Comments::where('platform_card_id', $link->id)->count());
        $this->assertDatabaseCount('social_posting_events', 0);
        Http::assertSentCount(3);
    }

    public function test_plurk_new_and_changed_text_use_the_same_local_review(): void
    {
        [$platform, $link] = $this->platform('plurk');
        $job = new PlurkCommentsJob($platform, $link);
        $row = ['plurk_id' => '1371', 'id' => '77', 'user_id' => '1', 'posted' => now()->toDateTimeString()];
        $response = fn ($data) => new Response(new \GuzzleHttp\Psr7\Response(200, [], json_encode($data)));
        $client = \Mockery::mock(\Illuminate\Http\Client\PendingRequest::class);
        Http::shouldReceive('withMiddleware')->twice()->andReturn($client);
        $client->shouldReceive('withOptions')->twice()->andReturnSelf();
        $client->shouldReceive('get')->with('/APP/Responses/get', \Mockery::any())->twice()->andReturn(
            $response(['responses' => [$row + ['content' => self::PROMO]]]),
            $response(['responses' => [$row + ['content' => self::PITCH]]])
        );
        $client->shouldReceive('get')->with('/APP/Profile/getPublicProfile', \Mockery::any())->twice()->andReturn(
            $response(['user_info' => ['id' => '1', 'full_name' => 'Synthetic', 'avatar_big' => 'demo']])
        );
        $job->handle();
        $this->getJson($this->url)->assertJsonCount(0, 'data');
        $this->decide(ModerationCase::sole(), 'approve');
        $this->getJson($this->url)->assertJsonCount(1, 'data');
        $job->handle();
        $this->getJson($this->url)->assertJsonCount(0, 'data');
        $comment = Comments::where('platform_card_id', $link->id)->sole();
        $this->assertSame('1371_77', $comment->comment_id);
        $this->assertSame(self::PITCH, $comment->content);
        $this->assertNull(app(ModerationGate::class)->owner($comment));
        $this->assertDatabaseCount('social_posting_events', 0);
    }

    private function generator(): void
    {
        $image = $this->mock(ImagesGenerator::class);
        $image->shouldReceive('content', 'theme', 'font')->andReturnSelf();
        $image->shouldReceive('build')->once()->andReturn(['picture' => 'private/cards/demo.png', 'ads' => ['result' => false]]);
    }
}
