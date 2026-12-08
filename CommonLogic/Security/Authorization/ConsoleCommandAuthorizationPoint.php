<?php
namespace exface\Core\CommonLogic\Security\Authorization;

use exface\Core\CommonLogic\UxonObject;
use exface\Core\DataTypes\PolicyEffectDataType;
use exface\Core\Interfaces\Exceptions\AuthorizationExceptionInterface;
use exface\Core\Interfaces\Security\AuthorizationPointInterface;
use exface\Core\Interfaces\UserImpersonationInterface;
use exface\Core\Interfaces\WorkbenchInterface;

/**
 * Decides which users may use privileged permissions of Console widgets.
 *
 * Privileged permissions are:
 *
 * - regular expressions in `allowed_commands` that match any command (catch-all patterns like `/.+/`),
 * - command chains with `&&`, `||` and `|` in consoles with `allow_chaining`.
 *
 * CLI task queues never use these permissions: they often run without an interactive user (e.g. from the
 * scheduler), so catch-all entries are configuration errors there and chaining is not supported.
 *
 * Everything else a console allows is available to every user who can use it - this
 * authorization point only grants the additional, risky permissions. Core ships a policy permitting
 * them for the `exface.Core.SUPERUSER` role. Add policies for other roles if needed.
 *
 * The default effect is DENY: if no policy permits, the user is not privileged. Disabling this
 * authorization point removes all privileged permissions - it does not grant them to everyone.
 *
 * WHY A SEPARATE AUTHORIZATION POINT: "may this user run arbitrary or chained shell commands?" is a
 * different question than page, action or CLI facade access. A dedicated point lets admins manage it
 * with the regular policy editor instead of a role list in every console configuration.
 *
 * @method ConsoleCommandAuthorizationPolicy[] getPolicies()
 */
class ConsoleCommandAuthorizationPoint extends AbstractAuthorizationPoint
{
    /**
     * Nothing to listen to: consoles ask this point explicitly when a privileged permission is needed.
     *
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\Security\Authorization\AbstractAuthorizationPoint::register()
     */
    protected function register() : AuthorizationPointInterface
    {
        return $this;
    }

    /**
     * Throws an access-denied error unless a policy permits privileged command permissions for the user.
     *
     * @param string|null $command the command the privilege is needed for (used in messages and logs)
     * @param UserImpersonationInterface|null $userOrToken defaults to the currently authenticated user
     * @throws AuthorizationExceptionInterface
     * @return string|null
     */
    public function authorize(string $command = null, UserImpersonationInterface $userOrToken = null) : ?string
    {
        if ($userOrToken === null) {
            $userOrToken = $this->getWorkbench()->getSecurity()->getAuthenticatedToken();
        }
        $this->evaluatePermissions($this->evaluatePolicies($userOrToken), $userOrToken, $command ?? '');
        return $command;
    }

    /**
     * Returns TRUE if a policy permits privileged command permissions for the user - never throws for denials.
     *
     * WHY FAIL CLOSED WHEN DISABLED: for other authorization points "disabled" means "allow everything". Here that
     * would hand arbitrary shell access to every console user, so a disabled point grants no privileges at all.
     *
     * @param string $command
     * @param UserImpersonationInterface|null $userOrToken
     * @return bool
     */
    public function isPrivileged(string $command, UserImpersonationInterface $userOrToken = null) : bool
    {
        if ($this->isDisabled()) {
            return false;
        }
        try {
            $this->authorize($command, $userOrToken);
            return true;
        } catch (AuthorizationExceptionInterface $e) {
            return false;
        }
    }

    /**
     * Creates the privilege check that Console widgets pass to CommandAllowList::normalizeCommand().
     *
     * The returned callable is evaluated lazily - only if a catch-all rule or a command chain is about to be used.
     * It grants nothing to anonymous users and nothing if this authorization point is not available (e.g. the
     * Core model with this point is not installed yet). Every granted use is logged as a notice with the user,
     * the console and the command.
     *
     * WHY HERE AND NOT IN CommandAllowList: the allow-list only parses and matches commands and needs no workbench
     * services. Deciding who is privileged is the job of this authorization point.
     *
     * @param WorkbenchInterface $workbench
     * @param string $command the command being authorized (for the log)
     * @param string $source human-readable name of the console (for the log)
     * @return callable returning bool
     */
    public static function createPrivilegeCheck(WorkbenchInterface $workbench, string $command, string $source) : callable
    {
        return function() use ($workbench, $command, $source) : bool {
            try {
                $point = $workbench->getSecurity()->getAuthorizationPoint(ConsoleCommandAuthorizationPoint::class);
            } catch (\Throwable $e) {
                // E.g. the Core model with this authorization point is not installed yet: grant no privileges.
                $workbench->getLogger()->logException($e);
                return false;
            }
            $user = $workbench->getSecurity()->getAuthenticatedUser();
            if ($user->isAnonymous() || ! ($point instanceof ConsoleCommandAuthorizationPoint) || ! $point->isPrivileged($command)) {
                return false;
            }
            $workbench->getLogger()->notice('Privileged command permission used by "' . $user->getUsername() . '" in ' . $source . ': ' . $command);
            return true;
        };
    }

    /**
     *
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Security\AuthorizationPointInterface::addPolicy()
     */
    public function addPolicy(array $targets, PolicyEffectDataType $effect, string $name = '', UxonObject $condition = null) : AuthorizationPointInterface
    {
        $this->addPolicyInstance(new ConsoleCommandAuthorizationPolicy($this->getWorkbench(), $name, $effect, $targets, $condition));
        return $this;
    }

    /**
     * Evaluates every policy of this point for the given user.
     *
     * @param UserImpersonationInterface $userOrToken
     * @return \Generator
     */
    protected function evaluatePolicies(UserImpersonationInterface $userOrToken) : \Generator
    {
        foreach ($this->getPolicies($userOrToken) as $policy) {
            yield $policy->authorize($userOrToken);
        }
    }

    /**
     *
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\Security\Authorization\AbstractAuthorizationPoint::getResourceName()
     */
    protected function getResourceName($resource) : string
    {
        return "privileged console command \"{$resource}\"";
    }
}
