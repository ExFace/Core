<?php
namespace exface\Core\Exceptions\Security\Traits;

use exface\Core\Facades\DocsFacade;

/**
 * Adds a link to the documentation page "Login cases and conflicts" to an exception.
 * 
 * Use this trait in exceptions for edge cases of authenticator mappings (`exface.Core.USER_AUTHENTICATOR`).
 * The documentation explains every case and what an admin can do to resolve it.
 * 
 * The class using this trait must extend an exception with a `getLinks()` method (e.g. via `ExceptionTrait`).
 * 
 * @author Sergej Riel
 *
 */
trait LoginCasesDocsLinkTrait
{
    /**
     * Adds a link to the documentation of all login cases and conflicts.
     * 
     * {@inheritDoc}
     * @see \exface\Core\Exceptions\ExceptionTrait::getLinks()
     */
    public function getLinks() : array
    {
        $links = parent::getLinks();
        $links['Login cases and conflicts'] = DocsFacade::buildUrlToFile('exface/core/Docs/Security/Authentication/Login_cases_and_conflicts.md');
        return $links;
    }
}
