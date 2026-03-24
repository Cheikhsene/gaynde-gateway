# Gaynde Gateway

Payment gateway open source pour l'Afrique de l'Ouest. Supporte **Wave**, **Orange Money** et **Stripe**.

Zero dependency. PHP 8.1+. SQLite ou MySQL. Prêt en 5 minutes.

```
POST /v1/checkout     → Créer un paiement
GET  /v1/transactions → Suivre une transaction
POST /v1/payouts      → Envoyer de l'argent
POST /webhooks/:provider → Recevoir les confirmations
```

---

## Installation du serveur

```bash
git clone https://github.com/your-org/gaynde-gateway.git
cd gaynde-gateway
cp .env.example .env         # Remplir vos clés API
composer dump-autoload
php bin/setup                # Crée la DB + premier marchand
php -S localhost:8888 public/index.php
```

Le setup affiche vos clés marchand :

```
┌─────────────────────────────────────────────────────────┐
│  Merchant ID:     mch_xxxxxxxxxxxxxxxx                  │
│  API Key:         gd_live_xxxxxxxxxxxxxxxxxxxx          │
│  Secret Key:      gd_secret_xxxxxxxxxxxxxxxxxx          │
│  Webhook Secret:  gd_whsec_xxxxxxxxxxxxxxxxxxx          │
└─────────────────────────────────────────────────────────┘
```

---

## API Reference

### Authentification

Toutes les requêtes (sauf `/webhooks/*`) nécessitent un header :

```
Authorization: Bearer gd_live_xxxxxxxxxxxxxxxxxxxx
```

### POST /v1/checkout

Crée une session de paiement.

```json
{
    "provider": "wave",
    "amount": 5000,
    "currency": "XOF",
    "description": "Commande #1234",
    "customer_phone": "771234567",
    "success_url": "https://monsite.com/success",
    "cancel_url": "https://monsite.com/cancel",
    "metadata": { "order_id": "1234" }
}
```

Réponse :

```json
{
    "error": false,
    "transaction": {
        "id": "tx_a1b2c3d4e5f6...",
        "status": "processing",
        "checkout_url": "https://pay.wave.com/...",
        "provider": "wave",
        "amount": 5000,
        "currency": "XOF"
    }
}
```

Providers disponibles : `wave`, `orange_money`, `stripe`

### GET /v1/transactions/:id

```json
{
    "error": false,
    "transaction": {
        "id": "tx_a1b2c3...",
        "status": "succeeded",
        "amount": 5000
    }
}
```

### POST /v1/transactions/:id/confirm

Pour Orange Money uniquement (confirmation OTP) :

```json
{ "otp": "123456" }
```

### POST /v1/payouts

Envoyer de l'argent vers un numéro mobile :

```json
{
    "provider": "wave",
    "amount": 10000,
    "recipient_phone": "771234567"
}
```

### Webhooks

Gaynde envoie un POST à votre `webhook_url` quand un paiement change de statut.

Header de signature : `Gaynde-Signature: t=1234567890,v1=hmac_hash`

Body :

```json
{
    "event": "payment.succeeded",
    "transaction": { "id": "tx_...", "status": "succeeded", "amount": 5000 },
    "timestamp": 1234567890
}
```

Events : `payment.succeeded`, `payment.failed`, `payment.cancelled`, `payout.succeeded`, `payout.failed`

---

## Intégration par plateforme

### PHP natif

Copiez `sdk/GayndeClient.php` dans votre projet. Un seul fichier, zero dependency.

**Paiement :**

```php
<?php
require_once 'GayndeClient.php';

$gaynde = new GayndeClient('https://pay.votre-domaine.com', 'gd_live_xxx');

// Créer un checkout
$tx = $gaynde->checkout('wave', 5000, [
    'description'    => 'Commande #' . $orderId,
    'customer_phone' => $_POST['phone'],
    'success_url'    => 'https://monsite.com/merci?order=' . $orderId,
    'cancel_url'     => 'https://monsite.com/panier',
    'metadata'       => ['order_id' => $orderId],
]);

// Sauvegarder tx['id'] en base, puis rediriger
$_SESSION['gaynde_tx'] = $tx['id'];
header('Location: ' . $tx['checkout_url']);
```

