<?php

declare(strict_types=1);

namespace Infifni\SyliusNetopiaPlugin\Payum;

use Infifni\SyliusNetopiaPlugin\Api\NetopiaApi;
use Infifni\SyliusNetopiaPlugin\Api\NetopiaEnvCredentials;
use Infifni\SyliusNetopiaPlugin\Payum\Action\CaptureAction;
use Infifni\SyliusNetopiaPlugin\Payum\Action\ConvertPaymentAction;
use Infifni\SyliusNetopiaPlugin\Payum\Action\StatusAction;
use Payum\Core\Bridge\Spl\ArrayObject;
use Payum\Core\Exception\LogicException;
use Payum\Core\GatewayFactory;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The '@service_id' and '%parameter%' strings below are resolved at gateway
 * build time by payum-bundle's ContainerAwareCoreGatewayFactory. The env_*
 * entries expose the plugin's semantic config (which defaults to NETOPIA_*
 * env vars) as fallbacks for credentials left empty in the admin form.
 */
final class NetopiaGatewayFactory extends GatewayFactory
{
    public const FACTORY_NAME = 'netopia';

    protected function populateConfig(ArrayObject $config): void
    {
        $config->defaults([
            'payum.factory_name' => self::FACTORY_NAME,
            'payum.factory_title' => 'NETOPIA Payments',

            'payum.action.capture' => new CaptureAction(),
            'payum.action.convert_payment' => new ConvertPaymentAction(),
            'payum.action.status' => new StatusAction(),
            'payum.action.notify' => '@infifni_netopia.payum.action.notify',

            'payum.netopia_http_client' => '@infifni_netopia.http_client',
            'payum.netopia_env_credentials' => '@infifni_netopia.env_credentials',
        ]);

        if (false == $config['payum.api']) {
            $config['payum.default_options'] = [
                'pos_signature' => '',
                'api_key' => '',
                'public_key' => '',
                'private_key' => '',
                'is_live' => null,
            ];
            $config->defaults($config['payum.default_options']);

            $config['payum.api'] = function (ArrayObject $config): NetopiaApi {
                $env = $config['payum.netopia_env_credentials'];
                if (!$env instanceof NetopiaEnvCredentials) {
                    throw new LogicException('The NETOPIA env credentials service was not resolved.');
                }

                $posSignature = trim((string) $config['pos_signature']) ?: $env->getPosSignature();
                $apiKey = trim((string) $config['api_key']) ?: $env->getApiKey();
                $publicKey = trim((string) $config['public_key']) ?: $env->getPublicKey();
                $isLive = null !== $config['is_live'] && '' !== $config['is_live']
                    ? filter_var($config['is_live'], \FILTER_VALIDATE_BOOL)
                    : $env->isLive();

                if ('' === $posSignature || '' === $apiKey) {
                    throw new LogicException('NETOPIA credentials are missing: set NETOPIA_POS_SIGNATURE / NETOPIA_API_KEY env vars or fill them in the payment method gateway configuration.');
                }

                $httpClient = $config['payum.netopia_http_client'];
                if (!$httpClient instanceof HttpClientInterface) {
                    throw new LogicException('The NETOPIA HTTP client service was not resolved.');
                }

                return new NetopiaApi($httpClient, $posSignature, $apiKey, $publicKey, $isLive);
            };
        }
    }
}
