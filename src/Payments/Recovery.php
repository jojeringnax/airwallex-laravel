<?php

declare(strict_types=1);

namespace Jojeringnax\AirwallexLaravel\Payments;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Jojeringnax\AirwallexLaravel\Exception\ConfigurationException;
use Jojeringnax\AirwallexLaravel\Exception\ConflictException;
use Jojeringnax\AirwallexLaravel\Payments\Models\Customer;
use Jojeringnax\AirwallexLaravel\Payments\Models\Deposit;
use Jojeringnax\AirwallexLaravel\Payments\Models\Dispute;
use Jojeringnax\AirwallexLaravel\Payments\Models\Instrument;
use Jojeringnax\AirwallexLaravel\Payments\Models\Intent;
use Jojeringnax\AirwallexLaravel\Payments\Models\MethodObservation;
use Jojeringnax\AirwallexLaravel\Payments\Models\Observation;
use Jojeringnax\AirwallexLaravel\Payments\Models\Operation;
use Jojeringnax\AirwallexLaravel\Payments\Models\PaymentModel;
use Jojeringnax\AirwallexLaravel\Payments\Models\Receipt;
use Jojeringnax\AirwallexLaravel\Payments\Models\Refund;
use Jojeringnax\AirwallexLaravel\Services\CreationRetries;

class Recovery
{
    private const TERMINAL = [
        'intent' => ['SUCCEEDED', 'CANCELLED'],
        'refund' => ['SETTLED', 'FAILED'],
        'instrument' => ['DISABLED'],
    ];

    private const MODELS = ['intent' => Intent::class, 'refund' => Refund::class, 'instrument' => Instrument::class,
        'method' => MethodObservation::class, 'operation' => Operation::class, 'prepared' => Operation::class, 'receipt' => Receipt::class, 'event' => Observation::class,
        'dispute' => Dispute::class, 'deposit' => Deposit::class];

    public function __construct(private readonly Context $context) {}

    public function names(string $selected = 'all'): array
    {
        if ($selected === 'all') {
            return array_keys(self::MODELS);
        }
        if (! isset(self::MODELS[$selected])) {
            throw new ConfigurationException('Unknown Payments recovery family.');
        }

        return [$selected];
    }

    public function query(string $family, bool $one = false, bool $includeTerminal = false): Builder
    {
        $class = self::MODELS[$family] ?? throw new ConfigurationException('Unknown Payments recovery family.');
        $query = $class::query()->where($this->context->attributes());
        if ($family === 'deposit') {
            $query->where('global_account_id', Proof::identifier(config('airwallex.payments.deposit_global_account_id')));
        }
        if ($family === 'prepared') {
            $query->where('status', 'prepared')->where('created_at', '<=', $this->preparedCutoff());
        }
        if (! $one) {
            if (! $includeTerminal && isset(self::TERMINAL[$family])) {
                $query->whereNotIn('status', self::TERMINAL[$family]);
            }
            match ($family) {
                'intent', 'refund' => $query->whereNotNull('remote_id'),
                'operation' => $query->whereIn('status', ['in_flight', 'ambiguous', 'acknowledged', 'superseded']),
                'receipt' => $query->whereNotNull('body')->where(fn ($query) => $query->whereIn('status', ['pending', 'failed'])
                    ->orWhere(fn ($query) => $query->where('status', 'processing')->where('lease_until', '<=', now()->utc()))),
                'event' => $query->whereNull('dispatched_at')->where(fn ($query) => $query->whereNull('lease_until')->orWhere('lease_until', '<=', now()->utc())),
                default => $query,
            };
        }

        return $query;
    }

