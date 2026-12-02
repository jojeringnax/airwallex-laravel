<?php

declare(strict_types=1);

namespace Jojeringnax\AirwallexLaravel\Payments;

use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Jojeringnax\Airwallex\Exception\ApiException;
use Jojeringnax\Airwallex\Exception\ValidationException;
use Jojeringnax\AirwallexLaravel\Exception\AmbiguousOperationException;
use Jojeringnax\AirwallexLaravel\Exception\ConflictException;
use Jojeringnax\AirwallexLaravel\Exception\EvidenceException;
use Jojeringnax\AirwallexLaravel\Exception\RejectedOperationException;
use Jojeringnax\AirwallexLaravel\Payments\Models\Customer;
use Jojeringnax\AirwallexLaravel\Payments\Models\Intent;
use Jojeringnax\AirwallexLaravel\Payments\Models\Operation;
use Jojeringnax\AirwallexLaravel\Services\CommitGuard;
use Jojeringnax\AirwallexLaravel\Services\CreationRetries;
use Jojeringnax\AirwallexLaravel\Support\CanonicalJson;
use Jojeringnax\AirwallexLaravel\Support\Database;
use Jojeringnax\AirwallexLaravel\Support\SdkResponseShape;
use Throwable;

class Operations
{
    public function __construct(private readonly Context $context) {}

    public function prepare(Customer $customer, string $key, string $kind, array $intent, ?string $target = null, ?string $lock = null, ?array $specification = null): Operation
    {
        $this->context->assertModel($customer);
        self::validateKey($key);
        $hash = hash('sha256', CanonicalJson::encode([$customer->id, $kind, $target, $specification ?? $intent]));
        try {
            return Database::connection()->transaction(function () use ($customer, $key, $kind, $intent, $target, $lock, $hash): Operation {
                app(CommitGuard::class)->assertMayCommit();
                $query = Customer::query()->whereKey($customer->id);
                $query->lockForUpdate();
                $current = $query->firstOrFail();
                $this->context->assertModel($current);
                $existing = Operation::query()->where([...$this->context->attributes(), 'action_key' => $key])->first();
                if ($existing !== null) {
                    if (! hash_equals($existing->intent_hash, $hash)) {
                        throw new ConflictException('Payments command identity has a different original intent.', $existing->id);
                    }

                    return $existing;
                }
                if ($current->disabled_at !== null) {
                    throw new ConflictException('Payments customer is locally offboarded.');
                }
                if ($kind === 'customer.create' && $current->remote_id !== null) {
                    throw new ConflictException('Payments customer association changed; refresh the mapped customer.');
                }

                $lock ??= 'customer/'.$customer->id;
                $holder = Operation::query()->where([...$this->context->attributes(), 'lock_key' => $lock])->first();
                if ($holder !== null) {
                    throw new ConflictException('An existing Payments operation holds this reservation.', $holder->id);
                }

                return Operation::query()->create([
                    ...$this->context->attributes(), 'customer_id' => $customer->id, 'action_key' => $key,
                    'kind' => $kind, 'target_id' => $target, 'intent_hash' => $hash, 'intent' => $intent,
                    'request_id' => (string) Str::uuid(), 'status' => 'prepared', 'lock_key' => $lock,
                ]);
            });
        } catch (QueryException) {
            throw new ConflictException('A concurrent Payments operation holds the reservation.');
        }
    }

