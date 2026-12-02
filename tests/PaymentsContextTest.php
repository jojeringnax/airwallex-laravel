<?php

declare(strict_types=1);

namespace Jojeringnax\AirwallexLaravel\Tests;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Jojeringnax\AirwallexLaravel\Exception\AmbiguousOperationException;
use Jojeringnax\AirwallexLaravel\Exception\ConfigurationException;
use Jojeringnax\AirwallexLaravel\Exception\ConflictException;
use Jojeringnax\AirwallexLaravel\Exception\EvidenceException;
use Jojeringnax\AirwallexLaravel\Exception\OwnershipException;
use Jojeringnax\AirwallexLaravel\Payments;
use Jojeringnax\AirwallexLaravel\Payments\Client;
use Jojeringnax\AirwallexLaravel\Payments\Context;
use Jojeringnax\AirwallexLaravel\Payments\Models\Customer;
use Jojeringnax\AirwallexLaravel\Payments\Models\Instrument;
use Jojeringnax\AirwallexLaravel\Payments\Models\MethodObservation;
use Jojeringnax\AirwallexLaravel\Payments\Models\Operation;
use Jojeringnax\AirwallexLaravel\Payments\Operations;
use Jojeringnax\AirwallexLaravel\Tests\Support\FakeHttpClient;
use LogicException;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Symfony\Component\VarDumper\Cloner\VarCloner;
use Symfony\Component\VarDumper\Dumper\CliDumper;

class PaymentsContextTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['airwallex.payments.account_id' => 'account-payments', 'airwallex.payments.client_id' => 'payments-client', 'airwallex.payments.api_key' => 'payments-key']);
        $this->migratePackageFixture();
        Schema::create('payments_owners', fn (Blueprint $table) => $table->string('id')->primary());
    }

    public function test_explicit_account_login_and_customer_creation_preserve_command_and_hide_profile(): void
    {
        $owner = PaymentsOwner::create(['id' => 'owner-one']);
        $http = $this->transport(function (RequestInterface $request): ResponseInterface {
            $body = json_decode((string) $request->getBody(), true);
            self::assertSame(0, DB::transactionLevel());
            $operation = Operation::firstOrFail();
            if ($request->getMethod() === 'POST') {
                self::assertSame('in_flight', $operation->status);
                self::assertSame($operation->request_id, $body['request_id']);
                self::assertSame(Customer::first()->merchant_customer_id, $body['merchant_customer_id']);
            }

            return FakeHttpClient::json(['id' => 'cus-one', ...$operation->intent, 'request_id' => $operation->request_id, 'client_secret' => 'secret-must-stay-private']);
        });
        $payments = Payments::for($owner);
        $customer = $payments->createCustomer('customer-one', ['email' => 'private@example.test']);
        self::assertSame('cus-one', $customer->remote_id);
        self::assertSame('account-payments', $http->requests[0]->getHeaderLine('x-login-as'));
        self::assertSame('payments-client', $http->requests[0]->getHeaderLine('x-client-id'));
        self::assertSame('succeeded', Operation::first()->status);
        self::assertNull(Operation::first()->lock_key);
        self::assertStringNotContainsString('private@example.test', Operation::first()->getRawOriginal('intent'));
        self::assertStringNotContainsString('private@example.test', $customer->toJson());
        self::assertArrayNotHasKey('client_secret', $customer->snapshot);
        if (config('airwallex.migration_profile') === 'payments') {
            self::assertFalse(Schema::hasTable('airwallex_customers'));
        } else {
            self::assertSame(0, \Jojeringnax\AirwallexLaravel\Models\Customer::count());
        }
        self::assertSame($customer->id, $payments->createCustomer('customer-one', ['email' => 'private@example.test'])->id);
        self::assertCount(4, $http->requests); // login, create, canonical, read-only repeat
        $this->expectException(ConflictException::class);
        $payments->createCustomer('customer-one', ['email' => 'different@example.test']);
    }

    public function test_customer_browser_credential_requires_enabled_mapping_and_explicit_disclosure(): void
    {
        $payments = Payments::for(PaymentsOwner::create(['id' => 'owner-one']));
        $unmapped = Payments::for(PaymentsOwner::create(['id' => 'unmapped']));
        $offboardDuringIssuance = false;
        $http = $this->transport(function (RequestInterface $request) use ($payments, &$offboardDuringIssuance): ResponseInterface {
            if ($request->getUri()->getPath() === '/api/v1/pa/customers/cus-one') {
                return FakeHttpClient::json(['id' => 'cus-one', 'merchant_customer_id' => 'member-one']);
            }
            self::assertSame('/api/v1/pa/customers/cus-one/generate_client_secret', $request->getUri()->getPath());
            if ($offboardDuringIssuance) {
                $payments->offboard();
            }

            return FakeHttpClient::json(['client_secret' => 'synthetic-browser-only', 'expired_time' => '2030-01-01T00:00:00Z']);
        });
        $this->expectExceptionWhile(fn () => $unmapped->customerClientSecret(), ConflictException::class);
        self::assertSame([], $http->requests);

        $customer = $payments->linkCustomer('cus-one');
        $storedCustomer = $customer->fresh()->getRawOriginal();
        $credential = $payments->customerClientSecret();
        self::assertSame('account-payments', $http->requests[0]->getHeaderLine('x-login-as'));
        self::assertSame('GET', $http->requests[2]->getMethod());
        self::assertSame('cus-one', $credential->customerId);
        self::assertSame('synthetic-browser-only', $credential->expose()['client_secret']);
        self::assertStringNotContainsString('synthetic-browser-only', json_encode($credential, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('synthetic-browser-only', (new CliDumper)->dump((new VarCloner)->cloneVar($credential), true));
        $this->expectExceptionWhile(fn () => serialize($credential), LogicException::class);
        self::assertSame($storedCustomer, $customer->fresh()->getRawOriginal());
        self::assertSame(0, Operation::count());
        self::assertSame(0, Instrument::count());

        $offboardDuringIssuance = true;
        $this->expectExceptionWhile(fn () => $payments->customerClientSecret(), ConflictException::class);
        $this->expectExceptionWhile(fn () => $payments->customerClientSecret(), ConflictException::class);
        self::assertCount(4, $http->requests);
    }

    public function test_card_setup_reads_exact_pair_and_rejects_foreign_or_unverified_results(): void
    {
        $owner = Payments::for(PaymentsOwner::create(['id' => 'owner-one']));
        $other = Payments::for(PaymentsOwner::create(['id' => 'owner-two']));
        $consent = ['id' => 'cst-one', 'customer_id' => 'cus-one', 'status' => 'REQUIRES_CUSTOMER_ACTION',
            'next_triggered_by' => 'customer', 'updated_at' => '2026-12-01T00:00:00Z',
            'payment_method' => ['id' => 'mtd-one', 'type' => 'card'], 'client_secret' => 'synthetic-consent-secret',
            'metadata' => ['_laravel_setup_key' => 'synthetic-browser-only']];
        $method = ['id' => 'mtd-one', 'customer_id' => 'cus-two', 'status' => 'CREATED', 'type' => 'card',
            'updated_at' => '2026-12-01T00:00:00Z'];
        $http = $this->transport(function (RequestInterface $request) use (&$consent, &$method): ResponseInterface {
            return FakeHttpClient::json(match ($request->getUri()->getPath()) {
                '/api/v1/pa/customers/cus-one' => ['id' => 'cus-one', 'merchant_customer_id' => 'member-one'],
                '/api/v1/pa/customers/cus-two' => ['id' => 'cus-two', 'merchant_customer_id' => 'member-two'],
                '/api/v1/pa/payment_consents/cst-one' => $consent,
                '/api/v1/pa/payment_methods/mtd-one' => $method,
                default => self::fail('Unexpected provider request.'),
            });
        });
        $customer = $owner->linkCustomer('cus-one');
        $other->linkCustomer('cus-two');

        $this->expectExceptionWhile(fn () => $other->completeCardSetup('cst-one', 'mtd-one'), OwnershipException::class);
        $this->expectExceptionWhile(fn () => $owner->completeCardSetup('cst-one', 'mtd-other'), EvidenceException::class);
        $this->expectExceptionWhile(fn () => $owner->completeCardSetup('cst-one', 'mtd-one'), OwnershipException::class);
        self::assertSame(0, MethodObservation::count());
        $method['customer_id'] = 'cus-one';
        $this->expectExceptionWhile(fn () => $owner->completeCardSetup('cst-one', 'mtd-one'), EvidenceException::class);
        self::assertSame(0, Instrument::count());

        $consent['status'] = 'VERIFIED';
        $card = ['brand' => 'visa', 'last4' => '0008', 'expiry_month' => '12', 'expiry_year' => '2030',
            'fingerprint' => 'synthetic-fingerprint', 'issuer_country_code' => 'AU', 'card_type' => 'DEBIT'];
        $method['card'] = [...$card, 'number' => 'synthetic-PAN', 'cvc' => 'synthetic-CVC', 'name' => 'synthetic-cardholder'];
        $instrument = $owner->completeCardSetup('cst-one', 'mtd-one');
        self::assertSame($customer->id, $instrument->customer_id);
        self::assertSame('mtd-one', $instrument->method_id);
        self::assertSame('customer', $instrument->next_triggered_by);
        self::assertNull($instrument->getAttribute('correlation_key'));
        self::assertStringNotContainsString('synthetic-consent-secret', json_encode($instrument->snapshot, JSON_THROW_ON_ERROR));
        self::assertSame($card, $instrument->card());
        self::assertSame($card, $instrument->fresh()->getAttribute('snapshot')['method']['card']);
        self::assertStringNotContainsString('synthetic-fingerprint', $instrument->toJson());
        self::assertStringNotContainsString('synthetic-fingerprint', DB::table($instrument->getTable())->value('snapshot'));
        self::assertSame($instrument->id, $owner->completeCardSetup('cst-one', 'mtd-one')->id);
        self::assertSame(1, Instrument::count());
        self::assertSame(0, Operation::count());
        self::assertSame(0, DB::table('airwallex_payment_instrument_defaults')->count());
        foreach (array_slice($http->requests, 1) as $request) {
            self::assertSame('GET', $request->getMethod());
        }
    }

    public function test_timeout_retains_original_identity_and_blocks_another_creation_key(): void
    {
        $payments = Payments::for(PaymentsOwner::create(['id' => 'owner-one']));
        $http = $this->transport(fn () => throw new RuntimeException('synthetic timeout'));
        try {
            $payments->createCustomer('first');
            self::fail('Expected ambiguity.');
        } catch (AmbiguousOperationException $exception) {
            self::assertSame(Operation::first()->id, $exception->operationId);
        }
        $original = Operation::first();
        foreach (['first', 'replacement'] as $key) {
            try {
                $payments->createCustomer($key);
                self::fail('Unresolved command must remain reserved.');
            } catch (AmbiguousOperationException|ConflictException) {
                self::assertSame($original->request_id, Operation::first()->request_id);
            }
        }
        self::assertCount(3, $http->requests);
        self::assertSame('GET', $http->requests[2]->getMethod());
        self::assertSame(1, Operation::count());
        self::assertSame('ambiguous', $original->fresh()->status);
        self::assertNotNull($original->fresh()->lock_key);
        self::assertNull($original->getAttribute('retry_release'));
    }

    public function test_explicit_link_is_owned_unique_and_can_sync_without_reassigning_merchant_identity(): void
    {
        $payments = Payments::for(PaymentsOwner::create(['id' => 'owner-one']));
        $http = $this->transport(function (RequestInterface $request): ResponseInterface {
            $operation = Operation::first();

            return FakeHttpClient::json(['id' => 'cus-link', 'merchant_customer_id' => 'existing-merchant', 'first_name' => 'Name',
                'request_id' => $request->getMethod() === 'POST' ? $operation?->request_id : 'original-customer-create']);
        });
        $customer = $payments->linkCustomer('cus-link');
        self::assertSame('existing-merchant', $customer->merchant_customer_id);
        self::assertSame($customer->id, $payments->syncCustomer('sync', ['first_name' => 'Name'])->id);
        self::assertSame(['POST', 'GET', 'POST', 'GET'], array_map(fn ($request) => $request->getMethod(), $http->requests));
        $this->expectException(ConflictException::class);
        Payments::for(PaymentsOwner::create(['id' => 'owner-two']))->linkCustomer('cus-link');
    }

    public function test_foreign_account_and_mutable_local_owner_are_rejected(): void
    {
        $payments = Payments::for(PaymentsOwner::create(['id' => 'owner-one']));
        $this->transport(fn () => FakeHttpClient::json(['id' => 'cus-link', 'merchant_customer_id' => 'existing', 'account_id' => 'foreign-account']));
        try {
            $payments->linkCustomer('cus-link');
            self::fail('Foreign account must fail.');
        } catch (OwnershipException) {
            self::assertNull(Customer::first()->remote_id);
        }
        $customer = Customer::first();
        $customer->account_id = 'foreign-account';
        $this->expectException(OwnershipException::class);
        app(Context::class)->assertModel($customer);
    }

    public function test_customer_creation_recovery_uses_merchant_id_and_proves_the_original_request(): void
    {
        $payments = Payments::for(PaymentsOwner::create(['id' => 'owner-one']));
        $this->transport(fn () => throw new RuntimeException('synthetic timeout'));
        try {
            $payments->createCustomer('first');
        } catch (AmbiguousOperationException) {
        }
        $operation = Operation::first();
        $canonical = ['id' => 'recovered', ...$operation->intent, 'request_id' => $operation->request_id];
        $listed = [];
        $http = $this->transport(function (RequestInterface $request) use (&$listed, $canonical, $operation) {
            if ($request->getUri()->getPath() === '/api/v1/pa/customers') {
                parse_str($request->getUri()->getQuery(), $query);
                self::assertSame(['merchant_customer_id' => $operation->intent['merchant_customer_id'], 'page_num' => '0', 'page_size' => '2'], $query);

                return FakeHttpClient::json(['items' => $listed, 'has_more' => false]);
            }
            self::assertSame('/api/v1/pa/customers/recovered', $request->getUri()->getPath());

            return FakeHttpClient::json($canonical);
        });
        foreach (['not_found' => [], 'evidence' => [[...$canonical, 'request_id' => 'different-request']]] as $category => $items) {
            $listed = $items;
            try {
                $payments->recoverCustomer($operation->id);
                self::fail('Unproven discovery attached a Payments customer.');
            } catch (AmbiguousOperationException $error) {
                self::assertSame($category, $error->causeCategory);
            }
            self::assertSame('ambiguous', $operation->fresh()->status);
            self::assertNotNull($operation->fresh()->lock_key);
        }
        $listed = [$canonical];
        $result = $payments->recoverCustomer($operation->id);
        self::assertSame('recovered', $result->remote_id);
        self::assertSame('succeeded', $operation->fresh()->status);
        self::assertNull($operation->fresh()->lock_key);
        self::assertSame('GET', $http->requests[array_key_last($http->requests)]->getMethod());
        self::assertSame($result->id, $payments->recoverCustomer($operation->id, 'recovered')->id);
        $payments->offboard();
        $this->expectException(ConflictException::class);
        $payments->syncCustomer('offboarded-write', ['first_name' => 'Name']);
    }

    public function test_link_between_create_preflight_and_reservation_cannot_create_another_remote_customer(): void
    {
        $owner = PaymentsOwner::create(['id' => 'owner-one']);
        $stale = Customer::create([...app(Context::class)->attributes(), 'billable_type' => $owner->getMorphClass(), 'billable_id' => $owner->id]);
        $http = $this->transport(fn () => FakeHttpClient::json(['id' => 'linked', 'merchant_customer_id' => 'merchant-linked']));
        $payments = Payments::for($owner);
        $payments->linkCustomer('linked');
        try {
            app(Operations::class)->prepare($stale, 'concurrent-create', 'customer.create', []);
            self::fail('Stale mapping must not authorize a new create.');
        } catch (ConflictException) {
            self::assertSame(0, Operation::count());
            self::assertCount(2, $http->requests);
        }
        config(['airwallex.payments.client_id' => null, 'airwallex.payments.api_key' => null]);
        $this->app->forgetInstance(Client::class);
        self::assertSame('linked', $payments->createCustomer('local-only')->remote_id);
        self::assertSame('linked', $payments->customer()->remote_id);
        $this->expectException(ConflictException::class);
        $payments->createCustomer('');
    }

    public function test_missing_local_sdk_configuration_keeps_the_original_command_prepared_until_repair(): void
    {
        $payments = Payments::for(PaymentsOwner::create(['id' => 'owner-one']));
        $http = $this->transport(function (): ResponseInterface {
            $operation = Operation::firstOrFail();

            return FakeHttpClient::json(['id' => 'customer-after-repair', ...$operation->intent, 'request_id' => $operation->request_id]);
        });
        config(['airwallex.payments.api_key' => null]);
        try {
            $payments->createCustomer('repair-original-command');
            self::fail('Missing local SDK credentials reached the mutation claim.');
        } catch (ConfigurationException) {
            $operation = Operation::firstOrFail();
            self::assertSame('prepared', $operation->status);
            self::assertNotNull($operation->lock_key);
            self::assertSame([], $http->requests);
        }
        $requestId = $operation->request_id;
        config(['airwallex.payments.api_key' => 'payments-key']);
        self::assertSame('customer-after-repair', $payments->createCustomer('repair-original-command')->remote_id);
        self::assertSame($requestId, $operation->fresh()->request_id);
        self::assertSame('succeeded', $operation->fresh()->status);
        self::assertCount(1, Operation::all());
        self::assertCount(1, array_filter($http->requests, fn (RequestInterface $request) => $request->getMethod() === 'POST' && str_contains($request->getUri()->getPath(), '/pa/customers/create')));
    }

    private function expectExceptionWhile(Closure $action, string $exceptionClass): void
    {
        try {
            $action();
            self::fail('Expected the operation to be rejected.');
        } catch (\Exception $exception) {
            self::assertInstanceOf($exceptionClass, $exception);
        }
    }

    private function transport(Closure $reply): object
    {
        $http = new class($reply) implements ClientInterface
        {
            public array $requests = [];

            public function __construct(private Closure $reply) {}

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->requests[] = $request;
                if (str_ends_with($request->getUri()->getPath(), '/authentication/login')) {
                    return FakeHttpClient::login();
                }

                return ($this->reply)($request);
            }
        };
        $this->app->instance(ClientInterface::class, $http);
        $this->app->forgetInstance(Client::class);

        return $http;
    }
}

class PaymentsOwner extends Model
{
    protected $table = 'payments_owners';

    public $timestamps = false;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];
}
