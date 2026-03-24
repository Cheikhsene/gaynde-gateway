<?php

namespace Gaynde\Webhook;

use Gaynde\Auth\ApiAuth;
use Gaynde\Config;
use Gaynde\Transaction\TransactionStore;

class WebhookDispatcher
{
    private TransactionStore $store;

    public function __construct(TransactionStore $store)
    {
        $this->store = $store;
    }

    public function dispatch(array $merchant, string $event, array $transaction): bool
    {
        $url = $merchant['webhook_url'] ?? '';
        if (!$url) return false;

        $payload = json_encode([
            'event'       => $event,
            'transaction' => $transaction,
            'timestamp'   => time(),
        ], JSON_UNESCAPED_UNICODE);

        $signature  = ApiAuth::signPayload($payload, $merchant['webhook_secret']);
        $maxRetries = (int) Config::get('WEBHOOK_RETRY_COUNT', '3');
        $timeout    = (int) Config::get('WEBHOOK_TIMEOUT', '10');

        for ($attempt = 1; $attempt <= $maxRetries; $attempt++) {
            $ch = curl_init();
            curl_setopt_array($ch, [
                CURLOPT_URL            => $url,
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => $payload,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => $timeout,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_HTTPHEADER     => [
                    'Content-Type: application/json',
                    'Gaynde-Signature: ' . $signature,
                    'Gaynde-Event: ' . $event,
                    'User-Agent: GayndeGateway/1.0',
                ],
            ]);

            $response     = curl_exec($ch);
            $responseCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            $this->store->logWebhook(
                $merchant['id'],
                $transaction['id'] ?? null,
                $event,
                $url,
                $payload,
                $responseCode,
                $response ?: null,
                $attempt
            );

            if ($responseCode >= 200 && $responseCode < 300) {
                return true;
            }

            if ($attempt < $maxRetries) {
                usleep($attempt * 500000);
            }
        }

        return false;
    }
}
