<?php

declare(strict_types=1);

namespace Jojeringnax\AirwallexLaravel\Payments;

use Illuminate\Support\Collection;
use Jojeringnax\Airwallex\Exception\ApiException;
use Jojeringnax\Airwallex\Exception\ValidationException;
use Jojeringnax\AirwallexLaravel\Exception\AmbiguousOperationException;
use Jojeringnax\AirwallexLaravel\Exception\ConfigurationException;
use Jojeringnax\AirwallexLaravel\Exception\ConflictException;
use Jojeringnax\AirwallexLaravel\Exception\EvidenceException;
use Jojeringnax\AirwallexLaravel\Exception\OwnershipException;
use Jojeringnax\AirwallexLaravel\Models\Customer as BillingCustomer;
use Jojeringnax\AirwallexLaravel\Payments\Models\Customer;
use Jojeringnax\AirwallexLaravel\Payments\Models\Instrument;
use Jojeringnax\AirwallexLaravel\Payments\Models\Intent;
use Jojeringnax\AirwallexLaravel\Payments\Models\MethodObservation;
use Jojeringnax\AirwallexLaravel\Payments\Models\Operation;
use Jojeringnax\AirwallexLaravel\PaymentSource;
use Jojeringnax\AirwallexLaravel\Services\CommitGuard;
use Jojeringnax\AirwallexLaravel\Services\CreationRetries;
use Jojeringnax\AirwallexLaravel\Services\SourceManager;
use Jojeringnax\AirwallexLaravel\Support\CanonicalJson;
use Jojeringnax\AirwallexLaravel\Support\Database;
use Jojeringnax\AirwallexLaravel\Support\SdkResponseShape;
use Jojeringnax\AirwallexLaravel\Timestamp;
use ReflectionClass;
use Throwable;

class Instruments
{
    private const MARKER = '_laravel_setup_key';

    /** @internal Durable command kind for Method disable recovery. */
    public const DISABLE_METHOD = 'method.disable';

    public function __construct(private readonly Context $context, private readonly Customers $customers, private readonly Operations $operations) {}

    public function createSetup(Customer $customer, string $key, array $options = []): BrowserSetup
    {
        Database::assertOutsideTransaction();
        $customer = $this->customer($customer);
        if (array_diff(array_keys($options), ['next_triggered_by', 'merchant_trigger_reason', 'metadata', 'terms_of_use']) !== []) {
            throw new ConflictException('Consent setup identity and request fields are managed by the package.');
        }
        $metadata = $options['metadata'] ?? [];
        if (! is_array($metadata) || array_key_exists(self::MARKER, $metadata)) {
            throw new ConflictException('Consent correlation metadata is reserved.');
        }
        $intent = ['next_triggered_by' => 'merchant', 'merchant_trigger_reason' => 'unscheduled', ...$options,
            'customer_id' => $customer->remote_id,
            'metadata' => [...$metadata, self::MARKER => hash('sha256', CanonicalJson::encode([$customer->id, $key]))]];
        $operation = $this->operations->prepare($customer, $key, 'consent.create', $intent);
        if ($operation->status !== 'prepared') {
            return new BrowserSetup($this->recover($operation));
        }

        return $this->operations->execute($operation,
            fn () => app(Client::class)->sdk->payments()->paymentConsents()->create([...$intent, 'request_id' => $operation->request_id]),
            function (array $response) use ($customer, $operation): BrowserSetup {
                $instrument = $this->confirm($customer, $operation, $response['id']);

                return new BrowserSetup($instrument, is_string($response['client_secret'] ?? null) ? $response['client_secret'] : null,
                    is_array($response['next_action'] ?? null) ? $response['next_action'] : null);
            });
    }

    /** Callback parameters are only locators. Only a previously known setup can complete. */
    public function complete(Customer $customer, string $consentId): Instrument
    {
        $customer = $this->customer($customer);
        $this->local($customer, $consentId);

        return $this->observe($customer, $consentId);
    }

    /** Adopt one explicitly authorized Consent and Method pair after canonical MIT verification. */
    public function adoptVerifiedCard(Customer $customer, string $consentId, string $paymentMethodId): Instrument
    {
        if ($consentId === '' || $paymentMethodId === '') {
            throw new EvidenceException('Consent and Payment Method identifiers are required for saved card adoption.');
        }

        return $this->observe($this->customer($customer, enabled: true), $consentId, allowLink: true, expectedMethodId: $paymentMethodId, requireMerchantAuthorization: true);
    }

