<?php

namespace Gaynde\Provider;

use Gaynde\Config;

class WaveProvider extends BaseProvider
{
    private string $apiKey;
    private string $webhookSecret;
    private string $baseUrl;

    public function __construct()
    {
        $this->apiKey        = Config::require('WAVE_API_KEY');
        $this->webhookSecret = Config::require('WAVE_WEBHOOK_SECRET');
        $this->baseUrl       = Config::get('WAVE_API_URL', 'https://api.wave.com/v1');
    }

    public function getName(): string
    {
        return 'wave';
    }

    public function createCheckout(array $tx, array $urls): array
    {
        $payload = json_encode([
            'amount'           => (string) $tx['amount'],
            'currency'         => $tx['currency'] ?? 'XOF',
            'error_url'        => $urls['cancel'] ?? $urls['failure'] ?? '',
            'success_url'      => $urls['success'] ?? '',
            'client_reference' => $tx['id'],
        ]);

        $res = $this->http('POST', "{$this->baseUrl}/checkout/sessions", [
            'Authorization: Bearer ' . $this->apiKey,
            'Content-Type: application/json',
        ], $payload);

        if ($res['code'] !== 200 && $res['code'] !== 201) {
            throw new \RuntimeException("Wave checkout failed: " . $res['body']);
        }

        return [
            'checkout_url' => $res['data']['wave_launch_url'] ?? '',
            'external_id'  => $res['data']['id'] ?? '',
        ];
    }

    public function handleWebhook(string $payload, array $headers): array
    {
        $signature = $headers['HTTP_WAVE_SIGNATURE'] ?? $headers['wave-signature'] ?? '';

        $expected = hash_hmac('sha256', $payload, $this->webhookSecret);
        if (!hash_equals($expected, $signature)) {
            throw new \RuntimeException("Invalid Wave webhook signature");
        }

        $data = json_decode($payload, true);
        $status = match ($data['data']['payment_status'] ?? '') {
            'succeeded' => 'succeeded',
            'failed', 'error' => 'failed',
            'cancelled' => 'cancelled',
            default => 'processing',
        };

        return [
            'status'       => $status,
            'external_id'  => $data['data']['id'] ?? '',
            'reference'    => $data['data']['client_reference'] ?? '',
            'amount'       => (int) ($data['data']['amount'] ?? 0),
            'raw'          => $data,
        ];
    }

    public function sendPayout(string $phone, int $amount, string $currency = 'XOF'): array
    {
        $payload = json_encode([
            'receive_amount' => (string) $amount,
            'currency'       => $currency,
            'mobile'         => $phone,
            'name'           => 'Payout',
        ]);

        $res = $this->http('POST', "{$this->baseUrl}/payout", [
            'Authorization: Bearer ' . $this->apiKey,
            'Content-Type: application/json',
        ], $payload);

        if ($res['code'] !== 200 && $res['code'] !== 201) {
            throw new \RuntimeException("Wave payout failed: " . $res['body']);
        }

        return [
            'external_id' => $res['data']['id'] ?? '',
            'status'       => ($res['data']['status'] ?? '') === 'succeeded' ? 'succeeded' : 'processing',
        ];
    }

    public function getBalance(): array
    {
        $res = $this->http('POST', "{$this->baseUrl}/balance", [
            'Authorization: Bearer ' . $this->apiKey,
        ]);

        return [
            'amount'   => $res['data']['amount'] ?? 0,
            'currency' => $res['data']['currency'] ?? 'XOF',
        ];
    }
}
