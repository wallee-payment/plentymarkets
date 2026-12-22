<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Sdk\Exception;

use Wallee\PluginCore\SharedKernel\AbstractDomainException;

/**
 * Thrown when the connection could not be checked, e.g. because the API could not be reached.
 */
class ConnectionCheckException extends AbstractDomainException
{
}
