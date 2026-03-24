# Gaynde Gateway — Documentation API v1

**Base URL** : `https://pay.votre-domaine.com`

---

## Table des matieres

1. [Authentification](#1-authentification)
2. [Formats et conventions](#2-formats-et-conventions)
3. [Codes d'erreur](#3-codes-derreur)
4. [Endpoints publics](#4-endpoints-publics)
   - [GET / — Statut gateway](#get----statut-gateway)
   - [POST /webhooks/:provider — Reception webhook provider](#post-webhooksprovider--reception-webhook-provider)
5. [Endpoints authentifies — Checkout](#5-endpoints-authentifies--checkout)
   - [POST /v1/checkout — Creer un paiement](#post-v1checkout--creer-un-paiement)
   - [GET /v1/transactions/:id — Recuperer une transaction](#get-v1transactionsid--recuperer-une-transaction)
   - [POST /v1/transactions/:id/confirm — Confirmer OTP Orange Money](#post-v1transactionsidconfirm--confirmer-otp-orange-money)
6. [Endpoints authentifies — Payouts](#6-endpoints-authentifies--payouts)
   - [POST /v1/payouts — Envoyer un payout](#post-v1payouts--envoyer-un-payout)
   - [GET /v1/payouts/:id — Recuperer un payout](#get-v1payoutsid--recuperer-un-payout)
7. [Endpoints authentifies — Utilitaires](#7-endpoints-authentifies--utilitaires)
   - [GET /v1/providers — Lister les providers](#get-v1providers--lister-les-providers)
   - [GET /v1/balance/:provider — Solde provider](#get-v1balanceprovider--solde-provider)
8. [Webhooks sortants](#8-webhooks-sortants)
9. [Objets de reference](#9-objets-de-reference)
10. [Flux de paiement par provider](#10-flux-de-paiement-par-provider)
11. [Exemples cURL complets](#11-exemples-curl-complets)

---

## 1. Authentification

Tous les endpoints sous `/v1/*` necessitent un header `Authorization` avec votre API Key :

```
Authorization: Bearer gd_live_xxxxxxxxxxxxxxxxxxxx
```

Les endpoints publics (`/` et `/webhooks/*`) ne necessitent pas d'authentification.

### Cles fournies a la creation du marchand

| Cle | Format | Usage |
|-----|--------|-------|
| **API Key** | `gd_live_...` | Header `Authorization: Bearer` pour les appels API |
| **Secret Key** | `gd_secret_...` | Jamais envoye — sert a identifier le marchand cote serveur |
| **Webhook Secret** | `gd_whsec_...` | Verification des signatures des webhooks recus |

### Reponse en cas d'echec d'authentification

```
HTTP 401 Unauthorized
```

```json
{
    "error": true,
    "message": "Invalid or missing API key"
}
```

---

## 2. Formats et conventions

| Element | Convention |
|---------|-----------|
| **Protocol** | HTTPS obligatoire en production |
| **Content-Type** | `application/json` pour toutes les requetes et reponses |
| **Montants** | Entiers en unite de base de la devise (1 = 1 FCFA, pas de centimes) |
| **Devise** | Code ISO 4217 — `XOF` (Franc CFA BCEAO) par defaut |
| **IDs** | Prefixes : `tx_` (transactions), `po_` (payouts), `mch_` (marchands) |
| **Dates** | Format ISO 8601 : `2024-03-15 14:30:00` |
| **Statuts** | `pending` → `processing` → `succeeded` / `failed` / `cancelled` |

### Enveloppe de reponse

Toutes les reponses suivent ce format :

**Succes :**

```json
{
    "error": false,
    "transaction": { ... }
}
```

**Erreur :**

```json
{
    "error": true,
    "message": "Description de l'erreur"
}
```

---

## 3. Codes d'erreur

| Code HTTP | Signification | Cause typique |
|-----------|--------------|---------------|
| `200` | OK | Requete traitee avec succes |
| `201` | Created | Transaction ou payout cree avec succes |
| `400` | Bad Request | Champ manquant, JSON invalide, provider non configure |
| `401` | Unauthorized | API Key manquante ou invalide |
| `403` | Forbidden | Signature webhook invalide |
| `404` | Not Found | Transaction/payout introuvable ou n'appartient pas au marchand |
| `502` | Bad Gateway | Le provider (Wave, OM, Stripe) a retourne une erreur |

---

## 4. Endpoints publics

### GET / — Statut gateway

Verifie que le serveur est en ligne et liste les providers actifs.

**Requete :**

```
GET /
```

Aucun header requis.

**Reponse :**

```
HTTP 200 OK
```

```json
{
    "error": false,
    "gateway": "Gaynde Gateway",
    "version": "1.0.0",
    "providers": ["wave", "orange_money", "stripe"]
}
```

Le tableau `providers` ne contient que les providers dont les cles API sont configurees dans `.env`.

---

### POST /webhooks/:provider — Reception webhook provider

Endpoint appele par les providers (Wave, Stripe, Orange Money) pour notifier les changements de statut. Chaque provider a son propre mecanisme de signature.

**URL :**

```
POST /webhooks/wave
POST /webhooks/stripe
POST /webhooks/orange_money
```

**Authentification :** Pas de Bearer token. La verification se fait via la signature du provider :

| Provider | Header de signature | Algorithme |
|----------|-------------------|------------|
| Wave | `Wave-Signature` | HMAC-SHA256 avec `WAVE_WEBHOOK_SECRET` |
| Stripe | `Stripe-Signature` | `t=timestamp,v1=hmac` avec `STRIPE_WEBHOOK_SECRET` |
| Orange Money | _(body signe)_ | Verification interne |

**Requete :** Le body est le payload JSON brut envoye par le provider. Ne pas le modifier.

**Reponse succes :**

```
HTTP 200 OK
```

```json
{
    "error": false,
    "message": "Webhook processed"
}
```

**Reponse si deja traite :**

```json
{
    "error": false,
    "message": "Already processed"
}
```

**Reponse erreur (signature invalide) :**

```
HTTP 403 Forbidden
```

```json
{
    "error": true,
    "message": "Webhook verification failed: Invalid Wave webhook signature"
}
```

**Comportement interne :**

1. Verifie la signature du provider
2. Extrait le statut (`succeeded`, `failed`, `cancelled`)
3. Retrouve la transaction via `client_reference` ou `external_id`
4. Met a jour le statut de la transaction
5. Ignore les transactions deja en etat terminal
6. Envoie un webhook sortant au marchand (voir section 8)

**Configuration chez les providers :**

| Provider | URL webhook a configurer |
|----------|------------------------|
| Wave | `https://pay.votre-domaine.com/webhooks/wave` |
| Stripe | `https://pay.votre-domaine.com/webhooks/stripe` |
| Orange Money | `https://pay.votre-domaine.com/webhooks/orange_money` |

---

## 5. Endpoints authentifies — Checkout

### POST /v1/checkout — Creer un paiement

Cree une session de paiement et retourne une URL de redirection pour le client.

**Requete :**

```
POST /v1/checkout
Authorization: Bearer gd_live_xxx
Content-Type: application/json
```

```json
{
    "provider": "wave",
    "amount": 5000,
    "currency": "XOF",
    "description": "Commande #1234",
    "customer_phone": "221771234567",
    "customer_email": "client@example.com",
    "success_url": "https://monsite.com/merci",
    "cancel_url": "https://monsite.com/panier",
    "failure_url": "https://monsite.com/echec",
    "metadata": {
        "order_id": "1234",
        "user_id": "42"
    }
}
```

**Parametres du body :**

| Champ | Type | Requis | Description |
|-------|------|--------|-------------|
| `provider` | string | **oui** | `wave`, `orange_money` ou `stripe` |
| `amount` | integer | **oui** | Montant en FCFA (minimum 1) |
| `currency` | string | non | Code devise ISO 4217. Defaut : `XOF` |
| `description` | string | non | Description affichee au client pendant le paiement |
| `customer_phone` | string | non | Numero de telephone du client (requis pour `orange_money`) |
| `customer_email` | string | non | Email du client |
| `success_url` | string | non | URL de redirection apres paiement reussi |
| `cancel_url` | string | non | URL de redirection si le client annule |
| `failure_url` | string | non | URL de redirection en cas d'echec |
| `metadata` | object | non | Donnees libres (JSON). Retournees dans les webhooks. Max 1 Ko. |

**Reponse succes :**

```
HTTP 201 Created
```

```json
{
    "error": false,
    "transaction": {
        "id": "tx_a1b2c3d4e5f6a1b2c3d4e5f6",
        "merchant_id": "mch_dc4068eb984925d5",
        "provider": "wave",
        "external_id": "cop_xxxxxxxxxxxxx",
        "amount": 5000,
        "currency": "XOF",
        "description": "Commande #1234",
        "customer_phone": "221771234567",
        "customer_email": "client@example.com",
        "metadata": {
            "order_id": "1234",
            "user_id": "42"
        },
        "status": "processing",
        "checkout_url": "https://pay.wave.com/c/cop_xxxxxxxxxxxxx",
        "callback_data": null,
        "error_message": null,
        "created_at": "2024-03-15 14:30:00",
        "updated_at": "2024-03-15 14:30:00"
    }
}
```

**Champ cle : `checkout_url`** — Redirigez votre client vers cette URL pour qu'il complete le paiement.

**Reponse erreur :**

```
HTTP 400 Bad Request
```

```json
{
    "error": true,
    "message": "Missing field: provider"
}
```

```
HTTP 502 Bad Gateway
```

```json
{
    "error": true,
    "message": "Wave checkout failed: insufficient balance"
}
```

**Notes par provider :**

| Provider | `checkout_url` | `customer_phone` | Flux |
|----------|---------------|-------------------|------|
| `wave` | URL Wave Pay — redirection | Optionnel | Redirect → Webhook |
| `orange_money` | Vide (`""`) | **Requis** | API → OTP → Confirm |
| `stripe` | URL Stripe Checkout — redirection | Optionnel | Redirect → Webhook |

---

### GET /v1/transactions/:id — Recuperer une transaction

**Requete :**

```
GET /v1/transactions/tx_a1b2c3d4e5f6a1b2c3d4e5f6
Authorization: Bearer gd_live_xxx
```

Aucun body.

**Parametres URL :**

| Parametre | Type | Description |
|-----------|------|-------------|
| `id` | string | ID de la transaction (format `tx_...`) |

**Reponse succes :**

```
HTTP 200 OK
```

```json
{
    "error": false,
    "transaction": {
        "id": "tx_a1b2c3d4e5f6a1b2c3d4e5f6",
        "merchant_id": "mch_dc4068eb984925d5",
        "provider": "wave",
        "external_id": "cop_xxxxxxxxxxxxx",
        "amount": 5000,
        "currency": "XOF",
        "description": "Commande #1234",
        "customer_phone": "221771234567",
        "customer_email": "client@example.com",
        "metadata": {
            "order_id": "1234",
            "user_id": "42"
        },
        "status": "succeeded",
        "checkout_url": "https://pay.wave.com/c/cop_xxxxxxxxxxxxx",
        "callback_data": "{\"id\":\"cop_xxx\",\"payment_status\":\"succeeded\",...}",
        "error_message": null,
        "created_at": "2024-03-15 14:30:00",
        "updated_at": "2024-03-15 14:31:12"
    }
}
```

**Reponse erreur :**

```
HTTP 404 Not Found
```

```json
{
    "error": true,
    "message": "Transaction not found"
}
```

Un marchand ne peut consulter que ses propres transactions.

**Valeurs possibles de `status` :**

| Statut | Description |
|--------|-------------|
| `pending` | Transaction creee, pas encore envoyee au provider |
| `processing` | Envoyee au provider, en attente de paiement client |
| `succeeded` | Paiement confirme par le provider |
| `failed` | Paiement echoue (fonds insuffisants, erreur technique, etc.) |
| `cancelled` | Paiement annule par le client ou expire |

---

### POST /v1/transactions/:id/confirm — Confirmer OTP Orange Money

**Specifique a Orange Money.** Apres la creation du checkout, Orange Money envoie un OTP par SMS au client. Cet endpoint sert a transmettre l'OTP pour finaliser le paiement.

**Requete :**

```
POST /v1/transactions/tx_a1b2c3d4e5f6a1b2c3d4e5f6/confirm
Authorization: Bearer gd_live_xxx
Content-Type: application/json
```

```json
{
    "otp": "123456"
}
```

**Parametres URL :**

| Parametre | Type | Description |
|-----------|------|-------------|
| `id` | string | ID de la transaction Orange Money |

**Parametres body :**

| Champ | Type | Requis | Description |
|-------|------|--------|-------------|
| `otp` | string | **oui** | Code OTP recu par SMS par le client (4-6 chiffres) |

**Reponse succes :**

```
HTTP 200 OK
```

```json
{
    "error": false,
    "transaction": {
        "id": "tx_a1b2c3d4e5f6a1b2c3d4e5f6",
        "status": "succeeded",
        "provider": "orange_money",
        "amount": 5000,
        "callback_data": "{\"transactionId\":\"xxx\",\"status\":\"SUCCESSFULL\"}"
    }
}
```

**Reponses erreur :**

```
HTTP 400 Bad Request — OTP manquant ou provider incompatible
```

```json
{
    "error": true,
    "message": "OTP confirmation only available for Orange Money"
}
```

```json
{
    "error": true,
    "message": "Missing OTP"
}
```

**Flux Orange Money complet :**

```
1. POST /v1/checkout {provider: "orange_money", customer_phone: "77...", amount: 5000}
   → Reponse: transaction avec status "processing"
   → Orange Money envoie un SMS OTP au client

2. Le client vous donne son OTP

3. POST /v1/transactions/tx_xxx/confirm {otp: "123456"}
   → Reponse: transaction avec status "succeeded" ou "failed"
   → Webhook "payment.succeeded" envoye a votre webhook_url
```

---

## 6. Endpoints authentifies — Payouts

### POST /v1/payouts — Envoyer un payout

Envoie de l'argent vers un numero de telephone mobile via Wave ou Orange Money.

**Requete :**

```
POST /v1/payouts
Authorization: Bearer gd_live_xxx
Content-Type: application/json
```

```json
{
    "provider": "wave",
    "amount": 10000,
    "recipient_phone": "221771234567",
    "currency": "XOF"
}
```

**Parametres body :**

| Champ | Type | Requis | Description |
|-------|------|--------|-------------|
| `provider` | string | **oui** | `wave` ou `orange_money` (Stripe non supporte pour les payouts) |
| `amount` | integer | **oui** | Montant en FCFA |
| `recipient_phone` | string | **oui** | Numero du destinataire (format international recommande) |
| `currency` | string | non | Code devise. Defaut : `XOF` |

**Reponse succes :**

```
HTTP 201 Created
```

```json
{
    "error": false,
    "payout": {
        "id": "po_f1e2d3c4b5a6f1e2d3c4b5a6",
        "merchant_id": "mch_dc4068eb984925d5",
        "provider": "wave",
        "external_id": "pyt_xxxxxxxxxxxxx",
        "recipient_phone": "221771234567",
        "amount": 10000,
        "currency": "XOF",
        "status": "succeeded",
        "callback_data": null,
        "error_message": null,
        "created_at": "2024-03-15 15:00:00",
        "updated_at": "2024-03-15 15:00:01"
    }
}
```

**Reponse erreur :**

```
HTTP 400 — Stripe non supporte pour les payouts
```

```json
{
    "error": true,
    "message": "Stripe does not support phone-based payouts. Use Wave or Orange Money."
}
```

```
HTTP 502 — Fonds insuffisants ou erreur provider
```

```json
{
    "error": true,
    "message": "Wave payout failed: insufficient balance"
}
```

---

### GET /v1/payouts/:id — Recuperer un payout

**Requete :**

```
GET /v1/payouts/po_f1e2d3c4b5a6f1e2d3c4b5a6
Authorization: Bearer gd_live_xxx
```

**Parametres URL :**

| Parametre | Type | Description |
|-----------|------|-------------|
| `id` | string | ID du payout (format `po_...`) |

**Reponse succes :**

```
HTTP 200 OK
```

```json
{
    "error": false,
    "payout": {
        "id": "po_f1e2d3c4b5a6f1e2d3c4b5a6",
        "merchant_id": "mch_dc4068eb984925d5",
        "provider": "wave",
        "external_id": "pyt_xxxxxxxxxxxxx",
        "recipient_phone": "221771234567",
        "amount": 10000,
        "currency": "XOF",
        "status": "succeeded",
        "callback_data": null,
        "error_message": null,
        "created_at": "2024-03-15 15:00:00",
        "updated_at": "2024-03-15 15:00:01"
    }
}
```

**Reponse erreur :**

```
HTTP 404 Not Found
```

```json
{
    "error": true,
    "message": "Payout not found"
}
```

**Valeurs possibles de `status` :**

| Statut | Description |
|--------|-------------|
| `pending` | Payout cree, pas encore envoye |
| `processing` | Envoye au provider, en cours |
| `succeeded` | Argent recu par le destinataire |
| `failed` | Echec (numero invalide, fonds insuffisants, etc.) |

---

## 7. Endpoints authentifies — Utilitaires

### GET /v1/providers — Lister les providers

Liste les providers de paiement actifs (ceux dont les cles API sont configurees).

**Requete :**

```
GET /v1/providers
Authorization: Bearer gd_live_xxx
```

**Reponse :**

```
HTTP 200 OK
```

```json
{
    "error": false,
    "providers": ["wave", "orange_money", "stripe"]
}
```

Utilisez cet endpoint pour afficher dynamiquement les options de paiement disponibles dans votre interface.

---

### GET /v1/balance/:provider — Solde provider

Consulte le solde du compte marchand chez un provider.

**Requete :**

```
GET /v1/balance/wave
Authorization: Bearer gd_live_xxx
```

**Parametres URL :**

| Parametre | Type | Valeurs possibles |
|-----------|------|-------------------|
| `provider` | string | `wave`, `orange_money`, `stripe` |

**Reponse :**

```
HTTP 200 OK
```

```json
{
    "error": false,
    "balance": {
        "amount": 1250000,
        "currency": "XOF"
    }
}
```

**Reponse erreur :**

```
HTTP 400 — Provider non configure
```

```json
{
    "error": true,
    "message": "Provider 'wave' not configured"
}
```

---

## 8. Webhooks sortants

Quand le statut d'une transaction ou d'un payout change, Gaynde envoie un POST a l'URL `webhook_url` du marchand.

### Format de la requete

```
POST https://votre-site.com/webhooks/gaynde
Content-Type: application/json
Gaynde-Signature: t=1710510612,v1=5a4f3e2d1c0b9a8f7e6d5c4b3a2f1e0d...
Gaynde-Event: payment.succeeded
User-Agent: GayndeGateway/1.0
```

```json
{
    "event": "payment.succeeded",
    "transaction": {
        "id": "tx_a1b2c3d4e5f6a1b2c3d4e5f6",
        "merchant_id": "mch_dc4068eb984925d5",
        "provider": "wave",
        "external_id": "cop_xxxxxxxxxxxxx",
        "amount": 5000,
        "currency": "XOF",
        "description": "Commande #1234",
        "customer_phone": "221771234567",
        "customer_email": "client@example.com",
        "metadata": {
            "order_id": "1234",
            "user_id": "42"
        },
        "status": "succeeded",
        "checkout_url": "https://pay.wave.com/c/cop_xxxxxxxxxxxxx",
        "callback_data": "{...}",
        "error_message": null,
        "created_at": "2024-03-15 14:30:00",
        "updated_at": "2024-03-15 14:31:12"
    },
    "timestamp": 1710510612
}
```

### Events

| Event | Declencheur |
|-------|------------|
| `payment.succeeded` | Paiement confirme par le provider |
| `payment.failed` | Paiement echoue |
| `payment.cancelled` | Paiement annule ou expire |
| `payment.updated` | Changement de statut intermediaire |
| `payout.succeeded` | Payout envoye avec succes |
| `payout.failed` | Payout echoue |

### Verification de signature

Le header `Gaynde-Signature` contient : `t=<timestamp>,v1=<hmac>`

**Algorithme de verification :**

```
1. Extraire t (timestamp) et v1 (signature) du header
2. Verifier que |now - t| < 300 secondes (protection replay)
3. Calculer : expected = HMAC-SHA256(key=webhook_secret, data="{t}.{body}")
4. Comparer expected === v1 (comparaison constante)
```

**Exemple PHP :**

```php
$event = GayndeClient::verifyWebhook(
    file_get_contents('php://input'),     // body brut
    $_SERVER['HTTP_GAYNDE_SIGNATURE'],    // header signature
    'gd_whsec_xxx'                        // votre webhook secret
);
```

**Exemple Node.js :**

```javascript
const event = GayndeClient.verifyWebhook(
    req.body.toString(),
    req.headers['gaynde-signature'],
    process.env.GAYNDE_WEBHOOK_SECRET
);
```

### Retries

| Tentative | Delai |
|-----------|-------|
| 1 | Immediate |
| 2 | +0.5s |
| 3 | +1.0s |

Gaynde attend une reponse **HTTP 2xx** pour considerer le webhook comme delivre. Toute autre reponse declenche un retry.

Chaque tentative est loggee dans la table `webhook_logs`.

### Reponse attendue

Votre endpoint doit retourner un **HTTP 200** avec n'importe quel body :

```json
{ "ok": true }
```

### Bonnes pratiques

1. **Verifiez toujours la signature** avant de traiter le webhook
2. **Retournez 200 rapidement** — faites le traitement lourd en arriere-plan
3. **Gerez l'idempotence** — le meme webhook peut arriver plusieurs fois (retries)
4. **Ne vous fiez pas au `success_url`** — le client peut fermer son navigateur. Seul le webhook fait foi.

---

## 9. Objets de reference

### Transaction

```json
{
    "id": "tx_a1b2c3d4e5f6a1b2c3d4e5f6",
    "merchant_id": "mch_dc4068eb984925d5",
    "provider": "wave",
    "external_id": "cop_xxxxxxxxxxxxx",
    "amount": 5000,
    "currency": "XOF",
    "description": "Commande #1234",
    "customer_phone": "221771234567",
    "customer_email": "client@example.com",
    "metadata": { "order_id": "1234" },
    "status": "succeeded",
    "checkout_url": "https://pay.wave.com/c/cop_xxx",
    "callback_data": "{...}",
    "error_message": null,
    "created_at": "2024-03-15 14:30:00",
    "updated_at": "2024-03-15 14:31:12"
}
```

| Champ | Type | Description |
|-------|------|-------------|
| `id` | string | Identifiant unique Gaynde (`tx_...`) |
| `merchant_id` | string | ID du marchand proprietaire |
| `provider` | string | `wave`, `orange_money` ou `stripe` |
| `external_id` | string\|null | ID de la transaction chez le provider |
| `amount` | integer | Montant en unite de base de la devise |
| `currency` | string | Code ISO 4217 (`XOF`) |
| `description` | string\|null | Description du paiement |
| `customer_phone` | string\|null | Telephone du client |
| `customer_email` | string\|null | Email du client |
| `metadata` | object\|null | Donnees custom du marchand |
| `status` | string | `pending`, `processing`, `succeeded`, `failed`, `cancelled` |
| `checkout_url` | string\|null | URL de redirection pour le paiement |
| `callback_data` | string\|null | Reponse brute du provider (JSON stringifie) |
| `error_message` | string\|null | Message d'erreur en cas d'echec |
| `created_at` | string | Date de creation |
| `updated_at` | string | Date de derniere mise a jour |

### Payout

```json
{
    "id": "po_f1e2d3c4b5a6f1e2d3c4b5a6",
    "merchant_id": "mch_dc4068eb984925d5",
    "provider": "wave",
    "external_id": "pyt_xxxxxxxxxxxxx",
    "recipient_phone": "221771234567",
    "amount": 10000,
    "currency": "XOF",
    "status": "succeeded",
    "callback_data": null,
    "error_message": null,
    "created_at": "2024-03-15 15:00:00",
    "updated_at": "2024-03-15 15:00:01"
}
```

| Champ | Type | Description |
|-------|------|-------------|
| `id` | string | Identifiant unique Gaynde (`po_...`) |
| `merchant_id` | string | ID du marchand |
| `provider` | string | `wave` ou `orange_money` |
| `external_id` | string\|null | ID chez le provider |
| `recipient_phone` | string | Numero du destinataire |
| `amount` | integer | Montant envoye |
| `currency` | string | Code devise |
| `status` | string | `pending`, `processing`, `succeeded`, `failed` |
| `callback_data` | string\|null | Reponse brute du provider |
| `error_message` | string\|null | Message d'erreur |
| `created_at` | string | Date de creation |
| `updated_at` | string | Date de mise a jour |

### Webhook Event

```json
{
    "event": "payment.succeeded",
    "transaction": { ... },
    "timestamp": 1710510612
}
```

| Champ | Type | Description |
|-------|------|-------------|
| `event` | string | Type d'event (voir liste section 8) |
| `transaction` | object | Objet Transaction ou Payout complet |
| `timestamp` | integer | Timestamp UNIX de l'envoi |

---

## 10. Flux de paiement par provider

### Wave

```
Votre serveur                    Gaynde                         Wave
     |                              |                              |
     |-- POST /v1/checkout -------->|                              |
     |   {provider:"wave",          |-- POST checkout/sessions --->|
     |    amount:5000}              |                              |
     |                              |<--- checkout_url ------------|
     |<-- 201 {checkout_url} -------|                              |
     |                              |                              |
     |-- redirect client ---------->|----------redirect----------->|
     |                              |                              |
     |                              |    [client paie sur Wave]    |
     |                              |                              |
     |                              |<-- POST /webhooks/wave ------|
     |                              |    (signature HMAC)          |
     |                              |                              |
     |<-- POST votre webhook_url ---|                              |
     |    {event:"payment.succeeded"|                              |
     |     transaction:{...}}       |                              |
     |                              |                              |
     |-- 200 OK ------------------->|                              |
```

### Orange Money

```
Votre serveur                    Gaynde                      Orange Money
     |                              |                              |
     |-- POST /v1/checkout -------->|                              |
     |   {provider:"orange_money",  |-- POST payments ----------->|
     |    customer_phone:"77...",   |                              |
     |    amount:5000}              |<--- pay_token ---------------|
     |                              |                              |
     |<-- 201 {status:processing} --|      [SMS OTP au client]     |
     |                              |                              |
     |   [client vous donne l'OTP]  |                              |
     |                              |                              |
     |-- POST /v1/transactions/     |                              |
     |   tx_xxx/confirm ----------->|-- POST payments/{token} ---->|
     |   {otp:"123456"}             |   {otp:"123456"}             |
     |                              |                              |
     |                              |<--- status: SUCCESSFULL -----|
     |<-- 200 {status:succeeded} ---|                              |
     |                              |                              |
     |<-- POST votre webhook_url ---|                              |
     |    {event:"payment.succeeded"}                              |
```

### Stripe

```
Votre serveur                    Gaynde                         Stripe
     |                              |                              |
     |-- POST /v1/checkout -------->|                              |
     |   {provider:"stripe",        |-- POST checkout/sessions --->|
     |    amount:5000}              |                              |
     |                              |<--- checkout URL ------------|
     |<-- 201 {checkout_url} -------|                              |
     |                              |                              |
     |-- redirect client ---------->|----------redirect----------->|
     |                              |                              |
     |                              |  [client paie par carte]     |
     |                              |                              |
     |                              |<-- POST /webhooks/stripe ----|
     |                              |    (Stripe-Signature)        |
     |                              |                              |
     |<-- POST votre webhook_url ---|                              |
     |    {event:"payment.succeeded"}                              |
```

---

## 11. Exemples cURL complets

### Creer un paiement Wave

```bash
curl -X POST https://pay.votre-domaine.com/v1/checkout \
  -H "Authorization: Bearer gd_live_xxx" \
  -H "Content-Type: application/json" \
  -d '{
    "provider": "wave",
    "amount": 5000,
    "currency": "XOF",
    "description": "Commande #42",
    "customer_phone": "221771234567",
    "success_url": "https://monsite.com/merci",
    "cancel_url": "https://monsite.com/panier",
    "metadata": {"order_id": "42"}
  }'
```

### Creer un paiement Orange Money

```bash
curl -X POST https://pay.votre-domaine.com/v1/checkout \
  -H "Authorization: Bearer gd_live_xxx" \
  -H "Content-Type: application/json" \
  -d '{
    "provider": "orange_money",
    "amount": 3000,
    "customer_phone": "221771234567",
    "description": "Abonnement mensuel"
  }'
```

### Confirmer un OTP Orange Money

```bash
curl -X POST https://pay.votre-domaine.com/v1/transactions/tx_abc123/confirm \
  -H "Authorization: Bearer gd_live_xxx" \
  -H "Content-Type: application/json" \
  -d '{"otp": "123456"}'
```

### Creer un paiement Stripe

```bash
curl -X POST https://pay.votre-domaine.com/v1/checkout \
  -H "Authorization: Bearer gd_live_xxx" \
  -H "Content-Type: application/json" \
  -d '{
    "provider": "stripe",
    "amount": 15000,
    "description": "Pack Premium",
    "customer_email": "client@example.com",
    "success_url": "https://monsite.com/merci",
    "cancel_url": "https://monsite.com/pricing"
  }'
```

### Consulter une transaction

```bash
curl https://pay.votre-domaine.com/v1/transactions/tx_abc123 \
  -H "Authorization: Bearer gd_live_xxx"
```

### Envoyer un payout Wave

```bash
curl -X POST https://pay.votre-domaine.com/v1/payouts \
  -H "Authorization: Bearer gd_live_xxx" \
  -H "Content-Type: application/json" \
  -d '{
    "provider": "wave",
    "amount": 25000,
    "recipient_phone": "221771234567"
  }'
```

### Envoyer un payout Orange Money

```bash
curl -X POST https://pay.votre-domaine.com/v1/payouts \
  -H "Authorization: Bearer gd_live_xxx" \
  -H "Content-Type: application/json" \
  -d '{
    "provider": "orange_money",
    "amount": 10000,
    "recipient_phone": "221771234567"
  }'
```

### Consulter un payout

```bash
curl https://pay.votre-domaine.com/v1/payouts/po_def456 \
  -H "Authorization: Bearer gd_live_xxx"
```

### Lister les providers actifs

```bash
curl https://pay.votre-domaine.com/v1/providers \
  -H "Authorization: Bearer gd_live_xxx"
```

### Consulter le solde Wave

```bash
curl https://pay.votre-domaine.com/v1/balance/wave \
  -H "Authorization: Bearer gd_live_xxx"
```

### Verifier le statut du serveur

```bash
curl https://pay.votre-domaine.com/
```

---

## Changelog

### v1.0.0

- Providers : Wave, Orange Money, Stripe
- Checkout sessions avec redirect
- Flux OTP pour Orange Money
- Payouts Wave et Orange Money
- Webhooks sortants signes HMAC-SHA256 avec retry
- SDK PHP single-file + SDK Node.js inline
- Plugins : WooCommerce, PrestaShop, Drupal Commerce
- Auth Bearer token par marchand
- SQLite ou MySQL
