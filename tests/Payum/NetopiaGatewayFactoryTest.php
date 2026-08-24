<?php

declare(strict_types=1);

namespace Tests\Infifni\SyliusNetopiaPlugin\Payum;

use Infifni\SyliusNetopiaPlugin\Api\NetopiaApi;
use Infifni\SyliusNetopiaPlugin\Api\NetopiaEnvCredentials;
use Infifni\SyliusNetopiaPlugin\Payum\Action\CaptureAction;
use Infifni\SyliusNetopiaPlugin\Payum\Action\ConvertPaymentAction;
use Infifni\SyliusNetopiaPlugin\Payum\Action\StatusAction;
use Infifni\SyliusNetopiaPlugin\Payum\NetopiaGatewayFactory;
use Payum\Core\Bridge\Spl\ArrayObject;
use Payum\Core\Exception\LogicException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;

final class NetopiaGatewayFactoryTest extends TestCase
{
    private function envCredentials(
        string $posSignature = 'ENV-POS',
        string $apiKey = 'env-api-key',
        string $publicKey = 'env-public-key',
        bool $isLive = false,
    ): NetopiaEnvCredentials {
        return new NetopiaEnvCredentials($posSignature, $apiKey, $publicKey, 'env-private-key', $isLive);
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function buildApi(array $overrides = []): NetopiaApi
    {
        $factory = new NetopiaGatewayFactory();
        $config = ArrayObject::ensureArrayObject($factory->createConfig(array_merge([
            'payum.netopia_http_client' => new MockHttpClient(),
            'payum.netopia_env_credentials' => $this->envCredentials(),
        ], $overrides)));

        $api = $config['payum.api']($config);
        self::assertInstanceOf(NetopiaApi::class, $api);

        return $api;
    }

    private function privateProperty(NetopiaApi $api, string $property): mixed
    {
        return new \ReflectionProperty(NetopiaApi::class, $property)->getValue($api);
    }

    public function testConfigDefaults(): void
    {
        $config = (new NetopiaGatewayFactory())->createConfig();

        self::assertSame('netopia', $config['payum.factory_name']);
        self::assertSame('NETOPIA Payments', $config['payum.factory_title']);
        self::assertInstanceOf(CaptureAction::class, $config['payum.action.capture']);
        self::assertInstanceOf(ConvertPaymentAction::class, $config['payum.action.convert_payment']);
        self::assertInstanceOf(StatusAction::class, $config['payum.action.status']);
        // Resolved from the container at gateway build time.
        self::assertSame('@infifni_netopia.payum.action.notify', $config['payum.action.notify']);
        self::assertSame('@infifni_netopia.http_client', $config['payum.netopia_http_client']);
        self::assertSame('@infifni_netopia.env_credentials', $config['payum.netopia_env_credentials']);
        self::assertSame(
            ['pos_signature' => '', 'api_key' => '', 'public_key' => '', 'private_key' => '', 'is_live' => null],
            $config['payum.default_options'],
        );
        self::assertIsCallable($config['payum.api']);
    }

    public function testApiFallsBackToEnvCredentials(): void
    {
        $api = $this->buildApi();

        self::assertSame('ENV-POS', $api->getPosSignature());
        self::assertFalse($api->isLive());
        self::assertSame('env-api-key', $this->privateProperty($api, 'apiKey'));
        self::assertSame('env-public-key', $this->privateProperty($api, 'publicKey'));
    }

    public function testAdminValuesWinOverEnvCredentials(): void
    {
        $api = $this->buildApi([
            'pos_signature' => 'ADMIN-POS',
            'api_key' => 'admin-api-key',
            'public_key' => 'admin-public-key',
            'is_live' => true,
        ]);

        self::assertSame('ADMIN-POS', $api->getPosSignature());
        self::assertTrue($api->isLive());
        self::assertSame('admin-api-key', $this->privateProperty($api, 'apiKey'));
        self::assertSame('admin-public-key', $this->privateProperty($api, 'publicKey'));
    }

    public function testWhitespaceOnlyAdminValuesFallBackToEnv(): void
    {
        $api = $this->buildApi(['pos_signature' => '  ', 'api_key' => "\t"]);

        self::assertSame('ENV-POS', $api->getPosSignature());
        self::assertSame('env-api-key', $this->privateProperty($api, 'apiKey'));
    }

    public function testIsLiveFalseFromAdminOverridesLiveEnv(): void
    {
        $api = $this->buildApi([
            'payum.netopia_env_credentials' => $this->envCredentials(isLive: true),
            'is_live' => false,
        ]);

        self::assertFalse($api->isLive());
    }

    public function testIsLiveAcceptsStringValues(): void
    {
        self::assertTrue($this->buildApi(['is_live' => '1'])->isLive());
        self::assertFalse($this->buildApi(['is_live' => '0'])->isLive());
        // Empty string means "not set in the admin": fall back to env (live).
        self::assertTrue($this->buildApi([
            'payum.netopia_env_credentials' => $this->envCredentials(isLive: true),
            'is_live' => '',
        ])->isLive());
    }

    public function testMissingCredentialsEverywhereThrows(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('NETOPIA credentials are missing');

        $this->buildApi([
            'payum.netopia_env_credentials' => new NetopiaEnvCredentials('', '', '', '', false),
        ]);
    }

    public function testUnresolvedEnvCredentialsServiceThrows(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('env credentials service was not resolved');

        // Simulates the '@service' string not being replaced by the container.
        $this->buildApi(['payum.netopia_env_credentials' => '@infifni_netopia.env_credentials']);
    }

    public function testUnresolvedHttpClientServiceThrows(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('HTTP client service was not resolved');

        $this->buildApi(['payum.netopia_http_client' => '@infifni_netopia.http_client']);
    }
}
