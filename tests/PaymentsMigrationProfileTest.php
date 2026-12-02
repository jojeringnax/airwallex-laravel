<?php

declare(strict_types=1);

namespace Jojeringnax\AirwallexLaravel\Tests;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Jojeringnax\AirwallexLaravel\Payments\Models\Customer;
use Jojeringnax\AirwallexLaravel\Payments\Models\Intent;
use Jojeringnax\AirwallexLaravel\Payments\Models\Operation;
use Jojeringnax\AirwallexLaravel\Services\SweepRegistry;
use Jojeringnax\AirwallexLaravel\Tests\Support\TestDatabase;
use Symfony\Component\Process\Process;

class PaymentsMigrationProfileTest extends TestCase
{
    private const MIGRATIONS = __DIR__.'/../database/migrations';

    private const CONTEXT = ['environment' => 'sandbox', 'account_id' => 'migration-account'];

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('airwallex.migration_profile', 'payments');
        $app['config']->set('airwallex.organization_id', null);
        $app['config']->set('airwallex.payments.account_id', self::CONTEXT['account_id']);
    }

    public function test_standalone_profile_migrates_rolls_back_and_reapplies_without_billing(): void
    {
        config(['database.connections.host' => TestDatabase::connection(), 'airwallex.database.connection' => 'testing']);
        DB::setDefaultConnection('host');
        $schema = Schema::connection('testing');
        $arguments = ['--database' => 'testing', '--force' => true];
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        self::assertFalse(Schema::hasTable('airwallex_payment_customers'));
        self::assertSame(0, DB::table('migrations')->count());

        $this->artisan('migrate', $arguments)->assertSuccessful();
        self::assertTrue($schema->hasTable('airwallex_payment_customers'));
        self::assertTrue($schema->hasTable('airwallex_payment_disputes'));
        self::assertTrue($schema->hasTable('airwallex_global_account_deposits'));
        self::assertTrue($schema->hasTable('airwallex_sweeps'));
        self::assertFalse($schema->hasTable('airwallex_customers'));
        self::assertFalse($schema->hasTable('airwallex_operations'));
        self::assertFalse($schema->hasTable('airwallex_domain_events'));
        self::assertFalse(Route::has('airwallex.webhook'));
        self::assertArrayNotHasKey('airwallex:operations', Artisan::all());
        self::assertArrayHasKey('airwallex:payments-recover', Artisan::all());
        self::assertArrayHasKey('airwallex:allow-creation-retry', Artisan::all());
        self::assertArrayHasKey('airwallex:release-operation', Artisan::all());
        self::assertSame('payments', app(SweepRegistry::class)->families('payments_receipt')[0]->ownerType);
        $this->artisan('migrate:rollback', $arguments)->assertSuccessful();
        self::assertFalse($schema->hasTable('airwallex_payment_customers'));
        self::assertFalse($schema->hasTable('airwallex_sweeps'));
        $this->artisan('migrate', $arguments)->assertSuccessful();
        self::assertTrue($schema->hasTable('airwallex_payment_customers'));
        self::assertFalse($schema->hasTable('airwallex_customers'));
    }

    public function test_earlier_payments_migration_records_upgrade_without_recreating_owned_rows(): void
    {
        $paths = [self::MIGRATIONS.'/shared/2026_11_11_000001_create_airwallex_sweeps.php'];
        foreach (glob(self::MIGRATIONS.'/payments/2026_11_11_*.php') as $path) {
            $paths[] = $path;
        }
        $this->artisan('migrate', ['--realpath' => true, '--path' => $paths, '--force' => true])->assertSuccessful();
        $customer = Customer::create([...self::CONTEXT, 'billable_type' => 'team', 'billable_id' => 'legacy', 'remote_id' => 'legacy-customer']);
        $operation = [...self::CONTEXT, 'id' => (string) Str::ulid(), 'customer_id' => $customer->id, 'kind' => 'intent.create', 'action_key' => 'legacy-create', 'intent_hash' => str_repeat('a', 64), 'intent' => '{}', 'request_id' => (string) Str::uuid(), 'status' => 'ambiguous'];
        DB::table('airwallex_payment_operations')->insert($operation);
        DB::table('airwallex_payment_intents')->insert([
            ...self::CONTEXT, 'id' => (string) Str::ulid(), 'customer_id' => $customer->id, 'operation_id' => $operation['id'], 'merchant_order_id' => 'legacy-order', 'amount' => '10.00', 'currency' => 'USD',
        ]);

        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        $intent = DB::table('airwallex_payment_intents')->sole();
        self::assertSame('legacy-order', $intent->order_reservation);
        self::assertSame($operation['id'], $intent->operation_id);
        self::assertSame('legacy-customer', $customer->fresh()->remote_id);
        self::assertTrue(Schema::hasColumn('airwallex_payment_operations', 'confirmation_baseline'));
        self::assertTrue(Schema::hasColumns('airwallex_payment_operations', ['mutation_evidence', 'provider_http_status', 'provider_error_code', 'operation_release']));
        self::assertNull(Operation::sole()->mutation_evidence);
        self::assertFalse(Schema::hasTable('airwallex_operations'));

        $arguments = ['id' => $operation['id'], '--actor' => 'operator', '--reason' => 'ticket'];
        self::assertSame(1, Artisan::call('airwallex:allow-creation-retry', $arguments));
        self::assertSame('ambiguous', Operation::sole()->status);
        self::assertSame(0, Artisan::call('airwallex:allow-creation-retry', [...$arguments, '--payments' => true]));
        self::assertSame('superseded', Operation::sole()->status);
        self::assertNull(Intent::sole()->order_reservation);
    }

    public function test_opaque_provider_identities_and_composite_foreign_keys(): void
    {
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        foreach (['Cus-A', 'cus-a', 'cus-a ', 'é', "e\u{0301}"] as $index => $remoteId) {
            $customer = Customer::create([...self::CONTEXT, 'billable_type' => 'team', 'billable_id' => (string) $index, 'remote_id' => $remoteId]);
            self::assertSame($customer->id, Customer::where(self::CONTEXT)->where('remote_id', $remoteId)->sole()->id);
        }
        self::assertSame(5, Customer::count());

        try {
            DB::table('airwallex_payment_operations')->insert([
                ...self::CONTEXT, 'account_id' => 'foreign-account', 'id' => (string) Str::ulid(), 'customer_id' => $customer->id,
                'kind' => 'intent.create', 'action_key' => 'foreign', 'intent_hash' => str_repeat('a', 64), 'intent' => '{}',
                'request_id' => (string) Str::uuid(), 'status' => 'prepared',
            ]);
            self::fail('A foreign operation bypassed the composite customer ownership key.');
        } catch (QueryException $error) {
            self::assertSame('23000', (string) $error->getCode());
        }
        self::assertSame(0, DB::table('airwallex_payment_operations')->count());
    }

    public function test_enabling_billing_after_payments_keeps_the_existing_migration_ledger(): void
    {
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        $customer = Customer::create([...self::CONTEXT, 'billable_type' => 'team', 'billable_id' => 'existing', 'remote_id' => 'existing-customer']);
        $paymentsLedger = DB::table('migrations')->orderBy('id')->pluck('batch', 'migration')->all();
        $arguments = ['--realpath' => true, '--path' => [self::MIGRATIONS.'/billing'], '--force' => true];
        config(['airwallex.migration_profile' => 'all']);

        $this->artisan('migrate', $arguments)->assertSuccessful();
        $combinedLedger = DB::table('migrations')->orderBy('id')->pluck('batch', 'migration')->all();
        self::assertSame($paymentsLedger, array_intersect_key($combinedLedger, $paymentsLedger));
        self::assertTrue(Schema::hasColumn('airwallex_operations', 'retry_release'));
        self::assertTrue(Schema::hasColumn('airwallex_payment_operations', 'retry_release'));
        $this->artisan('migrate:rollback', $arguments)->assertSuccessful();
        self::assertFalse(Schema::hasTable('airwallex_operations'));
        self::assertTrue(Schema::hasColumn('airwallex_payment_operations', 'retry_release'));
        self::assertSame($paymentsLedger, DB::table('migrations')->orderBy('id')->pluck('batch', 'migration')->all());
        self::assertSame('existing-customer', $customer->fresh()->remote_id);
    }

    public function test_two_processes_contending_for_one_order_keep_one_original_reservation_and_write(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            self::markTestSkipped('This race qualifies competing InnoDB writes.');
        }
        $directory = sys_get_temp_dir().'/airwallex-payment-order-'.bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        $barrier = $directory.'/go';
        $processes = [];

        try {
            $this->artisan('migrate', ['--force' => true])->assertSuccessful();
            foreach ([1, 2] as $entry) {
                $customer = Customer::create([...self::CONTEXT, 'billable_type' => 'team', 'billable_id' => (string) $entry, 'remote_id' => 'remote-'.$entry]);
                $process = new Process([PHP_BINARY, '-d', 'display_errors=stderr', __DIR__.'/Fixtures/payments-intent-worker.php', $barrier, $customer->id]);
                $process->setTimeout(15);
                $process->start();
                $processes[] = $process;
            }
            $deadline = microtime(true) + 5;
            do {
                $ready = count(array_filter($processes, fn (Process $process) => str_contains($process->getOutput(), "READY\n")));
                if ($ready === 2) {
                    break;
                }
                usleep(1000);
            } while (microtime(true) < $deadline);
            self::assertSame(2, $ready);
            touch($barrier);

            $results = [];
            foreach ($processes as $process) {
                $process->wait();
                self::assertTrue($process->isSuccessful(), $process->getErrorOutput());
                $results[] = json_decode(str_replace("READY\n", '', $process->getOutput()), true, flags: JSON_THROW_ON_ERROR);
            }
            self::assertEqualsCanonicalizing(['ambiguous', 'conflict'], array_column($results, 'outcome'));
            self::assertSame(1, array_sum(array_column($results, 'writes')));
            $original = Operation::sole();
            $intent = Intent::sole();
            self::assertSame('ambiguous', $original->status);
            self::assertSame($original->id, $intent->operation_id);
            self::assertSame($original->customer_id, $intent->customer_id);
            self::assertSame('race-order', $intent->order_reservation);
        } finally {
            foreach ($processes as $process) {
                $process->stop();
            }
            $this->app['files']->deleteDirectory($directory);
        }
    }
}
