<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\OAuth;

/**
 * Dynamic client registration (RFC 7591) for public clients of allowed apps.
 */
class ClientRegistration
{
    public const MAX_REDIRECT_URIS = 10;
    public const MAX_URI_LENGTH = 512;

    public function __construct(
        private readonly ClientRepository $clients,
        private readonly AppMatcher $appMatcher
    ) {
    }

    /**
     * @param array<string, mixed> $request decoded registration request
     * @return array<string, mixed> registration response (RFC 7591 §3.2.1)
     * @throws RegistrationException
     */
    public function register(array $request): array
    {
        try {
            $uris = self::redirectUris($request['redirect_uris'] ?? null);
        } catch (CimdException $e) {
            throw new RegistrationException('invalid_redirect_uri', $e->getMessage());
        }
        $method = $request['token_endpoint_auth_method'] ?? 'none';
        if ($method !== 'none') {
            throw new RegistrationException('invalid_client_metadata', 'Only public clients are supported: token_endpoint_auth_method must be "none".');
        }
        $grants = $request['grant_types'] ?? ['authorization_code'];
        if (!is_array($grants) || $grants === [] || array_diff($grants, ['authorization_code', 'refresh_token']) !== []) {
            throw new RegistrationException('invalid_client_metadata', 'grant_types may only contain authorization_code and refresh_token.');
        }
        $responseTypes = $request['response_types'] ?? ['code'];
        if (!is_array($responseTypes) || array_diff($responseTypes, ['code']) !== []) {
            throw new RegistrationException('invalid_client_metadata', 'response_types may only contain "code".');
        }

        $app = $this->appMatcher->appFor($uris);
        if (!$this->appMatcher->isAllowed($app)) {
            throw new RegistrationException('invalid_redirect_uri', 'This store does not allow that application to connect.');
        }

        $client = new Client(
            'bhxc_' . bin2hex(random_bytes(16)),
            Client::KIND_DCR,
            $app,
            self::clientName($request['client_name'] ?? null, $app),
            $uris,
            gmdate('Y-m-d H:i:s')
        );
        $this->clients->save($client);

        return [
            'client_id' => $client->clientId,
            'client_id_issued_at' => time(),
            'client_name' => $client->name,
            'redirect_uris' => $client->redirectUris,
            'token_endpoint_auth_method' => 'none',
            'grant_types' => array_values($grants),
            'response_types' => ['code'],
        ];
    }

    /**
     * Validates a redirect_uris value: absolute https URLs, or http loopback; no fragments.
     *
     * @return list<string>
     * @throws CimdException
     */
    public static function redirectUris(mixed $value): array
    {
        if (!is_array($value) || $value === [] || count($value) > self::MAX_REDIRECT_URIS) {
            throw new CimdException('redirect_uris must be a list of 1-' . self::MAX_REDIRECT_URIS . ' URLs.');
        }
        $uris = [];
        foreach ($value as $uri) {
            if (!is_string($uri) || $uri === '' || strlen($uri) > self::MAX_URI_LENGTH) {
                throw new CimdException('redirect_uris entries must be URL strings.');
            }
            $parts = parse_url($uri);
            $scheme = is_array($parts) ? ($parts['scheme'] ?? '') : '';
            if (!is_array($parts) || empty($parts['host']) || isset($parts['fragment']) || isset($parts['user'])
                || ($scheme !== 'https' && !AppMatcher::isLoopback($uri))) {
                throw new CimdException('redirect_uris must be absolute https URLs (or http://localhost for native apps) without fragment.');
            }
            $uris[$uri] = true;
        }

        return array_keys($uris);
    }

    public static function clientName(mixed $name, string $fallback): string
    {
        $name = is_string($name) ? trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $name) ?? '') : '';

        return $name === '' ? $fallback : mb_substr($name, 0, 100);
    }
}
