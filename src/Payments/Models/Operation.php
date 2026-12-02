<?php

declare(strict_types=1);

namespace Jojeringnax\AirwallexLaravel\Payments\Models;

use Jojeringnax\AirwallexLaravel\Casts\LosslessJson;

/**
 * @property string $id
 * @property string $customer_id
 * @property string $kind
 * @property string $action_key
 * @property string $intent_hash
 * @property string $request_id
 * @property ?string $remote_id
 * @property ?string $target_id
 * @property ?string $lock_key
 * @property string $status
 * @property array $intent
 * @property ?array{attempt_id:?string,consent_method_id:?string} $confirmation_baseline
 * @property ?string $confirmation_attempt_id
 * @property ?array $mutation_evidence
 * @property ?int $provider_http_status
 * @property ?string $provider_error_code
 */
class Operation extends PaymentModel
{
    protected $table = 'airwallex_payment_operations';

    protected $hidden = ['retry_release', 'operation_release', 'intent', 'snapshot', 'body', 'payload', 'confirmation_baseline', 'confirmation_attempt_id', 'mutation_evidence'];

    protected $casts = ['retry_release' => LosslessJson::class.':encrypted', 'intent' => LosslessJson::class.':encrypted',
        'confirmation_baseline' => LosslessJson::class.':encrypted', 'mutation_evidence' => LosslessJson::class.':encrypted', 'operation_release' => LosslessJson::class.':encrypted',
        'provider_http_status' => 'integer'];

    protected function immutable(): array
    {
        return [...parent::immutable(), 'customer_id', 'kind', 'action_key', 'intent_hash', 'intent', 'request_id', 'retry_release', 'operation_release', 'target_id', 'remote_id',
            'confirmation_baseline', 'confirmation_attempt_id', 'mutation_evidence', 'provider_http_status', 'provider_error_code'];
    }
}
