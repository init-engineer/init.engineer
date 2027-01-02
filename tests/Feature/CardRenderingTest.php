<?php

namespace Tests\Feature;

use App\Domains\Social\Jobs\Publish\DiscordPublishJob;
use App\Domains\Social\Models\Ads;
use App\Domains\Social\Models\Cards;
use App\Domains\Social\Models\Platform;
use App\Domains\Social\Services\AdsService;
use App\Domains\Social\Services\CardsService;
use App\Domains\Social\Services\Image\ImagesGenerator;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class CardRenderingTest extends TestCase
{
    private const URL = '/api/social/cards/publish/article';
    private const DRAFT = [
        'content' => 'Original article created for the card rendering test.',
        'config' => ['theme' => 'black-green', 'font' => 'auraka'],
    ];

    public function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Notification::fake();
        Http::preventStrayRequests();
        Storage::fake('local');
        Storage::fake('public');
        Ads::query()->update(['active' => false]);
        $this->loginAsAdmin()->forceFill(['created_at' => now()->subDays(8)])->save();
    }

    private function ad(string $type = Ads::TYPE_BANNER): array
    {
        return [
            'name' => 'Test banner', 'type' => $type, 'probability' => 10000,
            'starts_at' => now()->subDay()->toDateString(), 'ends_at' => now()->addDay()->toDateString(),
            'active' => 1, 'render' => 1,
        ];
    }

    private function upload(): array
    {
        return ['ads_banner' => UploadedFile::fake()->image('banner.png', 960, 240)];
    }

    private function useFixtureFont(): void
    {
        $font = getenv('TEST_CARD_FONT') ?: '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf';
        if (!is_file($font)) {
            $this->markTestSkipped('Set TEST_CARD_FONT to a test TTF for real GD integration.');
        }
        // FreeType may hold an open handle for the lifetime of the PHP process on Windows.
        // Resolve the fixture in place, without copying a system font into a Laravel disk.
        $this->app->bind(ImagesGenerator::class, fn () => new class(app(AdsService::class), $font) extends ImagesGenerator {
            public function __construct(AdsService $ads, private string $fixture)
            {
                parent::__construct($ads);
            }

            public function font(string $font): ImagesGenerator
            {
                parent::font($font);
                $this->fontPath = $this->fixture;

                return $this;
            }
        });
    }

    public function test_receipt_uses_style_but_duplicate_rule_ignores_it(): void
    {
        config(['posting_guard.rules.duplicate_post.mode' => 'enforce']);
        $mock = $this->mock(ImagesGenerator::class);
        $mock->shouldReceive('content', 'theme', 'font')->andReturnSelf();
        $mock->shouldReceive('build')->once()->andReturn(['picture' => 'sample.png', 'ads' => ['result' => false]]);
        $key = ['Idempotency-Key' => (string) Str::uuid()];
        $id = $this->postJson(self::URL, self::DRAFT, $key)->assertCreated()->json('data.id');
        $this->postJson(self::URL, self::DRAFT, $key)->assertOk()->assertJsonPath('data.id', $id)->assertJsonPath('replayed', true);
        foreach (['theme' => 'black-yellow', 'font' => 'kaiu'] as $field => $value) {
            $changed = self::DRAFT;
            $changed['config'][$field] = $value;
            $this->postJson(self::URL, $changed, $key)->assertConflict();
            $this->postJson(self::URL, $changed, ['Idempotency-Key' => (string) Str::uuid()])->assertTooManyRequests();
        }
    }

    public function test_banner_store_once_and_replace_without_invalidating_existing_snapshot(): void
    {
        $this->post(route('admin.social.ads.store'), $this->ad() + $this->upload())->assertSessionHas('flash_success');
        $ad = Ads::active()->sole();
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertSame([$ad->picture['storage']], Storage::disk('public')->allFiles());
        $url = route('admin.social.ads.update', $ad);
        $this->patch($url, $this->ad())->assertSessionHas('flash_success');
        $this->patch($url, $this->ad() + $this->upload())->assertSessionHas('flash_success');
        $this->assertNotSame($ad->picture, $ad->fresh()->picture);
        Storage::disk('public')->assertExists($ad->picture['storage']);
    }

    public function test_ad_validation_depends_on_type_and_existing_file(): void
    {
        $url = route('admin.social.ads.store');
        $this->post($url, $this->ad())->assertSessionHasErrors('ads_banner');
        $this->post($url, $this->ad(Ads::TYPE_ALL))->assertSessionHasErrors(['content', 'ads_banner']);
        $this->post($url, $this->ad(Ads::TYPE_CONTENT))->assertSessionHasErrors('content');
        $this->post($url, $this->ad() + ['ads_banner' => UploadedFile::fake()->image('small.png')])
            ->assertSessionHasErrors('ads_banner');
        $this->post($url, $this->ad(Ads::TYPE_CONTENT) + ['content' => 'Text only'])->assertSessionHas('flash_success');
        $this->patch(route('admin.social.ads.update', Ads::active()->sole()), $this->ad())->assertSessionHasErrors('ads_banner');
    }

    public function test_incomplete_generated_metadata_rejects_edit_but_author_upload_survives(): void
    {
        $card = Cards::firstOrFail();
        $card->update(['config' => ['type' => 'article'], 'picture' => ['local' => 'private/cards/images/old.jpeg']]);
        $url = route('admin.social.cards.update', $card);
        $this->patch($url, ['content' => 'Correction'])->assertSessionHasErrors('content');
        $this->assertSame($card->content, $card->fresh()->content);
        $card->update(['config' => [], 'picture' => ['local' => 'img/unknown.png']]);
        $this->patch($url, ['content' => 'Correction'])->assertSessionHasErrors('content');
        $this->assertSame($card->content, $card->fresh()->content);
        $card->update(['config' => ['type' => 'picture'], 'picture' => ['local' => 'private/cards/custom/old.png']]);
        $this->patch($url, ['content' => 'Correction'])->assertSessionHas('flash_success');
        $this->assertSame('Correction', $card->fresh()->content);
        $this->assertSame($card->picture, $card->fresh()->picture);
    }

    public function test_render_exception_is_actionable_and_does_not_expose_paths_or_mutate_the_card(): void
    {
        $card = Cards::firstOrFail();
        $card->update([
            'config' => self::DRAFT['config'] + ['type' => 'article', 'ads' => ['result' => false]],
            'picture' => ['local' => 'private/cards/images/old.jpeg'],
        ]);
        // Compare two persisted snapshots, including MySQL's JSON key ordering.
        $card->refresh();
        $mock = $this->mock(ImagesGenerator::class);
        $mock->shouldReceive('content', 'theme', 'font')->andReturnSelf();
        $mock->shouldReceive('build')->once()->andThrow(new \RuntimeException('/private/fixture/font.ttf'));
        $this->patchJson(route('admin.social.cards.update', $card), ['content' => 'Not saved'])
            ->assertUnprocessable()->assertJsonValidationErrors('content')->assertDontSee('font.ttf');
        $this->assertSame($card->content, $card->fresh()->content);
        $this->assertSame($card->config, $card->fresh()->config);
        $this->assertSame($card->picture, $card->fresh()->picture);
    }

    public function test_missing_font_preserves_input_and_does_not_consume_receipt(): void
    {
        $this->app->usePublicPath(Storage::fake('card-assets')->path('test-public'));
        $key = ['Idempotency-Key' => (string) Str::uuid()];
        foreach (['missing', 'broken'] as $state) {
            if ($state === 'broken') {
                Storage::disk('card-assets')->put('test-public/fonts/Auraka.ttf', 'invalid');
            }
            $this->postJson(self::URL, self::DRAFT, $key)->assertUnprocessable()
                ->assertJsonValidationErrors('config.font')->assertDontSee('Auraka.ttf');
        }
        $this->assertDatabaseMissing('social_cards', ['content' => self::DRAFT['content']]);
        $this->assertDatabaseMissing('social_posting_events', ['kind' => 'receipt']);
        $this->assertSame([], Storage::disk('local')->allFiles('private/cards'));
    }

    public function test_real_render_with_storage_edit_and_rollback_preserves_original_and_votes(): void
    {
        $this->useFixtureFont();
        $this->post(route('admin.social.ads.store'), $this->ad() + $this->upload())->assertSessionHas('flash_success');
        $ad = Ads::active()->sole();
        $id = $this->postJson(self::URL, self::DRAFT)->assertCreated()->assertJsonMissingPath('data.model_id')->json('data.id');
        $card = Cards::findOrFail($id);
        $original = Storage::disk('local')->get($card->pictureStoragePath());
        $this->assertSame(960, getimagesizefromstring($original)[1]);
        $this->assertSame([$card->uuid], $ad->fresh()->deploy);
        $vote = $card->reviews()->create(['model_type' => $card->model_type, 'model_id' => 1, 'point' => 1]);
        $ad->update(['active' => false]);
        $url = route('admin.social.cards.update', $card);
        $this->patch($url, ['content' => 'Corrected text'])->assertSessionHas('flash_success');
        $edited = $card->fresh();
        $this->assertNotSame($card->getPicture(), $edited->getPicture());
        $this->assertSame($card->picture, $edited->picture);
        $this->assertSame($card->config, array_intersect_key($edited->config, $card->config));
        $this->assertSame($card->model_id, $edited->model_id);
        $this->assertFalse($edited->active);
        $this->assertTrue($vote->fresh()->exists);
        $this->assertSame([$card->uuid], $ad->fresh()->deploy);
        $this->assertSame($original, Storage::disk('local')->get($card->pictureStoragePath()));
        $derived = Storage::disk('local')->get($edited->pictureStoragePath());
        $this->assertNotSame($original, $derived);
        $this->assertSame(960, getimagesizefromstring($derived)[1]);
        $this->get($edited->getPicture())->assertOk();
        $this->get($card->getPicture())->assertNotFound();
        $files = Storage::disk('local')->allFiles();
        DB::beginTransaction();
        app(CardsService::class)->update($edited, ['content' => 'Temporary change']);
        DB::rollBack();
        $this->assertSame($files, Storage::disk('local')->allFiles());
        Storage::disk('public')->delete($ad->picture['storage']);
        $this->patch($url, ['content' => 'Unsaved edit'])->assertSessionHasErrors('content')->assertSessionHasInput('content', 'Unsaved edit');
        $this->assertSame('Corrected text', $card->fresh()->content);
        Queue::assertNothingPushed();
    }

    public function test_old_public_article_keeps_no_ad_decision_and_pending_delivery_uses_latest_revision(): void
    {
        $this->useFixtureFont();
        $this->post(route('admin.social.ads.store'), $this->ad() + $this->upload())->assertSessionHas('flash_success');
        $card = Cards::firstOrFail();
        $card->update([
            'active' => true, 'blockade' => false,
            'config' => self::DRAFT['config'] + ['type' => 'article', 'ads' => ['result' => false]],
            'picture' => ['local' => 'storage/cards/images/old.jpeg'],
        ]);
        $platform = Platform::create([
            'name' => 'Synthetic', 'type' => Platform::TYPE_DISCORD, 'active' => true,
            'action' => Platform::ACTION_PUBLISH,
            'config' => ['webhook' => 'https://example.test/publish', 'discord_id' => '1', 'channel_id' => '2'],
        ]);
        Http::fake(['https://example.test/publish*' => Http::response(['id' => '123'])]);
        $job = new DiscordPublishJob($card, $platform);
        $this->patch(route('admin.social.cards.update', $card), ['content' => 'New description'])->assertSessionHas('flash_success');
        $new = $card->fresh();
        $this->assertSame($card->picture, $new->picture);
        $this->assertSame([], Ads::active()->sole()->deploy);
        $this->assertSame(720, getimagesizefromstring(Storage::disk('local')->get($new->pictureStoragePath()))[1]);
        Queue::assertNothingPushed();
        Http::assertNothingSent();
        $job->handle();
        $job->handle();
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request['embeds'][0]['image']['url'] === $new->getPicture()
            && $request['embeds'][0]['description'] === $new->content);
    }

    public function test_missing_or_damaged_banner_does_not_charge_a_deployment(): void
    {
        $this->useFixtureFont();
        $this->post(route('admin.social.ads.store'), $this->ad() + $this->upload())->assertSessionHas('flash_success');
        $ad = Ads::active()->sole();
        $disk = Storage::disk('public');
        $disk->delete($ad->picture['storage']);
        $this->patch(route('admin.social.ads.update', $ad), $this->ad())->assertSessionHasErrors('ads_banner');
        foreach (['missing', 'damaged'] as $state) {
            if ($state === 'damaged') {
                $disk->put($ad->picture['storage'], 'invalid');
            }
            $draft = self::DRAFT;
            $draft['content'] .= $state;
            $id = $this->postJson(self::URL, $draft)->assertCreated()->json('data.id');
            $this->assertFalse(Cards::findOrFail($id)->config['ads']['result']);
            $this->assertSame([], $ad->fresh()->deploy);
        }
    }

    public function test_combined_banner_is_restored_after_failed_replacement(): void
    {
        $fields = $this->ad(Ads::TYPE_ALL) + ['content' => 'Test text'];
        $this->post(route('admin.social.ads.store'), $fields + $this->upload())->assertSessionHas('flash_success');
        $ad = Ads::active()->sole();
        $disk = Storage::disk('public');
        $before = $disk->allFiles();
        DB::beginTransaction();
        $this->patch(route('admin.social.ads.update', $ad), $fields + $this->upload())->assertSessionHas('flash_success');
        $this->assertCount(2, $disk->allFiles());
        DB::rollBack();
        $this->assertSame($ad->picture, $ad->fresh()->picture);
        $this->assertSame($before, $disk->allFiles());
    }

    public function test_no_ad_text_ad_and_missing_or_corrupt_banner_never_reserve_banner_space(): void
    {
        $this->useFixtureFont();
        $this->post(route('admin.social.ads.store'), $this->ad(Ads::TYPE_CONTENT) + ['content' => 'Text only'])
            ->assertSessionHas('flash_success');
        $ad = Ads::active()->sole();
        $id = $this->postJson(self::URL, self::DRAFT)->assertCreated()->json('data.id');
        $card = Cards::findOrFail($id);
        $this->assertSame(720, getimagesizefromstring(Storage::disk('local')->get($card->pictureStoragePath()))[1]);
        $this->assertSame([$card->uuid], $ad->fresh()->deploy);
        $this->assertSame('Text only', $card->adText());
        $this->get(route('frontend.social.cards.show', $card))->assertOk()->assertSee('Text only');
        $ad->update(['type' => Ads::TYPE_BANNER, 'picture' => ['storage' => 'ads/banner/missing.png']]);
        foreach (['missing', 'corrupt', 'inactive', 'legacy'] as $state) {
            if ($state === 'corrupt') {
                Storage::disk('public')->put('ads/banner/missing.png', 'invalid');
            } elseif ($state === 'inactive') {
                $ad->update(['active' => false]);
            } elseif ($state === 'legacy') {
                $ad->update(['active' => true, 'picture' => ['local' => 'img/default/banner-ads.png']]);
            }
            $image = app(ImagesGenerator::class)->content('Example')->theme('black-green')->font('auraka')->build();
            $this->assertSame($state === 'legacy', $image['ads']['result']);
            $this->assertSame($state === 'legacy' ? 960 : 720, getimagesizefromstring(Storage::disk('local')->get($image['picture']))[1]);
        }
    }
}
