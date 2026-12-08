<?php
namespace exface\Core\CommonLogic\Queue;

use exface\Core\CommonLogic\Tasks\CliScriptTask;
use exface\Core\CommonLogic\Tasks\ResultMessageStream;
use exface\Core\CommonLogic\Tasks\ScheduledTask;
use exface\Core\CommonLogic\Debugger\LogBooks\MarkdownLogBook;
use exface\Core\CommonLogic\Traits\TranslatablePropertyTrait;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\CommonLogic\Security\CommandAllowList;
use exface\Core\CommonLogic\Security\Authorization\ConsoleCommandAuthorizationPoint;
use exface\Core\Exceptions\CliRuntimeException;
use exface\Core\Exceptions\Queues\QueueRuntimeError;
use exface\Core\Exceptions\Security\CommandAllowListConfigError;
use exface\Core\Facades\ConsoleFacade\CliCommandRunner;
use exface\Core\Interfaces\DataSheets\DataSheetInterface;
use exface\Core\Interfaces\Debug\LogBookInterface;
use exface\Core\Interfaces\Tasks\CliTaskInterface;
use exface\Core\Interfaces\Tasks\ResultInterface;
use exface\Core\Interfaces\Tasks\TaskInterface;
use exface\Core\Interfaces\Tasks\TimeoutingTaskInterface;

/**
 * Performs CLI command(s) from the task parameter `cmd` - similar to the WebConsoleFacade.
 * 
 * The `command_timeout` property sets the maximum number of seconds a CLI command is allowed to 
 * run before it is forcefully terminated. Without this limit, a command that hangs indefinitely 
 * — due to a deadlock, waiting for user input, or an unresponsive external service — would keep 
 * the PHP process alive forever and leave the queue item stuck in IN_PROGRESS state with no way 
 * to recover automatically. By enforcing a timeout, the process is killed cleanly.
 * 
 * Every command is checked against `allowed_commands` as a COMPLETE command before it runs - with the same
 * rules as the `Console` widget (see its documentation for all entry kinds). Shell syntax that could start
 * another command (`&`, `;`, `>`, `$( )`, backticks, etc.) is always rejected.
 * 
 * ## Example
 * 
 * A queue for BDT test runs: `Behat init` as a literal command, test runs with declared options and the
 * `--rerun` flag.
 * 
 * ```
 * {
 *     "command_timeout": 3600,
 *     "allowed_commands": [
 *         "vendor/bin/action axenox.BDT:Behat init",
 *         {
 *             "command": ["vendor/bin/action axenox.BDT:RunTest", "vendor/bin/action axenox.BDT:RunParallel"],
 *             "options": {"suite": "text", "tags": "text", "feature": "path"},
 *             "flags": ["rerun"]
 *         }
 *     ]
 * }
 * 
 * ```
 * 
 * @author Andrej Kabachnik
 *
 */
class CliTaskQueue extends SyncTaskQueue
{
    use TranslatablePropertyTrait;

    /**
     * Name of the environment variable carrying the timeout (in seconds) this queue will enforce on
     * the child command.
     *
     * WHY IT EXISTS: the queue kills a command that overruns $timeout via Symfony Process. A command
     * that wants to end itself cleanly BEFORE that hard kill - to finalize its own bookkeeping instead
     * of being cut off mid-work with no trace - needs to know the number. It cannot read the queue
     * config (it is a separate OS process) and putting the number on the command line would duplicate a
     * value this queue already computes, so the two would drift the first time either is edited. This
     * env var IS the enforced number, handed to the child as the single authoritative source.
     */
    public const ENV_TASK_TIMEOUT_SECONDS = 'EXFACE_TASK_TIMEOUT_SECONDS';

    private ?int $commandTimeout = null;
    private array $environmentVars = [];
    private array $environmentVarsInherit = [];
    private array $allowedCommandEntries = [];
    private ?CommandAllowList $commandAllowList = null;
    private ?QueueRuntimeError $allowListConfigError = null;
    private bool $allowChaining = false;
    private string $securityLevel = CommandAllowList::LEVEL_STANDARD;
    /**
     * Allow-list warnings already logged in this request, so queues instantiated repeatedly (e.g. by the queue
     * broker) do not log the same warning again.
     */
    private static array $loggedWarnings = [];
    private ?string $outputFolder = null;