    /**
     * @param  Closure():array  $write
     * @param  Closure(array,Operation):mixed  $confirm
     * @param  null|Closure(string):(Closure():bool|null)  $rejectionProof
     */
    public function execute(Operation $operation, Closure $write, Closure $confirm, ?Closure $beforeClaim = null, ?Closure $rejectionProof = null): mixed
    {
        Database::assertOutsideTransaction();
        $this->context->assertModel($operation);
        // SDK construction validates local configuration without authentication or HTTP.
        // A local setup failure therefore leaves the original command safely prepared.
        app(Client::class);
        app(CreationRetries::class)->assertCurrent($operation);
        Database::connection()->transaction(function () use ($operation, $beforeClaim): void {
            app(CommitGuard::class)->assertMayCommit();
            $query = Customer::query()->whereKey($operation->customer_id);
            $query->lockForUpdate();
            $customer = $query->firstOrFail();
            $this->context->assertModel($customer);
            if ($customer->disabled_at !== null) {
                throw new ConflictException('Offboarded Payments customer cannot start a new mutation.');
            }
            $beforeClaim?->__invoke();
            if (Operation::query()->whereKey($operation->id)->where('status', 'prepared')->update(['status' => 'in_flight']) !== 1) {
                throw new AmbiguousOperationException($operation->id);
            }
        });
        $responded = false;
        try {
            $remote = SdkResponseShape::normalize($write());
            $responded = true;
            if (! is_string($remote['id'] ?? null) || $remote['id'] === '') {
                throw new EvidenceException('Payments response has no resource identity.');
            }
            if ($operation->target_id !== null) {
                Proof::identity($remote, $operation->target_id, $this->context);
            }
            // Persist identity before any further HTTP or interpretation of the result.
            if (in_array($operation->kind, ['intent.create', 'customer.create', 'refund.create'], true)) {
                // Recovery may have committed the original resource while the acknowledgement was in flight.
                Operation::query()->whereKey($operation->id)->whereNull('remote_id')->update(['remote_id' => $remote['id']]);
                if ($operation->refresh()->remote_id !== $remote['id']) {
                    throw new EvidenceException('Payments creation response contradicts the retained resource identity.');
                }
            } else {
                $operation->refresh()->forceFill(['remote_id' => $remote['id']])->save();
            }
            app(CreationRetries::class)->assertCurrent($operation, $remote['id']);
            $result = app(CommitGuard::class)->during(
                fn () => app(CreationRetries::class)->assertCurrent($operation),
                fn () => $confirm($remote, $operation),
            );
            if ($operation->fresh()->status !== 'acknowledged') {
                $this->succeed($operation);
            }

            return $result;
        } catch (Throwable $exception) {
            if (! $responded && $exception instanceof ApiException && $rejectionProof !== null
                && $this->recordRejection($operation, $exception, $rejectionProof)) {
                throw new RejectedOperationException($operation->id, $exception->httpStatus(), $exception->providerCode());
            }
            $definite = $exception instanceof ValidationException && ! $responded;
            try {
                Operation::query()->whereKey($operation->id)->where('status', 'in_flight')->update([
                    'status' => $definite ? 'failed' : 'ambiguous', 'error_code' => $definite ? 'sdk_validation' : 'reconciliation_required',
                    ...($definite ? ['lock_key' => null] : []),
                ]);
            } catch (Throwable) {
                // The pre-I/O durable row still prohibits mutation replay.
            }
            if ($definite) {
                throw $exception;
            }
            throw new AmbiguousOperationException($operation->id, $exception);
        }
    }

    /** @param Closure(string):(Closure():bool|null) $proof */
    private function recordRejection(Operation $operation, ApiException $error, Closure $proof): bool
    {
        $code = $error->providerCode();
        if ($error->httpStatus() !== 400 || $code === null) {
            return false;
        }
        try {
            $unchanged = $proof($code);
            if ($unchanged === null) {
                return false;
            }

            return Database::connection()->transaction(function () use ($operation, $error, $code, $unchanged): bool {
                app(CommitGuard::class)->assertMayCommit();
                $customers = Customer::query()->whereKey($operation->customer_id);
                $customers->lockForUpdate();
                $customer = $customers->firstOrFail();
                $this->context->assertModel($customer);
                $operations = Operation::query()->whereKey($operation->id);
                $operations->lockForUpdate();
                $current = $operations->firstOrFail();
                if ($current->status !== 'in_flight' || $current->remote_id !== null || ! $unchanged()) {
                    return false;
                }
                $current->forceFill([
                    'status' => 'failed', 'error_code' => 'provider_rejected', 'lock_key' => null,
                    'provider_http_status' => $error->httpStatus(), 'provider_error_code' => $code,
                ])->save();

                return true;
            });
        } catch (Throwable) {
            // An unverified or unrecorded refusal retains the original reservation.
            return false;
        }
    }

    public function succeed(Operation $operation): void
    {
        $this->context->assertModel($operation);
        app(CommitGuard::class)->assertMayCommit();
        app(CreationRetries::class)->assertCurrent($operation);
        Operation::query()->whereKey($operation->id)->whereIn('status', ['in_flight', 'ambiguous', 'acknowledged'])
            ->update(['status' => 'succeeded', 'lock_key' => null, 'error_code' => null]);
    }

    public static function validateKey(string $key): void
    {
        if ($key === '' || strlen($key) > 255) {
            throw new ConflictException('Payments action key must be a nonempty bounded string.');
        }
    }

    /** No provider mutation has begun; a failed local precondition can release its hold. */
    public function rejectPrepared(Operation $operation): void
    {
        $this->context->assertModel($operation);
        Database::connection()->transaction(function () use ($operation): void {
            app(CommitGuard::class)->assertMayCommit();
            $rejected = Operation::query()->whereKey($operation->id)->where('status', 'prepared')->update([
                'status' => 'failed', 'lock_key' => null, 'error_code' => 'precondition_failed',
            ]);
            if ($rejected === 1 && $operation->kind === 'intent.create') {
                Intent::query()->where('operation_id', $operation->id)->whereNull('remote_id')->update(['order_reservation' => null]);
            }
        });
    }
}
