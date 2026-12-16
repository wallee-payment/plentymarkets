<?php
namespace Wallee\Methods;

use Plenty\Modules\Basket\Contracts\BasketRepositoryContract;
use Plenty\Modules\Payment\Method\Contracts\PaymentMethodService;
use Plenty\Plugin\ConfigRepository;
use Wallee\Services\PaymentService;
use Plenty\Modules\Payment\Contracts\PaymentRepositoryContract;

abstract class AbstractPaymentMethod extends PaymentMethodService
{

    /**
     *
     * @var ConfigRepository
     */
    protected $configRepo;

    /**
     *
     * @var PaymentService
     */
    protected $paymentService;

    /**
     *
     * @var PaymentRepositoryContract
     */
    protected $paymentRepository;

    /**
     * Constructor.
     *
     * @param ConfigRepository $configRepo
     * @param PaymentService $paymentService
     * @param PaymentRepositoryContract $paymentRepository
     */
    public function __construct(ConfigRepository $configRepo, PaymentService $paymentService, PaymentRepositoryContract $paymentRepository)
    {
        $this->configRepo = $configRepo;
        $this->paymentService = $paymentService;
        $this->paymentRepository = $paymentRepository;
    }

    protected function getBaseIconPath()
    {
        switch ($this->configRepo->get('wallee.resource_version')) {
            case 'V1':
                return \Wallee\Services\PluginCoreService::GATEWAY_BASE_PATH . '/s/' . $this->configRepo->get('wallee.space_id') . '/resource/icon/payment/method/';
            case 'V2':
                return \Wallee\Services\PluginCoreService::GATEWAY_BASE_PATH . '/s/' . $this->configRepo->get('wallee.space_id') . '/resource/web/image/payment/method/';
            default:
                return \Wallee\Services\PluginCoreService::GATEWAY_BASE_PATH . '/resource/web/image/payment/method/';
        }
    }

    protected function getImagePath($fileName)
    {
        return $this->getBaseIconPath() . $fileName . '?' . time();
    }

    /**
     * Checks whether the current basket has an amount left to pay.
     * A basket fully covered by a coupon must not offer any payment method.
     * An empty basket counts as payable, so the payment retry page of an
     * already placed order still lists the payment methods.
     *
     * @return bool
     */
    protected function isBasketAmountPayable(): bool
    {
        try {
            /** @var BasketRepositoryContract $basketRepository */
            $basketRepository = pluginApp(BasketRepositoryContract::class);
            $basket = $basketRepository->load();
            if (empty($basket) || round((float) $basket->itemSum, 2) <= 0) {
                return true;
            }
            return round((float) $basket->basketAmount, 2) > 0;
        } catch (\Throwable $e) {
            // No basket in this context (e.g. back end), keep the method available.
            return true;
        }
    }

    public function isSwitchableTo($orderId)
    {
        return false;
    }

    public function isSwitchableFrom($orderId)
    {
        return false;
    }

    /**
     * Check if this payment method runs in the background.
     * Returns false because payment requires redirecting to external payment page.
     *
     * @return bool
     */
    public function isBackgroundEnabled(): bool
    {
        return false;
    }

    /**
     * Check if the payment method should be shown as an icon in checkout.
     *
     * @return bool
     */
    public function showIconInCheckout(): bool
    {
        return true;
    }

    /**
     * Get the payment redirect source URL.
     * PWA uses this for non-background payment methods.
     *
     * @param int $orderId
     * @return string
     */
    public function getSourceUrl(int $orderId): string
    {
        /** @var \Plenty\Plugin\Log\Loggable $loggable */
        $loggable = pluginApp(\Plenty\Plugin\Log\Loggable::class);
        $loggable->getLogger(__METHOD__)->error('Wallee::getSourceUrl_CALLED', [
            'orderId' => $orderId,
            'paymentMethod' => get_class($this)
        ]);

        // For PWA: Return URL that triggers payment preparation
        // This should trigger the ExecutePayment event
        return '';
    }

}