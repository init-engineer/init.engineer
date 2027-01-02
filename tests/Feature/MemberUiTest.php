<?php

namespace Tests\Feature;

use App\Domains\Auth\Models\User;
use App\Domains\Social\Models\Cards;
use App\Http\Livewire\Backend;
use App\Http\Livewire\Frontend;
use DOMXPath;
use Livewire\Livewire;
use Tests\TestCase;

class MemberUiTest extends TestCase
{
    public function test_labels_reference_unique_fields_in_their_own_form(): void
    {
        foreach (['/register', '/login'] as $url) {
            $dom = new \DOMDocument();
            $dom->loadHTML($this->get($url)->assertOk()->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
            $xpath = new DOMXPath($dom);
            foreach ($xpath->query('//form[.//input[@name="email"]]//label[@for]') as $label) {
                $id = $label->getAttribute('for');
                $this->assertCount(1, $xpath->query("//*[@id='$id']"), "$url $id");
                $this->assertCount(1, $xpath->query("ancestor::form//input[@id='$id']", $label));
            }
            $this->assertCount($url === '/register' ? 2 : 1, $xpath->query('//input[@name="terms" and @required]'));
        }
    }

    public function test_zero_is_bound_on_every_searchable_list_and_whitespace_resets_it(): void
    {
        $this->loginAsAdmin();
        foreach ([
            Frontend\SocialCardsTable::class, Frontend\SocialCardsReviewTable::class,
            Frontend\SocialCardsSelfTable::class, Frontend\CompanieSelfTable::class,
            Backend\SocialCardsTable::class, Backend\UsersTable::class, Backend\RolesTable::class,
            Backend\SocialCommentsTable::class, Backend\SocialPlatformTable::class,
            Backend\SocialAdsTable::class, Backend\AnnouncementTable::class,
        ] as $class) {
            $table = new $class();
            $bindings = fn () => (new \ReflectionMethod($table, 'query'))->invoke($table)->getBindings();
            $table->search = ' 0 ';
            $this->assertContains('%0%', $bindings(), $class);
            $table->search = ' ';
            $this->assertNotContains('%%', $bindings(), $class);
        }
    }

    public function test_public_list_uses_the_responsive_gallery(): void
    {
        Cards::create(['model_type' => User::class, 'model_id' => 1, 'content' => 'Preview', 'active' => true]);
        $this->get('/cards')->assertOk()->assertSee('<gallery-slideshow', false);
    }

    public function test_search_resets_page_and_keeps_sort(): void
    {
        $this->loginAsAdmin();
        $existing = Cards::active(true)->blockade(false)->count();
        $matching = Cards::active(true)->blockade(false)->search('0')->count();
        foreach (range(1, 15) as $n) {
            Cards::create([
                'model_type' => User::class, 'model_id' => auth()->id(),
                'content' => sprintf('sample%02d', $n), 'active' => true,
            ]);
        }
        Livewire::test(Frontend\SocialCardsTable::class)
            ->set('search', 'sample')->call('sortBy', 'content')->call('gotoPage', 2)
            ->assertSee('sample15')->set('search', '0')
            ->assertSee('sample01')->assertDontSee('sample15')
            ->assertViewHas('rows', fn ($rows) => $rows->total() === $matching + 10 && $rows->currentPage() === 1)
            ->set('search', '')->assertSet('sort', 'content')
            ->assertViewHas('rows', fn ($rows) => $rows->total() === $existing + 15);
    }
}
