<?php
require_once __DIR__ . '/routeros_api.class.php';

/**
 * Unified MikroTik RouterOS Client
 * Supports:
 *  - 'api'        : RouterOS Native Binary API (TCP 8728/8729, ROS v6 & v7)
 *  - 'rest_http'  : RouterOS v7.1+ REST API over HTTP (default port 80)
 *  - 'rest_https' : RouterOS v7.1+ REST API over HTTPS (default port 443)
 */
class MikrotikClient
{
    private string $apiType;
    private string $host;
    private int $port;
    private string $username;
    private string $password;
    private bool $verifySsl;
    private int $timeout;

    private ?RouterosAPI $nativeApi = null;
    private bool $connected = false;
    private string $lastError = '';
    private array $cachedResource = [];

    public function __construct(array $cfg)
    {
        $type = strtolower(trim((string)($cfg['api_type'] ?? 'api')));
        if (!in_array($type, ['api', 'rest_http', 'rest_https'], true)) {
            $type = 'api';
        }
        $this->apiType = $type;

        // Clean host if user pasted scheme or trailing slash
        $rawHost = trim((string)($cfg['host'] ?? ''));
        $rawHost = preg_replace('#^https?://#i', '', $rawHost);
        $rawHost = rtrim($rawHost, '/');
        $this->host = $rawHost;

        $defaultPort = $type === 'rest_https' ? 443 : ($type === 'rest_http' ? 80 : 8728);
        $p = intval($cfg['port'] ?? 0);
        $this->port = $p > 0 ? $p : $defaultPort;

        $this->username = (string)($cfg['username'] ?? '');
        $this->password = (string)($cfg['password'] ?? '');
        $this->verifySsl = !empty($cfg['verify_ssl']);
        $this->timeout = max(2, intval($cfg['timeout'] ?? 4));
    }

    public static function fromRow(array $router, int $timeout = 4): self
    {
        $router['timeout'] = $timeout;
        return new self($router);
    }

    public function getApiType(): string
    {
        return $this->apiType;
    }

    public function isRest(): bool
    {
        return $this->apiType === 'rest_http' || $this->apiType === 'rest_https';
    }

    public function getLastError(): string
    {
        return $this->lastError;
    }

    public function getCachedResource(): array
    {
        return $this->cachedResource;
    }

    /**
     * Build RouterOS v7 REST endpoint URL: http(s)://host:port/rest/<path>
     */
    private function restUrl(string $path): string
    {
        $scheme = $this->apiType === 'rest_https' ? 'https' : 'http';
        $path = ltrim($path, '/');
        $hostPart = $this->host;
        // Wrap IPv6 address if needed
        if (strpos($hostPart, ':') !== false && $hostPart[0] !== '[' && substr_count($hostPart, ':') > 1) {
            $hostPart = '[' . $hostPart . ']';
        }
        $portSuffix = (($scheme === 'http' && $this->port === 80) || ($scheme === 'https' && $this->port === 443))
            ? ''
            : ':' . $this->port;
        return "{$scheme}://{$hostPart}{$portSuffix}/rest/{$path}";
    }

