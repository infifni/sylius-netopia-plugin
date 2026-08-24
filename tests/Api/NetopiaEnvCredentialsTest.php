<?php

declare(strict_types=1);

namespace Tests\Infifni\SyliusNetopiaPlugin\Api;

use Infifni\SyliusNetopiaPlugin\Api\NetopiaEnvCredentials;
use PHPUnit\Framework\TestCase;

final class NetopiaEnvCredentialsTest extends TestCase
{
    public function testExposesConstructorValues(): void
    {
        $credentials = new NetopiaEnvCredentials('pos-sig', 'api-key', 'public-key', 'private-key', true);

        self::assertSame('pos-sig', $credentials->getPosSignature());
        self::assertSame('api-key', $credentials->getApiKey());
        self::assertSame('public-key', $credentials->getPublicKey());
        self::assertSame('private-key', $credentials->getPrivateKey());
        self::assertTrue($credentials->isLive());

        $sandbox = new NetopiaEnvCredentials('', '', '', '', false);
        self::assertFalse($sandbox->isLive());
    }
}
