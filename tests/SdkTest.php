<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/Client.php';

use ImpulseWatch\Sdk\Client;

function assertTrue(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
}

// 1. Webhook HMAC signature verification
$payload = '{"event":"incident.opened"}';
$sig = Client::signWebhookPayload('whsec_php_test', $payload);
assertTrue(str_starts_with($sig, 'sha256='), 'signature starts with sha256=');
assertTrue(Client::verifyWebhookSignature($payload, $sig, 'whsec_php_test'), 'valid signature verifies');
assertTrue(!Client::verifyWebhookSignature($payload, $sig, 'wrong_secret'), 'wrong secret rejected');

// 2. Cron wrapper pings only on clean completion
$calls = [];
$client = new Client(
    apiKey: 'iw_php_test',
    transport: static function (string $method, string $url, array $headers, ?string $body) use (&$calls): array {
        $calls[] = [
            'method' => $method,
            'url' => $url,
            'auth' => $headers['Authorization'] ?? '',
            'contentType' => $headers['Content-Type'] ?? '',
            'body' => $body ?? '',
        ];
        if (str_contains($url, '/v1/err-msg')) {
            return ['status' => 422, 'body' => '{"message":"validation failed"}'];
        }
        return ['status' => 200, 'body' => '{"ok":true,"monitors":[]}'];
    }
);

$val = $client->wrapCron('hb_php_123', static fn (): string => 'synced');
assertTrue($val === 'synced', 'wrapCron returns callback value');
assertTrue(count($calls) === 1 && str_contains($calls[0]['url'], 'hb.impulsewatch.io/ping/hb_php_123'), 'wrapCron pings heartbeat');

$threw = false;
try {
    $client->wrapCron('hb_php_123', static function (): void {
        throw new RuntimeException('job failed');
    });
} catch (RuntimeException) {
    $threw = true;
}
assertTrue($threw && count($calls) === 1, 'failed cron does not send false-positive OK ping');

// 3. Authenticated API call
$res = $client->listMonitors();
assertTrue(isset($res['monitors']), 'listMonitors parses JSON');
assertTrue($calls[1]['auth'] === 'Bearer iw_php_test', 'Bearer auth header sent');

// 4. AI Intelligence endpoints
$client->getIntelligenceStatus();
$client->listAnomalies('open', 'latency_spike', 10);
$client->listBriefs(5, 'inc_1', 'an_2', 'dep_3');
$client->analyze(['incident_id' => 'inc_1']);
$client->recordDeploy(['service' => 'api', 'commit_sha' => 'abc1234']);
$client->auditSetup(['files' => [['filename' => 'nginx.conf', 'content' => 'server {}']]]);
assertTrue(str_ends_with($calls[2]['url'], '/v1/intelligence/status'), 'getIntelligenceStatus path');
assertTrue(str_contains($calls[3]['url'], '/v1/anomalies?') && str_contains($calls[3]['url'], 'kind=latency_spike'), 'listAnomalies path');
assertTrue(
    str_contains($calls[4]['url'], '/v1/intelligence/briefs?') &&
    str_contains($calls[4]['url'], 'incident_id=inc_1') &&
    str_contains($calls[4]['url'], 'anomaly_id=an_2') &&
    str_contains($calls[4]['url'], 'deploy_id=dep_3'),
    'listBriefs path and filters'
);
assertTrue($calls[5]['method'] === 'POST' && str_ends_with($calls[5]['url'], '/v1/intelligence/analyze'), 'analyze path');
assertTrue($calls[6]['method'] === 'POST' && str_ends_with($calls[6]['url'], '/v1/deploys'), 'recordDeploy path');
assertTrue($calls[7]['method'] === 'POST' && str_ends_with($calls[7]['url'], '/v1/intelligence/audit-setup'), 'auditSetup path');

// 5. Heartbeat /fail & /start path suffixes, plain-text body, maintenance window name, error message parsing
$client->pingHeartbeat('hb_php_123', 'fail', 120, 'redis timeout');
$client->pingHeartbeat('hb_php_123', 'start');
$client->createMaintenanceWindow('DB Upgrade', '2026-12-20T06:00:00Z', '2026-12-20T06:30:00Z');
$client->createMaintenanceWindow(title: 'Legacy Title', startsAt: '2026-12-20T07:00:00Z', endsAt: '2026-12-20T07:15:00Z');
assertTrue(
    str_contains($calls[8]['url'], '/ping/hb_php_123/fail?duration_ms=120') &&
    !str_contains($calls[8]['url'], 'status=') &&
    !str_contains($calls[8]['url'], 'msg=') &&
    $calls[8]['contentType'] === 'text/plain; charset=utf-8' &&
    $calls[8]['body'] === 'redis timeout',
    'pingHeartbeat fail uses /fail suffix and plain-text body'
);
assertTrue(str_ends_with($calls[9]['url'], '/ping/hb_php_123/start'), 'pingHeartbeat start uses /start suffix');
$mw1 = json_decode($calls[10]['body'], true);
assertTrue(($mw1['name'] ?? '') === 'DB Upgrade' && !array_key_exists('title', $mw1), 'createMaintenanceWindow sends name');
$mw2 = json_decode($calls[11]['body'], true);
assertTrue(($mw2['name'] ?? '') === 'Legacy Title', 'createMaintenanceWindow accepts legacy title');

$parsedMsg = '';
try {
    $client->request('GET', '/v1/err-msg');
} catch (RuntimeException $e) {
    $parsedMsg = $e->getMessage();
}
assertTrue($parsedMsg === 'validation failed', 'request parses message error field');

echo "ImpulseWatch PHP SDK tests: ALL PASSED\n";
