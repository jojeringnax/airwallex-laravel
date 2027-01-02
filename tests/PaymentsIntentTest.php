<?php

declare(strict_types=1);

namespace Jojeringnax\AirwallexLaravel\Tests;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Jojeringnax\AirwallexLaravel\Events\PaymentObserved;
use Jojeringnax\AirwallexLaravel\Exception\AmbiguousOperationException;
use Jojeringnax\AirwallexLaravel\Exception\ConcurrentObservationException;
use Jojeringnax\AirwallexLaravel\Exception\ConflictException;
use Jojeringnax\AirwallexLaravel\Exception\EvidenceException;
use Jojeringnax\AirwallexLaravel\Exception\OpenTransactionException;
use Jojeringnax\AirwallexLaravel\Exception\OwnershipException;
use Jojeringnax\AirwallexLaravel\Exception\RejectedOperationException;
use Jojeringnax\AirwallexLaravel\Payments;
use Jojeringnax\AirwallexLaravel\Payments\Amount;
use Jojeringnax\AirwallexLaravel\Payments\Context;
use Jojeringnax\AirwallexLaravel\Payments\Instruments;
use Jojeringnax\AirwallexLaravel\Payments\Models\Customer;
use Jojeringnax\AirwallexLaravel\Payments\Models\Instrument;
use Jojeringnax\AirwallexLaravel\Payments\Models\Intent;
use Jojeringnax\AirwallexLaravel\Payments\Models\MethodObservation;
use Jojeringnax\AirwallexLaravel\Payments\Models\Observation;
use Jojeringnax\AirwallexLaravel\Payments\Models\Operation;
use Jojeringnax\AirwallexLaravel\Payments\Operations;
use Jojeringnax\AirwallexLaravel\Services\CommitGuard;
use Jojeringnax\AirwallexLaravel\Services\CreationRetries;
use Jojeringnax\AirwallexLaravel\Tests\Support\FakeHttpClient;
use Jojeringnax\AirwallexLaravel\Tests\Support\TestDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

class PaymentsIntentTest extends TestCase
{
    private Payments $payments;

    private Customer $customer;

    private array $state = [];

    private array $consentOverrides = [];

    private array $attempts = [];

    private array $requests = [];

    private array $intentListPages = [];

    private ?Closure $afterWrite = null;

    private ?Closure $writeAcknowledgement = null;

    private ?array $writeError = null;

    private ?Closure $beforeRead = null;

