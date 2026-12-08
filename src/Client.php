<?php

declare(strict_types=1);

namespace ImpulseWatch\Sdk;

use InvalidArgumentException;
use RuntimeException;

/**
 * Zero-dependency PHP 8.1+ SDK for ImpulseWatch.
 */
final class Client
{
    public const DEFAULT_API_BASE_URL = 'https://api.impulsewatch.io';
    public const DEFAULT_HEARTBEAT_BASE_URL = 'https://hb.impulsewatch.io';

    private string $apiKey;
    private string $baseUrl;
    private string $heartbeatBaseUrl;
    private int $timeoutSec;

    /** @var callable|null */
    private $transport;

    /**
     * @param callable|null $transport Optional callable(string $method, string $url, array<string,string> $headers, ?string $body, int $timeoutSec): array{status:int,body:string}
     */
    public function __construct(
        ?string $apiKey = null,
        string $baseUrl = self::DEFAULT_API_BASE_URL,
        string $heartbeatBaseUrl = self::DEFAULT_HEARTBEAT_BASE_URL,
        int $timeoutSec = 15,
        ?callable $transport = null
    ) {
        $resolvedKey = $apiKey !== null ? $apiKey : (string) (getenv('IMPULSEWATCH_API_KEY') ?: '');
        $this->apiKey = trim($resolvedKey);
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->heartbeatBaseUrl = rtrim($heartbeatBaseUrl, '/');
        $this->timeoutSec = max(1, min(60, $timeoutSec));
        $this->transport = $transport;
    }

    /**
     * Compute an ImpulseWatch webhook signature ("sha256=<hex>").
     */
    public static function signWebhookPayload(string $secret, string $rawPayload): string
    {
        if ($secret === '') {
            throw new InvalidArgumentException('Webhook signing secret is required.');
        }
        return 'sha256=' . hash_hmac('sha256', $rawPayload, $secret);
    }

    /**
     * Verify an incoming X-Impulse-Signature header in constant time.
     */
    public static function verifyWebhookSignature(
        string $rawPayload,
        string $signatureHeader,
        string $secret
    ): bool {
        if ($secret === '' || trim($signatureHeader) === '') {
            return false;
        }
        $expected = self::signWebhookPayload($secret, $rawPayload);
        return hash_equals($expected, trim($signatureHeader));
    }

    /**
     * @return array<string,mixed>
     */
    public function pingHeartbeat(
        string $token,
        string $status = 'ok',
        ?int $durationMs = null,
        string $message = ''
    ): array {
        $safeToken = self::safeSegment($token, 'heartbeat token');
        $params = [];
        if ($status !== '' && $status !== 'ok') {
            $params['status'] = $status;
        }
        if ($durationMs !== null) {
            $params['duration_ms'] = (string) max(0, $durationMs);
        }
        if ($message !== '') {
            $params['msg'] = substr($message, 0, 200);
        }
        $qs = $params !== [] ? '?' . http_build_query($params) : '';
        $url = $this->heartbeatBaseUrl . '/ping/' . $safeToken . $qs;
        $resp = $this->send('POST', $url, ['User-Agent' => 'impulsewatch-php-sdk/1.0.0'], '');
        if ($resp['status'] < 200 || $resp['status'] >= 300) {
            throw new RuntimeException('Heartbeat ping failed with HTTP ' . $resp['status'], $resp['status']);
        }
        return ['ok' => true, 'status' => $resp['status']];
    }

    /**
     * Wrap any scheduled job / Laravel Artisan command / cron script.
     *
     * @template T
     * @param callable():T $fn
     * @return T
     */
    public function wrapCron(string $token, callable $fn, bool $reportFailure = false): mixed
    {
        $started = microtime(true);
        try {
            $result = $fn();
            $elapsedMs = (int) round((microtime(true) - $started) * 1000);
            $this->pingHeartbeat($token, 'ok', $elapsedMs);
            return $result;
        } catch (\Throwable $e) {
            if ($reportFailure) {
                try {
                    $elapsedMs = (int) round((microtime(true) - $started) * 1000);
                    $this->pingHeartbeat($token, 'fail', $elapsedMs, $e->getMessage());
                } catch (\Throwable) {
                    // Never mask original exception
                }
            }
            throw $e;
        }
    }

