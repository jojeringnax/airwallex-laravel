<?php

declare(strict_types=1);

namespace Jojeringnax\AirwallexLaravel\Payments;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Jojeringnax\AirwallexLaravel\Exception\AmbiguousOperationException;
use Jojeringnax\AirwallexLaravel\Exception\ConcurrentObservationException;
use Jojeringnax\AirwallexLaravel\Exception\ConflictException;
use Jojeringnax\AirwallexLaravel\Exception\EvidenceException;
use Jojeringnax\AirwallexLaravel\Exception\OwnershipException;
use Jojeringnax\AirwallexLaravel\Exception\StaleObservationException;
use Jojeringnax\AirwallexLaravel\Payments\Models\Customer;
use Jojeringnax\AirwallexLaravel\Payments\Models\Intent;
use Jojeringnax\AirwallexLaravel\Payments\Models\Operation;
use Jojeringnax\AirwallexLaravel\Payments\Models\Refund;
use Jojeringnax\AirwallexLaravel\Services\CommitGuard;
use Jojeringnax\AirwallexLaravel\Services\CreationRetries;
use Jojeringnax\AirwallexLaravel\Services\ReceiptOutcome;
use Jojeringnax\AirwallexLaravel\Services\SubscriptionSynchronizer;
use Jojeringnax\AirwallexLaravel\Support\Database;
use Jojeringnax\AirwallexLaravel\Support\SdkResponseShape;
use Jojeringnax\AirwallexLaravel\Timestamp;
use Throwable;

class Refunds
{
    public function __construct(private readonly Context $context, private readonly Customers $customers, private readonly Intents $intents, private readonly Operations $operations, private readonly Observations $observations) {}

    public function create(Customer $customer, Intent $intent, string $key, mixed $amount, array $options = []): Refund
    {
        Database::assertOutsideTransaction();
        $customer = $this->customers->current($customer);
        $intent = $this->intents->owned($customer, $intent);
        $amount = Amount::canonical($amount, $intent->currency);
        if (Amount::units($amount, $intent->currency) === '0' || $intent->remote_id === null
            || array_diff(array_keys($options), ['reason', 'metadata']) !== []) {
            throw new ConflictException('A positive explicit refund on an owned confirmed intent is required; targets/currency/request identity cannot be overridden.');
        }
        $body = [...$options, 'amount' => $amount, 'payment_intent_id' => $intent->remote_id];
        try {
            [$operation, $refund] = Database::connection()->transaction(function () use ($customer, $intent, $key, $body, $amount): array {
                $operation = $this->operations->prepare($customer, $key, 'refund.create', $body);
                $refund = Refund::query()->firstOrCreate(['operation_id' => $operation->id], [
                    ...$this->context->attributes(), 'customer_id' => $customer->id, 'intent_id' => $intent->id, 'amount' => $amount, 'currency' => $intent->currency,
                ]);
                if ($refund->customer_id !== $customer->id || $refund->intent_id !== $intent->id || $refund->amount !== $amount || $refund->currency !== $intent->currency) {
                    throw new OwnershipException('Refund command is already associated with a different original payment.');
                }

                return [$operation, $refund->refresh()];
            });
        } catch (QueryException) {
            throw new ConflictException('A concurrent refund holds the original payment reservation.');
        }
        if ($operation->status !== 'prepared') {
            return $this->recover($customer, $operation);
        }
        try {
            $canonical = $this->intents->reconcile($customer, $intent);
            $remote = $this->allRemote($canonical);
            $check = function () use ($customer, $canonical, $remote, $refund): void {
                $current = $this->intents->owned($customer, $canonical);
                if ($current->revision !== $canonical->revision) {
                    throw new ConcurrentObservationException('Payments intent changed before the refund could be claimed.', $refund->operation_id);
                }
                if (! $current->paid()) {
                    throw new ConflictException('Refund requires a canonical successful capture.');
                }
                $available = $this->availableUnits($current, $remote, $refund->id);
                if (Amount::compare(Amount::units($refund->amount, $refund->currency), $available) > 0) {
                    throw new ConflictException('Refund exceeds the conservatively observed unreserved captured amount.');
                }
            };
            Database::connection()->transaction(function () use ($customer, $check): void {
                $this->lockCustomer($customer);
                $check();
            });

            return $this->operations->execute($operation,
                fn () => app(Client::class)->sdk->payments()->refunds()->create([...$operation->intent, 'request_id' => $operation->request_id]),
                fn (array $response) => $this->confirm($customer, $refund, $operation, $response['id']),
                $check,
                fn (string $code) => in_array($code, ['amount_above_limit', 'invalid_status_for_operation'], true)
                    ? $this->rejectionGuard($canonical, $operation, $refund) : null,
            );
        } catch (ConcurrentObservationException|StaleObservationException) {
            // The preflight did not claim the write. Keep its original key available for retry.
            throw new ConcurrentObservationException('Refresh the original Payments intent and retry the same refund command.', $operation->id);
        } catch (Throwable $error) {
            // Only an unattempted local precondition can release its financial mutex.
            $this->operations->rejectPrepared($operation);
            throw $error;
        }
    }

