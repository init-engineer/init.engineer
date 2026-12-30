<?php

namespace Tests\Feature;

use App\Helpers\PhpVersion;
use PHPUnit\Framework\TestCase;

class PhpSecurityTest extends TestCase
{
    private function manifest(): array
    {
        return json_decode(file_get_contents(__DIR__.'/../../composer.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    public function test_each_supported_php_branch_has_its_own_patch_floor(): void
    {
        $manifest = $this->manifest();
        $constraint = $manifest['require']['php'];
        $this->assertSame('8.3.38', $manifest['config']['platform']['php']);

        foreach (['8.3' => 38, '8.4' => 29, '8.5' => 14] as $branch => $patch) {
            $this->assertFalse(PhpVersion::satisfies($branch.'.'.($patch - 1), $constraint), $branch);
            $this->assertTrue(PhpVersion::satisfies($branch.'.'.$patch, $constraint), $branch);
            $this->assertTrue(PhpVersion::satisfies($branch.'.'.($patch + 1), $constraint), $branch);
        }

        $this->assertFalse(PhpVersion::satisfies('8.2.37', $constraint));
        $this->assertFalse(PhpVersion::satisfies('8.6.1', $constraint));
    }

    public function test_only_stable_php_builds_accept_distribution_revisions(): void
    {
        $constraint = $this->manifest()['require']['php'];
        $this->assertTrue(PhpVersion::satisfies('8.3.38-1+ubuntu22.04.1', $constraint));
        $this->assertTrue(PhpVersion::satisfies('8.4.29-1~deb12u1', $constraint));
        $this->assertTrue(PhpVersion::satisfies('8.5.14-1+ubuntu24.04.1+deb.sury.org+1', $constraint));
        foreach (['8.3.37-1~deb12u1', '8.3.38RC1', '8.4.28-1~deb12u1', '8.5.14-dev', '8.5.14RC1', '8.5.14alpha1', 'invalid'] as $version) {
            $this->assertFalse(PhpVersion::satisfies($version, $constraint), $version);
        }
    }

    public function test_php_fpm_and_standalone_upload_limits_agree(): void
    {
        $deploy = __DIR__.'/../../deploy/';
        $pool = parse_ini_file($deploy.'php-fpm.conf', false, INI_SCANNER_TYPED);
        $ini = parse_ini_file($deploy.'php-security.ini.example', false, INI_SCANNER_TYPED);
        $settings = $pool['php_admin_flag'] + $pool['php_admin_value'];
        ksort($settings);
        ksort($ini);

        $this->assertSame($ini, $settings);
        $this->assertFalse($settings['session.upload_progress.enabled']);
        $this->assertFalse($settings['display_errors']);
        $this->assertTrue($settings['log_errors']);
        $this->assertSame(1020, $settings['max_multipart_body_parts']);
        $this->assertSame('32M', $settings['post_max_size']);
        $this->assertGreaterThanOrEqual(10 * 1024 * 1024, ini_parse_quantity($settings['upload_max_filesize']));
        $this->assertLessThan(ini_parse_quantity($settings['post_max_size']), ini_parse_quantity($settings['upload_max_filesize']));
    }
}
