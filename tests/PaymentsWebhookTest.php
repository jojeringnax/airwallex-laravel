<?php

declare(strict_types=1);

namespace Jojeringnax\AirwallexLaravel\Tests;

use Closure;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Jojeringnax\AirwallexLaravel\Events\PaymentObserved;
use Jojeringnax\AirwallexLaravel\Exception\ConflictException;
use Jojeringnax\AirwallexLaravel\Models\WebhookReceipt;
use Jojeringnax\AirwallexLaravel\Payments\Client;
use Jojeringnax\AirwallexLaravel\Payments\Context;
use Jojeringnax\AirwallexLaravel\Payments\Instruments;
use Jojeringnax\AirwallexLaravel\Payments\Intents;
use Jojeringnax\AirwallexLaravel\Payments\Jobs\ProcessReceipt;
use Jojeringnax\AirwallexLaravel\Payments\Models\Customer;
use Jojeringnax\AirwallexLaravel\Payments\Models\Instrument;
use Jojeringnax\AirwallexLaravel\Payments\Models\Intent;
use Jojeringnax\AirwallexLaravel\Payments\Models\MethodObservation;
use Jojeringnax\AirwallexLaravel\Payments\Models\Observation;
use Jojeringnax\AirwallexLaravel\Payments\Models\Operation;
use Jojeringnax\AirwallexLaravel\Payments\Models\Receipt;
use Jojeringnax\AirwallexLaravel\Payments\Models\Refund;
use Jojeringnax\AirwallexLaravel\Payments\Operations;
use Jojeringnax\AirwallexLaravel\Payments\Receipts;
use Jojeringnax\AirwallexLaravel\Payments\Recovery;
use Jojeringnax\AirwallexLaravel\Services\OperationReleases;
use Jojeringnax\AirwallexLaravel\Tests\Support\FakeHttpClient;
use Jojeringnax\AirwallexLaravel\Tests\Support\TestDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Symfony\Component\Process\Process;

class PaymentsWebhookTest extends TestCase
{
    private string $directory;

    private Customer $customer;

    private Intent $intent;