    /** @return (Closure():bool)|null */
    private function rejectionGuard(Intent $intent, Operation $operation, Refund $refund): ?Closure
    {
        foreach ($this->allRemote($intent) as $row) {
            $requestId = Proof::identifier($row['request_id'] ?? null);
            if ($requestId === null || $requestId === $operation->request_id) {
                return null;
            }
        }

        return function () use ($intent, $refund): bool {
            $intents = Intent::query()->whereKey($intent->id);
            $intents->lockForUpdate();
            $currentIntent = $intents->firstOrFail();
            $refunds = Refund::query()->whereKey($refund->id);
            $refunds->lockForUpdate();
            $current = $refunds->firstOrFail();

            return $currentIntent->revision === $intent->revision && $current->revision === $refund->revision && $current->remote_id === null;
        };
    }

    public function refundableAmount(Customer $customer, Intent $intent): string
    {
        $customer = $this->customers->current($customer);
        $intent = $this->intents->reconcile($customer, $this->intents->owned($customer, $intent));
        $remote = $this->allRemote($intent);

        return Database::connection()->transaction(function () use ($customer, $intent, $remote): string {
            $this->lockCustomer($customer);
            $current = $this->intents->owned($customer, $intent);
            if ($current->revision !== $intent->revision || ! $current->paid()) {
                throw new EvidenceException('Refundable amount requires fresh positive captured evidence.');
            }

            return Amount::fromMinor($this->availableUnits($current, $remote), $current->currency);
        });
    }

    public function reconcile(Customer $customer, Refund $refund): Refund
    {
        [$customer, $refund, $intent] = $this->owned($customer, $refund);
        if ($refund->remote_id === null) {
            throw new ConflictException('Recover the original refund operation before reconciliation.', $refund->operation_id);
        }
        $intent = $this->intents->reconcile($customer, $intent);
        $operation = $refund->operation_id === null ? null : Operation::query()->findOrFail($refund->operation_id);

        return $this->observe($customer, $refund, $intent, $operation, $refund->remote_id);
    }

    /** @return list<Refund> */
    public function reconcileAll(Customer $customer, Intent $intent): array
    {
        $intent = $this->intents->reconcile($customer, $intent);
        if (! $intent->paid()) {
            throw new EvidenceException('Refund discovery requires fresh positive captured evidence.');
        }

        $result = [];
        foreach ($this->allRemote($intent) as $row) {
            $remote = $this->retrieve($row['id']);
            $refund = $this->adopt($customer, $intent, $remote);
            if ($refund !== null) {
                $result[] = $refund;
                $intent = $this->intents->owned($customer, $intent);
            }
        }

        return $result;
    }

