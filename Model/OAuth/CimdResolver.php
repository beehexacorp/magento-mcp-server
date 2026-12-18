<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\OAuth;

// phpcs:disable Magento2.Functions.DiscouragedFunction -- raw curl: pinning the resolved address (CURLOPT_RESOLVE) is not exposed by Magento's HTTP client

use Beehexa\McpServer\Model\Config\Source\OAuthApps;
use Magento\Framework\App\CacheInterface;

/**
 * Client ID Metadata Documents: the client_id IS an https URL of a JSON document describing the
 * client. The store fetches it, which is a server-side request to an attacker-chosen URL, so:
 * https only, port 443, no redirects, public IP addresses only (resolved first and pinned for the
 * fetch), 5 s, 16 KB, and the document must name itself as client_id. Results are cached 24 h.
 */
class CimdResolver
{
    public const MAX_BYTES = 16384;
    public const TIMEOUT = 5;
    public const CACHE_TTL = 86400;
    /** A refused document is remembered this long, so a bad client id cannot make the store re-fetch it on every request. */
    public const NEGATIVE_TTL = 300;
    private const CACHE_PREFIX = 'BEEHEXA_MCP_CIMD_';

    /** @var \Closure(string): list<string> host → IP addresses */
    private \Closure $resolve;
    /** @var \Closure(string, list<string>): array{0: int, 1: string} url, pinned IPs → [status, body] */
    private \Closure $fetch;

    public function __construct(
        private readonly CacheInterface $cache,
        private readonly AppMatcher $appMatcher,
        ?\Closure $resolve = null,
        ?\Closure $fetch = null
    ) {
        $this->resolve = $resolve ?? [self::class, 'resolveHost'](...);
        $this->fetch = $fetch ?? [self::class, 'fetchJson'](...);
    }

    /**
     * Looks like a CIMD client id (as opposed to a random DCR id).
     */
    public static function looksLikeUrl(string $clientId): bool
    {
        return str_starts_with($clientId, 'https://');
    }

    /**
     * @throws CimdException when the id or the document is unacceptable
     */
    public function resolve(string $clientId): Client
    {
        $key = self::CACHE_PREFIX . sha1($clientId);
        $cached = $this->cache->load($key);
        if (is_string($cached) && $cached !== '') {
            $row = json_decode($cached, true);
            if (is_array($row) && isset($row['error'])) {
                throw new CimdException((string)$row['error']);
            }
            if (is_array($row)) {
                return Client::fromRow($row);
            }
        }

        try {
            $client = $this->fetchClient($clientId);
        } catch (CimdException $e) {
            $this->cache->save(json_encode(['error' => $e->getMessage()], JSON_THROW_ON_ERROR), $key, [], self::NEGATIVE_TTL);
            throw $e;
        }
        $this->cache->save(json_encode([
            'client_id' => $client->clientId, 'kind' => $client->kind, 'app' => $client->app,
            'client_name' => $client->name, 'redirect_uris' => json_encode($client->redirectUris),
            'created_at' => $client->createdAt, 'last_used_at' => null,
        ], JSON_THROW_ON_ERROR), $key, [], self::CACHE_TTL);

        return $client;
    }

    private function fetchClient(string $clientId): Client
    {
        $parts = parse_url($clientId);
        if (strlen($clientId) > ClientRepository::MAX_CLIENT_ID_LENGTH || !is_array($parts)
            || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['fragment']) || (isset($parts['port']) && (int)$parts['port'] !== 443)
            || ($parts['path'] ?? '/') === '/' || $parts['path'] === '') {
            throw new CimdException('client_id must be an https URL with a path, on port 443, without credentials or fragment.');
        }
        $host = strtolower((string)$parts['host']);
        if ($host === 'localhost' || str_ends_with($host, '.local') || str_ends_with($host, '.internal') || filter_var($host, FILTER_VALIDATE_IP)) {
            throw new CimdException('client_id must use a public host name.');
        }

        $ips = array_values(array_unique(($this->resolve)($host)));
        if ($ips === []) {
            throw new CimdException('client_id host does not resolve.');
        }
        foreach ($ips as $ip) {
            if (!self::isPublicIp($ip)) {
                throw new CimdException('client_id host resolves to a private or reserved address.');
            }
        }

