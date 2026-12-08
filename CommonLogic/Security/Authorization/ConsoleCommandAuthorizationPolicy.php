<?php
namespace exface\Core\CommonLogic\Security\Authorization;

use exface\Core\CommonLogic\Selectors\UserRoleSelector;
use exface\Core\CommonLogic\Traits\ImportUxonObjectTrait;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\DataTypes\PolicyEffectDataType;
use exface\Core\DataTypes\PolicyTargetDataType;
use exface\Core\Exceptions\Security\AuthorizationRuntimeError;
use exface\Core\Factories\PermissionFactory;
use exface\Core\Interfaces\Security\AuthenticationTokenInterface;
use exface\Core\Interfaces\Security\AuthorizationPolicyInterface;
use exface\Core\Interfaces\Security\PermissionInterface;
use exface\Core\Interfaces\UserImpersonationInterface;
use exface\Core\Interfaces\WorkbenchInterface;

/**
 * Policy granting (or denying) privileged console command permissions to a user role.
 *
 * Privileged permissions are catch-all regular expressions in `allowed_commands` and command chains in
 * consoles or CLI queues with `allow_chaining`. Select a user role as target to grant them to that role.
 * A policy without a user role applies to every user - use this only for DENY policies.
 */
class ConsoleCommandAuthorizationPolicy implements AuthorizationPolicyInterface
{
    use ImportUxonObjectTrait;

    private $workbench = null;

    private $name = '';

    private $userRoleSelector = null;

    private $conditionUxon = null;

    private $effect = null;

    /**
     * Creates the policy from its model data (targets and effect), like all Core policies.
     *
     * @param WorkbenchInterface $workbench
     * @param string $name
     * @param PolicyEffectDataType $effect
     * @param array $targets
     * @param UxonObject|null $conditionUxon
     */
    public function __construct(WorkbenchInterface $workbench, string $name, PolicyEffectDataType $effect, array $targets, UxonObject $conditionUxon = null)
    {
        $this->workbench = $workbench;
        $this->name = $name;
        if ($str = $targets[PolicyTargetDataType::USER_ROLE] ?? null) {
            $this->userRoleSelector = new UserRoleSelector($this->workbench, $str);
        }
        $this->conditionUxon = $conditionUxon;
        if ($conditionUxon !== null) {
            $this->importUxonObject($conditionUxon);
        }
        $this->effect = $effect;
    }

    /**
     *
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\iCanBeConvertedToUxon::exportUxonObject()
     */
    public function exportUxonObject()
    {
        return $this->conditionUxon ?? new UxonObject();
    }

    /**
     * Applies the policy effect if the user has the target role (or if no role is targeted).
     *
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Security\AuthorizationPolicyInterface::authorize()
     */
    public function authorize(UserImpersonationInterface $userOrToken = null) : PermissionInterface
    {
        try {
            if ($userOrToken instanceof AuthenticationTokenInterface) {
                $user = $this->workbench->getSecurity()->getUser($userOrToken);
            } else {
                $user = $userOrToken;
            }
            if ($this->userRoleSelector !== null && ($user === null || $user->hasRole($this->userRoleSelector) === false)) {
                return PermissionFactory::createNotApplicable($this, 'User role does not match');
            }
        } catch (\Throwable $e) {
            $this->workbench->getLogger()->logException(new AuthorizationRuntimeError('Indeterminate permission for policy "' . $this->getName() . '" due to error: ' . $e->getMessage(), null, $e));
            return PermissionFactory::createIndeterminate($e, $this->getEffect(), $this);
        }
        return PermissionFactory::createFromPolicyEffect($this->getEffect(), $this);
    }

    /**
     *
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Security\AuthorizationPolicyInterface::getEffect()
     */
    public function getEffect() : PolicyEffectDataType
    {
        return $this->effect;
    }

    /**
     *
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Security\AuthorizationPolicyInterface::getName()
     */
    public function getName() : ?string
    {
        return $this->name;
    }
}