    /** @internal Signed locator path. Ownership is established entirely from canonical records. */
    public function observeById(string $id): ReceiptOutcome
    {
        $remote = $this->retrieve($id);
        $attempt = $this->readLinkedAttempt($remote);
        $intentId = $remote['payment_intent_id'] ?? $attempt['payment_intent_id'] ?? null;
        if (! is_string($intentId) || $intentId === '') {
            throw new EvidenceException('Refund has no provable original payment linkage.');
        }
        $intent = Intent::query()->where([...$this->context->attributes(), 'remote_id' => $intentId])->first();
        if ($intent === null) {
            return new ReceiptOutcome('ignored', 'unknown_resource');
        }

        $customer = Customer::query()->where($this->context->attributes())->findOrFail($intent->customer_id);
        $intent = $this->intents->reconcile($customer, $intent);
        $refund = $this->adopt($customer, $intent, $remote, $attempt);

        return $refund === null
            ? new ReceiptOutcome('quarantined', 'superseded_creation_locator')
            : new ReceiptOutcome('processed', 'canonical_observed');
    }

    public function recover(Customer $customer, Operation $operation, ?string $knownId = null): Refund
    {
        app(CreationRetries::class)->assertCurrent($operation, $knownId);
        $this->context->assertModel($operation);
        $operation = Operation::query()->findOrFail($operation->id);
        $this->context->assertModel($operation);
        $customer = $this->customers->current($customer);
        if ($operation->customer_id !== $customer->id || $operation->kind !== 'refund.create') {
            throw new OwnershipException('Refund operation does not belong to this Payments customer.');
        }
        if (! in_array($operation->status, ['in_flight', 'ambiguous', 'acknowledged', 'succeeded'], true)) {
            throw new ConflictException('Read recovery cannot submit an unattempted or rejected refund.', $operation->id);
        }
        $refund = Refund::query()->where('operation_id', $operation->id)->firstOrFail();
        $id = $operation->remote_id ?? $refund->remote_id ?? $knownId;
        if ($id === null) {
            throw new AmbiguousOperationException($operation->id);
        }
        if ($knownId !== null && $id !== $knownId) {
            throw new OwnershipException('Refund recovery cannot replace its original recorded identity.');
        }
        try {
            return $this->confirm($customer, $refund, $operation, $id);
        } catch (Throwable $error) {
            throw new AmbiguousOperationException($operation->id, $error);
        }
    }

    private function confirm(Customer $customer, Refund $refund, Operation $operation, string $id): Refund
    {
        return app(CreationRetries::class)->during($operation, fn () => $this->confirmCurrent($customer, $refund, $operation, $id));
    }

    private function confirmCurrent(Customer $customer, Refund $refund, Operation $operation, string $id): Refund
    {
        [$customer, $refund, $intent] = $this->owned($customer, $refund);
        $intent = $this->intents->reconcile($customer, $intent);

        return $this->observe($customer, $refund, $intent, $operation, $id);
    }

    private function observe(Customer $customer, Refund $refund, Intent $intent, ?Operation $operation, string $id): Refund
    {
        $remote = $this->retrieve($id);
        $this->proof($remote, $intent, external: $operation === null);
        if (($operation !== null && ($remote['request_id'] ?? null) !== $operation->request_id)
            || Amount::units($remote['amount'], $intent->currency) !== Amount::units($refund->amount, $intent->currency)) {
            throw new EvidenceException('Canonical refund does not correlate to the original request and exact reserved amount.');
        }

        return Database::connection()->transaction(function () use ($customer, $refund, $intent, $operation, $remote, $id): Refund {
            $this->lockCustomer($customer);
            if ($operation !== null) {
                $operations = Operation::query()->whereKey($operation->id);
                $operations->lockForUpdate();
                $operation = $operations->firstOrFail();
                if (! in_array($operation->status, ['in_flight', 'ambiguous', 'acknowledged', 'succeeded'], true)
                    || ($operation->remote_id !== null && $operation->remote_id !== $id)) {
                    throw new ConflictException('Refund operation changed during canonical observation.', $operation->id);
                }
            }
            [, $current, $currentIntent] = $this->owned($customer, $refund);
            if ($current->remote_id !== null && $current->remote_id !== $id) {
                throw new ConflictException('Refund identity changed during canonical observation.');
            }
            if ($current->revision !== $refund->revision || $currentIntent->revision !== $intent->revision) {
                throw new ConcurrentObservationException('Refund or its original payment changed during canonical observation.');
            }

            $projected = $this->project($current, $currentIntent, $remote);
            if ($operation !== null) {
                if ($operation->remote_id === null) {
                    $operation->forceFill(['remote_id' => $id])->save();
                }
                $this->operations->succeed($operation);
            }

            return $projected;
        });
    }

