<?php

namespace Gaynde\Provider;

interface ProviderInterface
{
    /** Provider slug: 'wave', 'orange_money', 'stripe' */
    public function getName(): string;

    /**
     * Initiate a checkout/payment session
     * Returns ['checkout_url' => '...', 'external_id' => '...']
     */
    public function createCheckout(array $transaction, array $urls): array;

    /**
     * Verify and parse incoming webhook from this provider
     * Returns ['status' => 'succeeded|failed', 'external_id' => '...', 'raw' => [...]]
     */
    public function handleWebhook(string $payload, array $headers): array;

    /**
     * Send payout to a phone number
     * Returns ['external_id' => '...', 'status' => '...']
     */
    public function sendPayout(string $phone, int $amount, string $currency = 'XOF'): array;

    /** Check provider balance */
    public function getBalance(): array;
}