**Webhook :**

```php
<?php
// webhook.php — URL à configurer dans votre dashboard Gaynde
require_once 'GayndeClient.php';

$payload   = file_get_contents('php://input');
$signature = $_SERVER['HTTP_GAYNDE_SIGNATURE'] ?? '';
$secret    = 'gd_whsec_xxx'; // Votre webhook secret

try {
    $event = GayndeClient::verifyWebhook($payload, $signature, $secret);

    if ($event['event'] === 'payment.succeeded') {
        $orderId = $event['transaction']['metadata']['order_id'] ?? null;
        // Marquer la commande comme payée dans votre DB
    }

    http_response_code(200);
    echo json_encode(['ok' => true]);
} catch (Exception $e) {
    http_response_code(400);
    echo json_encode(['error' => $e->getMessage()]);
}
```

---

### Laravel

**1. Installer le SDK**

```bash
mkdir -p app/Services
cp /chemin/vers/gaynde-gateway/sdk/GayndeClient.php app/Services/GayndeClient.php
```

**2. Configuration** — `config/services.php`

```php
'gaynde' => [
    'url'            => env('GAYNDE_URL', 'https://pay.votre-domaine.com'),
    'api_key'        => env('GAYNDE_API_KEY'),
    'webhook_secret' => env('GAYNDE_WEBHOOK_SECRET'),
],
```

`.env` :

```
GAYNDE_URL=https://pay.votre-domaine.com
GAYNDE_API_KEY=gd_live_xxx
GAYNDE_WEBHOOK_SECRET=gd_whsec_xxx
```

**3. Service Provider** — `app/Providers/AppServiceProvider.php`

```php
use App\Services\GayndeClient;

public function register(): void
{
    $this->app->singleton(GayndeClient::class, function () {
        return new GayndeClient(
            config('services.gaynde.url'),
            config('services.gaynde.api_key')
        );
    });
}
```

**4. Controller de paiement** — `app/Http/Controllers/PaymentController.php`

```php
<?php

namespace App\Http\Controllers;

use App\Services\GayndeClient;
use Illuminate\Http\Request;

class PaymentController extends Controller
{
    public function __construct(private GayndeClient $gaynde) {}

    public function checkout(Request $request)
    {
        $request->validate([
            'provider' => 'required|in:wave,orange_money,stripe',
            'phone'    => 'required',
        ]);

        $order = auth()->user()->orders()->latest()->first();

        $tx = $this->gaynde->checkout($request->provider, $order->total, [
            'description'    => "Commande #{$order->id}",
            'customer_phone' => $request->phone,
            'success_url'    => route('payment.success', $order),
            'cancel_url'     => route('payment.cancel', $order),
            'metadata'       => ['order_id' => $order->id, 'user_id' => auth()->id()],
        ]);

        $order->update(['gaynde_tx_id' => $tx['id']]);

        return redirect($tx['checkout_url']);
    }

    public function success(Request $request, $order)
    {
        return view('payment.success', compact('order'));
    }
}
```

**5. Webhook** — `app/Http/Controllers/GayndeWebhookController.php`

```php
<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Services\GayndeClient;
use Illuminate\Http\Request;

class GayndeWebhookController extends Controller
{
    public function handle(Request $request)
    {
        $payload   = $request->getContent();
        $signature = $request->header('Gaynde-Signature', '');
        $secret    = config('services.gaynde.webhook_secret');

        try {
            $event = GayndeClient::verifyWebhook($payload, $signature, $secret);
        } catch (\Exception $e) {
            return response()->json(['error' => 'Invalid signature'], 400);
        }

        $tx = $event['transaction'];

        match ($event['event']) {
            'payment.succeeded' => $this->handleSuccess($tx),
            'payment.failed'    => $this->handleFailure($tx),
            default             => null,
        };

        return response()->json(['ok' => true]);
    }

    private function handleSuccess(array $tx): void
    {
        $orderId = $tx['metadata']['order_id'] ?? null;
        if ($orderId) {
            Order::where('id', $orderId)->update([
                'status'    => 'paid',
                'paid_at'   => now(),
                'paid_via'  => $tx['provider'],
            ]);
        }
    }

    private function handleFailure(array $tx): void
    {
        $orderId = $tx['metadata']['order_id'] ?? null;
        if ($orderId) {
            Order::where('id', $orderId)->update(['status' => 'payment_failed']);
        }
    }
}
```