    private function adopt(Customer $customer, Intent $intent, array $remote, ?array $attempt = null): ?Refund
    {
        $attempt = $this->proof($remote, $intent, $attempt);
        $operation = $this->operationFor($remote);
        if ($operation !== null) {
            if (app(CreationRetries::class)->quarantined($operation, $remote['id'])) {
                return null;
            }

            return $this->recover($customer, $operation, $remote['id']);
        }

        $this->assertCapture($remote, $intent, $attempt);
        $amount = Amount::canonical($remote['amount'], $intent->currency);
        $id = $remote['id'];

        return Database::connection()->transaction(function () use ($customer, $intent, $remote, $id, $amount): Refund {
            $this->lockCustomer($customer);
            $currentIntent = $this->intents->owned($customer, $intent);
            if ($currentIntent->revision !== $intent->revision || $this->operationFor($remote) !== null) {
                throw new ConflictException('Refund or its original payment changed during discovery.');
            }
            $identity = [...$this->context->attributes(), 'remote_id' => $id];
            $current = Refund::query()->where($identity)->first();
            if ($current === null) {
                if (! is_string($remote['request_id'] ?? null) || $remote['request_id'] === '') {
                    $this->assertNoUncorrelatedOperation($currentIntent, $amount);
                }
                $current = Refund::query()->createOrFirst($identity, [
                    'customer_id' => $customer->id, 'intent_id' => $intent->id, 'amount' => $amount, 'currency' => $intent->currency,
                ]);
            }
            if ($current->operation_id !== null || $current->customer_id !== $customer->id || $current->intent_id !== $intent->id
                || $current->amount !== $amount || $current->currency !== $intent->currency) {
                throw new OwnershipException('Refund identity conflicts with the original local payment or amount.');
            }

            return $this->project($current, $currentIntent, $remote);
        });
    }

    private function assertNoUncorrelatedOperation(Intent $intent, string $amount): void
    {
        $commands = Operation::query()->where([
            ...$this->context->attributes(), 'customer_id' => $intent->customer_id, 'kind' => 'refund.create',
        ])->whereNull('remote_id')->whereIn('status', ['in_flight', 'ambiguous', 'acknowledged', 'superseded'])->select('id');
        if (Refund::query()->where(['intent_id' => $intent->id, 'amount' => $amount])->whereIn('operation_id', $commands)->exists()) {
            throw new EvidenceException('Refund discovery needs request or resource identity to resolve an outstanding matching package command.');
        }
    }

    private function operationFor(array $remote): ?Operation
    {
        $requestId = $remote['request_id'] ?? null;
        $operations = Operation::query();
        $operations->where([...$this->context->attributes(), 'kind' => 'refund.create'])
            ->where(function (Builder $query) use ($requestId, $remote): void {
                $query->where('remote_id', $remote['id']);
                if (is_string($requestId) && $requestId !== '') {
                    $query->orWhere('request_id', $requestId);
                }
            });
        $operations->limit(2);
        $matches = $operations->get();
        if ($matches->count() > 1) {
            throw new EvidenceException('Refund identity and request reference contradict local commands.');
        }

        return $matches->first();
    }

