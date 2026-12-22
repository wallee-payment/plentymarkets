<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Sdk\WebServiceAPIV2;

use Wallee\PluginCore\SharedKernel\RequestHeaderAwareTrait;
use Wallee\PluginCore\Log\DomainLoggerTrait;
use Wallee\PluginCore\Log\LogContext;
use Wallee\PluginCore\Log\LoggerInterface;
use Wallee\PluginCore\Sdk\SdkProvider;
use Wallee\PluginCore\Sdk\InvoiceMapperTrait;
use Wallee\PluginCore\Transaction\Invoice\Exception\InvoiceException;
use Wallee\PluginCore\Transaction\Invoice\Invoice;
use Wallee\PluginCore\Transaction\Invoice\InvoiceCollection;
use Wallee\PluginCore\Transaction\Invoice\InvoiceGatewayInterface;
use Wallee\PluginCore\Transaction\Invoice\InvoiceSearchCriteria;
use Wallee\Sdk\ApiException;
use Wallee\Sdk\Service\TransactionInvoicesService as SdkTransactionInvoicesService;

#[LogContext(domain: 'transaction', subdomain: 'invoice')]
class InvoiceGateway implements InvoiceGatewayInterface
{
    use RequestHeaderAwareTrait;
    use DomainLoggerTrait;
    use InvoiceMapperTrait;
    /**
     * Related entities this API omits from an invoice unless they are expanded.
     */
    private const EXPAND = ['lineItems'];

    public function __construct(
        private SdkProvider $sdkProvider,
        LoggerInterface $logger,
    ) {
        $this->initializeLogger($logger);
    }

    public function find(int $spaceId, int $invoiceId): ?Invoice
    {
        $this->logger->debug('Gateway: Finding transaction invoice.', [
            'invoiceId' => $invoiceId,
            'spaceId' => $spaceId,
        ]);

        try {
            $sdkInvoice = $this->sdkProvider->getService(SdkTransactionInvoicesService::class)->getPaymentTransactionsInvoicesId($invoiceId, $spaceId, self::EXPAND);
            return $this->mapToInvoice($sdkInvoice);
        } catch (\Throwable $e) {
            if ($e instanceof ApiException && $e->getCode() === 404) {
                $this->logger->debug('Gateway: Transaction invoice not found.', [
                    'invoiceId' => $invoiceId,
                    'spaceId' => $spaceId,
                ]);
                return null;
            }

            $this->logger->error('Gateway: Failed to find transaction invoice.', [
                'exception' => $e,
                'invoiceId' => $invoiceId,
                'spaceId' => $spaceId,
            ]);
            throw SdkProvider::wrapException(
                $e,
                InvoiceException::class,
                'read',
                ['spaceId' => $spaceId, 'invoiceId' => $invoiceId],
                'An error occurred while retrieving the transaction invoice.',
            );
        }
    }

    public function get(int $spaceId, int $invoiceId): Invoice
    {
        $this->logger->debug('Gateway: Reading transaction invoice.', [
            'invoiceId' => $invoiceId,
            'spaceId' => $spaceId,
        ]);

        try {
            $sdkInvoice = $this->sdkProvider->getService(SdkTransactionInvoicesService::class)->getPaymentTransactionsInvoicesId($invoiceId, $spaceId, self::EXPAND);
            return $this->mapToInvoice($sdkInvoice);
        } catch (\Throwable $e) {
            $this->logger->error('Gateway: Failed to read transaction invoice.', [
                'exception' => $e,
                'invoiceId' => $invoiceId,
                'spaceId' => $spaceId,
            ]);
            throw SdkProvider::wrapException(
                $e,
                InvoiceException::class,
                'read',
                ['spaceId' => $spaceId, 'invoiceId' => $invoiceId],
                'An error occurred while retrieving the transaction invoice.',
            );
        }
    }

    public function search(int $spaceId, InvoiceSearchCriteria $criteria): InvoiceCollection
    {
        $this->logger->debug('Gateway: Searching transaction invoices.', ['spaceId' => $spaceId]);

        $queryString = SearchQueryBuilder::query($criteria->filters);
        $order = SearchQueryBuilder::order($criteria->sortField, $criteria->sortOrder);

        try {
            $results = $this->sdkProvider->getService(SdkTransactionInvoicesService::class)->getPaymentTransactionsInvoicesSearch($spaceId, self::EXPAND, $criteria->limit, null, $order, $queryString);
            $items = (is_object($results) && method_exists($results, 'getData')) ? $results->getData() : (array)$results;
            return new InvoiceCollection(...array_map([$this, 'mapToInvoice'], $items));
        } catch (\Throwable $e) {
            $this->logger->error('Gateway: Failed to search transaction invoices.', [
                'exception' => $e,
                'spaceId' => $spaceId,
            ]);
            throw SdkProvider::wrapException(
                $e,
                InvoiceException::class,
                'search',
                ['spaceId' => $spaceId],
                'An error occurred while searching transaction invoices.',
            );
        }
    }
}
