<?php

declare(strict_types=1);

namespace Infifni\SyliusNetopiaPlugin\DependencyInjection;

use Symfony\Component\Config\Definition\ConfigurationInterface;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\DependencyInjection\Loader\XmlFileLoader;

final class SyliusNetopiaPluginExtension extends Extension implements PrependExtensionInterface
{
    public function load(array $configs, ContainerBuilder $container): void
    {
        $loader = new XmlFileLoader($container, new FileLocator(\dirname(__DIR__) . '/Resources/config'));
        $loader->load('services.xml');

        /** @var ConfigurationInterface $configuration */
        $configuration = $this->getConfiguration([], $container);
        $config = $this->processConfiguration($configuration, $configs);

        // Read at runtime by the Payum gateway factory (via
        // ContainerAwareCoreGatewayFactory's %parameter% resolution), so env
        // placeholders resolve lazily and empty admin values fall back here.
        $container->setParameter('netopia.pos_signature', $config['pos_signature']);
        $container->setParameter('netopia.api_key', $config['api_key']);
        $container->setParameter('netopia.public_key', $config['public_key']);
        $container->setParameter('netopia.private_key', $config['private_key']);
        $container->setParameter('netopia.is_live', $config['is_live']);
    }

    public function prepend(ContainerBuilder $container): void
    {
        $this->prependGatewayConfigurationHooks($container);
    }

    /**
     * Renders the plugin's credential fields inside the admin payment method
     * form (Sylius 2 renders `gateway_configuration.<factory>` as a twig hook).
     */
    private function prependGatewayConfigurationHooks(ContainerBuilder $container): void
    {
        if (!$container->hasExtension('sylius_twig_hooks')) {
            return;
        }

        $hookable = [
            'credentials' => [
                'template' => '@SyliusNetopiaPlugin/admin/payment_method/gateway_configuration.html.twig',
            ],
        ];

        $container->prependExtensionConfig('sylius_twig_hooks', [
            'hooks' => [
                'sylius_admin.payment_method.create.content.form.sections.gateway_configuration.netopia' => $hookable,
                'sylius_admin.payment_method.update.content.form.sections.gateway_configuration.netopia' => $hookable,
            ],
        ]);
    }

    public function getAlias(): string
    {
        return 'sylius_netopia_plugin';
    }
}