    /** Adopt the verified pair produced by the browser for the mapped Customer. */
    public function completeCardSetup(Customer $customer, string $consentId, string $paymentMethodId): Instrument
    {
        if (Proof::identifier($consentId) === null || Proof::identifier($paymentMethodId) === null) {
            throw new EvidenceException('Consent and Payment Method identifiers are required for browser card setup.');
        }

        return $this->observe($this->customer($customer, enabled: true), $consentId, allowLink: true, expectedMethodId: $paymentMethodId);
    }

    /** Adopt the card whose Consent identifies this owned paid intent as its first payment. */
    public function completePaymentCardSetup(Customer $customer, Intent $intent): ?Instrument
    {
        $customer = $this->customer($customer, enabled: true);
        $intent = app(Intents::class)->reconcile($customer, $intent);
        if (! $intent->paid()) {
            throw new ConflictException('Saved card adoption requires a canonically paid intent.');
        }
        $consent = $intent->snapshot['payment_consent_id'] ?? null;
        if ($consent === null) {
            return null;
        }
        $consentId = Proof::identifier($consent) ?? throw new EvidenceException('Paid intent has an invalid Payment Consent identity.');

        return $this->observe($customer, $consentId, allowLink: true, initialIntent: $intent);
    }

    /** Canonical Method-only notifications never invent a Consent state or billing source. */
    public function reconcileMethod(Customer $customer, string $methodId): void
    {
        $customer = $this->customer($customer);
        if (! MethodObservation::query()->where([...$this->context->attributes(), 'customer_id' => $customer->id, 'remote_id' => $methodId])->exists()) {
            throw new OwnershipException('Payment Method has no known account-owned association.');
        }
        $this->projectMethod($customer, $methodId, $this->method($customer, $methodId));
    }

    private function projectMethod(Customer $customer, string $methodId, array $method): void
    {
        Database::connection()->transaction(function () use ($customer, $methodId, $method): void {
            $this->lockCustomer($customer);
            $this->assertCurrentMethod($customer, $methodId, $method);
            $instruments = Instrument::query()->where([...$this->context->attributes(), 'customer_id' => $customer->id, 'method_id' => $methodId])->get();
            foreach ($instruments as $instrument) {
                $snapshot = $instrument->getAttribute('snapshot');
                $snapshot['method'] = $this->methodSnapshot($method);
                $instrument->forceFill(['method_status' => $method['status'], 'method_type' => $method['type'], 'snapshot' => $snapshot, 'revision' => $instrument->revision + 1])->save();
                if ($method['status'] !== 'CREATED') {
                    Database::connection()->table('airwallex_payment_instrument_defaults')->where('customer_id', $customer->id)->where('instrument_id', $instrument->id)->update(['instrument_id' => null]);
                }
                app(Observations::class)->record($instrument, ['remote_id' => $instrument->remote_id, 'status' => $instrument->status, 'method_status' => $instrument->method_status, 'payment_method_id' => $instrument->method_id, 'revoked_at' => $instrument->revoked_at]);
            }
        });
    }

    /** Strict saved-card eligibility for merchant-initiated unscheduled charges. */
    public function verified(Customer $customer, string $consentId): Instrument
    {
        $customer = $this->customer($customer, enabled: true);
        $instrument = $this->complete($customer, $consentId);
        $this->assertMerchantUsable($instrument);

        return $instrument;
    }

    /** Called under the charge reservation's owning-Customer lock; performs no HTTP. */
    public function assertUsableReservation(Customer $customer, string $consentId): void
    {
        $customer = $this->customer($customer, enabled: true);
        $instrument = $this->local($customer, $consentId);
        $this->assertMerchantUsable($instrument);
    }

    /** @internal Retain canonical Method proof for an authorized on-session action. */
    public function observeMethod(Customer $customer, string $methodId): void
    {
        $this->method($this->customer($customer), $methodId);
    }

    /** @internal Called under the common Customer lock; no HTTP or Consent eligibility shortcut. */
    public function assertMethodReservation(Customer $customer, string $methodId): void
    {
        $customer = $this->customer($customer, enabled: true);
        $method = MethodObservation::query()->where([...$this->context->attributes(), 'remote_id' => $methodId])->first();
        if ($method === null || $method->customer_id !== $customer->id) {
            throw new OwnershipException('Owned canonical Payment Method proof is unavailable.');
        }
        $this->context->assertModel($method);
        if ($method->status !== 'CREATED' || ! in_array($method->method_type, ['card', 'applepay', 'googlepay'], true)) {
            throw new EvidenceException('Retained Payment Method proof does not allow this on-session charge.');
        }
    }

