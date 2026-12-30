<?php

namespace Tests\Feature\Backend;

use App\Domains\Auth\Models\User;
use App\Domains\Social\Models\Cards;
use App\Domains\Social\Models\Platform;
use App\Http\Livewire\Backend\SocialCommentsTable;
use App\Http\Livewire\Backend\SocialPlatformTable;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\TestCase;

class CardPlatformSecurityTest extends TestCase
{
    public function test_card_only_viewer_can_open_the_card_but_cannot_read_platforms(): void
    {
        $card = $this->card();
        $platform = $this->platform($card, 'Restricted platform');
        $card->comments()->create(['platform_id' => $platform->id, 'content' => 'Visible comment']);
        $viewer = User::factory()->admin()->create();
        $viewer->givePermissionTo('admin.social.cards.list');
        $this->actingAs($viewer)->get(route('admin.social.cards.show', $card))
            ->assertOk()->assertSee($card->content)->assertSee('Visible comment')->assertDontSee('Restricted platform')
            ->assertDontSeeLivewire(SocialPlatformTable::class);
        Livewire::test(SocialPlatformTable::class, ['cards' => $card->id])->assertForbidden();
        Livewire::test(SocialCommentsTable::class, ['cards' => $card->id])
            ->set('search', 'Visible')->assertSee('Visible comment')->assertDontSee('Restricted platform')
            ->call('sortBy', 'platform_id')->assertStatus(422);
    }

    public function test_scoped_table_shows_only_active_links_to_this_card_and_keeps_the_index_intact(): void
    {
        $card = $this->card();
        $linked = $this->platform($card, 'Linked platform');
        $other = $this->platform($this->card(), 'Other platform');
        $inactive = $this->platform($card, 'Inactive platform');
        $inactive->update(['active' => false]);
        foreach ([$linked, $other, $inactive] as $platform) {
            $card->comments()->create(['platform_id' => $platform->id, 'content' => 'Visible comment']);
        }
        $this->platform($card, 'Removed link platform');
        $card->platformCards()->latest('id')->firstOrFail()->delete();
        $this->platform($card, 'Disabled link platform');
        $card->platformCards()->latest('id')->firstOrFail()->update(['active' => false]);
        $viewer = User::factory()->admin()->create();
        $viewer->givePermissionTo(['admin.social.cards.list', 'admin.social.platform.list']);
        $this->actingAs($viewer)->get(route('admin.social.cards.show', $card))
            ->assertOk()->assertSee('Linked platform')->assertDontSee('Other platform')
            ->assertDontSee('Inactive platform')->assertDontSee('Removed link platform')
            ->assertDontSee('Disabled link platform');
        $this->get(route('admin.social.platform.index'))->assertOk()
            ->assertSee('Linked platform')->assertSee('Other platform');

        $table = Livewire::test(SocialPlatformTable::class, ['cards' => $card->id]);
        $table->set('search', 'Other platform')->assertSee(__('No results found.'));
        $comments = Livewire::test(SocialCommentsTable::class, ['cards' => $card->id]);
        $comments->assertSee('Linked platform')->assertDontSee('Other platform')->assertDontSee('Inactive platform');
        $viewer->revokePermissionTo('admin.social.platform.list');
        $table->set('search', '')->assertForbidden();
        $comments->set('search', 'Visible')->assertSee('Visible comment')->assertDontSee('Linked platform');
    }

    public function test_card_scope_is_locked_on_subsequent_requests(): void
    {
        $this->loginAsAdmin();
        $table = Livewire::test(SocialPlatformTable::class, ['cards' => $this->card()->id]);
        $this->expectException(CannotUpdateLockedPropertyException::class);
        $table->set('cards', null);
    }

    public function test_each_platform_list_preserves_its_own_permissions(): void
    {
        $viewer = User::factory()->admin()->create();
        $this->actingAs($viewer);
        $card = $this->card();
        $this->platform($card, 'Linked platform');
        foreach (['active', 'deactivated', 'deleted'] as $status) {
            Livewire::test(SocialPlatformTable::class, ['status' => $status])->assertForbidden();
        }

        $viewer->givePermissionTo('admin.social.platform.deactivate');
        Livewire::test(SocialPlatformTable::class)->assertSee('Linked platform');
        Livewire::test(SocialPlatformTable::class, ['cards' => $card->id])->assertForbidden();
        $viewer->givePermissionTo(['admin.social.cards.list', 'admin.social.platform.reactivate']);
        Livewire::test(SocialPlatformTable::class, ['cards' => $card->id])->assertSee('Linked platform');
        Livewire::test(SocialPlatformTable::class, ['status' => 'deactivated'])->assertOk();
        $viewer->assignRole(config('boilerplate.access.role.social_admin'));
        Livewire::test(SocialPlatformTable::class, ['status' => 'deleted'])->assertOk();
    }

    private function card(): Cards
    {
        return Cards::create([
            'model_type' => User::class, 'model_id' => $this->getMasterAdmin()->id,
            'content' => 'Original card', 'active' => true,
        ]);
    }

    private function platform(Cards $card, string $name): Platform
    {
        $platform = Platform::create([
            'name' => $name, 'type' => Platform::TYPE_LOCAL,
            'action' => Platform::ACTION_INACTION, 'active' => true,
        ]);
        $card->platformCards()->create(['platform_id' => $platform->id, 'platform_type' => $platform->type]);

        return $platform;
    }
}