**6. Routes** — `routes/web.php`

```php
Route::post('/pay', [PaymentController::class, 'checkout'])->name('payment.checkout');
Route::get('/pay/success/{order}', [PaymentController::class, 'success'])->name('payment.success');
Route::get('/pay/cancel/{order}', fn() => redirect('/panier'))->name('payment.cancel');
```

`routes/api.php` :

```php
Route::post('/webhooks/gaynde', [GayndeWebhookController::class, 'handle'])
    ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
```

---

### Symfony

**1. Installer** — copiez `GayndeClient.php` dans `src/Service/`

**2. Configuration** — `.env`

```
GAYNDE_URL=https://pay.votre-domaine.com
GAYNDE_API_KEY=gd_live_xxx
GAYNDE_WEBHOOK_SECRET=gd_whsec_xxx
```

`config/services.yaml` :

```yaml
services:
    App\Service\GayndeClient:
        arguments:
            $baseUrl: '%env(GAYNDE_URL)%'
            $apiKey: '%env(GAYNDE_API_KEY)%'
```

**3. Controller** — `src/Controller/PaymentController.php`

```php
<?php

namespace App\Controller;

use App\Service\GayndeClient;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Annotation\Route;

class PaymentController extends AbstractController
{
    public function __construct(private GayndeClient $gaynde) {}

    #[Route('/pay/{orderId}', methods: ['POST'])]
    public function checkout(int $orderId, Request $request): Response
    {
        $order = $this->getOrder($orderId); // votre logique

        $tx = $this->gaynde->checkout($request->request->get('provider', 'wave'), $order->getTotal(), [
            'description'    => "Commande #{$orderId}",
            'customer_phone' => $request->request->get('phone'),
            'success_url'    => $this->generateUrl('payment_success', ['id' => $orderId], 0),
            'cancel_url'     => $this->generateUrl('cart', [], 0),
            'metadata'       => ['order_id' => $orderId],
        ]);

        return $this->redirect($tx['checkout_url']);
    }

    #[Route('/webhooks/gaynde', methods: ['POST'])]
    public function webhook(Request $request): JsonResponse
    {
        $event = GayndeClient::verifyWebhook(
            $request->getContent(),
            $request->headers->get('Gaynde-Signature', ''),
            $this->getParameter('gaynde_webhook_secret')
        );

        if ($event['event'] === 'payment.succeeded') {
            $orderId = $event['transaction']['metadata']['order_id'];
            // Mettre à jour la commande
        }

        return new JsonResponse(['ok' => true]);
    }
}
```

---

### Node.js / Express

**SDK Node (inline, pas besoin de package) :**