    private int $version = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['airwallex.payments.account_id' => 'account-payments', 'airwallex.payments.client_id' => 'payments-client', 'airwallex.payments.api_key' => 'payments-key']);
        $this->migratePackageFixture();
        Schema::create('intent_owners', fn (Blueprint $table) => $table->string('id')->primary());
        $owner = IntentOwner::create(['id' => 'owner']);
        $this->payments = Payments::for($owner);
        $this->customer = Customer::create([...app(Context::class)->attributes(), 'billable_type' => $owner->getMorphClass(), 'billable_id' => $owner->id, 'merchant_customer_id' => 'merchant', 'remote_id' => 'customer-payments']);
        $reply = function (RequestInterface $request): ResponseInterface {
            $this->requests[] = $request;
            $path = $request->getUri()->getPath();
            if (str_ends_with($path, '/authentication/login')) {
                return FakeHttpClient::login();
            }
            if (str_ends_with($path, '/pa/customers/customer-payments')) {
                return FakeHttpClient::json(['id' => 'customer-payments', 'merchant_customer_id' => 'merchant', 'account_id' => 'account-payments']);
            }
            if (str_contains($path, '/payment_methods/')) {
                return FakeHttpClient::json(['id' => 'method-owned', 'customer_id' => 'customer-payments', 'status' => 'CREATED', 'type' => 'card', 'updated_at' => '2026-11-11T12:00:00Z']);
            }
            if (str_contains($path, '/payment_consents/')) {
                return FakeHttpClient::json(['id' => 'consent-owned', 'customer_id' => 'customer-payments', 'status' => 'VERIFIED', 'next_triggered_by' => 'merchant', 'merchant_trigger_reason' => 'unscheduled', 'payment_method' => ['id' => 'method-owned', 'type' => 'card'], 'updated_at' => '2026-11-11T12:00:00Z', ...$this->consentOverrides]);
            }
            if ($request->getMethod() === 'GET' && $this->beforeRead !== null) {
                ($this->beforeRead)($request);
            }
            if ($request->getMethod() === 'GET' && str_ends_with($path, '/pa/payment_intents')) {
                parse_str($request->getUri()->getQuery(), $query);
                self::assertArrayHasKey($query['page_num'], $this->intentListPages);

                return FakeHttpClient::json($this->intentListPages[$query['page_num']]);
            }
            if (str_contains($path, '/payment_attempts/')) {
                return FakeHttpClient::json($this->attempts[basename($path)]);
            }
            if ($request->getMethod() === 'POST') {
                $operation = Operation::where('status', 'in_flight')->firstOrFail();
                if ($operation->kind === 'intent.create') {
                    $this->state = ['id' => 'intent-owned', ...$operation->intent, 'status' => 'REQUIRES_PAYMENT_METHOD', 'captured_amount' => '0.00', 'updated_at' => '2026-11-11T12:00:00.123456789Z'];
                }
                $this->state['request_id'] = $operation->request_id;
                if ($this->afterWrite !== null) {
                    ($this->afterWrite)($operation, $this->state);
                }
                $this->advance([]);
                if ($this->writeError !== null) {
                    [$httpStatus, $code] = $this->writeError;

                    return FakeHttpClient::json(['code' => $code], $httpStatus);
                }
            }

            $response = $request->getMethod() === 'POST' && $this->writeAcknowledgement !== null
                ? ($this->writeAcknowledgement)($this->state) : $this->state;

            return FakeHttpClient::json([...$response, 'client_secret' => 'private-bootstrap-secret']);
        };
        $this->app->instance(ClientInterface::class, new class($reply) implements ClientInterface
        {
            public function __construct(private Closure $reply) {}

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                return ($this->reply)($request);
            }
        });
    }

    public function test_migration_report_pair_is_adopted_once_and_used_for_an_explicit_merchant_charge(): void
    {
        $unmapped = IntentOwner::create(['id' => 'migration-owner']);
        $this->customer->delete();
        $payments = Payments::for($unmapped);
        $customer = $payments->linkCustomer('customer-payments');
        $instruments = app(Instruments::class);
        $imported = $instruments->adoptVerifiedCard($customer, 'consent-owned', 'method-owned');

        self::assertSame($customer->id, $imported->customer_id);
        self::assertSame('merchant', $imported->next_triggered_by);
        self::assertSame('unscheduled', $imported->merchant_trigger_reason);
        self::assertSame($imported->id, $instruments->adoptVerifiedCard($customer, 'consent-owned', 'method-owned')->id);
        self::assertSame(1, Instrument::count());
        self::assertSame(1, Observation::count());
        self::assertNull($instruments->default($customer));
        self::assertSame(0, $this->writes());

        $instruments->setDefault($customer, $imported);
        $reads = count($this->requests);
        try {
            $payments->linkCustomer('different-report-customer');
            self::fail('Conflicting report customer displaced an existing mapping.');
        } catch (OwnershipException) {
            self::assertCount($reads, $this->requests);
            self::assertSame($customer->id, $payments->customer()->id);
            self::assertSame('customer-payments', $payments->customer()->remote_id);
            self::assertSame($imported->id, DB::table('airwallex_payment_instrument_defaults')->value('instrument_id'));
        }

        $this->afterWrite = function (Operation $operation, array &$state): void {
            if ($operation->kind === 'intent.confirm') {
                self::assertSame('consent-owned', $operation->intent['body']['payment_consent_id']);
                $state['status'] = 'SUCCEEDED';
                $state['captured_amount'] = '1.25';
            }
        };
        $intent = $payments->createIntent('migration-create', 'migration-order', '1.25', 'EUR');
        $paid = $payments->confirmIntent($intent, 'migration-confirm', $imported->remote_id);

        self::assertSame($intent->id, $paid->id);
        self::assertTrue($paid->paid());
        self::assertSame('1.25', $paid->captured_amount);
        self::assertSame(2, $this->writes());
        self::assertSame($paid->id, $payments->confirmIntent($intent, 'migration-confirm', $imported->remote_id)->id);
        self::assertSame(2, $this->writes());
    }

    public function test_exact_conversion_and_creation_reserve_merchant_order_and_original_command(): void
    {
        self::assertSame('9007199254740993.01', Amount::fromMinor('900719925474099301', 'USD'));
        self::assertSame('1234', Amount::fromMinor('1234', 'JPY'));
        self::assertSame('1.234', Amount::fromMinor('1234', 'KWD'));
        DB::transaction(function (): void {
            try {
                $this->payments->createIntentMinor('create', 'order-one', '1234', 'EUR');
                self::fail('An open package database transaction must reject the mutation.');
            } catch (OpenTransactionException) {
                self::assertSame([], $this->requests);
                self::assertSame(0, Intent::count());
                self::assertSame(0, Operation::count());
            }
        });

        $intent = $this->payments->createIntentMinor('create', 'order-one', '1234', 'EUR');
        self::assertSame('12.34', $intent->amount);
        self::assertFalse($intent->paid());
        self::assertSame('succeeded', Operation::first()->status);
        self::assertStringContainsString('"amount":12.34', (string) $this->requests[1]->getBody());
        self::assertSame($intent->id, $this->payments->createIntentMinor('create', 'order-one', '1234', 'EUR')->id);
        self::assertSame(1, Observation::count());
        try {
            $this->payments->createIntent('new-key-same-order', 'order-one', '12.34', 'EUR');
            self::fail('Order must retain original intent identity.');
        } catch (ConflictException) {
            self::assertSame(1, Intent::count());
            self::assertSame(1, Operation::count());
        }
        $other = IntentOwner::create(['id' => 'other-owner']);
        Customer::create([...app(Context::class)->attributes(), 'billable_type' => $other->getMorphClass(), 'billable_id' => $other->id, 'merchant_customer_id' => 'other-merchant', 'remote_id' => 'other-customer']);
        $writes = $this->writes();
        try {
            Payments::for($other)->createIntent('other-owner-command', 'order-one', '12.34', 'EUR');
            self::fail('Merchant order identity is account-scoped across customers.');
        } catch (ConflictException) {
            self::assertSame($writes, $this->writes());
            self::assertSame(1, Intent::count());
        }
        $this->expectException(EvidenceException::class);
        $this->payments->createIntent('float', 'another-order', 12.34, 'EUR');
    }

    public function test_create_and_confirm_stay_durable_after_a_host_database_rollback(): void
    {
        config(['database.connections.host' => TestDatabase::connection(), 'airwallex.database.connection' => 'testing']);
        $host = DB::connection('host');
        if ($host->getDriverName() === 'sqlite') {
            $host->getSchemaBuilder()->create('intent_owners', fn (Blueprint $table) => $table->string('id')->primary());
        }
        DB::setDefaultConnection('host');
        $observed = [];
        Event::listen(PaymentObserved::class, function (PaymentObserved $event) use (&$observed, $host): void {
            $observed[] = [$event->payload['status'], $host->transactionLevel()];
        });
        $this->afterWrite = static function (Operation $operation, array &$state) use ($host): void {
            self::assertSame(1, $host->transactionLevel());
            self::assertSame(0, $operation->getConnection()->transactionLevel());
            if ($operation->kind === 'intent.confirm') {
                $state['status'] = 'SUCCEEDED';
                $state['captured_amount'] = '10.00';
            }
        };

        try {
            $host->beginTransaction();
            $host->table('intent_owners')->insert(['id' => 'checkout-draft']);
            $intent = $this->payments->createIntent('create', 'order-isolated', '10', 'USD');
            $created = Operation::where('action_key', 'create')->sole();
            $host->rollBack();

            self::assertFalse($host->table('intent_owners')->where('id', 'checkout-draft')->exists());
            self::assertSame('succeeded', $created->fresh()->status);
            self::assertSame($intent->id, $this->payments->createIntent('create', 'order-isolated', '10', 'USD')->id);
            self::assertSame(1, $this->writes());

            $host->beginTransaction();
            $host->table('intent_owners')->insert(['id' => 'checkout-draft']);
            $this->payments->confirmIntentWithMethod($intent, 'confirm', 'method-owned');
            $host->rollBack();

            self::assertFalse($host->table('intent_owners')->where('id', 'checkout-draft')->exists());
            $confirmed = Operation::where('action_key', 'confirm')->sole();
            self::assertSame('succeeded', $confirmed->status);
            self::assertSame('SUCCEEDED', $intent->fresh()->status);
            self::assertSame(0, Artisan::call('airwallex:payments-recover', ['--family' => 'operation', '--id' => $confirmed->id]));
            self::assertSame($intent->id, $this->payments->confirmIntentWithMethod($intent, 'confirm', 'method-owned')->id);
            self::assertSame(2, $this->writes());
            self::assertSame([['REQUIRES_PAYMENT_METHOD', 1], ['SUCCEEDED', 1]], $observed);
        } finally {
            $host->rollBack(0);
            DB::setDefaultConnection('testing');
        }
    }

    #[DataProvider('merchantOrderCharacters')]
    public function test_merchant_order_id_length_is_checked_before_reserving_an_intent(string $character): void
    {
        $order = str_repeat($character, 64);
        try {
            $this->payments->createIntentMinor('invalid-order-id', $order.$character, '100', 'EUR');
            self::fail('An oversized merchant order ID was accepted.');
        } catch (ConflictException) {
            self::assertSame([], $this->requests);
            self::assertSame(0, Operation::count());
            self::assertSame(0, Intent::count());
        }

        $intent = $this->payments->createIntentMinor('valid-order-id', $order, '100', 'EUR');

        self::assertSame($order, $intent->merchant_order_id);
        self::assertSame($order, $intent->order_reservation);
        self::assertSame(1, Operation::count());
        self::assertSame(1, Intent::count());
        self::assertSame(1, $this->writes());
    }

    public static function merchantOrderCharacters(): array
    {
        return ['ASCII' => ['x'], 'UTF-8' => ['🚀']];
    }

    public function test_sle_uses_provider_zero_precision_and_retains_original_command(): void
    {
        self::assertSame('100', Amount::fromMinor('100', 'SLE'));
        self::assertSame('100', Amount::units('100.00', 'SLE'));
        $intent = $this->payments->createIntentMinor('sle', 'sle-order', '100', 'SLE');
        self::assertSame('100', $intent->amount);
        self::assertSame('SLE', $intent->currency);
        self::assertStringContainsString('"amount":100,', (string) $this->requests[1]->getBody());
        $operation = Operation::firstOrFail();
        $requestId = $operation->request_id;
        $writes = $this->writes();

        self::assertSame($intent->id, $this->payments->createIntent('sle', 'sle-order', '100.00', 'SLE')->id);
        self::assertSame($writes, $this->writes());
        self::assertSame($requestId, $operation->fresh()->request_id);
        self::assertSame('100', $operation->fresh()->intent['amount']);
        self::assertSame(1, Operation::count());
        self::assertSame(1, Intent::count());
    }

    public function test_excess_or_unknown_currency_precision_refuses_before_any_http_or_command(): void
    {
        foreach ([['1.01', 'SLE'], ['1.001', 'USD'], ['1', 'ZZZ']] as [$amount, $currency]) {
            try {
                $this->payments->createIntent('invalid-amount', 'invalid-order', $amount, $currency);
                self::fail('Unsupported currency precision reached a financial command.');
            } catch (EvidenceException) {
                self::assertSame([], $this->requests);
                self::assertSame(0, Operation::count());
                self::assertSame(0, Intent::count());
            }
        }
    }

    public function test_browser_bootstrap_and_callback_cannot_mark_payment_captured_or_leak_secret(): void
    {
        $intent = $this->payments->createIntent('create', 'order', '100', 'USD');
        $bootstrap = $this->payments->intentBootstrap($intent);
        self::assertSame('private-bootstrap-secret', $bootstrap->expose()['client_secret']);
        self::assertStringNotContainsString('private-bootstrap-secret', json_encode($bootstrap));
        self::assertStringNotContainsString('private-bootstrap-secret', var_export($intent->toArray(), true));
        self::assertStringNotContainsString('private-bootstrap-secret', $intent->getRawOriginal('snapshot'));
        $this->advance(['status' => 'REQUIRES_CAPTURE']);
        self::assertFalse($this->payments->reconcileIntent($intent)->paid());
        $this->advance(['status' => 'PENDING_REVIEW']);
        self::assertFalse($this->payments->reconcileIntent($intent)->paid());
        $this->advance(['status' => 'SUCCEEDED']);
        unset($this->state['captured_amount']);
        self::assertFalse($this->payments->reconcileIntent($intent)->paid());
        $this->advance(['captured_amount' => '40.00']);
        $partial = $this->payments->reconcileIntent($intent);
        self::assertTrue($partial->paid());
        self::assertSame('40.00', $partial->captured_amount);
        self::assertSame('100.00', $partial->amount); // Application still decides payable completion.
    }

    public function test_a_paid_intent_only_adopts_the_card_that_it_saved(): void
    {
        $intent = $this->payments->createIntent('initial-create', 'order-with-card', '100', 'USD');
        $this->advance(['status' => 'SUCCEEDED', 'captured_amount' => '100.00']);
        self::assertNull($this->payments->completePaymentCardSetup($intent));
        self::assertSame(0, Instrument::count());
        self::assertSame(0, MethodObservation::count());

        $this->advance(['payment_consent_id' => 'consent-owned']);
        foreach ([
            ['initial_payment_intent_id' => 'other-intent'],
            ['initial_payment_intent_id' => $intent->remote_id, 'customer_id' => 'foreign-customer'],
        ] as $override) {
            $this->consentOverrides = $override;
            try {
                $this->payments->completePaymentCardSetup($intent);
                self::fail('A Consent for a different payment or customer was adopted.');
            } catch (OwnershipException) {
                self::assertSame(0, Instrument::count());
                self::assertSame(0, MethodObservation::count());
            }
        }

        $this->consentOverrides = ['initial_payment_intent_id' => $intent->remote_id];
        $card = $this->payments->completePaymentCardSetup($intent);
        self::assertSame('consent-owned', $card?->remote_id);
        self::assertSame('method-owned', $card->method_id);
        self::assertSame('merchant', $card->next_triggered_by);
        self::assertSame('unscheduled', $card->merchant_trigger_reason);
        self::assertSame($intent->remote_id, $card->snapshot['consent']['initial_payment_intent_id']);
        self::assertSame($card->id, $this->payments->completePaymentCardSetup($intent)->id);
        self::assertSame(1, Instrument::count());
        self::assertSame(1, $this->writes());

        $this->afterWrite = static function (Operation $operation, array &$state): void {
            if ($operation->kind === 'intent.create') {
                $state['id'] = 'subsequent-intent';
            } elseif ($operation->kind === 'intent.confirm') {
                self::assertSame('consent-owned', $operation->intent['body']['payment_consent_id']);
                $state['status'] = 'SUCCEEDED';
                $state['captured_amount'] = '5.00';
            }
        };
        $next = $this->payments->createIntent('next-create', 'different-order', '5', 'USD');
        self::assertTrue($this->payments->confirmIntent($next, 'charge-once', $card->remote_id)->paid());
        self::assertSame(3, $this->writes());
    }

    #[DataProvider('captureAcknowledgements')]
    public function test_customer_present_confirmation_and_pending_capture_hold_original_financial_identity(bool $createEcho): void
    {
        $intent = $this->payments->createIntent('create', 'order', '100', 'USD');
        // A revoked Consent does not detach an otherwise usable Method from an explicit CIT action.
        Instrument::create([...app(Context::class)->attributes(), 'customer_id' => $this->customer->id,
            'remote_id' => 'revoked-consent', 'method_id' => 'method-owned', 'status' => 'VERIFIED', 'method_status' => 'CREATED', 'method_type' => 'card',
            'revoked_at' => now(), 'snapshot' => []]);
        $createRequest = $this->state['request_id'];
        $this->afterWrite = function (Operation $operation, array &$state) use ($createEcho, $createRequest): void {
            if ($operation->kind === 'intent.confirm') {
                $state['status'] = 'REQUIRES_CAPTURE';
            } elseif ($operation->kind === 'intent.capture') {
                $state['status'] = 'PENDING';
                if ($createEcho) {
                    $state['request_id'] = $createRequest;
                    $this->writeAcknowledgement = fn (array $state): array => [...$state, 'captured_amount' => '40.00', 'status' => 'SUCCEEDED'];
                }
            }
        };
        $terms = ['next_triggered_by' => 'merchant', 'merchant_trigger_reason' => 'unscheduled'];
        $intent = $this->payments->confirmIntentWithMethod($intent, 'confirm', 'method-owned', ['payment_consent' => $terms]);
        $confirm = array_values(array_filter($this->requests, fn (RequestInterface $request) => str_ends_with($request->getUri()->getPath(), '/confirm')));
        self::assertSame($terms, json_decode((string) $confirm[0]->getBody(), true, flags: JSON_THROW_ON_ERROR)['payment_consent']);
        self::assertFalse($intent->paid());
        try {
            $pending = $this->payments->captureIntent($intent, 'capture', '40');
            self::assertFalse($createEcho);
        } catch (AmbiguousOperationException) {
            self::assertTrue($createEcho);
            $pending = $intent->fresh();
        }
        $operation = Operation::where('action_key', 'capture')->firstOrFail();
        self::assertSame($createEcho ? 'ambiguous' : 'acknowledged', $operation->status);
        self::assertNotNull($operation->lock_key);
        self::assertFalse($pending->paid());
        $writes = $this->writes();
        try {
            $this->payments->captureIntent($pending, 'replacement-capture', '40');
            self::fail('Pending capture must hold its original reservation.');
        } catch (ConflictException) {
            self::assertSame($writes, $this->writes());
        }
        $this->advance(['status' => 'SUCCEEDED', 'captured_amount' => '40.00']);
        $complete = $this->payments->recoverIntent($operation->id);
        self::assertTrue($complete->paid());
        self::assertSame('succeeded', $operation->fresh()->status);
        self::assertNull($operation->fresh()->lock_key);
        self::assertSame($writes, $this->writes());
    }

    public static function captureAcknowledgements(): array
    {
        return ['action request' => [false], 'create request with same-target acknowledgement' => [true]];
    }

    #[DataProvider('lostResponseChoices')]
    public function test_timeout_retains_returned_or_operator_known_identity_without_mutation_replay(bool $retry): void
    {
        $operation = $this->loseCreationResponse();
        $writes = $this->writes();
        if ($retry) {
            try {
                $this->payments->createIntent('replacement', 'order', '10', 'USD');
                self::fail('A different key released an unknown Intent/order reservation.');
            } catch (ConflictException) {
                self::assertSame($writes, $this->writes());
                self::assertSame('ambiguous', $operation->fresh()->status);
                self::assertSame('order', Intent::sole()->order_reservation);
            }
            app(CreationRetries::class)->allowRetry($operation, 'consumer', 'explicit replacement');
            $replacement = $this->payments->createIntent('replacement', 'order', '10', 'USD');
            self::assertSame($writes + 1, $this->writes());
            self::assertSame('superseded', $operation->fresh()->status);
            $history = Intent::where('operation_id', $operation->id)->firstOrFail();
            self::assertNull($history->order_reservation);
            self::assertSame('order', $history->merchant_order_id);
            self::assertSame('order', $replacement->order_reservation);
            self::assertSame(2, Intent::count());

            return;
        }
        $result = $this->payments->recoverIntent($operation->id, 'intent-owned');
        self::assertSame('intent-owned', $result->remote_id);
        self::assertFalse($result->paid());
        self::assertSame($writes, $this->writes());
        self::assertSame('succeeded', $operation->fresh()->status);
    }

    public static function lostResponseChoices(): array
    {
        return [[false], [true]];
    }

    #[DataProvider('intentDiscoveryChoices')]
    public function test_unknown_creation_recovers_a_single_intent_after_complete_order_lookup(bool $preserveObjects, bool $throughCommand): void
    {
        config(['airwallex.preserve_response_objects' => $preserveObjects]);
        $operation = $this->loseCreationResponse();
        $reserved = Intent::sole();
        $this->intentListPages = [['items' => [['id' => 'intent-owned']], 'has_more' => false]];
        $this->advance([]);

        if ($throughCommand) {
            $this->artisan('airwallex:payments-recover', ['--family' => 'operation', '--id' => $operation->id])->assertSuccessful();
            $result = $reserved->refresh();
        } else {
            $result = $this->payments->recoverIntent($operation->id);
        }

        self::assertSame($reserved->id, $result->id);
        self::assertSame('intent-owned', $result->remote_id);
        self::assertSame('intent-owned', $operation->refresh()->remote_id);
        self::assertSame('succeeded', $operation->status);
        self::assertNull($operation->lock_key);
        self::assertSame(1, Observation::count());
        self::assertSame(1, $this->writes());
        self::assertSame('account-payments', $this->requests[0]->getHeaderLine('x-login-as'));
        $reads = $this->intentReads();
        self::assertCount(2, $reads);
        $retrieve = array_pop($reads);
        self::assertSame('/api/v1/pa/payment_intents/intent-owned', $retrieve->getUri()->getPath());
        foreach ($reads as $number => $read) {
            self::assertSame('/api/v1/pa/payment_intents', $read->getUri()->getPath());
            self::assertSame('2026-08-21', $read->getHeaderLine('x-api-version'));
            self::assertFalse($read->hasHeader('x-on-behalf-of'));
            parse_str($read->getUri()->getQuery(), $query);
            self::assertSame(['merchant_order_id' => 'order', 'page_num' => (string) $number, 'page_size' => '2'], $query);
        }
        self::assertSame($result->id, $this->payments->recoverIntent($operation->id)->id);
        self::assertSame(1, $this->writes());
        self::assertSame(1, Observation::count());
    }

    public static function intentDiscoveryChoices(): array
    {
        return ['API with normal arrays' => [false, false], 'command with preserved objects' => [true, true]];
    }

    #[DataProvider('lateCreationAcknowledgements')]
    public function test_create_acknowledgement_cannot_replace_an_intent_recovered_before_its_write(string $acknowledgedId): void
    {
        $this->intentListPages = [['items' => [['id' => 'intent-owned']], 'has_more' => false]];
        $this->writeAcknowledgement = fn (array $state) => [...$state, 'id' => $acknowledgedId];
        $recovered = null;
        $recovering = false;
        DB::connection()->beforeExecuting(function (string $sql, array $bindings) use ($acknowledgedId, &$recovered, &$recovering): void {
            if ($recovering || ! str_starts_with($sql, 'update ') || ! str_contains($sql, 'airwallex_payment_operations')
                || ($bindings[0] ?? null) !== $acknowledgedId) {
                return;
            }
            $recovering = true;
            $operation = Operation::sole();
            self::assertSame('in_flight', $operation->status);
            self::assertNull($operation->remote_id);
            $recovered = $this->payments->recoverIntent($operation->id);
        });

        $returned = null;
        $failure = null;
        try {
            $returned = $this->payments->createIntent('create', 'order', '10', 'USD');
        } catch (AmbiguousOperationException $exception) {
            $failure = $exception;
        }

        self::assertInstanceOf(Intent::class, $recovered);
        self::assertSame('intent-owned', Intent::sole()->remote_id);
        self::assertSame('intent-owned', Operation::sole()->remote_id);
        self::assertSame('succeeded', Operation::sole()->status);
        self::assertNull(Operation::sole()->lock_key);
        self::assertSame(1, Observation::count());
        self::assertSame(1, $this->writes());
        self::assertCount(2, $this->intentReads());
        if ($acknowledgedId === 'intent-owned') {
            self::assertNull($failure);
            self::assertSame($recovered->id, $returned?->id);
        } else {
            self::assertNull($returned);
            self::assertSame('evidence', $failure?->causeCategory);
        }
    }

    public static function lateCreationAcknowledgements(): array
    {
        return ['matching acknowledgement' => ['intent-owned'], 'contradictory acknowledgement' => ['intent-contradictory']];
    }

    public function test_create_acknowledgement_after_explicit_retry_release_is_quarantined(): void
    {
        $this->afterWrite = fn (Operation $operation) => app(CreationRetries::class)->allowRetry($operation, 'consumer', 'explicit release before acknowledgement');

        try {
            $this->payments->createIntent('create', 'order', '10', 'USD');
            self::fail('A late acknowledgement adopted a superseded intent.');
        } catch (AmbiguousOperationException $exception) {
            self::assertSame('conflict', $exception->causeCategory);
        }

        $operation = Operation::sole();
        self::assertSame('superseded', $operation->status);
        self::assertSame('intent-owned', $operation->remote_id);
        self::assertNull(Intent::sole()->remote_id);
        self::assertSame(['SUPERSEDED_UNKNOWN_CREATION', 'SUPERSEDED_CREATION_LOCATOR'], Observation::orderBy('id')->get()->pluck('payload.status')->all());
        self::assertSame(1, $this->writes());
        self::assertSame([], $this->intentReads());
    }

    #[DataProvider('unprovenIntentDiscoveries')]
    public function test_unknown_creation_keeps_its_hold_without_unique_canonical_proof(array $pages, array $canonicalChanges, int $readCount, string $category = 'evidence'): void
    {
        $operation = $this->loseCreationResponse();
        $this->intentListPages = $pages;
        $this->advance($canonicalChanges);

        try {
            $this->payments->recoverIntent($operation->id);
            self::fail('Unproven discovery attached a Payments intent.');
        } catch (AmbiguousOperationException $exception) {
            self::assertSame($operation->id, $exception->operationId);
            self::assertSame($category, $exception->causeCategory);
        }

        self::assertSame('ambiguous', $operation->refresh()->status);
        self::assertNotNull($operation->lock_key);
        self::assertNull($operation->remote_id);
        $reserved = Intent::sole();
        self::assertSame('order', $reserved->order_reservation);
        self::assertNull($reserved->remote_id);
        self::assertSame(0, Observation::count());
        self::assertSame(1, $this->writes());
        self::assertCount($readCount, $this->intentReads());
    }

    public static function unprovenIntentDiscoveries(): array
    {
        $only = ['id' => 'intent-owned'];
        $another = ['id' => 'another-intent'];
        $single = [['items' => [$only], 'has_more' => false]];

        return [
            'no candidate' => [[['items' => [], 'has_more' => false]], [], 1, 'not_found'],
            'two on one page' => [[['items' => [$only, $another], 'has_more' => false]], [], 1],
            'two across pages' => [[['items' => [$only], 'has_more' => true], ['items' => [$another], 'has_more' => false]], [], 2],
            'repeated identity across pages' => [[['items' => [$only], 'has_more' => true], ['items' => [$only], 'has_more' => false]], [], 2],
            'missing pagination proof' => [[['items' => [$only]]], [], 1],
            'empty continuation' => [[['items' => [], 'has_more' => true]], [], 1],
            'empty terminal continuation' => [[['items' => [$only], 'has_more' => true], ['items' => [], 'has_more' => false]], [], 2],
            'contradictory list order' => [[['items' => [[...$only, 'merchant_order_id' => 'other']], 'has_more' => false]], [], 1],
            'contradictory list account' => [[['items' => [[...$only, 'connected_account_id' => 'other']], 'has_more' => false]], [], 1, 'ownership'],
            'canonical intent ID' => [$single, ['id' => 'another-intent'], 2, 'ownership'],
            'canonical request' => [$single, ['request_id' => 'other'], 2],
            'canonical customer' => [$single, ['customer_id' => 'other'], 2, 'ownership'],
            'canonical order' => [$single, ['merchant_order_id' => 'other'], 2, 'ownership'],
            'canonical amount' => [$single, ['amount' => '10.01'], 2, 'ownership'],
            'canonical currency' => [$single, ['currency' => 'EUR'], 2, 'ownership'],
            'canonical account' => [$single, ['account_id' => 'other'], 2, 'ownership'],
        ];
    }

    public function test_order_discovery_cannot_attach_a_creation_superseded_during_retrieve(): void
    {
        $operation = $this->loseCreationResponse();
        $this->intentListPages = [['items' => [['id' => 'intent-owned']], 'has_more' => false]];
        $this->beforeRead = function () use ($operation): void {
            if (str_ends_with(end($this->requests)->getUri()->getPath(), '/payment_intents/intent-owned')) {
                $recoveryGuard = app(CommitGuard::class);
                $this->app->instance(CommitGuard::class, new CommitGuard);
                try {
                    app(CreationRetries::class)->allowRetry($operation, 'consumer', 'explicit replacement during recovery');
                } finally {
                    $this->app->instance(CommitGuard::class, $recoveryGuard);
                }
            }
        };

        try {
            $this->payments->recoverIntent($operation->id);
            self::fail('Recovery attached an intent after the explicit retry release.');
        } catch (AmbiguousOperationException $exception) {
            self::assertSame('conflict', $exception->causeCategory);
        }

        self::assertSame('superseded', $operation->refresh()->status);
        self::assertNull($operation->remote_id);
        self::assertNull(Intent::sole()->remote_id);
        self::assertNull(Intent::sole()->order_reservation);
        self::assertSame('SUPERSEDED_UNKNOWN_CREATION', Observation::sole()->payload['status']);
        self::assertSame(1, $this->writes());
    }

    public function test_zero_and_foreign_amount_owner_observations_never_create_financial_completion(): void
    {
        try {
            $this->payments->createIntentMinor('zero', 'order-zero', '0', 'USD');
            self::fail('Zero is an application business decision.');
        } catch (ConflictException) {
            self::assertSame([], $this->requests);
        }
        $intent = $this->payments->createIntent('create', 'order', '10', 'USD');
        $this->state['customer_id'] = 'foreign';
        $this->state['status'] = 'SUCCEEDED';
        $this->state['captured_amount'] = '10.00';
        $this->expectException(OwnershipException::class);
        $this->payments->reconcileIntent($intent);
    }

    public function test_conflicting_equal_version_observation_cannot_replace_confirmed_financial_state(): void
    {
        $intent = $this->payments->createIntent('create', 'order', '10', 'USD');
        $this->state['status'] = 'SUCCEEDED';
        $this->state['captured_amount'] = '10.00';
        try {
            $this->payments->continueIntent($intent);
            self::fail('Conflicting same-version financial evidence must fail.');
        } catch (EvidenceException) {
            self::assertFalse($intent->fresh()->paid());
            self::assertSame('REQUIRES_PAYMENT_METHOD', $intent->fresh()->status);
        }
        $this->advance([]);
        self::assertTrue($this->payments->continueIntent($intent)->paid());
    }

    #[DataProvider('unsuccessfulAttemptEvidence')]
    public function test_unsuccessful_attempt_at_an_unchanged_attempt_timestamp_requires_zero_capture(
        string $status,
        bool $accepted,
        array $retained = [],
        array $observed = [],
    ): void {
        $this->afterWrite = function (Operation $operation, array &$state) use ($retained): void {
            $state['latest_payment_attempt'] = ['id' => 'attempt-original', 'status' => 'RECEIVED', 'updated_at' => $state['updated_at']];
            $state = array_replace_recursive($state, $retained);
        };
        $intent = $this->payments->createIntent('create', 'order', '10', 'USD');
        $this->state['latest_payment_attempt']['status'] = $status;
        $this->state = array_replace_recursive($this->state, $observed);

        if ($accepted) {
            $this->payments->reconcileIntent($intent);
            $result = $this->payments->reconcileIntent($intent);
            self::assertFalse($result->paid());
            self::assertSame('REQUIRES_PAYMENT_METHOD', $result->status);
            self::assertSame('0.00', $result->captured_amount);
            self::assertSame($status, $result->snapshot['latest_payment_attempt']['status']);
            $this->state['latest_payment_attempt']['status'] = 'RECEIVED';
        }

        try {
            $this->payments->reconcileIntent($intent);
            self::fail('Contradictory Attempt evidence replaced the retained state.');
        } catch (EvidenceException) {
            self::assertSame($accepted ? $status : $intent->snapshot['latest_payment_attempt']['status'], $intent->fresh()->snapshot['latest_payment_attempt']['status']);
        }
        self::assertCount($accepted ? 2 : 1, Observation::all());
        self::assertSame(1, $this->writes());
    }

    public static function unsuccessfulAttemptEvidence(): array
    {
        $later = '2026-11-11T12:00:02.123456789Z';
        $received = ['latest_payment_attempt' => ['updated_at' => $later]];
        $newer = ['updated_at' => $later];

        return [
            'refused under newer Intent' => ['FAILED', true, $received, $newer],
            'cancelled under newer Intent' => ['CANCELLED', true, $received, $newer],
            'expired under newer Intent' => ['EXPIRED', true, $received, $newer],
            'newer Intent missing capture' => ['FAILED', false, $received, $newer + ['captured_amount' => null]],
            'newer Intent positive capture' => ['FAILED', false, $received, $newer + ['captured_amount' => '1.00']],
            'newer Intent missing prior capture' => ['FAILED', false, $received + ['captured_amount' => null], $newer],
            'newer Intent previously captured' => ['FAILED', false, $received + ['captured_amount' => '1.00'], $newer],
            'newer Intent unchanged positive capture' => ['FAILED', false, $received + ['captured_amount' => '1.00'], $newer + ['captured_amount' => '1.00']],
            'newer Intent older Attempt' => ['FAILED', false, $received, $newer + ['latest_payment_attempt' => ['updated_at' => '2026-11-11T12:00:00Z']]],
            'newer Intent changed refusal' => ['EXPIRED', false, ['latest_payment_attempt' => ['status' => 'FAILED']], $newer],
            'newer Intent unknown outcome' => ['UNKNOWN', false, $received, $newer],
            'refused' => ['FAILED', true],
            'cancelled' => ['CANCELLED', true],
            'expired' => ['EXPIRED', true],
            'another attempt' => ['FAILED', false, [], ['latest_payment_attempt' => ['id' => 'other']]],
            'older attempt' => ['FAILED', false, [], ['latest_payment_attempt' => ['updated_at' => '2026-11-11T11:59:59Z']]],
            'missing attempt time' => ['FAILED', false, [], ['latest_payment_attempt' => ['updated_at' => null]]],
            'changed terminal status' => ['EXPIRED', false, ['latest_payment_attempt' => ['status' => 'FAILED']]],
            'unknown status' => ['UNKNOWN', false],
            'missing capture' => ['FAILED', false, ['captured_amount' => null]],
            'positive capture' => ['FAILED', false, ['captured_amount' => '1.00']],
            'another Intent status' => ['FAILED', false, ['status' => 'PENDING']],
            'changed Intent status' => ['FAILED', false, [], ['status' => 'CANCELLED']],
            'changed capture' => ['FAILED', false, [], ['captured_amount' => '1.00']],
        ];
    }

    #[DataProvider('sameVersionCancellations')]
    public function test_same_version_cancellation_requires_zero_capture_and_consistent_attempt_evidence(
        bool $accepted,
        array $retained = [],
        array $observed = [],
    ): void {
        $this->afterWrite = function (Operation $operation, array &$state) use ($retained): void {
            $state['latest_payment_attempt'] = ['id' => 'attempt-original', 'status' => 'FAILED', 'updated_at' => $state['updated_at']];
            $state = array_replace_recursive($state, $retained);
        };
        $intent = $this->payments->createIntent('create', 'order', '10', 'USD');
        $open = $this->state;
        $this->state = array_replace_recursive($open, ['status' => 'CANCELLED'], $observed);

        if ($accepted) {
            $intent = $this->payments->reconcileIntent($intent);
            self::assertSame('CANCELLED', $intent->status);
            self::assertFalse($intent->paid());
            self::assertSame('0.00', $intent->captured_amount);
            self::assertSame($this->state['latest_payment_attempt'], $intent->snapshot['latest_payment_attempt']);
            $this->attempts['attempt-original'] = [...$this->state['latest_payment_attempt'], 'payment_intent_id' => $intent->remote_id];
            self::assertSame($intent->snapshot['latest_payment_attempt']['status'], $this->payments->paymentAttempt($intent)?->status);
            self::assertSame('CANCELLED', $this->payments->intentBootstrap($intent)->intent->status);
            $intent->refresh();
            $this->state = $open;
        }

        try {
            $this->payments->reconcileIntent($intent);
            self::fail('Contradictory cancellation evidence replaced the retained state.');
        } catch (EvidenceException) {
            self::assertSame($intent->snapshot, $intent->fresh()->snapshot);
            self::assertSame($intent->revision, $intent->fresh()->revision);
        }
        self::assertCount($accepted ? 2 : 1, Observation::all());
        self::assertSame(1, $this->writes());
    }

    public static function sameVersionCancellations(): array
    {
        $challenge = ['status' => 'REQUIRES_CUSTOMER_ACTION', 'latest_payment_attempt' => ['status' => 'AUTHENTICATION_REDIRECTED']];
        $authorization = ['status' => 'REQUIRES_CAPTURE', 'latest_payment_attempt' => ['status' => 'AUTHORIZED']];

        return [
            'refused attempt' => [true, [], ['captured_amount' => '0']],
            'expired attempt' => [true, ['latest_payment_attempt' => ['status' => 'EXPIRED']]],
            'cancelled attempt' => [true, ['latest_payment_attempt' => ['status' => 'CANCELLED']]],
            'received attempt' => [true, ['latest_payment_attempt' => ['status' => 'RECEIVED']]],
            'received attempt cancelled' => [true, ['latest_payment_attempt' => ['status' => 'RECEIVED']], ['latest_payment_attempt' => ['status' => 'CANCELLED']]],
            'newer attempt time' => [true, [], ['latest_payment_attempt' => ['updated_at' => '2026-11-11T12:00:01Z']]],
            'awaiting authentication' => [true, $challenge],
            'authentication cancelled' => [true, $challenge, ['latest_payment_attempt' => ['status' => 'CANCELLED']]],
            'authorization cancelled' => [true, $authorization, ['latest_payment_attempt' => ['status' => 'CANCELLED']]],
            'missing zero on both reads' => [false, ['captured_amount' => null]],
            'positive on both reads' => [false, ['captured_amount' => '1.00']],
            'capture increased' => [false, [], ['captured_amount' => '1.00']],
            'missing capture' => [false, [], ['captured_amount' => null]],
            'missing attempt' => [false, [], ['latest_payment_attempt' => null]],
            'no attempt on either read' => [false, ['latest_payment_attempt' => null]],
            'different attempt' => [false, [], ['latest_payment_attempt' => ['id' => 'other']]],
            'missing retained time' => [false, ['latest_payment_attempt' => ['updated_at' => null]], ['latest_payment_attempt' => ['updated_at' => '2026-11-11T12:00:01Z']]],
            'missing attempt time' => [false, [], ['latest_payment_attempt' => ['updated_at' => null]]],
            'older attempt' => [false, [], ['latest_payment_attempt' => ['updated_at' => '2026-11-11T11:59:59Z']]],
            'missing attempt status' => [false, [], ['latest_payment_attempt' => ['status' => null]]],
            'regression despite newer time' => [false, [], ['latest_payment_attempt' => ['status' => 'RECEIVED', 'updated_at' => '2026-11-11T12:00:01Z']]],
            'different terminal outcome' => [false, [], ['latest_payment_attempt' => ['status' => 'EXPIRED']]],
            'capture requested' => [false, $authorization, ['latest_payment_attempt' => ['status' => 'CAPTURE_REQUESTED']]],
            'ineligible intent' => [false, ['status' => 'SUCCEEDED']],
        ];
    }

    public function test_same_version_cancellation_can_precede_attempt_cancellation_but_never_capture(): void
    {
        $intent = $this->payments->createIntent('create', 'order', '10', 'USD');
        $this->advance(['status' => 'REQUIRES_CAPTURE']);
        $this->state['latest_payment_attempt'] = ['id' => 'attempt-original', 'status' => 'AUTHORIZED', 'updated_at' => $this->state['updated_at']];
        $this->payments->reconcileIntent($intent);
        $this->state['status'] = 'CANCELLED';
        $closed = $this->payments->reconcileIntent($intent);
        self::assertSame('CANCELLED', $closed->status);

        $this->state['latest_payment_attempt']['status'] = 'CAPTURE_REQUESTED';
        try {
            $this->payments->reconcileIntent($intent);
            self::fail('A cancelled Intent cannot advance to capture.');
        } catch (EvidenceException) {
            self::assertSame($closed->revision, $intent->fresh()->revision);
        }

        $this->state['latest_payment_attempt']['status'] = 'CANCELLED';
        $result = $this->payments->reconcileIntent($intent);
        self::assertSame('CANCELLED', $result->snapshot['latest_payment_attempt']['status']);
        self::assertFalse($result->paid());
        self::assertCount(4, Observation::all());
        self::assertSame(1, $this->writes());
    }

    public function test_newer_intent_can_finish_attempt_cancellation_without_reopening_or_capturing(): void
    {
        $intent = $this->payments->createIntent('create', 'order', '10', 'USD');
        $this->state['latest_payment_attempt'] = ['id' => 'attempt-original', 'status' => 'RECEIVED', 'updated_at' => $this->state['updated_at']];
        $this->payments->reconcileIntent($intent);
        $this->state['status'] = 'CANCELLED';
        $closed = $this->payments->reconcileIntent($intent);

        foreach ([['SUCCEEDED', 'PAID', '10.00'], ['REQUIRES_PAYMENT_METHOD', 'FAILED', '0.00'], ['CANCELLED', 'AUTHORIZED', '0.00']] as [$status, $attempt, $captured]) {
            $this->advance(['status' => $status, 'captured_amount' => $captured]);
            $this->state['latest_payment_attempt']['status'] = $attempt;
            try {
                $this->payments->reconcileIntent($intent);
                self::fail('A newer Intent reopened or advanced a cancelled payment.');
            } catch (EvidenceException) {
                self::assertSame($closed->revision, $intent->fresh()->revision);
            }
        }

        $this->advance(['status' => 'CANCELLED', 'captured_amount' => '0.00']);
        $this->state['latest_payment_attempt']['status'] = 'CANCELLED';
        $result = $this->payments->reconcileIntent($intent);
        self::assertSame('CANCELLED', $result->status);
        self::assertSame('CANCELLED', $result->snapshot['latest_payment_attempt']['status']);
        self::assertFalse($result->paid());
        self::assertCount(4, Observation::all());
        self::assertSame(1, $this->writes());
    }

    public function test_cancel_intent_confirms_a_same_version_cancellation_after_refusal_without_replay(): void
    {
        $intent = $this->payments->createIntent('create', 'order', '10', 'USD');
        $this->state['latest_payment_attempt'] = ['id' => 'attempt-original', 'status' => 'FAILED', 'updated_at' => $this->state['updated_at']];
        $this->afterWrite = function (Operation $operation, array &$state) use ($intent): void {
            $state['status'] = 'CANCELLED';
            $state['request_id'] = $intent->snapshot['request_id'];
            // Repeat the preflight timestamp when the fake transport advances its clock.
            $this->version--;
        };

        self::assertSame('CANCELLED', $this->payments->cancelIntent($intent, 'cancel')->status);
        $operation = Operation::where('action_key', 'cancel')->firstOrFail();
        self::assertSame('succeeded', $operation->status);
        self::assertNull($operation->lock_key);
        self::assertSame('CANCELLED', $this->payments->recoverIntent($operation->id)->status);
        self::assertSame(2, $this->writes());
    }

    #[DataProvider('sameVersionCaptureEvidence')]
    public function test_same_version_capture_requires_full_payment_on_the_original_received_attempt(
        string $attemptId,
        string $attemptStatus,
        string $captured,
        bool $accepted,
        bool $olderAttempt = false,
    ): void {
        $this->afterWrite = function (Operation $operation, array &$state): void {
            $state['latest_payment_attempt'] = [
                'id' => 'attempt-original',
                'status' => 'RECEIVED',
                'updated_at' => $state['updated_at'],
            ];
        };
        $intent = $this->payments->createIntent('create', 'order', '10', 'USD');
        $pending = $this->state;
        $this->state['status'] = 'SUCCEEDED';
        $this->state['captured_amount'] = $captured;
        $this->state['latest_payment_attempt']['id'] = $attemptId;
        $this->state['latest_payment_attempt']['status'] = $attemptStatus;
        if ($olderAttempt) {
            $this->state['latest_payment_attempt']['updated_at'] = '2026-11-11T11:59:59Z';
        }

        if ($accepted) {
            self::assertTrue($this->payments->reconcileIntent($intent)->paid());
            self::assertTrue($this->payments->reconcileIntent($intent)->paid());
            self::assertSame($attemptStatus, $intent->fresh()->snapshot['latest_payment_attempt']['status']);
            self::assertCount(1, Observation::all()->filter(fn (Observation $row): bool => $row->payload['status'] === 'SUCCEEDED'));
            $this->state = $pending;
        }

        try {
            $this->payments->reconcileIntent($intent);
            self::fail('Contradictory capture evidence changed the retained intent.');
        } catch (EvidenceException) {
            self::assertSame($accepted, $intent->fresh()->paid());
        }
        self::assertSame(1, $this->writes());
    }

    public static function sameVersionCaptureEvidence(): array
    {
        return [
            'confirmed full capture' => ['attempt-original', 'PAID', '10.00', true],
            'full capture on an authorized attempt' => ['attempt-original', 'AUTHORIZED', '10.00', true],
            'full capture requested' => ['attempt-original', 'CAPTURE_REQUESTED', '10.00', true],
            'full capture settled' => ['attempt-original', 'SETTLED', '10.00', true],
            'another attempt' => ['attempt-other', 'PAID', '10.00', false],
            'partial capture' => ['attempt-original', 'PAID', '5.00', false],
            'partial capture requested' => ['attempt-original', 'CAPTURE_REQUESTED', '5.00', false],
            'attempt still pending' => ['attempt-original', 'RECEIVED', '10.00', false],
            'attempt failed' => ['attempt-original', 'FAILED', '10.00', false],
            'older paid attempt evidence' => ['attempt-original', 'PAID', '10.00', false, true],
            'older capture requested evidence' => ['attempt-original', 'CAPTURE_REQUESTED', '10.00', false, true],
        ];
    }

    #[DataProvider('newerIntentCaptureEvidence')]
    public function test_newer_intent_reports_its_own_capture_when_the_attempt_timestamp_is_unchanged(
        string $attemptStatus,
        string $intentStatus,
        ?string $captured,
        bool $paid,
    ): void {
        $this->afterWrite = function (Operation $operation, array &$state): void {
            $state['latest_payment_attempt'] = ['id' => 'attempt-original', 'status' => 'RECEIVED', 'updated_at' => '2026-11-11T12:00:02.123456789Z'];
        };
        $intent = $this->payments->createIntent('create', 'order', '10', 'USD');
        $this->advance(['status' => $intentStatus, 'captured_amount' => $captured]);
        $this->state['latest_payment_attempt']['status'] = $attemptStatus;

        $this->payments->reconcileIntent($intent);
        $result = $this->payments->reconcileIntent($intent);
        self::assertSame($paid, $result->paid());
        self::assertSame($captured, $result->captured_amount);
        self::assertSame($this->state['latest_payment_attempt'], $result->snapshot['latest_payment_attempt']);
        self::assertCount(2, Observation::all());
        self::assertSame(1, $this->writes());
    }

    public static function newerIntentCaptureEvidence(): array
    {
        return [
            'uncaptured authorization' => ['AUTHORIZED', 'REQUIRES_CAPTURE', '0.00', false],
            'partial capture' => ['CAPTURE_REQUESTED', 'SUCCEEDED', '4.00', true],
            'full capture' => ['SETTLED', 'SUCCEEDED', '10.00', true],
            'missing capture proof' => ['PAID', 'SUCCEEDED', null, false],
        ];
    }

    public function test_same_version_capture_advances_its_attempt_until_paid_and_never_back(): void
    {
        $this->afterWrite = function (Operation $operation, array &$state): void {
            $state['latest_payment_attempt'] = [
                'id' => 'attempt-original',
                'status' => 'RECEIVED',
                'updated_at' => $state['updated_at'],
            ];
        };
        $intent = $this->payments->createIntent('create', 'order', '10', 'USD');
        $this->state['status'] = 'SUCCEEDED';
        $this->state['captured_amount'] = '10.00';

        foreach (['AUTHORIZED', 'CAPTURE_REQUESTED', 'SETTLED', 'PAID'] as $status) {
            $this->state['latest_payment_attempt']['status'] = $status;
            self::assertTrue($this->payments->reconcileIntent($intent)->paid());
            self::assertSame($status, $intent->fresh()->snapshot['latest_payment_attempt']['status']);
        }

        $this->state['latest_payment_attempt']['status'] = 'CAPTURE_REQUESTED';
        try {
            $this->payments->reconcileIntent($intent);
            self::fail('An earlier attempt status replaced the retained capture.');
        } catch (EvidenceException) {
            self::assertSame('PAID', $intent->fresh()->snapshot['latest_payment_attempt']['status']);
            self::assertTrue($intent->fresh()->paid());
        }
        self::assertSame(1, $this->writes());
    }

    #[DataProvider('intentReadMethods')]
    public function test_intent_reads_retry_when_a_concurrent_observation_wins(string $method): void
    {
        $intent = $this->payments->createIntent('create', 'order', '10', 'USD');
        $this->advance(['status' => 'SUCCEEDED', 'captured_amount' => '10.00',
            'latest_payment_attempt' => ['id' => 'attempt-new', 'status' => 'CAPTURE_REQUESTED']]);
        $this->attempts['attempt-new'] = ['id' => 'attempt-new', 'payment_intent_id' => $intent->remote_id, 'status' => 'CAPTURE_REQUESTED'];
        $this->beforeRead = function () use ($intent): void {
            $this->beforeRead = null;
            $this->payments->reconcileIntent($intent);
        };

        $result = $this->payments->{$method}($intent);

        self::assertSame(match ($method) {
            'reconcileIntent' => 'SUCCEEDED',
            'paymentAttempt' => 'CAPTURE_REQUESTED',
            'intentBootstrap' => 'SUCCEEDED',
        }, $method === 'intentBootstrap' ? $result->intent->status : $result->status);
        self::assertCount(4, $this->intentReads());
        self::assertSame(1, $this->writes());
    }

    public static function intentReadMethods(): array
    {
        return [['reconcileIntent'], ['paymentAttempt'], ['intentBootstrap']];
    }

    public function test_intent_read_stops_retrying_under_continuous_revision_contention(): void
    {
        $intent = $this->payments->createIntent('create', 'order', '10', 'USD');
        $this->beforeRead = fn () => Intent::query()->whereKey($intent->id)->increment('revision');

        try {
            $this->payments->reconcileIntent($intent);
            self::fail('Continuous contention must surface after the bounded reads.');
        } catch (ConcurrentObservationException) {
            self::assertCount(4, $this->intentReads());
            self::assertSame(1, $this->writes());
        }
    }

    public function test_same_version_attempt_can_advance_through_capture_and_settlement(): void
    {
        $intent = $this->payments->createIntent('create', 'order', '10', 'USD');
        $this->advance(['status' => 'SUCCEEDED', 'captured_amount' => '10.00',
            'latest_payment_attempt' => ['id' => 'attempt', 'status' => 'CAPTURE_REQUESTED', 'updated_at' => '2026-11-11T12:00:00Z']]);

        foreach (['CAPTURE_REQUESTED', 'SETTLED', 'PAID'] as $status) {
            $this->state['latest_payment_attempt']['status'] = $status;
            $paid = $this->payments->reconcileIntent($intent);
            self::assertTrue($paid->paid());
            self::assertSame($status, $paid->snapshot['latest_payment_attempt']['status']);
        }
        foreach ([['attempt', 'SETTLED'], ['different-attempt', 'PAID']] as [$id, $status]) {
            $this->state['latest_payment_attempt']['id'] = $id;
            $this->state['latest_payment_attempt']['status'] = $status;
            try {
                $this->payments->reconcileIntent($intent);
                self::fail('Conflicting attempt evidence must fail.');
            } catch (EvidenceException) {
                self::assertSame('attempt', $intent->fresh()->snapshot['latest_payment_attempt']['id']);
                self::assertSame('PAID', $intent->fresh()->snapshot['latest_payment_attempt']['status']);
            }
        }
        self::assertSame(['payment_intent/intent-owned'], Observation::all()->pluck('payload.financial_identity')->unique()->all());
    }

    #[DataProvider('cancellationResponses')]
    public function test_cancellation_remains_reserved_until_positive_canonical_termination(string $response, ?int $errorStatus = null): void
    {
        $intent = $this->payments->createIntent('create', 'order', '10', 'USD');
        $createRequest = $this->state['request_id'];
        $this->afterWrite = function (Operation $operation, array &$state) use ($response, $createRequest): void {
            if ($response === 'pending') {
                return;
            }
            $state['request_id'] = $createRequest;
            if ($response === 'lost') {
                throw new RuntimeException('Synthetic lost cancellation response.');
            }
            if ($response === 'completed') {
                $state['status'] = 'CANCELLED';
            }
        };
        if ($errorStatus !== null) {
            $this->writeError = [$errorStatus, $response === 'duplicate' ? 'duplicate_request' : 'invalid_status_for_operation'];
        }
        try {
            $pending = $this->payments->cancelIntent($intent, 'cancel');
            self::assertContains($response, ['pending', 'completed']);
            self::assertSame($response === 'pending' ? 'REQUIRES_PAYMENT_METHOD' : 'CANCELLED', $pending->status);
        } catch (AmbiguousOperationException) {
            self::assertContains($response, ['lost', 'transient', 'duplicate']);
        } catch (RejectedOperationException $error) {
            self::assertSame('refused', $response);
            self::assertSame('invalid_status_for_operation', $error->providerCode);
        }
        $operation = Operation::where('action_key', 'cancel')->firstOrFail();
        self::assertSame(match ($response) {
            'lost', 'transient', 'duplicate' => 'ambiguous',
            'pending' => 'acknowledged',
            'refused' => 'failed',
            default => 'succeeded',
        }, $operation->status);
        if ($response === 'refused') {
            self::assertNull($operation->lock_key);

            return;
        }
        $writes = $this->writes();
        $this->advance(['status' => 'CANCELLED', 'request_id' => $createRequest]);
        self::assertSame('CANCELLED', $this->payments->recoverIntent($operation->id)->status);
        self::assertSame('succeeded', $operation->fresh()->status);
        self::assertNull($operation->fresh()->lock_key);
        self::assertSame($writes, $this->writes());
    }

    public static function cancellationResponses(): array
    {
        return [
            'pending' => ['pending'],
            'terminal acknowledgement' => ['completed'],
            'lost response' => ['lost'],
            'explicit refusal' => ['refused', 400],
            'duplicate request' => ['duplicate', 400],
            'request timeout' => ['transient', 408],
            'conflict' => ['transient', 409],
            'too early' => ['transient', 425],
            'rate limit' => ['transient', 429],
            'server error' => ['transient', 500],
        ];
    }

    public function test_cancel_confirmation_retries_a_canonical_read_without_replaying_the_write(): void
    {
        $intent = $this->payments->createIntent('create', 'order', '10', 'USD');
        $this->afterWrite = function (Operation $operation, array &$state) use ($intent): void {
            $state['status'] = 'CANCELLED';
            $this->beforeRead = function () use ($intent): void {
                $this->beforeRead = null;
                $this->payments->reconcileIntent($intent);
            };
        };

        self::assertSame('CANCELLED', $this->payments->cancelIntent($intent, 'cancel')->status);
        self::assertSame('succeeded', Operation::where('action_key', 'cancel')->firstOrFail()->status);
        self::assertSame(2, $this->writes());
        self::assertCount(5, $this->intentReads());
    }

    public function test_saved_card_claim_rechecks_revocation_after_canonical_preflight_without_a_charge(): void
    {
        $intent = $this->payments->createIntent('create', 'order', '10', 'USD');
        $instrument = $this->payments->completeCardSetup('consent-owned', 'method-owned');
        $requests = count($this->requests);
        DB::transaction(function () use ($intent, $instrument, $requests): void {
            foreach (['confirmIntent' => $instrument->remote_id, 'confirmIntentWithMethod' => $instrument->method_id] as $confirm => $id) {
                try {
                    $this->payments->{$confirm}($intent, 'blocked-confirm', $id);
                    self::fail('An open package database transaction must reject confirmation.');
                } catch (OpenTransactionException) {
                    self::assertCount($requests, $this->requests);
                    self::assertSame($instrument->revision, $instrument->fresh()->revision);
                    self::assertSame(1, Operation::count());
                }
            }
        });
        $this->beforeRead = function () use ($instrument): void {
            if (Operation::where('kind', 'intent.confirm')->where('status', 'prepared')->exists()) {
                $instrument->forceFill(['revoked_at' => now()])->save();
            }
        };
        $writes = $this->writes();
        try {
            $this->payments->confirmIntent($intent, 'saved-charge', 'consent-owned');
            self::fail('Revocation before the actual claim must stop the charge.');
        } catch (EvidenceException) {
            self::assertSame($writes, $this->writes());
            $operation = Operation::where('action_key', 'saved-charge')->firstOrFail();
            self::assertSame('failed', $operation->status);
            self::assertNull($operation->lock_key);
            self::assertFalse($intent->fresh()->paid());
        }
    }

    #[DataProvider('intentRequestEchoes')]
    public function test_saved_card_customer_action_requires_canonical_capture_after_browser_completion(bool $createEcho): void
    {
        $intent = $this->payments->createIntent('create', 'order', '10', 'USD');
        $createRequest = $this->state['request_id'];
        Instrument::create([...app(Context::class)->attributes(), 'customer_id' => $this->customer->id,
            'remote_id' => 'consent-owned', 'method_id' => 'method-owned', 'status' => 'VERIFIED', 'method_status' => 'CREATED', 'method_type' => 'card',
            'next_triggered_by' => 'merchant', 'merchant_trigger_reason' => 'unscheduled', 'snapshot' => ['consent' => ['updated_at' => '2026-11-11T12:00:00Z']]]);
        $this->afterWrite = function (Operation $operation, array &$state) use ($createEcho, $createRequest): void {
            self::assertArrayNotHasKey('triggered_by', $operation->intent['body']);
            if ($createEcho) {
                $state['request_id'] = $createRequest;
            }
            self::assertSame('consent-owned', $operation->intent['body']['payment_consent_id']);
            $state['status'] = 'REQUIRES_CUSTOMER_ACTION';
            $state['next_action'] = ['type' => 'redirect_iframe', 'method' => 'GET', 'url' => 'https://example.test/synthetic-3ds?private=challenge'];
            $state['latest_payment_attempt'] = ['id' => 'attempt-original', 'authentication_data' => ['proof' => 'private-acs-proof']];
            $this->attempts['attempt-original'] = ['id' => 'attempt-original', 'payment_intent_id' => 'intent-owned', 'currency' => 'USD',
                'status' => 'AUTHENTICATION_REDIRECTED', 'payment_consent_id' => 'consent-owned', 'payment_method' => ['id' => 'method-owned']];
        };
        $actionRequired = $this->payments->confirmIntent($intent, 'saved-charge', 'consent-owned');
        self::assertFalse($actionRequired->paid());
        self::assertSame('customer_action_required', $this->payments->paymentAttempt($actionRequired)?->outcome());
        $writes = $this->writes();

        $this->beforeRead = function () use ($actionRequired): void {
            $this->beforeRead = null;
            self::assertFalse($this->payments->continueIntent($actionRequired)->paid());
        };
        try {
            $this->payments->savedCardChallenge($actionRequired, 'consent-owned');
        } catch (ConflictException) {
            // The first read was overtaken. Retry against fresh canonical evidence.
        }
        $challenge = $this->payments->savedCardChallenge($actionRequired, 'consent-owned');
        self::assertSame('intent-owned', $challenge->expose()['payment_intent_id']);
        self::assertSame('attempt-original', $challenge->expose()['payment_attempt_id']);
        self::assertSame('redirect_iframe', $challenge->expose()['type']);
        self::assertSame('https://example.test/synthetic-3ds?private=challenge', $challenge->expose()['url']);
        self::assertStringNotContainsString('example.test', json_encode($challenge, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('example.test', var_export($challenge->__debugInfo(), true));
        self::assertArrayNotHasKey('next_action', $actionRequired->fresh()->snapshot);
        self::assertArrayNotHasKey('authentication_data', $actionRequired->fresh()->snapshot['latest_payment_attempt']);
        self::assertStringNotContainsString('private=', json_encode(Observation::all()->pluck('payload'), JSON_THROW_ON_ERROR));
        try {
            serialize($challenge);
            self::fail('Challenge URL must be unavailable through PHP serialization.');
        } catch (\LogicException) {
            self::assertSame($writes, $this->writes());
        }
        $embedded = $this->state['latest_payment_attempt'];
        unset($this->state['latest_payment_attempt']);
        try {
            $this->payments->savedCardChallenge($actionRequired, 'consent-owned');
            self::fail('A retained previous attempt cannot prove a fresh challenge.');
        } catch (EvidenceException) {
            self::assertSame('attempt-original', $this->payments->paymentAttempt($actionRequired)?->id);
        }
        $this->state['latest_payment_attempt'] = $embedded;
        $this->attempts['attempt-original']['payment_method']['id'] = 'different-method';
        try {
            $this->payments->savedCardChallenge($actionRequired, 'consent-owned');
            self::fail('Different card passed challenge proof.');
        } catch (OwnershipException) {
            self::assertSame($writes, $this->writes());
        }

        // Simulate the issuer's completion of the original browser challenge.
        $this->attempts['attempt-original']['payment_method']['id'] = 'method-owned';
        $this->attempts['attempt-original']['status'] = 'PAID';
        $this->advance(['status' => 'SUCCEEDED', 'captured_amount' => '10.00']);
        $complete = $this->payments->continueIntent($actionRequired);
        self::assertTrue($complete->paid());
        self::assertTrue($this->payments->continueIntent($actionRequired)->paid());
        self::assertSame('captured', $this->payments->paymentAttempt($complete)?->outcome());
        self::assertSame($actionRequired->id, $complete->id);
        self::assertSame('10.00', $complete->captured_amount);
        self::assertSame(1, Observation::where('resource_type', 'airwallex_payment_intents')->get()
            ->filter(fn (Observation $observation) => $observation->payload['status'] === 'SUCCEEDED')->count());
        self::assertSame($writes, $this->writes());
        Instrument::query()->where('remote_id', 'consent-owned')->update(['revoked_at' => now()]);
        MethodObservation::query()->where('remote_id', 'method-owned')->update(['status' => 'DISABLED', 'provider_updated_at' => '2026-11-11T12:01:00Z']);
        $beforeRepeat = count($this->requests);
        self::assertTrue($this->payments->confirmIntent($complete, 'saved-charge', 'consent-owned')->paid());
        foreach (array_slice($this->requests, $beforeRepeat) as $request) {
            self::assertSame('GET', $request->getMethod());
            self::assertStringContainsString('/payment_intents/', $request->getUri()->getPath());
        }
        try {
            $this->payments->confirmIntent($complete, 'new-charge-after-disable', 'consent-owned');
            self::fail('A fresh command bypassed revoked/disabled instrument proof.');
        } catch (EvidenceException) {
            self::assertSame($writes, $this->writes());
        }
    }

    public static function intentRequestEchoes(): array
    {
        return ['action request' => [false], 'create request' => [true]];
    }

    #[DataProvider('unprovenConfirmations')]
    public function test_create_request_echo_cannot_recover_an_uncorrelated_saved_card_confirmation(string $scenario): void
    {
        $intent = $this->payments->createIntent('create', 'order', '10', 'USD');
        Instrument::create([...app(Context::class)->attributes(), 'customer_id' => $this->customer->id,
            'remote_id' => 'consent-owned', 'method_id' => 'method-owned', 'status' => 'VERIFIED', 'method_status' => 'CREATED', 'method_type' => 'card',
            'next_triggered_by' => 'merchant', 'merchant_trigger_reason' => 'unscheduled', 'snapshot' => ['consent' => ['updated_at' => '2026-11-11T12:00:00Z']]]);
        $createRequest = $this->state['request_id'];
        $this->attempts['attempt-new'] = ['id' => 'attempt-new', 'payment_intent_id' => 'intent-owned',
            'status' => match ($scenario) {
                'failed_attempt', 'refusal_race' => 'FAILED',
                'challenged_attempt' => 'AUTHENTICATION_REDIRECTED',
                'contradictory_capture' => 'CAPTURE_REQUESTED',
                default => 'AUTHORIZED',
            },
            'captured_amount' => $scenario === 'contradictory_capture' ? '5.00' : '0.00',
            'payment_consent_id' => 'consent-owned', 'payment_method' => ['id' => $scenario === 'foreign_method' ? 'other-method' : 'method-owned']];
        $this->afterWrite = function (Operation $operation, array &$state) use ($createRequest, $scenario): void {
            $state['request_id'] = $scenario === 'contradictory_request' ? 'different-request' : $createRequest;
            $state['status'] = match ($scenario) {
                'contradictory_capture' => 'SUCCEEDED',
                'refusal_race' => 'REQUIRES_PAYMENT_METHOD',
                default => 'REQUIRES_CAPTURE',
            };
            $state['captured_amount'] = $scenario === 'contradictory_capture' ? '10.00' : '0.00';
            $state['latest_payment_attempt'] = ['id' => 'attempt-new'];
            if ($scenario === 'lost_response') {
                $this->advance([]);
                throw new RuntimeException('Synthetic lost confirmation after remote authorization.');
            }
        };
        $this->writeAcknowledgement = static function (array $ack) use ($scenario): array {
            if ($scenario === 'missing_attempt') {
                unset($ack['latest_payment_attempt']);
            } elseif ($scenario === 'another_attempt') {
                $ack['latest_payment_attempt'] = ['id' => 'attempt-unrelated'];
            }

            return $ack;
        };
        if ($scenario === 'refusal_race') {
            $this->writeError = [400, 'issuer_declined'];
            $this->beforeRead = function (RequestInterface $request) use ($intent): void {
                if (! str_ends_with($request->getUri()->getPath(), '/payment_attempts/attempt-new')) {
                    return;
                }
                $this->beforeRead = null;
                $this->advance(['status' => 'REQUIRES_CAPTURE', 'latest_payment_attempt' => ['id' => 'later-attempt']]);
                self::assertSame('REQUIRES_CAPTURE', $this->payments->continueIntent($intent)->status);
            };
        }
        try {
            $this->payments->confirmIntent($intent, 'saved-confirm', 'consent-owned');
            self::fail('Prior Create identity falsely confirmed a saved-card write.');
        } catch (AmbiguousOperationException $exception) {
            $operation = Operation::findOrFail($exception->operationId);
        }
        self::assertSame('ambiguous', $operation->status);
        self::assertSame($scenario === 'refusal_race' ? 'REQUIRES_CAPTURE' : 'REQUIRES_PAYMENT_METHOD', $intent->fresh()->status);
        self::assertSame(in_array($scenario, ['lost_response', 'refusal_race'], true) ? null : $intent->remote_id, $operation->remote_id);
        self::assertSame($scenario === 'another_attempt' ? 'attempt-unrelated'
            : (in_array($scenario, ['missing_attempt', 'lost_response', 'refusal_race'], true) ? null : 'attempt-new'), $operation->confirmation_attempt_id);
        $writes = $this->writes();
        try {
            $this->payments->recoverIntent($operation->id);
            self::fail('Ambiguous original write was falsely associated on recovery.');
        } catch (AmbiguousOperationException) {
            self::assertSame($writes, $this->writes());
            self::assertNotNull($operation->fresh()->lock_key);
        }
    }

    public static function unprovenConfirmations(): array
    {
        return [['missing_attempt'], ['foreign_method'], ['another_attempt'], ['lost_response'], ['contradictory_request'],
            ['failed_attempt'], ['challenged_attempt'], ['contradictory_capture'], ['refusal_race']];
    }

    #[DataProvider('compatibleConfirmations')]
    public function test_create_request_echo_and_distinct_ack_attempt_verify_owned_canonical_outcome(
        string $intentStatus,
        string $attemptStatus,
        string $captured,
        bool $paid,
        bool $method = false,
        ?int $httpStatus = null,
    ): void {
        $intent = $this->payments->createIntent('create', 'order', '10', 'USD');
        Instrument::create([...app(Context::class)->attributes(), 'customer_id' => $this->customer->id,
            'remote_id' => 'consent-owned', 'method_id' => 'method-owned', 'status' => 'VERIFIED', 'method_status' => 'CREATED', 'method_type' => 'card',
            'next_triggered_by' => 'merchant', 'merchant_trigger_reason' => 'unscheduled', 'snapshot' => ['consent' => ['updated_at' => '2026-11-11T12:00:00Z']]]);
        $createRequest = $this->state['request_id'];
        $this->attempts['attempt-new'] = ['id' => 'attempt-new', 'payment_intent_id' => 'intent-owned', 'status' => $attemptStatus,
            'captured_amount' => $captured, 'payment_consent_id' => 'consent-owned', 'payment_method' => ['id' => 'method-owned']];
        $this->afterWrite = function (Operation $operation, array &$state) use ($createRequest, $intentStatus, $captured): void {
            $state['request_id'] = $createRequest;
            $state['status'] = $intentStatus;
            $state['captured_amount'] = $captured;
            $state['latest_payment_attempt'] = ['id' => 'attempt-new'];
            if ($intentStatus === 'REQUIRES_CUSTOMER_ACTION') {
                $state['next_action'] = ['type' => 'redirect_iframe', 'method' => 'GET', 'url' => 'https://example.test/method-challenge'];
            }
        };
        if ($httpStatus !== null) {
            $this->writeError = [$httpStatus, 'issuer_declined'];
        }
        try {
            $result = $method
                ? $this->payments->confirmIntentWithMethod($intent, 'saved-confirm', 'method-owned')
                : $this->payments->confirmIntent($intent, 'saved-confirm', 'consent-owned');
            self::assertNull($httpStatus);
            self::assertSame($intentStatus, $result->status);
            self::assertSame($paid, $result->paid());
        } catch (RejectedOperationException $error) {
            self::assertSame(400, $httpStatus);
            self::assertSame('issuer_declined', $error->providerCode);
            self::assertSame(400, $error->httpStatus);
            $rejected = Operation::findOrFail($error->operationId);
            self::assertSame('provider_rejected', $rejected->error_code);
            self::assertSame('issuer_declined', $rejected->provider_error_code);
            self::assertSame(400, $rejected->provider_http_status);
        }
        $operation = Operation::query()->where('action_key', 'saved-confirm')->sole();
        self::assertSame($httpStatus === null ? 'attempt-new' : null, $operation->confirmation_attempt_id);
        self::assertSame($httpStatus === null ? 'succeeded' : 'failed', $operation->status);
        self::assertNull($operation->lock_key);
        $attempt = $this->payments->paymentAttempt($intent);
        self::assertSame($attemptStatus, $attempt?->status);
        self::assertSame($captured, $attempt?->capturedAmount);
        self::assertSame(2, $this->writes());
        if ($method && $intentStatus === 'REQUIRES_CUSTOMER_ACTION') {
            $bootstrap = $this->payments->intentBootstrap($intent);
            self::assertSame('https://example.test/method-challenge', $bootstrap->expose()['next_action']['url']);
            self::assertStringNotContainsString('example.test', json_encode($bootstrap, JSON_THROW_ON_ERROR));
            self::assertStringNotContainsString('example.test', var_export($bootstrap->__debugInfo(), true));
            self::assertArrayNotHasKey('next_action', $bootstrap->intent->snapshot);
            $this->attempts['attempt-new']['status'] = 'PAID';
            $this->advance(['status' => 'SUCCEEDED', 'captured_amount' => '10.00']);
            self::assertTrue($this->payments->continueIntent($intent)->paid());
            self::assertSame(2, $this->writes());
        }
        if ($httpStatus === 400) {
            $this->writeError = null;
            $this->attempts['next-attempt'] = [...$this->attempts['attempt-new'], 'id' => 'next-attempt', 'status' => 'AUTHORIZED'];
            $this->afterWrite = function (Operation $operation, array &$state) use ($createRequest): void {
                $state['request_id'] = $createRequest;
                $state['status'] = 'REQUIRES_CAPTURE';
                $state['latest_payment_attempt'] = ['id' => 'next-attempt'];
            };
            self::assertSame('REQUIRES_CAPTURE', $this->payments->confirmIntent($intent, 'next-confirm', 'consent-owned')->status);
            self::assertSame(3, $this->writes());
        }
    }

    public static function compatibleConfirmations(): array
    {
        return [
            'manual authorization' => ['REQUIRES_CAPTURE', 'AUTHORIZED', '0.00', false],
            'automatic capture before settlement' => ['SUCCEEDED', 'CAPTURE_REQUESTED', '10.00', true],
            'customer-present Method authorization' => ['REQUIRES_CAPTURE', 'AUTHORIZED', '0.00', false, true],
            'customer-present Method challenge' => ['REQUIRES_CUSTOMER_ACTION', 'AUTHENTICATION_REDIRECTED', '0.00', false, true],
            'successful transport with failed attempt' => ['REQUIRES_PAYMENT_METHOD', 'FAILED', '0.00', false],
            'definite issuer refusal with failed attempt' => ['REQUIRES_PAYMENT_METHOD', 'FAILED', '0.00', false, false, 400],
        ];
    }

    public function test_stale_created_method_cannot_bypass_retained_disable_for_customer_present_payment(): void
    {
        $intent = $this->payments->createIntent('create', 'order', '10', 'USD');
        MethodObservation::create([...app(Context::class)->attributes(), 'customer_id' => $this->customer->id,
            'remote_id' => 'method-owned', 'status' => 'DISABLED', 'method_type' => 'card', 'provider_updated_at' => '2026-11-11T12:01:00Z']);
        $writes = $this->writes();
        try {
            $this->payments->confirmIntentWithMethod($intent, 'stale-method-charge', 'method-owned');
            self::fail('A stale CREATED Method erased a known disable.');
        } catch (EvidenceException) {
            self::assertSame($writes, $this->writes());
            self::assertSame('DISABLED', MethodObservation::first()->status);
            self::assertNull(Operation::where('action_key', 'stale-method-charge')->first());
        }
    }

    public function test_customer_present_claim_rechecks_global_method_disable_after_preflight(): void
    {
        $intent = $this->payments->createIntent('create', 'order', '10', 'USD');
        $this->beforeRead = function (): void {
            if (Operation::where('kind', 'intent.confirm')->where('status', 'prepared')->exists()) {
                MethodObservation::query()->where('remote_id', 'method-owned')->update(['status' => 'DISABLED', 'provider_updated_at' => '2026-11-11T12:01:00Z']);
            }
        };
        $writes = $this->writes();
        try {
            $this->payments->confirmIntentWithMethod($intent, 'disabled-before-claim', 'method-owned');
            self::fail('A Method disabled before the claim reached payment confirmation.');
        } catch (EvidenceException) {
            $operation = Operation::where('action_key', 'disabled-before-claim')->firstOrFail();
            self::assertSame($writes, $this->writes());
            self::assertSame('failed', $operation->status);
            self::assertNull($operation->lock_key);
        }
    }

    #[DataProvider('attemptOutcomes')]
    public function test_canonical_latest_and_explicit_attempt_distinguish_prior_failure_from_no_attempt(array $details, string $outcome, string $advice = 'unknown'): void
    {
        $intent = $this->payments->createIntent('create', 'order', '10', 'USD');
        self::assertNull($this->payments->paymentAttempt($intent));
        $this->attempts['attempt-one'] = ['id' => 'attempt-one', 'payment_intent_id' => 'intent-owned', 'currency' => 'USD',
            'payment_method' => ['card' => ['brand' => 'visa']], ...$details];
        $this->advance(['latest_payment_attempt' => ['id' => 'attempt-one', 'status' => 'FAKE_EMBEDDED_STATUS']]);
        $attempt = $this->payments->paymentAttempt($intent);
        self::assertNotNull($attempt);
        self::assertSame('attempt-one', $attempt->id);
        self::assertSame('intent-owned', $attempt->paymentIntentId);
        self::assertSame($details['status'], $attempt->status);
        self::assertSame($outcome, $attempt->outcome());
        self::assertSame($details['merchant_advice_code'] ?? null, $attempt->merchantAdviceCode);
        self::assertSame($advice, $attempt->retryAdvice());
        self::assertSame($details['failure_details']['code'] ?? null, $attempt->declineCode);
        self::assertSame($details['failure_details']['message'] ?? null, $attempt->reason);
        self::assertEquals($attempt, $this->payments->paymentAttempt($intent, 'attempt-one'));
        self::assertSame('REQUIRES_PAYMENT_METHOD', $intent->fresh()->status);
        $this->attempts['attempt-one']['payment_intent_id'] = 'foreign-intent';
        $this->expectException(OwnershipException::class);
        $this->payments->paymentAttempt($intent, 'attempt-one');
    }

    public static function attemptOutcomes(): array
    {
        return [
            'temporary decline' => [['status' => 'FAILED', 'failure_code' => 'provider_unavailable', 'failure_details' => ['code' => 'provider_unavailable', 'message' => 'Issuer unavailable']], 'temporary_decline'],
            'unusable card with Mastercard advice' => [['status' => 'FAILED', 'failure_code' => 'authorization_failed', 'provider_original_response_code' => '54',
                'payment_method' => ['card' => ['brand' => 'mastercard']], 'merchant_advice_code' => '01'], 'unusable_card', 'do_not_retry'],
            'unresolved' => [['status' => 'PENDING_AUTHORIZATION'], 'pending'],
            'new decline' => [['status' => 'FAILED', 'failure_details' => ['code' => 'new_issuer_code', 'message' => 'Unfamiliar failure']], 'failed'],
            'new state' => [['status' => 'NEW_STATE'], 'unrecognized'],
            'issuer temporarily unable' => [['status' => 'FAILED', 'provider_original_response_code' => '51',
                'payment_method' => ['card' => ['brand' => 'mastercard']], 'merchant_advice_code' => '02'], 'temporary_decline', 'retry_later'],
            'issuer says do not try again' => [['status' => 'FAILED', 'provider_original_response_code' => '83',
                'payment_method' => ['card' => ['brand' => 'mastercard']], 'merchant_advice_code' => '03'], 'failed', 'do_not_retry'],
            'issuer advises corrected transaction information' => [['status' => 'FAILED', 'provider_original_response_code' => '39',
                'payment_method' => ['card' => ['brand' => 'mastercard']], 'merchant_advice_code' => '04'], 'failed'],
            'agreement cancelled' => [['status' => 'FAILED', 'provider_original_response_code' => '05',
                'payment_method' => ['card' => ['brand' => 'mastercard']], 'merchant_advice_code' => '21'], 'failed', 'do_not_retry'],
            'undocumented issuer advice' => [['status' => 'FAILED', 'provider_original_response_code' => '05',
                'payment_method' => ['card' => ['brand' => 'mastercard']], 'merchant_advice_code' => '99'], 'failed'],
            'authentication declined' => [['status' => 'FAILED', 'failure_details' => ['code' => 'authentication_declined']], 'failed', 'authentication_required'],
            'risk declined' => [['status' => 'FAILED', 'failure_details' => ['code' => 'risk_declined']], 'failed', 'do_not_retry'],
            'unsupported brand' => [['status' => 'FAILED', 'failure_details' => ['code' => 'card_brand_not_supported']], 'unusable_card', 'do_not_retry'],
        ];
    }

    public function test_timeout_and_unresolved_attempt_keep_the_original_confirmation_without_a_second_charge(): void
    {
        $intent = $this->payments->createIntent('create', 'order', '10', 'USD');
        $this->afterWrite = function (Operation $operation, array &$state): never {
            self::assertSame('intent.confirm', $operation->kind);
            $state['latest_payment_attempt'] = ['id' => 'attempt-original'];
            $this->attempts['attempt-original'] = ['id' => 'attempt-original', 'payment_intent_id' => 'intent-owned', 'currency' => 'USD', 'status' => 'RECEIVED'];
            $this->advance([]);
            throw new RuntimeException('Synthetic lost confirmation response.');
        };
        try {
            $this->payments->confirmIntentWithMethod($intent, 'original', 'method-owned');
            self::fail('The synthetic lost response should retain the original action.');
        } catch (AmbiguousOperationException $error) {
            $operation = Operation::findOrFail($error->operationId);
        }
        $this->afterWrite = null;
        $writes = $this->writes();
        self::assertSame($intent->id, $this->payments->recoverIntent($operation->id)->id);
        self::assertSame('acknowledged', $operation->fresh()->status);
        self::assertSame('pending', $this->payments->paymentAttempt($intent)?->outcome());
        try {
            $this->payments->confirmIntentWithMethod($intent, 'replacement', 'method-owned');
            self::fail('An unresolved payment was charged again.');
        } catch (ConflictException) {
            self::assertSame($writes, $this->writes());
        }
        $this->attempts['attempt-original']['status'] = 'FAILED';
        self::assertSame($intent->id, $this->payments->recoverIntent($operation->id)->id);
        self::assertSame('succeeded', $operation->fresh()->status);
        self::assertSame($writes, $this->writes());
    }

    public function test_previous_failed_attempt_cannot_release_new_confirmation_hold_until_distinct_attempt_is_visible(): void
    {
        $intent = $this->payments->createIntent('create', 'order', '10', 'USD');
        $this->attempts['attempt-old'] = ['id' => 'attempt-old', 'payment_intent_id' => 'intent-owned', 'status' => 'FAILED'];
        $this->advance(['latest_payment_attempt' => ['id' => 'attempt-old']]);
        $this->payments->confirmIntentWithMethod($intent, 'confirmation', 'method-owned');
        $operation = Operation::where('action_key', 'confirmation')->sole();
        self::assertSame(['attempt_id' => 'attempt-old', 'consent_method_id' => null], $operation->confirmation_baseline);
        self::assertSame('acknowledged', $operation->status);
        $writes = $this->writes();
        try {
            $this->payments->confirmIntentWithMethod($intent, 'competing-confirmation', 'method-owned');
            self::fail('A previous failed attempt released the new confirmation hold.');
        } catch (ConflictException) {
            self::assertSame($writes, $this->writes());
        }

        $this->attempts['attempt-new'] = ['id' => 'attempt-new', 'payment_intent_id' => 'intent-owned', 'status' => 'FAILED'];
        $this->state['latest_payment_attempt'] = ['id' => 'attempt-new'];
        try {
            $this->payments->paymentAttempt($intent);
            self::fail('Different attempt identity at the same version was accepted.');
        } catch (EvidenceException) {
            self::assertSame('attempt-old', $intent->fresh()->snapshot['latest_payment_attempt']['id']);
        }
        $this->advance([]);
        self::assertSame($intent->id, $this->payments->recoverIntent($operation->id)->id);
        self::assertSame('succeeded', $operation->fresh()->status);
        self::assertSame('attempt-new', $this->payments->paymentAttempt($intent)?->id);
        self::assertSame($writes, $this->writes());
    }

    public function test_legacy_prepared_consent_command_keeps_its_identity_with_corrected_provider_body(): void
    {
        $intent = $this->payments->createIntent('create', 'order', '10', 'USD');
        Instrument::create([...app(Context::class)->attributes(), 'customer_id' => $this->customer->id,
            'remote_id' => 'consent-owned', 'method_id' => 'method-owned', 'status' => 'VERIFIED', 'method_status' => 'CREATED', 'method_type' => 'card',
            'next_triggered_by' => 'merchant', 'merchant_trigger_reason' => 'unscheduled', 'snapshot' => ['consent' => ['updated_at' => '2026-11-11T12:00:00Z']]]);
        $oldBody = ['payment_consent_id' => 'consent-owned', 'triggered_by' => 'merchant'];
        $legacy = app(Operations::class)->prepare($this->customer, 'legacy', 'intent.confirm',
            ['body' => $oldBody, 'before_captured' => '0.00'], $intent->remote_id, 'customer/'.$this->customer->id, $oldBody);
        $this->afterWrite = function (Operation $operation, array &$state) use ($legacy): void {
            self::assertSame($legacy->id, $operation->id);
            self::assertSame($legacy->request_id, $operation->request_id);
            self::assertSame('method-owned', $operation->confirmation_baseline['consent_method_id']);
            $state['status'] = 'REQUIRES_CAPTURE';
        };
        $confirmed = $this->payments->confirmIntent($intent, 'legacy', 'consent-owned');
        self::assertSame('REQUIRES_CAPTURE', $confirmed->status);
        $request = collect($this->requests)->first(fn (RequestInterface $request) => str_ends_with($request->getUri()->getPath(), '/confirm'));
        $wire = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['payment_consent_id' => 'consent-owned', 'request_id' => $legacy->request_id], $wire);
        self::assertSame($oldBody, $legacy->fresh()->intent['body']);
        $writes = $this->writes();
        self::assertSame($intent->id, $this->payments->confirmIntent($intent, 'legacy', 'consent-owned')->id);
        self::assertSame($writes, $this->writes());
    }

    private function loseCreationResponse(): Operation
    {
        $this->afterWrite = fn () => throw new RuntimeException('synthetic lost response');
        try {
            $this->payments->createIntent('create', 'order', '10', 'USD');
            self::fail('Expected ambiguity.');
        } catch (AmbiguousOperationException $exception) {
            $operation = Operation::findOrFail($exception->operationId);
        } finally {
            $this->afterWrite = null;
        }

        return $operation;
    }

    /** @return list<RequestInterface> */
    private function intentReads(): array
    {
        return array_values(array_filter($this->requests, fn (RequestInterface $request) => $request->getMethod() === 'GET'
            && str_starts_with($request->getUri()->getPath(), '/api/v1/pa/payment_intents')));
    }

    private function writes(): int
    {
        return count(array_filter($this->requests, fn (RequestInterface $request) => $request->getMethod() === 'POST' && ! str_contains($request->getUri()->getPath(), '/authentication/')));
    }

    private function advance(array $changes): void
    {
        $this->state = [...$this->state, ...$changes, 'updated_at' => sprintf('2026-11-11T12:00:%02d.123456789Z', ++$this->version)];
    }
}

class IntentOwner extends Model
{
    protected $table = 'intent_owners';

    public $timestamps = false;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];
}
