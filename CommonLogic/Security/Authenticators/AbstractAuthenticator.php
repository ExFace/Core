<?php
namespace exface\Core\CommonLogic\Security\Authenticators;

use exface\Core\CommonLogic\Debugger\LogBooks\DataLogBook;
use exface\Core\Interfaces\Security\AuthenticatorInterface;
use exface\Core\Interfaces\WorkbenchInterface;
use exface\Core\Interfaces\iCanBeConvertedToUxon;
use exface\Core\CommonLogic\Traits\ImportUxonObjectTrait;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\CommonLogic\Traits\TranslatablePropertyTrait;
use exface\Core\Exceptions\RuntimeException;
use exface\Core\Factories\DataSheetFactory;
use exface\Core\Factories\ConditionGroupFactory;
use exface\Core\Interfaces\UserInterface;
use exface\Core\DataTypes\DateTimeDataType;
use exface\Core\Interfaces\Security\AuthenticationTokenInterface;
use exface\Core\Interfaces\DataSheets\DataSheetInterface;
use exface\Core\DataTypes\ComparatorDataType;
use exface\Core\Exceptions\Security\AuthenticationFailedError;
use exface\Core\Factories\UserFactory;
use exface\Core\DataTypes\BooleanDataType;
use exface\Core\Exceptions\UserNotFoundError;
use exface\Core\Exceptions\UserDisabledError;
use exface\Core\DataTypes\RegularExpressionDataType;
use exface\Core\Interfaces\Widgets\iContainOtherWidgets;
use exface\Core\Factories\WidgetFactory;
use exface\Core\Interfaces\Exceptions\ExceptionInterface;
use exface\Core\Exceptions\InternalError;
use exface\Core\Widgets\Form;
use exface\Core\Exceptions\InvalidArgumentException;
use exface\Core\DataTypes\StringDataType;
use exface\Core\Exceptions\Security\AuthenticationRuntimeError;
use exface\Core\Exceptions\Security\UserAuthenticatorMismatchException;
use exface\Core\Exceptions\Security\UserAuthenticatorAmbiguousException;
use exface\Core\Exceptions\Security\UserAuthenticatorDisabledException;
use exface\Core\Exceptions\Security\UserAuthenticatorUsernameReusedWarning;
use exface\Core\Interfaces\Log\LoggerInterface;

/**
 * Provides common base function for authenticators.
 * 
 * @author Andrej Kabachnik
 *
 */
abstract class AbstractAuthenticator implements AuthenticatorInterface, iCanBeConvertedToUxon
{
    use ImportUxonObjectTrait;
    
    use TranslatablePropertyTrait;
    
    private $workbench = null;
    
    private $name = null;
    
    private $id = null;
    
    private $userData = [];      
    
    private $userAuthData = [];
    
    private $loggedUsernameReusedWarnings = [];
    
    private $lifetime = null;
    
    private $lifetimeRefreshInterval = null;
    
    private $disabled = false;
    
    private $usernameReplaceChars = [];
    
    private $onlyForFacades = [];
    
    private $syncRolesWithDataSheet = null;
    
    private $hideLoginForm = false;

    /**
     *
     * @param WorkbenchInterface $workbench
     */
    public function __construct(WorkbenchInterface $workbench)
    {
        $this->workbench = $workbench;
    }
    
    /**
     *
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\WorkbenchDependantInterface::getWorkbench()
     */
    public function getWorkbench()
    {
        return $this->workbench;
    }
    
    /**
     *
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\iCanBeConvertedToUxon::exportUxonObject()
     */
    public function exportUxonObject()
    {
        return new UxonObject([
            'name' => $this->getName()
        ]);
    }
    
    /**
     *
     * @return string
     */
    public function getName() : string
    {
        return $this->name !== null ? $this->evaluatePropertyExpression($this->name) : $this->getNameDefault();
    }
    
    /**
     * The name of the authentication method will be shown on the login-screen and in error messages and traces.
     *
     * Use the `=TRANSLATE()` formula to make the name translatable.
     *
     * @uxon-property name
     * @uxon-type string
     *
     * @param string $value
     * @return AbstractAuthenticator
     */
    protected function setName(string $value) : AbstractAuthenticator
    {
        $this->name = $value;
        return $this;
    }
    
    /**
     * Returns the default name of the authenticator (if no name was set in it's configuration).
     *
     * @return string
     */
    abstract protected function getNameDefault() : string;
    
    /**
     * 
     * @throws RuntimeException
     * @return string
     */
    protected function getId() : string
    {
        if ($this->id === null) {
            throw new RuntimeException('Missing "id" in authenticator configuration!');
        }
        return $this->id;
    }
    
    /**
     * Unique identifier for this authenticator configuration.
     *
     * Each item in the config option `SECURITY.AUTHENTICATORS` must have a unique id!
     *
     * @uxon-property id
     * @uxon-type string
     *
     * @param string $id
     * @return AbstractAuthenticator
     */
    protected function setId(string $id) : AbstractAuthenticator
    {
        $this->id = $id;
        return $this;
    }
    
    /**
     * How long should a successful authentication be valid (in seconds).
     *
     * After this amount of seconds the user will be asked to log in again. The token
     * lifetime can be set for every authenticator individually. If it is not, the token
     * lifetime of the `RememberMeAuthenticator` will be used.
     *
     * @uxon-property token_lifetime_seconds
     * @uxon-type integer
     *
     * @param int $seconds
     * @return AbstractAuthenticator
     */
    protected function setTokenLifetimeSeconds(int $seconds) : AbstractAuthenticator
    {
        $this->lifetime = $seconds;
        return $this;
    }
    
    /**
     *
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Security\AuthenticatorInterface::getTokenLifetime()
     */
    public function getTokenLifetime(AuthenticationTokenInterface $token) : ?int
    {
        return $this->lifetime;
    }
    
    /**
     *
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Security\AuthenticatorInterface::getTokenRefreshInterval()
     */
    public function getTokenRefreshInterval() : ?int
    {
        return $this->lifetimeRefreshInterval;
    }
    