```javascript
// lib/gaynde.js
class GayndeClient {
    constructor(baseUrl, apiKey) {
        this.baseUrl = baseUrl.replace(/\/$/, '');
        this.apiKey = apiKey;
    }

    async checkout(provider, amount, options = {}) {
        const res = await this.post('/v1/checkout', { provider, amount, ...options });
        return res.transaction;
    }

    async getTransaction(id) {
        const res = await this.get(`/v1/transactions/${id}`);
        return res.transaction;
    }

    async payout(provider, amount, recipientPhone) {
        const res = await this.post('/v1/payouts', { provider, amount, recipient_phone: recipientPhone });
        return res.payout;
    }

    static verifyWebhook(payload, signature, secret, tolerance = 300) {
        const crypto = require('crypto');
        const parts = {};
        signature.split(',').forEach(p => {
            const [k, v] = p.split('=', 2);
            parts[k.trim()] = v.trim();
        });
        if (!parts.t || !parts.v1) throw new Error('Invalid signature format');
        if (Math.abs(Date.now() / 1000 - parseInt(parts.t)) > tolerance) throw new Error('Webhook too old');
        const expected = crypto.createHmac('sha256', secret).update(`${parts.t}.${payload}`).digest('hex');
        if (expected !== parts.v1) throw new Error('Invalid signature');
        return JSON.parse(payload);
    }

    async get(path) { return this.request('GET', path); }
    async post(path, data) { return this.request('POST', path, data); }

    async request(method, path, data) {
        const res = await fetch(`${this.baseUrl}${path}`, {
            method,
            headers: {
                'Authorization': `Bearer ${this.apiKey}`,
                'Content-Type': 'application/json',
            },
            body: data ? JSON.stringify(data) : undefined,
        });
        const json = await res.json();
        if (!res.ok) throw new Error(json.message || `HTTP ${res.status}`);
        return json;
    }
}

module.exports = GayndeClient;
```

**Express app :**

```javascript
const express = require('express');
const GayndeClient = require('./lib/gaynde');

const app = express();
const gaynde = new GayndeClient(process.env.GAYNDE_URL, process.env.GAYNDE_API_KEY);

// Checkout
app.post('/pay', async (req, res) => {
    const { provider, phone, orderId } = req.body;
    const tx = await gaynde.checkout(provider, 5000, {
        description: `Order #${orderId}`,
        customer_phone: phone,
        success_url: `${process.env.APP_URL}/success?order=${orderId}`,
        cancel_url: `${process.env.APP_URL}/cart`,
        metadata: { order_id: orderId },
    });
    res.redirect(tx.checkout_url);
});

// Webhook
app.post('/webhooks/gaynde', express.raw({ type: '*/*' }), (req, res) => {
    const event = GayndeClient.verifyWebhook(
        req.body.toString(),
        req.headers['gaynde-signature'],
        process.env.GAYNDE_WEBHOOK_SECRET
    );

    if (event.event === 'payment.succeeded') {
        const orderId = event.transaction.metadata.order_id;
        // Mettre à jour commande en DB
    }

    res.json({ ok: true });
});

app.listen(3000);
```

---

### WordPress / WooCommerce

**1. Créer le plugin** — `wp-content/plugins/gaynde-gateway/`

```
gaynde-gateway/
├── gaynde-gateway.php
├── GayndeClient.php         ← copier depuis sdk/
└── includes/
    └── class-wc-gaynde.php
```

**2. Plugin principal** — `gaynde-gateway.php`

```php
<?php
/**
 * Plugin Name: Gaynde Gateway for WooCommerce
 * Description: Paiements Wave, Orange Money et Stripe via Gaynde Gateway
 * Version: 1.0.0
 */

if (!defined('ABSPATH')) exit;

add_action('plugins_loaded', function () {
    if (!class_exists('WC_Payment_Gateway')) return;

    require_once __DIR__ . '/GayndeClient.php';
    require_once __DIR__ . '/includes/class-wc-gaynde.php';

    add_filter('woocommerce_payment_gateways', function ($gateways) {
        $gateways[] = 'WC_Gaynde_Gateway';
        return $gateways;
    });
});

// Webhook endpoint
add_action('rest_api_init', function () {
    register_rest_route('gaynde/v1', '/webhook', [
        'methods'             => 'POST',
        'callback'            => 'gaynde_handle_webhook',
        'permission_callback' => '__return_true',
    ]);
});

