<?php
namespace exface\Core\Exceptions\Security;

use exface\Core\Exceptions\Security\Traits\LoginCasesDocsLinkTrait;
use exface\Core\Interfaces\Log\LoggerInterface;

/**
 * Warning logged if an authenticator cannot read the stable external user id of an account.
 * 
 * Authenticators, that support external user ids (e.g. OAuth 2.0 / OpenID), save the id in the mappings
 * of `exface.Core.USER_AUTHENTICATOR`. If the id cannot be read (e.g. due to unusual token contents or
 * problems of the provider), the login continues by username only and no id is saved.
 * 
 * This warning is not thrown, it is only logged. Pass the original error as `$previous`. It is case 7
 * in "Login cases and conflicts".
 * 
 * @link https://github.com/ExFace/Core/blob/1.x-dev/Docs/Security/Authentication/Login_cases_and_conflicts.md
 * @author Sergej Riel
 *
 */
class AuthenticatorUserIdNotReadableWarning extends AuthenticationRuntimeError
{
    use LoginCasesDocsLinkTrait;
    
    /**
     * Uses the message explaining, that the external user id could not be read.
     * 
     * {@inheritDoc}
     * @see \exface\Core\Exceptions\RuntimeException::getDefaultAlias()
     */
    public function getDefaultAlias()
    {
        return '898X0O7';
    }
    
    /**
     * This is a warning - the login continues.
     * 
     * {@inheritDoc}
     * @see \exface\Core\Exceptions\RuntimeException::getDefaultLogLevel()
     */
    public function getDefaultLogLevel()
    {
        return LoggerInterface::WARNING;
    }
}