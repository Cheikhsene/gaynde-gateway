<?php

namespace Gaynde\Provider;

use Gaynde\Config;

class StripeProvider extends BaseProvider
{
    private string $secretKey;
    private string $webhookSecret;

    public function __construct()
    {
        $this->secretKey     = Config::require('STRIPE_SECRET_KEY');
        $this->webhookSecret = Config::require('STRIPE_WEBHOOK_SECRET');
    }

    public function getName(): string
    {
        return 'stripe';
    }

    public function createCheckout(array $tx, array $urls): array
    {
        $payload = http_build_query([
            'payment_method_types' => ['card'],
            'mode'                 => 'payment',
            'success_url'          => $urls['success'] ?? '',
            'cancel_url'           => $urls['cancel'] ?? '',
            'client_reference_id'  => $tx['id'],
            'line_items' => [[
                'price_data' => [
                    'currency'     => strtolower($tx['currency'] ?? 'xof'),
                    'unit_amount'  => $tx['amount'],
                    'product_data' => ['name' => $tx['description'] ?? 'Payment'],
                ],
                'quantity' => 1,
            ]],
            'metadata' => ['gaynde_tx_id' => $tx['id']],
        ]);

        $res = $this->http('POST', 'https://api.stripe.com/v1/checkout/sessions', [
            'Authorization: Bearer ' . $this->secretKey,
            'Content-Type: application/x-www-form-urlencoded',
        ], $payload);

        if ($res['code'] !== 200) {
            throw new \RuntimeException("Stripe checkout failed: " . $res['body']);
        }

        return [
            'checkout_url' => $res['data']['url'] ?? '',
            'external_id'  => $res['data']['id'] ?? '',
        ];
    }

    public function handleWebhook(string $payload, array $headers): array
    {
        $sigHeader = $headers['HTTP_STRIPE_SIGNATURE'] ?? $headers['stripe-signature'] ?? '';

        // Parse Stripe signature
        $parts = [];
        foreach (explode(',', $sigHeader) as $part) {
            [$k, $v] = explode('=', trim($part), 2);
            $parts[$k] = $v;
        }

        if (!isset($parts['t'], $parts['v1'])) {
            throw new \RuntimeException("Invalid Stripe signature format");
        }

        $expected = hash_hmac('sha256', $parts['t'] . '.' . $payload, $this->webhookSecret);
        if (!hash_equals($expected, $parts['v1'])) {
            throw new \RuntimeException("Invalid Stripe webhook signature");
        }

        // Reject stale signatures (5 min tolerance)
        if (abs(time() - (int) $parts['t']) > 300) {
            throw new \RuntimeException("Stripe webhook timestamp too old");
        }

        $event = json_decode($payload, true);
        $type  = $event['type'] ?? '';
        $obj   = $event['data']['object'] ?? [];

        $status = match ($type) {
            'checkout.session.completed',
            'checkout.session.async_payment_succeeded' => 'succeeded',
            'checkout.session.async_payment_failed' => 'failed',
            'checkout.session.expired' => 'cancelled',
            default => 'processing',
        };

        return [
            'status'      => $status,
            'external_id' => $obj['id'] ?? '',
            'reference'   => $obj['client_reference_id'] ?? $obj['metadata']['gaynde_tx_id'] ?? '',
            'amount'      => (int) ($obj['amount_total'] ?? 0),
            'raw'         => $event,
        ];
    }

    public function sendPayout(string $phone, int $amount, string $currency = 'XOF'): array
    {
        throw new \RuntimeException("Stripe does not support phone-based payouts. Use Wave or Orange Money.");
    }

    public function getBalance(): array
    {
        $res = $this->http('POST', 'https://api.stripe.com/v1/balance', [
            'Authorization: Bearer ' . $this->secretKey,
        ]);

        $available = $res['data']['available'][0] ?? [];
        return [
            'amount'   => $available['amount'] ?? 0,
            'currency' => strtoupper($available['currency'] ?? 'XOF'),
        ];
    }
}