    /**
     * Runs the queue's CLI command(s) from the task's `cmd` parameter and streams
     * the collected output into a ResultMessageStream.
     *
     * The `cmd` task parameter may hold a single command (string) or a list of
     * commands (array / UxonObject). This method normalizes it to an ordered list and
     * executes the commands one after another inside one and the same queue run - the
     * command list is iterated exactly once, so N commands do NOT cause N queue runs.
     *
     * The combined output is computed eagerly here and stored as a plain string on the
     * result. This is deliberate: the result message is read more than once downstream
     * (once in `onRunPerformTask()` to drain the stream, again in `saveResult()` when
     * the queue item is persisted). Storing a finished string instead of a lazy
     * generator guarantees the commands can never be re-executed by a second
     * `getMessage()` call.
     *
     * In addition to the in-memory result message, every chunk of output is written to
     * a live log file (when `output_folder` is configured) and flushed to the OS
     * immediately via fflush(). This is the key reliability feature: if the PHP process
     * is killed externally (php-fpm/web server timeout) before this method returns, the
     * partial Behat/CLI output up to that point is already persisted on disk, so the
     * reason a test got stuck can still be diagnosed even when the queue item remains
     * in IN_PROGRESS. The file handle is closed in a finally block, so it is released
     * even if an exception propagates out of the command loop.
     *
     *
     * @param TaskInterface $task
     * @param DataSheetInterface $queueItemData 
     * @param LogBookInterface|null $logBook
     * @return ResultInterface
     *
     * @throws \exface\Core\Exceptions\Queues\QueueRuntimeError
     *      if the `cmd` parameter is neither a string, array nor UxonObject, if a command
     *      is not completely covered by the configured `allowed_commands` (see assertCommandAllowed())
     *      or if `allowed_commands` is invalid.
     *
     * @see AbstractInternalTaskQueue::performTask()
     */
    protected function performTask(TaskInterface $task, DataSheetInterface $queueItemData, LogBookInterface $logBook = null) : ResultInterface
    {
        if ($task instanceof ScheduledTask) {
            $task = $task->getTaskToRun();
        }
        
        switch (true) {
            case $task instanceof CliScriptTask:
                $commands = $this->normalizeCommands($task->getCommands());
                break;
            
            case $task instanceof CliTaskInterface:
                $commands = [$task->getCliCommand()];
                break;
                
            // Backwards compatibility to the times when any task was OK
            default:
                $commands = $task->getParameter('cmd') ?? [];
        }
        $commands = $this->normalizeCommands($commands);

        $projectRoot = $this->getWorkbench()->getInstallationPath();
        $envVars = $this->buildEnvironmentVars();
        $intervalTimeout = ($task instanceof TimeoutingTaskInterface) ? $task->getTimeoutInterval() : null;
        if ($intervalTimeout !== null) {
            // Reference date required because month/year lengths vary
            $reference = new \DateTimeImmutable('@0');
            $timeout = (float) ($reference->add($intervalTimeout)->getTimestamp() - $reference->getTimestamp());
        } else {
            // Assigned in this branch too (not only via a ?? fallback below) so $timeout is always
            // defined - the previous version left it undefined on this path, emitting a notice.
            $timeout = (float) $this->getCommandTimeout();
        }

        // Hand the enforced timeout down to the child so a long-running command can end ITSELF cleanly
        // before this queue hard-kills it. Only when finite: a timeout of 0 means "no limit" and must
        // not be advertised to the child as a deadline. Normalized to a string so the child always
        // parses one consistent format.
        if ($timeout > 0) {
            $envVars[self::ENV_TASK_TIMEOUT_SECONDS] = (string) $timeout;
        }
        $ignoredExitCodes = ($task instanceof CliScriptTask) ? $task->getIgnoredExitCodes() : [];

        // Open a live output file so partial output survives even if the PHP process is
        // killed before performTask() returns (php-fpm/web server timeout). Returns null
        // when `output_folder` is not configured, in which case file logging is skipped.
        $logFile = $this->getOutputFilePath($task);
        $fh = null;
        if ($logFile !== null) {
            @mkdir(dirname($logFile), 0775, true);
            $fh = @fopen($logFile, 'a');
        }

        // Collected output of every command in execution order. Declared outside the
        // loop so output produced before a failing command is preserved instead of
        // being discarded when an exception propagates out of the loop.
        $allOutputs = [];

        // The queue passes in a living logbook it owns for this run. We build it up here -
        // one section per command with its output as a code block, plus the exception on
        // failure. Because it is the queue's own object, the queue persists it via
        // saveResult()/saveError() afterwards, even if this method throws - so there is no
        // need to write to the DB from here. Fall back to a fresh logbook if this method is
        // ever called directly without a queue-provided one.
        $logBook = $logBook ?? new MarkdownLogBook('CLI output');

        // Remembers the command currently being executed so the catch block below can
        // reference it (e.g. as the header of the CLI output tab), even if the failure
        // happens inside assertCommandAllowed() before any output was produced.
        $currentCommand = '';

        try {
            // Run every command one after another within this single queue run.
            foreach ($commands as $command) {
                $currentCommand = $command;
                $command = $this->assertCommandAllowed($command);
                $currentCommand = $command;

                // Start a new logbook section for this command.
                $logBook->addSection($command);

                if ($fh !== null) {
                    fwrite($fh, PHP_EOL . '=== ' . date('Y-m-d H:i:s') . ' START: ' . $command . ' ===' . PHP_EOL);
                    fflush($fh);
                }

                $commandOutput = '';
                try {
                    foreach (CliCommandRunner::runCliCommand($command, $envVars, $timeout, $projectRoot, false, $ignoredExitCodes) as $output) {
                        $allOutputs[] = $output;
                        $commandOutput .= $output;
                        if ($fh !== null) {
                            // Write each chunk and push it to the OS right away, so a process
                            // kill immediately afterwards cannot lose buffered output.
                            fwrite($fh, $output);
                            fflush($fh);
                        }
                    }
                } finally {
                    // Add the command output as a code block to its section - also when the
                    // command failed. The runner yields all output (incl. the "failed with
                    // exit code" line) before throwing, so without this finally the failing
                    // command's output would be missing from the logbook, leaving only the
                    // exception line. The outer catch adds the exception right after.
                    if (trim($commandOutput) !== '') {
                        $logBook->addCodeBlock(rtrim($commandOutput), 'bash');
                    }
                }

                if ($fh !== null) {
                    fwrite($fh, PHP_EOL . '=== ' . date('Y-m-d H:i:s') . ' END: ' . $command . ' ===' . PHP_EOL);
                    fflush($fh);
                }
            }
        } catch (\Throwable $e) {
            // Record the failure in the living logbook. The queue still holds this same
            // logbook instance and will persist it via saveError() once the exception
            // propagates - so the failed run shows its full output in the queue.
            $logBook->addException($e);

            // Re-throw as a CliRuntimeException that keeps the collected CLI output in its
            // own "CLI" tab instead of dumping it into the error message. This way the queue
            // item shows only the actual error in its message, while the full CLI/Behat
            // output stays readable in the CLI tab. We build a fresh exception (instead of
            // rethrowing $e) so it carries the output of ALL commands run so far ($allOutputs)
            // and the failing command - $e alone would only hold the last command's output.
            $exitCode = ($e instanceof CliRuntimeException) ? $e->getExitCode() : null;
            throw new CliRuntimeException($currentCommand, $allOutputs, $exitCode, $e->getMessage(), null, $e);
        } finally {
            // Always release the file handle, even if an exception propagates out of
            // the command loop above.
            if ($fh !== null) {
                fclose($fh);
            }
        }


        // Compute the message once and set it as a plain string so reading it again
        // downstream never triggers another execution of the commands.
        $result = new ResultMessageStream($task);
        $result->setMessage(implode(PHP_EOL, $allOutputs));

        return $result;
    }

