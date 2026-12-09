<?php
namespace Wallee\Models;

use Plenty\Modules\Plugin\DataBase\Contracts\Model;

/**
 * Class WebhookEntityState
 *
 * Persists the last state WebhookProcessor successfully processed for a given
 * (listenerEntityTechnicalName, entityId, spaceId). Deliberately a separate table from
 * Webhook: that one is a transient inbound queue (rows are deleted once a notification is
 * processed), whereas this state must survive forever — otherwise the very next webhook for
 * the same entity would look "never seen" again, exactly the failure mode the persisted
 * state exists to prevent.
 *
 * @property int $id
 * @property string $listenerEntityTechnicalName
 * @property int $entityId
 * @property int $spaceId
 * @property string $lastProcessedState
 * @property int $updatedAt
 */
class WebhookEntityState extends Model
{

    /**
     *
     * @var int
     */
    public $id = 0;

    /**
     *
     * @var string
     */
    public $listenerEntityTechnicalName = '';

    /**
     *
     * @var int
     */
    public $entityId = 0;

    /**
     *
     * @var int
     */
    public $spaceId = 0;

    /**
     *
     * @var string
     */
    public $lastProcessedState = '';

    /**
     *
     * @var int
     */
    public $updatedAt;

    /**
     *
     * @return string
     */
    public function getTableName(): string
    {
        return 'wallee::WebhookEntityState';
    }
}
