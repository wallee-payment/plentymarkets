<?php
namespace Wallee\Providers;

use Plenty\Plugin\Events\Dispatcher;
use Plenty\Plugin\ServiceProvider;
use Plenty\Modules\Basket\Events\Basket\AfterBasketCreate;
use Plenty\Modules\Basket\Events\Basket\AfterBasketChanged;
use Plenty\Modules\Basket\Contracts\BasketRepositoryContract;
use Plenty\Modules\Order\Contracts\OrderRepositoryContract;
use Plenty\Modules\Payment\Events\Checkout\GetPaymentMethodContent;
use Plenty\Modules\Payment\Method\Contracts\PaymentMethodContainer;
use Plenty\Modules\Payment\Events\Checkout\ExecutePayment;
use Plenty\Modules\Payment\Method\Contracts\PaymentMethodRepositoryContract;
use Plenty\Modules\EventProcedures\Services\EventProceduresService;
use Plenty\Modules\EventProcedures\Services\Entries\ProcedureEntry;
use Plenty\Modules\Cron\Services\CronContainer;
use Wallee\Contracts\WebhookRepositoryContract;
use Wallee\Helper\PaymentHelper;
use Wallee\Helper\WalleeServiceProviderHelper;
use Wallee\Methods\AliPayPaymentMethod;
use Wallee\Methods\BankTransferPaymentMethod;
use Wallee\Methods\CashuPaymentMethod;
use Wallee\Methods\CreditDebitCardPaymentMethod;
use Wallee\Methods\DaoPayPaymentMethod;
use Wallee\Methods\DirectDebitSepaPaymentMethod;
use Wallee\Methods\DirectDebitUkPaymentMethod;
use Wallee\Methods\EpsPaymentMethod;
use Wallee\Methods\GiropayPaymentMethod;
use Wallee\Methods\IDealPaymentMethod;
use Wallee\Methods\InvoicePaymentMethod;
use Wallee\Methods\MasterPassPaymentMethod;
use Wallee\Methods\OnlineBankingPaymentMethod;
use Wallee\Methods\PayboxPaymentMethod;
use Wallee\Methods\PaydirektPaymentMethod;
use Wallee\Methods\PaylibPaymentMethod;
use Wallee\Methods\PayPalPaymentMethod;
use Wallee\Methods\PaysafecardPaymentMethod;
use Wallee\Methods\PoliPaymentMethod;
use Wallee\Methods\PostFinancePayPaymentMethod;
use Wallee\Methods\Przelewy24PaymentMethod;
use Wallee\Methods\QiwiPaymentMethod;
use Wallee\Methods\SkrillPaymentMethod;
use Wallee\Methods\SofortBankingPaymentMethod;
use Wallee\Methods\TenpayPaymentMethod;
use Wallee\Methods\TrustlyPaymentMethod;
use Wallee\Methods\TwintPaymentMethod;
use Wallee\Methods\KlarnaPayNowPaymentMethod;
use Wallee\Methods\KlarnaPayLaterPaymentMethod;
use Wallee\Methods\KlarnaSliceItPaymentMethod;
use Wallee\Procedures\RefundEventProcedure;
use Wallee\Repositories\WebhookRepository;
use Wallee\Services\PaymentService;
use Wallee\Services\WebhookCronHandler;
use IO\Services\BasketService;

class WalleeServiceProvider extends ServiceProvider
{

    public function register()
    {
        $this->getApplication()->register(WalleeRouteServiceProvider::class);
        $this->getApplication()->bind(WebhookRepositoryContract::class, WebhookRepository::class);
        $this->getApplication()->bind(RefundEventProcedure::class);

        // plugin-core wiring: platform-specific ports, implemented by this plugin.
        $this->getApplication()->bind(\WhitelabelMachineName\PluginCore\Settings\SettingsProviderInterface::class, \Wallee\Services\WalleeSettingsProvider::class);
        $this->getApplication()->bind(\WhitelabelMachineName\PluginCore\Log\LoggerInterface::class, \Wallee\Services\WalleePluginCoreLogger::class);
        $this->getApplication()->bind(\WhitelabelMachineName\PluginCore\Transaction\TransactionPersistenceInterface::class, \Wallee\Helper\WalleeTransactionPersistence::class);
        $this->getApplication()->bind(\WhitelabelMachineName\PluginCore\Webhook\WebhookLifecycleHandler::class, \Wallee\Services\WalleeWebhookLifecycleHandler::class);

        // plugin-core wiring: SDK-backed gateway ports, implemented by plugin-core itself.
        $this->getApplication()->bind(\WhitelabelMachineName\PluginCore\Transaction\TransactionGatewayInterface::class, \WhitelabelMachineName\PluginCore\Sdk\WebServiceAPIV1\TransactionGateway::class);
        $this->getApplication()->bind(\WhitelabelMachineName\PluginCore\Refund\RefundGatewayInterface::class, \WhitelabelMachineName\PluginCore\Sdk\WebServiceAPIV1\RefundGateway::class);
        $this->getApplication()->bind(\WhitelabelMachineName\PluginCore\Document\DocumentGatewayInterface::class, \WhitelabelMachineName\PluginCore\Sdk\WebServiceAPIV1\DocumentGateway::class);
        $this->getApplication()->bind(\WhitelabelMachineName\PluginCore\Transaction\Invoice\InvoiceGatewayInterface::class, \WhitelabelMachineName\PluginCore\Sdk\WebServiceAPIV1\InvoiceGateway::class);
        $this->getApplication()->bind(\WhitelabelMachineName\PluginCore\Webhook\WebhookManagementGatewayInterface::class, \WhitelabelMachineName\PluginCore\Sdk\WebServiceAPIV1\WebhookManagementGateway::class);
        $this->getApplication()->bind(\WhitelabelMachineName\PluginCore\Webhook\WebhookSignatureGatewayInterface::class, \WhitelabelMachineName\PluginCore\Sdk\WebServiceAPIV1\WebhookSignatureGateway::class);
        $this->getApplication()->bind(\WhitelabelMachineName\PluginCore\Webhook\StateFetcherInterface::class, \WhitelabelMachineName\PluginCore\Webhook\DefaultStateFetcher::class);
    }

