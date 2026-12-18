<?php
namespace exface\Core\Exceptions\Security;

use exface\Core\Exceptions\Security\Traits\LoginCasesDocsLinkTrait;
use exface\Core\Interfaces\Log\LoggerInterface;

/**
 * Warning logged if an external username was already used by another external account.
 * 
 * The login knows the external user id, but no mapping of the authenticator has this id. At the same time,
 * other mappings have the same external username, but a different id. These mappings belong to another
 * external account - typically a former employee, whose username was given to a successor. They are not
 * used for this login, so the login continues as for a new user.
 * 
 * This warning is not thrown, it is only logged. It is case 11 in "Login cases and conflicts".
 * 
  * @link https://github.com/ExFace/Core/blob/1.x-dev/Docs/Security/Authentication/Login_cases_and_conflicts.md
  * @author Sergej Riel
 *
 */
class UserAuthenticatorUsernameReusedWarning extends AuthenticationRuntimeError
{
    use LoginCasesDocsLinkTrait;
    
    /**
     * Uses the message explaining, that the username was already used by another external account.
     * 
     * {@inheritDoc}
     * @see \exface\Core\Exceptions\RuntimeException::getDefaultAlias()
     */
    public function getDefaultAlias()
    {
        return '898WZKC';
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