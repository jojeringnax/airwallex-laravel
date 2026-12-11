<?php

declare(strict_types=1);

namespace Jojeringnax\AirwallexLaravel\Tests;

use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Jojeringnax\AirwallexLaravel\BillingContext;
use Jojeringnax\AirwallexLaravel\Contracts\InstrumentRevocationHandler;
use Jojeringnax\AirwallexLaravel\Events\PaymentObserved;
use Jojeringnax\AirwallexLaravel\Exception\AmbiguousOperationException;
use Jojeringnax\AirwallexLaravel\Exception\ConfigurationException;
use Jojeringnax\AirwallexLaravel\Exception\ConflictException;
use Jojeringnax\AirwallexLaravel\Exception\EvidenceException;
use Jojeringnax\AirwallexLaravel\Exception\OwnershipException;
use Jojeringnax\AirwallexLaravel\Models\Operation as BillingOperation;
use Jojeringnax\AirwallexLaravel\Payments\BrowserSetup;
use Jojeringnax\AirwallexLaravel\Payments\Client;
use Jojeringnax\AirwallexLaravel\Payments\Context;
use Jojeringnax\AirwallexLaravel\Payments\Instruments;
use Jojeringnax\AirwallexLaravel\Payments\Models\Customer;
use Jojeringnax\AirwallexLaravel\Payments\Models\Instrument;
use Jojeringnax\AirwallexLaravel\Payments\Models\MethodObservation;
use Jojeringnax\AirwallexLaravel\Payments\Models\Operation;
use Jojeringnax\AirwallexLaravel\Payments\Recovery;
use Jojeringnax\AirwallexLaravel\Services\CreationRetries;
use Jojeringnax\AirwallexLaravel\Services\OperationManager;
use Jojeringnax\AirwallexLaravel\Services\RecoveryManager;
use Jojeringnax\AirwallexLaravel\Tests\Support\FakeHttpClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

