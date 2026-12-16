<?php
namespace Wallee\Controllers;

use Plenty\Plugin\Controller;
use Plenty\Plugin\ConfigRepository;
use Plenty\Plugin\Http\Request;
use Plenty\Plugin\Http\Response;
use Wallee\Helper\PaymentHelper;
use Wallee\Services\PaymentService;
use Plenty\Plugin\Log\Loggable;
use Wallee\Services\PluginCoreService;
use Wallee\Contracts\WebhookRepositoryContract;

class PaymentNotificationController extends Controller
{

    use Loggable;

    /**
     *
     * @var Request
     */
    private $request;

    /**
     *
     * @var Response
     */
    private $response;

    /**
     *
     * @var ConfigRepository
     */
    private $config;

    /**
     *
     * @var PaymentHelper
     */
    private $paymentHelper;

    /**
     *
     * @var PaymentService
     */
    private $paymentService;

    /**
     *
     * @var PluginCoreService
     */
    private $pluginCoreService;

    /**
     *
     * @var WebhookRepositoryContract
     */
    private $webhookRepository;

    /**
     * PaymentController constructor.
     *
     * @param Request $request
     * @param Response $response
     * @param ConfigRepository $config
     * @param PaymentHelper $paymentHelper
     * @param PaymentService $paymentService
     * @param PluginCoreService $pluginCoreService
     * @param WebhookRepositoryContract $webhookRepository
     */
    public function __construct(
        Request $request,
        Response $response,
        ConfigRepository $config,
        PaymentHelper $paymentHelper,
        PaymentService $paymentService,
        PluginCoreService $pluginCoreService,
        WebhookRepositoryContract $webhookRepository
    )
    {
        $this->request = $request;
        $this->response = $response;
        $this->config = $config;
        $this->paymentHelper = $paymentHelper;
        $this->paymentService = $paymentService;
        $this->pluginCoreService = $pluginCoreService;
        $this->webhookRepository = $webhookRepository;
    }

    public function updateTransaction()
    {
        $rawBody = $this->request->getContent();
        $signature = $this->request->header('x-signature');

        // Signing is a per-listener option in the portal, so an unsigned webhook is accepted:
        // it only names an entity, which the cron reads from the API before acting on it. A
        // signed one must carry a valid signature.
        if ($signature) {
            try {
                $decoded = json_decode($rawBody);

                // A failed lib call answers with an error array instead of true, so anything
                // but true is a rejection.
                $valid = $this->pluginCoreService->validateWebhook(
                    (int) ($decoded->spaceId ?? 0),
                    $signature,
                    $rawBody
                );
                if ($valid !== true) {
                    $this->getLogger(__METHOD__)->error('Webhook signature validation failed', [
                        'result' => $valid,
                    ]);
                    return $this->response->make('', 403);
                }
            } catch (\Throwable $e) {
                $this->getLogger(__METHOD__)->error(
                    'Webhook signature validation failed',
                    [
                        'exceptionMessage' => $e->getMessage(),
                        'exceptionCode' => $e->getCode(),
                        'file' => $e->getFile(),
                        'line' => $e->getLine()
                    ]
                );
                return $this->response->make('', 403);
            }
        }

        $webhookRequest = json_decode($this->request->getContent());

        if (in_array(strtolower($webhookRequest->listenerEntityTechnicalName), [
            'transaction',
            'transactioninvoice',
            'refund'
        ])) {
            $this->webhookRepository->registerWebhook([
                'listenerEntityTechnicalName' => $webhookRequest->listenerEntityTechnicalName,
                'entityId' => $webhookRequest->entityId,
                'spaceId' => $webhookRequest->spaceId
            ]);
        }
        return "OK";
    }
}