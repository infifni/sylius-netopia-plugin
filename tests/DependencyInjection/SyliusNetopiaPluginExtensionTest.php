<?php

declare(strict_types=1);

namespace Tests\Infifni\SyliusNetopiaPlugin\DependencyInjection;

use Infifni\SyliusNetopiaPlugin\Api\NetopiaEnvCredentials;
use Infifni\SyliusNetopiaPlugin\Command\InstallPaymentMethodCommand;
use Infifni\SyliusNetopiaPlugin\DependencyInjection\SyliusNetopiaPluginExtension;
use Infifni\SyliusNetopiaPlugin\Form\Type\NetopiaGatewayConfigurationType;
use Infifni\SyliusNetopiaPlugin\Payum\Action\NotifyAction;
use Infifni\SyliusNetopiaPlugin\Payum\NetopiaGatewayFactory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;

final class SyliusNetopiaPluginExtensionTest extends TestCase
{
    public function testAlias(): void
    {
        self::assertSame('sylius_netopia_plugin', new SyliusNetopiaPluginExtension()->getAlias());
    }

    public function testLoadSetsEnvBackedParameters(): void
    {
        $container = new ContainerBuilder();
        new SyliusNetopiaPluginExtension()->load([], $container);

        self::assertSame('%env(NETOPIA_POS_SIGNATURE)%', $container->getParameter('netopia.pos_signature'));
        self::assertSame('%env(NETOPIA_API_KEY)%', $container->getParameter('netopia.api_key'));
        self::assertSame('%env(NETOPIA_PUBLIC_KEY)%', $container->getParameter('netopia.public_key'));
        self::assertSame('%env(NETOPIA_PRIVATE_KEY)%', $container->getParameter('netopia.private_key'));
        self::assertSame('%env(bool:NETOPIA_LIVE)%', $container->getParameter('netopia.is_live'));
    }

    public function testLoadHonoursExplicitConfig(): void
    {
        $container = new ContainerBuilder();
        new SyliusNetopiaPluginExtension()->load([
            ['pos_signature' => 'MY-POS', 'is_live' => true],
        ], $container);

        self::assertSame('MY-POS', $container->getParameter('netopia.pos_signature'));
        self::assertTrue($container->getParameter('netopia.is_live'));
    }

    public function testLoadRegistersServices(): void
    {
        $container = new ContainerBuilder();
        new SyliusNetopiaPluginExtension()->load([], $container);

        // Services fetched by '@id' from the gateway config must be public.
        self::assertTrue($container->getDefinition('infifni_netopia.http_client')->isPublic());

        $credentials = $container->getDefinition('infifni_netopia.env_credentials');
        self::assertTrue($credentials->isPublic());
        self::assertSame(NetopiaEnvCredentials::class, $credentials->getClass());
        self::assertSame('%netopia.pos_signature%', $credentials->getArgument(0));

        $notify = $container->getDefinition('infifni_netopia.payum.action.notify');
        self::assertTrue($notify->isPublic());
        self::assertSame(NotifyAction::class, $notify->getClass());

        $builder = $container->getDefinition('infifni_netopia.payum.gateway_factory_builder');
        self::assertSame(NetopiaGatewayFactory::class, $builder->getArgument(0));
        $tags = $builder->getTag('payum.gateway_factory_builder');
        self::assertSame('netopia', $tags[0]['factory'] ?? null);

        $formType = $container->getDefinition('infifni_netopia.form.type.gateway_configuration');
        self::assertSame(NetopiaGatewayConfigurationType::class, $formType->getClass());
        self::assertTrue($formType->hasTag('form.type'));
        $gatewayTypeTags = $formType->getTag('sylius.gateway_configuration_type');
        self::assertSame('netopia', $gatewayTypeTags[0]['type'] ?? null);

        $command = $container->getDefinition('infifni_netopia.command.install_payment_method');
        self::assertSame(InstallPaymentMethodCommand::class, $command->getClass());
        self::assertTrue($command->hasTag('console.command'));
    }

    public function testPrependRegistersTwigHooksWhenExtensionExists(): void
    {
        $container = new ContainerBuilder();
        $container->registerExtension(new class extends Extension {
            public function load(array $configs, ContainerBuilder $container): void
            {
            }

            public function getAlias(): string
            {
                return 'sylius_twig_hooks';
            }
        });

        new SyliusNetopiaPluginExtension()->prepend($container);

        $config = $container->getExtensionConfig('sylius_twig_hooks');
        self::assertNotEmpty($config);
        $hooks = $config[0]['hooks'];
        self::assertArrayHasKey('sylius_admin.payment_method.create.content.form.sections.gateway_configuration.netopia', $hooks);
        self::assertArrayHasKey('sylius_admin.payment_method.update.content.form.sections.gateway_configuration.netopia', $hooks);
        self::assertSame(
            '@SyliusNetopiaPlugin/admin/payment_method/gateway_configuration.html.twig',
            $hooks['sylius_admin.payment_method.create.content.form.sections.gateway_configuration.netopia']['credentials']['template'],
        );
    }

    public function testPrependDoesNothingWithoutTwigHooksExtension(): void
    {
        $container = new ContainerBuilder();

        new SyliusNetopiaPluginExtension()->prepend($container);

        self::assertSame([], $container->getExtensionConfig('sylius_twig_hooks'));
    }
}
