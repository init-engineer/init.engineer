<?php

namespace Tests\Feature\Backend;

use App\Helpers\GitRevision;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class GitRevisionTest extends TestCase
{
    private string $release;

    public function setUp(): void
    {
        parent::setUp();

        $this->release = sys_get_temp_dir().'/revision-'.bin2hex(random_bytes(8));
        File::ensureDirectoryExists($this->release.'/deploy');
        File::ensureDirectoryExists($this->release.'/app/Helpers');
        foreach (['deploy/write-revision.php', 'app/Helpers/GitRevision.php'] as $path) {
            copy(base_path($path), $this->release.'/'.$path);
        }
        $this->app->instance(GitRevision::class, new GitRevision($this->release.'/deploy/revision'));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->release);
        parent::tearDown();
    }

    public function test_checkout_uses_its_own_head_even_with_conflicting_build_metadata(): void
    {
        if (!file_exists(base_path('.git'))) {
            $this->markTestSkipped('Requires a Git checkout.');
        }

        $git = fn ($arg) => trim((new Process(['git', 'rev-parse', $arg], base_path()))->mustRun()->getOutput());
        file_put_contents($this->release.'/.git', 'gitdir: '.$git('--absolute-git-dir')."\n");
        $this->build(str_repeat('b', 40));
        $this->assertSame($git('HEAD'), app(GitRevision::class)->current());
    }

    public function test_packaged_releases_switch_and_roll_back_without_git(): void
    {
        $this->loginAsAdmin();
        $a = str_repeat('ab', 20);
        $b = str_repeat('cd', 32);
        foreach ([$a, $b, $a] as $sha) {
            $this->build(strtoupper($sha));
            $this->get('/admin/dashboard')->assertOk()
                ->assertSeeInOrder([__('Copyright'), '&copy; '.date('Y'), 'http://laravel-boilerplate.com',
                    __(appName()), __('All Rights Reserved'), 'Git ', 'title="'.$sha.'">'.substr($sha, 0, 12),
                    __('Powered by'), 'http://laravel-boilerplate.com', 'https://coreui.io', 'CoreUI'], false)
                ->assertDontSee($sha === $a ? $b : $a);
        }
    }

    public function test_missing_or_invalid_revision_never_reuses_a_previous_value_or_echoes_input(): void
    {
        $this->loginAsAdmin();
        $this->get('/admin/dashboard')->assertOk()->assertSee('版本未知');
        $sha = str_repeat('a', 40);
        foreach ([false, 'deadbeef1234', str_repeat('0', 40), $sha."\n", $sha.'<script>', '/private/path'] as $bad) {
            $this->build($sha);
            $this->build($bad);
            $this->assertSame('', file_get_contents($this->release.'/deploy/revision'));
        }

        file_put_contents($this->release.'/deploy/revision', $sha.'<script>');
        $this->get('/admin/dashboard')->assertOk()->assertSee('版本未知')->assertDontSee(substr($sha, 0, 12));
    }

    public function test_revision_is_absent_from_public_responses(): void
    {
        $sha = str_repeat('ef', 20);
        $this->build($sha);
        foreach (['/', '/login', '/api/social/cards/1/comments'] as $path) {
            $this->get($path)->assertOk()->assertDontSee(substr($sha, 0, 12))->assertDontSee('版本未知');
        }
    }

    private function build(string|false $source): void
    {
        (new Process([PHP_BINARY, 'deploy/write-revision.php'], $this->release, ['SOURCE_VERSION' => $source]))
            ->mustRun();
    }
}
