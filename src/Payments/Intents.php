<?php

declare(strict_types=1);

namespace Jojeringnax\AirwallexLaravel\Payments;

use Closure;
use Illuminate\Database\QueryException;
use Jojeringnax\AirwallexLaravel\Exception\AmbiguousOperationException;
use Jojeringnax\AirwallexLaravel\Exception\ConcurrentObservationException;
use Jojeringnax\AirwallexLaravel\Exception\ConflictException;
use Jojeringnax\AirwallexLaravel\Exception\EvidenceException;
use Jojeringnax\AirwallexLaravel\Exception\OwnershipException;
use Jojeringnax\AirwallexLaravel\Exception\StaleObservationException;
use Jojeringnax\AirwallexLaravel\Payments\Models\Customer;
use Jojeringnax\AirwallexLaravel\Payments\Models\Instrument;
use Jojeringnax\AirwallexLaravel\Payments\Models\Intent;
use Jojeringnax\AirwallexLaravel\Payments\Models\Operation;
use Jojeringnax\AirwallexLaravel\Services\CommitGuard;
use Jojeringnax\AirwallexLaravel\Services\CreationRetries;
use Jojeringnax\AirwallexLaravel\Services\SubscriptionSynchronizer;
use Jojeringnax\AirwallexLaravel\Support\Database;
use Jojeringnax\AirwallexLaravel\Support\SdkResponseShape;
use Jojeringnax\AirwallexLaravel\Timestamp;
use Throwable;

class Intents
{
    private const UNSUCCESSFUL_ATTEMPT_STATUSES = ['FAILED', 'EXPIRED', 'CANCELLED'];

    private const CAPTURE_ATTEMPT_ORDER = ['AUTHORIZED' => 0, 'CAPTURE_REQUESTED' => 1, 'SETTLED' => 2, 'PAID' => 3];

    public function __construct(private readonly Context $context, private readonly Customers $customers, private readonly Operations $operations, private readonly Observations $observations) {}

    public function create(Customer $customer, string $key, string $merchantOrderId, mixed $amount, string $currency, array $options = []): Intent
    {
        Database::assertOutsideTransaction();
        $customer = $this->confirmedCustomer($customer);
        $amount = Amount::canonical($amount, $currency);
        if (Amount::units($amount, $currency) === '0') {
            throw new ConflictException('A positive payable is required. Handle zero totals in the application.');
        }
        $orderIdLength = preg_match_all('/./us', $merchantOrderId);
        if ($orderIdLength === false || $orderIdLength < 1 || $orderIdLength > 64) {
            throw new ConflictException('A merchant order ID must contain 1 to 64 valid UTF-8 characters.');
        }
        $this->options($options, ['additional_info', 'descriptor', 'merchant_category_code', 'merchant_website_url', 'metadata', 'order', 'payment_method_options', 'return_url', 'risk_control_options']);
        $body = [...$options, 'amount' => $amount, 'currency' => $currency, 'merchant_order_id' => $merchantOrderId, 'customer_id' => $customer->remote_id];
        try {
            [$operation, $intent] = Database::connection()->transaction(function () use ($customer, $key, $body, $merchantOrderId, $amount, $currency): array {
                $operation = $this->operations->prepare($customer, $key, 'intent.create', $body);
                if ($operation->status === 'failed') {
                    throw new ConflictException('This Payments intent creation was rejected before association.', $operation->id);
                }
                if ($operation->status === 'superseded') {
                    app(CreationRetries::class)->assertCurrent($operation);
                }
                $intent = Intent::query()->firstOrCreate([...$this->context->attributes(), 'order_reservation' => $merchantOrderId], [
                    'merchant_order_id' => $merchantOrderId, 'customer_id' => $customer->id, 'operation_id' => $operation->id, 'amount' => $amount, 'currency' => $currency,
                ]);
                if ($intent->operation_id !== $operation->id || $intent->customer_id !== $customer->id) {
                    throw new ConflictException('This merchant order already has an original Payments intent.', $intent->operation_id);
                }

                return [$operation, $intent->refresh()];
            });
        } catch (QueryException) {
            throw new ConflictException('A concurrent command reserved this Payments order.');
        }
        if ($operation->status !== 'prepared') {
            return $this->recover($customer, $operation);
        }

        return $this->operations->execute($operation,
            fn () => app(Client::class)->sdk->payments()->paymentIntents()->create([...$operation->intent, 'request_id' => $operation->request_id]),
            fn (array $remote, Operation $acknowledgedOperation) => $this->confirm($customer, $intent, $acknowledgedOperation, $remote['id']),
        );
    }

    public function reconcile(Customer $customer, Intent $intent): Intent
    {
        $intent = $this->owned($customer, $intent);
        if ($intent->remote_id === null) {
            throw new ConflictException('Recover the original intent creation before reconciliation.', $intent->operation_id);
        }
        [$current] = $this->readCurrent($customer, $intent, $intent->remote_id);

        return $current;
    }

    public function bootstrap(Customer $customer, Intent $intent): BrowserIntent
    {
        $intent = $this->owned($customer, $intent);
        $this->assertBrowserCredentialsAllowed($customer);
        if ($intent->remote_id === null) {
            throw new ConflictException('An owned confirmed intent is required for browser bootstrap.');
        }
        [$intent, $remote] = $this->readCurrent($customer, $intent, $intent->remote_id);
        $this->assertBrowserCredentialsAllowed($customer);
        if (! is_string($remote['client_secret'] ?? null) || $remote['client_secret'] === '') {
            throw new EvidenceException('Provider did not return client bootstrap.');
        }

        return new BrowserIntent($intent, $remote['client_secret'], $remote['next_action'] ?? null);
    }

