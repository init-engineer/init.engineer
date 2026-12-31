<?php

namespace Tests\Feature\Backend;

use App\Domains\Auth\Models\User;
use App\Domains\Social\Models\Cards;
use App\Domains\Social\Models\Platform;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class CardManagementTest extends TestCase
{
    private const UPDATED = 'Corrected text for this submission only.';

    public function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        Http::preventStrayRequests();
    }

    public function test_deactivated_list_opens_an_edit_form_for_the_selected_card(): void
    {
        $this->loginAsAdmin();
        $card = $this->card();
        $other = $this->card(true);

        $this->get(route('admin.social.cards.index'))->assertOk()
            ->assertSee(route('admin.social.cards.deactivated'))->assertSee($other->content);
        $this->get(route('admin.social.cards.deactivated'))->assertOk()
            ->assertSee(route('admin.social.cards.edit', $card))
            ->assertSee(route('admin.social.cards.destroy', $card))
            ->assertDontSee($other->content);
        $this->get(route('admin.social.cards.edit', $card))->assertOk()
            ->assertSee(route('admin.social.cards.update', $card))
            ->assertSee('name="content"', false)->assertSee($card->content)
            ->assertSee('name="_token"', false)->assertSee('value="patch"', false);
    }

    public function test_update_changes_only_content_and_preserves_moderation_and_platforms(): void
    {
        $this->loginAsAdmin();
        $card = $this->card();
        $other = $this->card(true);
        $platform = $this->link($card, 'Linked platform');
        $this->link($other, 'Other platform');
        $review = $card->reviews()->create(['model_type' => User::class, 'model_id' => 1, 'point' => 1]);

        $this->patch(route('admin.social.cards.update', $card), [
            'content' => self::UPDATED, 'config' => [], 'picture' => [], 'active' => 1,
            'blockade' => 0, 'model_id' => 2, 'id' => $other->id,
        ])->assertRedirectToRoute('admin.social.cards.deactivated')->assertSessionHas('flash_success');

        $this->get(route('admin.social.cards.deactivated'))->assertOk()
            ->assertSee(self::UPDATED)->assertSee($platform->name)->assertDontSee('Other platform');
        $updated = $card->fresh();
        $this->assertSame(self::UPDATED, $updated->content);
        foreach (['config', 'picture', 'active', 'blockade', 'model_id'] as $field) {
            $this->assertSame($card->$field, $updated->$field);
        }
        $this->assertTrue($card->reviews()->whereKey($review)->exists());
        $this->assertSame($other->content, $other->fresh()->content);
        $this->assertSame($platform->id, $card->platformCards()->sole()->platform_id);
        Queue::assertNothingPushed();
    }

    public function test_delete_only_soft_deletes_the_selected_card_and_renders_the_deleted_list(): void
    {
        $this->loginAsAdmin();
        $card = $this->card();
        $other = $this->card(true);
        $platform = $this->link($card, 'Linked platform');
        $link = $card->platformCards()->sole();

        $this->delete(route('admin.social.cards.destroy', $card))
            ->assertRedirectToRoute('admin.social.cards.deleted')->assertSessionHas('flash_success');
        $this->assertSoftDeleted($card);
        $this->assertNotSoftDeleted($other);
        $this->assertNotSoftDeleted($platform);
        $this->assertNotSoftDeleted($link);
        $this->get(route('admin.social.cards.deleted'))->assertOk()->assertSee($card->content);
        $this->get(route('admin.social.cards.deactivated'))->assertOk()->assertDontSee($card->content);
        $this->delete(route('admin.social.cards.destroy', $card))
            ->assertRedirectToRoute('admin.dashboard')->assertSessionHas('flash_danger');
        $this->assertSoftDeleted($card);
        Queue::assertNothingPushed();
    }

    public function test_list_permissions_do_not_grant_edit_or_delete_access(): void
    {
        $card = $this->card();
        $this->link($card, 'Private platform');
        $viewer = User::factory()->admin()->create();
        $viewer->givePermissionTo(['admin.social.cards.list', 'admin.social.cards.reactivate']);
        $this->actingAs($viewer);
        $this->get(route('admin.social.cards.edit', $card))->assertRedirectToRoute('admin.dashboard');
        $this->patch(route('admin.social.cards.update', $card), ['content' => self::UPDATED])
            ->assertRedirectToRoute('admin.dashboard');
        $this->delete(route('admin.social.cards.destroy', $card))->assertRedirectToRoute('admin.dashboard');
        $this->assertSame($card->content, $card->fresh()->content);
        $this->assertNotSoftDeleted($card);
        $this->get(route('admin.social.cards.deactivated'))->assertOk()
            ->assertDontSee('Private platform')->assertDontSee(route('admin.social.cards.edit', $card))
            ->assertDontSee('name="delete-item"', false);
    }

    public function test_social_manager_can_edit_and_delete_without_the_administrator_role(): void
    {
        $card = $this->card();
        $manager = User::factory()->admin()->create();
        $manager->assignRole(config('boilerplate.access.role.social_admin'));
        $this->actingAs($manager);

        $this->get(route('admin.social.cards.edit', $card))->assertOk()
            ->assertSee(route('admin.social.cards.deactivated'));
        $this->followingRedirects()->patch(route('admin.social.cards.update', $card), ['content' => self::UPDATED])
            ->assertOk()->assertSee(self::UPDATED)->assertSee(__('Deactivated Cards'));
        $this->followingRedirects()->delete(route('admin.social.cards.destroy', $card))
            ->assertOk()->assertSee(__('Deleted Cards'))->assertSee(self::UPDATED);
        $this->assertSoftDeleted($card);
    }

    public function test_invalid_content_and_unrelated_platform_cannot_modify_a_card(): void
    {
        $this->loginAsAdmin();
        $card = $this->card();
        $other = $this->link($this->card(true), 'Unrelated platform');
        $url = route('admin.social.cards.update', $card);

        foreach (['', str_repeat('x', 4097)] as $content) {
            $this->patch($url, ['content' => $content])->assertSessionHasErrors('content');
        }
        $this->from(route('admin.social.cards.edit', $card))->followingRedirects()
            ->patch($url, ['content' => ['invalid']])->assertOk()->assertSee($card->content);
        $this->patchJson($url, ['content' => self::UPDATED, 'platform_id' => $other->id])
            ->assertUnprocessable()->assertJsonValidationErrors('platform_id');
        $this->deleteJson($url, ['platform_id' => $other->id])
            ->assertUnprocessable()->assertJsonValidationErrors('platform_id');
        $this->assertSame($card->content, $card->fresh()->content);
        $this->assertNotSoftDeleted($card);
    }

    public function test_missing_and_trashed_cards_cannot_be_edited_or_deleted(): void
    {
        $this->loginAsAdmin();
        $card = $this->card();
        $card->delete();

        foreach ([$card->id, $card->id + 1] as $id) {
            $this->get(route('admin.social.cards.edit', $id))->assertRedirectToRoute('admin.dashboard');
            $this->patch(route('admin.social.cards.update', $id), ['content' => self::UPDATED])
                ->assertRedirectToRoute('admin.dashboard');
            $this->delete(route('admin.social.cards.destroy', $id))->assertRedirectToRoute('admin.dashboard');
        }
        $this->assertSame($card->content, $card->fresh()->content);
        $this->assertSoftDeleted($card);
    }

    public function test_historical_cards_remain_manageable_without_an_author_or_platform(): void
    {
        $this->loginAsAdmin();
        $card = $this->card();
        $this->link($card, 'Removed platform')->delete();
        $this->link($card, 'Inactive platform')->update(['active' => false]);
        $this->link($card, 'Disabled link');
        $card->platformCards()->latest('id')->firstOrFail()->update(['active' => false]);
        $this->get(route('admin.social.cards.deactivated'))->assertOk()
            ->assertDontSee('Removed platform')->assertDontSee('Inactive platform')->assertDontSee('Disabled link');

        $author = User::factory()->create();
        $card->forceFill(['model_id' => $author->id, 'created_at' => null, 'updated_at' => null])->save();
        $author->delete();
        $this->get(route('admin.social.cards.deactivated'))->assertOk()->assertSee($card->content);
        $this->get(route('admin.social.cards.edit', $card))->assertOk()->assertSee($card->content);
        $this->get(route('admin.social.cards.show', $card))->assertOk()->assertSee($card->content);
        $this->followingRedirects()->delete(route('admin.social.cards.destroy', $card))
            ->assertOk()->assertSee($card->content);
    }

    public function test_active_card_still_returns_to_its_detail_with_only_linked_platforms(): void
    {
        $this->loginAsAdmin();
        $card = $this->card(true);
        $this->link($card, 'Active platform');
        $this->link($this->card(), 'Another platform');

        $this->patch(route('admin.social.cards.update', $card), ['content' => self::UPDATED])
            ->assertRedirectToRoute('admin.social.cards.show', $card);
        $this->get(route('admin.social.cards.show', $card))->assertOk()
            ->assertSee(self::UPDATED)->assertSee('Active platform')->assertDontSee('Another platform');
        $this->assertTrue($card->fresh()->active);
    }

    private function card(bool $active = false): Cards
    {
        return Cards::create([
            'model_type' => User::class, 'model_id' => $this->getMasterAdmin()->id,
            'content' => $active ? 'Active submission' : 'Deactivated submission <original>',
            'config' => ['type' => 'article', 'theme' => 'black-white'],
            'picture' => ['local' => 'img/default/800x600.png'],
            'active' => $active, 'blockade' => !$active,
        ]);
    }

    private function link(Cards $card, string $name): Platform
    {
        $platform = Platform::create([
            'name' => $name, 'type' => Platform::TYPE_LOCAL,
            'action' => Platform::ACTION_INACTION, 'active' => true,
        ]);
        $card->platformCards()->create(['platform_id' => $platform->id, 'platform_type' => $platform->type]);

        return $platform;
    }
}