    private function project(Refund $current, Intent $intent, array $remote): Refund
    {
        $previous = $current->snapshot['updated_at'] ?? null;
        if (is_string($previous)) {
            $order = Timestamp::compare($remote['updated_at'], $previous);
            if ($order < 0 || ($order === 0 && $current->status !== $remote['status'])) {
                throw new EvidenceException('A stale or contradictory refund observation cannot replace retained evidence.');
            }
        }
        $originalAttempt = $current->paymentAttemptId();
        if ($originalAttempt !== null && isset($remote['payment_attempt_id']) && $remote['payment_attempt_id'] !== $originalAttempt) {
            throw new OwnershipException('Refund observation changed its original payment attempt.');
        }
        $snapshot = SubscriptionSynchronizer::sanitize($remote);
        if ($originalAttempt !== null) {
            $snapshot['payment_attempt_id'] = $originalAttempt;
        }
        $current->forceFill([
            'remote_id' => $remote['id'], 'status' => $remote['status'],
            'snapshot' => $snapshot, 'revision' => $current->revision + 1,
        ])->save();
        $providerCreated = $current->operation_id === null;
        $this->observations->record($current, [
            'remote_id' => $current->remote_id, 'status' => $current->status, 'amount' => $current->amount, 'currency' => $current->currency,
            'payment_intent_id' => $intent->remote_id, 'financial_identity' => 'refund/'.$current->remote_id,
            ...($providerCreated ? ['origin' => $current->origin()] : ['operation_id' => $current->operation_id]),
        ]);

        return $current->refresh();
    }

    private function retrieve(string $id): array
    {
        $remote = SdkResponseShape::normalize(app(Client::class)->sdk->payments()->refunds()->retrieve($id));
        Proof::identity($remote, $id, $this->context);

        return $remote;
    }

    /** @return array{Customer,Refund,Intent} */
    private function owned(Customer $customer, Refund $refund): array
    {
        $this->context->assertModel($refund);
        $customer = $this->customers->current($customer);
        $current = Refund::query()->findOrFail($refund->id);
        $this->context->assertModel($current);
        if ($current->customer_id !== $customer->id) {
            throw new OwnershipException('Refund belongs to a different Payments customer.');
        }
        $intent = $this->intents->owned($customer, Intent::query()->findOrFail($current->intent_id));

        return [$customer, $current, $intent];
    }

    /** @return list<array> */
    private function allRemote(Intent $intent): array
    {
        $items = [];
        $seen = [];
        for ($page = 0; $page < 10000; $page++) {
            $remote = SdkResponseShape::normalize(app(Client::class)->sdk->payments()->refunds()->list(['payment_intent_id' => $intent->remote_id, 'page_num' => $page, 'page_size' => 100]));
            if (! is_array($remote['items'] ?? null) || ! array_is_list($remote['items']) || ! is_bool($remote['has_more'] ?? null)
                || ($remote['has_more'] && $remote['items'] === [])) {
                throw new EvidenceException('Refund pagination is incomplete or malformed.');
            }
            foreach ($remote['items'] as $row) {
                if (! is_array($row) || ! is_string($row['id'] ?? null) || isset($seen[$row['id']])) {
                    throw new EvidenceException('Refund pagination contains malformed or duplicate identities.');
                }
                $this->proof($row, $intent);
                $seen[$row['id']] = true;
                $items[] = $row;
            }
            if (! $remote['has_more']) {
                return $items;
            }
        }
        throw new EvidenceException('Refund pagination exceeded the bounded verification budget.');
    }

    private function proof(array $remote, Intent $intent, ?array $attempt = null, bool $external = false): ?array
    {
        Proof::identity($remote, $remote['id'] ?? '', $this->context);
        $intentId = $remote['payment_intent_id'] ?? null;
        if ($intentId !== null && ($intent->remote_id === null || $intentId !== $intent->remote_id)) {
            throw new OwnershipException('Refund does not belong to its original Payments intent.');
        }
        $attempt ??= $this->readLinkedAttempt($remote);
        if ($attempt !== null) {
            if (($attempt['payment_intent_id'] ?? null) !== $intent->remote_id
                || (isset($attempt['currency']) && $attempt['currency'] !== $intent->currency)) {
                throw new OwnershipException('Refund attempt belongs to a different payment or currency.');
            }
        } elseif ($intentId === null) {
            throw new EvidenceException('Refund has no provable original payment linkage.');
        }
        if (($remote['currency'] ?? null) !== $intent->currency) {
            throw new OwnershipException('Refund currency contradicts the original payment.');
        }
        Amount::units($remote['amount'] ?? null, $intent->currency);
        if (! is_string($remote['status'] ?? null) || $remote['status'] === '' || ! is_string($remote['updated_at'] ?? null)) {
            throw new EvidenceException('Refund status or versioned timing is missing.');
        }
        Timestamp::compare($remote['updated_at'], $remote['updated_at']);
        if ($external) {
            $this->assertCapture($remote, $intent, $attempt);
        }

        return $attempt;
    }