    public function paymentAttempt(Customer $customer, Intent $intent, ?string $attemptId = null): ?PaymentAttempt
    {
        $intent = $this->reconcile($customer, $intent);

        return $this->readAttempt($intent, $attemptId);
    }

    /** @return array{Intent, array} */
    private function readCurrent(Customer $customer, Intent $intent, string $id): array
    {
        return retry(3, function () use ($customer, $intent, $id): array {
            $current = $this->owned($customer, $intent);
            $remote = SdkResponseShape::normalize(app(Client::class)->sdk->payments()->paymentIntents()->retrieve($id));

            return [$this->observe($customer, $current, $remote, $id), $remote];
        }, when: fn (Throwable $exception): bool => $exception instanceof ConcurrentObservationException);
    }

    public function savedCardChallenge(Customer $customer, Intent $intent, string $consentId): BrowserChallenge
    {
        $customer = $this->confirmedCustomer($customer);
        $intent = $this->owned($customer, $intent);
        if ($intent->remote_id === null) {
            throw new ConflictException('A confirmed Payments intent is required for a saved-card challenge.');
        }
        $instrument = app(Instruments::class)->verified($customer, $consentId);
        $remote = SdkResponseShape::normalize(app(Client::class)->sdk->payments()->paymentIntents()->retrieve($intent->remote_id));
        $intent = $this->observe($customer, $intent, $remote, $intent->remote_id);
        if ($intent->status !== 'REQUIRES_CUSTOMER_ACTION') {
            throw new ConflictException('This Payments intent has no outstanding customer action.');
        }
        $attemptId = $this->latestAttemptId($remote);
        if ($attemptId === null) {
            throw new EvidenceException('The challenge response has no distinct current attempt identity.');
        }
        $requestId = $remote['request_id'] ?? null;
        $operations = Operation::query();
        $operations->where([
            ...$this->context->attributes(), 'customer_id' => $customer->id, 'kind' => 'intent.confirm', 'target_id' => $intent->remote_id,
        ])->whereIn('status', ['in_flight', 'ambiguous', 'acknowledged', 'succeeded']);
        $operation = is_string($requestId) ? (clone $operations)->where('request_id', $requestId)->first() : null;
        $operation ??= $operations->where('confirmation_attempt_id', $attemptId)->first();
        if ($operation === null || ($operation->intent['body']['payment_consent_id'] ?? null) !== $consentId
            || ($operation->intent['body']['triggered_by'] ?? 'merchant') !== 'merchant'
            || isset($operation->intent['body']['payment_method'])) {
            throw new OwnershipException('The outstanding customer action does not match the original saved-card confirmation.');
        }
        if ($attemptId === ($operation->confirmation_baseline['attempt_id'] ?? null)) {
            throw new EvidenceException('The challenge response has no distinct current attempt identity.');
        }
        $attempt = $requestId === $operation->request_id
            ? $this->readAttempt($intent, $attemptId)
            : $this->acknowledgedAttempt($intent, $operation, $remote);
        if ($attempt === null || $attempt->status !== 'AUTHENTICATION_REDIRECTED') {
            throw new EvidenceException('A canonical attempt awaiting authentication is required.');
        }
        $originalMethod = $operation->confirmation_baseline['consent_method_id'] ?? null;
        if (($attempt->consentId === null && $attempt->methodId === null)
            || ($originalMethod !== null && $originalMethod !== $instrument->method_id)
            || ($originalMethod === null && $attempt->methodId === null)
            || ($attempt->consentId !== null && $attempt->consentId !== $consentId)
            || ($attempt->methodId !== null && $attempt->methodId !== $instrument->method_id)) {
            throw new OwnershipException('The challenge attempt does not link to the original saved card.');
        }
        $action = $remote['next_action'] ?? null;
        $url = is_array($action) ? ($action['url'] ?? null) : null;
        if (! is_array($action) || ($action['type'] ?? null) !== 'redirect_iframe' || ($action['method'] ?? null) !== 'GET'
            || ! is_string($url) || filter_var($url, FILTER_VALIDATE_URL) === false
            || parse_url($url, PHP_URL_SCHEME) !== 'https' || parse_url($url, PHP_URL_USER) !== null) {
            throw new EvidenceException('Provider did not return a supported HTTPS saved-card challenge.');
        }
        $current = $this->owned($customer, $intent);
        if ($current->status !== $intent->status || ($current->snapshot['updated_at'] ?? null) !== $remote['updated_at']
            || $this->latestAttemptId($current->snapshot) !== $attempt->id) {
            throw new ConflictException('The Payments intent changed during its challenge read.');
        }
        app(Instruments::class)->assertUsableReservation($customer, $consentId);
        if ($this->reservedMethod($customer, $consentId) !== $instrument->method_id) {
            throw new ConflictException('The saved card changed during its challenge read.');
        }

        return new BrowserChallenge($attempt->paymentIntentId, $attempt->id, $url);
    }

