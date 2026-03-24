<?php

namespace Gaynde\Provider;

use Gaynde\Config;

class OrangeMoneyProvider extends BaseProvider
{
    private string $clientId;
    private string $clientSecret;
    private string $merchantNumber;
    private string $pin;
    private string $baseUrl;
    private ?string $accessToken = null;

    public function __construct()
    {
        $this->clientId       = Config::require('OM_CLIENT_ID');
        $this->clientSecret   = Config::require('OM_CLIENT_SECRET');
        $this->merchantNumber = Config::require('OM_MERCHANT_NUMBER');
        $this->pin            = Config::require('OM_PIN');
        $this->baseUrl        = Config::get('OM_API_URL', 'https://api.orange-sonatel.com');
    }

    public function getName(): string
    {
        return 'orange_money';
    }

    private function authenticate(): string
    {
        if ($this->accessToken) {
            return $this->accessToken;
        }

        $res = $this->http('POST', "{$this->baseUrl}/oauth/token", [
            'Authorization: Basic ' . base64_encode("{$this->clientId}:{$this->clientSecret}"),
            'Content-Type: application/x-www-form-urlencoded',
        ], 'grant_type=client_credentials');

        if ($res['code'] !== 200 || !isset($res['data']['access_token'])) {
            throw new \RuntimeException("Orange Money auth failed: " . $res['body']);
        }

        $this->accessToken = $res['data']['access_token'];
        return $this->accessToken;
    }

    public function createCheckout(array $tx, array $urls): array
    {
        $token = $this->authenticate();

        $payload = json_encode([
            'customer'  => ['id' => $tx['customer_phone'] ?? '', 'walletType' => 'PRINCIPAL'],
            'partner'   => ['id' => $this->merchantNumber, 'walletType' => 'PRINCIPAL', 'encryptedPinCode' => $this->pin],
            'amount'    => ['value' => $tx['amount'], 'unit' => $tx['currency'] ?? 'XOF'],
            'reference' => $tx['id'],
            'metadata'  => ['description' => $tx['description'] ?? 'Payment'],
        ]);

        $res = $this->http('POST', "{$this->baseUrl}/api/eWallet/v1/payments", [
            "Authorization: Bearer $token",
            'Content-Type: application/json',
        ], $payload);

        if ($res['code'] < 200 || $res['code'] >= 300) {
            throw new \RuntimeException("OM payment init failed: " . $res['body']);
        }

        return [
            'checkout_url' => '',
            'external_id'  => $res['data']['transactionId'] ?? $res['data']['payToken'] ?? '',
            'requires_otp' => true,
            'pay_token'    => $res['data']['payToken'] ?? '',
        ];
    }

    /**
     * Confirm payment with OTP
     */
    public function confirmWithOtp(string $payToken, string $otp): array
    {
        $token = $this->authenticate();

        $payload = json_encode([
            'customer' => ['id' => '', 'walletType' => 'PRINCIPAL', 'otp' => $otp],
            'partner'  => ['id' => $this->merchantNumber, 'walletType' => 'PRINCIPAL', 'encryptedPinCode' => $this->pin],
        ]);

        $res = $this->http('POST', "{$this->baseUrl}/api/eWallet/v1/payments/{$payToken}", [
            "Authorization: Bearer $token",
            'Content-Type: application/json',
        ], $payload);

        $status = ($res['code'] >= 200 && $res['code'] < 300) ? 'succeeded' : 'failed';

        return [
            'status'      => $status,
            'external_id' => $res['data']['transactionId'] ?? '',
            'raw'         => $res['data'],
        ];
    }

    public function handleWebhook(string $payload, array $headers): array
    {
        $data = json_decode($payload, true);

        $status = match ($data['status'] ?? '') {
            'SUCCESSFULL', 'SUCCESS' => 'succeeded',
            'FAILED', 'ERROR' => 'failed',
            'CANCELLED' => 'cancelled',
            default => 'processing',
        };

        return [
            'status'      => $status,
            'external_id' => $data['transactionId'] ?? '',
            'reference'   => $data['reference'] ?? '',
            'amount'      => (int) ($data['amount']['value'] ?? 0),
            'raw'         => $data,
        ];
    }

    public function sendPayout(string $phone, int $amount, string $currency = 'XOF'): array
    {
        $token = $this->authenticate();

        $payload = json_encode([
            'customer' => ['id' => $phone, 'walletType' => 'PRINCIPAL'],
            'partner'  => ['id' => $this->merchantNumber, 'walletType' => 'PRINCIPAL', 'encryptedPinCode' => $this->pin],
            'amount'   => ['value' => $amount, 'unit' => $currency],
        ]);

        $res = $this->http('POST', "{$this->baseUrl}/api/eWallet/v1/cashins", [
            "Authorization: Bearer $token",
            'Content-Type: application/json',
        ], $payload);

        if ($res['code'] < 200 || $res['code'] >= 300) {
            throw new \RuntimeException("OM payout failed: " . $res['body']);
        }

        return [
            'external_id' => $res['data']['transactionId'] ?? '',
            'status'       => 'succeeded',
        ];
    }

    public function getBalance(): array
    {
        $token = $this->authenticate();

        $res = $this->http('POST', "{$this->baseUrl}/api/eWallet/v1/balance/{$this->merchantNumber}", [
            "Authorization: Bearer $token",
        ]);

        return [
            'amount'   => $res['data']['value'] ?? 0,
            'currency' => $res['data']['unit'] ?? 'XOF',
        ];
    }
}