    /** Explicitly adopt existing same-customer consents after all list pages succeed. */
    public function all(Customer $customer): Collection
    {
        $customer = $this->customer($customer);
        $ids = [];
        for ($page = 0; $page < 10000; $page++) {
            $remote = SdkResponseShape::normalize(app(Client::class)->sdk->payments()->paymentConsents()->list(['customer_id' => $customer->remote_id, 'page_num' => $page, 'page_size' => 100]));
            if (! is_array($remote['items'] ?? null) || ! array_is_list($remote['items']) || ! is_bool($remote['has_more'] ?? null)) {
                throw new EvidenceException('Consent listing did not establish a complete page.');
            }
            foreach ($remote['items'] as $item) {
                $id = $item['id'] ?? null;
                if (! is_string($id) || $id === '' || isset($ids[$id]) || ($item['customer_id'] ?? null) !== $customer->remote_id) {
                    throw new OwnershipException('Consent listing repeated an identity or returned a foreign customer.');
                }
                $ids[$id] = true;
            }
            if (! $remote['has_more']) {
                return collect(array_map(fn (string $id) => $this->observe($customer, $id, allowLink: true), array_keys($ids)));
            }
            if ($remote['items'] === []) {
                throw new EvidenceException('Consent listing cannot advance an empty page.');
            }
        }
        throw new EvidenceException('Consent listing exceeded the bounded page budget.');
    }

    /** Existing tokenized card ID only; raw card, CVC and browser secrets never enter persistence. */
    public function verify(Customer $customer, string $key, string $consentId, string $methodId, array $options = []): BrowserSetup
    {
        if (array_diff(array_keys($options), ['return_url', 'descriptor']) !== []) {
            throw new ConflictException('Collect card and device data in the provider browser SDK.');
        }

        return $this->mutate($customer, $key, 'verify', $consentId, [...$options, 'payment_method' => ['id' => $methodId, 'type' => 'card']]);
    }

    public function continueVerification(Customer $customer, string $key, string $consentId, array $options): BrowserSetup
    {
        if (array_diff(array_keys($options), ['type', 'micro_deposit']) !== []) {
            throw new ConflictException('Continue verification accepts only the selected SDK continuation fields.');
        }

        return $this->mutate($customer, $key, 'continue', $consentId, $options);
    }

    public function update(Customer $customer, string $key, string $consentId, array $metadata): Instrument
    {
        $instrument = $this->local($this->customer($customer), $consentId);
        $marker = $instrument->getAttribute('correlation_key');
        if (array_key_exists(self::MARKER, $metadata)) {
            throw new ConflictException('Consent correlation metadata is reserved.');
        }
        if (is_string($marker)) {
            $metadata[self::MARKER] = $marker;
        }

        return $this->mutate($customer, $key, 'update', $consentId, ['metadata' => $metadata])->instrument;
    }

    /** Local revocation precedes remote disable; ambiguity cannot restore local use. */
    public function disable(Customer $customer, string $key, string $consentId): Instrument
    {
        return $this->mutate($customer, $key, 'disable', $consentId, [])->instrument;
    }

    /** Revoke the local instruments sharing an owned Method, then confirm its provider disable. */
    public function disableMethod(Customer $customer, string $key, string $methodId): void
    {
        Database::assertOutsideTransaction();
        $customer = $this->customer($customer);
        if (Proof::identifier($methodId) === null) {
            throw new EvidenceException('An exact Payment Method identifier is required.');
        }
        $methods = app(Client::class)->sdk->payments()->paymentMethods();
        $resource = new ReflectionClass($methods);
        if (! $resource->hasMethod('disable')) {
            throw new ConfigurationException('Payment Method disable requires Airwallex SDK v0.3.1 or later.');
        }
        $disable = $resource->getMethod('disable')->getClosure($methods);
        $operation = $this->operations->prepare($customer, $key, self::DISABLE_METHOD, [], $methodId);
        if ($operation->status !== 'prepared') {
            $this->recoverMethodDisable($operation, $methodId);

            return;
        }
        try {
            $method = $this->method($customer, $methodId);
        } catch (OwnershipException|ApiException|ValidationException $error) {
            if (! $error instanceof ApiException || $error->httpStatus() === 404) {
                $this->operations->rejectPrepared($operation);
            }
            throw $error;
        }

        $this->operations->execute(
            $operation,
            fn () => $method['status'] === 'DISABLED' ? $method : $disable($methodId, ['request_id' => $operation->request_id]),
            fn () => $this->confirmMethodDisable($customer, $methodId),
            beforeClaim: function () use ($customer, $methodId, $method): void {
                $this->assertCurrentMethod($customer, $methodId, $method);
                $instruments = Instrument::query()->where([...$this->context->attributes(), 'customer_id' => $customer->id, 'method_id' => $methodId])->get();
                foreach ($instruments as $instrument) {
                    if ($instrument->revoked_at === null) {
                        $instrument->forceFill(['revoked_at' => now()->utc()->format('Y-m-d H:i:s.u'), 'revision' => $instrument->revision + 1])->save();
                        app(Observations::class)->record($instrument, ['remote_id' => $instrument->remote_id, 'status' => $instrument->status,
                            'method_status' => $instrument->method_status, 'payment_method_id' => $instrument->method_id, 'revoked_at' => $instrument->revoked_at]);
                    }
                    Database::connection()->table('airwallex_payment_instrument_defaults')->where('customer_id', $customer->id)->where('instrument_id', $instrument->id)->update(['instrument_id' => null]);
                }
            },
        );
    }