    private function readAttempt(Intent $intent, ?string $attemptId = null): ?PaymentAttempt
    {
        $attemptId ??= $this->latestAttemptId($intent->snapshot);
        if ($attemptId === null) {
            return null;
        }
        if ($attemptId === '') {
            throw new EvidenceException('Payments attempt identity is missing.');
        }
        $remote = SdkResponseShape::normalize(app(Client::class)->sdk->payments()->paymentAttempts()->retrieve($attemptId));
        Proof::identity($remote, $attemptId, $this->context);
        if ($intent->remote_id === null || ($remote['payment_intent_id'] ?? null) !== $intent->remote_id
            || (isset($remote['currency']) && $remote['currency'] !== $intent->currency)) {
            throw new OwnershipException('Payments attempt does not belong to this intent and currency.');
        }
        if (! is_string($remote['status'] ?? null) || $remote['status'] === '') {
            throw new EvidenceException('Payments attempt has no canonical status.');
        }
        $failure = is_array($remote['failure_details'] ?? null) ? $remote['failure_details'] : [];
        $method = is_array($remote['payment_method'] ?? null) ? $remote['payment_method'] : [];
        $card = is_array($method['card'] ?? null) ? $method['card'] : [];
        $optional = static fn (mixed $value): ?string => is_string($value) && $value !== '' ? $value : null;

        return new PaymentAttempt(
            $attemptId, $intent->remote_id, $remote['status'], $optional($remote['failure_code'] ?? null),
            $optional($failure['code'] ?? null), $optional($failure['message'] ?? null) ?? $optional($remote['provider_original_response_description'] ?? null),
            $optional($remote['provider_original_response_code'] ?? null), $optional($card['brand'] ?? null),
            $optional($remote['payment_consent_id'] ?? null), $optional($method['id'] ?? null),
            isset($remote['captured_amount']) ? Amount::canonical($remote['captured_amount'], $intent->currency) : null,
            $optional($remote['merchant_advice_code'] ?? null),
        );
    }

    private function latestAttemptId(?array $snapshot): ?string
    {
        $attempt = $snapshot['latest_payment_attempt'] ?? null;
        $id = is_array($attempt) ? ($attempt['id'] ?? null) : null;

        return is_string($id) && $id !== '' ? $id : null;
    }

    /** Merchant-initiated saved-instrument charge; no raw card credentials accepted. */
    public function confirmWithConsent(Customer $customer, Intent $intent, string $key, string $consentId, array $options = []): Intent
    {
        Database::assertOutsideTransaction();
        $customer = $this->confirmedCustomer($customer);
        $this->options($options, ['return_url', 'payment_method_options']);
        if ($this->requiresInstrumentProof($key)) {
            app(Instruments::class)->verified($customer, $consentId);
        }

        return $this->action($customer, $intent, $key, 'confirm', [...$options, 'payment_consent_id' => $consentId], $consentId);
    }

    /** Customer-present tokenized method, collected by an eligible authorized browser client. */
    public function confirmWithMethod(Customer $customer, Intent $intent, string $key, string $methodId, array $options = []): Intent
    {
        Database::assertOutsideTransaction();
        $this->options($options, ['return_url', 'payment_method_options', 'device_data', 'payment_consent']);
        $customer = $this->confirmedCustomer($customer);
        if ($this->requiresInstrumentProof($key)) {
            app(Instruments::class)->observeMethod($customer, $methodId);
        }

        return $this->action($customer, $intent, $key, 'confirm', [...$options, 'payment_method' => ['id' => $methodId], 'triggered_by' => 'customer'], methodId: $methodId);
    }

    /** Browser 3DS/wallet return is a locator, never financial proof or a server PIN call. */
    public function continueConfirmation(Customer $customer, Intent $intent): Intent
    {
        return $this->reconcile($customer, $intent);
    }

    public function capture(Customer $customer, Intent $intent, string $key, mixed $amount): Intent
    {
        Database::assertOutsideTransaction();

        return $this->action($customer, $intent, $key, 'capture', ['amount' => Amount::canonical($amount, $intent->currency)]);
    }

    public function cancel(Customer $customer, Intent $intent, string $key, ?string $reason = null): Intent
    {
        Database::assertOutsideTransaction();

        return $this->action($customer, $intent, $key, 'cancel', $reason === null ? [] : ['cancellation_reason' => $reason]);
    }

    public function recover(Customer $customer, Operation $operation, ?string $operatorKnownId = null): Intent
    {
        app(CreationRetries::class)->assertCurrent($operation, $operatorKnownId);
        $this->context->assertModel($operation);
        $customer = $this->confirmedCustomer($customer);
        if ($operation->customer_id !== $customer->id || ! str_starts_with($operation->kind, 'intent.')) {
            throw new OwnershipException('Payments intent operation is not recoverable under this customer.');
        }
        if (! in_array($operation->status, ['in_flight', 'ambiguous', 'acknowledged', 'succeeded'], true)) {
            throw new ConflictException('Only an attempted Payments intent action can be recovered through reads.', $operation->id);
        }
        $intent = $operation->kind === 'intent.create'
            ? Intent::query()->where('operation_id', $operation->id)->firstOrFail()
            : Intent::query()->where('customer_id', $customer->id)->where('remote_id', $operation->target_id)->firstOrFail();
        if ($operation->status === 'succeeded') {
            return $this->reconcile($customer, $intent);
        }
        $id = $operation->remote_id ?? $operation->target_id ?? $operatorKnownId;
        $attemptedCreation = $operation->kind === 'intent.create' && in_array($operation->status, ['in_flight', 'ambiguous'], true);
        if (($id === null && ! $attemptedCreation) || ($operatorKnownId !== null && $id !== $operatorKnownId)) {
            throw new AmbiguousOperationException($operation->id);
        }
        try {
            if ($attemptedCreation) {
                $id ??= $this->discoverCreation($customer, $intent, $operation);
            }

            return $this->confirm($customer, $intent, $operation, $id);
        } catch (Throwable $exception) {
            throw new AmbiguousOperationException($operation->id, $exception);
        }
    }

