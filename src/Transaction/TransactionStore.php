<?php

namespace Gaynde\Transaction;

use PDO;
use Gaynde\Config;

class TransactionStore
{
    private PDO $pdo;

    public function __construct()
    {
        $driver = Config::get('DB_DRIVER', 'sqlite');

        if ($driver === 'sqlite') {
            $path = Config::get('DB_PATH', 'db/gaynde.sqlite');
            if (!str_starts_with($path, '/')) {
                $path = dirname(__DIR__, 2) . '/' . $path;
            }
            $this->pdo = new PDO("sqlite:$path");
        } else {
            $dsn = "{$driver}:host=" . Config::get('DB_HOST', 'localhost')
                 . ";dbname=" . Config::require('DB_NAME')
                 . ";charset=utf8mb4";
            $this->pdo = new PDO($dsn, Config::get('DB_USER'), Config::get('DB_PASS'));
        }

        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    }

    public function getPdo(): PDO
    {
        return $this->pdo;
    }

    public function migrate(): void
    {
        $sql = file_get_contents(dirname(__DIR__, 2) . '/db/schema.sql');
        $this->pdo->exec($sql);
    }

    // === Merchants ===

    public function findMerchantByApiKey(string $apiKey): ?array
    {
        $stmt = $this->pdo->prepare("SELECT * FROM merchants WHERE api_key = ? AND active = 1");
        $stmt->execute([$apiKey]);
        return $stmt->fetch() ?: null;
    }

    public function findMerchant(string $id): ?array
    {
        $stmt = $this->pdo->prepare("SELECT * FROM merchants WHERE id = ?");
        $stmt->execute([$id]);
        return $stmt->fetch() ?: null;
    }

    public function createMerchant(string $id, string $name, string $apiKey, string $secretKey, string $webhookSecret, ?string $webhookUrl = null): array
    {
        $stmt = $this->pdo->prepare("INSERT INTO merchants (id, name, api_key, secret_key, webhook_secret, webhook_url) VALUES (?, ?, ?, ?, ?, ?)");
        $stmt->execute([$id, $name, $apiKey, $secretKey, $webhookSecret, $webhookUrl]);
        return $this->findMerchant($id);
    }

    // === Transactions ===

    public function createTransaction(array $data): array
    {
        $id = $data['id'] ?? self::uid('tx');
        $stmt = $this->pdo->prepare("
            INSERT INTO transactions (id, merchant_id, provider, amount, currency, description, customer_phone, customer_email, metadata, status)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending')
        ");
        $stmt->execute([
            $id,
            $data['merchant_id'],
            $data['provider'],
            $data['amount'],
            $data['currency'] ?? 'XOF',
            $data['description'] ?? null,
            $data['customer_phone'] ?? null,
            $data['customer_email'] ?? null,
            isset($data['metadata']) ? json_encode($data['metadata']) : null,
        ]);
        return $this->findTransaction($id);
    }

    public function findTransaction(string $id): ?array
    {
        $stmt = $this->pdo->prepare("SELECT * FROM transactions WHERE id = ?");
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if ($row && $row['metadata']) {
            $row['metadata'] = json_decode($row['metadata'], true);
        }
        return $row ?: null;
    }

    public function findTransactionByExternalId(string $externalId): ?array
    {
        $stmt = $this->pdo->prepare("SELECT * FROM transactions WHERE external_id = ?");
        $stmt->execute([$externalId]);
        $row = $stmt->fetch();
        if ($row && $row['metadata']) {
            $row['metadata'] = json_decode($row['metadata'], true);
        }
        return $row ?: null;
    }

    public function updateTransaction(string $id, array $fields): void
    {
        $sets = [];
        $vals = [];
        foreach ($fields as $k => $v) {
            $sets[] = "$k = ?";
            $vals[] = $v;
        }
        $sets[] = "updated_at = datetime('now')";
        $vals[] = $id;
        $this->pdo->prepare("UPDATE transactions SET " . implode(', ', $sets) . " WHERE id = ?")->execute($vals);
    }

    // === Payouts ===

    public function createPayout(array $data): array
    {
        $id = $data['id'] ?? self::uid('po');
        $stmt = $this->pdo->prepare("
            INSERT INTO payouts (id, merchant_id, provider, recipient_phone, amount, currency, status)
            VALUES (?, ?, ?, ?, ?, ?, 'pending')
        ");
        $stmt->execute([
            $id,
            $data['merchant_id'],
            $data['provider'],
            $data['recipient_phone'],
            $data['amount'],
            $data['currency'] ?? 'XOF',
        ]);
        return $this->findPayout($id);
    }

    public function findPayout(string $id): ?array
    {
        $stmt = $this->pdo->prepare("SELECT * FROM payouts WHERE id = ?");
        $stmt->execute([$id]);
        return $stmt->fetch() ?: null;
    }

    public function updatePayout(string $id, array $fields): void
    {
        $sets = [];
        $vals = [];
        foreach ($fields as $k => $v) {
            $sets[] = "$k = ?";
            $vals[] = $v;
        }
        $sets[] = "updated_at = datetime('now')";
        $vals[] = $id;
        $this->pdo->prepare("UPDATE payouts SET " . implode(', ', $sets) . " WHERE id = ?")->execute($vals);
    }

    // === Webhook Logs ===

    public function logWebhook(string $merchantId, ?string $txId, string $event, string $url, string $payload, ?int $responseCode, ?string $responseBody, int $attempt = 1): void
    {
        $this->pdo->prepare("
            INSERT INTO webhook_logs (merchant_id, transaction_id, event, url, payload, response_code, response_body, attempt)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ")->execute([$merchantId, $txId, $event, $url, $payload, $responseCode, $responseBody, $attempt]);
    }

    public static function uid(string $prefix = ''): string
    {
        return ($prefix ? $prefix . '_' : '') . bin2hex(random_bytes(12));
    }
}
