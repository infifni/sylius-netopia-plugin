<?php

declare(strict_types=1);

namespace Infifni\SyliusNetopiaPlugin\DependencyInjection;

use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;

/**
 * Every credential defaults to an environment variable, so a zero-config
 * install only needs NETOPIA_* set in .env.local. Values can still be
 * overridden per payment method in the admin gateway configuration form
 * (a non-empty admin value wins over the env one).
 */
final class Configuration implements ConfigurationInterface
{
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('sylius_netopia_plugin');

        $treeBuilder->getRootNode()
            ->children()
                ->scalarNode('pos_signature')
                    ->defaultValue('%env(NETOPIA_POS_SIGNATURE)%')
                    ->info('POS signature (seller account identifier), e.g. XXXX-XXXX-XXXX-XXXX-XXXX.')
                ->end()
                ->scalarNode('api_key')
                    ->defaultValue('%env(NETOPIA_API_KEY)%')
                    ->info('API key generated in the NETOPIA admin; sent as the Authorization header of every v2 API call.')
                ->end()
                ->scalarNode('public_key')
                    ->defaultValue('%env(NETOPIA_PUBLIC_KEY)%')
                    ->info('NETOPIA public key used to verify the IPN JWT (RS512). Accepts a PEM string, a base64-encoded PEM, or a path to a .pem/.cer file.')
                ->end()
                ->scalarNode('private_key')
                    ->defaultValue('%env(NETOPIA_PRIVATE_KEY)%')
                    ->info('Merchant private key. Not used by the v2 card flow (which authenticates with the API key); kept for completeness / future use.')
                ->end()
                ->booleanNode('is_live')
                    ->defaultValue('%env(bool:NETOPIA_LIVE)%')
                    ->info('false = sandbox (secure-sandbox.netopia-payments.com), true = production (secure.netopia-payments.com).')
                ->end()
            ->end()
        ;

        return $treeBuilder;
    }
}
