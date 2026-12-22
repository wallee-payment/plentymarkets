<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Webhook;

/**
 * The state of a webhook URL definition in the Wallee Portal.
 */
enum State: string
{
    case ACTIVE = 'ACTIVE';
    case CREATE = 'CREATE';
    case DELETED = 'DELETED';
    case DELETING = 'DELETING';
    case INACTIVE = 'INACTIVE';

    /**
     * Whether the definition is deleted or being deleted: it can no longer be used, changed
     * or deleted again.
     */
    public function isDeleted(): bool
    {
        return $this === self::DELETING || $this === self::DELETED;
    }
}
