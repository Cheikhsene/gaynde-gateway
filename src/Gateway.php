<?php

namespace Gaynde;

use Gaynde\Auth\ApiAuth;
use Gaynde\Http\Response;
use Gaynde\Provider\ProviderInterface;
use Gaynde\Provider\WaveProvider;
use Gaynde\Provider\OrangeMoneyProvider;
use Gaynde\Provider\StripeProvider;
use Gaynde\Transaction\TransactionStore;
use Gaynde\Webhook\WebhookDispatcher;

class Gateway
{
    private TransactionStore $store;
    private ApiAuth $auth;
    private WebhookDispatcher $webhooks;
    private array $providers = [];

    public function __construct()
    {
        $this->store    = new TransactionStore();
        $this->auth     = new ApiAuth($this->store);
        $this->webhooks = new WebhookDispatcher($this->store);

        $this->registerProviders();
    }

    private function registerProviders(): void
    {
        if (Config::get('WAVE_API_KEY'))       $this->providers['wave']         = new WaveProvider();
        if (Config::get('STRIPE_SECRET_KEY'))   $this->providers['stripe']       = new StripeProvider();
        if (Config::get('OM_CLIENT_ID'))        $this->providers['orange_money'] = new OrangeMoneyProvider();
    }

    private function getProvider(string $name): ProviderInterface
    {
        if (!isset($this->providers[$name])) {
            Response::error("Provider '$name' not configured", 400);
        }
        return $this->providers[$name];
    }

    public function handle(): void
    {
        $method = $_SERVER['REQUEST_METHOD'];
        $path   = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
        $path   = rtrim($path, '/');

        // Public routes (no auth)
        if ($path === '' || $path === '/') {
            Response::success(['gateway' => 'Gaynde Gateway', 'version' => '1.0.0', 'providers' => array_keys($this->providers)]);
        }

        // Webhook endpoints (provider auth, not merchant auth)
        if (preg_match('#^/webhooks/(\w+)$#', $path, $m) && $method === 'POST') {
            $this->handleProviderWebhook($m[1]);
        }

        // All other routes require merchant auth
        $merchant = $this->auth->authenticate();
        if (!$merchant) {
            Response::error('Invalid or missing API key', 401);
        }

        // Route matching
        match (true) {
            // Transactions
            $method === 'POST' && $path === '/v1/checkout'
                => $this->createCheckout($merchant),
            $method === 'GET' && preg_match('#^/v1/transactions/(\w+)$#', $path, $m)
                => $this->getTransaction($merchant, $m[1]),

            // Orange Money OTP confirmation
            $method === 'POST' && preg_match('#^/v1/transactions/(\w+)/confirm$#', $path, $m)
                => $this->confirmOtp($merchant, $m[1]),

            // Payouts
            $method === 'POST' && $path === '/v1/payouts'
                => $this->createPayout($merchant),
            $method === 'GET' && preg_match('#^/v1/payouts/(\w+)$#', $path, $m)
                => $this->getPayout($merchant, $m[1]),

            // Balance
            $method === 'GET' && preg_match('#^/v1/balance/(\w+)$#', $path, $m)
                => $this->getBalance($m[1]),

            // Providers list
            $method === 'GET' && $path === '/v1/providers'
                => Response::success(['providers' => array_keys($this->providers)]),

            default => Response::error('Not found', 404),
        };
    }

    // === Checkout ===

    private function createCheckout(array $merchant): void
    {
        $input = json_decode(file_get_contents('php://input'), true);
        if (!$input) Response::error('Invalid JSON body');

        $required = ['provider', 'amount'];
        foreach ($required as $field) {
            if (empty($input[$field])) Response::error("Missing field: $field");
        }

        if ($input['amount'] < 1) Response::error('Amount must be positive');

        $provider = $this->getProvider($input['provider']);
        $appUrl   = Config::get('APP_URL', 'http://localhost:8888');

        $tx = $this->store->createTransaction([
            'merchant_id'    => $merchant['id'],
            'provider'       => $input['provider'],
            'amount'         => (int) $input['amount'],
            'currency'       => $input['currency'] ?? 'XOF',
            'description'    => $input['description'] ?? null,
            'customer_phone' => $input['customer_phone'] ?? null,
            'customer_email' => $input['customer_email'] ?? null,
            'metadata'       => $input['metadata'] ?? null,
        ]);

        $urls = [
            'success' => $input['success_url'] ?? "{$appUrl}/checkout/success?tx={$tx['id']}",
            'cancel'  => $input['cancel_url'] ?? "{$appUrl}/checkout/cancel?tx={$tx['id']}",
            'failure' => $input['failure_url'] ?? "{$appUrl}/checkout/failure?tx={$tx['id']}",
        ];

        try {
            $result = $provider->createCheckout($tx, $urls);

            $this->store->updateTransaction($tx['id'], [
                'external_id'  => $result['external_id'] ?? null,
                'checkout_url' => $result['checkout_url'] ?? null,
                'status'       => 'processing',
            ]);

            $tx = $this->store->findTransaction($tx['id']);
            Response::success(['transaction' => $tx], 201);
        } catch (\Throwable $e) {
            $this->store->updateTransaction($tx['id'], [
                'status'        => 'failed',
                'error_message' => $e->getMessage(),
            ]);
            Response::error($e->getMessage(), 502);
        }
    }

