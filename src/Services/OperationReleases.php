<?php

declare(strict_types=1);

namespace Jojeringnax\AirwallexLaravel\Services;

use Jojeringnax\AirwallexLaravel\Exception\ConflictException;
use Jojeringnax\AirwallexLaravel\Payments\Context;
use Jojeringnax\AirwallexLaravel\Payments\Instruments;
use Jojeringnax\AirwallexLaravel\Payments\Intents;
use Jojeringnax\AirwallexLaravel\Payments\Models\Customer;
use Jojeringnax\AirwallexLaravel\Payments\Models\Instrument;
use Jojeringnax\AirwallexLaravel\Payments\Models\Intent;
use Jojeringnax\AirwallexLaravel\Payments\Models\Operation;
use Jojeringnax\AirwallexLaravel\Payments\Observations;
use Jojeringnax\AirwallexLaravel\Payments\Proof;
use Jojeringnax\AirwallexLaravel\Support\Database;
use SensitiveParameter;

/** Releases the original Payments reservation after an independently terminal observation. */
final class OperationReleases
{
    private const INTENT_ACTIONS = ['intent.confirm', 'intent.capture', 'intent.cancel'];

    private const CONSENT_ACTIONS = ['consent.disable', 'consent.update', 'consent.verify', 'consent.continue'];

    public function __construct(private readonly Context $context) {}

    public function release(Operation $operation, #[SensitiveParameter] string $actor, #[SensitiveParameter] string $reason): void
    {
        if (trim($actor) === '' || strlen($actor) > 255 || trim($reason) === '' || strlen($reason) > 2048) {
            throw new ConflictException('A bounded actor and reason are required to release a Payments operation.', $operation->id);
        }
        $this->context->assertModel($operation);
        $operation->refresh();
        $this->context->assertModel($operation);
        if ($operation->status === 'released') {
            return;
        }
        $this->assertReleasable($operation);
        $customer = Customer::query()->where($this->context->attributes())->findOrFail($operation->customer_id);
        $resource = $this->readTarget($customer, $operation);
        if (! ($resource instanceof Intent ? in_array($resource->status, ['SUCCEEDED', 'CANCELLED'], true) : $resource->status === 'DISABLED')) {
            throw new ConflictException('The canonical target of the Payments operation is still mutable.', $operation->id);
        }
        $version = $resource instanceof Intent
            ? $resource->snapshot['updated_at'] ?? null
            : $resource->getAttribute('snapshot')['consent']['updated_at'] ?? null;
        $version = Proof::timestamp($version);

        Database::connection()->transaction(function () use ($operation, $customer, $resource, $version, $actor, $reason): void {
            app(CommitGuard::class)->assertMayCommit();
            $customers = Customer::query()->where($this->context->attributes());
            $customers->lockForUpdate();
            $customers->findOrFail($customer->id);
            $operations = Operation::query()->where($this->context->attributes());
            $operations->lockForUpdate();
            $current = $operations->findOrFail($operation->id);
            if ($current->status === 'released') {
                return;
            }
            $this->assertReleasable($current);
            $targets = $resource->newQuery()->where([
                ...$this->context->attributes(), 'customer_id' => $current->customer_id, 'remote_id' => $current->target_id,
            ]);
            $targets->lockForUpdate();
            if ($targets->findOrFail($resource->id)->getAttribute('revision') !== $resource->revision) {
                throw new ConflictException('The terminal target changed during release. Read it again.', $current->id);
            }
            $current->forceFill([
                'status' => 'released', 'lock_key' => null, 'error_code' => 'operator_released',
                'operation_release' => [
                    'actor' => $actor, 'reason' => $reason, 'released_at' => now()->utc()->format('Y-m-d\TH:i:s.uP'),
                    'outcome' => 'unknown', 'previous_status' => $current->status,
                    'target_id' => $current->target_id, 'target_status' => $resource->status, 'provider_updated_at' => $version,
                    ...($resource instanceof Intent ? ['captured_amount' => $resource->captured_amount] : []),
                ],
            ])->save();
            app(Observations::class)->record($current, ['status' => 'RELEASED_UNRESOLVED_OPERATION']);
        });
    }

    private function assertReleasable(Operation $operation): void
    {
        if (! in_array($operation->status, ['ambiguous', 'acknowledged'], true) || $operation->lock_key === null
            || $operation->target_id === null || ! in_array($operation->kind, [...self::INTENT_ACTIONS, ...self::CONSENT_ACTIONS], true)) {
            throw new ConflictException('Only a held, unresolved Payments intent or Consent action may be released.', $operation->id);
        }
    }

    private function readTarget(Customer $customer, Operation $operation): Intent|Instrument
    {
        $id = $operation->target_id;
        if ($id === null) {
            throw new ConflictException('The Payments operation has no original target.', $operation->id);
        }
        if (in_array($operation->kind, self::CONSENT_ACTIONS, true)) {
            return app(Instruments::class)->complete($customer, $id);
        }
        $intent = Intent::query()->where([
            ...$this->context->attributes(), 'customer_id' => $customer->id, 'remote_id' => $id,
        ])->firstOrFail();

        return app(Intents::class)->reconcile($customer, $intent);
    }
}
