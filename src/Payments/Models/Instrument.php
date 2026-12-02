<?php

declare(strict_types=1);

namespace Jojeringnax\AirwallexLaravel\Payments\Models;

use Jojeringnax\AirwallexLaravel\Casts\LosslessJson;

/**
 * @property string $id
 * @property string $customer_id
 * @property string $remote_id Consent identity, not a Billing Source.
 * @property ?string $method_id
 * @property string $status
 * @property ?string $method_status
 * @property ?string $method_type
 * @property ?string $next_triggered_by
 * @property ?string $merchant_trigger_reason
 * @property ?string $revoked_at
 * @property int $revision
 */
class Instrument extends PaymentModel
{
    private const CARD_FIELDS = [
        'brand' => null,
        'last4' => null,
        'expiry_month' => null,
        'expiry_year' => null,
        'fingerprint' => null,
        'issuer_country_code' => null,
        'card_type' => null,
    ];

    protected $table = 'airwallex_payment_instruments';

    protected $casts = ['snapshot' => LosslessJson::class.':encrypted', 'revision' => 'integer'];

    /** @return array{brand:?string,last4:?string,expiry_month:?string,expiry_year:?string,fingerprint:?string,issuer_country_code:?string,card_type:?string} */
    public function card(): array
    {
        return array_replace(self::CARD_FIELDS, self::cardSnapshot($this->getAttribute('snapshot')['method']['card'] ?? null));
    }

    /** @internal Retain only the selected canonical card strings in the encrypted snapshot. */
    public static function cardSnapshot(mixed $card): array
    {
        return is_array($card) ? array_intersect_key(array_filter($card, 'is_string'), self::CARD_FIELDS) : [];
    }

    protected function immutable(): array
    {
        return [...parent::immutable(), 'customer_id', 'remote_id', 'create_operation_id'];
    }
}
