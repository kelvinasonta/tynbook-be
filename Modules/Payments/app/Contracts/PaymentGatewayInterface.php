<?php

namespace Modules\Payments\Contracts;

interface PaymentGatewayInterface
{
    public function key(): string;

    public function label(): string;

    public function isConfigured(): bool;

    /**
     * Initialize a hosted checkout session for a SaaS subscription or invoice payment.
     *
     * @param  array{
     *     reference: string,
     *     email: string,
     *     customer_name?: string,
     *     amount_kobo: int,
     *     currency?: string,
     *     callback_url: string,
     *     cancel_url?: string,
     *     plan?: string|null,
     *     billing_cycle?: string,
     *     metadata?: array<string, mixed>,
     * }  $params
     * @return array{authorization_url: string, provider_reference: ?string, raw: array<string, mixed>}
     */
    public function initializeCheckout(array $params): array;

    /**
     * Verify a transaction by our reference (or provider transaction/session ID).
     *
     * @return array{
     *     status: string,
     *     amount_kobo: int,
     *     currency: string,
     *     gateway_response: string,
     *     customer_code: ?string,
     *     subscription_code: ?string,
     *     raw: array<string, mixed>,
     * }
     */
    public function verifyTransaction(string $reference, ?string $providerReference = null): array;
}