    private array $state;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('airwallex.payments.webhook.enabled', true);
        $app['config']->set('airwallex.payments.account_id', 'account-payments');
        $app['config']->set('airwallex.payments.client_id', 'payments-client');
        $app['config']->set('airwallex.payments.api_key', 'payments-key');
    }

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-11T09:00:00Z');
        $this->directory = sys_get_temp_dir().'/airwallex-payment-receipts-'.bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
        touch($this->directory.'/db.sqlite');
        config(['database.connections.testing' => TestDatabase::connection($this->directory.'/db.sqlite'), 'queue.default' => 'sync',
            'queue.connections.payment-proof' => ['driver' => 'database', 'connection' => 'testing', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 300, 'after_commit' => false],
            'queue.failed' => ['driver' => 'database-uuids', 'database' => 'testing', 'table' => 'failed_jobs'],
            'airwallex.payments.webhook.secret' => 'synthetic-payment-secret', 'airwallex.payments.webhook.queue_connection' => 'payment-proof', 'airwallex.payments.webhook.queue' => 'payment-receipts',
            'airwallex.payments.events.queue_connection' => 'payment-proof', 'airwallex.payments.events.queue' => 'payment-events']);
        DB::purge('testing');
        $this->migratePackageFixture();
        Schema::create('jobs', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });
        Schema::create('failed_jobs', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('uuid')->unique();
            $table->text('connection');
            $table->text('queue');
            $table->longText('payload');
            $table->longText('exception');
            $table->timestamp('failed_at')->useCurrent();
        });
        $this->customer = Customer::create([...app(Context::class)->attributes(), 'billable_type' => 'webhook_owner', 'billable_id' => 'one', 'merchant_customer_id' => 'merchant-one', 'remote_id' => 'cus-one']);
        $operation = Operation::create([...app(Context::class)->attributes(), 'customer_id' => $this->customer->id, 'kind' => 'intent.create', 'action_key' => 'seed', 'target_id' => null, 'remote_id' => 'int-one',
            'request_id' => 'cf15d1ce-cdab-4ac7-a5cb-3948385103cc', 'intent_hash' => hash('sha256', 'synthetic'), 'intent' => [], 'status' => 'succeeded']);
        $this->state = ['id' => 'int-one', 'customer_id' => 'cus-one', 'merchant_order_id' => 'order-one', 'amount' => '10.00', 'currency' => 'USD', 'status' => 'REQUIRES_PAYMENT_METHOD', 'captured_amount' => '0.00',
            'request_id' => $operation->request_id, 'updated_at' => '2026-11-11T08:00:00Z', 'client_secret' => 'SYNTHETIC-PRIVATE-BOOTSTRAP'];
        $this->intent = Intent::create([...app(Context::class)->attributes(), 'customer_id' => $this->customer->id, 'operation_id' => $operation->id, 'remote_id' => 'int-one', 'merchant_order_id' => 'order-one',
            'amount' => '10.00', 'currency' => 'USD', 'status' => 'REQUIRES_PAYMENT_METHOD', 'captured_amount' => '0.00', 'snapshot' => $this->state]);
    }

    protected function tearDown(): void
    {
        DB::disconnect('testing');
        $this->app['files']->deleteDirectory($this->directory);
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function transport(?Closure $handler = null): object
    {
        app('cache')->flush();
        $http = new class($handler ?? fn () => FakeHttpClient::json($this->state)) implements ClientInterface
        {
            public array $requests = [];

            public function __construct(private Closure $handler) {}

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->requests[] = $request;
                if (str_ends_with($request->getUri()->getPath(), '/authentication/login')) {
                    return FakeHttpClient::login();
                }

                return ($this->handler)($request);
            }
        };
        $this->app->bind(ClientInterface::class, fn () => $http);
        $this->app->forgetInstance(Client::class);

        return $http;
    }

    private function body(string $id, array $overrides = []): string
    {
        return json_encode(array_replace(['id' => $id, 'name' => 'payment_intent.succeeded', 'account_id' => 'account-payments', 'created_at' => '2026-11-11T09:00:00Z', 'version' => '2026-08-21',
            'data' => ['object' => ['id' => 'int-one', 'status' => 'SUCCEEDED', 'customer_id' => 'cus-one']]], $overrides), JSON_THROW_ON_ERROR);
    }

    private function postDelivery(string $body): Receipt
    {
        $timestamp = (string) now()->getTimestampMs();
        $this->call('POST', '/airwallex/payments/webhook', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_TIMESTAMP' => $timestamp, 'HTTP_X_SIGNATURE' => hash_hmac('sha256', $timestamp.$body, 'synthetic-payment-secret')], $body)->assertOk();

        return Receipt::query()->where('digest', hash('sha256', $body))->firstOrFail();
    }

    private function work(string $queue): void
    {
        self::assertSame(0, Artisan::call('queue:work', ['connection' => 'payment-proof', '--queue' => $queue, '--stop-when-empty' => true, '--sleep' => 0, '--tries' => 1, '--timeout' => 0, '--memory' => 256]));
    }

    public function test_signed_event_is_only_locator_and_real_workers_deliver_canonical_observations_once_per_identity(): void
    {
        config(['database.connections.host' => TestDatabase::connection(), 'airwallex.database.connection' => 'testing']);
        DB::setDefaultConnection('host');
        $database = DB::connection('testing');
        $interleave = null;
        $http = $this->transport(function () use (&$interleave) {
            $race = $interleave;
            $interleave = null;
            $race?->__invoke();

            return FakeHttpClient::json($this->state);
        });
        $this->state = [...$this->state, 'status' => 'PENDING', 'updated_at' => '2026-11-11T09:00:01Z'];
        $observed = [];
        Event::listen(PaymentObserved::class, function (PaymentObserved $event) use (&$observed): void {
            if ($event->resourceType === 'airwallex_payment_intents') {
                $observed[] = [$event->id, $event->payload];
            }
        });
        $body = $this->body('event-pending');
        $receipt = $this->postDelivery($body);
        self::assertSame('pending', $receipt->status);
        self::assertSame([], $http->requests);
        self::assertSame('sync', config('queue.default'));
        self::assertSame(1, $database->table('jobs')->where('queue', 'payment-receipts')->count());
        $concurrentReceipt = $this->postDelivery($this->body('event-pending-other'));
        $interleave = fn () => app(Receipts::class)->process($concurrentReceipt->id);
        $this->work('payment-receipts');
        self::assertSame('processed', $receipt->fresh()->status);
        self::assertSame('processed', $concurrentReceipt->fresh()->status);
        self::assertSame('PENDING', $this->intent->fresh()->status);
        self::assertFalse($this->intent->fresh()->paid());
        $this->app->forgetScopedInstances();
        $this->work('payment-events');
        self::assertCount(1, $observed);
        $count = count($http->requests);
        $this->postDelivery($body);
        self::assertSame($count, count($http->requests));
        self::assertSame(0, $database->table('jobs')->count());
        foreach (['attempt-one', 'attempt-two'] as $index => $attemptId) {
            $this->state = [...$this->state, 'status' => 'REQUIRES_PAYMENT_METHOD', 'updated_at' => '2026-11-11T09:00:0'.($index + 2).'Z',
                'latest_payment_attempt' => ['id' => $attemptId, 'status' => 'FAILED']];
            $failedBody = $this->body('failed-'.$attemptId, ['name' => 'payment_intent.payment_failed']);
            $this->postDelivery($failedBody);
            $this->work('payment-receipts');
            $this->postDelivery($failedBody);
            $this->work('payment-events');
            self::assertCount($index + 2, $observed);
            self::assertSame($attemptId, $observed[$index + 1][1]['payment_attempt_id']);
            self::assertSame('FAILED', $observed[$index + 1][1]['payment_attempt_status']);
            self::assertSame('payment_intent/int-one', $observed[$index + 1][1]['financial_identity']);
        }
        unset($this->state['latest_payment_attempt']['status']);
        $sparse = $this->postDelivery($this->body('failed-sparse', ['name' => 'payment_intent.payment_failed']));
        $this->work('payment-receipts');
        $this->work('payment-events');
        self::assertSame('processed', $sparse->fresh()->status);
        self::assertCount(3, $observed);
        $this->state['latest_payment_attempt']['status'] = 'AUTHORIZED';
        $contradictory = $this->postDelivery($this->body('attempt-contradiction', ['name' => 'payment_intent.updated']));
        $this->work('payment-receipts');
        $this->work('payment-events');
        self::assertSame('failed', $contradictory->fresh()->status);
        self::assertCount(3, $observed);
        $this->state = [...$this->state, 'status' => 'SUCCEEDED', 'captured_amount' => '10.00', 'updated_at' => '2026-11-11T09:00:04Z',
            'latest_payment_attempt' => ['id' => 'attempt-three', 'status' => 'CAPTURE_REQUESTED']];
        $paidReceipt = $this->postDelivery($this->body('event-paid', ['name' => 'payment_intent.updated']));
        $interleave = fn () => app(Intents::class)->reconcile($this->customer, $this->intent);
        $this->work('payment-receipts');
        $this->work('payment-events');
        self::assertSame('processed', $paidReceipt->fresh()->status);
        self::assertTrue($this->intent->fresh()->paid());
        self::assertCount(4, $observed);
        self::assertNotSame($observed[1][0], $observed[2][0]);
        self::assertSame('payment_intent/int-one', $observed[3][1]['financial_identity']);
        self::assertStringNotContainsString('PRIVATE', json_encode($observed, JSON_THROW_ON_ERROR));
        $terminalReadCount = count($http->requests);
        self::assertSame(0, Artisan::call('airwallex:payments-recover', ['--family' => 'intent']));
        self::assertCount($terminalReadCount, $http->requests);
        self::assertSame(0, Artisan::call('airwallex:payments-recover', ['--family' => 'intent', '--include-terminal' => true]));
        self::assertCount($terminalReadCount + 1, $http->requests);
        foreach (array_slice($http->requests, 1) as $request) {
            self::assertSame('GET', $request->getMethod());
        }
        self::assertSame(0, $database->table('failed_jobs')->count());
    }

    public function test_foreign_owner_version_alias_and_malformed_wrapper_are_durably_quarantined(): void
    {
        $http = $this->transport();
        foreach ([['account_id' => 'foreign'], ['version' => 'future'], ['accountId' => 'account-payments'], ['org_id' => 'org-test'], ['data' => (object) []], ['data' => ['id' => 'int-one']]] as $index => $override) {
            $receipt = $this->postDelivery($this->body('invalid-'.$index, $override));
            self::assertSame('quarantined', $receipt->status);
            self::assertNotNull($receipt->body);
        }
        self::assertSame([], $http->requests);
        self::assertSame(0, DB::table('jobs')->count());
        if (config('airwallex.migration_profile') === 'payments') {
            self::assertFalse(Schema::hasTable('airwallex_webhook_receipts'));
        } else {
            self::assertSame(0, WebhookReceipt::count());
        }
    }

    public function test_audited_release_waits_for_terminal_evidence_and_survives_late_signed_delivery(): void
    {
        $http = $this->transport();
        $operation = app(Operations::class)->prepare($this->customer, 'uncertain-confirm', 'intent.confirm', [], $this->intent->remote_id);
        $arguments = ['id' => $operation->id, '--payments' => true, '--actor' => 'operator', '--reason' => 'support ticket'];
        $this->artisan('airwallex:release-operation', $arguments)->assertFailed();
        $operation->forceFill(['status' => 'in_flight'])->save();
        $this->artisan('airwallex:release-operation', $arguments)->assertFailed();
        self::assertSame([], $http->requests);
        $operation->forceFill(['status' => 'ambiguous'])->save();
        $this->artisan('airwallex:release-operation', $arguments)->assertFailed();
        self::assertNotNull($operation->fresh()->lock_key);

        $this->state = [...$this->state, 'status' => 'SUCCEEDED', 'captured_amount' => '10.00', 'updated_at' => '2026-11-11T09:00:02Z'];
        $this->artisan('airwallex:release-operation', $arguments)->assertSuccessful();
        $originalRequestId = $operation->request_id;
        $operation->refresh();
        $audit = $operation->getAttribute('operation_release');
        self::assertSame('operator', $audit['actor']);
        self::assertSame('support ticket', $audit['reason']);
        self::assertSame('SUCCEEDED', $audit['target_status']);
        self::assertSame('unknown', $audit['outcome']);
        self::assertSame($originalRequestId, $operation->request_id);
        self::assertNull($operation->lock_key);
        self::assertSame('released', $operation->status);
        self::assertStringNotContainsString('support ticket', $operation->getRawOriginal('operation_release'));
        self::assertArrayNotHasKey('operation_release', $operation->toArray());
        self::assertFalse(app(Recovery::class)->query('operation')->whereKey($operation->id)->exists());

        $replacement = app(Operations::class)->prepare($this->customer, 'new-command', 'intent.create', []);
        $reads = count($http->requests);
        app(OperationReleases::class)->release($operation, 'other-operator', 'duplicate release');
        self::assertCount($reads, $http->requests);
        self::assertSame($audit, $operation->fresh()->getAttribute('operation_release'));
        self::assertNotNull($replacement->fresh()->lock_key);

        $observed = [];
        Event::listen(PaymentObserved::class, function (PaymentObserved $event) use (&$observed, $operation): void {
            if ($event->resourceId === $operation->id) {
                $observed[] = $event->payload['status'] ?? null;
            }
        });
        $receipt = $this->postDelivery($this->body('late-released-confirm'));
        $this->work('payment-receipts');
        $this->work('payment-events');
        self::assertSame('processed', $receipt->fresh()->status);
        self::assertSame('released', $operation->fresh()->status);
        self::assertSame(['RELEASED_UNRESOLVED_OPERATION'], $observed);
        $migrator = app('migrator');
        $files = $migrator->getMigrationFiles($migrator->paths());
        $migration = require $files['2026_12_02_000002_add_payment_operation_release_audit'];
        try {
            $migration->down();
            self::fail('Rolling back the migration erased the operator release audit.');
        } catch (ConflictException) {
            self::assertTrue(Schema::hasColumn('airwallex_payment_operations', 'operation_release'));
        }
        self::assertSame($audit, $operation->fresh()->getAttribute('operation_release'));
        foreach (array_slice($http->requests, 1) as $request) {
            self::assertSame('GET', $request->getMethod());
        }
    }

    public function test_conflicting_duplicate_invalidates_active_receipt_before_projection_commit_and_keeps_body_private(): void
    {
        $original = $this->body('conflict', ['private' => 'SYNTHETIC-PRIVATE-PROFILE']);
        $receipt = $this->postDelivery($original);
        $conflict = $this->body('conflict', ['private' => 'different']);
        $this->state = [...$this->state, 'status' => 'SUCCEEDED', 'captured_amount' => '10.00', 'updated_at' => '2026-11-11T09:00:02Z'];
        $this->transport(function () use ($conflict): ResponseInterface {
            $timestamp = (string) now()->getTimestampMs();
            app(Receipts::class)->accept($conflict, $timestamp, hash_hmac('sha256', $timestamp.$conflict, 'synthetic-payment-secret'));

            return FakeHttpClient::json($this->state);
        });
        $this->work('payment-receipts');
        self::assertSame('quarantined', $receipt->fresh()->status);
        self::assertSame('event_digest_conflict', $receipt->fresh()->last_error);
        self::assertSame('REQUIRES_PAYMENT_METHOD', $this->intent->fresh()->status);
        self::assertStringNotContainsString('PRIVATE-PROFILE', $receipt->fresh()->toJson());
        self::assertStringNotContainsString('PRIVATE-PROFILE', DB::table('airwallex_payment_receipts')->value('body'));
        self::assertSame(1, Artisan::call('airwallex:payments-recover', ['--family' => 'receipt', '--id' => $receipt->id, '--replay' => true]));
    }

    public function test_enqueue_outage_and_foreign_account_job_preserve_committed_receipts_for_recovery(): void
    {
        Schema::rename('jobs', 'offline_jobs');
        try {
            $receipt = $this->postDelivery($this->body('outage'));
        } finally {
            Schema::rename('offline_jobs', 'jobs');
        }
        self::assertSame('pending', $receipt->status);
        self::assertSame('dispatch_failed', $receipt->last_error);
        $http = $this->transport();
        app(Dispatcher::class)->dispatch((new ProcessReceipt($receipt->id, 'sandbox', 'foreign'))->onConnection('payment-proof')->onQueue('payment-receipts'));
        $this->work('payment-receipts');
        self::assertSame('pending', $receipt->fresh()->status);
        self::assertSame([], $http->requests);
        self::assertSame(1, DB::table('failed_jobs')->count());
        self::assertSame(0, Artisan::call('airwallex:payments-recover', ['--family' => 'receipt']));
        $this->work('payment-receipts');
        self::assertSame('processed', $receipt->fresh()->status);
        $this->app->forgetScopedInstances();
        $this->work('payment-events');
    }

    public function test_listener_failure_retries_same_observation_identity_and_expired_receipt_lease_recovers(): void
    {
        $this->transport();
        $receipt = $this->postDelivery($this->body('listener'));
        $receipt->update(['status' => 'processing', 'lease_token' => 'dead-worker', 'lease_until' => now()->subSecond()]);
        $delivered = [];
        Event::listen(PaymentObserved::class, function (PaymentObserved $event) use (&$delivered): void {
            if ($event->resourceType === 'airwallex_payment_intents') {
                $delivered[] = $event->id;
                if (count($delivered) === 1) {
                    throw new RuntimeException('Synthetic listener interruption');
                }
            }
        });
        $this->work('payment-receipts');
        self::assertSame('processed', $receipt->fresh()->status);
        $this->work('payment-events');
        self::assertCount(1, $delivered);
        self::assertNull(Observation::findOrFail($delivered[0])->getAttribute('dispatched_at'));
        self::assertSame(0, Artisan::call('airwallex:payments-recover', ['--family' => 'event']));
        self::assertSame([$delivered[0], $delivered[0]], $delivered);
        self::assertNotNull(Observation::findOrFail($delivered[0])->getAttribute('dispatched_at'));
    }

    #[DataProvider('methodNotificationTargets')]
    public function test_known_method_notification_clears_default_and_recovers_an_attempted_disable(bool $attempted): void
    {
        MethodObservation::create([...app(Context::class)->attributes(), 'customer_id' => $this->customer->id, 'remote_id' => 'mtd-one', 'status' => 'CREATED', 'method_type' => 'card', 'provider_updated_at' => '2026-11-11T08:00:00Z']);
        $instrument = Instrument::create([...app(Context::class)->attributes(), 'customer_id' => $this->customer->id, 'remote_id' => 'cst-one', 'method_id' => 'mtd-one', 'status' => 'VERIFIED', 'method_status' => 'CREATED', 'method_type' => 'card', 'snapshot' => []]);
        DB::table('airwallex_payment_instrument_defaults')->insert(['customer_id' => $this->customer->id, 'instrument_id' => $instrument->id]);
        $operation = null;
        if ($attempted) {
            $operation = app(Operations::class)->prepare($this->customer, 'disable-method', Instruments::DISABLE_METHOD, [], 'mtd-one');
            $operation->update(['status' => 'ambiguous']);
        }
        $card = ['fingerprint' => 'synthetic-fingerprint', 'issuer_country_code' => 'AU', 'card_type' => 'CREDIT'];
        $http = $this->transport(fn () => FakeHttpClient::json(['id' => 'mtd-one', 'status' => 'DISABLED', 'type' => 'card', 'updated_at' => '2026-11-11T09:00:01Z', 'card' => $card]));
        $receipt = $this->postDelivery($this->body('method-disabled', ['name' => 'payment_method.disabled', 'data' => ['object' => ['id' => 'mtd-one']]]));
        $this->work('payment-receipts');
        self::assertSame('processed', $receipt->fresh()->status);
        self::assertSame('VERIFIED', $instrument->fresh()->status);
        self::assertSame('DISABLED', $instrument->fresh()->method_status);
        self::assertSame(['brand' => null, 'last4' => null, 'expiry_month' => null, 'expiry_year' => null, ...$card], $instrument->fresh()->card());
        self::assertNull(DB::table('airwallex_payment_instrument_defaults')->value('instrument_id'));
        self::assertSame('/api/v1/pa/payment_methods/mtd-one', $http->requests[1]->getUri()->getPath());
        self::assertCount(2, $http->requests);
        if ($operation !== null) {
            self::assertSame('succeeded', $operation->fresh()->status);
            self::assertSame('mtd-one', $operation->fresh()->remote_id);
            self::assertNull($operation->fresh()->lock_key);
        }
    }

    public static function methodNotificationTargets(): array
    {
        return ['known Method' => [false], 'attempted disable' => [true]];
    }

    public function test_unknown_creation_requires_an_attempted_record_and_canonical_original_request_without_write_replay(): void
    {
        $operation = Operation::create([...app(Context::class)->attributes(), 'customer_id' => $this->customer->id, 'kind' => 'intent.create', 'action_key' => 'uncertain',
            'request_id' => 'a318321b-350c-4ac7-ae98-04d202638b32', 'intent_hash' => hash('sha256', 'uncertain'), 'intent' => ['amount' => '10.00'], 'status' => 'ambiguous', 'lock_key' => 'customer/'.$this->customer->id]);
        $intent = Intent::create([...app(Context::class)->attributes(), 'customer_id' => $this->customer->id, 'operation_id' => $operation->id, 'merchant_order_id' => 'order-new', 'amount' => '10.00', 'currency' => 'USD']);
        $this->state = [...$this->state, 'id' => 'int-new', 'merchant_order_id' => 'order-new', 'request_id' => $operation->request_id];
        $http = $this->transport();
        $receipt = $this->postDelivery($this->body('unknown-recovery', ['data' => ['object' => ['id' => 'int-new', 'request_id' => $operation->request_id]]]));
        $this->work('payment-receipts');
        self::assertSame('processed', $receipt->fresh()->status);
        self::assertSame('recorded_creation_recovered', $receipt->fresh()->last_error);
        self::assertSame('int-new', $intent->fresh()->remote_id);
        self::assertSame('succeeded', $operation->fresh()->status);
        self::assertNull($operation->fresh()->getAttribute('lock_key'));
        self::assertSame(['POST', 'GET'], array_map(fn ($request) => $request->getMethod(), $http->requests));
        $prepared = app(Operations::class)->prepare($this->customer, 'unattempted', 'intent.create', [
            'amount' => '10.00', 'currency' => 'USD', 'merchant_order_id' => 'order-unattempted', 'customer_id' => 'cus-one',
        ]);
        $unattempted = Intent::create([...app(Context::class)->attributes(), 'customer_id' => $this->customer->id,
            'operation_id' => $prepared->id, 'merchant_order_id' => 'order-unattempted', 'amount' => '10.00', 'currency' => 'USD']);
        $unknown = $this->postDelivery($this->body('unknown-prepared', ['data' => ['object' => ['id' => 'int-forged', 'request_id' => $prepared->request_id]]]));
        $this->work('payment-receipts');
        self::assertSame('ignored', $unknown->fresh()->status);
        self::assertSame(1, Artisan::call('airwallex:payments-recover', ['--family' => 'operation', '--id' => $prepared->id]));
        self::assertSame(0, Artisan::call('airwallex:payments-recover', ['--family' => 'prepared']));
        self::assertSame('prepared', $prepared->fresh()->status);
        config(['airwallex.payments.prepared_timeout_seconds' => 60]);
        Operation::query()->whereKey($prepared->id)->update(['created_at' => now()->subMinutes(2)]);
        $claimed = Operation::create([...app(Context::class)->attributes(), 'customer_id' => $this->customer->id, 'kind' => 'intent.cancel', 'action_key' => 'claimed',
            'request_id' => '53c30de4-b72f-4fa9-8501-c8c1d9fa6797', 'intent_hash' => hash('sha256', 'claimed'), 'intent' => [], 'status' => 'in_flight',
            'created_at' => now()->subMinutes(2)]);
        self::assertSame(0, Artisan::call('airwallex:payments-recover', ['--family' => 'prepared']));
        self::assertSame('failed', $prepared->refresh()->status);
        self::assertSame('precondition_failed', $prepared->getAttribute('error_code'));
        self::assertNull($prepared->getAttribute('lock_key'));
        self::assertNull($unattempted->fresh()->order_reservation);
        self::assertSame('in_flight', $claimed->fresh()->status);
        try {
            app(Intents::class)->create($this->customer, 'unattempted', 'order-unattempted', '10.00', 'USD');
            self::fail('An expired command became dispatchable again.');
        } catch (ConflictException $error) {
            self::assertSame($prepared->id, $error->operationId);
        }
        self::assertCount(2, $http->requests);
    }

    #[DataProvider('creationReadRaces')]
    public function test_created_receipt_can_prove_the_creation_during_its_initial_canonical_read(bool $advancedRequestId): void
    {
        $receipt = null;
        $interleaved = false;
        $http = $this->transport(function (RequestInterface $request) use (&$receipt, &$interleaved, $advancedRequestId) {
            if ($request->getMethod() === 'POST') {
                $operation = Operation::where('action_key', 'create-race')->firstOrFail();
                $this->state = [...$this->state, 'id' => 'int-new', 'merchant_order_id' => 'order-new', 'request_id' => $operation->request_id];

                return FakeHttpClient::json($this->state);
            }
            if (! $interleaved) {
                $interleaved = true;
                $receipt = $this->postDelivery($this->body('concurrent-create', ['name' => 'payment_intent.created',
                    'data' => ['object' => ['id' => 'int-new', 'request_id' => $this->state['request_id']]]]));
                app(Receipts::class)->process($receipt->id);
                if ($advancedRequestId) {
                    $this->state['request_id'] = 'another-provider-action';
                }
            }

            return FakeHttpClient::json($this->state);
        });

        $intent = app(Intents::class)->create($this->customer, 'create-race', 'order-new', '10', 'USD');

        self::assertSame('recorded_creation_recovered', $receipt?->fresh()->last_error);
        self::assertSame('int-new', $intent->remote_id);
        self::assertSame('succeeded', Operation::findOrFail($intent->operation_id)->status);
        self::assertSame(1, Observation::where('resource_id', $intent->id)->count());
        self::assertSame(['POST', 'POST', 'GET', 'GET'], array_map(fn ($request) => $request->getMethod(), $http->requests));
    }

    public static function creationReadRaces(): array
    {
        return ['revision advanced' => [false], 'provider request ID advanced' => [true]];
    }

    public function test_refund_received_is_pending_and_accepted_settled_observations_keep_one_financial_identity(): void
    {
        $this->state = [...$this->state, 'status' => 'SUCCEEDED', 'captured_amount' => '10.00', 'updated_at' => '2026-11-11T09:00:01Z'];
        $operation = Operation::create([...app(Context::class)->attributes(), 'customer_id' => $this->customer->id, 'kind' => 'refund.create', 'action_key' => 'refund-command', 'remote_id' => 'rfd-one',
            'request_id' => '2f3b38b6-c279-44ed-bce7-9250caf9b44f', 'intent_hash' => hash('sha256', 'refund'), 'intent' => ['amount' => '5.00', 'payment_intent_id' => 'int-one'], 'status' => 'ambiguous', 'lock_key' => 'customer/'.$this->customer->id]);
        $refund = Refund::create([...app(Context::class)->attributes(), 'customer_id' => $this->customer->id, 'intent_id' => $this->intent->id, 'operation_id' => $operation->id, 'remote_id' => 'rfd-one', 'amount' => '5.00', 'currency' => 'USD']);
        $state = ['id' => 'rfd-one', 'payment_intent_id' => 'int-one', 'amount' => '5.00', 'currency' => 'USD', 'request_id' => $operation->request_id, 'status' => 'RECEIVED', 'updated_at' => '2026-11-11T09:00:02Z'];
        $http = $this->transport(fn (RequestInterface $request) => FakeHttpClient::json(str_contains($request->getUri()->getPath(), '/refunds/') ? $state : $this->state));
        $first = $this->postDelivery($this->body('refund-received', ['name' => 'refund.settled', 'data' => ['object' => ['id' => 'rfd-one']]]));
        $this->work('payment-receipts');
        self::assertSame('processed', $first->fresh()->status);
        self::assertSame('RECEIVED', $refund->fresh()->status);
        self::assertFalse($refund->fresh()->completed());
        self::assertSame('succeeded', $operation->fresh()->status); // Known request accepted, refund outcome remains pending.
        foreach (['ACCEPTED', 'SETTLED'] as $index => $status) {
            $state = [...$state, 'status' => $status, 'updated_at' => '2026-11-11T09:00:0'.($index + 3).'Z'];
            $this->transport(fn (RequestInterface $request) => FakeHttpClient::json(str_contains($request->getUri()->getPath(), '/refunds/') ? $state : $this->state));
            $receipt = $this->postDelivery($this->body('refund-'.$status, ['name' => 'refund.received', 'data' => ['object' => ['id' => 'rfd-one']]]));
            $this->work('payment-receipts');
            self::assertSame('processed', $receipt->fresh()->status);
            self::assertTrue($refund->fresh()->completed());
        }
        $rows = Observation::where('resource_type', 'airwallex_payment_refunds')->get();
        self::assertCount(3, $rows);
        self::assertSame(['refund/rfd-one'], $rows->map(fn ($row) => $row->getAttribute('payload')['financial_identity'])->unique()->values()->all());
        foreach (array_slice($http->requests, 1) as $request) {
            self::assertSame('GET', $request->getMethod());
        }
    }

    public function test_terminal_body_retention_preserves_deduplication_and_blocks_purged_replay(): void
    {
        $this->transport();
        $receipt = $this->postDelivery($this->body('old-terminal'));
        $this->work('payment-receipts');
        Receipt::whereKey($receipt->id)->update(['updated_at' => now()->subDays(8)]);
        $pending = $this->postDelivery($this->body('pending-retained'));
        Receipt::whereKey($pending->id)->update(['updated_at' => now()->subDays(8)]);
        self::assertSame(0, Artisan::call('airwallex:payments-recover', ['--family' => 'prune', '--limit' => '1']));
        self::assertNull($receipt->fresh()->body);
        self::assertNotNull($pending->fresh()->body);
        self::assertSame($receipt->digest, $receipt->fresh()->digest);
        self::assertSame(1, Artisan::call('airwallex:payments-recover', ['--family' => 'receipt', '--id' => $receipt->id, '--replay' => true]));
    }

    #[DataProvider('attemptOutcomes')]
    public function test_sweep_recovers_an_outcome_and_delivers_it_once_across_receipts(
        string $finalIntent,
        string $eventName,
        bool $newerIntent = false,
    ): void {
        $http = $this->transport();
        $attemptTime = $newerIntent ? '2026-11-11T08:00:01Z' : $this->state['updated_at'];
        $this->state['latest_payment_attempt'] = ['id' => 'attempt', 'status' => 'RECEIVED', 'updated_at' => $attemptTime];
        app(Intents::class)->reconcile($this->customer, $this->intent);
        $this->state['updated_at'] = $attemptTime;
        $this->state['latest_payment_attempt']['status'] = 'FAILED';
        $expected = [['REQUIRES_PAYMENT_METHOD', 'RECEIVED'], ['REQUIRES_PAYMENT_METHOD', 'FAILED']];
        if ($finalIntent === 'CANCELLED') {
            app(Intents::class)->reconcile($this->customer, $this->intent);
            $expected[] = ['CANCELLED', 'FAILED'];
        }
        $this->state['status'] = $finalIntent;
        $first = $this->postDelivery($this->body('outcome', ['name' => $eventName]));
        $second = $this->postDelivery($this->body('update', ['name' => 'payment_intent.updated']));
        $observed = [];
        Event::listen(PaymentObserved::class, function (PaymentObserved $event) use (&$observed, $finalIntent): void {
            if ($event->resourceType === 'airwallex_payment_intents') {
                self::assertSame($finalIntent, app(Intents::class)->reconcile($this->customer, $this->intent)->status);
                $observed[] = [$event->payload['status'], $event->payload['payment_attempt_status']];
            }
        });

        self::assertSame(0, Artisan::call('airwallex:payments-recover', ['--sweep' => true]), Artisan::output());
        self::assertSame('FAILED', $this->intent->fresh()->snapshot['latest_payment_attempt']['status']);
        self::assertSame($finalIntent, $this->intent->fresh()->status);
        $this->work('payment-receipts');
        $this->work('payment-events');
        self::assertSame('processed', $first->fresh()->status);
        self::assertSame('processed', $second->fresh()->status);
        self::assertEqualsCanonicalizing($expected, $observed);
        foreach (array_slice($http->requests, 1) as $request) {
            self::assertSame('GET', $request->getMethod());
        }
    }

    public static function attemptOutcomes(): array
    {
        return [
            'refusal' => ['REQUIRES_PAYMENT_METHOD', 'payment_intent.payment_failed'],
            'refusal under newer Intent' => ['REQUIRES_PAYMENT_METHOD', 'payment_intent.payment_failed', true],
            'cancellation after refusal' => ['CANCELLED', 'payment_intent.cancelled'],
        ];
    }

    public function test_optional_fair_sweeps_advance_each_account_family_or_report_missing_foundation(): void
    {
        if (! class_exists('Jojeringnax\\AirwallexLaravel\\Services\\SweepManager')) {
            self::assertSame(1, Artisan::call('airwallex:payments-recover', ['--family' => 'receipt', '--sweep' => true]));

            return;
        }
        Schema::rename('jobs', 'offline_jobs');
        try {
            foreach (range(1, 5) as $index) {
                $this->postDelivery($this->body('sweep-'.$index));
            }
        } finally {
            Schema::rename('offline_jobs', 'jobs');
        }
        foreach (range(1, 3) as $run) {
            self::assertSame(0, Artisan::call('airwallex:payments-recover', ['--family' => 'receipt', '--sweep' => true, '--limit' => '2']));
        }
        self::assertSame(5, DB::table('jobs')->where('queue', 'payment-receipts')->count());
        $progress = DB::table('airwallex_sweeps')->where('owner_type', 'payments')->where('owner_id', 'account-payments')->where('family', 'payments_receipt')->first();
        self::assertNotNull($progress->last_completed_at);
        self::assertSame(5, $progress->attempted);
    }

    public function test_two_real_receivers_converge_on_one_account_scoped_receipt(): void
    {
        $body = $this->body('receiver-race');
        $fixture = $this->directory.'/body.json';
        file_put_contents($fixture, $body);
        $timestamp = (string) (int) floor(microtime(true) * 1000);
        $processes = [];
        try {
            foreach ([1, 2] as $index) {
                $process = new Process([PHP_BINARY, '-d', 'display_errors=stderr', __DIR__.'/Fixtures/payments-receipt-worker.php', $this->directory.'/db.sqlite', $this->directory.'/go', $fixture, $timestamp], dirname(__DIR__));
                $process->setTimeout(15);
                $process->start();
                $processes[] = $process;
            }
            $deadline = microtime(true) + 5;
            do {
                $ready = count(array_filter($processes, fn (Process $process) => str_contains($process->getOutput(), 'READY')));
                if ($ready === 2) {
                    break;
                }
                usleep(1000);
            } while (microtime(true) < $deadline);
            self::assertSame(2, $ready);
            touch($this->directory.'/go');
            $ids = [];
            foreach ($processes as $process) {
                $process->wait();
                self::assertTrue($process->isSuccessful(), $process->getOutput().$process->getErrorOutput());
                $result = json_decode(trim(str_replace("READY\n", '', $process->getOutput())), true, flags: JSON_THROW_ON_ERROR);
                if ($result['outcome'] === 'accepted') {
                    $ids[] = $result['id'];
                }
            }
            self::assertNotEmpty($ids);
            self::assertCount(1, array_unique($ids));
            self::assertSame(1, Receipt::count());
            self::assertSame('account-payments', Receipt::first()->getAttribute('account_id'));
            // A fresh retry after concurrent storage pressure reuses the original row.
            $retried = $this->postDelivery($body);
            self::assertSame($ids[0], $retried->id);
        } finally {
            foreach ($processes as $process) {
                $process->stop();
            }
        }
    }
}
