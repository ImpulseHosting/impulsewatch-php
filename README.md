# impulsewatch/impulsewatch-php

Official zero-dependency PHP 8.1+ SDK for **ImpulseWatch** — uptime monitoring, cron heartbeat wrappers, maintenance windows, AI Intelligence, and constant-time `X-Impulse-Signature` webhook verification.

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
}, reportFailure: true);

$valid = Client::verifyWebhookSignature(
    file_get_contents('php://input'),
    $_SERVER['HTTP_X_IMPULSE_SIGNATURE'] ?? '',
    getenv('IMPULSEWATCH_WEBHOOK_SECRET')
);
```

## AI Intelligence Methods (6)

- `$watch->getIntelligenceStatus()` — Inspect AI allowances and AI Data Terms state
- `$watch->listAnomalies($status, $kind, $limit)` — List Stage 1 anomalies & TLS/DNS/header drifts
- `$watch->listBriefs($limit, $incidentId, $anomalyId, $deployId)` — Retrieve AI root cause briefs & setup audits
- `$watch->analyze($payload)` — Trigger AI root cause & deploy regression analysis
- `$watch->recordDeploy($payload)` — Record a release marker
- `$watch->auditSetup($payload)` — Audit runtime/infrastructure configs against live telemetry

## License

MIT — Practical Objects, LLC dba Impulse Hosting.
