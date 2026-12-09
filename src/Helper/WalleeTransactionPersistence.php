<?php
namespace Wallee\Helper;

use Plenty\Modules\Frontend\Session\Storage\Contracts\FrontendSessionStorageFactoryContract;
use WhitelabelMachineName\PluginCore\Transaction\TransactionPersistenceInterface;

/**
 * Persists a newly created transaction's ID to the frontend session, under the same
 * session key this plugin has always used for it.
 */
class WalleeTransactionPersistence implements TransactionPersistenceInterface
{

    /**
     *
     * @var FrontendSessionStorageFactoryContract
     */
    private $session;

    /**
     *
     * @param FrontendSessionStorageFactoryContract $session
     */
    public function __construct(FrontendSessionStorageFactoryContract $session)
    {
        $this->session = $session;
    }

    public function persist(int $transactionId): void
    {
        $this->session->getPlugin()->setValue('walleeTransactionId', $transactionId);
    }
}
