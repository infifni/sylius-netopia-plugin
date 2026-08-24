<?php

declare(strict_types=1);

namespace Tests\Infifni\SyliusNetopiaPlugin\Command;

use Doctrine\ORM\EntityManagerInterface;
use Infifni\SyliusNetopiaPlugin\Command\InstallPaymentMethodCommand;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Sylius\Bundle\PayumBundle\Model\GatewayConfigInterface;
use Sylius\Component\Channel\Repository\ChannelRepositoryInterface;
use Sylius\Component\Core\Model\ChannelInterface;
use Sylius\Component\Core\Model\PaymentMethodInterface;
use Sylius\Component\Resource\Factory\FactoryInterface;
use Sylius\Component\Resource\Repository\RepositoryInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class InstallPaymentMethodCommandTest extends TestCase
{
    private RepositoryInterface&MockObject $paymentMethodRepository;

    private FactoryInterface&MockObject $paymentMethodFactory;

    private FactoryInterface&MockObject $gatewayConfigFactory;

    private ChannelRepositoryInterface&MockObject $channelRepository;

    private EntityManagerInterface&MockObject $entityManager;

    protected function setUp(): void
    {
        $this->paymentMethodRepository = $this->createMock(RepositoryInterface::class);
        $this->paymentMethodFactory = $this->createMock(FactoryInterface::class);
        $this->gatewayConfigFactory = $this->createMock(FactoryInterface::class);
        $this->channelRepository = $this->createMock(ChannelRepositoryInterface::class);
        $this->entityManager = $this->createMock(EntityManagerInterface::class);
    }

    private function createTester(): CommandTester
    {
        return new CommandTester(new InstallPaymentMethodCommand(
            $this->paymentMethodRepository,
            $this->paymentMethodFactory,
            $this->gatewayConfigFactory,
            $this->channelRepository,
            $this->entityManager,
        ));
    }

    private function otherMethod(string $code, bool $enabled): PaymentMethodInterface&MockObject
    {
        $method = $this->createMock(PaymentMethodInterface::class);
        $method->method('getCode')->willReturn($code);
        $method->method('isEnabled')->willReturn($enabled);

        return $method;
    }

    public function testCreatesTheMethodConfiguresGatewayAndDisablesOthers(): void
    {
        $this->paymentMethodRepository->method('findOneBy')
            ->with(['code' => 'netopia_card'])
            ->willReturn(null);

        $method = $this->createMock(PaymentMethodInterface::class);
        $this->paymentMethodFactory->expects(self::once())->method('createNew')->willReturn($method);
        $this->entityManager->expects(self::once())->method('persist')->with($method);
        $this->entityManager->expects(self::once())->method('flush');

        $method->expects(self::once())->method('setCode')->with('netopia_card');
        $method->expects(self::once())->method('setEnabled')->with(true);
        $method->expects(self::once())->method('setPosition')->with(0);
        // One name/description per locale.
        $method->expects(self::exactly(2))->method('setName');
        $method->expects(self::exactly(2))->method('setDescription');

        $method->method('getGatewayConfig')->willReturn(null);
        $gatewayConfig = $this->createMock(GatewayConfigInterface::class);
        $this->gatewayConfigFactory->expects(self::once())->method('createNew')->willReturn($gatewayConfig);
        $method->expects(self::once())->method('setGatewayConfig')->with($gatewayConfig);

        $gatewayConfig->expects(self::once())->method('setFactoryName')->with('netopia');
        $gatewayConfig->expects(self::once())->method('setGatewayName')->with('netopia');
        $gatewayConfig->method('getConfig')->willReturn([]);
        $gatewayConfig->expects(self::once())->method('setConfig')->with([
            'pos_signature' => '',
            'api_key' => '',
            'public_key' => '',
            'private_key' => '',
            'is_live' => null,
        ]);

        $channelA = $this->createStub(ChannelInterface::class);
        $channelB = $this->createStub(ChannelInterface::class);
        $this->channelRepository->method('findAll')->willReturn([$channelA, $channelB]);
        $addedChannels = [];
        $method->expects(self::exactly(2))->method('addChannel')
            ->willReturnCallback(function ($channel) use (&$addedChannels): void {
                $addedChannels[] = $channel;
            });

        $otherEnabled = $this->otherMethod('cash_on_delivery', true);
        $otherEnabled->expects(self::once())->method('setEnabled')->with(false);
        $otherDisabled = $this->otherMethod('bank_transfer', false);
        $otherDisabled->expects(self::never())->method('setEnabled');
        $this->paymentMethodRepository->method('findAll')->willReturn([$otherEnabled, $otherDisabled]);

        $tester = $this->createTester();
        $exitCode = $tester->execute([]);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertSame([$channelA, $channelB], $addedChannels);
        self::assertStringContainsString('Creating payment method "netopia_card"', $tester->getDisplay());
        self::assertStringContainsString('Disabled payment method "cash_on_delivery"', $tester->getDisplay());
    }

    public function testUpdatesAnExistingMethodAndPreservesItsGatewayConfigValues(): void
    {
        $method = $this->createMock(PaymentMethodInterface::class);
        $this->paymentMethodRepository->method('findOneBy')->willReturn($method);
        $this->paymentMethodRepository->method('findAll')->willReturn([]);
        $this->channelRepository->method('findAll')->willReturn([]);

        $this->paymentMethodFactory->expects(self::never())->method('createNew');
        $this->gatewayConfigFactory->expects(self::never())->method('createNew');
        $this->entityManager->expects(self::never())->method('persist');
        $this->entityManager->expects(self::once())->method('flush');

        $method->expects(self::once())->method('setEnabled')->with(true);
        $method->expects(self::never())->method('setGatewayConfig');

        $gatewayConfig = $this->createMock(GatewayConfigInterface::class);
        $method->method('getGatewayConfig')->willReturn($gatewayConfig);
        // Values already entered in the admin must survive a re-install.
        $gatewayConfig->method('getConfig')->willReturn(['pos_signature' => 'KEEP-ME', 'is_live' => true]);
        $gatewayConfig->expects(self::once())->method('setConfig')->with([
            'pos_signature' => 'KEEP-ME',
            'is_live' => true,
            'api_key' => '',
            'public_key' => '',
            'private_key' => '',
        ]);

        $tester = $this->createTester();
        $exitCode = $tester->execute([]);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertStringContainsString('already exists, updating it', $tester->getDisplay());
    }

    public function testKeepOthersLeavesOtherMethodsEnabled(): void
    {
        $method = $this->createMock(PaymentMethodInterface::class);
        $this->paymentMethodRepository->method('findOneBy')->willReturn($method);
        $method->method('getGatewayConfig')->willReturn($this->createMock(GatewayConfigInterface::class));
        $this->channelRepository->method('findAll')->willReturn([]);

        $this->paymentMethodRepository->expects(self::never())->method('findAll');

        $tester = $this->createTester();
        $exitCode = $tester->execute(['--keep-others' => true]);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertStringNotContainsString('Disabled payment method', $tester->getDisplay());
    }

    public function testNetopiaMethodItselfIsNeverDisabled(): void
    {
        $method = $this->createMock(PaymentMethodInterface::class);
        $this->paymentMethodRepository->method('findOneBy')->willReturn($method);
        $method->method('getGatewayConfig')->willReturn($this->createMock(GatewayConfigInterface::class));
        $this->channelRepository->method('findAll')->willReturn([]);

        // The freshly (re)enabled NETOPIA method also shows up in findAll.
        $itself = $this->otherMethod('netopia_card', true);
        $itself->expects(self::never())->method('setEnabled');
        $this->paymentMethodRepository->method('findAll')->willReturn([$itself]);

        self::assertSame(Command::SUCCESS, $this->createTester()->execute([]));
    }
}