    private function discoverCreation(Customer $customer, Intent $intent, Operation $operation): string
    {
        $order = $operation->intent['merchant_order_id'] ?? null;
        if (! is_string($order) || $order === '' || $order !== $intent->merchant_order_id) {
            throw new EvidenceException('Payments recovery has no consistent original merchant order.');
        }

        $resource = app(Client::class)->sdk->payments()->paymentIntents();

        return Proof::singleCreationCandidate(
            fn (int $page) => SdkResponseShape::normalize($resource->list(['merchant_order_id' => $order, 'page_num' => $page, 'page_size' => 2])),
            function (array $item) use ($order, $operation, $customer, $intent): void {
                Proof::identity($item, $item['id'], $this->context);
                foreach (['merchant_order_id' => $order, 'request_id' => $operation->request_id, 'customer_id' => $customer->remote_id, 'currency' => $intent->currency] as $field => $expected) {
                    if (array_key_exists($field, $item) && $item[$field] !== $expected) {
                        throw new EvidenceException('Payments intent list candidate contradicts the original creation.');
                    }
                }
                if (array_key_exists('amount', $item) && Amount::units($item['amount'], $intent->currency) !== Amount::units($intent->amount, $intent->currency)) {
                    throw new EvidenceException('Payments intent list candidate contradicts the original amount.');
                }
            },
        );
    }

    private function action(Customer $customer, Intent $intent, string $key, string $action, array $body, ?string $consentId = null, ?string $methodId = null): Intent
    {
        $customer = $this->confirmedCustomer($customer);
        $intent = $this->owned($customer, $intent);
        if ($intent->remote_id === null) {
            throw new ConflictException('Original intent must be recovered before another action.');
        }
        $operation = Database::connection()->transaction(function () use ($customer, $intent, $key, $action, $body, $consentId, $methodId): Operation {
            // Retain the existing identity for saved-card commands across the wire correction.
            $specification = $consentId === null ? $body : [...$body, 'triggered_by' => 'merchant'];
            $operation = $this->operations->prepare($customer, $key, 'intent.'.$action, ['body' => $body, 'before_captured' => $intent->captured_amount], $intent->remote_id, 'customer/'.$customer->id, $specification);
            if ($consentId !== null && $operation->status === 'prepared') {
                // Revocation uses the same customer lock. It cannot silently substitute
                // another instrument after this explicit command has been reserved.
                app(Instruments::class)->assertUsableReservation($customer, $consentId);
            }
            if ($methodId !== null && $operation->status === 'prepared') {
                app(Instruments::class)->assertMethodReservation($customer, $methodId);
            }

            return $operation;
        });
        if ($operation->status !== 'prepared') {
            return $this->recover($customer, $operation);
        }
        $canonical = $this->reconcile($customer, $intent);
        $allowed = match ($action) {
            'confirm' => ['REQUIRES_PAYMENT_METHOD'],
            'capture' => ['REQUIRES_CAPTURE'],
            'cancel' => ['REQUIRES_PAYMENT_METHOD', 'REQUIRES_CUSTOMER_ACTION', 'REQUIRES_CAPTURE'],
            default => throw new ConflictException('Unsupported Payments intent action.'),
        };
        if (! in_array($canonical->status, $allowed, true)) {
            $this->operations->rejectPrepared($operation);
            throw new ConflictException('Canonical intent is not eligible for this financial action.', $operation->id);
        }
        $attempt = null;
        if ($action === 'confirm') {
            try {
                $attempt = $this->readAttempt($canonical);
                if ($attempt !== null && ! in_array($attempt->status, self::UNSUCCESSFUL_ATTEMPT_STATUSES, true)) {
                    throw new ConflictException('An earlier attempt has no confirmed unsuccessful outcome.', $operation->id);
                }
            } catch (Throwable $exception) {
                $this->operations->rejectPrepared($operation);
                throw $exception;
            }
        }
        if ($action === 'capture') {
            $requested = Amount::units($body['amount'], $canonical->currency);
            if ($requested === '0' || $canonical->captured_amount === null
                || $canonical->captured_amount !== ($operation->intent['before_captured'] ?? null)
                || Amount::compare(Amount::add(Amount::units($canonical->captured_amount, $canonical->currency), $requested), Amount::units($canonical->amount, $canonical->currency)) > 0) {
                $this->operations->rejectPrepared($operation);
                throw new ConflictException('Capture exceeds the positively observed authorization.', $operation->id);
            }
        }

        try {
            return $this->operations->execute($operation,
                fn () => $this->sendAction($canonical, $operation, $action, $body),
                fn () => $this->confirm($customer, $canonical, $operation, $canonical->remote_id),
                function () use ($customer, $canonical, $consentId, $methodId, $operation, $action, $attempt): void {
                    if ($this->owned($customer, $canonical)->revision !== $canonical->revision) {
                        throw new ConflictException('Canonical intent changed before the financial action was claimed.', $operation->id);
                    }
                    if ($consentId !== null) {
                        app(Instruments::class)->assertUsableReservation($customer, $consentId);
                    }
                    if ($methodId !== null) {
                        app(Instruments::class)->assertMethodReservation($customer, $methodId);
                    }
                    if ($action === 'confirm') {
                        $operation->forceFill(['confirmation_baseline' => [
                            'attempt_id' => $attempt?->id,
                            'consent_method_id' => $consentId === null ? null : $this->reservedMethod($customer, $consentId),
                        ]])->save();
                    }
                },
                fn (string $code) => $this->rejectionGuard($customer, $canonical, $operation, $code),
            );
        } catch (EvidenceException|ConflictException $exception) {
            $this->operations->rejectPrepared($operation);
            throw $exception;
        }
    }

