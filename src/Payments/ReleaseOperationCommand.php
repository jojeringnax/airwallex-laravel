<?php

declare(strict_types=1);

namespace Jojeringnax\AirwallexLaravel\Payments;

use Jojeringnax\AirwallexLaravel\Console\BillingCommand;
use Jojeringnax\AirwallexLaravel\Exception\ConflictException;
use Jojeringnax\AirwallexLaravel\Payments\Models\Operation;
use Jojeringnax\AirwallexLaravel\Services\OperationReleases;
use Throwable;

final class ReleaseOperationCommand extends BillingCommand
{
    protected $signature = 'airwallex:release-operation {id : Original local operation ID} {--payments : Select the configured Payments account} {--actor= : Authorized operator identifier} {--reason= : Private audit reason or ticket reference}';

    protected $description = 'Release a Payments operation after reading a terminal target, preserving the unknown original outcome';

    public function handle(): int
    {
        try {
            $id = Proof::identifier($this->argument('id'));
            $actor = $this->identifierOption('actor');
            $reason = $this->option('reason');
            if (! $this->option('payments') || $id === null || $actor === null || ! is_string($reason)) {
                throw new ConflictException('Select a Payments operation and supply actor and reason.');
            }
            $operation = Operation::query()->where(app(Context::class)->attributes())->findOrFail($id);
            app(OperationReleases::class)->release($operation, $actor, $reason);
            $this->reportRow(['id' => $id, 'outcome' => 'released_unresolved_operation']);

            return self::SUCCESS;
        } catch (Throwable $error) {
            $this->reportRow(['outcome' => $this->classification($error)]);

            return self::FAILURE;
        }
    }
}