    /** @internal Recover the exact attempted Method disable through a canonical read. */
    public function recoverMethodDisable(Operation $operation, ?string $candidate = null): void
    {
        $this->context->assertModel($operation);
        if ($operation->kind !== self::DISABLE_METHOD || ! in_array($operation->status, ['in_flight', 'ambiguous', 'succeeded'], true)) {
            throw new ConflictException('Only an attempted Method disable can be recovered through reads.');
        }
        $methodId = $operation->target_id;
        if ($methodId === null || ($candidate !== null && $candidate !== $methodId)
            || ($operation->remote_id !== null && $operation->remote_id !== $methodId)) {
            throw new AmbiguousOperationException($operation->id);
        }
        try {
            $customer = $this->customer(Customer::query()->findOrFail($operation->customer_id));
            $this->confirmMethodDisable($customer, $methodId);
            Database::connection()->transaction(function () use ($customer, $operation, $methodId): void {
                $this->lockCustomer($customer);
                $query = Operation::query()->whereKey($operation->id);
                $query->lockForUpdate();
                $current = $query->firstOrFail();
                if ($current->customer_id !== $customer->id || $current->kind !== self::DISABLE_METHOD || $current->target_id !== $methodId
                    || ! in_array($current->status, ['in_flight', 'ambiguous', 'succeeded'], true)
                    || ($current->remote_id !== null && $current->remote_id !== $methodId)) {
                    throw new ConflictException('Method disable changed during canonical recovery.', $operation->id);
                }
                if ($current->remote_id === null) {
                    $current->forceFill(['remote_id' => $methodId])->save();
                }
                $this->operations->succeed($current);
            });
        } catch (Throwable $error) {
            throw new AmbiguousOperationException($operation->id, $error);
        }
    }

    private function confirmMethodDisable(Customer $customer, string $methodId): void
    {
        $method = $this->method($customer, $methodId);
        if ($method['status'] !== 'DISABLED') {
            throw new EvidenceException('Payment Method disable lacks canonical terminal evidence.');
        }
        $this->projectMethod($customer, $methodId, $method);
    }

    public function setDefault(Customer $customer, ?Instrument $instrument): void
    {
        $customer = $this->customer($customer, enabled: true);
        if ($instrument !== null) {
            $this->context->assertModel($instrument);
            $instrument = $this->complete($customer, $instrument->remote_id);
            $this->assertUsable($instrument);
        }
        Database::connection()->transaction(function () use ($customer, $instrument): void {
            $this->lockCustomer($customer, enabled: true);
            if ($instrument !== null) {
                $current = $this->local($customer, $instrument->remote_id);
                $this->assertUsable($current);
            }
            Database::connection()->table('airwallex_payment_instrument_defaults')->updateOrInsert(['customer_id' => $customer->id], ['instrument_id' => $instrument?->id]);
        });
    }

    public function default(Customer $customer): ?Instrument
    {
        $customer = $this->customer($customer, enabled: true);
        $id = Database::connection()->table('airwallex_payment_instrument_defaults')->where('customer_id', $customer->id)->value('instrument_id');
        if ($id === null) {
            return null;
        }
        $instrument = Instrument::query()->where([...$this->context->attributes(), 'customer_id' => $customer->id])->findOrFail($id);
        $instrument = $this->complete($customer, $instrument->remote_id);
        $this->assertUsable($instrument);

        return $instrument;
    }

    /** Explicit Billing association requires both authorized local mappings and canonical method linkage. */
    public function billingSource(Customer $customer, string $consentId, BillingCustomer $billingCustomer, string $sourceId): PaymentSource
    {
        $customer = $this->customer($customer);
        if ($billingCustomer->billable_type !== $customer->getAttribute('billable_type') || $billingCustomer->billable_id !== $customer->getAttribute('billable_id') || $billingCustomer->environment !== $customer->environment) {
            throw new OwnershipException('Billing and Payments customers must represent the same authorized billable/environment.');
        }
        $instrument = $this->verified($customer, $consentId);
        $source = app(SourceManager::class)->retrieve($billingCustomer, $sourceId);
        if ($source->linkedPaymentAccountId !== $this->context->accountId || ($source->toArray()['external_id'] ?? null) !== $instrument->method_id) {
            throw new OwnershipException('Billing Source collector or method does not match the verified Payments account.');
        }

        return $source;
    }