    public function process(string $family, Model $row, ?string $candidate = null): bool
    {
        if (! isset(self::MODELS[$family]) || ! $row instanceof PaymentModel) {
            throw new ConflictException('Payments recovery row does not match its selected family.');
        }
        $this->context->assertModel($row);
        if ($family === 'prepared') {
            $createdAt = $row->getAttribute('created_at');
            if (! $row instanceof Operation || ! $createdAt instanceof CarbonInterface || $createdAt->isAfter($this->preparedCutoff())) {
                throw new ConflictException('Payments recovery row is outside the prepared expiry window.');
            }
            app(Operations::class)->rejectPrepared($row);

            return true;
        }
        if ($row instanceof Receipt) {
            return app(Receipts::class)->dispatch($row);
        }
        if ($row instanceof Observation) {
            return app(ObservationDispatcher::class)->dispatch($row->id);
        }
        if ($row instanceof Deposit) {
            app(Deposits::class)->reconcile($row->remote_id);

            return true;
        }
        if ($row instanceof Operation && app(CreationRetries::class)->quarantined($row, $candidate)) {
            return true;
        }
        if ($row instanceof Operation && in_array($row->status, ['succeeded', 'failed', 'released'], true)) {
            return true;
        }
        if ($row instanceof Operation && $row->status === 'prepared') {
            throw new ConflictException('Recovery never dispatches a prepared Payments command.');
        }
        $customer = Customer::query()->where($this->context->attributes())->findOrFail($row->getAttribute('customer_id'));
        if ($row instanceof Operation) {
            match (true) {
                str_starts_with($row->kind, 'intent.') => app(Intents::class)->recover($customer, $row, $candidate),
                str_starts_with($row->kind, 'refund.') => app(Refunds::class)->recover($customer, $row, $candidate),
                str_starts_with($row->kind, 'consent.') => app(Instruments::class)->recover($row, $candidate),
                $row->kind === Instruments::DISABLE_METHOD => app(Instruments::class)->recoverMethodDisable($row, $candidate),
                str_starts_with($row->kind, 'customer.') => app(Customers::class)->recover($row, $candidate),
                default => throw new ConflictException('Unsupported Payments recovery operation.'),
            };

            return $row->fresh()->status === 'succeeded';
        }
        match (true) {
            $row instanceof Dispute => app(Disputes::class)->reconcile(
                $customer, Intent::query()->where($this->context->attributes())->findOrFail($row->intent_id), $row->remote_id),
            $row instanceof Intent => app(Intents::class)->reconcile($customer, $row),
            $row instanceof Refund => app(Refunds::class)->reconcile($customer, $row),
            $row instanceof Instrument => app(Instruments::class)->complete($customer, $row->remote_id),
            $row instanceof MethodObservation => app(Instruments::class)->reconcileMethod($customer, $row->remote_id),
            default => throw new ConflictException('Unsupported Payments recovery resource.'),
        };

        return true;
    }

    /** The independent recovery foundation supplies the common fair engine when installed. */
    public function sweepFamilies(string $selected = 'all', bool $includeTerminal = false): array
    {
        $familyClass = 'Jojeringnax\\AirwallexLaravel\\Support\\SweepFamily';
        if (! class_exists($familyClass)) {
            throw new ConfigurationException('Durable Payments sweeps require the fair recovery foundation.');
        }
        $families = [];
        foreach ($this->names($selected) as $name) {
            $withHistory = $includeTerminal && isset(self::TERMINAL[$name]);
            $families[] = new $familyClass('payments_'.$name.($withHistory ? '_with_history' : ''), $this->context->environment, 'payments', $this->context->accountId,
                fn () => $this->query($name, includeTerminal: $withHistory), fn (Model $row) => $this->process($name, $row));
        }

        return $families;
    }

    private function preparedCutoff(): CarbonInterface
    {
        $seconds = config('airwallex.payments.prepared_timeout_seconds', 900);
        if (! is_int($seconds) || $seconds < 1) {
            throw new ConfigurationException('Prepared Payments timeout must be a positive integer in seconds.');
        }

        return now()->utc()->subSeconds($seconds);
    }
}