    /**
     * Number of seconds after which the token lifetime will be extended.
     *
     * This option allows to extend the token while the user is active. Thus, the token would expire only
     * after a period of inactivity longer than `token_lifetime`. If the user is authenticated sooner, the
     * lifetime counter will be refreshed.
     *
     * If set to 0, the lifetime is concidere absolute. Thus, the user will be logged out after `token_lifetime`
     * regardless of his actual activity.
     *
     * @uxon-property token_refresh_interval
     * @uxon-type integer
     *
     * @param int $seconds
     * @return AbstractAuthenticator
     */
    protected function setTokenRefreshInterval(int $seconds) : AbstractAuthenticator
    {
        $this->lifetimeRefreshInterval = $seconds;
        return $this;
    }
    
    /**
     * Set TRUE to not show the login form of the authenticator even so it is enabled.
     * That could be needed if you need a login with username and password for a specific facade
     * but do not want the login mask to be shown for the users.
     *
     * @param bool $values
     * @return AbstractAuthenticator
     */
    protected function setHideLoginForm(bool $values) : AbstractAuthenticator
    {
        $this->hideLoginForm = $values;
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Security\AuthenticatorInterface::getHideLoginForm()
     */
    public function getHideLoginForm() : bool
    {
        return $this->hideLoginForm;
    }
    
    /**
     * Disable the authenticator, it won't be possible to login anymore using this authenticator and
     * it won't be shown in the login dialog.
     *
     * @param bool $values
     * @return AbstractAuthenticator
     */
    protected function setDisabled(bool $values) : AbstractAuthenticator
    {
        $this->disabled = $values;
        return $this;
    }
    
    /**
     *
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Security\AuthenticatorInterface::isDisabled()
     */
    public function isDisabled() : bool
    {
        return $this->disabled;
    }
    
    /**
     * Checks if the authenticator is flagged as disabled for the given username.
     * Throws exception if it is flagged as disabled.
     * 
     * If the stable external user id is known (e.g. the `oid` from Microsoft Entra ID), pass it as
     * `$authenticatorUserId`. The mappings are then checked in the same order, that is used to find
     * the user (see `getUserData()`):
     * 
     * 1. the mapping with this id - even if its username is outdated (e.g. renamed UPN)
     * 2. if there is none: the mappings with this username, that have no id yet
     * 
     * Mappings with a different id belong to other external accounts and are not checked.
     *
     * @param string $username
     * @param string|null $authenticatorUserId
     * @throws UserAuthenticatorDisabledException
     * @return AbstractAuthenticator
     */
    protected function checkAuthenticatorDisabledForUsername(string $username, ?string $authenticatorUserId = null) : AbstractAuthenticator
    {
        $authenticatorUserId = $this->normalizeAuthenticatorUserId($authenticatorUserId);
        if ($authenticatorUserId === null) {
            $dataSheet = $this->getAuthenticatorData($username);
        } else {
            // Step 1: the mapping with the external id
            $dataSheet = $this->createAuthenticatorDataSheet();
            $dataSheet->getFilters()->addConditionFromString('AUTHENTICATOR_USER_ID', $authenticatorUserId, ComparatorDataType::EQUALS);
            $dataSheet->dataRead();
            // Step 2: the mappings with the username, that have no id yet
            if ($dataSheet->isEmpty() === true) {
                $dataSheet = $this->createAuthenticatorDataSheet();
                $dataSheet->getFilters()
                    ->addConditionFromString('AUTHENTICATOR_USERNAME', $username, ComparatorDataType::EQUALS)
                    ->addConditionFromString('AUTHENTICATOR_USER_ID', EXF_LOGICAL_NULL, ComparatorDataType::EQUALS);
                $dataSheet->dataRead();
            }
        }
        if ($dataSheet->isEmpty() === true) {
            return $this;
        }
        foreach ($dataSheet->getRows() as $row) {
            if (BooleanDataType::cast($row['DISABLED_FLAG']) === true) {
                throw new UserAuthenticatorDisabledException($this, "Authentication failed. Authenticator '{$this->getName()}' disabled for username '$username'!");
            }
        }
        return $this;
    }
    
    /**
     * Returns a data sheet with the current user-authenticator configuration for the username AND this authenticator
     *
     * NOTE: the $username here refers to the username in the authenticator configuration, not
     * the user!
     *
     * @param string $username
     * @return DataSheetInterface
     */
    protected function getAuthenticatorData(string $username) : DataSheetInterface
    {
        if (null === ($this->userAuthData[$username] ?? null)) {
            $exface = $this->getWorkbench();
            $dataSheet = DataSheetFactory::createFromObjectIdOrAlias($exface, 'exface.Core.USER_AUTHENTICATOR');
            $dataSheet->getColumns()->addMultiple([
                'DISABLED_FLAG',
                'PROPERTIES_UXON',
                'AUTHENTICATOR_USER_ID'
            ]);
            $dataSheet->getFilters()
            ->addConditionFromString('AUTHENTICATOR_USERNAME', $username, ComparatorDataType::EQUALS)
            ->addConditionFromString('AUTHENTICATOR', $this->getId(), ComparatorDataType::EQUALS);
            $dataSheet->dataRead();
            $this->userAuthData[$username] = $dataSheet;
        }
        return $this->userAuthData[$username];
    }
    
    /**
     * Writes/Updates log for successful login for this authenticator and given user and username.
     * 
     * The log is the user-authenticator mapping (`exface.Core.USER_AUTHENTICATOR`) of THIS authenticator.
     * Other authentication methods of the same user are not touched.
     * 
     * If `$authenticatorUserId` is passed (e.g. the `oid` from Microsoft Entra ID), these rules apply:
     * 
     * - The mapping of the given user with this id is updated - even if the external username has changed
     * (e.g. renamed UPN). The new username is saved then and the old one is written to the log.
     * - Otherwise a mapping with this username and WITHOUT any id is taken over: the id is saved in it.
     * - Mappings with a different id belong to other external accounts. They are never touched - even
     * if they have the same username. A new mapping is created instead.
     * 
     * This matches the uniqueness rules of the mappings: a mapping with id is unique by
     * authenticator and id, a mapping without id is unique by authenticator and username.
     * 
     * Pass `null` if the authenticator does not know a stable external user id. The mapping is searched
     * by username only then and no id is saved.
     *
     * @param UserInterface $user
     * @param string $username
     * @param UxonObject|null $properties
     * @param string|null $authenticatorUserId
     * @return AbstractAuthenticator
     */
    protected function logSuccessfulAuthentication(UserInterface $user, string $username, UxonObject $properties = null, ?string $authenticatorUserId = null) : AbstractAuthenticator
    {
        $authenticatorUserId = $this->normalizeAuthenticatorUserId($authenticatorUserId);
        $row = [
            'USER' => $user->getUid(),
            'AUTHENTICATOR_USERNAME' => $username,
            'AUTHENTICATOR' => $this->getId(),
            'LAST_AUTHENTICATED_ON' => DateTimeDataType::now()
        ];
        if ($properties !== null) {
            $row['PROPERTIES_UXON'] = $properties->isEmpty() ? null : $properties->toJson();
        }
        if ($authenticatorUserId !== null) {
            $row['AUTHENTICATOR_USER_ID'] = $authenticatorUserId;
        }
        
        $dataSheet = $this->getAuthenticatorDataForLogin($user, $username, $authenticatorUserId);
        if ($dataSheet->isEmpty()) {
            $dataSheet->addRow($row);
            $dataSheet->dataCreate(false);
        } else {
            if ($authenticatorUserId !== null) {
                $this->logAuthenticatorUsernameChange($dataSheet, $username, $authenticatorUserId);
            }
            // Update the found mapping by its UID. Use a copy without filters, so that no other
            // mapping with the same username is changed.
            $updateSheet = $dataSheet->extractSystemColumns();
            $updateSheet->getFilters()->removeAll();
            foreach ($row as $col => $val) {
                $updateSheet->setCellValue($col, 0, $val);
            }
            $updateSheet->dataUpdate();
        }
        
        // Forget the cached mappings of this username - they have changed now
        unset($this->userAuthData[$username]);
        
        return $this;
    }
    
    /**
     * Returns the mapping of THIS authenticator to update after a successful login.
     * 
     * The returned data sheet has system columns and at most one row. If it is empty, a new mapping
     * must be created. The search order is:
     * 
     * 1. with an external user id: the mapping of the given user with this id
     * 2. with an external user id: the mapping with the username, that has no id yet
     * 3. without an external user id: the mapping with the username and no id, then the mapping
     * with the username of the given user
     * 
     * @param UserInterface $user
     * @param string $username
     * @param string|null $authenticatorUserId
     * @return DataSheetInterface
     */
    protected function getAuthenticatorDataForLogin(UserInterface $user, string $username, ?string $authenticatorUserId) : DataSheetInterface
    {
        if ($authenticatorUserId !== null) {
            // Step 1: search by external id. It is unique per authenticator, so there is at most one row.
            $dataSheet = $this->createAuthenticatorDataSheet();
            $dataSheet->getFilters()
                ->addConditionFromString('AUTHENTICATOR_USER_ID', $authenticatorUserId, ComparatorDataType::EQUALS)
                ->addConditionFromString('USER', $user->getUid(), ComparatorDataType::EQUALS);
            $dataSheet->dataRead();
            if (! $dataSheet->isEmpty()) {
                return $this->keepOneRow($dataSheet, 0);
            }
            
            // Step 2: search by username, but only mappings without id. Mappings with another id
            // belong to other external accounts.
            $dataSheet = $this->createAuthenticatorDataSheet();
            $dataSheet->getFilters()
                ->addConditionFromString('AUTHENTICATOR_USERNAME', $username, ComparatorDataType::EQUALS)
                ->addConditionFromString('AUTHENTICATOR_USER_ID', EXF_LOGICAL_NULL, ComparatorDataType::EQUALS);
            $dataSheet->dataRead();
            return $this->keepOneRow($dataSheet, 0);
        }
        
        // Step 3: no external id known - search by username only
        $dataSheet = $this->createAuthenticatorDataSheet();
        $dataSheet->getFilters()->addConditionFromString('AUTHENTICATOR_USERNAME', $username, ComparatorDataType::EQUALS);
        $dataSheet->dataRead();
        if ($dataSheet->isEmpty()) {
            return $dataSheet;
        }
        $rowIdx = null;
        foreach ($dataSheet->getRows() as $idx => $row) {
            // Prefer the mapping without id: it is the only one, that is unique by username
            if ($row['AUTHENTICATOR_USER_ID'] === null || $row['AUTHENTICATOR_USER_ID'] === '') {
                $rowIdx = $idx;
                break;
            }
            // Otherwise use a mapping of the same user. Never touch mappings of other users.
            if ($rowIdx === null && $row['USER'] === $user->getUid()) {
                $rowIdx = $idx;
            }
        }
        return $this->keepOneRow($dataSheet, $rowIdx);
    }
    
    /**
     * Returns an empty data sheet for the mappings of THIS authenticator with all columns needed to update them.
     * 
     * @return DataSheetInterface
     */
    protected function createAuthenticatorDataSheet() : DataSheetInterface
    {
        $dataSheet = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), 'exface.Core.USER_AUTHENTICATOR');
        $dataSheet->getColumns()->addFromSystemAttributes();
        $dataSheet->getColumns()->addMultiple([
            'USER',
            'AUTHENTICATOR_USERNAME',
            'DISABLED_FLAG',
            'PROPERTIES_UXON',
            'AUTHENTICATOR_USER_ID'
        ]);
        $dataSheet->getFilters()->addConditionFromString('AUTHENTICATOR', $this->getId(), ComparatorDataType::EQUALS);
        return $dataSheet;
    }
    
    /**
     * Removes all rows from the data sheet except the one with the given index.
     * 
     * Pass `null` to remove all rows.
     * 
     * @param DataSheetInterface $dataSheet
     * @param int|null $rowIdx
     * @return DataSheetInterface
     */
    private function keepOneRow(DataSheetInterface $dataSheet, ?int $rowIdx) : DataSheetInterface
    {
        $removeRowIdxs = array_diff(array_keys($dataSheet->getRows()), $rowIdx === null ? [] : [$rowIdx]);
        $dataSheet->removeRows($removeRowIdxs);
        return $dataSheet;
    }
    
    /**
     * Writes a log entry if the external username of a mapping changes.
     * 
     * This happens, if the user was renamed in the provider (e.g. new UPN in Microsoft Entra ID).
     * The mapping is found by the external user id then and gets the new username.
     * 
     * @param DataSheetInterface $dataSheet
     * @param string $username
     * @param string $authenticatorUserId
     * @return void
     */
    protected function logAuthenticatorUsernameChange(DataSheetInterface $dataSheet, string $username, string $authenticatorUserId) : void
    {
        $oldUsername = $dataSheet->getCellValue('AUTHENTICATOR_USERNAME', 0);
        if ($oldUsername === $username) {
            return;
        }
        // Forget cached mappings of the old name - it is not used by this mapping anymore
        unset($this->userAuthData[$oldUsername]);
        $this->getWorkbench()->getLogger()->info(
            'Authenticator "' . $this->getId() . '" renamed the mapping of external user id "' . $authenticatorUserId . '" from "' . $oldUsername . '" to "' . $username . '".',
            [
                'authenticator' => $this->getId(),
                'authenticator_user_id' => $authenticatorUserId,
                'old_authenticator_username' => $oldUsername,
                'new_authenticator_username' => $username
            ]
        );
    }
    
    /**
     * Returns the external user id trimmed or NULL if it is empty.
     * 
     * The case of the id is NOT changed. The core does not know the format of the id and some providers
     * use case-sensitive ids (e.g. the `sub` claim of OpenID Connect). Changing the case could turn two
     * different external accounts into the same id.
     * 
     * If the ids of a provider do not depend on case (e.g. GUIDs like the `oid` of Microsoft Entra ID),
     * the authenticator for this provider should bring them into one case before passing them here.
     * Database filters and unique keys might be case-sensitive, so such ids must always be saved and
     * searched in the same case.
     * 
     * @param string|null $authenticatorUserId
     * @return string|NULL
     */
    protected function normalizeAuthenticatorUserId(?string $authenticatorUserId) : ?string
    {
        if ($authenticatorUserId === null) {
            return null;
        }
        $authenticatorUserId = trim($authenticatorUserId);
        return $authenticatorUserId === '' ? null : $authenticatorUserId;
    }
    
    /**
     * Returns a data sheet with the workbench user (`exface.Core.USER`) for the given token.
     * 
     * The user is searched in this strict order. The next step is only used if the previous one
     * found nothing:
     * 
     * 1. by the stable external user id (`$authenticatorUserId`) in the mappings of this authenticator
     * 2. by the external username of the token in the mappings of this authenticator
     * 3. by the workbench username (`USERNAME`) - see `username_replace_characters`
     * 
     * There is no fallback if a step finds a disabled user or more than one user - the login fails then.
     * If the user is found by the workbench username although the external user id is known, he must
     * not be bound to another external account already (see `checkUserNotBoundToOtherAuthenticatorUserId()`).
     *
     * @param AuthenticationTokenInterface $token
     * @param string|null $authenticatorUserId
     * @throws UserNotFoundError
     * @throws UserDisabledError
     * @throws AuthenticationFailedError
     * @return DataSheetInterface
     */
    protected function getUserData(AuthenticationTokenInterface $token, ?string $authenticatorUserId = null) : DataSheetInterface
    {
        $authenticatorUserId = $this->normalizeAuthenticatorUserId($authenticatorUserId);
        $cacheKey = $token->getUsername() . '|' . ($authenticatorUserId ?? '');
        $userDataSheet = $this->userData[$cacheKey] ?? null;
        if ($userDataSheet === null) {
            // Step 1: search by external id
            $userUid = null;
            if ($authenticatorUserId !== null) {
                $userUid = $this->findUserUidInAuthenticatorData('AUTHENTICATOR_USER_ID', $authenticatorUserId);
            }
            // Step 2: search by external username. If the id is known, mappings with another id
            // belong to other external accounts and must not be used.
            if ($userUid === null) {
                $userUid = $this->findUserUidInAuthenticatorData('AUTHENTICATOR_USERNAME', $token->getUsername(), $authenticatorUserId !== null);
            }
            // If the id is known, but not found, check if the username was already used by another
            // external account. The warning is logged below.
            $usernameReusedWarning = null;
            if ($userUid === null && $authenticatorUserId !== null) {
                $usernameReusedWarning = $this->findUsernameReusedByOtherAuthenticatorUserId($token->getUsername(), $authenticatorUserId);
            }
            
            $userDataSheet = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), 'exface.Core.USER');
            $userDataSheet->getColumns()->addFromExpression('DISABLED_FLAG');
            if ($userUid !== null) {
                $userDataSheet->getFilters()->addConditionFromString($userDataSheet->getMetaObject()->getUidAttributeAlias(), $userUid, ComparatorDataType::EQUALS);
            } else {
                // Step 3: search by workbench username
                $userDataSheet->getFilters()->addConditionFromString('USERNAME', $this->getUsernameInWorkbench($token), ComparatorDataType::EQUALS);
            }
            $userDataSheet->dataRead();
            
            if ($userDataSheet->isEmpty()) {
                // No user found: the login will create a new user or fail - log the warning before
                $this->logUsernameReusedWarning($usernameReusedWarning, $cacheKey);
                throw new UserNotFoundError("No user found matching the username '{$token->getUsername()}'!");
            }
            if (BooleanDataType::cast($userDataSheet->getRow(0)['DISABLED_FLAG']) === true) {
                throw new UserDisabledError("User with the username '{$this->getUsernameInWorkbench($token)}' is disabled!");
            }
            // A user found by the workbench username (step 3) must not be bound to another external
            // account already - see checkUserNotBoundToOtherAuthenticatorUserId()
            if ($userUid === null && $authenticatorUserId !== null) {
                $this->checkUserNotBoundToOtherAuthenticatorUserId($userDataSheet->getRow(0)['UID'], $token->getUsername(), $authenticatorUserId);
            }
            // Only log the warning if the login continues. If the check above failed,
            // its error already explains the problem.
            $this->logUsernameReusedWarning($usernameReusedWarning, $cacheKey);
            $this->userData[$cacheKey] = $userDataSheet;
        }
        return $userDataSheet;
    }
    
    /**
     * Returns a warning if the external username is already used by mappings of THIS authenticator with another external user id.
     * 
     * These mappings belong to another external account - typically a former employee, whose username
     * was given to a successor. They are not used for the current login. Returns NULL if there are no
     * such mappings.
     * 
     * @param string $username
     * @param string $authenticatorUserId
     * @return UserAuthenticatorUsernameReusedWarning|NULL
     */
    protected function findUsernameReusedByOtherAuthenticatorUserId(string $username, string $authenticatorUserId) : ?UserAuthenticatorUsernameReusedWarning
    {
        $dataSheet = $this->createAuthenticatorDataSheet();
        $usernameCol = $dataSheet->getColumns()->addFromExpression('USER__USERNAME');
        $dataSheet->getFilters()
            ->addConditionFromString('AUTHENTICATOR_USERNAME', $username, ComparatorDataType::EQUALS)
            ->addConditionFromString('AUTHENTICATOR_USER_ID', EXF_LOGICAL_NULL, ComparatorDataType::EQUALS_NOT)
            ->addConditionFromString('AUTHENTICATOR_USER_ID', $authenticatorUserId, ComparatorDataType::EQUALS_NOT);
        $dataSheet->dataRead();
        if ($dataSheet->isEmpty() === true) {
            return null;
        }
        $otherIds = implode(', ', array_unique($dataSheet->getColumns()->get('AUTHENTICATOR_USER_ID')->getValues(false)));
        $otherUsers = implode(', ', array_unique($usernameCol->getValues(false)));
        return new UserAuthenticatorUsernameReusedWarning($this, 'The external username "' . $username . '" was already used by another external account (user id "' . $otherIds . '") in authenticator "' . $this->getId() . '". These mappings belong to the workbench user(s) "' . $otherUsers . '" and are not used for the login with the external user id "' . $authenticatorUserId . '". The login continues as for a new user. If this is the same person with a new account, remove the old mapping or empty its external user id.');
    }
    
    /**
     * Logs the given warning once per login (cache key) - `getUserData()` may be called multiple times per request.
     * 
     * @param UserAuthenticatorUsernameReusedWarning|null $warning
     * @param string $cacheKey
     * @return void
     */
    private function logUsernameReusedWarning(?UserAuthenticatorUsernameReusedWarning $warning, string $cacheKey) : void
    {
        if ($warning === null || ($this->loggedUsernameReusedWarnings[$cacheKey] ?? false) === true) {
            return;
        }
        $this->loggedUsernameReusedWarnings[$cacheKey] = true;
        $this->getWorkbench()->getLogger()->logException($warning, LoggerInterface::WARNING);
    }
    
    /**
     * Makes sure, that a user found by his workbench username is not bound to another external account.
     * 
     * If a user already has a mapping of THIS authenticator with an external user id, he belongs to
     * that external account. Another external account with a different id must not take him over just
     * because its username equals the workbench username. Typical example: an employee leaves the
     * company, and a successor gets the same (or the employee's former) email address/UPN. Without
     * this check, the successor would sign in as the former employee and get his roles.
     * 
     * If the same person really got a new external account (e.g. the account was deleted and created
     * again), an admin must remove the old mapping or empty its external user id.
     * 
     * @param string $userUid
     * @param string $username
     * @param string $authenticatorUserId
     * @throws UserAuthenticatorMismatchException
     * @return void
     */
    protected function checkUserNotBoundToOtherAuthenticatorUserId(string $userUid, string $username, string $authenticatorUserId) : void
    {
        $dataSheet = $this->createAuthenticatorDataSheet();
        $dataSheet->getFilters()
            ->addConditionFromString('USER', $userUid, ComparatorDataType::EQUALS)
            ->addConditionFromString('AUTHENTICATOR_USER_ID', EXF_LOGICAL_NULL, ComparatorDataType::EQUALS_NOT)
            ->addConditionFromString('AUTHENTICATOR_USER_ID', $authenticatorUserId, ComparatorDataType::EQUALS_NOT);
        $dataSheet->dataRead();
        if ($dataSheet->isEmpty() === true) {
            return;
        }
        $otherIds = implode(', ', array_unique($dataSheet->getColumns()->get('AUTHENTICATOR_USER_ID')->getValues(false)));
        throw new UserAuthenticatorMismatchException($this, 'Authentication failed: the workbench user matching "' . $username . '" is already bound to another external account (user id "' . $otherIds . '") in authenticator "' . $this->getId() . '". The external user id "' . $authenticatorUserId . '" is not allowed to take him over. If this is the same person with a new account, remove the old mapping or empty its external user id.');
    }
    
    /**
     * Looks for a user in the mappings of THIS authenticator, where the given attribute has the given value.
     * 
     * Returns the UID of the found user or NULL if no mapping matches. Mappings of other authenticators
     * are ignored. If the mappings point to more than one user, it is not clear who is logging in,
     * so the login fails.
     * 
     * Set `$onlyWithoutUserId` to only search mappings, that have no external user id yet.
     * 
     * @param string $attributeAlias
     * @param string $value
     * @param bool $onlyWithoutUserId
     * @throws UserAuthenticatorAmbiguousException
     * @return string|NULL
     */
    protected function findUserUidInAuthenticatorData(string $attributeAlias, string $value, bool $onlyWithoutUserId = false) : ?string
    {
        $dataSheet = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), 'exface.Core.USER_AUTHENTICATOR');
        $userCol = $dataSheet->getColumns()->addFromExpression('USER');
        $dataSheet->getFilters()
            ->addConditionFromString($attributeAlias, $value, ComparatorDataType::EQUALS)
            ->addConditionFromString('AUTHENTICATOR', $this->getId(), ComparatorDataType::EQUALS);
        if ($onlyWithoutUserId === true) {
            $dataSheet->getFilters()->addConditionFromString('AUTHENTICATOR_USER_ID', EXF_LOGICAL_NULL, ComparatorDataType::EQUALS);
        }
        $dataSheet->dataRead();
        
        $userUids = array_values(array_unique(array_filter($userCol->getValues(false))));
        switch (count($userUids)) {
            case 0:
                return null;
            case 1:
                return $userUids[0];
            default:
                throw new UserAuthenticatorAmbiguousException($this, 'Authentication failed: more than one user has the ' . $attributeAlias . ' "' . $value . '" in authenticator "' . $this->getId() . '"!');
        }
    }
    
    /**
     *
     * @param AuthenticationTokenInterface $token
     * @return string
     */
    protected function getUsernameInWorkbench(AuthenticationTokenInterface $token) : string
    {
        $username = $token->getUsername();
        foreach ($this->getUsernameReplaceCharacters() as $exp => $repl) {
            if (RegularExpressionDataType::isRegex($exp)) {
                $username = preg_replace($exp, $repl, $username);
            } else {
                $username = str_replace($exp, $repl, $username);
            }
        }
        return $username;
    }
    
    /**
     * Checks if a user with the username given in the token does already exist, if so returns true.
     *
     * Pass `$authenticatorUserId` if the authenticator knows the stable external id of the user -
     * the user is searched by this id first then. See `getUserData()` for the search order.
     *
     * @param AuthenticationTokenInterface $token
     * @param string|null $authenticatorUserId
     * @return bool
     */
    protected function userExists(AuthenticationTokenInterface $token, ?string $authenticatorUserId = null) : bool
    {
        try {
            $this->getUserData($token, $authenticatorUserId);
            return true;
        } catch (UserNotFoundError $e) {
            return false;
        }
    }
    
    /**
     * Returns a user matching the username in the token. Throws exception if no such user exists.
     *
     * Pass `$authenticatorUserId` if the authenticator knows the stable external id of the user -
     * the user is searched by this id first then. See `getUserData()` for the search order.
     *
     * @param AuthenticationTokenInterface $token
     * @param string|null $authenticatorUserId
     * @throws UserNotFoundError
     * @return UserInterface
     */
    protected function getUserFromToken(AuthenticationTokenInterface $token, ?string $authenticatorUserId = null) : UserInterface
    {
        $userDataSheet = $this->getUserData($token, $authenticatorUserId);
        $user = UserFactory::createFromUsernameOrUid($this->getWorkbench(), $userDataSheet->getRow(0)['UID']);
        return $user;
    }
    
    /**
     *
     * @return string[]
     */
    protected function getUsernameReplaceCharacters() : array
    {
        return $this->usernameReplaceChars;
    }
    
    /**
     * Characters or regular expressions to replace in the username from the authentication provider
     *
     * Examples:
     *
     * - `{"\/@.*\/": ""}` to extract the username from an email address (the part before `@`)
     *
     * @uxon-property username_replace_characters
     * @uxon-type object
     * @uxon-template {"string or regex": "replacement"}
     *
     * @param UxonObject $value
     * @return AbstractAuthenticator
     */
    protected function setUsernameReplaceCharacters(UxonObject $value) : AbstractAuthenticator
    {
        $this->usernameReplaceChars = $value->toArray();
        return $this;
    }
    
    /**
     *
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Security\AuthenticationProviderInterface::createLoginWidget()
     */
    public function createLoginWidget(iContainOtherWidgets $container) : iContainOtherWidgets
    {
        $loginForm = WidgetFactory::create($container->getPage(), 'Form', $container);
        $loginForm->setObjectAlias('exface.Core.LOGIN_DATA');
        $loginForm->setCaption($this->getName());
        try {
            $loginForm = $this->createLoginForm($loginForm);
        } catch (\Throwable $e) {
            if (! ($e instanceof ExceptionInterface)) {
                $e = new InternalError($e->getMessage(), null, $e);
            }
            $loginForm->addWidget(WidgetFactory::createFromUxonInParent($loginForm, new UxonObject([
                'widget_type' => 'Message',
                'type' => 'error',
                'text' => 'Failed to initialize authenticator "' . $this->getName() . '": see log ID "' . $e->getId() . '" for details!'
            ])));
            $this->getWorkbench()->getLogger()->logException($e);
        }
        if ($loginForm->isEmpty() === false) {
            $container->addForm($loginForm);
        }
        return $container;
    }
    
    /**
     *
     * @param Form $emptyForm
     * @return Form
     */
    protected function createLoginForm(Form $emptyForm) : Form
    {
        return $emptyForm;
    }
    
    /**
     *
     * @param AuthenticationTokenInterface $token
     * @return bool
     */
    protected function isSupportedFacade(AuthenticationTokenInterface $token) : bool
    {
        if (empty($this->onlyForFacades)) {
            return true;
        }
        
        if (null === $facade = $token->getFacade()) {
            return false;
        }
        
        foreach ($this->getOnlyForFacades() as $selector) {
            if ($facade->isExactly($selector)) {
                return true;
            }
        }
        return false;
    }
    
    /**
     *
     * @return array
     */
    protected function getOnlyForFacades() : array
    {
        return $this->onlyForFacades;
    }
    
    /**
     * Array of facade selectors (alias, path or class name), that are allowed to use this authenticator
     *
     * @uxon-property only_for_facades
     * @uxon-type metamodel:facade[]
     *
     * @param UxonObject $value
     * @return AbstractAuthenticator
     */
    protected function setOnlyForFacades($uxonOrArrayOfSelectors) : AbstractAuthenticator
    {
        switch (true) {
            case $uxonOrArrayOfSelectors instanceof UxonObject:
                $array = $uxonOrArrayOfSelectors->toArray();
                break;
            case is_array($uxonOrArrayOfSelectors):
                $array = $uxonOrArrayOfSelectors;
                break;
            default:
                throw new InvalidArgumentException('Invalid argument supplied for setOnlyForFacades() in ' . get_class($this) . ': expecting UXON or array, received ' . gettype($uxonOrArrayOfSelectors));
        }
        
        $this->onlyForFacades = $array;
        return $this;
    }
    
    /**
     *
     * @param UserInterface $user
     * @param AuthenticationTokenInterface $token
     */
    public function syncUserRoles(UserInterface $user, AuthenticationTokenInterface $token) : AuthenticatorInterface
    {
        if ($this->hasSyncRoles() === false) {
            return $this;
        }

        $logbook = new DataLogBook($this->getName());
        
        try {
            $transaction = $this->getWorkbench()->data()->startTransaction();
            
            // Get external roles the user should have according to the remote
            $externalRolesData = $this->getExternalRolesForUser($user, $token);
            $externalRoles = $externalRolesData->getRows();
            $externalRoleUids = array_column($externalRoles, 'USER_ROLE');
            $logbook->addDataSheet('External roles', $externalRolesData);
            $logbook->addLine('Received ' . $externalRolesData->countRows() . ' external roles');
            
            // Get current workbench user-role-relations, that were added by this authenticator previously
            $localRolesSheet = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), 'exface.Core.USER_ROLE_EXTERNAL');
            $localRolesCol = $localRolesSheet->getColumns()->addFromExpression('USER_ROLE__USER_ROLE_USERS__UID:LIST_DISTINCT');
            $keepManualRolesFlagCol = $localRolesSheet->getColumns()->addFromExpression('KEEP_MANUAL_ASSIGNMENTS_FLAG');
            // Filter: ext. roles, that have connections with this user
            $localRolesSheet->getFilters()->addConditionFromString('USER_ROLE__USER_ROLE_USERS__USER', $user->getUid(), ComparatorDataType::EQUALS);
            // AND ext. role belongs to this authenticator
            $localRolesSheet->getFilters()->addConditionFromString('AUTHENTICATOR', $this->getId(), ComparatorDataType::EQUALS);
            // AND ext. role is active
            $localRolesSheet->getFilters()->addConditionFromString('ACTIVE_FLAG', 1, ComparatorDataType::EQUALS);

            /* Example:
             * User 1 has Role1, Role2, Role3, Role 4
             * Role1 is a logical role (e.g. Admin)
             * Role2 is synced with authenticator 1 external role ExtRole1
             * Role3 is synced with authenticator 1 external role ExtRole2 BUT DISABLED!
             * Role4 is synced with authenticator 2
             * 
             * Cases:
             * 1. When syncing with authenticator 1, it provides ExtRole1 and ExtRole2
             *   - Nothing happens, the user keeps all local roles
             * 2. When syncing with authenticator 1, it provides ExtRole1 only
             *   - Nothing happens because the mapping to ExtRole2 is inactive, thus Role2 is
             *   basically concidered local-only
             * 3. When syncing with authenticator 1, it provides no roles at all
             *   - User loses Role1, but keeps all other roles - in particular Role2 because
             *   the ExtRole2 mapping is disabled
             * 4. The ExtRole2 mapping is set active and the user is synced with authenticator 1
             *   - User loses Role2 because it is now actively synced. 
             *   See more specific scenarios for local/manual roles below.
            */

            $logbook->addLine('Looking for local roles with the following filters: `' . $localRolesSheet->getFilters()->__toString() . '`');
            
            // Delete roles assigned by this sync previously
            $deleteSheet = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), 'exface.Core.USER_ROLE_USERS');
            $deleteCol = $deleteSheet->getColumns()->addFromUidAttribute();
            $deleteUids = [];
            $checkUids = [];
            $localRolesSheet->dataRead();
            $logbook->addDataSheet('Local rows', $localRolesSheet);
            $logbook->addLine('Found ' . $localRolesSheet->countRows() . ' local roles');

            /*
             * Scenarios for local/manually assigned roles:
             * a) Keep manual assignments:
             *    If local/manually assigned user roles are set to be kept with synchronization, the role is NOT added to $deleteSheet.
             *    Thereby the role will not be removed with the next synchronization even if the user does not have the matching external role.
             * b) Synchronize manual assignments:
             *    If local/manually assigned user roles are set to be synchronized aswell, the role is added to $deleteSheet to be deleted before synchronizing external roles.
             *    Thereby the role will only be kept if it can be synchronized with matching external roles.
             */
            foreach ($localRolesSheet->getRows() as $key => $row) {
                // if KEEP_MANUAL_ASSIGNMENTS_FLAG is set to 1, then add this role to checkUids for further checks below
                if ($keepManualRolesFlagCol->getValue($key) == 1) {
                    foreach ($localRolesCol->getAttribute()->explodeValueList($localRolesCol->getValue($key)) as $uid) {
                        $checkUids[] = $uid;
                    }
                }
                // if KEEP_MANUAL_ASSIGNMENTS_FLAG is set to 0, then delete the role no matter if its a local or external role
                else {
                    foreach ($localRolesCol->getAttribute()->explodeValueList($localRolesCol->getValue($key)) as $uid) {
                        $deleteUids[] = $uid;
                    }
                }
            }
            
            // Filter the roles in $checkUids by the AUTHENTICATOR_ID
            // a) if no AUTHENTICATOR_ID is set, then it is a local/manually assigned role. 
            // Then it should ONLY be added to $deleteUids if the role UID matches any role UID inside $externalRolesData. 
            // Otherwise it is kept instead of deleted.
            // Scenario 1:
            // "Role A" is set as a local/manually assigned role but "Role A" is not found in the external roles to be synchronized.
            // In this case the role is NOT added to $deleteUids to keep the role as a local/manually assigned role.
            // Scenario 2:
            // "Role B" is set as a  local/manually assigned role and "Role B" is also found in the external roles to be sychronized.
            // In this case the role is added to $deleteUids to overwrite the local/manually assigned role with the external synchronized role.
            // b) if AUTHENTICATOR_ID is equal to the current authenticator used, then it is an external role and it should be added to $deleteUids to be deleted.
            if (! empty($checkUids)) {
                $checkSheet = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), 'exface.Core.USER_ROLE_USERS');
                $checkSheet->getColumns()->addFromExpression('AUTHENTICATOR_ID');
                $checkSheet->getColumns()->addFromExpression('USER_ROLE');
                $checkCol = $checkSheet->getColumns()->addFromUidAttribute();
                $checkCol->setValues($checkUids);
                $checkSheet->getFilters()->addConditionFromColumnValues($checkCol);
                $checkSheet->getFilters()->addConditionFromValueArray('AUTHENTICATOR_ID', [$this->getId(), null]);
                $checkSheet->dataRead();     

                
                foreach ($checkSheet->getRows() as $internalRow) {
                    // see b) as described in the comment above
                if ($internalRow["AUTHENTICATOR_ID"] === $this->getId()) {
                        $deleteUids[] = $internalRow["UID"];
                    }
                // see a) as described in the comment above
                else if ($internalRow["AUTHENTICATOR_ID"] == null && in_array($internalRow["USER_ROLE"], $externalRoleUids)) {
                        $deleteUids[] = $internalRow["UID"];
                    }
                }
            }

            $deleteUids = array_unique($deleteUids);
            $deleteCol->setValues($deleteUids);
            $logbook->addDataSheet('Local roles to delete', $deleteSheet);
            if ($deleteSheet->countRows() !== 0) {
                $deleteSheet->dataDelete($transaction);
            }
            
            // Add roles matching the current external roles (see above) 
            $newRolesSheet = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), 'exface.Core.USER_ROLE_USERS');
            foreach ($externalRoles as $row) {
                if ($row['USER_ROLE'] !== null) {
                    $newRolesSheet->addRow([
                        'USER' => $user->getUid(),
                        'USER_ROLE' => $row['USER_ROLE'],
                        'AUTHENTICATOR_ID' => $this->getId()
                    ]);
                }
            }
            $logbook->addDataSheet('Local roles to add', $newRolesSheet);
            if($newRolesSheet->countRows() !== 0){
                $newRolesSheet->dataCreate(false, $transaction);
            }
            $this->getWorkbench()->getLogger()->notice('Authentication roles synced for user ' . $user->getUsername() . ' with authenticator ' . $this->getName(), [], $logbook);
            $transaction->commit();
        } catch (\Throwable $e) {
            // If roles cannot be synced, do not stop the authentication!
            $this->getWorkbench()->getLogger()->logException(new AuthenticationRuntimeError($this, 'Cannot sync roles for authenticator "' . $this->getId() . '": ' . $e->getMessage(), null, $e));
        }
        
        return $this;
    }

    /**
     * 
     * @return bool
     */
    protected function hasSyncRoles() : bool
    {
        return $this->hasSyncRolesWithDataSheet();
    }
    
    /**
     * Returns a data sheet of exface.Core.USER_ROLE_EXTERNAL, that the user should have according to the authentication provider
     * 
     * @param AuthenticationTokenInterface $token
     * @return DataSheetInterface
     */
    protected function getExternalRolesForUser(UserInterface $user, AuthenticationTokenInterface $token) : DataSheetInterface
    {
        // Read remote roles from the authenticator
        $currentRemoteRoleNames = $this->getExternalRolesFromRemote($user, $token);
        
        // Now read local external role mappings matching those remote roles
        $ds = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), 'exface.Core.USER_ROLE_EXTERNAL');
        $ds->getColumns()->addMultiple([
            'UID',
            'ALIAS',
            'NAME',
            'USER_ROLE'
        ]);
        if (empty($currentRemoteRoleNames)) {
            return $ds;
        }
        $ds->getFilters()->addConditionFromValueArray('ALIAS', $currentRemoteRoleNames);
        $ds->getFilters()->addConditionFromString('ACTIVE_FLAG', 1, ComparatorDataType::EQUALS);
        $ds->dataRead();
        return $ds;
    }
    
    /**
     * Reads the roles ids the user should have from the remote authentication provider.
     * 
     * These ids will later be matched against the ALIAS of the external role mappings in the metamodel
     * 
     * @param AuthenticationTokenInterface $token
     * @return string[]
     */
    protected function getExternalRolesFromRemote(UserInterface $user, AuthenticationTokenInterface $token) : array
    {
        $roleSyncUxon = $this->getSyncRolesWithDataSheetUxon();
        
        $uxonString = $roleSyncUxon->toJson();
        $phs = StringDataType::findPlaceholders($uxonString);
        $phVals = [];
        foreach ($phs as $ph) {
            $phVals[$ph] = $user->getAttribute($ph);
        }
        $uxonString = StringDataType::replacePlaceholders($uxonString, $phVals);
        $roleSyncUxon = UxonObject::fromJson($uxonString);
        
        if ($roleSyncUxon === null) {
            return [];
        }
        
        $dataSheet = DataSheetFactory::createFromUxon($this->getWorkbench(), $roleSyncUxon);
        $firstCol = $dataSheet->getColumns()->getFirst();
        $dataSheet->dataRead();
        return $firstCol->getValues();
    }
    
    /**
     * Define a data sheet to select roles assigned to the user to sync them with workbench roles.
     * 
     * If a data sheet is specified here, it will be read each time the user logs in. The user
     * roles assigned in the workbench will be overwritten with those read from this data sheet.
     * This will only be the case for roles assigned through the sync in this authenticator. Any
     * roles assigned explicitly in the workbench configuration will remain untouched. 
     * 
     * The role names returned by this data sheet will be matched agains the external roles
     * configuration for this authenticator.
     * 
     * The data sheet definition may contain placeholders. Any attribute of the `exface.Core.USER`
     * object is available: e.g. `USERNAME`, `EMAIL` as well as related attribute.
     * 
     * ## Example
     * 
     * ```
     *  {
     *     "class": "\\exface\\Core\\CommonLogic\\Security\\Authenticators\\SQLAuthenticator",
     *     "sync_roles_with_data_sheet": {
     *         "object_alias": "my.App.ROLE",
     *		   "columns": [
     *	           {
     *				  "attribute_alias": "Name"
     *			   }
     *			],
     *			"filters": {
     *				"operator": "AND",
     *				"conditions": [
     *					{
     *						"expression": "RELATION_TO__USER_TABLE",
     *						"comparator": "==",
     *						"value": "[#USERNAME#]"
     *					},
     *					{
     *						"expression": "ACTIVE_FLAG",
     *						"comparator": "==",
     *						"value": "1"
     *					}
     *				]
     *			}
     *		}
     *  },
     * 
     * ```
     *
     * @uxon-property sync_roles_with_data_sheet
     * @uxon-type \exface\Core\CommonLogic\DataSheets\DataSheet
     * @uxon-template {"object_alias": "", "columns": [{"attribute_alias": ""}]}
     *
     * @param UxonObject $uxonObject
     * @return AuthenticatorInterface
     */
    protected function setSyncRolesWithDataSheet(UxonObject $uxonObject) : AuthenticatorInterface
    {
        $this->syncRolesWithDataSheet = $uxonObject;
        return $this;
    }
    
    /**
     *
     * @return bool
     */
    protected function hasSyncRolesWithDataSheet() : bool
    {
        if($this->syncRolesWithDataSheet !== null) {
            return true;
        } else {
            return false;
        }
    }
    
    /**
     * 
     * @return UxonObject|NULL
     */
    protected function getSyncRolesWithDataSheetUxon() : ?UxonObject
    {
        return $this->syncRolesWithDataSheet;
    }
}