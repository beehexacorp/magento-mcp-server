<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Test\Unit\Model\OAuth;

use Beehexa\McpServer\Model\Config;
use Beehexa\McpServer\Model\OAuth\AppMatcher;
use Beehexa\McpServer\Model\OAuth\CimdException;
use Beehexa\McpServer\Model\OAuth\CimdResolver;
use Magento\Framework\App\CacheInterface;
use PHPUnit\Framework\TestCase;

class CimdResolverTest extends TestCase
{
    private const ID = 'https://claude.ai/oauth/claude-code-client-metadata';

    /** @var array<string, string> */
    private array $cache = [];
    /** @var list<string> */
    private array $fetched = [];

    private function resolver(array $ips, int $status, string $body): CimdResolver
    {
        $cache = $this->createMock(CacheInterface::class);
        $cache->method('load')->willReturnCallback(fn (string $k) => $this->cache[$k] ?? false);
        $cache->method('save')->willReturnCallback(function (string $v, string $k) {
            $this->cache[$k] = $v;
            return true;
        });
        $config = $this->createMock(Config::class);
        $config->method('getOAuthApps')->willReturn(['claude', 'chatgpt', 'claude_code']);

        return new CimdResolver(
            $cache,
            new AppMatcher($config),
            static fn (string $host): array => $ips,
            function (string $url, array $pinned) use ($status, $body): array {
                $this->fetched[] = $url . ' @ ' . implode(',', $pinned);
                return [$status, $body];
            }
        );
    }

    private function doc(array $overrides = []): string
    {
        return json_encode($overrides + [
            'client_id' => self::ID,
            'client_name' => 'Claude Code',
            'redirect_uris' => ['http://localhost/callback', 'http://127.0.0.1/callback'],
            'token_endpoint_auth_methods_supported' => ['none'],
        ]);
    }

    public function testResolvesAndCaches(): void
    {
        $resolver = $this->resolver(['104.18.0.1', '2606:4700::1'], 200, $this->doc());

        $client = $resolver->resolve(self::ID);
        $this->assertSame('claude_code', $client->app);
        $this->assertSame('cimd', $client->kind);
        $this->assertSame('Claude Code', $client->name);
        $this->assertSame(['http://localhost/callback', 'http://127.0.0.1/callback'], $client->redirectUris);
        $this->assertSame([self::ID . ' @ 104.18.0.1,2606:4700::1'], $this->fetched);

        $again = $resolver->resolve(self::ID);
        $this->assertCount(1, $this->fetched, 'second resolve served from cache');
        $this->assertSame($client->redirectUris, $again->redirectUris);
    }

    /**
     * @dataProvider refused
     */
    public function testRefuses(string $clientId, array $ips, int $status, string $body, string $message): void
    {
        $this->expectException(CimdException::class);
        $this->expectExceptionMessage($message);
        $this->resolver($ips, $status, $body)->resolve($clientId);
    }

    public static function refused(): array
    {
        $ok = ['104.18.0.1'];
        $doc = json_encode(['client_id' => self::ID, 'redirect_uris' => ['http://localhost/cb']]);

        return [
            'http' => ['http://claude.ai/x', $ok, 200, $doc, 'https URL'],
            'no path' => ['https://claude.ai', $ok, 200, $doc, 'https URL'],
            'port' => ['https://claude.ai:8443/x', $ok, 200, $doc, 'https URL'],
            'credentials' => ['https://u:p@claude.ai/x', $ok, 200, $doc, 'https URL'],
            'ip literal' => ['https://104.18.0.1/x', $ok, 200, $doc, 'public host'],
            'localhost' => ['https://localhost/x', $ok, 200, $doc, 'public host'],
            'private ip' => [self::ID, ['10.0.0.5'], 200, $doc, 'private or reserved'],
            'loopback ip' => [self::ID, ['127.0.0.1'], 200, $doc, 'private or reserved'],
            'link-local / metadata' => [self::ID, ['169.254.169.254'], 200, $doc, 'private or reserved'],
            'cgnat' => [self::ID, ['100.64.1.1'], 200, $doc, 'private or reserved'],
            'ipv6 ula' => [self::ID, ['fd00::1'], 200, $doc, 'private or reserved'],
            'one bad address among good' => [self::ID, ['104.18.0.1', '192.168.1.1'], 200, $doc, 'private or reserved'],
            'does not resolve' => [self::ID, [], 200, $doc, 'does not resolve'],
            'http error' => [self::ID, $ok, 404, '', 'HTTP 404'],
            'too large' => [self::ID, $ok, 200, str_repeat('x', 20000), 'too large'],
            'not json' => [self::ID, $ok, 200, 'nope', 'not JSON'],
            'client_id mismatch' => [self::ID, $ok, 200, json_encode(['client_id' => 'https://claude.ai/other', 'redirect_uris' => ['http://localhost/cb']]), 'own URL'],
            'confidential' => [self::ID, $ok, 200, json_encode(['client_id' => self::ID, 'redirect_uris' => ['http://localhost/cb'], 'token_endpoint_auth_method' => 'private_key_jwt']), 'public clients'],
            'bad redirect' => [self::ID, $ok, 200, json_encode(['client_id' => self::ID, 'redirect_uris' => ['ftp://x/y']]), 'redirect_uris'],
        ];
    }

    public function testRefusalIsRememberedWithoutRefetching(): void
    {
        $resolver = $this->resolver(['10.0.0.5'], 200, $this->doc());
        foreach ([1, 2] as $attempt) {
            try {
                $resolver->resolve(self::ID);
                $this->fail('accepted');
            } catch (CimdException $e) {
                $this->assertStringContainsString('private', $e->getMessage());
            }
        }
        $this->assertSame([], $this->fetched, 'private IP is refused before any fetch');
        $this->assertCount(1, array_filter(array_keys($this->cache), static fn (string $k): bool => str_starts_with($k, 'BEEHEXA_MCP_CIMD_')));
    }

    public function testPublicIpHelper(): void
    {
        foreach (['8.8.8.8', '2606:4700::1', '104.18.0.1'] as $ip) {
            $this->assertTrue(CimdResolver::isPublicIp($ip), $ip);
        }
        foreach (['10.1.1.1', '172.16.0.1', '192.168.0.1', '127.0.0.1', '0.0.0.0', '169.254.1.1', '100.64.0.1', '100.127.255.255', '::1', 'fc00::1', 'fe80::1', 'nope'] as $ip) {
            $this->assertFalse(CimdResolver::isPublicIp($ip), $ip);
        }
        $this->assertTrue(CimdResolver::isPublicIp('100.128.0.1'));
    }
}
