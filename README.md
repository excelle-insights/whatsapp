# Excelle Insights WhatsApp Cloud API

[![Latest Version](https://img.shields.io/packagist/v/excelle-insights/whatsapp.svg?style=flat-square)](https://packagist.org/packages/excelle-insights/whatsapp)
[![PHP](https://img.shields.io/badge/PHP-^8.1-777BB4?style=flat-square&logo=php)](https://php.net)
[![License](https://img.shields.io/packagist/l/excelle-insights/whatsapp.svg?style=flat-square)](LICENSE)

A PHP package for integrating with the **Meta WhatsApp Cloud API**. Handles OAuth authentication, WABA discovery, message templates, inbound/outbound messaging, webhooks, and HTTP request logging.

## Features

- **OAuth 2.0** — Meta Login for Business with long-lived token exchange and auto-refresh
- **WABA Discovery** — Auto-detect all WhatsApp Business Accounts the user can access
- **Business Profiles** — Link WABAs, fetch/update business profile data, sync phone numbers
- **Template Management** — Create, list, delete message templates; track approval via webhooks
- **Message Sending** — Text, template, and media messages
- **Webhook Processing** — Verify webhooks, receive inbound messages, handle status callbacks
- **Inbound Media** — Auto-download and store images, videos, audio, documents, stickers
- **HTTP Request Logging** — Every API call logged to `http_request_logs` table
- **PDO-based** — Uses MySQL via PDO (extensible to other databases)
- **Configurable Table Prefix** — All WhatsApp tables use the `WHATSAPP_TABLE_PREFIX` env var

## Installation

```bash
composer require excelle-insights/whatsapp
```

## Environment Setup

Create a `.env` file in your project root:

```env
# Meta / WhatsApp Cloud API
WHATSAPP_GRAPH_API=https://graph.facebook.com
WHATSAPP_API_VERSION=v22.0
WHATSAPP_APP_ID=your_app_id
WHATSAPP_APP_SECRET=your_app_secret
WHATSAPP_REDIRECT_URI=https://your-app.com/auth-callback.php
WHATSAPP_CONFIG_ID=your_embedded_signup_config_id
WHATSAPP_TABLE_PREFIX=whatsapp
WHATSAPP_WEBHOOK_VERIFY_TOKEN=your_verify_token
WHATSAPP_MEDIA_PATH=uploads/whatsapp
WHATSAPP_ENCRYPTION_KEY=a_long_random_string

# Database
DB_DSN=mysql:host=127.0.0.1;dbname=myapp
DB_USER=root
DB_PASSWORD=
```

## Quick Start

```php
<?php
require 'vendor/autoload.php';

use ExcelleInsights\WhatsApp\Facade\WhatsAppManager;

$whatsapp = new WhatsAppManager();
```

### 1. OAuth Authentication

Generate the Meta authorization URL:

```php
echo $whatsapp->getAuthUrl();
// Redirect the user to this URL for Meta Login
```

Handle the callback (your `WHATSAPP_REDIRECT_URI` endpoint):

```php
use ExcelleInsights\WhatsApp\Controller\OAuthController;

$oauth = new OAuthController($whatsapp);
echo $oauth->handleCallback();
// On success, all discovered WABAs are auto-linked
```

Or use a direct System User token (skip OAuth):

```php
$whatsapp->setDirectToken('EAAT...');
```

### 2. Send a Text Message

```php
$result = $whatsapp->sendText(1, '254712345678', 'Hello from WhatsApp API!');
echo $result->wam_id;
```

### 3. Send a Template Message

```php
$result = $whatsapp->sendTemplate(1, '254712345678', 'welcome_msg', [
    'language' => 'en_US',
    'components' => [
        ['type' => 'body', 'parameters' => [['type' => 'text', 'text' => 'John']]],
    ],
]);
```

### 4. List Templates

```php
// Local (synced)
$local = $whatsapp->getAllTemplates(1);

// From Meta API
$remote = $whatsapp->getTemplatesFromMeta(1);
```

### 5. Webhook Setup

```php
use ExcelleInsights\WhatsApp\Controller\WebhookController;

$webhook = new WebhookController($whatsapp);

// GET request — verification
$challenge = $webhook->verify();

// POST request — incoming messages / status updates
$response = $webhook->process();
```

Incoming media messages (image, video, audio, document, sticker) are automatically downloaded to `WHATSAPP_MEDIA_PATH` (default `uploads/whatsapp`) and stored on the message record with `media_type`, `media_url`, `media_mime_type`, `media_file_size`, `caption` and `wa_media_id`.

### 6. Download Media Manually

```php
$result = $whatsapp->downloadMedia(1, '4567890123456789', 'image', 'caption');
// ['media_url' => '2026/08/17/a1b2c3d4.jpg', 'media_mime_type' => 'image/jpeg', 'media_file_size' => 12345, 'wa_media_id' => '4567890123456789']
```

Files are stored at `{WHATSAPP_MEDIA_PATH}/{YYYY}/{MM}/{DD}/{sha1}.{ext}`. Serve them through an authenticated proxy (see `examples/media-proxy.php`); block direct web access to the storage folder.

## Embedded Signup and multiple numbers

An install can connect any number of WhatsApp Business Accounts (WABAs) and
phone numbers, and send and receive on all of them at once. There is no
"active number": each conversation belongs to the business number the
customer messaged (`business_phone_number_id`) and replies go out from that
number, using that WABA's own token.

### Completing Embedded Signup

Pass the `code` from the signup popup, plus the ids the `WA_EMBEDDED_SIGNUP`
session message reported:

```php
$result = $whatsapp->completeEmbeddedSignup([
    'code'            => $code,
    'waba_id'         => $wabaId,          // optional: read from the token if missing
    'phone_number_id' => $phoneNumberId,   // optional: onboards every new number if missing
    'business_id'     => $businessId,      // optional
    'event'           => $event,           // FINISH, FINISH_ONLY_WABA or FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING
]);
// $result->status: success | partial | failed; $result->phone_numbers; $result->errors
```

This exchanges the code for the customer's business token (stored per WABA,
never logged), subscribes the app to the WABA and confirms it, records every
number on the WABA, then:

- **New Cloud API numbers** are registered with a generated 6-digit PIN,
  stored encrypted with `WHATSAPP_ENCRYPTION_KEY`. If the number already has a
  two-step PIN, it is left as `pin_required`; call
  `$whatsapp->registerPhoneNumber($phoneNumberId, $customersPin)`.
- **WhatsApp Business app numbers (coexistence)** are not registered; the
  contact and chat-history syncs are started instead (Meta only allows this
  within 24 hours of onboarding). Retry with `requestCoexistenceSync()`.

The first connected number becomes the default sender for brand-new
conversations; change it with `setDefaultSender()`.

To disconnect one number, call `$whatsapp->disconnectPhoneNumber($phoneNumberId)`.
Cloud API numbers are deregistered on Meta; WhatsApp Business app numbers are
not (the business finishes offboarding in the app). When it was the WABA's last
connected number, the app is unsubscribed from the WABA and its token deleted.
The number is marked `disconnected` even when a Meta call fails (returned in
`errors`); conversations and messages are kept. Reconnect through Embedded
Signup.

Behind meta-router, use `EmbeddedSignupController::handleRouterCallback()` to
verify and run the router's signed, server-to-server signup callback.

### Sending from the right number

```php
$whatsapp->sendText($conversationId, $to, 'Hi');             // conversation's own number
$whatsapp->sendText($conversationId, $to, 'Hi', $fromPnId);  // a specific number
$client = $whatsapp->messageClientFor($phoneNumberId);       // raw client with that number's token
$token  = $whatsapp->accessTokenForPhoneNumber($phoneNumberId);
```

Hosts with their own webhook loop should scope conversation lookups with
`conversations()->findBySender($phone, $userId, $businessPhoneNumberId)` and
call `claimBusinessNumber()` on threads created before multi-number support.
`refreshPhoneNumbers()` imports numbers connected before this release.

### Coexistence webhooks

`processWebhook()` handles these automatically; hosts with their own loop call
`processCoexistenceWebhook($field, $value, $wabaId)`:

| Field | What happens |
|---|---|
| `smb_message_echoes` | Messages sent from the phone app are stored as outbound messages; their photos, videos, voice notes and documents are downloaded to `WHATSAPP_MEDIA_PATH` (a failed download keeps `wa_media_id` and reports `media_error`) |
| `history` | Past chats are imported without changing unread counts or sessions; media is not downloaded, `wa_media_id` is kept |
| `smb_app_state_sync` | Phone-app contacts are upserted and returned for the host to match |
| `account_update` | `PARTNER_REMOVED` and similar mark the WABA's numbers disconnected |

## Database Migrations

Run the provided Phinx migrations to create the required tables:

```bash
# Using the package migrate script
php vendor/excelle-insights/whatsapp/migrate.php

# Or manually with Phinx
vendor/bin/phinx migrate -c vendor/excelle-insights/whatsapp/phinx.php
```

Tables created (all prefixed by `WHATSAPP_TABLE_PREFIX`):

| Table | Purpose |
|-------|---------|
| `{prefix}_business_profiles` | Linked Meta Business/WABA accounts |
| `{prefix}_access_tokens` | OAuth tokens: install-wide `default` plus one business token per WABA |
| `{prefix}_phone_numbers` | Every connected business number: WABA, registration, coexistence sync state, encrypted PIN, default sender |
| `{prefix}_templates` | Message templates |
| `{prefix}_template_components` | Template body/header/footer/buttons |
| `{prefix}_messages` | Inbound and outbound messages |
| `{prefix}_message_media` | Media attachments |
| `{prefix}_webhook_logs` | Raw webhook audit logs |
| `http_request_logs` | API request/response logs (non-prefixed) |

### Username-only senders

Some contacts hide their phone number (WhatsApp username privacy). Meta then
omits `contacts[].wa_id` / `messages[].from` and sends only a stable
`user_id` (e.g. `KE.1385783877946016`) plus `contacts[].profile.username`.

`ConversationRepository::findBySender($phone, $userId)` resolves a thread by
phone first, then by `contact_user_id`, so these messages are stored instead
of dropped:

- `whatsapp_conversations` gains `contact_user_id`, `wa_username` and
  `is_username_only` (phone becomes nullable).
- `whatsapp_contacts` gains `user_id` and `wa_username`.
- `whatsapp_queue` gains `contact_user_id`.

Username-only threads are inbound-only: they have no deliverable `to` number,
so outbound sends, auto-replies and templates are skipped until the contact
shares a phone number, at which point `linkSender()` merges the thread by
`user_id` and clears `is_username_only`.

## Advanced Usage

### Custom HTTP Client

Inject a custom HTTP client for testing or custom logging:

```php
use ExcelleInsights\WhatsApp\Facade\WhatsAppManager;

$httpClient = new MyCustomHttpClient();
$whatsapp = new WhatsAppManager($httpClient);
```

### Custom PDO Connection

Pass an existing PDO instance:

```php
$pdo = new PDO('mysql:host=...;dbname=...', 'user', 'pass');
$whatsapp = new WhatsAppManager(null, $pdo);
```

## HTTP Request Logging

All API calls are automatically logged to the `http_request_logs` table with:
- HTTP method, URL, request/response headers and bodies
- Response status code and duration
- Sensitive headers (Authorization, X-API-Key) are redacted

## Testing

```bash
vendor/bin/phpunit
```

## License

MIT — see [LICENSE](LICENSE).
