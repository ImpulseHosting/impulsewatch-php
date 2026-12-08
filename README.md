# impulsewatch/impulsewatch-php

Official zero-dependency PHP 8.1+ SDK for **ImpulseWatch** — uptime monitoring, cron heartbeat wrappers, maintenance windows, and constant-time `X-Impulse-Signature` webhook verification.

Docs: https://docs.impulsewatch.io/developers/sdks

## Install

```bash
composer require impulsewatch/impulsewatch-php
```

## Quick Start

```php
use ImpulseWatch\Sdk\Client;

$watch = new Client(); // reads IMPULSEWATCH_API_KEY

$watch->wrapCron(getenv('INVOICE_HB_TOKEN'), function () {
    processScheduledInvoices();
});

$valid = Client::verifyWebhookSignature(
    file_get_contents('php://input'),
    $_SERVER['HTTP_X_IMPULSE_SIGNATURE'] ?? '',
    getenv('IMPULSEWATCH_WEBHOOK_SECRET')
);
```

## License

MIT — Practical Objects, LLC dba Impulse Hosting.
