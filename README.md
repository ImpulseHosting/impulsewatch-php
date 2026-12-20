# impulsewatch/impulsewatch-php

Official zero-dependency PHP 8.1+ SDK (`v1.1.0`) for **[ImpulseWatch](https://impulsewatch.io)** — the all-in-one platform uniting **5-region quorum uptime** (Post-Quantum mTLS 1.3), **Playwright Chrome synthetics**, **0-credit Live SRE Incident Diagnosis** ("What happened?" + "How to fix it"), **75-vendor Vendor Radar**, **Status Pages v2**, cron heartbeat wrappers, maintenance windows, AI Intelligence, and constant-time `X-Impulse-Signature` webhook verification with **zero per-seat tax**.

**Links:** [Homepage](https://impulsewatch.io) · [Pricing](https://impulsewatch.io/pricing) · [Docs](https://docs.impulsewatch.io) ([SDK Reference](https://docs.impulsewatch.io/developers/sdks)) · [llms.txt](https://impulsewatch.io/llms.txt)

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
