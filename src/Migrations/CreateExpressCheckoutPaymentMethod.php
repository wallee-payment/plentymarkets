<?php
namespace Wallee\Migrations;

use Plenty\Modules\Payment\Method\Contracts\PaymentMethodRepositoryContract;
use Plenty\Plugin\Log\Loggable;
use Wallee\Helper\PaymentHelper;
use Wallee\Methods\ExpressCheckoutPaymentMethod;

/**
 * Registers the payment method of the Express Checkout orders. It is not part of
 * CreatePaymentMethods, so that shops which already ran that migration get the method too.
 */
class CreateExpressCheckoutPaymentMethod
{
    use Loggable;

    /**
     *
     * @param PaymentMethodRepositoryContract $paymentMethodRepository
     * @param PaymentHelper $paymentHelper
     */
    public function run(PaymentMethodRepositoryContract $paymentMethodRepository, PaymentHelper $paymentHelper)
    {
        try {
            if ($paymentHelper->getPaymentMopId(ExpressCheckoutPaymentMethod::PAYMENT_KEY) != 'no_paymentmethod_found') {
                return;
            }

            $paymentMethodRepository->createPaymentMethod([
                'pluginKey' => 'wallee',
                'paymentKey' => ExpressCheckoutPaymentMethod::PAYMENT_KEY,
                'name' => 'Express Checkout'
            ]);
        } catch (\Exception $e) {
            // A store that cannot take another payment method must still be able to deploy the
            // plugin. Without the method, the cart shows no wallet buttons.
            $this->getLogger(__METHOD__)->error('Wallee::PaymentMethodCreationFailed', [
                'paymentKey' => ExpressCheckoutPaymentMethod::PAYMENT_KEY,
                'name' => 'Express Checkout',
                'message' => $e->getMessage(),
            ]);
        }
    }
}