    private function readLinkedAttempt(array $remote): ?array
    {
        $id = $remote['payment_attempt_id'] ?? null;
        if ($id === null) {
            return null;
        }
        if (! is_string($id) || $id === '') {
            throw new EvidenceException('Refund attempt linkage is malformed.');
        }
        $attempt = SdkResponseShape::normalize(app(Client::class)->sdk->payments()->paymentAttempts()->retrieve($id));
        Proof::identity($attempt, $id, $this->context);

        return $attempt;
    }

    private function assertCapture(array $remote, Intent $intent, ?array $attempt): void
    {
        $amount = Amount::units($remote['amount'], $intent->currency);
        if (! $intent->paid() || $amount === '0'
            || Amount::compare($amount, Amount::units($intent->captured_amount, $intent->currency)) > 0) {
            throw new EvidenceException('Provider-created refund exceeds or lacks positive canonical captured funds.');
        }
        if ($attempt !== null && Amount::compare($amount, Amount::units($attempt['captured_amount'] ?? null, $intent->currency)) > 0) {
            throw new EvidenceException('Provider-created refund exceeds the capture on its linked attempt.');
        }
    }

    /** Captured minus all nonfailed remote refunds and unseen local obligations, in exact minor units. */
    private function availableUnits(Intent $intent, array $remote, ?string $excluding = null): string
    {
        if (! $intent->paid()) {
            throw new EvidenceException('No positive successful captured amount is available for a refund.');
        }
        $reserved = '0';
        $seen = [];
        foreach ($remote as $row) {
            $seen[$row['id']] = $row;
            if ($row['status'] !== 'FAILED') {
                $reserved = Amount::add($reserved, Amount::units($row['amount'], $intent->currency));
            }
        }
        foreach (Refund::query()->where('intent_id', $intent->id)->get() as $local) {
            $operation = $local->operation_id === null ? null : Operation::query()->findOrFail($local->operation_id);
            if ($local->id === $excluding || $local->status === 'FAILED' || in_array($operation?->status, ['failed', 'superseded'], true)) {
                continue;
            }
            if ($local->remote_id !== null && isset($seen[$local->remote_id])) {
                $observation = $seen[$local->remote_id];
                $previous = $local->snapshot['updated_at'] ?? null;
                if (is_string($previous) && (Timestamp::compare($observation['updated_at'], $previous) < 0
                    || (Timestamp::compare($observation['updated_at'], $previous) === 0 && $observation['status'] !== $local->status))) {
                    throw new EvidenceException('A stale refund page cannot release a newer retained reservation.');
                }
                if (Amount::units($observation['amount'], $intent->currency) !== Amount::units($local->amount, $intent->currency)
                    || ($operation !== null && array_key_exists('request_id', $observation) && $observation['request_id'] !== $operation->request_id)) {
                    throw new EvidenceException('Remote refund total contradicts the original reserved amount.');
                }

                continue;
            }
            $reserved = Amount::add($reserved, Amount::units($local->amount, $intent->currency));
        }
        $captured = Amount::units($intent->captured_amount, $intent->currency);

        return Amount::compare($reserved, $captured) >= 0 ? '0' : Amount::subtract($captured, $reserved);
    }

    private function lockCustomer(Customer $customer): void
    {
        app(CommitGuard::class)->assertMayCommit();
        $query = Customer::query()->whereKey($customer->id);
        $query->lockForUpdate();
        $this->context->assertModel($query->firstOrFail());
    }
}