    /** Stable-key creation; source identity does not imply successful collection. */
    public function createBillingSource(Customer $customer, string $consentId, BillingCustomer $billingCustomer, string $actionKey): PaymentSource
    {
        return app(SourceManager::class)->createFromInstrument($customer, $consentId, $billingCustomer, $actionKey);
    }

    public function recover(Operation $operation, ?string $operatorKnownId = null): Instrument
    {
        app(CreationRetries::class)->assertCurrent($operation, $operatorKnownId);
        $this->context->assertModel($operation);
        if (! str_starts_with($operation->kind, 'consent.') || ! in_array($operation->status, ['in_flight', 'ambiguous', 'acknowledged', 'succeeded'], true)) {
            throw new ConflictException('Only an attempted consent action can be recovered through reads.');
        }
        $customer = Customer::query()->findOrFail($operation->customer_id);
        $id = $operation->remote_id ?? $operation->target_id ?? $operatorKnownId;
        if ($id === null || ($operatorKnownId !== null && $operatorKnownId !== $id)) {
            throw new AmbiguousOperationException($operation->id);
        }
        try {
            if ($operation->status === 'succeeded') {
                return $this->complete($customer, $id);
            }
            $instrument = $this->confirm($customer, $operation, $id);
            if ($operation->remote_id === null) {
                $operation->remote_id = $id;
                $operation->save();
            }
            $this->operations->succeed($operation);

            return $instrument;
        } catch (Throwable $error) {
            throw new AmbiguousOperationException($operation->id, $error);
        }
    }

    private function mutate(Customer $customer, string $key, string $action, string $id, array $body): BrowserSetup
    {
        Database::assertOutsideTransaction();
        $customer = $this->customer($customer);
        $instrument = $this->local($customer, $id);
        $operation = $this->operations->prepare($customer, $key, 'consent.'.$action, $body, $id);
        if ($operation->status !== 'prepared') {
            return new BrowserSetup($this->recover($operation));
        }
        if ($action === 'disable') {
            Database::connection()->transaction(function () use ($customer, $instrument): void {
                $this->lockCustomer($customer, enabled: true);
                Instrument::query()->whereKey($instrument->id)->whereNull('revoked_at')->update(['revoked_at' => now()->utc()]);
                $instrument->refresh();
                app(Observations::class)->record($instrument, ['remote_id' => $instrument->remote_id, 'status' => $instrument->status,
                    'method_status' => $instrument->method_status, 'payment_method_id' => $instrument->method_id,
                    'revoked_at' => $instrument->revoked_at]);
                Database::connection()->table('airwallex_payment_instrument_defaults')->where('customer_id', $customer->id)->where('instrument_id', $instrument->id)->update(['instrument_id' => null]);
            });
        }

        return $this->operations->execute($operation,
            function () use ($customer, $instrument, $action, $id, $body, $operation): array {
                $this->complete($customer, $id);
                if ($action === 'verify') {
                    $this->method($customer, $body['payment_method']['id']);
                    if ($instrument->fresh()->revoked_at !== null) {
                        throw new ConflictException('Locally revoked consent cannot be verified again.');
                    }
                }
                $consents = app(Client::class)->sdk->payments()->paymentConsents();
                $payload = [...$body, 'request_id' => $operation->request_id];

                return match ($action) {
                    'verify' => $consents->verify($id, $payload),
                    'continue' => $consents->continueVerification($id, $payload),
                    'update' => $consents->update($id, $payload),
                    'disable' => $consents->disable($id, $payload),
                    default => throw new ConflictException('Unsupported consent action.'),
                };
            },
            function (array $response) use ($customer, $operation): BrowserSetup {
                if (in_array($operation->kind, ['consent.verify', 'consent.continue'], true)
                    && ($response['customer_id'] ?? null) === $customer->remote_id && is_string($response['status'] ?? null)
                    && Proof::identifier($response['payment_method']['id'] ?? null) !== null && is_string($response['updated_at'] ?? null)) {
                    $operation->forceFill(['mutation_evidence' => [
                        'status' => $response['status'], 'method_id' => $response['payment_method']['id'],
                        'updated_at' => Proof::timestamp($response['updated_at']),
                    ]])->save();
                }

                return new BrowserSetup($this->confirm($customer, $operation, $response['id']), null,
                    is_array($response['next_action'] ?? null) ? $response['next_action'] : null);
            });
    }

    private function confirm(Customer $customer, Operation $operation, string $id): Instrument
    {
        return app(CreationRetries::class)->during($operation, fn () => $this->confirmCurrent($customer, $operation, $id));
    }

