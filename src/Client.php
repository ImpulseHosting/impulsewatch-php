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
        $cleanStatus = strtolower(trim($status));
        $suffix = '';
        if ($cleanStatus === 'fail' || $cleanStatus === 'start' || $cleanStatus === 'log') {
            $suffix = '/' . $cleanStatus;
        } elseif (ctype_digit($cleanStatus)) {
            $code = (int) $cleanStatus;
            if ($code >= 1 && $code <= 255) {
                $suffix = '/' . $code;
            }
        }
        $params = [];
        if ($durationMs !== null) {
            $params['duration_ms'] = (string) max(0, $durationMs);
        }
        $qs = $params !== [] ? '?' . http_build_query($params) : '';
        $url = $this->heartbeatBaseUrl . '/ping/' . $safeToken . $suffix . $qs;
        $headers = ['User-Agent' => 'impulsewatch-php-sdk/1.3.0'];
        $body = '';
        if ($message !== '') {
            $headers['Content-Type'] = 'text/plain; charset=utf-8';
            $body = substr($message, 0, 200);
        }
        $resp = $this->send('POST', $url, $headers, $body);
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
            'User-Agent'    => 'impulsewatch-php-sdk/1.3.0',
        ];
        $encoded = null;
        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
            $encoded = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        }
        $resp = $this->send(strtoupper($method), $this->baseUrl . $path, $headers, $encoded);
        $decoded = $resp['body'] !== '' ? json_decode($resp['body'], true) : [];
        if ($resp['status'] < 200 || $resp['status'] >= 300) {
            $msg = 'ImpulseWatch API HTTP ' . $resp['status'];
            if (is_array($decoded)) {
                if (isset($decoded['error']) && (string) $decoded['error'] !== '') {
                    $msg = (string) $decoded['error'];
                } elseif (isset($decoded['message']) && (string) $decoded['message'] !== '') {
                    $msg = (string) $decoded['message'];
                }
            }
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
    public function listLocations(): array
    {
        return $this->request('GET', '/v1/locations');
    }

    /** @return array<string,mixed> */
    public function listMonitors(): array
    {
        return $this->request('GET', '/v1/monitors');
    }

    /** @return array<string,mixed> */
    public function getMonitor(string $monitorId): array
    {
        return $this->request('GET', '/v1/monitors/' . self::safeSegment($monitorId, 'monitorId'));
    }

    /**
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public function createMonitor(array $payload): array
    {
        return $this->request('POST', '/v1/monitors', $payload);
    }

    /**
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public function updateMonitor(string $monitorId, array $payload): array
    {
        return $this->request('PATCH', '/v1/monitors/' . self::safeSegment($monitorId, 'monitorId'), $payload);
    }

    /** @return array<string,mixed> */
    public function deleteMonitor(string $monitorId): array
    {
        return $this->request('DELETE', '/v1/monitors/' . self::safeSegment($monitorId, 'monitorId'));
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
    public function testMonitor(string $monitorId): array
    {
        return $this->request('POST', '/v1/monitors/' . self::safeSegment($monitorId, 'monitorId') . '/test', []);
    }

    /** @return array<string,mixed> */
    public function getMonitorMetrics(string $monitorId, string $range = '24h'): array
    {
        return $this->request('GET', '/v1/monitors/' . self::safeSegment($monitorId, 'monitorId') . '/metrics?range=' . rawurlencode($range));
    }

    /** @return array<string,mixed> */
    public function getMonitorSLA(string $monitorId): array
    {
        return $this->request('GET', '/v1/monitors/' . self::safeSegment($monitorId, 'monitorId') . '/sla');
    }

    /** @return array<string,mixed> */
    public function listIncidents(int $limit = 25): array
    {
        return $this->request('GET', '/v1/incidents?limit=' . max(1, min(200, $limit)));
    }

    /** @return array<string,mixed> */
    public function diagnoseIncident(string $incidentId): array
    {
        return $this->request('GET', '/v1/incidents/' . self::safeSegment($incidentId, 'incidentId') . '/diagnose');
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
    public function listAlertChannels(): array
    {
        return $this->request('GET', '/v1/alert-channels');
    }

    /** @return array<string,mixed> */
    public function listEscalationPolicies(): array
    {
        return $this->request('GET', '/v1/escalation-policies');
    }

    /** @return array<string,mixed> */
    public function listStatusPages(): array
    {
        return $this->request('GET', '/v1/status-pages');
    }

    /** @return array<string,mixed> */
    public function listMaintenanceWindows(): array
    {
        return $this->request('GET', '/v1/maintenance-windows');
    }

    /** @return array<string,mixed> */
    public function deleteMaintenanceWindow(string $windowId): array
    {
        return $this->request('DELETE', '/v1/maintenance-windows/' . self::safeSegment($windowId, 'windowId'));
    }

    /** @return array<string,mixed> */
    public function listAuditLogs(int $limit = 50, string $category = '', string $q = ''): array
    {
        $params = ['limit' => max(1, min(200, $limit))];
        if ($category !== '') {
            $params['category'] = $category;
        }
        if ($q !== '') {
            $params['q'] = $q;
        }
        return $this->request('GET', '/v1/audit-log?' . http_build_query($params));
    }

    /** @return array<string,mixed> */
    public function listScheduledReports(): array
    {
        return $this->request('GET', '/v1/scheduled-reports');
    }

    /**
     * @param string[] $monitorIds
     * @return array<string,mixed>
     */
    public function createMaintenanceWindow(
        string $name = '',
        string $startsAt = '',
        string $endsAt = '',
        array $monitorIds = [],
        string $message = '',
        ?string $title = null
    ): array {
        $resolvedName = trim($name !== '' ? $name : (string) ($title ?? ''));
        $payload = [
            'name'        => $resolvedName,
            'starts_at'   => $startsAt,
            'ends_at'     => $endsAt,
            'monitor_ids' => array_values($monitorIds),
        ];
        if ($message !== '') {
            $payload['message'] = $message;
        }
        return $this->request('POST', '/v1/maintenance-windows', $payload);
    }

    /** @return array<string,mixed> */
    public function getIntelligenceStatus(): array
    {
        return $this->request('GET', '/v1/intelligence/status');
    }

    /** @return array<string,mixed> */
    public function listAnomalies(string $status = 'open', string $kind = '', int $limit = 50): array
    {
        $q = ['status' => $status !== '' ? $status : 'open', 'limit' => max(1, min(200, $limit))];
        if ($kind !== '') {
            $q['kind'] = $kind;
        }
        return $this->request('GET', '/v1/anomalies?' . http_build_query($q));
    }

    /** @return array<string,mixed> */
    public function listBriefs(
        int $limit = 25,
        string $incidentId = '',
        string $anomalyId = '',
        string $deployId = ''
    ): array {
        $q = ['limit' => max(1, min(100, $limit))];
        if ($incidentId !== '') {
            $q['incident_id'] = $incidentId;
        }
        if ($anomalyId !== '') {
            $q['anomaly_id'] = $anomalyId;
        }
        if ($deployId !== '') {
            $q['deploy_id'] = $deployId;
        }
        return $this->request('GET', '/v1/intelligence/briefs?' . http_build_query($q));
    }

    /**
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public function analyze(array $payload = []): array
    {
        return $this->request('POST', '/v1/intelligence/analyze', array_merge(['trigger_source' => 'sdk_php'], $payload));
    }

    /**
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public function recordDeploy(array $payload): array
    {
        return $this->request('POST', '/v1/deploys', $payload);
    }

    /**
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public function auditSetup(array $payload): array
    {
        return $this->request('POST', '/v1/intelligence/audit-setup', array_merge(['trigger_source' => 'sdk_php'], $payload));
    }

    /**
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public function askPulse(array $payload): array
    {
        return $this->request('POST', '/v1/intelligence/copilot', $payload);
    }

    /**
     * @return array<string,mixed>
     */
    public function listAgents(): array
    {
        return $this->request('GET', '/v1/agents');
    }

    /**
     * @return array<string,mixed>
     */
    public function listDatabases(): array
    {
        return $this->request('GET', '/v1/databases');
    }

    /**
     * @return array<string,mixed>
     */
    public function getDatabase(string $databaseId, string $range = '24h'): array
    {
        $cleanRange = in_array($range, ['6h', '24h', '7d', '30d'], true) ? $range : '24h';
        return $this->request('GET', '/v1/databases/' . self::safeSegment($databaseId, 'databaseId') . '?range=' . rawurlencode($cleanRange));
    }

    /**
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public function testDatabaseConnection(array $payload): array
    {
        return $this->request('POST', '/v1/databases/test', $payload);
    }

    /**
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public function createDatabase(array $payload): array
    {
        return $this->request('POST', '/v1/databases', $payload);
    }

    /**
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public function updateDatabase(string $databaseId, array $payload): array
    {
        return $this->request('PATCH', '/v1/databases/' . self::safeSegment($databaseId, 'databaseId'), $payload);
    }

    /**
     * @return array<string,mixed>
     */
    public function deleteDatabase(string $databaseId): array
    {
        return $this->request('DELETE', '/v1/databases/' . self::safeSegment($databaseId, 'databaseId'));
    }

    /**
     * @return array<string,mixed>
     */
    public function pollDatabase(string $databaseId): array
    {
        return $this->request('POST', '/v1/databases/' . self::safeSegment($databaseId, 'databaseId') . '/poll', []);
    }

    /**
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public function runDatabaseCommand(string $databaseId, array $payload): array
    {
        return $this->request('POST', '/v1/databases/' . self::safeSegment($databaseId, 'databaseId') . '/psql', $payload);
    }

    /** @return array<string,mixed> */
    public function listVendorCatalog(): array
    {
        return $this->request('GET', '/v1/vendor-radar/catalog');
    }

    /** @return array<string,mixed> */
    public function listVendorMonitors(): array
    {
        return $this->request('GET', '/v1/vendor-radar/monitors');
    }

    /**
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public function createVendorMonitor(array $payload): array
    {
        return $this->request('POST', '/v1/vendor-radar/monitors', $payload);
    }

    /** @return array<string,mixed> */
    public function deleteVendorMonitor(string $vendorMonitorId): array
    {
        return $this->request('DELETE', '/v1/vendor-radar/monitors/' . self::safeSegment($vendorMonitorId, 'vendorMonitorId'));
    }

    /** @return array<string,mixed> */
    public function listVendorEvents(int $limit = 25): array
    {
        return $this->request('GET', '/v1/vendor-radar/events?limit=' . max(1, min(200, $limit)));
    }

    /** @return array<string,mixed> */
    public function getVendorSuggestions(): array
    {
        return $this->request('GET', '/v1/vendor-radar/suggestions');
    }

    /** @return array<string,mixed> */
    public function listVendorEarlyWarnings(): array
    {
        return $this->request('GET', '/v1/vendor-radar/early-warnings');
    }

    /** @return array<string,mixed> */
    public function listSynthetics(): array
    {
        return $this->request('GET', '/v1/synthetics');
    }

    /**
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public function createSynthetic(array $payload): array
    {
        return $this->request('POST', '/v1/synthetics', $payload);
    }

    /** @return array<string,mixed> */
    public function listSyntheticRuns(int $limit = 25): array
    {
        return $this->request('GET', '/v1/synthetics/runs?limit=' . max(1, min(100, $limit)));
    }

    /** @return array<string,mixed> */
    public function triggerSyntheticRun(string $syntheticId): array
    {
        return $this->request('POST', '/v1/synthetics/' . self::safeSegment($syntheticId, 'syntheticId') . '/run', []);
    }

    /** @return array<string,mixed> */
    public function listRumSites(): array
    {
        return $this->request('GET', '/v1/rum/sites');
    }

    /** @return array<string,mixed> */
    public function getRumSummary(string $siteId, string $range = '7d'): array
    {
        return $this->request('GET', '/v1/rum/sites/' . self::safeSegment($siteId, 'siteId') . '/summary?range=' . rawurlencode($range));
    }

    /** @return array<string,mixed> */
    public function listGroups(): array
    {
        return $this->request('GET', '/v1/groups');
    }

    /**
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public function createGroup(array $payload): array
    {
        return $this->request('POST', '/v1/groups', $payload);
    }

    /** @return array<string,mixed> */
    public function deleteGroup(string $groupId): array
    {
        return $this->request('DELETE', '/v1/groups/' . self::safeSegment($groupId, 'groupId'));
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
