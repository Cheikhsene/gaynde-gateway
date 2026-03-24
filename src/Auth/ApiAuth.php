<?php

namespace Gaynde\Auth;

use Gaynde\Transaction\TransactionStore;

class ApiAuth
{
    private TransactionStore $store;

    public function __construct(TransactionStore $store)
    {
        $this->store = $store;
    }

    /**
     * Authenticate incoming API request via Bearer token (api_key)
     * Returns merchant row or null
     */
    public function authenticate(): ?array
    {
        $header = $_SERVER['HTTP_AUTHORIZATION'] ?? '';

        if (!preg_match('/^Bearer\s+(.+)$/i', $header, $m)) {
            return null;
        }

        $apiKey = trim($m[1]);
        return $this->store->findMerchantByApiKey($apiKey);
    }

    /**
     * Verify HMAC-SHA256 signature for webhook callbacks
     */
    public static function verifySignature(string $payload, string $signature, string $secret): bool
    {
        if (!str_contains($signature, ',')) {
            return hash_equals(hash_hmac('sha256', $payload, $secret), $signature);
        }

        // Format: t=timestamp,v1=signature
        $parts = [];
        foreach (explode(',', $signature) as $part) {
            [$k, $v] = explode('=', $part, 2);
            $parts[trim($k)] = trim($v);
        }

        if (!isset($parts['t'], $parts['v1'])) {
            return false;
        }

        // Reject signatures older than 5 minutes
        $timestamp = (int) $parts['t'];
        if (abs(time() - $timestamp) > 300) {
            return false;
        }

        $expected = hash_hmac('sha256', $parts['t'] . '.' . $payload, $secret);
        return hash_equals($expected, $parts['v1']);
    }

    /**
     * Generate HMAC-SHA256 signature for outgoing webhooks
     */
    public static function signPayload(string $payload, string $secret): string
    {
        $timestamp = time();
        $signature = hash_hmac('sha256', $timestamp . '.' . $payload, $secret);
        return "t={$timestamp},v1={$signature}";
    }

    /**
     * Generate a cryptographically secure random key
     */
    public static function generateKey(string $prefix = 'gd'): string
    {
        return $prefix . '_' . bin2hex(random_bytes(24));
    }
}