function gaynde_handle_webhook($request) {
    $payload   = $request->get_body();
    $signature = $request->get_header('Gaynde-Signature') ?? '';
    $secret    = get_option('gaynde_webhook_secret', '');

    try {
        $event = GayndeClient::verifyWebhook($payload, $signature, $secret);
    } catch (Exception $e) {
        return new WP_REST_Response(['error' => 'Invalid signature'], 400);
    }

    if ($event['event'] === 'payment.succeeded') {
        $orderId = $event['transaction']['metadata']['order_id'] ?? 0;
        $order = wc_get_order($orderId);
        if ($order) {
            $order->payment_complete($event['transaction']['id']);
            $order->add_order_note('Payé via Gaynde (' . $event['transaction']['provider'] . ')');
        }
    }

    return new WP_REST_Response(['ok' => true]);
}
```

**3. Gateway WooCommerce** — `includes/class-wc-gaynde.php`

```php
<?php

class WC_Gaynde_Gateway extends WC_Payment_Gateway
{
    public function __construct()
    {
        $this->id                 = 'gaynde';
        $this->method_title       = 'Gaynde Gateway';
        $this->method_description = 'Wave, Orange Money, Stripe via Gaynde';
        $this->has_fields         = true;

        $this->init_form_fields();
        $this->init_settings();

        $this->title   = $this->get_option('title', 'Paiement mobile');
        $this->enabled = $this->get_option('enabled');

        add_action('woocommerce_update_options_payment_gateways_' . $this->id, [$this, 'process_admin_options']);
    }

    public function init_form_fields()
    {
        $this->form_fields = [
            'enabled'        => ['title' => 'Activer', 'type' => 'checkbox', 'default' => 'yes'],
            'title'          => ['title' => 'Titre', 'type' => 'text', 'default' => 'Wave / Orange Money'],
            'gaynde_url'     => ['title' => 'URL Gaynde', 'type' => 'text', 'default' => 'https://pay.votre-domaine.com'],
            'api_key'        => ['title' => 'API Key', 'type' => 'password'],
            'webhook_secret' => ['title' => 'Webhook Secret', 'type' => 'password'],
        ];
    }

    public function payment_fields()
    {
        echo '<p>Choisissez votre moyen de paiement :</p>';
        echo '<select name="gaynde_provider" style="width:100%;padding:8px">';
        echo '<option value="wave">Wave</option>';
        echo '<option value="orange_money">Orange Money</option>';
        echo '<option value="stripe">Carte bancaire</option>';
        echo '</select>';
        echo '<br><br><input type="tel" name="gaynde_phone" placeholder="Numéro de téléphone" style="width:100%;padding:8px">';
    }

    public function process_payment($orderId)
    {
        $order  = wc_get_order($orderId);
        $gaynde = new GayndeClient($this->get_option('gaynde_url'), $this->get_option('api_key'));

        $tx = $gaynde->checkout($_POST['gaynde_provider'], (int) $order->get_total(), [
            'description'    => "Commande #{$orderId} - " . get_bloginfo('name'),
            'customer_phone' => sanitize_text_field($_POST['gaynde_phone']),
            'customer_email' => $order->get_billing_email(),
            'success_url'    => $this->get_return_url($order),
            'cancel_url'     => wc_get_checkout_url(),
            'metadata'       => ['order_id' => $orderId, 'site' => home_url()],
        ]);

        $order->update_meta_data('_gaynde_tx_id', $tx['id']);
        $order->save();

        return ['result' => 'success', 'redirect' => $tx['checkout_url']];
    }
}
```

**4. Configurer** : WooCommerce → Réglages → Paiements → Gaynde Gateway

---

### Drupal Commerce

**1. Module custom** — `modules/custom/gaynde_payment/`

`gaynde_payment.info.yml` :

```yaml
name: 'Gaynde Payment'
type: module
core_version_requirement: ^9 || ^10
package: Commerce
dependencies:
  - commerce:commerce_payment
```

`src/Plugin/Commerce/PaymentGateway/GayndeGateway.php` :

```php
<?php

namespace Drupal\gaynde_payment\Plugin\Commerce\PaymentGateway;