    private function sendAction(Intent $intent, Operation $operation, string $action, array $body): array
    {
        $remote = app(Client::class)->sdk->payments()->paymentIntents()->{$action}($intent->remote_id, [...$body, 'request_id' => $operation->request_id]);
        if ($action !== 'confirm' && $action !== 'capture') {
            return $remote;
        }
        $observation = SdkResponseShape::normalize($remote);
        Proof::identity($observation, $intent->remote_id, $this->context);
        if ($action === 'confirm') {
            $attemptId = $this->latestAttemptId($observation);
            if ($attemptId !== null && $attemptId !== ($operation->confirmation_baseline['attempt_id'] ?? null)) {
                $operation->forceFill(['confirmation_attempt_id' => $attemptId])->save();
            }
        } elseif (isset($observation['captured_amount']) && is_string($observation['updated_at'] ?? null)) {
            $operation->forceFill(['mutation_evidence' => [
                'captured_amount' => Amount::canonical($observation['captured_amount'], $intent->currency),
                'updated_at' => Proof::timestamp($observation['updated_at']),
            ]])->save();
        }

        return $remote;
    }

    /** Prove the specific attempt acknowledged by Confirm if Retrieve still echoes Create. */
    private function acknowledgedAttempt(Intent $intent, Operation $operation, array $remote): PaymentAttempt
    {
        $attemptId = $operation->confirmation_attempt_id;
        $creation = Operation::query()->findOrFail($intent->operation_id);
        if ($operation->kind !== 'intent.confirm' || $operation->target_id !== $intent->remote_id
            || $operation->confirmation_baseline === null || $attemptId === null
            || $attemptId === $operation->confirmation_baseline['attempt_id'] || $attemptId !== $this->latestAttemptId($remote)
            || ($remote['request_id'] ?? null) !== $creation->request_id
            || $creation->kind !== 'intent.create' || $creation->remote_id !== $intent->remote_id || $creation->customer_id !== $intent->customer_id) {
            throw new EvidenceException('Canonical intent does not correlate to the original financial action.');
        }
        $this->context->assertModel($creation);
        Proof::identity($remote, $intent->remote_id, $this->context);
        $attempt = $this->readAttempt($intent, $attemptId);
        if ($attempt === null || ! $this->matchesConfirmationInstrument($attempt, $operation)) {
            throw new OwnershipException('The acknowledged confirmation attempt does not reference the original payment instrument.');
        }

        $compatible = match ($remote['status'] ?? null) {
            'REQUIRES_CAPTURE' => $attempt->status === 'AUTHORIZED',
            'REQUIRES_CUSTOMER_ACTION' => $attempt->status === 'AUTHENTICATION_REDIRECTED',
            'REQUIRES_PAYMENT_METHOD' => in_array($attempt->status, self::UNSUCCESSFUL_ATTEMPT_STATUSES, true),
            'SUCCEEDED' => in_array($attempt->status, ['CAPTURE_REQUESTED', 'SETTLED', 'PAID'], true)
                && $attempt->capturedAmount !== null && Amount::units($attempt->capturedAmount, $intent->currency) !== '0'
                && Amount::canonical($remote['captured_amount'] ?? null, $intent->currency) === $attempt->capturedAmount,
            default => false,
        };
        if (! $compatible) {
            throw new EvidenceException('Canonical intent and acknowledged attempt do not agree on the saved-card outcome.');
        }

        return $attempt;
    }

    private function matchesConfirmationInstrument(PaymentAttempt $attempt, Operation $operation): bool
    {
        $body = $operation->intent['body'];
        $consentId = $body['payment_consent_id'] ?? null;
        if ($consentId === null) {
            return $attempt->methodId !== null && $attempt->methodId === ($body['payment_method']['id'] ?? null);
        }
        $methodId = $operation->confirmation_baseline['consent_method_id'] ?? null;

        return $methodId !== null && ($attempt->consentId !== null || $attempt->methodId !== null)
            && ($attempt->consentId === null || $attempt->consentId === $consentId)
            && ($attempt->methodId === null || $attempt->methodId === $methodId);
    }

    /** @return (Closure():bool)|null */
    private function rejectionGuard(Customer $customer, Intent $before, Operation $operation, string $code): ?Closure
    {
        // These are documented Payments refusals for the specific write, excluding transient and duplicate responses.
        $allowed = match ($operation->kind) {
            'intent.confirm' => ['authentication_declined', 'issuer_declined', 'no_3ds_liability_shift', 'provider_declined', 'risk_declined'],
            'intent.capture' => ['amount_above_limit', 'invalid_status_for_operation'],
            'intent.cancel' => ['invalid_status_for_operation'],
            default => [],
        };
        if (! in_array($code, $allowed, true)) {
            return null;
        }
        $current = $this->reconcile($customer, $before);
        $unchanged = function () use ($current): bool {
            $query = Intent::query()->whereKey($current->id);
            $query->lockForUpdate();

            return $query->firstOrFail()->revision === $current->revision;
        };
        if ($operation->kind === 'intent.cancel') {
            return $current->status !== 'CANCELLED' ? $unchanged : null;
        }
        if ($current->captured_amount !== $before->captured_amount || $current->status === 'CANCELLED') {
            return null;
        }
        if ($operation->kind !== 'intent.confirm') {
            return $unchanged;
        }
        if ($current->status !== 'REQUIRES_PAYMENT_METHOD' || $operation->confirmation_baseline === null) {
            return null;
        }
        if ($this->latestAttemptId($current->snapshot) === $operation->confirmation_baseline['attempt_id']) {
            return $unchanged;
        }
        $attempt = $this->readAttempt($current);

        return $attempt?->status === 'FAILED' && $this->matchesConfirmationInstrument($attempt, $operation) ? $unchanged : null;
    }

