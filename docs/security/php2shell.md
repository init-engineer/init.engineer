# PHP2Shell response

## Status

The application previously allowed PHP 7.4 and the CI pipeline tested PHP 7.4.
That is no longer an acceptable production baseline. PHP2Shell is a PHP core
vulnerability: Laravel code changes cannot fully remediate it.

The PHP security releases published on 2026-10-21 identify these critical
issues:

- CVE-2026-109618 / GHSA-w8hw-w9fx-j79w — RCE through out-of-memory state
  corruption.
- CVE-2026-109619 / GHSA-6wmf-4rv5-p3rp — RCE through stale worker global
  state.

The fixed PHP versions are **8.2.35**, **8.3.36**, **8.4.27**, and **8.5.12**.
PHP 7.4 and PHP 8.1 are not covered by the upstream supported release list.

## Required deployment steps

1. Upgrade the PHP runtime used by the web SAPI (PHP-FPM, Apache mod_php,
   FrankenPHP, or LiteSpeed) to a patched version. Check the web SAPI, not
   only `php -v` from an unrelated CLI installation.
2. Restart or fully recycle every PHP worker after upgrading.
3. Apply [`deploy/php-security.ini.example`](../../deploy/php-security.ini.example)
   as administrator-controlled PHP/FPM configuration. The upload-progress
   setting must be applied before request parsing; `.user.ini` and
   `ini_set()` are not sufficient.
4. Enforce request-size and multipart limits at the reverse proxy as well as
   PHP. The committed `nginx.conf` is a Laravel route snippet, so the actual
   `client_max_body_size` must be added to the server/vhost configuration used
   by production.
5. Verify the effective web runtime from a controlled health check or server
   tooling, and confirm it is at least the fixed version for its branch.

The INI settings reduce specific attack paths but are not a replacement for
the PHP security update.

## Dependency checks

Run these commands from the repository root during deployment and CI:

```sh
composer validate --strict
composer audit --locked --no-interaction
php -v
php --ini
```

The project now rejects PHP versions below 8.2.35 through Composer and CI uses
PHP 8.3. This protects dependency installation and testing; it cannot change
the PHP binary already running in production.

## References

- https://www.php.net/archive/2026.php#2026-10-21-5
- https://github.com/php/php-src/security/advisories/GHSA-w8hw-w9fx-j79w
- https://github.com/php/php-src/security/advisories/GHSA-6wmf-4rv5-p3rp
- https://www.wiz.io/blog/php2shell-php-rce
