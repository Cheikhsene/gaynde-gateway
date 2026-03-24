-- Gaynde Gateway - Database Schema

CREATE TABLE IF NOT EXISTS merchants (
    id TEXT PRIMARY KEY,
    name TEXT NOT NULL,
    api_key TEXT NOT NULL UNIQUE,
    secret_key TEXT NOT NULL,
    webhook_url TEXT,
    webhook_secret TEXT NOT NULL,
    active INTEGER DEFAULT 1,
    created_at TEXT DEFAULT (datetime('now')),
    updated_at TEXT DEFAULT (datetime('now'))
);

CREATE TABLE IF NOT EXISTS transactions (
    id TEXT PRIMARY KEY,
    merchant_id TEXT NOT NULL,
    provider TEXT NOT NULL,          -- wave, orange_money, stripe
    external_id TEXT,                -- provider's transaction ID
    amount INTEGER NOT NULL,         -- in smallest unit (FCFA)
    currency TEXT DEFAULT 'XOF',
    description TEXT,
    customer_phone TEXT,
    customer_email TEXT,
    metadata TEXT,                   -- JSON
    status TEXT DEFAULT 'pending',   -- pending, processing, succeeded, failed, cancelled
    checkout_url TEXT,               -- redirect URL for customer
    callback_data TEXT,              -- JSON from provider
    error_message TEXT,
    created_at TEXT DEFAULT (datetime('now')),
    updated_at TEXT DEFAULT (datetime('now')),
    FOREIGN KEY (merchant_id) REFERENCES merchants(id)
);

CREATE TABLE IF NOT EXISTS payouts (
    id TEXT PRIMARY KEY,
    merchant_id TEXT NOT NULL,
    provider TEXT NOT NULL,
    external_id TEXT,
    recipient_phone TEXT NOT NULL,
    amount INTEGER NOT NULL,
    currency TEXT DEFAULT 'XOF',
    status TEXT DEFAULT 'pending',
    callback_data TEXT,
    error_message TEXT,
    created_at TEXT DEFAULT (datetime('now')),
    updated_at TEXT DEFAULT (datetime('now')),
    FOREIGN KEY (merchant_id) REFERENCES merchants(id)
);

CREATE TABLE IF NOT EXISTS webhook_logs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    merchant_id TEXT NOT NULL,
    transaction_id TEXT,
    event TEXT NOT NULL,
    url TEXT NOT NULL,
    payload TEXT,
    response_code INTEGER,
    response_body TEXT,
    attempt INTEGER DEFAULT 1,
    created_at TEXT DEFAULT (datetime('now'))
);

CREATE INDEX idx_transactions_merchant ON transactions(merchant_id);
CREATE INDEX idx_transactions_status ON transactions(status);
CREATE INDEX idx_transactions_external ON transactions(external_id);
CREATE INDEX idx_payouts_merchant ON payouts(merchant_id);
CREATE INDEX idx_webhook_logs_tx ON webhook_logs(transaction_id);