    private function confirm(Customer $customer, Intent $intent, Operation $operation, string $id): Intent
    {
        $retries = app(CreationRetries::class);

        return $retries->during($operation, fn () => retry(3, function () use ($customer, $intent, $operation, $id): Intent {
            $proven = $this->provenIntent($customer, $intent, $operation, $id);
            if ($proven !== null) {
                return $proven;
            }
            try {
                return $this->confirmCurrent($customer, $this->owned($customer, $intent), $operation, $id);
            } catch (ConcurrentObservationException|EvidenceException $exception) {
                // A receipt can commit this action before the response reaches projection or correlation.
                return $this->provenIntent($customer, $intent, $operation, $id) ?? throw $exception;
            }
        }, when: fn (Throwable $exception): bool => $exception instanceof ConcurrentObservationException));
    }

    private function provenIntent(Customer $customer, Intent $intent, Operation $operation, string $id): ?Intent
    {
        app(CreationRetries::class)->assertCurrent($operation, $id);
        if ($operation->status !== 'succeeded') {
            return null;
        }
        $current = $this->owned($customer, $intent);
        if ($operation->remote_id !== $id || $current->remote_id !== $id
            || ($operation->kind === 'intent.create' ? $current->operation_id !== $operation->id : $operation->target_id !== $id)) {
            throw new EvidenceException('Proven Payments action contradicts the acknowledged intent.');
        }

        return $current;
    }

    private function confirmCurrent(Customer $customer, Intent $intent, Operation $operation, string $id): Intent
    {
        $remote = SdkResponseShape::normalize(app(Client::class)->sdk->payments()->paymentIntents()->retrieve($id));
        $attempt = null;
        if (($remote['request_id'] ?? null) !== $operation->request_id) {
            $attempt = match ($operation->kind) {
                'intent.confirm' => $this->acknowledgedAttempt($intent, $operation, $remote),
                'intent.cancel' => $this->assertTerminatedWithoutCapture($intent, $operation, $remote),
                'intent.capture' => $this->assertAcknowledgedCapture($intent, $operation, $remote),
                default => throw new EvidenceException('Canonical intent does not correlate to the original action.'),
            };
        }

        $attemptId = $this->latestAttemptId($remote);
        if ($operation->kind === 'intent.confirm' && ($remote['status'] ?? null) === 'REQUIRES_PAYMENT_METHOD'
            && $operation->confirmation_baseline !== null && $attemptId !== null && $attemptId !== $operation->confirmation_baseline['attempt_id']) {
            $attempt ??= $this->readAttempt($intent, $attemptId);
        }

        return $this->observe($customer, $intent, $remote, $id, $operation, $attempt);
    }

    private function recordActionOutcome(Intent $result, Operation $operation, ?PaymentAttempt $attempt): void
    {
        if ($operation->remote_id === null) {
            $operation->forceFill(['remote_id' => $result->remote_id])->save();
        }
        $fulfilled = match ($operation->kind) {
            'intent.capture' => $result->captured_amount !== null
                && Amount::compare(Amount::units($result->captured_amount, $result->currency), Amount::add(Amount::units($operation->intent['before_captured'] ?? '0', $result->currency), Amount::units($operation->intent['body']['amount'], $result->currency))) >= 0,
            'intent.cancel' => $result->status === 'CANCELLED',
            'intent.confirm' => $result->status !== 'REQUIRES_PAYMENT_METHOD' || in_array($attempt?->status, self::UNSUCCESSFUL_ATTEMPT_STATUSES, true),
            default => true,
        };
        if (! $fulfilled) {
            Operation::query()->whereKey($operation->id)->whereIn('status', ['in_flight', 'ambiguous', 'acknowledged'])->update(['status' => 'acknowledged', 'error_code' => 'financial_effect_unconfirmed']);
        } else {
            $this->operations->succeed($operation);
        }
    }

    private function assertTerminatedWithoutCapture(Intent $intent, Operation $operation, array $remote): null
    {
        $before = $operation->intent['before_captured'] ?? null;
        if (($remote['status'] ?? null) !== 'CANCELLED' || $before === null
            || ! isset($remote['captured_amount']) || Amount::canonical($remote['captured_amount'], $intent->currency) !== $before) {
            throw new EvidenceException('Canonical intent does not prove cancellation without further capture.');
        }

        return null;
    }

    private function assertAcknowledgedCapture(Intent $intent, Operation $operation, array $remote): null
    {
        $evidence = $operation->mutation_evidence;
        $before = $operation->intent['before_captured'] ?? null;
        if ($evidence === null || $before === null || ! isset($remote['captured_amount'])
            || Amount::units($evidence['captured_amount'], $intent->currency) !== Amount::add(Amount::units($before, $intent->currency), Amount::units($operation->intent['body']['amount'], $intent->currency))
            || Amount::canonical($remote['captured_amount'], $intent->currency) !== $evidence['captured_amount']
            || Timestamp::compare(Proof::timestamp($remote['updated_at'] ?? null), $evidence['updated_at']) < 0) {
            throw new EvidenceException('Canonical intent does not prove the specifically acknowledged capture.');
        }

        return null;
    }

