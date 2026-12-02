<?php

declare(strict_types=1);

namespace Jojeringnax\AirwallexLaravel\Exception;

final class RejectedOperationException extends BillingException
{
    public function __construct(
        public readonly string $operationId,
        public readonly int $httpStatus,
        public readonly ?string $providerCode,
    ) {
        parent::__construct('Airwallex rejected the Payments request.');
    }
}
