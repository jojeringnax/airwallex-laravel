<?php

declare(strict_types=1);

namespace Jojeringnax\AirwallexLaravel\Payments;

/** Canonical attempt details for one account-owned PaymentIntent. */
final readonly class PaymentAttempt
{
    public function __construct(
        public string $id,
        public string $paymentIntentId,
        public string $status,
        public ?string $failureCode,
        public ?string $declineCode,
        public ?string $reason,
        public ?string $issuerCode,
        public ?string $cardBrand,
        public ?string $consentId,
        public ?string $methodId,
        public ?string $capturedAmount = null,
        public ?string $merchantAdviceCode = null,
    ) {}

    public function retryAdvice(): string
    {
        if ($this->status !== 'FAILED') {
            return 'unknown';
        }
        if (strtolower($this->cardBrand ?? '') === 'mastercard' && $this->merchantAdviceCode !== null) {
            return match ($this->merchantAdviceCode) {
                '01' => in_array($this->issuerCode, ['00', '05', '14', '51', '54', '79', '82'], true) ? 'do_not_retry' : 'unknown',
                '02' => in_array($this->issuerCode, ['51', '79', '82', '83'], true) ? 'retry_later' : 'unknown',
                '03' => in_array($this->issuerCode, ['05', '14', '51', '54', '79', '82', '83'], true) ? 'do_not_retry' : 'unknown',
                '21' => $this->issuerCode === '05' ? 'do_not_retry' : 'unknown',
                default => 'unknown',
            };
        }

        return match ($this->declineCode ?? $this->failureCode) {
            'authentication_declined' => 'authentication_required',
            'risk_declined', 'card_brand_not_supported' => 'do_not_retry',
            default => 'unknown',
        };
    }

    public function outcome(): string
    {
        return match ($this->status) {
            'AUTHENTICATION_REDIRECTED' => 'customer_action_required',
            'RECEIVED', 'PENDING_AUTHORIZATION' => 'pending',
            'AUTHORIZED' => 'authorized',
            'CAPTURE_REQUESTED' => 'capture_requested',
            'SETTLED', 'PAID' => 'captured',
            'FAILED' => $this->failureOutcome(),
            'CANCELLED', 'EXPIRED' => 'ended',
            default => 'unrecognized',
        };
    }

    private function failureOutcome(): string
    {
        $commonCardCodes = in_array(strtolower($this->cardBrand ?? ''), ['visa', 'mastercard'], true);

        return match (true) {
            $this->declineCode === 'card_brand_not_supported',
            $commonCardCodes && in_array($this->issuerCode, ['14', '54'], true) => 'unusable_card',
            in_array($this->failureCode, ['provider_unavailable', 'system_unavailable'], true),
            $commonCardCodes && $this->issuerCode === '51' => 'temporary_decline',
            default => 'failed',
        };
    }
}