    /**
     * Normalizes the `cmd` task parameter into a flat, ordered list of command strings.
     *
     * Extracted from performTask() because `cmd` may legitimately arrive as a string,
     * an array or a UxonObject, and the queue must treat all of these as a single
     * ordered list of commands to run sequentially in one run. Keeping the conversion
     * here makes performTask() read as "run this list" with no branching noise.
     *
     * @param mixed $commands
     * @throws QueueRuntimeError
     * @return string[]
     */
    protected function normalizeCommands($commands) : array
    {
        switch (true) {
            case is_string($commands):
                return [$commands];
            case $commands instanceof UxonObject:
                return $commands->toArray();
            case is_array($commands):
                return $commands;
            default:
                throw new QueueRuntimeError($this, 'Cannot get command from `cmd` parameter of queued task: expecting array or string, got ' . gettype($commands));
        }
    }

    /**
     * Returns authorized execution text using the same rules as the Console widget.
     *
     * Extracted from performTask() so the security check is separated from the
     * execution loop, can be reused and tested on its own, and so the loop body stays
     * focused on running commands. Rebuilding here prevents checking one string while
     * executing another. Throws if the command is not whitelisted.
     *
     * WHY THE CONFIGURATION ERROR IS THROWN HERE: this is the first moment the invalid allow-list
     * actually matters, so the failing task names the real cause instead of "not allowed".
     *
     * @param string $command
     * @throws QueueRuntimeError
     * @return string
     */
    protected function assertCommandAllowed(string $command) : string
    {
        $allowList = $this->getCommandAllowList();
        if ($this->allowListConfigError !== null) {
            throw $this->allowListConfigError;
        }
        $privilegeCheck = ConsoleCommandAuthorizationPoint::createPrivilegeCheck(
            $this->getWorkbench(),
            $command,
            'CLI queue "' . $this->getAliasWithNamespace() . '"'
        );
        $normalized = $allowList->normalizeCommand($command, $privilegeCheck);
        if ($normalized !== null) {
            return $normalized;
        }
        throw new QueueRuntimeError($this, 'Command "' . $command . '" not allowed in CLI queue "' . $this->getAliasWithNamespace() . '"!');
    }

