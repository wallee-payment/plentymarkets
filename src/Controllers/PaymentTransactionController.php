<?php
namespace Wallee\Controllers;

use Plenty\Modules\Order\Models\Order;
use Plenty\Plugin\Controller;
use Plenty\Plugin\Http\Request;
use Plenty\Plugin\Http\Response;
use Plenty\Plugin\Log\Loggable;
use Wallee\Helper\OrderAccessHelper;
use Wallee\Services\PluginCoreService;

class PaymentTransactionController extends Controller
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
     * @var PluginCoreService
     */
    private $pluginCoreService;

    /**
     *
     * @var OrderAccessHelper
     */
    private $orderAccessHelper;

    /**
     * PaymentController constructor.
     *
     * @param Request $request
     * @param Response $response
     * @param PluginCoreService $pluginCoreService
     * @param OrderAccessHelper $orderAccessHelper
     */
    public function __construct(Request $request, Response $response, PluginCoreService $pluginCoreService, OrderAccessHelper $orderAccessHelper)
    {
        $this->request = $request;
        $this->response = $response;
        $this->pluginCoreService = $pluginCoreService;
        $this->orderAccessHelper = $orderAccessHelper;
    }

    /**
     * Returns the invoice document of the given order.
     *
     * @param int $orderId
     * @param string $accessKey
     * @return Response
     */
    public function downloadInvoice(int $orderId, string $accessKey)
    {
        return $this->downloadDocument($orderId, $accessKey, 'getInvoiceDocument');
    }

    /**
     * Returns the packing slip of the given order.
     *
     * @param int $orderId
     * @param string $accessKey
     * @return Response
     */
    public function downloadPackingSlip(int $orderId, string $accessKey)
    {
        return $this->downloadDocument($orderId, $accessKey, 'getPackingSlip');
    }

    /**
     * Returns the credit note document of a refund, addressed by the credit note's own order id
     * and access key, not those of the order it refunds.
     *
     * @param int $orderId
     * @param string $accessKey
     * @return Response
     */
    public function downloadRefundDocument(int $orderId, string $accessKey)
    {
        $creditNote = $this->orderAccessHelper->findOwnOrder($orderId, $accessKey);
        if (! ($creditNote instanceof Order)) {
            $this->getLogger(__METHOD__)->warning('Wallee::DocumentAccessDenied', [
                'orderId' => $orderId,
                'document' => 'getRefundDocument'
            ]);
            return $this->notFound();
        }

        $refundId = $this->orderAccessHelper->getRefundIdForOrder($creditNote);
        if (empty($refundId)) {
            return $this->notFound();
        }

        $refund = $this->pluginCoreService->call('getRefund', [
            'id' => $refundId
        ]);

        // The document only exists once the refund went through.
        if (! is_array($refund) || isset($refund['error']) || ($refund['state'] ?? '') != 'SUCCESSFUL') {
            return $this->notFound();
        }

        $document = $this->pluginCoreService->call('getRefundDocument', [
            'id' => $refundId
        ]);

        if (! is_array($document) || isset($document['error']) || empty($document['data'])) {
            return $this->notFound();
        }

        return $this->download($document);
    }

    /**
     * Returns the requested document of an order the current visitor is allowed to access.
     *
     * The transaction is never taken from the url, it is resolved from the order's payment,
     * so documents of other customers cannot be requested by guessing transaction ids.
     *
     * @param int $orderId
     * @param string $accessKey
     * @param string $sdkMethod
     * @return Response
     */
    private function downloadDocument(int $orderId, string $accessKey, string $sdkMethod)
    {
        $order = $this->orderAccessHelper->findOwnOrder($orderId, $accessKey);
        if (! ($order instanceof Order)) {
            $this->getLogger(__METHOD__)->warning('Wallee::DocumentAccessDenied', [
                'orderId' => $orderId,
                'document' => $sdkMethod
            ]);
            return $this->notFound();
        }

        $transactionId = $this->orderAccessHelper->getTransactionIdForOrder($order);
        if (empty($transactionId)) {
            return $this->notFound();
        }

        $transaction = $this->pluginCoreService->call('getTransaction', [
            'id' => $transactionId
        ]);

        // Documents only exist for fulfilled transactions.
        if (! is_array($transaction) || isset($transaction['error']) || ($transaction['state'] ?? '') != 'FULFILL') {
            return $this->notFound();
        }

        $document = $this->pluginCoreService->call($sdkMethod, [
            'id' => $transactionId
        ]);

        if (! is_array($document) || isset($document['error']) || empty($document['data'])) {
            return $this->notFound();
        }

        return $this->download($document);
    }

    private function download($document)
    {
        $title = preg_replace('/[^A-Za-z0-9_\-.]/', '_', (string) $document['title']);

        return $this->response->make(base64_decode($document['data']), 200, [
            'Pragma' => 'public',
            'Cache-Control' => 'must-revalidate, post-check=0, pre-check=0',
            'Content-type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename=' . $title . '.pdf',
            'Content-Description' => $title
        ]);
    }

    /**
     * Returns an empty 404 response, used for every denied or unresolvable document request
     * so no information about foreign orders or transactions is leaked.
     *
     * @return Response
     */
    private function notFound()
    {
        return $this->response->make('', 404);
    }
}