use Drupal\commerce_payment\Plugin\Commerce\PaymentGateway\OffsitePaymentGatewayBase;
use Drupal\commerce_order\Entity\OrderInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * @CommercePaymentGateway(
 *   id = "gaynde",
 *   label = "Gaynde Gateway (Wave / Orange Money / Stripe)",
 *   display_label = "Paiement mobile",
 *   forms = {
 *     "offsite-payment" = "Drupal\gaynde_payment\PluginForm\GayndeForm",
 *   },
 * )
 */
class GayndeGateway extends OffsitePaymentGatewayBase
{
    public function onReturn(OrderInterface $order, Request $request)
    {
        // Vérifier le statut de la transaction
        require_once DRUPAL_ROOT . '/../sdk/GayndeClient.php';
        $gaynde = new \GayndeClient(
            $this->configuration['gaynde_url'],
            $this->configuration['api_key']
        );

        $txId = $order->getData('gaynde_tx_id');
        $tx   = $gaynde->getTransaction($txId);

        if ($tx['status'] === 'succeeded') {
            $payment = $this->createPayment($order, $tx);
            $payment->setState('completed');
            $payment->save();
        }
    }

    public function onNotify(Request $request)
    {
        // Webhook handler — même logique que les autres plateformes
        require_once DRUPAL_ROOT . '/../sdk/GayndeClient.php';
        $event = \GayndeClient::verifyWebhook(
            $request->getContent(),
            $request->headers->get('Gaynde-Signature', ''),
            $this->configuration['webhook_secret']
        );

        // Trouver et mettre à jour la commande
    }
}
```

---

### PrestaShop

**1. Module** — `modules/gayndepayment/`

`gayndepayment.php` :

```php
<?php

if (!defined('_PS_VERSION_')) exit;

class GayndePayment extends PaymentModule
{
    public function __construct()
    {
        $this->name                   = 'gayndepayment';
        $this->tab                    = 'payments_gateways';
        $this->version                = '1.0.0';
        $this->author                 = 'Gaynde';
        $this->need_instance          = 0;
        $this->bootstrap              = true;
        $this->ps_versions_compliancy = ['min' => '1.7', 'max' => _PS_VERSION_];

        parent::__construct();

        $this->displayName = 'Gaynde Gateway';
        $this->description = 'Wave, Orange Money, Stripe';
    }

    public function install()
    {
        return parent::install()
            && $this->registerHook('paymentOptions')
            && $this->registerHook('paymentReturn');
    }

    public function hookPaymentOptions($params)
    {
        $option = new \PrestaShop\PrestaShop\Core\Payment\PaymentOption();
        $option->setModuleName($this->name)
               ->setCallToActionText('Payer avec Wave / Orange Money')
               ->setAction($this->context->link->getModuleLink($this->name, 'payment', [], true))
               ->setAdditionalInformation('<p>Paiement sécurisé via Gaynde Gateway</p>');

        return [$option];
    }
}
```

`controllers/front/payment.php` :

```php
<?php

class GayndePaymentPaymentModuleFrontController extends ModuleFrontController
{
    public function postProcess()
    {
        require_once _PS_MODULE_DIR_ . 'gayndepayment/sdk/GayndeClient.php';

        $cart   = $this->context->cart;
        $total  = (int) ($cart->getOrderTotal() * 1); // Déjà en FCFA
        $gaynde = new GayndeClient(
            Configuration::get('GAYNDE_URL'),
            Configuration::get('GAYNDE_API_KEY')
        );

        $tx = $gaynde->checkout(Tools::getValue('provider', 'wave'), $total, [
            'description'    => 'Commande PrestaShop #' . $cart->id,
            'customer_phone' => Tools::getValue('phone'),
            'customer_email' => $this->context->customer->email,
            'success_url'    => $this->context->link->getModuleLink($this->module->name, 'confirmation'),
            'cancel_url'     => $this->context->link->getPageLink('order'),
            'metadata'       => ['cart_id' => $cart->id],
        ]);

        Tools::redirect($tx['checkout_url']);
    }
}
```

`controllers/front/webhook.php` :

```php
<?php