    private function getTransaction(array $merchant, string $id): void
    {
        $tx = $this->store->findTransaction($id);
        if (!$tx || $tx['merchant_id'] !== $merchant['id']) {
            Response::error('Transaction not found', 404);
        }
        Response::success(['transaction' => $tx]);
    }

    private function confirmOtp(array $merchant, string $id): void
    {
        $tx = $this->store->findTransaction($id);
        if (!$tx || $tx['merchant_id'] !== $merchant['id']) {
            Response::error('Transaction not found', 404);
        }
        if ($tx['provider'] !== 'orange_money') {
            Response::error('OTP confirmation only available for Orange Money');
        }

        $input = json_decode(file_get_contents('php://input'), true);
        if (empty($input['otp'])) Response::error('Missing OTP');

        $provider = $this->getProvider('orange_money');
        $result = $provider->confirmWithOtp($tx['external_id'], $input['otp']);

        $this->store->updateTransaction($tx['id'], [
            'status'        => $result['status'],
            'callback_data' => json_encode($result['raw']),
        ]);

        $tx = $this->store->findTransaction($tx['id']);

        if ($result['status'] === 'succeeded') {
            $this->webhooks->dispatch($merchant, 'payment.succeeded', $tx);
        }

        Response::success(['transaction' => $tx]);
    }

    // === Payouts ===

    private function createPayout(array $merchant): void
    {
        $input = json_decode(file_get_contents('php://input'), true);
        if (!$input) Response::error('Invalid JSON body');

        foreach (['provider', 'amount', 'recipient_phone'] as $f) {
            if (empty($input[$f])) Response::error("Missing field: $f");
        }

        $provider = $this->getProvider($input['provider']);

        $payout = $this->store->createPayout([
            'merchant_id'     => $merchant['id'],
            'provider'        => $input['provider'],
            'recipient_phone' => $input['recipient_phone'],
            'amount'          => (int) $input['amount'],
            'currency'        => $input['currency'] ?? 'XOF',
        ]);

        try {
            $result = $provider->sendPayout(
                $input['recipient_phone'],
                (int) $input['amount'],
                $input['currency'] ?? 'XOF'
            );

            $this->store->updatePayout($payout['id'], [
                'external_id' => $result['external_id'] ?? null,
                'status'      => $result['status'],
            ]);

            $payout = $this->store->findPayout($payout['id']);
            $this->webhooks->dispatch($merchant, 'payout.' . $result['status'], $payout);
            Response::success(['payout' => $payout], 201);
        } catch (\Throwable $e) {
            $this->store->updatePayout($payout['id'], [
                'status'        => 'failed',
                'error_message' => $e->getMessage(),
            ]);
            Response::error($e->getMessage(), 502);
        }
    }

    private function getPayout(array $merchant, string $id): void
    {
        $payout = $this->store->findPayout($id);
        if (!$payout || $payout['merchant_id'] !== $merchant['id']) {
            Response::error('Payout not found', 404);
        }
        Response::success(['payout' => $payout]);
    }

    // === Provider Webhooks ===

    private function handleProviderWebhook(string $providerName): void
    {
        $provider = $this->getProvider($providerName);
        $payload  = file_get_contents('php://input');
        $headers  = $_SERVER;

        try {
            $result = $provider->handleWebhook($payload, $headers);
        } catch (\Throwable $e) {
            Response::error('Webhook verification failed: ' . $e->getMessage(), 403);
        }

        // Find transaction by reference (our tx ID) or external ID
        $tx = null;
        if (!empty($result['reference'])) {
            $tx = $this->store->findTransaction($result['reference']);
        }
        if (!$tx && !empty($result['external_id'])) {
            $tx = $this->store->findTransactionByExternalId($result['external_id']);
        }

        if (!$tx) {
            Response::error('Transaction not found for webhook', 404);
        }

        // Skip if already in terminal state
        if (in_array($tx['status'], ['succeeded', 'failed', 'cancelled'])) {
            Response::success(['message' => 'Already processed']);
        }

        $this->store->updateTransaction($tx['id'], [
            'status'        => $result['status'],
            'callback_data' => json_encode($result['raw']),
        ]);

        $tx = $this->store->findTransaction($tx['id']);
        $merchant = $this->store->findMerchant($tx['merchant_id']);

        if ($merchant) {
            $event = match ($result['status']) {
                'succeeded' => 'payment.succeeded',
                'failed'    => 'payment.failed',
                'cancelled' => 'payment.cancelled',
                default     => 'payment.updated',
            };
            $this->webhooks->dispatch($merchant, $event, $tx);
        }

        Response::success(['message' => 'Webhook processed']);
    }

    // === Balance ===

    private function getBalance(string $providerName): void
    {
        $provider = $this->getProvider($providerName);
        Response::success(['balance' => $provider->getBalance()]);
    }

    // === Setup ===

    public function getStore(): TransactionStore
    {
        return $this->store;
    }
}
