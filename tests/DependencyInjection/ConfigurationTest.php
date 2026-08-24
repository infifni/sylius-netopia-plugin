<?php

declare(strict_types=1);

namespace Tests\Infifni\SyliusNetopiaPlugin\DependencyInjection;

use Infifni\SyliusNetopiaPlugin\DependencyInjection\Configuration;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidTypeException;
use Symfony\Component\Config\Definition\Processor;

final class ConfigurationTest extends TestCase
{
    /**
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    private function process(array $config): array
    {
        return (new Processor())->processConfiguration(new Configuration(), [$config]);
    }

    public function testEveryOptionDefaultsToAnEnvPlaceholder(): void
    {
        self::assertSame([
            'pos_signature' => '%env(NETOPIA_POS_SIGNATURE)%',
            'api_key' => '%env(NETOPIA_API_KEY)%',
            'public_key' => '%env(NETOPIA_PUBLIC_KEY)%',
            'private_key' => '%env(NETOPIA_PRIVATE_KEY)%',
            'is_live' => '%env(bool:NETOPIA_LIVE)%',
        ], $this->process([]));
    }

    public function testExplicitValuesOverrideTheDefaults(): void
    {
        $config = $this->process([
            'pos_signature' => 'MY-POS',
            'api_key' => 'my-key',
            'public_key' => '-----BEGIN PUBLIC KEY-----',
            'private_key' => 'pk',
            'is_live' => true,
        ]);

        self::assertSame('MY-POS', $config['pos_signature']);
        self::assertSame('my-key', $config['api_key']);
        self::assertSame('-----BEGIN PUBLIC KEY-----', $config['public_key']);
        self::assertSame('pk', $config['private_key']);
        self::assertTrue($config['is_live']);
    }

    public function testIsLiveRejectsNonBooleanValues(): void
    {
        $this->expectException(InvalidTypeException::class);

        $this->process(['is_live' => 'yes please']);
    }
}
