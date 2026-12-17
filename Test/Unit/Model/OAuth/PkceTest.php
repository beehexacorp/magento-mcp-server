<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Test\Unit\Model\OAuth;

use Beehexa\McpServer\Model\OAuth\Pkce;
use PHPUnit\Framework\TestCase;

class PkceTest extends TestCase
{
    public function testRfc7636AppendixBVector(): void
    {
        $verifier = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
        $challenge = 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM';
        $this->assertTrue(Pkce::isValidChallenge($challenge));
        $this->assertTrue(Pkce::verify($verifier, $challenge));
        $this->assertFalse(Pkce::verify($verifier . 'x', $challenge));
        $this->assertFalse(Pkce::verify('short', $challenge));
        $this->assertFalse(Pkce::isValidChallenge($challenge . '='));
        $this->assertFalse(Pkce::isValidChallenge(null));
    }
}
