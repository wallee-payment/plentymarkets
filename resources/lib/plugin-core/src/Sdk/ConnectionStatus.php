<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Sdk;

/**
 * Whether the configured API credentials give access to the configured space.
 *
 * Returned by {@see SdkProvider::checkConnection()}.
 */
enum ConnectionStatus
{
    /** The credentials are valid and the user can access the space. */
    case CONNECTED;

    /** The user ID or the API secret is wrong. */
    case INVALID_CREDENTIALS;

    /** The credentials are valid, but the space does not exist or the user has no access to it. */
    case SPACE_NOT_ACCESSIBLE;
}
