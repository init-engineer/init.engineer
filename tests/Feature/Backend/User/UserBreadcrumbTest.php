<?php

namespace Tests\Feature\Backend\User;

use App\Domains\Auth\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class UserBreadcrumbTest extends TestCase
{
    public static function names(): array
    {
        return [
            'missing' => [null, true],
            'empty' => ['', true],
            'whitespace' => [" \t　", true],
            'zero' => ['0', false],
            'escaped' => ['Alice & <Bob>', false],
        ];
    }

    #[DataProvider('names')]
    public function test_user_breadcrumbs_display_a_name_or_a_generic_label(?string $name, bool $fallback): void
    {
        Queue::fake();
        Http::preventStrayRequests();
        $this->loginAsAdmin();
        $user = User::factory()->user()->create(['name' => $name ?? 'Stored name']);
        if ($name === null) {
            // The current schema requires a name. Simulate a legacy model at route binding.
            Route::bind('user', fn ($id) => User::findOrFail($id)->forceFill(['name' => null]));
        }

        $label = e($fallback ? __('User') : $name);
        foreach (['show', 'edit', 'change-password'] as $page) {
            $html = $this->get(route('admin.auth.user.'.$page, $user))->assertOk()->getContent();
            $trail = Str::betweenFirst($html, '<ol class="breadcrumb', '</ol>');
            $this->assertStringNotContainsString($user->email, $trail);
            if ($page === 'show') {
                $this->assertSame($label, trim(Str::between($trail, '<li class="breadcrumb-item active">', '</li>')));
            } else {
                $link = Str::betweenFirst($trail, 'href="'.route('admin.auth.user.show', $user).'"', '</a>');
                $this->assertSame($label, Str::after($link, '>'));
            }
        }
    }
}
