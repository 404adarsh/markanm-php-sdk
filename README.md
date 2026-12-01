# MisChat PHP SDK

PHP SDK for MisChat bots. Requires PHP 8.1+, JSON, and outbound HTTPS. It uses PHP stream wrappers, so cURL is not required.

Other official bot SDKs: [Python / pip (`MisChat`)](https://pypi.org/project/markanm/) Â· [Node.js / npm (`@markanm/bot`)](https://www.npmjs.com/package/@markanm/bot). The same bot API and bot token work across all three languages.

## Install

```bash
composer require markanm/bot
```

Run the package's dependency-free smoke checks from the SDK directory with `php tests/run.php`. They validate event mapping, webhook signature/tamper/timestamp handling, and empty credential rejection. API/AI network behavior still requires a configured test endpoint and is not exercised by this local script.

Set `MARKANM_BOT_TOKEN` in the server environment. Never commit bot or AI credentials.

## Run locally from your computer

Polling bots run as a normal PHP command-line process. You do **not** need to open a port, configure a public URL, or run Apache/Nginx for local polling. The PHP process makes outbound HTTPS requests to MisChat, so your computer only needs an internet connection, PHP 8.1+, Composer, JSON support, and working TLS certificates.

Create a folder for your bot, install the package, and create `bot.php`:

```powershell
mkdir my-markanm-bot
cd my-markanm-bot
composer require markanm/bot
$env:MARKANM_BOT_TOKEN = 'mkbot_your_token'
php .\bot.php
```

On macOS or Linux, set the token for that terminal and run the same script:

```bash
mkdir my-markanm-bot && cd my-markanm-bot
composer require markanm/bot
export MARKANM_BOT_TOKEN='mkbot_your_token'
php bot.php
```

The polling example below is a complete `bot.php`; keep the terminal open while the bot should respond, and stop it with Ctrl+C. Add the token to your hosting provider's secret/environment settings for a deployed bot. Do not put real tokens in source code or commit `.env` files.

For webhook delivery, PHP must instead handle a public HTTPS callback. A localhost URL is not reachable by MisChat; use polling locally, or deploy the webhook endpoint to a host that can receive HTTPS requests. Shared hosting that does not allow long-running CLI processes should use the webhook approach if it supports PHP web requests.

Polling and webhooks are different delivery modes: `runPolling()` is a long-running CLI process that makes outbound requests to MisChat; `webhook.php` is an HTTPS endpoint that MisChat calls. Do not configure a `webhook.php` URL to make Composer polling work. If the developer portal's webhook test returns HTTP `0`, MisChat could not receive an HTTP response from that URL; make sure it is publicly reachable over HTTPS (not `localhost`) and check DNS, TLS, firewall, and PHP/server logs.

Profile image URLs on incoming SDK events are absolute. A stored `/backend/uploads/avatar.jpg` path is provided as `https://chat.markanm.com/backend/uploads/avatar.jpg`. Older queued events are normalized by the SDK as well; self-hosted API configurations use the origin in the configured base URL.

## Polling example

```php
<?php
require __DIR__ . '/vendor/autoload.php';

use MarkanM\Bot\Bot;

$bot = new Bot(getenv('MARKANM_BOT_TOKEN'));
$bot->command('hello', function ($ctx) use ($bot): void {
    $ctx->reply('Hello, ' . ($ctx->user['display_name'] ?? 'there') . '!');
});
$bot->on('command.received', function ($event): void {
    error_log($event->id . ' ' . $event->type);
});
$bot->runPolling(2000);
```

Polling is intended for development and simple deployments. The backend marks a fetched batch delivered before handlers finish; use webhooks in production and make side effects idempotent. When a webhook URL is configured for an External-mode bot, incoming events are POSTed to that URL and the polling endpoint does not return those events, preventing duplicate processing.

## API

```php
$bot = new Bot($token, $webhookSecret = null, $baseUrl = 'https://chat.markanm.com/api/bot/v1', $timeout = 10);
$profile = $bot->getMe();
$sent = $bot->sendMessage('123', 'Hello');
$bot->pollOnce();
$bot->handleWebhook($exactRawBody, $signatureHeader);
```

The supported API routes are `GET /me`, `POST /rooms/{roomId}/messages`, and `POST /polling`. A card sent with `sendMessage` is rendered in MisChat as a structured chat interface. Cards support a title, description, up to 8 buttons (HTTPS links or text replies), and up to 10 form fields (`text`, `email`, `number`, `textarea`, or `select`). Submitted choices and form answers appear as ordinary user messages, so the bot receives them through its normal message event.

```php
$bot->sendMessage($roomId, '', [
    'title' => 'Book a demo',
    'description' => 'Tell us how to contact you.',
    'fields' => [
        ['name' => 'email', 'label' => 'Email address', 'type' => 'email', 'required' => true],
        ['name' => 'team_size', 'label' => 'Team size', 'type' => 'select', 'options' => ['1-5', '6-20', '21+']]
    ],
    'buttons' => [
        ['label' => 'Visit our site', 'url' => 'https://example.com']
    ]
]);
```

Field names must be unique lowercase identifiers; select options are strings. Text replies are posted to the current conversation and delivered back to the bot as a `message.received` event.

Register listeners with `on(string $type, callable $handler)` and commands with `command(string $name, callable $handler)`. `CommandContext` exposes `command`, `text`, `args`, `user`, `room`, `roomId`, `message` and `reply(string $text)`. An `Event` exposes `id`, `type`, `timestamp`, `payload` and `rawData`.

Webhook verification validates `X-MarkanM-Signature: t=UNIX_SECONDS,v1=HEX_HMAC_SHA256`, signed as `timestamp + "." + exact raw body`. Use the unmodified body from `file_get_contents('php://input')`; JSON re-encoding changes the signature. The default timestamp tolerance is five minutes.

## AI helper

`MarkanM\Bot\AI` calls an OpenAI-compatible chat completions endpoint using your own key:

```php
use MarkanM\Bot\AI;
$ai = new AI(getenv('OPENAI_API_KEY'), 'gpt-4o-mini');
$answer = $ai->chat('Suggest a greeting');
$ai->reset();
```

History is in memory and provider usage is billed separately. Keep the API key server-side.

## Errors and troubleshooting

`MarkanMException` is the base SDK exception. `APIException` includes `statusCode`, `errorCode`, and `requestId`; 401, 403, 404, and 429 responses use `AuthException`, `PermissionException`, `NotFoundException`, and `RateLimitException`. Rate limit errors include `retryAfter`. Network failures are thrown as `MarkanMException`. Keep TLS verification enabled; check PHP stream access (`allow_url_fopen`), CA certificates, system clock, DNS, outbound HTTPS, token, and base URL. Set the full `/api/bot/v1` URL for self-hosted instances.

## Publish to Packagist

Review `name` and repository metadata in `composer.json`, commit and push this package directory as its own repository (or configure a Composer VCS repository), then submit the repository to Packagist. Validate locally with:

```bash
composer validate --strict
composer dump-autoload
```

Tag releases with semantic versions (for example `1.0.0`) and ensure the VCS repository tag points to the package source. Packagist versions are derived from VCS tags.

## License

MIT.