    /**
     * Builds the absolute path of the live output file for the given task.
     *
     * The configured `output_folder` is ALWAYS treated as relative to the PHP current
     * working directory (getcwd()). This is intentional: the absolute installation path
     * may contain a deployment/release-specific folder name that cannot be known when
     * configuring the queue, so the user only provides the relative subfolder and cwd
     * is prepended at runtime.
     *
     * A unique, timestamped filename is generated per call so stuck items can be matched
     * against the queue item's ENQUEUED_ON time. Returns null when no output folder is
     * configured (file logging disabled).
     *
     * @param TaskInterface $task
     * @return string|null
     */
    protected function getOutputFilePath(TaskInterface $task) : ?string
    {
        $folder = $this->getOutputFolder();
        if ($folder === null || $folder === '') {
            return null; // file logging disabled
        }

        // Always resolve relative to the current working directory.
        $base = rtrim($this->getWorkbench()->getInstallationPath(), '/\\');
        $folder = $base . DIRECTORY_SEPARATOR . trim($folder, '/\\');

        $filename = 'cli_' . date('Ymd_His') . '_' . substr(md5(uniqid('', true)), 0, 8) . '.log';
        return $folder . DIRECTORY_SEPARATOR . $filename;
    }

    /**
     * Returns the configured output folder (relative to cwd) or null if disabled.
     *
     * @return string|null
     */
    public function getOutputFolder() : ?string
    {
        return $this->outputFolder;
    }

    /**
     * Folder to write live CLI/Behat output to, so it survives an external process kill.
     *
     * The path is always relative to the current working directory (cwd) at runtime.
     * Do NOT use an absolute path here, as the deployment/release directory is not known
     * in advance. Leave empty to disable file logging.
     *
     * @uxon-property output_folder
     * @uxon-type string
     *
     * @param string $path
     * @return CliTaskQueue
     */
    public function setOutputFolder(string $path) : CliTaskQueue
    {
        $this->outputFolder = $path;
        return $this;
    }

