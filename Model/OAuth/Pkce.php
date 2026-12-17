<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\OAuth;

/**
 * PKCE (RFC 7636), S256 only.
 */
final class Pkce
{
    public static function isValidChallenge(mixed $challenge): bool
    {
        return is_string($challenge) && preg_match('/^[A-Za-z0-9_-]{43}$/', $challenge) === 1;
    }

    public static function isValidVerifier(mixed $verifier): bool
    {
        return is_string($verifier) && preg_match('/^[A-Za-z0-9._~-]{43,128}$/', $verifier) === 1;
    }

    public static function verify(string $verifier, string $challenge): bool
    {
        if (!self::isValidVerifier($verifier)) {
            return false;
        }
        $computed = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        return hash_equals($challenge, $computed);
    }
}
