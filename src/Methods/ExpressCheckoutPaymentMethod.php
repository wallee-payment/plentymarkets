<?php
namespace Wallee\Methods;

use Plenty\Modules\Frontend\Session\Storage\Contracts\FrontendSessionStorageFactoryContract;
use Plenty\Plugin\Translation\Translator;

/**
 * The payment method of the orders placed with a wallet button. The customer never selects it.
 */
class ExpressCheckoutPaymentMethod extends AbstractPaymentMethod
{

    const PAYMENT_KEY = 'EXPRESS_CHECKOUT';

    /**
     * Session key that is set while ExpressCheckoutService places an order.
     */
    const SESSION_PLACING_ORDER = 'walleeExpressPlacingOrder';

    /**
     * Defines whether the payment method is active: only while an express order is placed, so the
     * checkout does not list it.
     *
     * @return bool
     */
    public function isActive(): bool
    {
        /** @var FrontendSessionStorageFactoryContract $session */
        $session = pluginApp(FrontendSessionStorageFactoryContract::class);

        return ! empty($session->getPlugin()->getValue(self::SESSION_PLACING_ORDER));
    }

    public function isBackendSearchable(): bool
    {
        return true;
    }

    public function isBackendActive(): bool
    {
        return true;
    }

    public function getName(string $lang = 'de'): string
    {
        /** @var Translator $translator */
        $translator = pluginApp(Translator::class);

        return $translator->trans('wallee::Payment.ExpressCheckoutTitle', [], $lang) ?: 'Express Checkout';
    }

    public function getBackendName(string $lang = 'de'): string
    {
        return $this->getName($lang);
    }

    public function canHandleSubscriptions(): bool
    {
        return false;
    }

    public function getFee(): float
    {
        return 0.00;
    }

    public function getDescription(string $lang = 'de'): string
    {
        return '';
    }

    public function getIcon(string $lang = 'de'): string
    {
        return '';
    }
}