    /**
     * Returns the configured allowed_commands entries as written in the configuration.
     *
     * An invalid configuration is returned as well, so diagnostics show what was configured even though the
     * queue rejects every command (see getAllowedCommandsError()).
     *
     * @return array
     */
    public function getAllowedCommands() :array
    {
        return $this->allowedCommandEntries;
    }

    /**
     * Returns the configuration error of allowed_commands, or NULL if the list is valid.
     *
     * WHY: an invalid list must not break the queue broker (see setAllowedCommands()), but it must still be
     * visible before the first task fails - e.g. in queue diagnostics or tests.
     *
     * @return QueueRuntimeError|null
     */
    public function getAllowedCommandsError() : ?QueueRuntimeError
    {
        $this->getCommandAllowList();
        return $this->allowListConfigError;
    }

    /**
     * Compiles the allow-list on first use, so the result does not depend on the order of UXON properties.
     *
     * WHY AN INVALID LIST DOES NOT THROW HERE: the queue broker instantiates ALL queues, e.g. for the CleanUp
     * action or for routing any task. Throwing for a broken allow-list would break unrelated actions. The queue
     * instead denies every command and reports the configuration error when it is asked to run one of its own
     * commands (see assertCommandAllowed()).
     *
     * @return CommandAllowList
     */
    private function getCommandAllowList() : CommandAllowList
    {
        if ($this->commandAllowList === null) {
            try {
                $this->commandAllowList = new CommandAllowList($this->allowedCommandEntries, [], $this->allowChaining, $this->securityLevel);
                $this->allowListConfigError = null;
                // Configuration risks (e.g. catch-all regular expressions) do not block the queue, but are logged.
                foreach ($this->commandAllowList->getWarnings() as $warning) {
                    $message = 'CLI queue "' . $this->getAliasWithNamespace() . '": ' . $warning;
                    if (! isset(self::$loggedWarnings[$message])) {
                        self::$loggedWarnings[$message] = true;
                        $this->getWorkbench()->getLogger()->warning($message);
                    }
                }
            } catch (CommandAllowListConfigError $e) {
                // Fail closed for this queue only; other queues and actions keep working.
                $this->commandAllowList = new CommandAllowList([]);
                $this->allowListConfigError = new QueueRuntimeError(
                    $this,
                    'Invalid allowed_commands in CLI queue "' . $this->getAliasWithNamespace() . '": ' . $e->getMessage(),
                    null,
                    $e
                );
            }
        }
        return $this->commandAllowList;
    }

    /**
     * Commands this queue may run - each checked as a COMPLETE command. Same rules as the Console widget.
     * 
     * Entries can be literal commands (`git status`, `action my.App:Do [#ALIAS#]`), typed rules
     * (`{"command": "...", "arguments": "token", "options": {"name": "text"}}`) or regular expressions,
     * which are always applied as full matches. Commands that could start another command are always
     * rejected. A regex that allows any command is only available to users with privileged console
     * permissions (see `security_level`). An empty list denies every command.
     * 
     * If the list is invalid (e.g. a broken regular expression), the queue rejects all its commands and
     * every task reports the configuration error. Other queues keep working.
     * 
     * @uxon-property allowed_commands
     * @uxon-type array
     * @uxon-template ["", {"command": "", "options": {"": "text"}, "flags": [""]}]
     * 
     * @param UxonObject $uxon
     * @return CliTaskQueue
     */
    public function setAllowedCommands(UxonObject $uxon) : CliTaskQueue
    {
        $this->allowedCommandEntries = $uxon->toArray();
        $this->resetCommandAllowList();
        return $this;
    }

    /**
     * Set to TRUE to let privileged users chain allowed commands with `&&`, `||` and `|`.
     * 
     * Every part of the chain must be allowed on its own. The check runs in the request that hands the task to
     * this (synchronous) queue, so the current user is the one who triggered it - or the CLI user for scheduled
     * runs. Not available with `security_level` `strict`.
     * 
     * @uxon-property allow_chaining
     * @uxon-type boolean
     * @uxon-default false
     * 
     * @param bool $value
     * @return CliTaskQueue
     */
    public function setAllowChaining(bool $value) : CliTaskQueue
    {
        $this->allowChaining = $value;
        $this->resetCommandAllowList();
        return $this;
    }