    /**
     * Execute HTTP request against RouterOS v7 REST API
     *
     * @return array|false Decoded JSON array on 2xx, false on error
     */
    public function restRequest(string $method, string $path, ?array $payload = null)
    {
        if (!function_exists('curl_init')) {
            $this->lastError = 'Ekstensi PHP cURL tidak tersedia di server.';
            return false;
        }
        if ($this->host === '') {
            $this->lastError = 'Host router kosong.';
            return false;
        }

        $url = $this->restUrl($path);
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, $this->timeout);
        curl_setopt($ch, CURLOPT_TIMEOUT, $this->timeout + 2);
        curl_setopt($ch, CURLOPT_HTTPAUTH, CURLAUTH_BASIC);
        curl_setopt($ch, CURLOPT_USERPWD, $this->username . ':' . $this->password);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, strtoupper($method));

        if ($this->apiType === 'rest_https') {
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, $this->verifySsl);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, $this->verifySsl ? 2 : 0);
        }

        $headers = ['Accept: application/json'];
        if ($payload !== null) {
            $json = json_encode($payload);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $json);
            $headers[] = 'Content-Type: application/json';
        }
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

        $raw = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);

        if ($raw === false || $httpCode === 0) {
            $this->lastError = 'Tidak dapat terhubung ke REST API (' . ($curlErr ?: 'timeout/unreachable') . ').';
            return false;
        }

        $decoded = json_decode($raw, true);

        if ($httpCode === 401) {
            $this->lastError = 'Autentikasi ditolak (401): username atau password router salah.';
            return false;
        }
        if ($httpCode === 404) {
            $detail = is_array($decoded) ? ($decoded['detail'] ?? $decoded['message'] ?? '') : '';
            $this->lastError = 'Endpoint REST tidak ditemukan (404). Pastikan RouterOS v7.1+ dan service www/www-ssl aktif.' . ($detail ? " ($detail)" : '');
            return false;
        }
        if ($httpCode < 200 || $httpCode >= 300) {
            $detail = is_array($decoded) ? ($decoded['detail'] ?? $decoded['message'] ?? $raw) : $raw;
            $this->lastError = "Error RouterOS HTTP {$httpCode}: " . trim((string)$detail);
            return false;
        }

        $this->lastError = '';
        return is_array($decoded) ? $decoded : [];
    }

    public function connect(): bool
    {
        $this->lastError = '';
        if ($this->isRest()) {
            $res = $this->restRequest('GET', 'system/resource');
            if ($res === false) {
                $this->connected = false;
                return false;
            }
            $this->cachedResource = isset($res[0]) && is_array($res[0]) ? $res[0] : $res;
            $this->connected = true;
            return true;
        }

        $api = new RouterosAPI();
        $api->debug = false;
        $api->port = $this->port;
        $api->timeout = $this->timeout;
        $api->attempts = 1;
        $api->delay = 0;

        if ($api->connect($this->host, $this->username, $this->password)) {
            $this->nativeApi = $api;
            $this->connected = true;
            return true;
        }

        $this->lastError = 'Gagal terhubung ke Native API port ' . $this->port . ' (cek IP, port, service api, atau firewall).';
        $this->connected = false;
        return false;
    }

    public function disconnect(): void
    {
        if ($this->nativeApi) {
            $this->nativeApi->disconnect();
            $this->nativeApi = null;
        }
        $this->connected = false;
    }

    public function getResources(): array
    {
        if ($this->isRest()) {
            if (!empty($this->cachedResource)) return $this->cachedResource;
            $res = $this->restRequest('GET', 'system/resource');
            if (!is_array($res)) return [];
            return isset($res[0]) && is_array($res[0]) ? $res[0] : $res;
        }
        if (!$this->nativeApi) return [];
        $res = $this->nativeApi->comm('/system/resource/print');
        return is_array($res) && isset($res[0]) ? $res[0] : [];
    }

    public function getInterfaces(): array
    {
        if ($this->isRest()) {
            $res = $this->restRequest('GET', 'interface');
            return is_array($res) ? $res : [];
        }
        if (!$this->nativeApi) return [];
        $res = $this->nativeApi->comm('/interface/print');
        return is_array($res) ? $res : [];
    }

    public function getPppSecrets(): array
    {
        if ($this->isRest()) {
            $res = $this->restRequest('GET', 'ppp/secret');
            return is_array($res) ? $res : [];
        }
        if (!$this->nativeApi) return [];
        $res = $this->nativeApi->comm('/ppp/secret/print');
        return is_array($res) ? $res : [];
    }

    public function getPppActive(): array
    {
        if ($this->isRest()) {
            $res = $this->restRequest('GET', 'ppp/active');
            return is_array($res) ? $res : [];
        }
        if (!$this->nativeApi) return [];
        $res = $this->nativeApi->comm('/ppp/active/print');
        return is_array($res) ? $res : [];
    }

    public function getPppProfiles(): array
    {
        if ($this->isRest()) {
            $res = $this->restRequest('GET', 'ppp/profile');
            return is_array($res) ? $res : [];
        }
        if (!$this->nativeApi) return [];
        $res = $this->nativeApi->comm('/ppp/profile/print');
        return is_array($res) ? $res : [];
    }

    public function monitorTraffic(string $interface): array
    {
        if ($this->isRest()) {
            $res = $this->restRequest('POST', 'interface/monitor-traffic', [
                'interface' => $interface,
                'once' => ''
            ]);
            if ($res === false) {
                return ['rx' => 0, 'tx' => 0, 'error' => $this->lastError ?: 'Interface not found'];
            }
            $row = (isset($res[0]) && is_array($res[0])) ? $res[0] : $res;
            if (isset($row['rx-bits-per-second']) || isset($row['tx-bits-per-second'])) {
                return [
                    'rx' => (int)($row['rx-bits-per-second'] ?? 0),
                    'tx' => (int)($row['tx-bits-per-second'] ?? 0),
                ];
            }
            return ['rx' => 0, 'tx' => 0, 'error' => 'Interface not found'];
        }

        if (!$this->nativeApi) return ['rx' => 0, 'tx' => 0, 'error' => 'Not connected'];
        $traffic = $this->nativeApi->comm('/interface/monitor-traffic', [
            'interface' => $interface,
            'once' => ''
        ]);
        if (isset($traffic[0])) {
            return [
                'rx' => isset($traffic[0]['rx-bits-per-second']) ? (int)$traffic[0]['rx-bits-per-second'] : 0,
                'tx' => isset($traffic[0]['tx-bits-per-second']) ? (int)$traffic[0]['tx-bits-per-second'] : 0,
            ];
        }
        return ['rx' => 0, 'tx' => 0, 'error' => 'Interface not found'];
    }

    /**
     * Enable or disable a PPPoE secret; kicks active session when disabling.
     */
    public function togglePppSecret(string $secretId, bool $disable, string $name = ''): bool
    {
        $val = $disable ? 'true' : 'false';
        if ($this->isRest()) {
            $res = $this->restRequest('PATCH', 'ppp/secret/' . str_replace('%2A', '*', rawurlencode($secretId)), [
                'disabled' => $val
            ]);
            if ($res === false) return false;
            if ($disable && $name !== '') {
                $this->kickPppActive($name);
            }
            return true;
        }

        if (!$this->nativeApi) {
            $this->lastError = 'Not connected';
            return false;
        }
        $this->nativeApi->comm('/ppp/secret/set', [
            '.id' => $secretId,
            'disabled' => $disable ? 'yes' : 'no',
        ]);
        if ($disable && $name !== '') {
            $this->kickPppActive($name);
        }
        return true;
    }

    /**
     * Kick any active PPPoE session matching the given secret name.
     */
    public function kickPppActive(string $name): int
    {
        $kicked = 0;
        $active = $this->getPppActive();
        foreach ($active as $row) {
            if (($row['name'] ?? '') !== $name) continue;
            $aid = $row['.id'] ?? '';
            if ($aid === '') continue;
            if ($this->isRest()) {
                $res = $this->restRequest('DELETE', 'ppp/active/' . str_replace('%2A', '*', rawurlencode($aid)));
                if ($res !== false) $kicked++;
            } elseif ($this->nativeApi) {
                $this->nativeApi->comm('/ppp/active/remove', ['.id' => $aid]);
                $kicked++;
            }
        }
        return $kicked;
    }

    /**
     * Create a new PPPoE secret on the router.
     */
    public function createPppSecret(string $name, string $password, string $profile = 'default', string $service = 'pppoe', string $comment = ''): bool
    {
        $payload = [
            'name' => $name,
            'password' => $password,
            'service' => $service ?: 'pppoe',
            'profile' => $profile ?: 'default',
        ];
        if ($comment !== '') $payload['comment'] = $comment;

        if ($this->isRest()) {
            $res = $this->restRequest('PUT', 'ppp/secret', $payload);
            return $res !== false;
        }

        if (!$this->nativeApi) {
            $this->lastError = 'Not connected';
            return false;
        }
        $res = $this->nativeApi->comm('/ppp/secret/add', $payload);
        if (isset($res['!trap'])) {
            $this->lastError = $res['!trap'][0]['message'] ?? 'Gagal menambah PPPoE secret.';
            return false;
        }
        return true;
    }
}