    private function observe(Customer $customer, Intent $intent, array $remote, string $id, ?Operation $operation = null, ?PaymentAttempt $attempt = null): Intent
    {
        $customer = $this->confirmedCustomer($customer);
        Proof::identity($remote, $id, $this->context);
        if (($remote['customer_id'] ?? null) !== $customer->remote_id || ($remote['currency'] ?? null) !== $intent->currency
            || ($remote['merchant_order_id'] ?? null) !== $intent->merchant_order_id
            || Amount::units($remote['amount'] ?? null, $intent->currency) !== Amount::units($intent->amount, $intent->currency)) {
            throw new OwnershipException('Canonical Payments intent does not match original owner, order or amount.');
        }
        if (! is_string($remote['status'] ?? null) || $remote['status'] === '') {
            throw new EvidenceException('Payments intent has no canonical status.');
        }
        if (! is_string($remote['updated_at'] ?? null)) {
            throw new EvidenceException('Payments intent has no versioned observation timestamp.');
        }
        Timestamp::compare($remote['updated_at'], $remote['updated_at']);
        $captured = isset($remote['captured_amount']) ? Amount::canonical($remote['captured_amount'], $intent->currency) : null;
        if ($captured !== null && Amount::compare(Amount::units($captured, $intent->currency), Amount::units($intent->amount, $intent->currency)) > 0) {
            throw new EvidenceException('Captured observation exceeds original intent amount.');
        }

        $attemptId = $this->latestAttemptId($remote);
        if (isset($remote['latest_payment_attempt']) && $attemptId === null) {
            throw new EvidenceException('Latest Payments attempt has no canonical identity.');
        }

        return Database::connection()->transaction(function () use ($customer, $intent, $remote, $id, $captured, $attemptId, $operation, $attempt): Intent {
            // The operation guard refreshes and locks the original row before projecting.
            app(CommitGuard::class)->assertMayCommit();
            if ($operation !== null && (! in_array($operation->status, ['in_flight', 'ambiguous', 'acknowledged', 'succeeded'], true)
                || ($operation->remote_id !== null && $operation->remote_id !== $id))) {
                throw new ConflictException('Payments operation changed during canonical confirmation.', $operation->id);
            }
            $current = $this->owned($customer, $intent);
            if ($current->remote_id !== null && $current->remote_id !== $id) {
                throw new ConflictException('Intent identity changed during canonical observation.');
            }
            if ($current->revision !== $intent->revision) {
                throw new ConcurrentObservationException('Intent changed during canonical observation.');
            }
            $previous = $current->snapshot['updated_at'] ?? null;
            $versionOrder = is_string($previous) ? Timestamp::compare($remote['updated_at'], $previous) : 1;
            if ($versionOrder < 0) {
                throw new StaleObservationException('Payments intent observation is older than retained evidence.');
            }
            $previousAttemptId = $this->latestAttemptId($current->snapshot);
            $attemptStatus = Proof::identifier($remote['latest_payment_attempt']['status'] ?? null);
            $attemptUpdatedAt = $remote['latest_payment_attempt']['updated_at'] ?? null;
            $previousStatus = Proof::identifier($current->snapshot['latest_payment_attempt']['status'] ?? null);
            $previousUpdate = $current->snapshot['latest_payment_attempt']['updated_at'] ?? null;
            $attemptStatusChanged = $attemptStatus !== null && $previousStatus !== null && $attemptStatus !== $previousStatus;
            $attemptOrder = $previousAttemptId !== null && ($attemptId === null || $attemptId === $previousAttemptId)
                && is_string($attemptUpdatedAt) && is_string($previousUpdate)
                ? Timestamp::compare($attemptUpdatedAt, $previousUpdate) : $versionOrder;
            $sameVersionUncaptured = $versionOrder === 0
                && $attemptId !== null && $attemptId === $previousAttemptId
                && is_string($attemptUpdatedAt) && is_string($previousUpdate) && $attemptOrder >= 0
                && $current->captured_amount !== null && Amount::units($current->captured_amount, $current->currency) === '0';
            $sameVersionReceived = $sameVersionUncaptured && $current->status === 'REQUIRES_PAYMENT_METHOD' && $previousStatus === 'RECEIVED';
            $sameVersionCapture = $sameVersionReceived && $attemptStatus !== null && isset(self::CAPTURE_ATTEMPT_ORDER[$attemptStatus])
                && $remote['status'] === 'SUCCEEDED'
                && $captured === Amount::canonical($current->amount, $current->currency);
            // Cancellation can close the Intent in the same second without changing a refused Attempt.
            $sameVersionCancellation = $sameVersionUncaptured && $remote['status'] === 'CANCELLED'
                && $captured === $current->captured_amount
                && $this->supportsSameVersionCancellation($current->status, $previousStatus, $attemptStatus);
            if ($versionOrder === 0 && ! $sameVersionCapture && ! $sameVersionCancellation
                && ($current->status !== $remote['status'] || $current->captured_amount !== $captured
                    || ($current->status === 'CANCELLED' && $attemptStatusChanged)
                    || ($previousAttemptId !== null && $attemptId !== null && $previousAttemptId !== $attemptId))) {
                throw new EvidenceException('Equal-version Payments observations contain contradictory financial evidence.');
            }
            if ($previousAttemptId !== null && ($attemptId === null || $attemptId === $previousAttemptId)) {
                $attemptAdvanced = $sameVersionCapture
                    || ($versionOrder > 0 && $attemptOrder === 0 && $previousStatus === 'RECEIVED'
                        && $this->supportsReceivedOutcome($current, $remote['status'], $attemptStatus, $captured))
                    || ($sameVersionCancellation && $attemptStatusChanged)
                    || ($sameVersionReceived && $attemptOrder === 0 && in_array($attemptStatus, self::UNSUCCESSFUL_ATTEMPT_STATUSES, true))
                    || ($attemptOrder === 0 && isset(self::CAPTURE_ATTEMPT_ORDER[$previousStatus], self::CAPTURE_ATTEMPT_ORDER[$attemptStatus])
                        && self::CAPTURE_ATTEMPT_ORDER[$attemptStatus] > self::CAPTURE_ATTEMPT_ORDER[$previousStatus]);
                if ($attemptStatusChanged && $attemptOrder <= 0 && ! $attemptAdvanced) {
                    throw new EvidenceException('Payments attempt status contradicts the retained version.');
                }
                if ($attemptAdvanced && ! is_string($attemptUpdatedAt)) {
                    $attemptUpdatedAt = $previousUpdate;
                }
                if ($previousStatus !== null && ($attemptStatus === null || $attemptOrder < 0)) {
                    $attemptStatus = $previousStatus;
                    $attemptUpdatedAt = $previousUpdate;
                }
            }
            $changed = Intent::query()->whereKey($current->id)->where('revision', $current->revision)->update([
                'revision' => $current->revision + 1,
            ]);
            if ($changed !== 1) {
                throw new ConcurrentObservationException('Concurrent intent observation must be refreshed.');
            }
            $snapshot = SubscriptionSynchronizer::sanitize($remote);
            unset($snapshot['next_action'], $snapshot['authentication_data']);
            $observedAttemptId = $attemptId ?? $previousAttemptId;
            if ($observedAttemptId !== null) {
                $snapshot['latest_payment_attempt'] ??= ['id' => $observedAttemptId];
                unset($snapshot['latest_payment_attempt']['next_action'], $snapshot['latest_payment_attempt']['authentication_data']);
                if ($attemptStatus !== null) {
                    $snapshot['latest_payment_attempt']['status'] = $attemptStatus;
                }
                if (is_string($attemptUpdatedAt)) {
                    $snapshot['latest_payment_attempt']['updated_at'] = $attemptUpdatedAt;
                } else {
                    unset($snapshot['latest_payment_attempt']['updated_at']);
                }
            }
            $current->forceFill(['remote_id' => $id, 'status' => $remote['status'], 'captured_amount' => $captured, 'snapshot' => $snapshot])->save();
            $financial = ['remote_id' => $id, 'status' => $current->status, 'amount' => $current->amount, 'currency' => $current->currency,
                'captured_amount' => $captured, 'financial_identity' => 'payment_intent/'.$id];
            $this->observations->record($current, $financial + ($observedAttemptId !== null && $attemptStatus !== null
                ? ['payment_attempt_id' => $observedAttemptId, 'payment_attempt_status' => $attemptStatus] : []));
            if ($operation !== null) {
                $this->recordActionOutcome($current, $operation, $attempt);
            }

            return $current->refresh();
        });
    }

