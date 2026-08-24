<?php

declare(strict_types=1);

namespace Infifni\SyliusNetopiaPlugin\Command;

use Doctrine\ORM\EntityManagerInterface;
use Infifni\SyliusNetopiaPlugin\Payum\NetopiaGatewayFactory;
use Sylius\Bundle\PayumBundle\Model\GatewayConfigInterface;
use Sylius\Component\Channel\Repository\ChannelRepositoryInterface;
use Sylius\Component\Core\Model\PaymentMethodInterface;
use Sylius\Component\Payment\Model\PaymentMethodInterface as BasePaymentMethodInterface;
use Sylius\Component\Resource\Factory\FactoryInterface;
use Sylius\Component\Resource\Repository\RepositoryInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Creates (or re-enables) the NETOPIA payment method on every channel and -
 * because card-via-NETOPIA is meant to be the shop's only payment method -
 * disables all other payment methods unless --keep-others is passed.
 */
#[AsCommand(
    name: 'infifni:netopia:install',
    description: 'Create the NETOPIA payment method (code "netopia_card") and make it the only enabled one.',
)]
final class InstallPaymentMethodCommand extends Command
{
    public const PAYMENT_METHOD_CODE = 'netopia_card';

    /**
     * @param RepositoryInterface<PaymentMethodInterface> $paymentMethodRepository
     * @param FactoryInterface<PaymentMethodInterface> $paymentMethodFactory
     * @param FactoryInterface<GatewayConfigInterface> $gatewayConfigFactory
     * @param ChannelRepositoryInterface<\Sylius\Component\Core\Model\ChannelInterface> $channelRepository
     */
    public function __construct(
        private readonly RepositoryInterface $paymentMethodRepository,
        private readonly FactoryInterface $paymentMethodFactory,
        private readonly FactoryInterface $gatewayConfigFactory,
        private readonly ChannelRepositoryInterface $channelRepository,
        private readonly EntityManagerInterface $entityManager,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('keep-others', null, InputOption::VALUE_NONE, 'Do not disable the other payment methods.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        /** @var PaymentMethodInterface|null $method */
        $method = $this->paymentMethodRepository->findOneBy(['code' => self::PAYMENT_METHOD_CODE]);

        if (null === $method) {
            /** @var PaymentMethodInterface $method */
            $method = $this->paymentMethodFactory->createNew();
            $method->setCode(self::PAYMENT_METHOD_CODE);
            $this->entityManager->persist($method);
            $io->text('Creating payment method "' . self::PAYMENT_METHOD_CODE . '".');
        } else {
            $io->text('Payment method "' . self::PAYMENT_METHOD_CODE . '" already exists, updating it.');
        }

        $method->setEnabled(true);
        $method->setPosition(0);

        foreach (['ro_RO' => 'Plată cu cardul (NETOPIA Payments)', 'en_US' => 'Card payment (NETOPIA Payments)'] as $locale => $name) {
            $method->setCurrentLocale($locale);
            $method->setFallbackLocale($locale);
            $method->setName($name);
            $method->setDescription('ro_RO' === $locale
                ? 'Plătește online în siguranță cu cardul, prin NETOPIA Payments.'
                : 'Pay online securely by card, via NETOPIA Payments.');
        }

        /** @var GatewayConfigInterface|null $gatewayConfig */
        $gatewayConfig = $method->getGatewayConfig();
        if (null === $gatewayConfig) {
            $gatewayConfig = $this->gatewayConfigFactory->createNew();
            $method->setGatewayConfig($gatewayConfig);
        }
        $gatewayConfig->setFactoryName(NetopiaGatewayFactory::FACTORY_NAME);
        $gatewayConfig->setGatewayName(NetopiaGatewayFactory::FACTORY_NAME);
        // Empty credentials: everything falls back to the NETOPIA_* env vars.
        $gatewayConfig->setConfig($gatewayConfig->getConfig() + [
            'pos_signature' => '',
            'api_key' => '',
            'public_key' => '',
            'private_key' => '',
            'is_live' => null,
        ]);

        foreach ($this->channelRepository->findAll() as $channel) {
            $method->addChannel($channel);
        }

        if (!$input->getOption('keep-others')) {
            /** @var BasePaymentMethodInterface $other */
            foreach ($this->paymentMethodRepository->findAll() as $other) {
                if ($other->getCode() !== self::PAYMENT_METHOD_CODE && $other->isEnabled()) {
                    $other->setEnabled(false);
                    $io->text(sprintf('Disabled payment method "%s".', (string) $other->getCode()));
                }
            }
        }

        $this->entityManager->flush();

        $io->success('NETOPIA is now the only enabled payment method. Credentials come from the NETOPIA_* env vars (or the admin gateway config).');

        return Command::SUCCESS;
    }
}
