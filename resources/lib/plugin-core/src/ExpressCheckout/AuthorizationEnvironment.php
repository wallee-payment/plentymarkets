<?php

declare(strict_types=1);

namespace Wallee\PluginCore\ExpressCheckout;

/**
 * Which environment the payment of an Express Checkout session is authorized in.
 *
 * The Wallee Portal requires it on every session it creates. A space configured in
 * test mode only accepts test payments, so a shop testing against such a space can leave the
 * default; a shop that wants test payments in a live space sets {@see self::TEST} explicitly.
 */
enum AuthorizationEnvironment: string
{
    /**
     * Real payments, charged to the customer.
     */
    case PRODUCTION = 'PRODUCTION';

    /**
     * Test payments, which charge nothing.
     */
    case TEST = 'TEST';
}
