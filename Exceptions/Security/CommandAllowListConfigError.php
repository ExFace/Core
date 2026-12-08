<?php
namespace exface\Core\Exceptions\Security;

use exface\Core\Exceptions\RuntimeException;

/**
 * Identifies invalid command permissions so owners can attach widget or queue diagnostics.
 *
 * Inherits Core's runtime error interface and default message code; callers retain this
 * exception as the cause when adding their component-specific configuration context.
 */
class CommandAllowListConfigError extends RuntimeException
{
}
