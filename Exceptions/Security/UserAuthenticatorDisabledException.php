<?php
namespace exface\Core\Exceptions\Security;

use exface\Core\Exceptions\Security\Traits\LoginCasesDocsLinkTrait;

/**
 * Exception thrown if the authenticator mapping found for a login is disabled.
 * 
 * An admin (or a sync) can set `Disabled` in a mapping of `exface.Core.USER_AUTHENTICATOR`. The workbench
 * user may still be active, but he cannot log in with this authenticator and this external account anymore.
 * 
 * This is case 9 in "Login cases and conflicts".
 * 
 * @link https://github.com/ExFace/Core/blob/1.x-dev/Docs/Security/Authentication/Login_cases_and_conflicts.md
 * @author Sergej Riel
 *
 */
class UserAuthenticatorDisabledException extends AuthenticationFailedError
{
    use LoginCasesDocsLinkTrait;
    
    /**
     * Uses the message explaining, that the mapping is disabled.
     * 
     * {@inheritDoc}
     * @see \exface\Core\Exceptions\Security\AuthenticationFailedError::getDefaultAlias()
     */
    public function getDefaultAlias()
    {
        return '898WYGZ';
    }
}
