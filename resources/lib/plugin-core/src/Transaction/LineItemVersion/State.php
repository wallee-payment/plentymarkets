<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Transaction\LineItemVersion;

/**
 * The state of a line item change.
 *
 * The new line items apply to the transaction once the state is SUCCESSFUL.
 */
enum State: string
{
    case CREATE = 'CREATE';
    case FAILED = 'FAILED';
    case PENDING = 'PENDING';
    case SCHEDULED = 'SCHEDULED';
    case SUCCESSFUL = 'SUCCESSFUL';
}
