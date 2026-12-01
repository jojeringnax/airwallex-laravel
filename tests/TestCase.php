<?php

declare(strict_types=1);

namespace Jojeringnax\AirwallexLaravel\Tests;

use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Jojeringnax\AirwallexLaravel\AirwallexServiceProvider;
use Jojeringnax\AirwallexLaravel\Tests\Support\FakeHttpClient;
use Jojeringnax\AirwallexLaravel\Tests\Support\TestDatabase;
use Orchestra\Testbench\TestCase as Orchestra;
use Psr\Http\Client\ClientInterface;

abstract class TestCase extends Orchestra
{
    /** @var array{testClass: class-string, connection: array, tables: list<string>}|null */
    private static ?array $mysqlMigrationFixture = null;

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('AIRWALLEX_TEST_DATABASE') === 'mysql') {
            $this->resetMySqlDatabase();
        }
        // A new worker scope must also remain unable to reach the network.
        $this->app->bind(ClientInterface::class, fn () => new FakeHttpClient);
    }

    /**
     * Opt in from setUp before creating application fixture tables.
     * Tests using this fixture must leave the package schema and migration ledger intact.
     */
    protected function migratePackageFixture(): void
    {
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();

        if (getenv('AIRWALLEX_TEST_DATABASE') === 'mysql' && self::$mysqlMigrationFixture === null) {
            $connection = DB::connection();
            self::$mysqlMigrationFixture = [
                'testClass' => static::class,
                'connection' => $connection->getConfig(),
                'tables' => Schema::getTableListing($connection->getDatabaseName(), false),
            ];
        }
    }

    private function resetMySqlDatabase(): void
    {
        $connection = DB::connection();
        $fixture = self::$mysqlMigrationFixture;
        if ($fixture === null || $fixture['testClass'] !== static::class || $fixture['connection'] !== $connection->getConfig()) {
            self::$mysqlMigrationFixture = null;
            Schema::dropAllTables();

            return;
        }

        $existingTables = Schema::getTableListing($connection->getDatabaseName(), false);
        if (array_diff($fixture['tables'], $existingTables) !== []) {
            self::$mysqlMigrationFixture = null;
            Schema::dropAllTables();

            return;
        }

        Schema::withoutForeignKeyConstraints(function () use ($connection, $fixture, $existingTables): void {
            foreach (array_diff($existingTables, $fixture['tables']) as $table) {
                Schema::drop($table);
            }

            // End the cleanup transaction before the test so real commits and OS workers work normally.
            $connection->transaction(function () use ($connection, $fixture): void {
                foreach (array_diff($fixture['tables'], ['migrations']) as $table) {
                    $connection->table($table)->delete();
                }
            });
        });
    }

    /** @param Application $app */
    protected function getPackageProviders($app): array
    {
        return [AirwallexServiceProvider::class];
    }

    /** @param Application $app */
    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('a', 32)));
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', TestDatabase::connection());
        $app['config']->set('cache.default', 'array');
        $app['config']->set('queue.default', 'sync');
        $app['config']->set('airwallex.environment', 'sandbox');
        $app['config']->set('airwallex.organization_id', 'org-test');
        $app['config']->set('airwallex.client_id', 'client-synthetic');
        $app['config']->set('airwallex.api_key', 'key-synthetic');
        $app['config']->set('airwallex.legal_entity_id', 'entity-test');
        $app['config']->set('airwallex.linked_payment_account_id', 'collector-test');
        $app['config']->set('airwallex.currency', 'USD');
    }
}