class PaymentsInstrumentTest extends TestCase
{
    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        config(['airwallex.payments.account_id' => 'account-payments', 'airwallex.payments.client_id' => 'payments-client', 'airwallex.payments.api_key' => 'payments-key']);
        $this->migratePackageFixture();
        $this->customer = Customer::create([...app(Context::class)->attributes(), 'billable_type' => 'instrument_owner', 'billable_id' => 'one', 'remote_id' => 'cus-one', 'merchant_customer_id' => 'merchant-one', 'snapshot' => []]);
    }

    private function consent(array $overrides = []): array
    {
        $consent = array_replace(['id' => 'cst-one', 'customer_id' => 'cus-one', 'status' => 'VERIFIED', 'request_id' => 'synthetic-original',
            'next_triggered_by' => 'merchant', 'merchant_trigger_reason' => 'unscheduled', 'created_at' => '2026-11-01T00:00:00Z', 'updated_at' => '2026-11-11T09:00:00Z',
            'payment_method' => ['id' => 'mtd-one', 'type' => 'card'], 'metadata' => []], $overrides);
        if (($consent['payment_method'] ?? null) === null) {
            unset($consent['payment_method']);
        }

        return $consent;
    }

    private function method(array $overrides = []): array
    {
        return array_replace(['id' => 'mtd-one', 'customer_id' => 'cus-one', 'status' => 'CREATED', 'type' => 'card', 'updated_at' => '2026-11-11T09:00:00Z',
            'card' => ['brand' => 'visa', 'last4' => '0008', 'expiry_month' => '12', 'expiry_year' => '2030',
                'fingerprint' => 'synthetic-fingerprint', 'issuer_country_code' => 'AU', 'card_type' => 'CREDIT']], $overrides);
    }

    private function seedInstrument(): Instrument
    {
        return Instrument::create([...app(Context::class)->attributes(), 'customer_id' => $this->customer->id, 'remote_id' => 'cst-one', 'status' => 'VERIFIED', 'method_id' => 'mtd-one',
            'method_status' => 'CREATED', 'method_type' => 'card', 'next_triggered_by' => 'merchant', 'merchant_trigger_reason' => 'unscheduled', 'snapshot' => [], 'revision' => 0]);
    }

    private function transport(Closure $response): object
    {
        app('cache')->flush();
        $http = new class($response) implements ClientInterface
        {
            public array $requests = [];

            public function __construct(private Closure $response) {}

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->requests[] = $request;
                if (str_ends_with($request->getUri()->getPath(), '/authentication/login')) {
                    return FakeHttpClient::login();
                }

                return ($this->response)($request);
            }
        };
        $this->app->bind(ClientInterface::class, fn () => $http);
        $this->app->forgetInstance(Client::class);

        return $http;
    }

    #[DataProvider('mismatchedOrUnusableReportPairs')]
    public function test_migration_requires_exact_owned_and_usable_pair_before_adoption(array $consent, array $method, string $exception): void
    {
        $default = $this->seedInstrument();
        DB::table('airwallex_payment_instrument_defaults')->insert(['customer_id' => $this->customer->id, 'instrument_id' => $default->id]);
        $remoteConsent = $this->consent(['id' => 'consent-imported', 'payment_method' => ['id' => 'method-imported', 'type' => 'card'], ...$consent]);
        $remoteMethod = $this->method(['id' => 'method-imported', ...$method]);
        $http = $this->transport(fn (RequestInterface $request) => FakeHttpClient::json(str_contains($request->getUri()->getPath(), '/payment_methods/') ? $remoteMethod : $remoteConsent));
        try {
            app(Instruments::class)->adoptVerifiedCard($this->customer, 'consent-imported', 'method-imported');
            self::fail('An ineligible migration report pair was adopted.');
        } catch (OwnershipException|EvidenceException $error) {
            self::assertInstanceOf($exception, $error);
            self::assertSame($default->id, Instrument::sole()->id);
            self::assertSame($default->id, DB::table('airwallex_payment_instrument_defaults')->value('instrument_id'));
            self::assertSame(0, Operation::count());
        }
        $requests = count($http->requests);
        try {
            app(Instruments::class)->verified($this->customer, 'consent-imported');
            self::fail('A failed adoption made an unknown card usable for a charge.');
        } catch (OwnershipException) {
            self::assertCount($requests, $http->requests);
        }
    }

    #[DataProvider('adoptionEntryPoints')]
    public function test_adoption_rejects_method_version_superseded_between_canonical_reads_and_projection(bool $list): void
    {
        $updatedAt = '2026-11-11T09:01:00Z';
        $this->app['events']->listen('eloquent.saved: '.MethodObservation::class, function (MethodObservation $method) use ($updatedAt): void {
            DB::afterCommit(static fn () => MethodObservation::query()->whereKey($method->id)->update(['status' => 'DISABLED', 'provider_updated_at' => $updatedAt]));
        });
        $this->transport(fn (RequestInterface $request) => FakeHttpClient::json(match (true) {
            str_contains($request->getUri()->getPath(), '/payment_methods/') => $this->method(),
            str_ends_with($request->getUri()->getPath(), '/payment_consents') => ['items' => [$this->consent()], 'has_more' => false],
            default => $this->consent(),
        }));

        try {
            $instruments = app(Instruments::class);
            if ($list) {
                $instruments->all($this->customer);
            } else {
                $instruments->adoptVerifiedCard($this->customer, 'cst-one', 'mtd-one');
            }
            self::fail('A stale Method version was adopted after the newer proof committed.');
        } catch (ConflictException) {
            self::assertSame($updatedAt, MethodObservation::sole()->provider_updated_at);
            self::assertSame('DISABLED', MethodObservation::sole()->status);
            self::assertSame(0, Instrument::count());
        }
    }

    public static function adoptionEntryPoints(): array
    {
        return ['explicit pair' => [false], 'list adoption' => [true]];
    }

    public static function mismatchedOrUnusableReportPairs(): array
    {
        return [
            'different method' => [['payment_method' => ['id' => 'method-other', 'type' => 'card']], [], EvidenceException::class],
            'unverified' => [['status' => 'REQUIRES_PAYMENT_METHOD'], [], EvidenceException::class],
            'customer-triggered' => [['next_triggered_by' => 'customer'], [], EvidenceException::class],
            'scheduled merchant use' => [['merchant_trigger_reason' => 'scheduled'], [], EvidenceException::class],
            'foreign merchant account' => [['account_id' => 'other-account'], [], OwnershipException::class],
            'foreign consent customer' => [['customer_id' => 'cus-other'], [], OwnershipException::class],
            'foreign method customer' => [[], ['customer_id' => 'cus-other'], OwnershipException::class],
            'disabled method' => [[], ['status' => 'DISABLED'], EvidenceException::class],
            'non-card' => [['payment_method' => ['id' => 'method-imported', 'type' => 'googlepay']], ['type' => 'googlepay'], EvidenceException::class],
        ];
    }

    public function test_create_only_secret_is_ephemeral_and_same_key_recovery_reads_without_recreating_setup(): void
    {
        $http = $this->transport(function (RequestInterface $request): ResponseInterface {
            self::assertSame(0, DB::transactionLevel());
            $operation = Operation::firstOrFail();
            $response = $this->consent([...$operation->intent, 'request_id' => $operation->request_id, 'status' => 'REQUIRES_PAYMENT_METHOD', 'payment_method' => null]);
            if ($request->getMethod() === 'POST') {
                self::assertSame('in_flight', $operation->status);
                $response['client_secret'] = 'SYNTHETIC-SECRET-NEVER-PERSIST';
            }

            return FakeHttpClient::json($response);
        });
        $setup = app(Instruments::class)->createSetup($this->customer, 'setup-command');
        self::assertInstanceOf(BrowserSetup::class, $setup);
        self::assertTrue($setup->hasClientSecret());
        self::assertSame('SYNTHETIC-SECRET-NEVER-PERSIST', $setup->expose()['client_secret']);
        self::assertStringNotContainsString('SYNTHETIC-SECRET', json_encode($setup, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('SYNTHETIC-SECRET', print_r($setup, true));
        self::assertStringNotContainsString('SYNTHETIC-SECRET', DB::table('airwallex_payment_instruments')->value('snapshot'));
        self::assertStringNotContainsString('SYNTHETIC-SECRET', DB::table('airwallex_payment_operations')->value('intent'));
        self::assertSame('succeeded', Operation::first()->status);
        $again = app(Instruments::class)->createSetup($this->customer, 'setup-command');
        self::assertSame($setup->instrument->id, $again->instrument->id);
        self::assertFalse($again->hasClientSecret());
        self::assertSame(1, count(array_filter($http->requests, fn ($request) => str_ends_with($request->getUri()->getPath(), '/create'))));
        $this->expectException(ConflictException::class);
        $again->expose();
    }

    public function test_forged_callback_and_foreign_customer_account_or_method_never_change_mapping(): void
    {
        $instrument = $this->seedInstrument();
        $cases = [[$this->consent(['customer_id' => 'cus-foreign']), $this->method()],
            [$this->consent(['account_id' => 'foreign']), $this->method()],
            [$this->consent(), $this->method(['customer_id' => 'cus-foreign'])]];
        foreach ($cases as [$consent, $method]) {
            $this->transport(fn (RequestInterface $request) => FakeHttpClient::json(str_contains($request->getUri()->getPath(), '/payment_methods/') ? $method : $consent));
            try {
                app(Instruments::class)->complete($this->customer, 'cst-one');
                self::fail('Foreign canonical instrument was accepted.');
            } catch (OwnershipException) {
                self::assertSame(0, $instrument->fresh()->revision);
                self::assertSame('mtd-one', $instrument->fresh()->method_id);
            }
        }
        $http = $this->transport(fn () => throw new RuntimeException('No request expected'));
        try {
            app(Instruments::class)->complete($this->customer, 'cst-forged');
            self::fail('Unknown callback created an association.');
        } catch (OwnershipException) {
            self::assertSame([], $http->requests);
            self::assertSame(1, Instrument::count());
        }
        try {
            app(Instruments::class)->verify($this->customer, 'raw-card', 'cst-one', 'mtd-one', ['card' => ['number' => 'SYNTHETIC-RAW-CARD', 'cvc' => 'SYNTHETIC-CVC']]);
            self::fail('Raw card input entered a durable intent.');
        } catch (ConflictException) {
            self::assertSame(0, Operation::count());
            self::assertSame([], $http->requests);
        }
    }

    public function test_duplicate_completion_and_default_use_canonical_card_state_without_financial_mutations(): void
    {
        $instrument = $this->seedInstrument();
        self::assertNull($instrument->card()['fingerprint']);
        $status = 'VERIFIED';
        $http = $this->transport(fn (RequestInterface $request) => FakeHttpClient::json(str_contains($request->getUri()->getPath(), '/payment_methods/') ? $this->method() : $this->consent(['status' => $status])));
        self::assertSame($this->method()['card'], app(Instruments::class)->complete($this->customer, 'cst-one')->card());
        app(Instruments::class)->setDefault($this->customer, $instrument);
        foreach ([1, 2] as $repeat) {
            self::assertSame($instrument->id, app(Instruments::class)->verified($this->customer, 'cst-one')->id);
        }
        self::assertSame($instrument->id, app(Instruments::class)->default($this->customer)->id);
        self::assertSame(['POST', 'GET'], array_values(array_unique(array_map(fn ($request) => $request->getMethod(), $http->requests))));
        self::assertSame(0, Operation::count());
        // Fresh local reservation checks are DB-only and reject local revocation.
        $instrument->refresh()->update(['revoked_at' => now()->utc()]);
        $count = count($http->requests);
        try {
            DB::transaction(fn () => app(Instruments::class)->assertUsableReservation($this->customer, 'cst-one'));
            self::fail('Locally revoked consent was reserved.');
        } catch (EvidenceException) {
            self::assertCount($count, $http->requests);
        }
    }

    public function test_ambiguous_verification_never_replays_and_recovers_only_canonical_original_request(): void
    {
        $this->seedInstrument();
        $remote = $this->consent(['status' => 'REQUIRES_PAYMENT_METHOD']);
        $timeout = true;
        $http = $this->transport(function (RequestInterface $request) use (&$remote, &$timeout): ResponseInterface {
            if ($request->getMethod() === 'POST') {
                if ($timeout) {
                    throw new RuntimeException('Synthetic verification timeout');
                }
            }

            return FakeHttpClient::json(str_contains($request->getUri()->getPath(), '/payment_methods/') ? $this->method() : $remote);
        });
        try {
            app(Instruments::class)->verify($this->customer, 'verify-command', 'cst-one', 'mtd-one');
            self::fail('Expected uncertain verification.');
        } catch (AmbiguousOperationException) {
            self::assertSame('ambiguous', Operation::first()->status);
        }
        $original = Operation::first();
        $count = count($http->requests);
        try {
            app(Instruments::class)->createSetup($this->customer, 'replacement-setup');
            self::fail('An unresolved verification permitted a competing customer action.');
        } catch (ConflictException) {
            self::assertCount($count, $http->requests);
            self::assertSame(1, Operation::count());
        }
        try {
            app(Instruments::class)->verify($this->customer, 'verify-command', 'cst-one', 'mtd-one');
            self::fail('Uncorrelated state proved verification.');
        } catch (AmbiguousOperationException) {
            self::assertSame($original->request_id, Operation::first()->request_id);
        }
        $remote = $this->consent(['status' => 'REQUIRES_CUSTOMER_ACTION', 'updated_at' => '2026-11-11T09:01:00Z', 'request_id' => $original->request_id]);
        $setup = app(Instruments::class)->verify($this->customer, 'verify-command', 'cst-one', 'mtd-one');
        self::assertSame('REQUIRES_CUSTOMER_ACTION', $setup->instrument->status);
        self::assertSame('succeeded', Operation::first()->status);
        self::assertSame(1, count(array_filter($http->requests, fn ($request) => str_ends_with($request->getUri()->getPath(), '/verify'))));
    }

    #[DataProvider('disableResponses')]
    public function test_disable_clears_default_and_canonical_terminal_state_resolves_original_write(bool $loseResponse): void
    {
        $instrument = $this->seedInstrument();
        $handler = new RecordingInstrumentRevocation;
        app()->instance(RecordingInstrumentRevocation::class, $handler);
        config(['airwallex.payments.events.instrument_revoked_handler' => RecordingInstrumentRevocation::class]);
        $terminal = false;
        $http = $this->transport(function (RequestInterface $request) use (&$terminal, $loseResponse): ResponseInterface {
            if ($request->getMethod() === 'POST') {
                if ($loseResponse) {
                    throw new RuntimeException('Synthetic disable timeout');
                }
                $terminal = true;
            }

            return FakeHttpClient::json(str_contains($request->getUri()->getPath(), '/payment_methods/') ? $this->method() : $this->consent([
                'request_id' => 'original-consent-create',
                ...($terminal ? ['status' => 'DISABLED', 'updated_at' => '2026-11-11T09:01:00Z'] : []),
            ]));
        });
        app(Instruments::class)->setDefault($this->customer, $instrument);
        try {
            $disabled = app(Instruments::class)->disable($this->customer, 'disable-command', 'cst-one');
            self::assertFalse($loseResponse);
            self::assertSame('DISABLED', $disabled->status);
        } catch (AmbiguousOperationException) {
            self::assertTrue($loseResponse);
        }
        self::assertNull(DB::table('airwallex_payment_instrument_defaults')->value('instrument_id'));
        app(Instruments::class)->complete($this->customer, 'cst-one');
        self::assertNotNull($instrument->fresh()->revoked_at);
        self::assertCount($loseResponse ? 1 : 2, $handler->events);
        self::assertSame($instrument->id, $handler->events[0]->resourceId);
        self::assertNotNull($handler->events[0]->payload['revoked_at']);
        if (config('airwallex.migration_profile') === 'payments') {
            self::assertFalse(Schema::hasTable('airwallex_operations'));
        } else {
            self::assertSame(0, BillingOperation::count());
        }
        $operation = Operation::sole();
        $terminal = true;
        self::assertSame('DISABLED', app(Instruments::class)->recover($operation)->status);
        self::assertSame('succeeded', $operation->fresh()->status);
        self::assertNull($operation->fresh()->lock_key);
        self::assertSame(1, count(array_filter($http->requests, fn ($request) => str_ends_with($request->getUri()->getPath(), '/disable'))));
        $this->expectException(EvidenceException::class);
        app(Instruments::class)->verified($this->customer, 'cst-one');
    }

    public static function disableResponses(): array
    {
        return ['response received' => [false], 'response lost' => [true]];
    }

    #[DataProvider('disableResponses')]
    public function test_method_disable_revokes_all_links_and_recovers_the_original_write(bool $loseResponse): void
    {
        $instruments = app(Instruments::class);
        $first = $this->seedInstrument();
        $second = $first->replicate(['revision']);
        $second->forceFill(['remote_id' => 'cst-two', 'revision' => 0])->save();
        $unrelated = $first->replicate(['revision']);
        $unrelated->forceFill(['remote_id' => 'cst-other', 'method_id' => 'mtd-other', 'revision' => 0])->save();
        DB::table('airwallex_payment_instrument_defaults')->insert(['customer_id' => $this->customer->id, 'instrument_id' => $first->id]);
        $remote = $this->method();
        $disabled = $this->method(['status' => 'DISABLED', 'updated_at' => '2026-11-11T09:01:00Z']);
        unset($disabled['customer_id']);
        $http = $this->transport(function (RequestInterface $request) use (&$remote, $disabled, $loseResponse, $first, $second, $unrelated): ResponseInterface {
            $path = $request->getUri()->getPath();
            if ($request->getMethod() === 'POST') {
                self::assertSame('/api/v1/pa/payment_methods/mtd-one/disable', $path);
                $operation = Operation::sole();
                self::assertSame(['request_id' => $operation->request_id], json_decode((string) $request->getBody(), true));
                self::assertSame('in_flight', $operation->status);
                self::assertNotNull($first->fresh()->revoked_at);
                self::assertNotNull($second->fresh()->revoked_at);
                self::assertNull($unrelated->fresh()->revoked_at);
                self::assertNull(DB::table('airwallex_payment_instrument_defaults')->value('instrument_id'));
                if ($loseResponse) {
                    throw new RuntimeException('Synthetic Method disable timeout');
                }
                $remote = $disabled;
            } elseif (! str_contains($path, '/payment_methods/')) {
                return FakeHttpClient::json($this->consent());
            }

            return FakeHttpClient::json($remote);
        });
        if (! is_callable([app(Client::class)->sdk->payments()->paymentMethods(), 'disable'])) {
            try {
                $instruments->disableMethod($this->customer, 'disable-method', 'mtd-one');
                self::fail('An unsupported SDK started a Method disable.');
            } catch (ConfigurationException $error) {
                self::assertStringContainsString('SDK v0.3.1', $error->getMessage());
            }
            self::assertSame(0, Operation::count());
            self::assertCount(0, $http->requests);
            self::assertNull($first->fresh()->revoked_at);

            return;
        }
        try {
            $instruments->disableMethod($this->customer, 'disable-method', 'mtd-one');
            self::assertFalse($loseResponse);
        } catch (AmbiguousOperationException $error) {
            self::assertTrue($loseResponse);
            self::assertSame(Operation::sole()->id, $error->operationId);
        }
        $operation = Operation::sole();
        if ($loseResponse) {
            self::assertSame('ambiguous', $operation->status);
            self::assertNotNull($operation->lock_key);
            try {
                $instruments->disableMethod($this->customer, 'disable-method', 'mtd-one');
                self::fail('A still-created Method resolved a lost response.');
            } catch (AmbiguousOperationException $error) {
                self::assertSame($operation->id, $error->operationId);
                self::assertNotNull($operation->fresh()->lock_key);
            }
            $remote = $disabled;
            self::assertTrue(app(Recovery::class)->process('operation', $operation, 'mtd-one'));
        }
        $instruments->disableMethod($this->customer, 'disable-method', 'mtd-one');
        self::assertSame('succeeded', $operation->fresh()->status);
        self::assertSame('mtd-one', $operation->fresh()->remote_id);
        self::assertNull($operation->fresh()->lock_key);
        self::assertSame($operation->request_id, $operation->fresh()->request_id);
        self::assertSame(['VERIFIED', 'VERIFIED'], [$first->fresh()->status, $second->fresh()->status]);
        self::assertSame(['DISABLED', 'DISABLED'], [$first->fresh()->method_status, $second->fresh()->method_status]);
        self::assertSame('CREATED', $unrelated->fresh()->method_status);
        self::assertCount(3, Instrument::all());
        self::assertCount(1, array_filter($http->requests, fn (RequestInterface $request) => str_ends_with($request->getUri()->getPath(), '/disable')));
        $this->expectException(EvidenceException::class);
        $instruments->verified($this->customer, 'cst-one');
    }

    #[DataProvider('unownedMethods')]
    public function test_method_disable_rejects_unproven_canonical_ownership_before_claiming(array $remoteMethod): void
    {
        $instrument = $this->seedInstrument();
        $http = $this->transport(fn (RequestInterface $request) => FakeHttpClient::json($this->method($remoteMethod)));
        if (! is_callable([app(Client::class)->sdk->payments()->paymentMethods(), 'disable'])) {
            $this->markTestSkipped('Method disable is unavailable before SDK v0.3.1.');
        }
        try {
            app(Instruments::class)->disableMethod($this->customer, 'disable-foreign', 'mtd-one');
            self::fail('A foreign Method was accepted.');
        } catch (OwnershipException) {
            $operation = Operation::sole();
            self::assertSame('failed', $operation->status);
            self::assertNull($operation->lock_key);
            self::assertNull($instrument->fresh()->revoked_at);
            self::assertSame(0, MethodObservation::count());
            self::assertCount(0, array_filter($http->requests, fn (RequestInterface $request) => str_ends_with($request->getUri()->getPath(), '/disable')));
        }
    }

    public static function unownedMethods(): array
    {
        return [
            'foreign Customer' => [['customer_id' => 'cus-foreign']],
            'detached without retained proof' => [['customer_id' => null, 'status' => 'DISABLED']],
        ];
    }

    #[DataProvider('acknowledgedConsentActions')]
    public function test_same_target_consent_acknowledgement_resolves_with_an_earlier_request_id(string $action, string $methodType): void
    {
        $instruments = app(Instruments::class);
        $remote = $this->consent(['status' => 'REQUIRES_PAYMENT_METHOD', 'payment_method' => ['id' => 'mtd-one', 'type' => $methodType]]);
        $http = $this->transport(function (RequestInterface $request) use (&$remote, $methodType): ResponseInterface {
            if ($request->getMethod() === 'POST') {
                $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
                $remote = [...$remote, 'status' => 'VERIFIED', 'updated_at' => '2026-11-11T09:01:00Z', 'metadata' => $body['metadata'] ?? []];

                return FakeHttpClient::json([...$remote, 'request_id' => $body['request_id']]);
            }

            return FakeHttpClient::json(str_contains($request->getUri()->getPath(), '/payment_methods/') ? $this->method(['type' => $methodType]) : $remote);
        });
        $this->seedInstrument();
        $result = match ($action) {
            'verify' => $instruments->verify($this->customer, 'action', 'cst-one', 'mtd-one')->instrument,
            'continue' => $instruments->continueVerification($this->customer, 'action', 'cst-one', ['type' => 'verify_micro_deposits', 'micro_deposit' => ['amounts' => ['0.01', '0.02']]])->instrument,
            'update' => $instruments->update($this->customer, 'action', 'cst-one', ['example' => 'saved']),
        };
        $operation = Operation::sole();
        self::assertSame('VERIFIED', $result->status);
        self::assertSame('succeeded', $operation->status);
        self::assertNull($operation->lock_key);
        self::assertSame(1, count(array_filter($http->requests, fn (RequestInterface $request) => $request->getMethod() === 'POST'
            && ! str_ends_with($request->getUri()->getPath(), '/login'))));
    }

    public static function acknowledgedConsentActions(): array
    {
        return [
            'tokenized card verification' => ['verify', 'card'],
            'microdeposit continuation' => ['continue', 'bacs_direct_debit'],
            'metadata update' => ['update', 'card'],
        ];
    }

    public function test_late_observation_cannot_replace_a_newer_projection_or_racing_revision(): void
    {
        $instrument = $this->seedInstrument();
        $remote = $this->consent();
        $this->transport(fn (RequestInterface $request) => FakeHttpClient::json(str_contains($request->getUri()->getPath(), '/payment_methods/') ? $this->method() : $remote));
        app(Instruments::class)->complete($this->customer, 'cst-one');
        $this->transport(fn (RequestInterface $request) => FakeHttpClient::json(str_contains($request->getUri()->getPath(), '/payment_methods/') ? $this->method() : $this->consent(['status' => 'DISABLED', 'updated_at' => '2026-11-11T08:00:00Z'])));
        try {
            app(Instruments::class)->complete($this->customer, 'cst-one');
            self::fail('Stale consent supplied fresh eligibility proof.');
        } catch (EvidenceException) {
            self::assertSame('VERIFIED', $instrument->fresh()->status);
        }
        $this->transport(function (RequestInterface $request) use ($instrument, $remote): ResponseInterface {
            if (str_contains($request->getUri()->getPath(), '/payment_consents/')) {
                Instrument::query()->whereKey($instrument->id)->increment('revision');
            }

            return FakeHttpClient::json(str_contains($request->getUri()->getPath(), '/payment_methods/') ? $this->method() : $remote);
        });
        $this->expectException(ConflictException::class);
        app(Instruments::class)->complete($this->customer, 'cst-one');
    }

    public function test_unknown_setup_creation_recovers_with_owned_marker_without_reissuing_create_or_secret(): void
    {
        $failed = true;
        $http = $this->transport(function (RequestInterface $request) use (&$failed): ResponseInterface {
            if ($request->getMethod() === 'POST' && $failed) {
                throw new RuntimeException('Synthetic timeout before response identity');
            }
            $operation = Operation::firstOrFail();

            return FakeHttpClient::json($this->consent([...$operation->intent, 'request_id' => $operation->request_id]));
        });
        try {
            app(Instruments::class)->createSetup($this->customer, 'lost-setup');
            self::fail('Expected unknown setup outcome.');
        } catch (AmbiguousOperationException) {
            self::assertNull(Operation::first()->remote_id);
            self::assertSame(0, Instrument::count());
        }
        // Canonical method read is distinct from consent metadata retrieval.
        $this->transport(function (RequestInterface $request): ResponseInterface {
            $operation = Operation::firstOrFail();

            return FakeHttpClient::json(str_contains($request->getUri()->getPath(), '/payment_methods/') ? $this->method() : $this->consent([...$operation->intent, 'request_id' => $operation->request_id]));
        });
        $instrument = app(Instruments::class)->recover(Operation::first(), 'cst-one');
        self::assertSame('cst-one', $instrument->remote_id);
        self::assertSame('succeeded', Operation::first()->status);
        self::assertSame('cst-one', Operation::first()->remote_id);
        self::assertSame(1, count(array_filter($http->requests, fn ($request) => str_ends_with($request->getUri()->getPath(), '/create'))));
    }

    public function test_all_consents_uses_all_customer_scoped_pages_and_rejects_repeated_identity_before_adoption(): void
    {
        $page = 0;
        $this->transport(function (RequestInterface $request) use (&$page): ResponseInterface {
            if (str_ends_with($request->getUri()->getPath(), '/payment_consents')) {
                parse_str($request->getUri()->getQuery(), $query);
                self::assertSame('cus-one', $query['customer_id']);
                self::assertSame((string) $page, $query['page_num']);
                $id = $page++ === 0 ? 'cst-one' : 'cst-two';

                return FakeHttpClient::json(['items' => [$this->consent(['id' => $id])], 'has_more' => $page === 1]);
            }

            return FakeHttpClient::json(str_contains($request->getUri()->getPath(), '/payment_methods/') ? $this->method() : $this->consent(['id' => basename($request->getUri()->getPath())]));
        });
        $cards = app(Instruments::class)->all($this->customer);
        self::assertCount(2, $cards);
        self::assertSame([$this->method()['card'], $this->method()['card']], $cards->map(fn (Instrument $instrument) => $instrument->card())->all());
        self::assertSame(2, Instrument::count());
        $this->transport(fn () => FakeHttpClient::json(['items' => [$this->consent(['id' => 'cst-new'])], 'has_more' => true]));
        try {
            app(Instruments::class)->all($this->customer);
            self::fail('A repeated list page published partial instruments.');
        } catch (OwnershipException) {
            self::assertSame(2, Instrument::count());
        }
    }

    public function test_equal_consent_version_cannot_change_method_or_upgrade_merchant_eligibility_and_missing_version_fails(): void
    {
        $this->seedInstrument();
        $remote = $this->consent(['next_triggered_by' => 'customer']);
        $this->transport(fn (RequestInterface $request) => FakeHttpClient::json(str_contains($request->getUri()->getPath(), '/payment_methods/') ? $this->method() : $remote));
        app(Instruments::class)->complete($this->customer, 'cst-one');
        foreach ([$this->consent(), $this->consent(['next_triggered_by' => 'customer', 'payment_method' => ['id' => 'mtd-other', 'type' => 'card']])] as $changed) {
            $this->transport(fn (RequestInterface $request) => FakeHttpClient::json(str_contains($request->getUri()->getPath(), '/payment_methods/') ? $this->method(['id' => $changed['payment_method']['id']]) : $changed));
            try {
                app(Instruments::class)->verified($this->customer, 'cst-one');
                self::fail('Equal-version eligibility changed.');
            } catch (EvidenceException) {
                self::assertSame('customer', Instrument::first()->next_triggered_by);
                self::assertSame('mtd-one', Instrument::first()->method_id);
            }
        }
        $this->transport(fn (RequestInterface $request) => FakeHttpClient::json(str_contains($request->getUri()->getPath(), '/payment_methods/') ? array_diff_key($this->method(), ['updated_at' => true]) : $remote));
        $this->expectException(EvidenceException::class);
        app(Instruments::class)->complete($this->customer, 'cst-one');
    }

    public function test_fresh_method_disable_survives_stale_consent_and_older_method_cannot_restore_eligibility(): void
    {
        $instrument = $this->seedInstrument();
        $this->transport(fn (RequestInterface $request) => FakeHttpClient::json(str_contains($request->getUri()->getPath(), '/payment_methods/') ? $this->method() : $this->consent()));
        app(Instruments::class)->complete($this->customer, 'cst-one');
        $disabled = $this->method(['status' => 'DISABLED', 'updated_at' => '2026-11-11T09:01:00Z']);
        $this->transport(fn (RequestInterface $request) => FakeHttpClient::json(str_contains($request->getUri()->getPath(), '/payment_methods/') ? $disabled : $this->consent(['updated_at' => '2026-11-11T08:00:00Z'])));
        try {
            app(Instruments::class)->verified($this->customer, 'cst-one');
            self::fail('Stale consent returned retained CREATED method eligibility.');
        } catch (EvidenceException) {
            self::assertSame('CREATED', $instrument->fresh()->method_status);
            self::assertSame('DISABLED', MethodObservation::first()->status);
        }
        $this->transport(fn (RequestInterface $request) => FakeHttpClient::json(str_contains($request->getUri()->getPath(), '/payment_methods/') ? $this->method() : $this->consent()));
        try {
            app(Instruments::class)->verified($this->customer, 'cst-one');
            self::fail('Discarded Consent proof erased independently observed Method disable.');
        } catch (EvidenceException) {
            self::assertSame('DISABLED', MethodObservation::first()->status);
        }
        $this->transport(fn (RequestInterface $request) => FakeHttpClient::json(str_contains($request->getUri()->getPath(), '/payment_methods/') ? $disabled : $this->consent()));
        app(Instruments::class)->complete($this->customer, 'cst-one');
        self::assertSame('DISABLED', $instrument->fresh()->method_status);
        $this->transport(fn (RequestInterface $request) => FakeHttpClient::json(str_contains($request->getUri()->getPath(), '/payment_methods/') ? $this->method() : $this->consent()));
        try {
            app(Instruments::class)->verified($this->customer, 'cst-one');
            self::fail('Older CREATED method overwrote known disable.');
        } catch (EvidenceException) {
            self::assertSame('DISABLED', $instrument->fresh()->method_status);
        }
    }

    #[Group('requires-airwallex-billing')]
    public function test_billing_source_bridge_requires_same_collector_account_even_when_opaque_method_id_matches(): void
    {
        $this->seedInstrument();
        $billing = \Jojeringnax\AirwallexLaravel\Models\Customer::create(['environment' => 'sandbox', 'organization_id' => 'org-test', 'billable_type' => 'instrument_owner', 'billable_id' => 'one', 'remote_id' => 'billing-one']);
        $this->transport(function (RequestInterface $request): ResponseInterface {
            $path = $request->getUri()->getPath();
            if (str_contains($path, '/billing/payment_sources/')) {
                return FakeHttpClient::json(['id' => 'source-one', 'billing_customer_id' => 'billing-one', 'linked_payment_account_id' => 'collector-test', 'external_id' => 'mtd-one', 'created_at' => '2026-11-01T00:00:00Z', 'updated_at' => '2026-11-11T09:00:00Z']);
            }

            return FakeHttpClient::json(str_contains($path, '/payment_methods/') ? $this->method() : $this->consent());
        });
        try {
            app(Instruments::class)->createBillingSource($this->customer, 'cst-one', $billing, 'foreign-collector-source');
            self::fail('A foreign collector created a source.');
        } catch (OwnershipException) {
            self::assertSame(0, BillingOperation::count());
        }
        $this->expectException(OwnershipException::class);
        app(Instruments::class)->billingSource($this->customer, 'cst-one', $billing, 'source-one');
    }

    #[DataProvider('sourceClaimChanges')]
    #[Group('requires-airwallex-billing')]
    public function test_source_creation_and_same_key_reads_retain_the_owned_method_after_local_revocation(bool $changeAtClaim): void
    {
        $instrument = $this->seedInstrument();
        config(['airwallex.linked_payment_account_id' => 'account-payments']);
        $billing = \Jojeringnax\AirwallexLaravel\Models\Customer::create(['environment' => 'sandbox', 'organization_id' => 'org-test', 'billable_type' => 'instrument_owner', 'billable_id' => 'one', 'remote_id' => 'billing-one']);
        $source = [];
        $http = $this->transport(function (RequestInterface $request) use (&$source): ResponseInterface {
            if (str_contains($request->getUri()->getPath(), '/billing/payment_sources/')) {
                if ($request->getMethod() === 'POST') {
                    self::assertSame('in_flight', BillingOperation::sole()->status);
                    self::assertSame(0, DB::transactionLevel());
                    $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
                    self::assertSame('mtd-one', $body['external_id']);
                    self::assertSame('account-payments', $body['linked_payment_account_id']);
                    self::assertSame(BillingOperation::sole()->request_id, $body['request_id']);
                    $source = ['id' => 'source-one', ...$body, 'created_at' => '2026-11-01T00:00:00Z', 'updated_at' => '2026-11-11T09:00:00Z'];
                }

                return FakeHttpClient::json($source);
            }

            return FakeHttpClient::json(str_contains($request->getUri()->getPath(), '/payment_methods/') ? $this->method() : $this->consent());
        });
        if ($changeAtClaim) {
            app()->instance(OperationManager::class, new class(app(BillingContext::class), $instrument) extends OperationManager
            {
                public function __construct(BillingContext $context, private Instrument $instrument)
                {
                    parent::__construct($context);
                }

                public function execute(BillingOperation $operation, Closure $write, Closure $confirm): mixed
                {
                    return parent::execute($operation, function () use ($write): array {
                        MethodObservation::create([...app(Context::class)->attributes(), 'customer_id' => $this->instrument->customer_id,
                            'remote_id' => 'mtd-replacement', 'status' => 'CREATED', 'method_type' => 'card', 'provider_updated_at' => '2026-11-11T09:01:00Z']);
                        $this->instrument->refresh()->update(['method_id' => 'mtd-replacement']);

                        return $write();
                    }, $confirm);
                }
            });
            try {
                app(Instruments::class)->createBillingSource($this->customer, 'cst-one', $billing, 'source-command');
                self::fail('The source dispatched a Method that changed after canonical preflight.');
            } catch (AmbiguousOperationException) {
                self::assertSame('ambiguous', BillingOperation::sole()->status);
                self::assertCount(0, array_filter($http->requests, fn ($request) => $request->getMethod() === 'POST' && str_ends_with($request->getUri()->getPath(), '/payment_sources/create')));
            }

            return;
        }
        $service = app(Instruments::class);
        self::assertSame('source-one', $service->createBillingSource($this->customer, 'cst-one', $billing, 'source-command')->id);
        self::assertSame('succeeded', BillingOperation::sole()->status);
        try {
            $service->createBillingSource($this->customer, 'different-consent', $billing, 'source-command');
            self::fail('An action key changed its original consent.');
        } catch (ConflictException) {
            self::assertSame(1, BillingOperation::count());
        }
        $instrument->refresh()->update(['revoked_at' => now()->utc()]);
        self::assertSame('source-one', $service->createBillingSource($this->customer, 'cst-one', $billing, 'source-command')->id);
        try {
            $service->createBillingSource($this->customer, 'cst-one', $billing, 'new-source-command');
            self::fail('A revoked instrument created a new source.');
        } catch (EvidenceException) {
            self::assertSame(1, BillingOperation::count());
        }
        self::assertCount(1, array_filter($http->requests, fn ($request) => $request->getMethod() === 'POST' && str_ends_with($request->getUri()->getPath(), '/payment_sources/create')));
    }

    public static function sourceClaimChanges(): array
    {
        return [[false], [true]];
    }

    #[DataProvider('sourceRecoveryChoices')]
    #[Group('requires-airwallex-billing')]
    public function test_unknown_source_creation_recovers_only_original_correlation_without_another_write(bool $retry): void
    {
        $this->seedInstrument();
        config(['airwallex.linked_payment_account_id' => 'account-payments']);
        $billing = \Jojeringnax\AirwallexLaravel\Models\Customer::create(['environment' => 'sandbox', 'organization_id' => 'org-test', 'billable_type' => 'instrument_owner', 'billable_id' => 'one', 'remote_id' => 'billing-one']);
        $source = [];
        $wrongMethod = false;
        $http = $this->transport(function (RequestInterface $request) use (&$source, &$wrongMethod): ResponseInterface {
            if (str_contains($request->getUri()->getPath(), '/billing/payment_sources/')) {
                if ($request->getMethod() === 'POST') {
                    $source = ['id' => 'source-one', ...json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR),
                        'created_at' => '2026-11-01T00:00:00Z', 'updated_at' => '2026-11-11T09:00:00Z'];
                    throw new RuntimeException('Synthetic response loss after source creation');
                }

                return FakeHttpClient::json($wrongMethod ? [...$source, 'external_id' => 'another-method', 'private_profile' => 'SYNTHETIC-PRIVATE-SOURCE-CANARY'] : $source);
            }

            return FakeHttpClient::json(str_contains($request->getUri()->getPath(), '/payment_methods/') ? $this->method() : $this->consent());
        });
        try {
            app(Instruments::class)->createBillingSource($this->customer, 'cst-one', $billing, 'source-lost');
            self::fail('Lost response was reported successful.');
        } catch (AmbiguousOperationException) {
            self::assertNull(BillingOperation::sole()->remote_id);
        }
        if ($retry) {
            $original = BillingOperation::sole();
            try {
                app(Instruments::class)->createBillingSource($this->customer, 'cst-one', $billing, 'source-new-key');
                self::fail('A different key released an unknown Billing Source.');
            } catch (ConflictException) {
                self::assertSame('ambiguous', $original->fresh()->status);
            }
            app(CreationRetries::class)->allowRetry($original, 'consumer', 'explicit replacement');
            try {
                app(Instruments::class)->createBillingSource($this->customer, 'cst-one', $billing, 'source-new-key');
                self::fail('The synthetic second lost response must remain unknown.');
            } catch (AmbiguousOperationException) {
                self::assertSame('superseded', $original->fresh()->status);
            }
            self::assertSame('superseded', app(RecoveryManager::class)->operation($original, 'source-late')->status);
            self::assertNull($original->fresh()->remote_id);
            self::assertCount(2, array_filter($http->requests, fn ($request) => $request->getMethod() === 'POST' && str_ends_with($request->getUri()->getPath(), '/payment_sources/create')));

            return;
        }
        $wrongMethod = true;
        $prior = ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');
        try {
            app(RecoveryManager::class)->operation(BillingOperation::sole(), 'source-one');
            self::fail('A different Method was accepted as original source proof.');
        } catch (OwnershipException $error) {
            self::assertNull(BillingOperation::sole()->remote_id);
            self::assertStringNotContainsString('SYNTHETIC-PRIVATE-SOURCE-CANARY', $error->getTraceAsString());
        } finally {
            ini_set('zend.exception_ignore_args', $prior);
        }
        $wrongMethod = false;
        self::assertSame('source-one', app(RecoveryManager::class)->operation(BillingOperation::sole(), 'source-one')->id);
        self::assertSame('succeeded', BillingOperation::sole()->status);
        self::assertSame('source-one', BillingOperation::sole()->remote_id);
        self::assertCount(1, array_filter($http->requests, fn ($request) => $request->getMethod() === 'POST' && str_ends_with($request->getUri()->getPath(), '/payment_sources/create')));
    }

    public static function sourceRecoveryChoices(): array
    {
        return [[false], [true]];
    }

    public function test_failed_expired_or_customer_triggered_consents_are_not_saved_charge_eligibility(): void
    {
        $instrument = $this->seedInstrument();
        foreach ([$this->consent(['status' => 'EXPIRED']), $this->consent(['status' => 'REQUIRES_PAYMENT_METHOD']), $this->consent(['status' => 'REQUIRES_CUSTOMER_ACTION']), $this->consent(['next_triggered_by' => 'customer'])] as $remote) {
            $this->transport(fn (RequestInterface $request) => FakeHttpClient::json(str_contains($request->getUri()->getPath(), '/payment_methods/') ? $this->method() : $remote));
            try {
                app(Instruments::class)->verified($this->customer, 'cst-one');
                self::fail('Unusable consent was accepted for a saved-card charge.');
            } catch (EvidenceException) {
                self::assertSame(0, Operation::count());
            }
            $instrument->refresh()->update(['snapshot' => []]);
        }
    }

    public function test_offboarded_customer_retains_canonical_consent_reads_and_original_recovery_while_new_actions_stay_blocked(): void
    {
        $instrument = $this->seedInstrument();
        $operation = Operation::create([...app(Context::class)->attributes(), 'customer_id' => $this->customer->id, 'kind' => 'consent.verify', 'action_key' => 'original-verify', 'target_id' => 'cst-one',
            'request_id' => 'f43ba121-f0b8-47bb-9d61-b432a777416c', 'intent_hash' => hash('sha256', 'original-verify'), 'intent' => ['payment_method' => ['id' => 'mtd-one', 'type' => 'card']],
            'status' => 'ambiguous', 'lock_key' => 'customer/'.$this->customer->id]);
        $http = $this->transport(fn (RequestInterface $request) => FakeHttpClient::json(str_contains($request->getUri()->getPath(), '/payment_methods/') ? $this->method() : $this->consent(['request_id' => $operation->request_id])));
        $this->customer->update(['disabled_at' => now()->utc()]);
        self::assertSame($instrument->id, app(Instruments::class)->complete($this->customer, 'cst-one')->id);
        self::assertSame($instrument->id, app(Instruments::class)->recover($operation)->id);
        self::assertSame('succeeded', $operation->fresh()->status);
        $count = count($http->requests);
        foreach ([fn () => app(Instruments::class)->createSetup($this->customer, 'new-setup'),
            fn () => app(Instruments::class)->disable($this->customer, 'new-disable', 'cst-one'),
            fn () => app(Instruments::class)->verified($this->customer, 'cst-one'),
            fn () => app(Instruments::class)->assertUsableReservation($this->customer, 'cst-one'),
            fn () => app(Instruments::class)->assertMethodReservation($this->customer, 'mtd-one')] as $action) {
            try {
                $action();
                self::fail('Offboarded customer started a fresh setup, mutation or charge reservation.');
            } catch (ConflictException) {
                self::assertCount($count, $http->requests);
            }
        }
        self::assertSame(1, Operation::count());
        foreach (array_slice($http->requests, 1) as $request) {
            self::assertSame('GET', $request->getMethod());
        }
    }
}

final class RecordingInstrumentRevocation implements InstrumentRevocationHandler
{
    public array $events = [];

    public function handle(PaymentObserved $event): void
    {
        $this->events[] = $event;
    }
}
