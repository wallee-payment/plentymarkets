<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Sdk;

use Wallee\PluginCore\LineItem\LineItemCollection;
use Wallee\PluginCore\Transaction\Invoice\State as StateEnum;
use Wallee\PluginCore\Transaction\Invoice\Invoice;
use Wallee\Sdk\Model\TransactionInvoice as SdkTransactionInvoice;

/**
 * Shared SDK Invoice -> domain mapping.
 *
 * Consuming classes must also use {@see \Wallee\PluginCore\Log\DomainLoggerTrait}:
 * an unknown state is reported through the logger.
 */
trait InvoiceMapperTrait
{
    use DateTimeMapperTrait;
    use LineItemMapperTrait;
    use StateMapperTrait;

    /**
     * Maps an SDK Invoice to a domain Invoice.
     *
     * @param SdkTransactionInvoice $sdkInvoice
     * @return Invoice
     */
    protected function mapToInvoice(SdkTransactionInvoice $sdkInvoice): Invoice
    {
        $invoice = new Invoice();
        $invoice->id = (int)$sdkInvoice->getId();
        $invoice->linkedSpaceId = (int)$sdkInvoice->getLinkedSpaceId();
        $invoice->linkedTransactionId = $sdkInvoice->getLinkedTransaction() !== null
            ? (int)$sdkInvoice->getLinkedTransaction()
            : null;

        // Unknown: CREATE, the initial state, which reports nothing as paid.
        $invoice->state = $this->mapApiState(
            StateEnum::class,
            $sdkInvoice->getState(),
            StateEnum::CREATE,
            'invoice',
            ['invoiceId' => $sdkInvoice->getId(), 'spaceId' => $sdkInvoice->getLinkedSpaceId()],
        );

        $invoice->amount = (float)$sdkInvoice->getAmount();
        $invoice->taxAmount = (float)$sdkInvoice->getTaxAmount();
        $invoice->outstandingAmount = $sdkInvoice->getOutstandingAmount() !== null
            ? (float)$sdkInvoice->getOutstandingAmount()
            : null;

        $invoice->createdOn = $this->toDateTimeImmutable($sdkInvoice->getCreatedOn());
        $invoice->dueOn = $this->toDateTimeImmutable($sdkInvoice->getDueOn());
        $invoice->paidOn = $this->toDateTimeImmutable($sdkInvoice->getPaidOn());

        // The invoiced line items are the captured reality; map them onto the
        // existing LineItem domain objects.
        $sdkLineItems = $sdkInvoice->getLineItems();
        $invoice->lineItems = !empty($sdkLineItems)
            ? new LineItemCollection(...array_map([$this, 'mapToLineItem'], $sdkLineItems))
            : new LineItemCollection();

        return $invoice;
    }
}
