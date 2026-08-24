<?php

declare(strict_types=1);

namespace Infifni\SyliusNetopiaPlugin;

use Symfony\Component\HttpKernel\Bundle\Bundle;

/**
 * No Doctrine entities - everything the gateway needs lives in the
 * sylius_payment.details JSON column and sylius_gateway_config.
 */
final class SyliusNetopiaPlugin extends Bundle
{
}
