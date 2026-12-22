<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    private const TEST_HOST = '127.0.0.1';

    private const TEST_PORT = '55432';

    /** Numbered copies let parts of the suite run at the same time. */
    private const TEST_DATABASES = '/^kalinga_test(_\d+)?$/D';

    /**
     * Runs before RefreshDatabase, which wipes whatever database it is given.
     */
    public function createApplication()
    {
        $app = parent::createApplication();

        self::assertOnlyTestDatabases($app['config']->get('database'));

        return $app;
    }

    /**
     * Stops the tests unless every Postgres connection is the throwaway database.
     * The app switches between connections itself, so checking only the default is not enough.
     */
    public static function assertOnlyTestDatabases(array $database): void
    {
        $default = $database['default'] ?? null;

        if (($database['connections'][$default]['driver'] ?? null) !== 'pgsql') {
            throw new RuntimeException("Refusing to run tests: default connection [{$default}] is not Postgres.");
        }

        foreach ($database['connections'] as $name => $connection) {
            if (($connection['driver'] ?? null) !== 'pgsql') {
                continue;
            }

            $isTestDatabase = empty($connection['url'])
                && ($connection['host'] ?? null) === self::TEST_HOST
                && (string) ($connection['port'] ?? '') === self::TEST_PORT
                && preg_match(self::TEST_DATABASES, (string) ($connection['database'] ?? '')) === 1;

            if (! $isTestDatabase) {
                throw new RuntimeException(
                    "Refusing to run tests: connection [{$name}] does not point at the throwaway test database. "
                    .'Check phpunit.xml, and run "php artisan config:clear" if the config is cached.'
                );
            }
        }
    }
}
