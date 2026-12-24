<?php
namespace Wallee\Repositories;

use Wallee\Models\ExpressCheckoutSession;
use Plenty\Modules\Plugin\DataBase\Contracts\DataBase;

class ExpressCheckoutSessionRepository
{

    public function save(ExpressCheckoutSession $session): ExpressCheckoutSession
    {
        pluginApp(DataBase::class)->save($session);

        return $session;
    }

    /**
     *
     * @param string $sessionUuid
     * @return ExpressCheckoutSession|null
     */
    public function findByUuid(string $sessionUuid)
    {
        return $this->findOne('sessionUuid', $sessionUuid);
    }

    /**
     *
     * @param int $orderId
     * @return ExpressCheckoutSession|null
     */
    public function findByOrderId(int $orderId)
    {
        return $orderId > 0 ? $this->findOne('orderId', $orderId) : null;
    }

    /**
     *
     * @param int $transactionId
     * @return ExpressCheckoutSession|null
     */
    public function findByTransactionId(int $transactionId)
    {
        return $transactionId > 0 ? $this->findOne('transactionId', $transactionId) : null;
    }

    /**
     * Deletes the sessions created before the given time.
     *
     * @param int $timestamp
     */
    public function deleteOlderThan(int $timestamp)
    {
        /** @var DataBase $database */
        $database = pluginApp(DataBase::class);

        foreach ($database->query(ExpressCheckoutSession::class)->where('createdAt', '<', $timestamp)->get() as $session) {
            $database->delete($session);
        }
    }

    private function findOne(string $field, $value)
    {
        $sessions = pluginApp(DataBase::class)->query(ExpressCheckoutSession::class)
            ->where($field, '=', $value)
            ->get();

        return empty($sessions) ? null : $sessions[0];
    }
}
