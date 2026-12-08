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
        $calls[] = ['method' => $method, 'url' => $url, 'auth' => $headers['Authorization'] ?? ''];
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

echo "ImpulseWatch PHP SDK tests: ALL PASSED\n";
