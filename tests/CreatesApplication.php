<?php

namespace Tests;

use Illuminate\Contracts\Console\Kernel;

/**
 * Trait CreatesApplication.
 */
trait CreatesApplication
{
    /**
     * Creates the application.
     *
     * @return \Illuminate\Foundation\Application
     */
    public function createApplication()
    {
        // phpunit.xml sets both server variables to SQLite. Only opt in explicitly.
        $server = getenv('TEST_DB_SERVER');
        if ($server !== false) {
            if (!in_array($server, ['mariadb:10.6.28', 'mysql:8.4'], true)
                || getenv('DB_CONNECTION') !== 'mysql' || getenv('DB_DATABASE') !== 'ci_upgrade'
                || getenv('DB_HOST') !== '127.0.0.1' || !getenv('DB_PORT')) {
                throw new \RuntimeException('Expected a disposable ci_upgrade database.');
            }
            $_SERVER['DB_CONNECTION'] = 'mysql';
            $_SERVER['DB_DATABASE'] = 'ci_upgrade';
        }

        $app = require __DIR__.'/../bootstrap/app.php';

        $app->make(Kernel::class)->bootstrap();

        // Fail before RefreshDatabase can wipe the wrong database.
        if ($server !== false) {
            $db = $app['db']->connection();
            if (!$app->environment('testing') || $db->getName() !== 'mysql' || $db->getDriverName() !== 'mysql'
                || $db->getConfig('host') !== '127.0.0.1' || $db->getConfig('unix_socket') || $db->getConfig('url')
                || (string) $db->getConfig('port') !== getenv('DB_PORT') || $db->getDatabaseName() !== 'ci_upgrade') {
                throw new \RuntimeException('Expected the local mysql test connection.');
            }
            $actual = $db->selectOne('SELECT VERSION() AS version, DATABASE() AS db, @@default_storage_engine AS engine');
            $versionMatches = $server === 'mysql:8.4'
                ? str_starts_with($actual->version, '8.4.')
                : str_starts_with($actual->version, '10.6.28-MariaDB');
            if (!$versionMatches || $actual->db !== 'ci_upgrade' || $actual->engine !== 'InnoDB') {
                throw new \RuntimeException("Expected $server on ci_upgrade with InnoDB, got $actual->version.");
            }
        }

        return $app;
    }
}