class GayndePaymentWebhookModuleFrontController extends ModuleFrontController
{
    public function postProcess()
    {
        require_once _PS_MODULE_DIR_ . 'gayndepayment/sdk/GayndeClient.php';

        $event = GayndeClient::verifyWebhook(
            file_get_contents('php://input'),
            $_SERVER['HTTP_GAYNDE_SIGNATURE'] ?? '',
            Configuration::get('GAYNDE_WEBHOOK_SECRET')
        );

        if ($event['event'] === 'payment.succeeded') {
            $cartId = $event['transaction']['metadata']['cart_id'];
            $cart   = new Cart($cartId);

            $this->module->validateOrder(
                $cartId,
                Configuration::get('PS_OS_PAYMENT'),
                $event['transaction']['amount'],
                'Gaynde (' . $event['transaction']['provider'] . ')',
                null, [], null, false, $cart->secure_key
            );
        }

        die(json_encode(['ok' => true]));
    }
}
```

---

### Shopify (Custom App / Checkout Extension)

Shopify utilise des apps externes pour les paiements custom. Créez un backend qui fait le pont :

**Backend Node.js :**

```javascript
// server.js — Shopify Payment App backend
const express = require('express');
const GayndeClient = require('./lib/gaynde');
const crypto = require('crypto');

const app = express();
const gaynde = new GayndeClient(process.env.GAYNDE_URL, process.env.GAYNDE_API_KEY);

// Shopify redirige ici après checkout
app.get('/pay', async (req, res) => {
    const { amount, currency, order_id, phone, provider, return_url } = req.query;

    const tx = await gaynde.checkout(provider || 'wave', parseInt(amount), {
        description: `Shopify Order #${order_id}`,
        customer_phone: phone,
        currency: currency || 'XOF',
        success_url: return_url || `${process.env.APP_URL}/success`,
        cancel_url: `${process.env.APP_URL}/cancel`,
        metadata: { shopify_order_id: order_id },
    });

    res.redirect(tx.checkout_url);
});

// Gaynde webhook → Shopify order update
app.post('/webhooks/gaynde', express.raw({ type: '*/*' }), async (req, res) => {
    const event = GayndeClient.verifyWebhook(
        req.body.toString(),
        req.headers['gaynde-signature'],
        process.env.GAYNDE_WEBHOOK_SECRET
    );

    if (event.event === 'payment.succeeded') {
        const shopifyOrderId = event.transaction.metadata.shopify_order_id;
        // Appeler Shopify Admin API pour marquer comme payé
        // POST /admin/api/2024-01/orders/{id}/transactions.json
    }

    res.json({ ok: true });
});

app.listen(3000);
```

**Côté Shopify** : Ajoutez un bouton "Payer avec Wave/OM" dans votre theme qui redirige vers votre backend `/pay?amount=...&order_id=...`

---

## Récapitulatif rapide

| Plateforme | SDK | Fichiers à créer |
|---|---|---|
| **PHP natif** | `GayndeClient.php` | 1 fichier paiement + 1 fichier webhook |
| **Laravel** | `GayndeClient.php` dans `app/Services/` | Controller + routes + .env |
| **Symfony** | `GayndeClient.php` dans `src/Service/` | Controller + services.yaml |
| **Node.js** | `gaynde.js` inline | Route checkout + route webhook |
| **WordPress** | Plugin WooCommerce | 3 fichiers dans `wp-content/plugins/` |
| **Drupal** | Module Commerce | Plugin + Form + webhook handler |
| **PrestaShop** | Module natif | Module + 2 controllers front |
| **Shopify** | App backend externe | Server Node/PHP + webhook |

## Sécurité

- Toujours vérifier la signature webhook (`Gaynde-Signature`)
- Ne jamais stocker l'API Key côté client
- Utiliser HTTPS en production
- Les clés sont dans `.env`, jamais dans le code
- Les webhooks expirent après 5 minutes (protection replay)
- 3 retries automatiques avec backoff exponentiel

## Licence

MIT
