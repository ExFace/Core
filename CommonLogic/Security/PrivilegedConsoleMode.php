<?php
namespace exface\Core\CommonLogic\Security;

use exface\Core\Exceptions\RuntimeException;
use exface\Core\Interfaces\WorkbenchInterface;

/**
 * Privileged mode of one console for the current user: switched on, switched off, timed out.
 *
 * Privileged permissions of a console (catch-all `allowed_commands` entries and command chains) are only
 * available while this mode is active - also for users with the "Privileged console commands" policy.
 * The policy only allows to switch the mode on (see ConsoleCommandAuthorizationPoint).
 *
 * WHY A MODE AND NOT THE POLICY ALONE: with permanently active permissions a privileged user can run an
 * unintended command in the wrong console by mistake, and a stolen or unattended session immediately
 * grants broad shell access. The mode is
 *
 * - per console - other consoles stay in normal mode,
 * - per user - it ends if another user logs in in the same session,
 * - temporary - it ends after `SECURITY.CONSOLE_PRIVILEGED_MODE.TIMEOUT_SECONDS`,
 * - only switched on explicitly by the user.
 *
 * The state is stored in the server-side session. The client only displays it.
 */
class PrivilegedConsoleMode
{
    const CONFIG_TIMEOUT = 'SECURITY.CONSOLE_PRIVILEGED_MODE.TIMEOUT_SECONDS';

    const SESSION_NAMESPACE = 'console_privileged_mode';

    private WorkbenchInterface $workbench;

    private string $consoleKey;

    private string $consoleName;

    /**
     * @param WorkbenchInterface $workbench
     * @param string $consoleKey unique for the console widget (e.g. page and widget id)
     * @param string $consoleName human-readable name of the console (for the log)
     */
    public function __construct(WorkbenchInterface $workbench, string $consoleKey, string $consoleName)
    {
        $this->workbench = $workbench;
        $this->consoleKey = $consoleKey;
        $this->consoleName = $consoleName;
    }

    /**
     * Switches the mode on for the current user for the configured timeout.
     *
     * Switching it on again while active restarts the timeout. The caller is responsible for checking the
     * policy before!
     *
     * @throws RuntimeException if nobody is logged in
     * @return PrivilegedConsoleMode
     */
    public function activate() : PrivilegedConsoleMode
    {
        $username = $this->getCurrentUsername();
        if ($username === null) {
            throw new RuntimeException('Cannot switch on privileged console mode: nobody is logged in!');
        }
        $timeout = $this->getTimeoutSeconds();
        $this->getSession()->setVariable($this->getSessionVarName(), [
            'username' => $username,
            'expires' => time() + $timeout
        ], self::SESSION_NAMESPACE);
        $this->workbench->getLogger()->notice('Privileged console mode switched ON by "' . $username . '" in ' . $this->consoleName . ' for ' . $timeout . ' seconds');
        return $this;
    }

    /**
     * Switches the mode off - e.g. if the user does not need it anymore.
     *
     * @return PrivilegedConsoleMode
     */
    public function deactivate() : PrivilegedConsoleMode
    {
        if ($this->getRecord() !== null) {
            $this->getSession()->unsetVariable($this->getSessionVarName(), self::SESSION_NAMESPACE);
            $this->workbench->getLogger()->notice('Privileged console mode switched OFF by "' . ($this->getCurrentUsername() ?? 'anonymous') . '" in ' . $this->consoleName);
        }
        return $this;
    }

    /**
     * Returns TRUE if the mode is active for the current user. Ends a timed-out mode.
     *
     * @return bool
     */
    public function isActive() : bool
    {
        return $this->getSecondsLeft() > 0;
    }

    /**
     * Returns the seconds until the mode ends or 0 if it is not active.
     *
     * WHY HERE AND NOT IN THE CLIENT: the client only shows a countdown. Whether the mode is still
     * active is always decided here, so a manipulated client cannot extend it.
     *
     * @return int
     */
    public function getSecondsLeft() : int
    {
        $record = $this->getRecord();
        // Never switched on (or already ended) in this session
        if ($record === null) {
            return 0;
        }
        $username = $this->getCurrentUsername();
        $left = (int) ($record['expires'] ?? 0) - time();
        switch (true) {
            // Another user (or nobody) is logged in now: the mode belonged to the previous user
            case $username === null || ($record['username'] ?? null) !== $username:
                $reason = 'user changed';
                break;
            // The configured time is over
            case $left <= 0:
                $reason = 'timeout';
                break;
            // Still active for the current user
            default:
                return $left;
        }
        // End the mode for good, so it cannot come back (e.g. if the previous user logs in again)
        $this->getSession()->unsetVariable($this->getSessionVarName(), self::SESSION_NAMESPACE);
        $this->workbench->getLogger()->notice('Privileged console mode of "' . ($record['username'] ?? '') . '" ended in ' . $this->consoleName . ': ' . $reason);
        return 0;
    }

    /**
     * Returns the duration of the mode from the configuration.
     *
     * WHY CONFIG: each installation decides itself, how long privileged mode may stay active. The default
     * is defined in the Core config (System.config.json). Values below 1 second are raised to 1 second.
     *
     * @return int
     */
    public function getTimeoutSeconds() : int
    {
        return max((int) $this->workbench->getConfig()->getOption(self::CONFIG_TIMEOUT), 1);
    }

    /**
     * Reads the mode of this console from the session.
     *
     * The record contains the user, who switched the mode on, and the end time (`username`, `expires`).
     * It is NULL if the mode was never switched on or has already ended.
     *
     * @return array|null
     */
    protected function getRecord() : ?array
    {
        $record = $this->getSession()->getVariable($this->getSessionVarName(), self::SESSION_NAMESPACE);
        return is_array($record) ? $record : null;
    }

    /**
     * Returns the name of the session variable for this console.
     *
     * The console key (page and widget id) is hashed to get a short name without special characters.
     *
     * @return string
     */
    protected function getSessionVarName() : string
    {
        return md5($this->consoleKey);
    }

    /**
     * Returns the username of the currently authenticated user or NULL for anonymous users.
     *
     * The mode is bound to this username, so it does not pass to another user in the same session.
     *
     * @return string|null
     */
    protected function getCurrentUsername() : ?string
    {
        $token = $this->workbench->getSecurity()->getAuthenticatedToken();
        if ($token->isAnonymous() || $token->getUsername() === null || $token->getUsername() === '') {
            return null;
        }
        return $token->getUsername();
    }

    /**
     * Returns the session scope, that stores the mode.
     *
     * WHY THE SESSION: it is kept on the server, so the client can only display the mode, but never fake or
     * extend it. It also ends together with the session (logout, session timeout).
     *
     * @return \exface\Core\CommonLogic\Contexts\Scopes\SessionContextScope
     */
    protected function getSession()
    {
        return $this->workbench->getContext()->getScopeSession();
    }
}