    // The Intent can catch up to a RECEIVED Attempt without the Attempt timestamp changing.
    private function supportsReceivedOutcome(Intent $current, string $intentStatus, ?string $attemptStatus, ?string $captured): bool
    {
        if ($current->status === 'CANCELLED' && $intentStatus !== 'CANCELLED') {
            return false;
        }
        if (isset(self::CAPTURE_ATTEMPT_ORDER[$attemptStatus])) {
            return $intentStatus !== 'CANCELLED';
        }

        return in_array($attemptStatus, self::UNSUCCESSFUL_ATTEMPT_STATUSES, true)
            && $captured !== null && $captured === $current->captured_amount
            && Amount::units($captured, $current->currency) === '0';
    }

    private function supportsSameVersionCancellation(string $intentStatus, ?string $previousStatus, ?string $attemptStatus): bool
    {
        if ($intentStatus === 'REQUIRES_PAYMENT_METHOD' && in_array($previousStatus, self::UNSUCCESSFUL_ATTEMPT_STATUSES, true)) {
            return $attemptStatus === $previousStatus;
        }

        return ($attemptStatus === $previousStatus || $attemptStatus === 'CANCELLED') && match ($intentStatus) {
            'REQUIRES_PAYMENT_METHOD' => $previousStatus === 'RECEIVED',
            'REQUIRES_CUSTOMER_ACTION' => $previousStatus === 'AUTHENTICATION_REDIRECTED',
            'REQUIRES_CAPTURE' => $previousStatus === 'AUTHORIZED',
            'CANCELLED' => in_array($previousStatus, ['RECEIVED', 'AUTHENTICATION_REDIRECTED', 'AUTHORIZED'], true),
            default => false,
        };
    }

    public function owned(Customer $customer, Intent $intent): Intent
    {
        $this->context->assertModel($intent);
        $customer = $this->customers->current($customer);
        $current = Intent::query()->find($intent->id);
        if ($current === null || $current->customer_id !== $customer->id) {
            throw new OwnershipException('Payments intent belongs to another customer or was removed.');
        }
        $this->context->assertModel($current);

        return $current;
    }

    private function reservedMethod(Customer $customer, string $consentId): ?string
    {
        return Instrument::query()->where([
            ...$this->context->attributes(), 'customer_id' => $customer->id, 'remote_id' => $consentId,
        ])->firstOrFail()->method_id;
    }

    private function confirmedCustomer(Customer $customer): Customer
    {
        $customer = $this->customers->current($customer);
        if ($customer->remote_id === null) {
            throw new ConflictException('A confirmed Payments customer is required.');
        }

        return $customer;
    }

    private function assertBrowserCredentialsAllowed(Customer $customer): void
    {
        if ($this->customers->current($customer)->disabled_at !== null) {
            throw new ConflictException('Offboarded customers cannot receive browser payment credentials.');
        }
    }

    private function requiresInstrumentProof(string $key): bool
    {
        Operations::validateKey($key);
        $operation = Operation::query()->where([...$this->context->attributes(), 'action_key' => $key])->first();

        // The action still verifies the original customer/target/body hash before recovering.
        return $operation === null || $operation->status === 'prepared';
    }

    private function options(array $options, array $allowed): void
    {
        if (array_diff(array_keys($options), $allowed) !== []) {
            throw new ConflictException('Payments owner, amount, account, target and request identity cannot be overridden.');
        }
    }
}