    /**
     * How much this queue may allow: `standard` (default) or `strict`.
     * 
     * - `standard` - literal commands, commands with declared options and regular expressions. Users with
     * privileged console permissions may also use catch-all regular expressions and - with `allow_chaining` -
     * command chains.
     * - `strict` - literal commands and commands with declared options only. Regular expressions and
     * `allow_chaining` are configuration errors.
     * 
     * Who has privileged console permissions is defined by policies of the authorization point
     * "Privileged console commands" (by default: the SUPERUSER role).
     * 
     * @uxon-property security_level
     * @uxon-type [standard,strict]
     * @uxon-default standard
     * 
     * @param string $value
     * @return CliTaskQueue
     */
    public function setSecurityLevel(string $value) : CliTaskQueue
    {
        $this->securityLevel = mb_strtolower($value);
        $this->resetCommandAllowList();
        return $this;
    }

    /**
     * Forces the allow-list to be compiled again with the current settings on next use.
     *
     * @return void
     */
    private function resetCommandAllowList() : void
    {
        $this->commandAllowList = null;
        $this->allowListConfigError = null;
    }

    /**
     * Set timeout for the commands in seconds - 600 by default.
     *
     * @uxon-property command_timeout
     * @uxon-type integer
     * @uxon-default 600
     *
     * @param int $timeout
     * @return CliTaskQueue
     */
    public function setCommandTimeout(int $timeout) : CliTaskQueue
    {
        $this->commandTimeout = $timeout;
        return $this;
    }

    /**
     * Return the Timeout for the commands in seconds.
     * To deactivate timeout set it to '0'.
     *
     * @return int
     */
    public function getCommandTimeout() : int
    {
        return $this->commandTimeout ?? 600;
    }


    /**
     * Environment variables to be used when executing commands as key-value-pairs.
     *
     * Static formulas like `=User('username')` are supported in values.
     *
     * @uxon-property environment_vars
     * @uxon-type object
     * @uxon-template {"VAR_NAME": "value"}
     * @uxon-required true
     *
     * @param UxonObject $uxon
     * @return CliTaskQueue
     */
    public function setEnvironmentVars(UxonObject $uxon) : CliTaskQueue
    {
        foreach ($uxon->toArray() as $var => $val) {
            $this->environmentVars[$var] = $this->evaluatePropertyExpression($val);
        }
        return $this;
    }

    /**
     * Returns array of environment variables to be used executing the commands
     *
     * @return array
     */
    public function getEnvironmentVars() : array
    {
        return $this->environmentVars;
    }

    /**
     * Names of environment variables to inherit along with `environment_vars` defined manually.
     *
     * In addition to manually defined `environment_vars` your can use `environment_vars_inherit`
     * to list variables to fetch via `getenv()` and merge with `environment_vars` defined for
     * this widget. This is usefull to get user-specific variables like `APPDATA`, etc.
     *
     * @uxon-property environment_vars_inherit
     * @uxon-type array
     * @uxon-template [""]
     *
     * @param UxonObject $uxon
     * @return CliTaskQueue
     */
    public function setEnvironmentVarsInherit(UxonObject $uxon) :CliTaskQueue
    {
        $this->environmentVarsInherit = $uxon->toArray();
        return $this;
    }

    /**
     *
     * @return string[]
     */
    public function getEnvironmentVarsInherit() : array
    {
        return $this->environmentVarsInherit;
    }

    /**
     * @return array
     */
    protected function buildEnvironmentVars() : array
    {
        $envVars = [];
        if (! empty($inheritVars = $this->getEnvironmentVarsInherit())) {
            foreach (getenv() as $var => $val) {
                if (in_array($var, $inheritVars)) {
                    $envVars[$var] = $val;
                }
            }
        }
        $envVars = array_merge($envVars, $this->getEnvironmentVars());
        return $envVars;
    }
}