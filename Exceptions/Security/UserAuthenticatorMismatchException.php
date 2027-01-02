<?php
namespace exface\Core\Exceptions\Security;

use exface\Core\Exceptions\Security\Traits\LoginCasesDocsLinkTrait;

/**
 * Exception thrown if the external account of a login does not match the authenticator mappings of a user.
 * 
 * Authenticator mappings (`exface.Core.USER_AUTHENTICATOR`) link workbench users with external accounts
 * via the external username and the stable external user id. This exception is thrown in edge cases,
 * where these ids do not fit together - e.g. if a new external account wants to take over a workbench
 * user, that is already bound to another external account (leaver/successor case).
 * 
 * These cases cannot be solved by the user - an admin needs to check and correct the mappings. The
 * exception links the documentation page, that explains every case and how to resolve it. This is
 * case 10 in "Login cases and conflicts".
 * 
 * @link https://github.com/ExFace/Core/blob/1.x-dev/Docs/Security/Authentication/Login_cases_and_conflicts.md
 * @author Sergej Riel
 *
 */
class UserAuthenticatorMismatchException extends AuthenticationFailedError
{
    use LoginCasesDocsLinkTrait;
    
    /**
     * Uses the message explaining the mismatch between the external account and the authenticator mappings.
     * 
     * {@inheritDoc}
     * @see \exface\Core\Exceptions\Security\AuthenticationFailedError::getDefaultAlias()
     */
    public function getDefaultAlias()
    {
        return '898EYPF';
    }
    
}