    private function confirmCurrent(Customer $customer, Operation $operation, string $id): Instrument
    {
        return $this->observe($customer, $id, operation: $operation, allowLink: $operation->kind === 'consent.create');
    }

    private function observe(Customer $customer, string $id, ?Operation $operation = null, bool $allowLink = false, ?string $expectedMethodId = null, bool $requireMerchantAuthorization = false, ?Intent $initialIntent = null): Instrument
    {
        $this->context->assertModel($customer);
        $before = Instrument::query()->where([...$this->context->attributes(), 'remote_id' => $id])->first();
        if ($before !== null && $before->customer_id !== $customer->id) {
            throw new OwnershipException('Consent is already associated with another local customer.');
        }
        if ($before === null && ! $allowLink) {
            throw new OwnershipException('Consent setup is not known to this billable.');
        }
        $remote = SdkResponseShape::normalize(app(Client::class)->sdk->payments()->paymentConsents()->retrieve($id));
        Proof::identity($remote, $id, $this->context);
        if (($remote['customer_id'] ?? null) !== $customer->remote_id || ! is_string($remote['status'] ?? null)) {
            throw new OwnershipException('Consent customer or status is not canonically confirmed.');
        }
        if (! is_string($remote['updated_at'] ?? null)) {
            throw new EvidenceException('Canonical consent version is unavailable.');
        }
        Timestamp::compare($remote['updated_at'], $remote['updated_at']);
        if ($operation !== null) {
            $intent = $operation->intent;
            $evidence = $operation->mutation_evidence;
            $proven = match (true) {
                $operation->kind === 'consent.create' => Customers::contains($remote, $intent),
                $operation->kind === 'consent.disable' => $operation->target_id === $id && $remote['status'] === 'DISABLED',
                ($remote['request_id'] ?? null) === $operation->request_id => true,
                $operation->kind === 'consent.update' => $operation->target_id === $id && $operation->remote_id === $id,
                in_array($operation->kind, ['consent.verify', 'consent.continue'], true) => $operation->target_id === $id && $evidence !== null
                    && $remote['status'] === $evidence['status'] && ($remote['payment_method']['id'] ?? null) === $evidence['method_id']
                    && Timestamp::compare($remote['updated_at'], $evidence['updated_at']) >= 0,
                default => false,
            };
            if (! $proven || ($operation->kind === 'consent.disable' && $remote['status'] !== 'DISABLED')
                || ($operation->kind === 'consent.update' && ! Customers::contains($remote, $intent))
                || ($operation->kind === 'consent.verify' && ($remote['payment_method']['id'] ?? null) !== ($intent['payment_method']['id'] ?? null))) {
                throw new EvidenceException('Consent action is not canonically correlated to its original intent.');
            }
        }
        $initialPaymentId = Proof::identifier($remote['initial_payment_intent_id'] ?? null);
        if ($initialIntent !== null && ($initialPaymentId === null || $initialPaymentId !== $initialIntent->remote_id)) {
            throw new OwnershipException('Consent does not identify this payment as its initial intent.');
        }
        $methodId = $remote['payment_method']['id'] ?? null;
        if ($expectedMethodId !== null && $methodId !== $expectedMethodId) {
            throw new EvidenceException('Consent does not reference the expected Payment Method.');
        }
        $method = $methodId === null ? null : $this->method($customer, $methodId);
        if ($method !== null && ($remote['payment_method']['type'] ?? null) !== $method['type']) {
            throw new EvidenceException('Consent and Payment Method types disagree.');
        }

        return Database::connection()->transaction(function () use ($customer, $remote, $id, $methodId, $method, $before, $operation, $expectedMethodId, $requireMerchantAuthorization, $initialIntent, $initialPaymentId): Instrument {
            $this->lockCustomer($customer, enabled: $expectedMethodId !== null || $initialIntent !== null);
            if ($method !== null) {
                $this->assertCurrentMethod($customer, $method['id'], $method);
            }
            if ($initialIntent !== null) {
                $query = Intent::query()->whereKey($initialIntent->id);
                $query->lockForUpdate();
                $currentIntent = $query->firstOrFail();
                $this->context->assertModel($currentIntent);
                if ($currentIntent->customer_id !== $customer->id || $currentIntent->remote_id !== $initialIntent->remote_id
                    || ! $currentIntent->paid() || ($currentIntent->snapshot['payment_consent_id'] ?? null) !== $id) {
                    throw new ConflictException('Paid intent changed during saved card adoption.');
                }
            }
            $current = Instrument::query()->where([...$this->context->attributes(), 'remote_id' => $id])->first();
            if ($current !== null && ($current->customer_id !== $customer->id || $before === null || $current->revision !== $before->revision)) {
                throw new ConflictException('Consent projection changed while its canonical reads were in flight.');
            }
            $previousConsent = $current?->getAttribute('snapshot')['consent'] ?? [];
            $retainedInitialId = $previousConsent['initial_payment_intent_id'] ?? null;
            if ($retainedInitialId !== null && $initialPaymentId !== null && $retainedInitialId !== $initialPaymentId) {
                throw new OwnershipException('Consent contradicts its retained initial intent.');
            }
            $previousTime = $previousConsent['updated_at'] ?? null;
            if (is_string($previousTime)) {
                $order = Timestamp::compare($remote['updated_at'], $previousTime);
                if ($order < 0) {
                    throw new EvidenceException('A stale consent response cannot supply fresh eligibility proof.');
                }
                $same = $current->status === $remote['status'] && $current->method_id === $methodId
                    && $current->method_type === ($remote['payment_method']['type'] ?? null)
                    && $current->next_triggered_by === ($remote['next_triggered_by'] ?? null)
                    && $current->merchant_trigger_reason === ($remote['merchant_trigger_reason'] ?? null);
                if ($order === 0 && ! $same) {
                    throw new EvidenceException('Equal-version consent observations have conflicting eligibility fields.');
                }
            }
            $instrument = $current ?? new Instrument([...$this->context->attributes(), 'customer_id' => $customer->id, 'remote_id' => $id,
                'create_operation_id' => $operation?->kind === 'consent.create' ? $operation->id : null]);
            $consentSnapshot = array_intersect_key($remote, array_flip(['id', 'customer_id', 'status', 'next_triggered_by', 'merchant_trigger_reason', 'created_at', 'updated_at']));
            if ($initialIntent !== null || $retainedInitialId !== null) {
                $consentSnapshot['initial_payment_intent_id'] = $initialPaymentId ?? $retainedInitialId;
            }
            $instrument->forceFill(['status' => $remote['status'], 'method_id' => $methodId, 'method_status' => $method['status'] ?? null,
                'method_type' => $method['type'] ?? ($remote['payment_method']['type'] ?? null),
                'next_triggered_by' => $remote['next_triggered_by'] ?? null, 'merchant_trigger_reason' => $remote['merchant_trigger_reason'] ?? null,
                'correlation_key' => $operation?->kind === 'consent.create'
                    ? $operation->intent['metadata'][self::MARKER]
                    : $instrument->getAttribute('correlation_key'),
                'snapshot' => ['consent' => $consentSnapshot,
                    'method' => $method === null ? null : $this->methodSnapshot($method)],
                'revision' => ($current->revision ?? 0) + 1, 'synced_at' => now()->utc()]);
            if ($methodId !== null && $instrument->revoked_at === null && Operation::query()->where([
                ...$this->context->attributes(), 'lock_key' => 'customer/'.$customer->id, 'kind' => self::DISABLE_METHOD, 'target_id' => $methodId,
            ])->whereIn('status', ['in_flight', 'ambiguous'])->exists()) {
                $instrument->revoked_at = now()->utc()->format('Y-m-d H:i:s.u');
            }
            if ($requireMerchantAuthorization) {
                $this->assertMerchantUsable($instrument, $method['updated_at'] ?? null);
            } elseif ($expectedMethodId !== null || $initialIntent !== null) {
                $this->assertUsable($instrument, $method['updated_at'] ?? null);
            }
            $instrument->save();
            if ($instrument->status !== 'VERIFIED' || $instrument->method_status !== 'CREATED' || $instrument->revoked_at !== null) {
                Database::connection()->table('airwallex_payment_instrument_defaults')->where('customer_id', $customer->id)->where('instrument_id', $instrument->id)->update(['instrument_id' => null]);
            }
            app(Observations::class)->record($instrument, ['remote_id' => $instrument->remote_id, 'status' => $instrument->status, 'method_status' => $instrument->method_status, 'payment_method_id' => $instrument->method_id, 'revoked_at' => $instrument->revoked_at]);

            return $instrument;
        });
    }

