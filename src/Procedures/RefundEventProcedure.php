<?php
namespace Wallee\Procedures;

use Plenty\Modules\Order\Models\Order;
use Plenty\Modules\Payment\Models\PaymentProperty;
use Plenty\Modules\Payment\Contracts\PaymentRepositoryContract;
use Plenty\Modules\EventProcedures\Events\EventProceduresTriggered;
use Wallee\Services\PaymentService;
use Wallee\Helper\PaymentHelper;
use Plenty\Plugin\Log\Loggable;
use Plenty\Modules\Order\Contracts\OrderRepositoryContract;

class RefundEventProcedure
{
    use Loggable;

    public function run(EventProceduresTriggered $eventTriggered, PaymentService $paymentService, PaymentRepositoryContract $paymentContract, PaymentHelper $paymentHelper, OrderRepositoryContract $orderRepository)
    {
        /** @var Order $order */
        $refund = $eventTriggered->getOrder();

        // only sales orders and credit notes are allowed order types to refund
        switch ($refund->typeId) {
            case 1: // sales order
                $orderId = $refund->id;
                break;
            case 4: // credit note
                $originOrders = $refund->originOrders;
                if (! $originOrders->isEmpty() && $originOrders->count() > 0) {
                    $originOrder = $originOrders->first();

                    if ($originOrder instanceof Order) {
                        if ($originOrder->typeId == 1) {
                            $orderId = $originOrder->id;
                        } else {
                            $originOriginOrders = $originOrder->originOrders;
                            if (is_array($originOriginOrders) && count($originOriginOrders) > 0) {
                                $originOriginOrder = $originOriginOrders->first();
                                if ($originOriginOrder instanceof Order) {
                                    $orderId = $originOriginOrder->id;
                                }
                            }
                        }
                    }
                }
                break;
        }

        if (empty($orderId)) {
            throw new \Exception('Refund wallee payment failed! The given order is invalid!');
        }

        /** @var Payment[] $payment */
        $payments = $paymentContract->getPaymentsByOrderId($orderId);

        // error(), not debug/info - Plenty's log viewer only guarantees a message renders
        // at error level; every log call below uses error() for the same reason, not
        // because these are errors. This method otherwise has no logging at all, so a
        // silent "no matching payment" skip is indistinguishable from "it worked".
        $this->getLogger(__METHOD__)->error('Wallee::RefundProcedureStarted', [
            'refundOrderId' => $refund->id,
            'resolvedOrderId' => $orderId,
            'paymentCount' => count($payments),
        ]);

        $triggered = false;

        /** @var Payment $payment */
        foreach ($payments as $payment) {
            $isOwnMop = $paymentHelper->isWalleePaymentMopId($payment->mopId);
            $this->getLogger(__METHOD__)->error('Wallee::RefundProcedurePaymentChecked', [
                'paymentId' => $payment->id,
                'mopId' => $payment->mopId,
                'isOwnMop' => $isOwnMop,
            ]);

            if ($isOwnMop) {
                $transactionId = (int) $paymentHelper->getPaymentPropertyValue($payment, PaymentProperty::TYPE_TRANSACTION_ID);
                if ($transactionId > 0) {
                    $this->getLogger(__METHOD__)->error('Wallee::RefundProcedureCallingRefund', [
                        'paymentId' => $payment->id,
                        'transactionId' => $transactionId,
                        'orderId' => $orderId,
                    ]);
                    // refund the payment
                    $order = $orderRepository->findOrderById($orderId);
                    $paymentService->refund($transactionId, $refund, $order);
                    $triggered = true;
                } else {
                    $this->getLogger(__METHOD__)->error('Wallee::RefundProcedureNoTransactionId', [
                        'paymentId' => $payment->id,
                    ]);
                }
            }
        }

        if (! $triggered) {
            $this->getLogger(__METHOD__)->error('Wallee::RefundProcedureNoneTriggered', [
                'refundOrderId' => $refund->id,
                'resolvedOrderId' => $orderId,
                'paymentCount' => count($payments),
            ]);
        }
    }
}