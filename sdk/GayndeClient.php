<?php
/**
 * Gaynde Gateway - PHP SDK (single-file, zero dependency)
 *
 * Usage:
 *   $gaynde = new GayndeClient('https://pay.your-domain.com', 'gd_live_xxx');
 *   $tx = $gaynde->checkout('wave', 5000, ['description' => 'Ticket', 'customer_phone' => '77...']);
 *   header('Location: ' . $tx['checkout_url']);
 */

class GayndeClient
{
    private string $baseUrl;
    private string $apiKey;

    public function __construct(string $baseUrl, string $apiKey)
    {
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->apiKey  = $apiKey;
    }

    public function checkout(string $provider, int $amount, array $options = []): array
    {
        return $this->post('/v1/checkout', array_merge($options, [
            'provider' => $provider,
            'amount'   => $amount,
        ]))['transaction'];
    }

    public function getTransaction(string $id): array
    {
        return $this->get("/v1/transactions/$id")['transaction'];
    }

    public function confirmOtp(string $txId, string $otp): array
    {
        return $this->post("/v1/transactions/$txId/confirm", ['otp' => $otp])['transaction'];
    }

    public function payout(string $provider, int $amount, string $phone): array
    {
        return $this->post('/v1/payouts', [
            'provider' => $provider, 'amount' => $amount, 'recipient_phone' => $phone,
        ])['payout'];
    }

    public function getPayout(string $id): array
    {
        return $this->get("/v1/payouts/$id")['payout'];
    }

    public function providers(): array
    {
        return $this->get('/v1/providers')['providers'];
    }

    public function balance(string $provider): array
    {
        return $this->get("/v1/balance/$provider")['balance'];
    }

    public static function verifyWebhook(string $payload, string $sig, string $secret, int $tolerance = 300): array
    {
        $parts = [];
        foreach (explode(',', $sig) as $p) {
            [$k, $v] = explode('=', $p, 2);
            $parts[trim($k)] = trim($v);
        }
        if (!isset($parts['t'], $parts['v1'])) throw new \RuntimeException('Invalid signature format');
        if (abs(time() - (int)$parts['t']) > $tolerance) throw new \RuntimeException('Webhook too old');
        $expected = hash_hmac('sha256', $parts['t'] . '.' . $payload, $secret);
        if (!hash_equals($expected, $parts['v1'])) throw new \RuntimeException('Invalid signature');
        return json_decode($payload, true);
    }

    private function get(string $path): array { return $this->request('GET', $path); }
    private function post(string $path, array $data): array { return $this->request('POST', $path, $data); }

    private function request(string $method, string $path, ?array $data = null): array
    {
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => $this->baseUrl . $path,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_HTTPHEADER     => [
                'Authorization: Bearer ' . $this->apiKey,
                'Content-Type: application/json',
                'User-Agent: GayndeSDK/1.0',
            ],
        ]);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            if ($data) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
        }
        $res  = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);
        if ($err) throw new \RuntimeException("Request failed: $err");
        $parsed = json_decode($res, true) ?? [];
        if ($code >= 400) throw new \RuntimeException("Gaynde: " . ($parsed['message'] ?? "HTTP $code"), $code);
        return $parsed;
    }
}
