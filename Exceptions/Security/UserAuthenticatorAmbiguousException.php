<?php
namespace exface\Core\Exceptions\Security;

/**
 * Exception thrown if the authenticator mappings of a login point to more than one workbench user.
 * 
 * The login searches the mappings of an authenticator (`exface.Core.USER_AUTHENTICATOR`) by the external
 * user id or by the external username. If the matching mappings belong to different workbench users, it is
 * not clear who is logging in, so the login fails. Typical example: the external user id cannot be read and
 * an old and a new external account share the same username.
 * 
 * This is case 12 in "Login cases and conflicts". An admin needs to clean up the mappings.
 * 
  * @link https://github.com/ExFace/Core/blob/1.x-dev/Docs/Security/Authentication/Login_cases_and_conflicts.md
  * @author Sergej Riel
 *
 */
class UserAuthenticatorAmbiguousException extends UserAuthenticatorMismatchException
{
    /**
     * Uses the message explaining, that the mappings point to more than one user.
     * 
     * {@inheritDoc}
     * @see \exface\Core\Exceptions\Security\UserAuthenticatorMismatchException::getDefaultAlias()
     */
    public function getDefaultAlias()
    {
        return '898WWRG';
    }
}