    private function methodSnapshot(array $method): array
    {
        return [
            ...array_intersect_key($method, array_flip(['id', 'customer_id', 'type', 'status', 'updated_at'])),
            'card' => Instrument::cardSnapshot($method['card'] ?? null),
        ];
    }

    private function assertCurrentMethod(Customer $customer, string $methodId, array $method): void
    {
        $proof = MethodObservation::query()->where([...$this->context->attributes(), 'customer_id' => $customer->id, 'remote_id' => $methodId])->firstOrFail();
        if ($proof->provider_updated_at !== $method['updated_at'] || $proof->status !== $method['status'] || $proof->method_type !== $method['type']) {
            throw new ConflictException('Payment Method changed while its canonical observation was in flight.');
        }
    }

    private function method(Customer $customer, string $id): array
    {
        $method = SdkResponseShape::normalize(app(Client::class)->sdk->payments()->paymentMethods()->retrieve($id));
        Proof::identity($method, $id, $this->context);
        if (! is_string($method['status'] ?? null) || ! is_string($method['type'] ?? null)) {
            throw new EvidenceException('Canonical Payment Method status or type is unavailable.');
        }
        if (! is_string($method['updated_at'] ?? null)) {
            throw new EvidenceException('Canonical Payment Method version is unavailable.');
        }
        Timestamp::compare($method['updated_at'], $method['updated_at']);
        // Preserve independent positive Method evidence even if the Consent observation
        // is later rejected as stale. Other Consents cannot erase a known disable.
        Database::connection()->transaction(function () use ($customer, $id, $method): void {
            $this->lockCustomer($customer);
            $proof = MethodObservation::query()->where([...$this->context->attributes(), 'remote_id' => $id])->first();
            $remoteCustomerId = $method['customer_id'] ?? null;
            // Airwallex can detach a disabled Method. Its exact earlier canonical association is required.
            if ($remoteCustomerId !== $customer->remote_id && ($remoteCustomerId !== null || $method['status'] !== 'DISABLED'
                || $proof === null || $proof->customer_id !== $customer->id || $proof->method_type !== $method['type'])) {
                throw new OwnershipException('Payment Method does not belong to the mapped customer.');
            }
            if ($proof !== null) {
                if ($proof->customer_id !== $customer->id) {
                    throw new OwnershipException('Payment Method is already associated with another customer.');
                }
                $order = Timestamp::compare($method['updated_at'], $proof->provider_updated_at);
                if ($order < 0 || ($proof->status === 'DISABLED' && ($method['status'] !== 'DISABLED' || $proof->method_type !== $method['type']))
                    || ($order === 0 && ($proof->status !== $method['status'] || $proof->method_type !== $method['type']))) {
                    throw new EvidenceException('Payment Method version is stale or contradicts retained eligibility proof.');
                }
            }
            $proof ??= new MethodObservation([...$this->context->attributes(), 'customer_id' => $customer->id, 'remote_id' => $id]);
            $proof->forceFill(['status' => $method['status'], 'method_type' => $method['type'], 'provider_updated_at' => $method['updated_at']])->save();
        });

        return $method;
    }

