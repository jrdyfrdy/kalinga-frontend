<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\TestCase as AppTestCase;

class TestDatabaseGuardTest extends TestCase
{
    private const SAFE = [
        'driver' => 'pgsql',
        'host' => '127.0.0.1',
        'port' => '55432',
        'database' => 'kalinga_test',
    ];

    public function test_it_allows_the_throwaway_database(): void
    {
        AppTestCase::assertOnlyTestDatabases([
            'default' => 'pgsql',
            'connections' => ['pgsql' => self::SAFE, 'pgsql_cloud' => self::SAFE],
        ]);

        $this->addToAssertionCount(1);
    }

    #[DataProvider('unsafeConnections')]
    public function test_it_refuses_any_other_database(array $override): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('pgsql_cloud');

        AppTestCase::assertOnlyTestDatabases([
            'default' => 'pgsql',
            'connections' => ['pgsql' => self::SAFE, 'pgsql_cloud' => [...self::SAFE, ...$override]],
        ]);
    }

    public static function unsafeConnections(): array
    {
        return [
            'remote host' => [['host' => 'db.example.com']],
            'developer database on the usual port' => [['port' => '5432']],
            'different database name' => [['database' => 'kalinga_db']],
            'url that overrides the host' => [['url' => 'postgres://db.example.com/kalinga_test']],
        ];
    }

    public function test_it_refuses_a_default_connection_that_is_not_postgres(): void
    {
        $this->expectException(RuntimeException::class);

        AppTestCase::assertOnlyTestDatabases([
            'default' => 'mysql',
            'connections' => ['mysql' => ['driver' => 'mysql'], 'pgsql' => self::SAFE],
        ]);
    }
}