        [$status, $body] = ($this->fetch)($clientId, $ips);
        if ($status !== 200) {
            throw new CimdException(sprintf('client metadata document returned HTTP %d.', $status));
        }
        if (strlen($body) > self::MAX_BYTES) {
            throw new CimdException('client metadata document is too large.');
        }
        $doc = json_decode($body, true);
        if (!is_array($doc)) {
            throw new CimdException('client metadata document is not JSON.');
        }
        if (($doc['client_id'] ?? null) !== $clientId) {
            throw new CimdException('client metadata document must contain its own URL as client_id.');
        }
        $uris = ClientRegistration::redirectUris($doc['redirect_uris'] ?? null);
        $methods = $doc['token_endpoint_auth_methods_supported'] ?? [$doc['token_endpoint_auth_method'] ?? 'none'];
        if (!is_array($methods) || !in_array('none', $methods, true)) {
            throw new CimdException('only public clients (token_endpoint_auth_method "none") are supported.');
        }

        $app = $this->appMatcher->appFor($uris, $clientId);
        if ($clientId === AppMatcher::CLAUDE_CODE_CIMD) {
            $app = OAuthApps::CLAUDE_CODE;
        }

        return new Client(
            $clientId,
            Client::KIND_CIMD,
            $app,
            ClientRegistration::clientName($doc['client_name'] ?? null, $host),
            $uris,
            gmdate('Y-m-d H:i:s')
        );
    }

    public static function isPublicIp(string $ip): bool
    {
        // FILTER_FLAG_GLOBAL_RANGE needs PHP 8.2 (the module's floor, like mcp/sdk); CGNAT is not covered by it in all versions.
        // phpcs:ignore PHPCompatibility.Constants.NewConstants
        $flags = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE | FILTER_FLAG_GLOBAL_RANGE;

        return filter_var($ip, FILTER_VALIDATE_IP, $flags) !== false
            && !self::inCidr($ip, '100.64.0.0/10');
    }

    private static function inCidr(string $ip, string $cidr): bool
    {
        [$net, $bits] = explode('/', $cidr);
        $ipBin = inet_pton($ip);
        $netBin = inet_pton($net);
        if ($ipBin === false || $netBin === false || strlen($ipBin) !== strlen($netBin)) {
            return false;
        }
        $bytes = intdiv((int)$bits, 8);
        $rest = (int)$bits % 8;
        if (substr($ipBin, 0, $bytes) !== substr($netBin, 0, $bytes)) {
            return false;
        }

        return $rest === 0 || ((ord($ipBin[$bytes]) ^ ord($netBin[$bytes])) & (0xFF << (8 - $rest)) & 0xFF) === 0;
    }

    /**
     * @return list<string>
     */
    private static function resolveHost(string $host): array
    {
        $ips = [];
        foreach ((array)(gethostbynamel($host) ?: []) as $ip) {
            $ips[] = $ip;
        }
        foreach (self::aaaaRecords($host) as $record) {
            if (isset($record['ipv6'])) {
                $ips[] = $record['ipv6'];
            }
        }

        return $ips;
    }

    /**
     * dns_get_record() raises a warning (not an exception) when the lookup fails; that is a normal outcome here.
     *
     * @return list<array<string, mixed>>
     */
    private static function aaaaRecords(string $host): array
    {
        set_error_handler(static fn (): bool => true);
        try {
            // phpcs:ignore Magento2.Functions.DiscouragedFunction -- no framework API returns AAAA records
            $records = dns_get_record($host, DNS_AAAA);
        } finally {
            restore_error_handler();
        }

        return is_array($records) ? array_values($records) : [];
    }

    /**
     * @param list<string> $ips
     * @return array{0: int, 1: string}
     */
    private static function fetchJson(string $url, array $ips): array
    {
        $host = strtolower((string)parse_url($url, PHP_URL_HOST));
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => self::TIMEOUT,
            CURLOPT_TIMEOUT => self::TIMEOUT,
            CURLOPT_MAXFILESIZE => self::MAX_BYTES,
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'User-Agent: beehexa-magento-mcp'],
            // Pin the addresses that passed the public-IP check (defeats DNS rebinding between check and fetch).
            CURLOPT_RESOLVE => [$host . ':443:' . implode(',', array_map(static fn (string $ip): string => str_contains($ip, ':') ? "[$ip]" : $ip, $ips))],
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $body = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        return [is_string($body) ? $status : 0, is_string($body) ? $body : ''];
    }
}