    /**
     * @param array<string,mixed>|null $body
     * @return array<string,mixed>
     */
    public function request(string $method, string $path, ?array $body = null): array
    {
        if ($this->apiKey === '') {
            throw new RuntimeException('ImpulseWatch API key is required.');
        }
        $headers = [
            'Authorization' => 'Bearer ' . $this->apiKey,
            'Accept'        => 'application/json',
            'User-Agent'    => 'impulsewatch-php-sdk/1.0.0',
        ];
        $encoded = null;
        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
            $encoded = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        }
        $resp = $this->send(strtoupper($method), $this->baseUrl . $path, $headers, $encoded);
        $decoded = $resp['body'] !== '' ? json_decode($resp['body'], true) : [];
        if ($resp['status'] < 200 || $resp['status'] >= 300) {
            $msg = is_array($decoded) && isset($decoded['error'])
                ? (string) $decoded['error']
                : 'ImpulseWatch API HTTP ' . $resp['status'];
            throw new RuntimeException($msg, $resp['status']);
        }
        return is_array($decoded) ? $decoded : [];
    }

    /** @return array<string,mixed> */
    public function getDashboardOverview(string $range = '7d'): array
    {
        return $this->request('GET', '/v1/dashboard/overview?range=' . rawurlencode($range));
    }

    /** @return array<string,mixed> */
    public function listMonitors(): array
    {
        return $this->request('GET', '/v1/monitors');
    }

    /** @return array<string,mixed> */
    public function pauseMonitor(string $monitorId): array
    {
        return $this->request('POST', '/v1/monitors/' . self::safeSegment($monitorId, 'monitorId') . '/pause', []);
    }

    /** @return array<string,mixed> */
    public function resumeMonitor(string $monitorId): array
    {
        return $this->request('POST', '/v1/monitors/' . self::safeSegment($monitorId, 'monitorId') . '/resume', []);
    }

    /** @return array<string,mixed> */
    public function listIncidents(int $limit = 25): array
    {
        return $this->request('GET', '/v1/incidents?limit=' . max(1, min(200, $limit)));
    }

    /** @return array<string,mixed> */
    public function acknowledgeIncident(string $incidentId, string $note = ''): array
    {
        return $this->request(
            'POST',
            '/v1/incidents/' . self::safeSegment($incidentId, 'incidentId') . '/acknowledge',
            $note !== '' ? ['note' => $note] : []
        );
    }

    /** @return array<string,mixed> */
    public function listStatusPages(): array
    {
        return $this->request('GET', '/v1/status-pages');
    }

    /**
     * @param string[] $monitorIds
     * @return array<string,mixed>
     */
    public function createMaintenanceWindow(
        string $title,
        string $startsAt,
        string $endsAt,
        array $monitorIds = [],
        string $message = ''
    ): array {
        return $this->request('POST', '/v1/maintenance-windows', [
            'title'       => $title,
            'starts_at'   => $startsAt,
            'ends_at'     => $endsAt,
            'monitor_ids' => $monitorIds,
            'message'     => $message,
        ]);
    }

    private static function safeSegment(string $value, string $label): string
    {
        $clean = trim($value);
        if ($clean === '' || preg_match('/^[a-zA-Z0-9._-]{1,128}$/', $clean) !== 1 || str_contains($clean, '..')) {
            throw new InvalidArgumentException('Invalid ' . $label);
        }
        return rawurlencode($clean);
    }

    /**
     * @param array<string,string> $headers
     * @return array{status:int,body:string}
     */
    private function send(string $method, string $url, array $headers, ?string $body): array
    {
        if ($this->transport !== null) {
            return ($this->transport)($method, $url, $headers, $body, $this->timeoutSec);
        }
        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('Failed to initialize cURL.');
        }
        $headerList = [];
        foreach ($headers as $k => $v) {
            $headerList[] = $k . ': ' . $v;
        }
        $opts = [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => $headerList,
            CURLOPT_TIMEOUT        => $this->timeoutSec,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ];
        if ($body !== null) {
            $opts[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($ch, $opts);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($raw === false) {
            throw new RuntimeException('ImpulseWatch HTTP error: ' . $err);
        }
        return ['status' => $status, 'body' => (string) $raw];
    }
}