    /**
     * Boot services of the wallee plugin.
     *
     * @param PaymentMethodContainer $payContainer
     */
    public function boot(
        PaymentMethodContainer $payContainer,
        EventProceduresService $eventProceduresService,
        CronContainer $cronContainer,
        WalleeServiceProviderHelper $walleeServiceProviderHelper,
        PaymentService $paymentService
    ) {
        $this->registerPaymentMethod($payContainer, 1457546097615, AliPayPaymentMethod::class);
        $this->registerPaymentMethod($payContainer, 1457546097602, BankTransferPaymentMethod::class);
        $this->registerPaymentMethod($payContainer, 1477573906453, CashuPaymentMethod::class);
        $this->registerPaymentMethod($payContainer, 1457546097597, CreditDebitCardPaymentMethod::class);
        $this->registerPaymentMethod($payContainer, 1477574926155, DaoPayPaymentMethod::class);
        $this->registerPaymentMethod($payContainer, 1457546097601, DirectDebitSepaPaymentMethod::class);
        $this->registerPaymentMethod($payContainer, 1464254757862, DirectDebitUkPaymentMethod::class);
        $this->registerPaymentMethod($payContainer, 1457546097609, EpsPaymentMethod::class);
        $this->registerPaymentMethod($payContainer, 1457546097610, GiropayPaymentMethod::class);
        $this->registerPaymentMethod($payContainer, 1461674005576, IDealPaymentMethod::class);
        $this->registerPaymentMethod($payContainer, 1457546097598, InvoicePaymentMethod::class);
        $this->registerPaymentMethod($payContainer, 1457546097621, MasterPassPaymentMethod::class);
        $this->registerPaymentMethod($payContainer, 1460954915005, OnlineBankingPaymentMethod::class);
        $this->registerPaymentMethod($payContainer, 1484231986107, PayboxPaymentMethod::class);
        $this->registerPaymentMethod($payContainer, 1457546097640, PaydirektPaymentMethod::class);
        $this->registerPaymentMethod($payContainer, 1476259715349, PaylibPaymentMethod::class);
        $this->registerPaymentMethod($payContainer, 1457546097613, PayPalPaymentMethod::class);
        $this->registerPaymentMethod($payContainer, 1457546097612, PaysafecardPaymentMethod::class);
        $this->registerPaymentMethod($payContainer, 1457546097618, PoliPaymentMethod::class);
        $this->registerPaymentMethod($payContainer, 1689233132073, PostFinancePayPaymentMethod::class);
        $this->registerPaymentMethod($payContainer, 1457546097617, Przelewy24PaymentMethod::class);
        $this->registerPaymentMethod($payContainer, 1457546097616, QiwiPaymentMethod::class);
        $this->registerPaymentMethod($payContainer, 1457546097614, SkrillPaymentMethod::class);
        $this->registerPaymentMethod($payContainer, 1457546097603, SofortBankingPaymentMethod::class);
        $this->registerPaymentMethod($payContainer, 1477574502344, TenpayPaymentMethod::class);
        $this->registerPaymentMethod($payContainer, 1457546097619, TrustlyPaymentMethod::class);
        $this->registerPaymentMethod($payContainer, 1457546097639, TwintPaymentMethod::class);
        $this->registerPaymentMethod($payContainer, 1864086284039, KlarnaPayNowPaymentMethod::class);
        $this->registerPaymentMethod($payContainer, 1864086284619, KlarnaPayLaterPaymentMethod::class);
        $this->registerPaymentMethod($payContainer, 1864086284016, KlarnaSliceItPaymentMethod::class);

        // Register Refund Event Procedure
        $eventProceduresService->registerProcedure('plentyWallee', ProcedureEntry::PROCEDURE_GROUP_ORDER, [
            'de' => 'Rückzahlung der wallee-Zahlung',
            'en' => 'Refund the wallee payment'
        ], 'Wallee\Procedures\RefundEventProcedure@run');

        $walleeServiceProviderHelper->addExecutePaymentContentEventListener();
        $walleeServiceProviderHelper->addAfterOrderCreatedListener();
        $walleeServiceProviderHelper->addGetPaymentMethodContentEventListener();

        $cronContainer->add(CronContainer::EVERY_FIFTEEN_MINUTES, WebhookCronHandler::class);
    }

    private function registerPaymentMethod($payContainer, $id, $class)
    {
        $payContainer->register('wallee::' . $id, $class, [
            AfterBasketChanged::class,
            AfterBasketCreate::class
        ]);
    }
}