    private function local(Customer $customer, string $id): Instrument
    {
        return Instrument::query()->where([...$this->context->attributes(), 'customer_id' => $customer->id, 'remote_id' => $id])->first()
            ?? throw new OwnershipException('Consent setup is not known to this billable.');
    }

    private function assertMerchantUsable(Instrument $instrument, ?string $expectedMethodVersion = null): void
    {
        $this->assertUsable($instrument, $expectedMethodVersion);
        if ($instrument->next_triggered_by !== 'merchant' || $instrument->merchant_trigger_reason !== 'unscheduled') {
            throw new EvidenceException('Consent is not verified for merchant-initiated unscheduled charges.');
        }
    }

    private function assertUsable(Instrument $instrument, ?string $expectedMethodVersion = null): void
    {
        if ($instrument->status !== 'VERIFIED' || $instrument->method_status !== 'CREATED' || $instrument->method_type !== 'card' || $instrument->method_id === null || $instrument->revoked_at !== null) {
            throw new EvidenceException('Saved card consent or method is not canonically usable.');
        }
        $method = MethodObservation::query()->where([...$this->context->attributes(), 'customer_id' => $instrument->customer_id, 'remote_id' => $instrument->method_id])->first();
        if ($method === null || $method->status !== 'CREATED' || $method->method_type !== 'card') {
            throw new EvidenceException('Retained Payment Method proof does not allow a charge reservation.');
        }
        if ($expectedMethodVersion !== null && Timestamp::compare($method->provider_updated_at, $expectedMethodVersion) !== 0) {
            throw new ConflictException('Payment Method changed while saved card adoption was in flight.');
        }
    }

    private function customer(Customer $customer, bool $enabled = false): Customer
    {
        $current = $this->customers->current($customer);
        if ($current->remote_id === null || ($enabled && $current->disabled_at !== null)) {
            throw new ConflictException('A mapped Payments customer with the required local eligibility is required.');
        }

        return $current;
    }

    private function lockCustomer(Customer $customer, bool $enabled = false): void
    {
        app(CommitGuard::class)->assertMayCommit();
        $query = Customer::query()->whereKey($customer->id);
        $query->lockForUpdate();
        $current = $query->firstOrFail();
        $this->context->assertModel($current);
        if ($enabled && $current->disabled_at !== null) {
            throw new ConflictException('Payments customer was offboarded during the operation.');
        }
    }
}
