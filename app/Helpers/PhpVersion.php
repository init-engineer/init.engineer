<?php

namespace App\Helpers;

use Composer\Semver\Semver;

final class PhpVersion
{
    public static function satisfies(string $version, string $constraint): bool
    {
        // Accept stable releases and numeric distro revisions such as -1~deb12u1.
        // Do not strip a PHP prerelease suffix such as RC1 or -dev.
        if (!preg_match('/^(\d+\.\d+\.\d+)(?:-\d[\w.+~:-]*|\+[\w.-]+)?$/D', $version, $matches)) {
            return false;
        }

        return Semver::satisfies($matches[1], $constraint);
    }
}
