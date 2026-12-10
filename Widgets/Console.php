<?php
namespace exface\Core\Widgets;

use exface\Core\CommonLogic\UxonObject;
use exface\Core\CommonLogic\Security\CommandAllowList;
use exface\Core\CommonLogic\Security\Authorization\ConsoleCommandAuthorizationPoint;
use exface\Core\CommonLogic\Security\PrivilegedConsoleMode;
use exface\Core\Exceptions\Security\CommandAllowListConfigError;
use exface\Core\Exceptions\Widgets\WidgetConfigurationError;
use exface\Core\Widgets\Parts\ConsoleCommandPreset;
use exface\Core\Interfaces\Model\MetaAttributeInterface;
use exface\Core\CommonLogic\Filemanager;
use exface\Core\Exceptions\RuntimeException;
use exface\Core\CommonLogic\Traits\TranslatablePropertyTrait;
use exface\Core\Interfaces\DataSheets\DataSheetInterface;
use exface\Core\DataTypes\StringDataType;
use exface\Core\Interfaces\DataTypes\DataTypeInterface;

/**
 * Shows a command line terminal.
 * 
 * Every command - typed by the user, started from a preset or a start command - is checked against
 * `allowed_commands` as a COMPLETE command before it runs. Shell syntax that could start another command
 * (`&`, `;`, `>`, `$( )`, backticks, etc.) is always rejected. Start commands beginning with a fixed command
 * are allowed automatically. See `allowed_commands`, `allow_chaining` and `security_level` for details.
 * 
 * ## Examples
 * 
 * ### Console to run a single CLI action with an input-placeholder
 * 
 * The start command is allowed automatically, so no `allowed_commands` are needed. `[#ALIAS#]` only accepts
 * single words - a value like `exface.Core & whoami` is rejected.
 * 
 * ```
 *  {
 *      "widget_type": "Console",
 *      "disabled": true,
 *      "security_level": "strict",
 *      "command_placeholder_value_list_delimiter": ",",
 *      "start_commands": [
 *          "action axenox.PackageManager:InstallApp [#ALIAS#]"
 *      ],
 *      "working_directory_path": "vendor/bin"
 *  }
 * 
 * ```
 * 
 * ### Interactive Git console with command presets
 * 
 * Only literal commands, so the console can be `strict`: nobody can run anything else, superusers
 * included.
 * 
 * ```
 * {
 *  "widget_type": "Console",
 *  "security_level": "strict",
 *  "allowed_commands": [
 *      "cd [#DIRECTORY#]",
 *      "git status",
 *      "git commit -a -m \"[#MESSAGE#]\"",
 *      "git push",
 *      "git branch -a",
 *      "git checkout [#BRANCH#]"
 *  ],
 *  "start_commands": [
 *      "git status"
 *  ],
 *  "environment_vars": {
 *    "GIT_SSL_NO_VERIFY": true
 *  },
 *  "command_presets": [
 *      {
 *          "caption": "Commit/Push all",
 *          "hint": "Commits all local changes and pushes them to the current remote",
 *          "commands": [
 *              "git commit -a -m \"<Commit-Message>\"",
 *              "git push"
 *          ]
 *      },
 *      {
 *          "caption": "List branches",
 *          "commands": [
 *              "git branch -a"
 *          ]
 *      },
 *      {
 *          "caption": "Switch branch",
 *          "commands": [
 *              "git checkout <branch>"
 *          ]
 *      }
 *  ]
 * }
 * 
 * ```
 * 
 * ### Test runner console with declared options
 * 
 * All users may run tests with any combination of `--suite`, `--tags` and `--feature`. Values are put in
 * double quotes before the command runs, so `--tags="@A&&@B"` stays one value. Unknown options (e.g.
 * `--profile`) and absolute feature paths are rejected.
 * 
 * ```
 * {
 *  "widget_type": "Console",
 *  "allowed_commands": [
 *      {
 *          "command": "vendor/bin/action axenox.BDT:RunTest",
 *          "options": {"suite": "text", "tags": "text", "feature": "path"}
 *      },
 *      "vendor/bin/action axenox.BDT:Behat init"
 *  ]
 * }
 * 
 * ```
 * 
 * ### Console with command chains for privileged users
 * 
 * All users may run each command on its own. Privileged users may also combine them, e.g.
 * `git fetch && git status` or `git log --oneline | git status`, because every part of the chain is allowed
 * on its own. `git fetch && whoami` is rejected, because `whoami` is not allowed. `&` and `;` are never
 * accepted.
 * 
 * ```
 * {
 *  "widget_type": "Console",
 *  "allow_chaining": true,
 *  "allowed_commands": [
 *      "git fetch",
 *      "git status",
 *      "git log --oneline"
 *  ]
 * }
 * 
 * ```
 * 
 * ### Administrative console with full access for privileged users
 * 
 * All users may run `git status` and `git pull`. Users with privileged console permissions (by default: 
 * superusers, see authorization point "Privileged console commands") may run any command because of the
 * catch-all regular expression, and may chain commands with `&&`, `||` and `|` - after switching on
 * privileged mode (see below). Only `standard` consoles can do this.
 * 
 * ```
 * {
 *  "widget_type": "Console",
 *  "security_level": "standard",
 *  "allow_chaining": true,
 *  "allowed_commands": [
 *      "git status",
 *      "git pull",
 *      "/.+/"
 *  ]
 * }
 * 
 * ```
 * 
 * ## Privileged mode
 * 
 * Privileged permissions (catch-all regular expressions and command chains) are never active by default -
 * also not for users with the "Privileged console commands" policy. Such users see a "Privileged mode"
 * button in consoles, that have privileged permissions. When they click it, privileged mode is active for
 * this console only and for the time configured in `SECURITY.CONSOLE_PRIVILEGED_MODE.TIMEOUT_SECONDS` of the core config (15 minutes
 * by default). The console shows the remaining time. The mode can be switched off any time. Switching the
 * mode on and off, as well as every privileged command, is logged. `strict` consoles and consoles without
 * privileged permissions have no privileged mode.
 * 
 * @author Ralf Mulansky
 *
 */
class Console extends AbstractWidget
{
    use TranslatablePropertyTrait;

    /**
	 * Run the given console command
	 *
	 * @uxon-property run_command
	 *
	 * @var string
	 */
    const FUNCTION_RUN_COMMAND = 'run_command';
    
    private ?CommandAllowList $commandAllowList = null;
    private array $startCommandTemplates = [];
    private ?CommandAllowList $effectiveCommandAllowList = null;
    private bool $allowChaining = false;
    /**
     * Allow-list warnings already logged in this request (see importUxonObject()), so repeated widget instantiation
     * does not log the same warning again.
     */
    private static array $loggedWarnings = [];
    private string $securityLevel = CommandAllowList::LEVEL_STANDARD;
    
    private $workingDirectoryPath = null;
    
    private $startCommands = [];
    
    private $commandPresets = [];
    
    private $commandPresetsUxon = null;
    
    private $commandTimeout = 600;
    
    private $environmentVars = [];
    
    private $environmentVarsInherit = [];
    
    private $workingDirectorySubfolder = null;
    
    private $workingDirectoyAttributeAlias = '';
    
    private $commandPlaceholderValueListDelimiter = EXF_LIST_SEPARATOR;
    
    private $workingDirectoryCreate = null;
    
    /**
     * Returns the configured allowed_commands entries as written in the configuration.
     * 
     * @return array
     */
    public function getAllowedCommands() :array
    {
        return $this->getCommandAllowList()->getEntries();
    }
    
    /**
     * Commands the user may run - each one checked as a COMPLETE command, never as a substring.
     * 
     * Three kinds of entries can be mixed:
     * 
     * - **Literal command** (recommended for fixed commands), e.g. `git status` or `git checkout [#BRANCH#]`.
     * An unquoted `[#PLACEHOLDER#]` matches one word that cannot start with `-`. A placeholder written inside
     * double quotes (`--message="[#MESSAGE#]"`) also accepts text with spaces.
     * - **Command with declared options** (recommended for commands with variable options), e.g.
     * `{"command": "vendor/bin/action axenox.BDT:RunTest", "options": {"suite": "text", "tags": "text", "feature": "path"}}`.
     * Options are optional, order-free and unique (`--name=value`). `"flags": ["force"]` allows options without
     * a value (`--force`). Optional `"arguments": "token"` allows positional values. `"command"` may also be a
     * list of commands sharing the same options. `"options": {"*": "text"}` allows any option name - for
     * administrative consoles only. The form `--name value` (with a space) is not supported.
     * Value types: `token` (one word), `text` (quoted text incl. spaces and `& | ( )`), `path` (relative path).
     * Every value is put in double quotes before the command runs.
     * - **Regular expression** (for existing configurations), e.g. `/git (status|pull)/`. It is always applied
     * as a FULL match: `/whoami/` allows `whoami`, but not `whoami /all`. A regex that matches any command
     * (e.g. `/.+/`) is only available to users with privileged console permissions (see `security_level`).
     * Regular expressions are not available with `security_level` `strict`.
     * 
     * Whatever the entries say, commands that could start another command are rejected: `&`, `;`, `<`, `>`,
     * `( )`, `^` and single quotes outside of double quotes, as well as `$( )`, backticks, `\"`, line breaks
     * and unbalanced quotes anywhere. Chaining with `&&`, `||` and `|` is only possible with `allow_chaining`.
     * Variables (`%`, `$`, `!`) are only accepted where you wrote them into a literal command.
     * 
     * Start commands beginning with a fixed command are allowed automatically; start commands that are or
     * start with a placeholder (e.g. `[#command#]`) must be covered here. Values filled in from data never
     * grant permission. An empty list permits no commands.
     * 
     * ```json
     * [
     *     "git status",
     *     "git checkout [#BRANCH#]",
     *     {
     *         "command": "vendor/bin/action axenox.BDT:RunTest",
     *         "options": {"suite": "text", "tags": "text", "feature": "path"},
     *         "flags": ["rerun"]
     *     }
     * ]
     * 
     * ```
     * 
     * @uxon-property allowed_commands
     * @uxon-type array
     * @uxon-template ["", {"command": "", "options": {"": "text"}, "flags": [""]}]
     * 
     * @param UxonObject $uxon
     * @return Console
     */
    public function setAllowedCommands(UxonObject $uxon) : Console
    {
        try {
            $this->commandAllowList = new CommandAllowList($uxon->toArray());
        } catch (CommandAllowListConfigError $error) {
            throw new WidgetConfigurationError($this, $error->getMessage(), null, $error);
        }
        $this->effectiveCommandAllowList = null;
        return $this;
    }
    
    /**
     * Set to TRUE to let privileged users chain allowed commands with `&&`, `||` and `|`.
     * 
     * Every part of the chain must be allowed on its own. Other users can still run single commands.
     * `&` and `;` are never accepted, because cmd.exe and sh interpret them differently. Who is privileged
     * is defined by policies (see `security_level`). Not available with `security_level` `strict`.
     * 
     * ```json
     * {
     *     "allow_chaining": true,
     *     "allowed_commands": ["git fetch", "git status"]
     * }
     * 
     * ```
     * 
     * With this configuration, privileged users may run `git fetch && git status`.
     * 
     * @uxon-property allow_chaining
     * @uxon-type boolean
     * @uxon-default false
     * 
     * @param bool $value
     * @return Console
     */
    public function setAllowChaining(bool $value) : Console
    {
        $this->allowChaining = $value;
        $this->effectiveCommandAllowList = null;
        return $this;
    }
    
    /**
     * Returns TRUE if privileged users may chain allowed commands.
     * 
     * @return bool
     */
    public function getAllowChaining() : bool
    {
        return $this->allowChaining;
    }
    
    /**
     * How much this console may allow: `standard` (default) or `strict`.
     * 
     * - `standard` - literal commands, commands with declared options and regular expressions. Users with
     * privileged console permissions may also use catch-all regular expressions and - with `allow_chaining` -
     * command chains.
     * - `strict` - literal commands and commands with declared options only. Regular expressions and
     * `allow_chaining` are configuration errors, and nobody can chain commands. Use it for consoles that
     * must never run anything beyond their listed commands.
     * 
     * Who has privileged console permissions is defined by policies of the authorization point
     * "Privileged console commands" (by default: the SUPERUSER role).
     * 
     * @uxon-property security_level
     * @uxon-type [standard,strict]
     * @uxon-default standard
     * 
     * @param string $value
     * @return Console
     */
    public function setSecurityLevel(string $value) : Console
    {
        $this->securityLevel = mb_strtolower($value);
        $this->effectiveCommandAllowList = null;
        return $this;
    }
    
    /**
     * Returns the security level of this console (`standard` or `strict`).
     * 
     * @return string
     */
    public function getSecurityLevel() : string
    {
        return $this->securityLevel;
    }
    
    /**
     * Centralizes authorization so every caller requires a complete allowed command.
     * 
     * @param string $command
     * @throws RuntimeException
     * @return bool
     */
    public function isCommandAllowed(string $command) : bool
    {
        return $this->normalizeCommand($command) !== null;
    }
    
    /**
     * Exposes the checked execution text so facades never execute raw input.
     *
     * @param string $command
     * @return string|null Null means the command is not allowed.
     */
    public function normalizeCommand(string $command) : ?string
    {
        return $this->getCommandAllowList()->normalizeCommand($command, $this->buildPrivilegeCheck($command));
    }
    
    /**
     * Same as normalizeCommand(), but keeps the single commands of a chain apart.
     * 
     * WHY: the facade must treat the executable of every chain part separately (e.g. path separators).
     *
     * @param string $command
     * @return array|null list of ['operator' => NULL|string, 'command' => string]; NULL = not allowed
     */
    public function normalizeCommandSegments(string $command) : ?array
    {
        return $this->getCommandAllowList()->normalizeCommandSegments($command, $this->buildPrivilegeCheck($command));
    }
    
    /**
     * Lists the commands this console accepts, so a denied user learns what IS possible.
     * 
     * @return string[]
     */
    public function describeAllowedCommands() : array
    {
        return $this->getCommandAllowList()->describe();
    }
    
    /**
     * Builds the lazy privilege check for one command.
     * 
     * The workbench is only touched if a privileged permission is actually needed, so plain consoles keep
     * working without security services (e.g. in unit tests).
     * 
     * @param string $command
     * @return callable
     */
    protected function buildPrivilegeCheck(string $command) : callable
    {
        return function() use ($command) : bool {
            // Privileged permissions are only available while privileged mode is active for this console
            if (! $this->getPrivilegedMode()->isActive()) {
                return false;
            }
            $check = ConsoleCommandAuthorizationPoint::createPrivilegeCheck($this->getWorkbench(), $command, $this->getPrivilegedModeConsoleName());
            return $check();
        };
    }
    
    /**
     * Returns TRUE if this console has permissions, that are only available in privileged mode.
     * 
     * WHY: privileged mode is only offered where it makes a difference - in consoles with catch-all regular
     * expressions or `allow_chaining`. Elsewhere the button would only confuse users.
     * 
     * @return bool
     */
    public function hasPrivilegedPermissions() : bool
    {
        return $this->allowChaining === true || ! empty($this->getCommandAllowList()->getPrivilegedEntries());
    }
    
    /**
     * Returns TRUE if the current user may switch on privileged mode in this console.
     * 
     * WHY NOT THROW: used to decide, whether to show the privileged mode button. Anything that goes wrong
     * (e.g. the Core model with the authorization point not being installed yet) means "not available".
     * 
     * @return bool
     */
    public function isPrivilegedModeAvailable() : bool
    {
        if ($this->getSecurityLevel() === CommandAllowList::LEVEL_STRICT || ! $this->hasPrivilegedPermissions()) {
            return false;
        }
        try {
            $security = $this->getWorkbench()->getSecurity();
            if ($security->getAuthenticatedToken()->isAnonymous()) {
                return false;
            }
            $point = $security->getAuthorizationPoint(ConsoleCommandAuthorizationPoint::class);
            return ($point instanceof ConsoleCommandAuthorizationPoint) && $point->isPrivileged('privileged mode of ' . $this->getPrivilegedModeConsoleName());
        } catch (\Throwable $e) {
            $this->getWorkbench()->getLogger()->logException($e);
            return false;
        }
    }
    
    /**
     * Returns the privileged mode of this console for the current user.
     * 
     * The mode is identified by the page and the widget id - the same way the web console facade finds the
     * console for every command.
     * 
     * @return PrivilegedConsoleMode
     */
    public function getPrivilegedMode() : PrivilegedConsoleMode
    {
        $page = $this->getPage();
        return new PrivilegedConsoleMode(
            $this->getWorkbench(),
            ($page->getUid() ?? $page->getAliasWithNamespace()) . '|' . $this->getId(),
            $this->getPrivilegedModeConsoleName()
        );
    }
    
    /**
     * Returns TRUE if the command would be allowed in privileged mode, but is not allowed now.
     * 
     * WHY: lets the facade tell the user to switch on privileged mode instead of only rejecting the command.
     * Nothing is executed here.
     * 
     * @param string $command
     * @return bool
     */
    public function isCommandAllowedInPrivilegedMode(string $command) : bool
    {
        if (! $this->isPrivilegedModeAvailable() || $this->getPrivilegedMode()->isActive()) {
            return false;
        }
        return $this->getCommandAllowList()->normalizeCommandSegments($command, function() { return true; }) !== null;
    }
    
    /**
     * Returns a human-readable name of this console for log messages.
     *
     * Includes the page, because widget ids alone are not unique across pages.
     *
     * @return string
     */
    protected function getPrivilegedModeConsoleName() : string
    {
        return 'Console widget "' . $this->getId() . '" on page "' . $this->getPage()->getAliasWithNamespace() . '"';
    }

    /**
     * Imports the UXON and validates the command allow-list right away.
     *
     * WHY: the allow-list is compiled lazily, because `allowed_commands`, `start_commands`, `allow_chaining`
     * and `security_level` can come in any order. Without this check, a broken configuration (e.g. a regular
     * expression in a `strict` console) would only show up when the first command is checked. Validating here
     * shows the configuration error when the page or dialog with the console is loaded. Configuration risks
     * (e.g. catch-all regular expressions) are logged as warnings - once per request for each console.
     *
     * WHY FAIL THE WHOLE WIDGET: an invalid `allowed_commands` is a configuration error like an unknown UXON
     * property, which also stops the page from loading. A console that renders but silently denies everything
     * would hide the problem from the designer, and a `strict` console must never run with a configuration it
     * cannot guarantee. CLI queues behave differently on purpose: they are instantiated for unrelated actions
     * (e.g. CleanUp), so they fail closed per queue instead (see CliTaskQueue::getCommandAllowList()).
     *
     * {@inheritDoc}
     * @see \exface\Core\Widgets\AbstractWidget::importUxonObject()
     */
    public function importUxonObject(UxonObject $uxon)
    {
        $result = parent::importUxonObject($uxon);
        foreach ($this->getCommandAllowList()->getWarnings() as $warning) {
            $message = 'Console widget "' . $this->getId() . '": ' . $warning;
            if (! isset(self::$loggedWarnings[$message])) {
                self::$loggedWarnings[$message] = true;
                $this->getWorkbench()->getLogger()->warning($message);
            }
        }
        return $result;
    }

    /**
     * Combines explicit permissions with configured start command templates, regardless of UXON property order.
     *
     * Keeps an unconfigured console fail-closed without requiring workbench services.
     *
     * @throws WidgetConfigurationError
     * @return CommandAllowList
     */
    private function getCommandAllowList() : CommandAllowList
    {
        if ($this->effectiveCommandAllowList === null) {
            $explicit = $this->commandAllowList === null ? [] : $this->commandAllowList->getEntries();
            try {
                $this->effectiveCommandAllowList = new CommandAllowList($explicit, $this->startCommandTemplates, $this->allowChaining, $this->securityLevel);
            } catch (CommandAllowListConfigError $e) {
                throw new WidgetConfigurationError($this, $e->getMessage(), null, $e);
            }
        }
        return $this->effectiveCommandAllowList;
    }
    
    /**
     * Builds the working directory path for the console relative to the installation folder.
     * 
     * @param string $pathRelativeToSubfolder
     * @return string
     */
    protected function buildWorkingDirectoryPath(string $pathRelativeToSubfolder) : string
    {
        $baseFolder = $this->getWorkbench()->filemanager()->getPathToBaseFolder();
        $workingFolder = Filemanager::pathJoin([$this->getWorkingDirectorySubfolder() ?? '', $pathRelativeToSubfolder]);
        if (is_dir($workingPath = Filemanager::pathJoin([$baseFolder, $workingFolder])) === false) {
            if (! $this->getWorkingDirectoryCreate()) {
                throw new RuntimeException('Working Directory is not a folder!');
            }
            if (mkdir($workingPath) === false) {
                throw new RuntimeException('Working Directory is not a folder!');
            }            
        }
        return $workingFolder;
    }
    
    /**
     * Sets a path to the working directory for the console relative to the installation folder.
     *
     * @uxon-property working_directory_path
     * @uxon-type string
     *
     * @param string $pathRelativeToSubfolder
     * @return Console
     */
    public function setWorkingDirectoryPath(string $pathRelativeToSubfolder) : Console
    {
        $this->workingDirectoryPath = $pathRelativeToSubfolder;
        return $this;
    }
    
    /**
     * Returns the path to the working directory of the console terminal relative to the installation folder.
     *
     * @return string
     */
    public function getWorkingDirectoryPath() : string
    {
        if ($this->workingDirectoryPath !== null) {
            return $this->buildWorkingDirectoryPath($this->workingDirectoryPath);
        }
        
        if ($this->isWorkingDirectoryBoundToAttribute() === true) {
            $prefillData = $this->getPrefillData();
            if ($prefillData && $col = $prefillData->getColumns()->getByAttribute($this->getWorkingDirectoryAttribute())) {
                $path = $col->getCellValue(0);
                return $this->buildWorkingDirectoryPath($path);
            }
        }
        return $this->buildWorkingDirectoryPath('');
    } 
    
    /**
     * Returns path between the installation folder and the path in working_directory_path or working_directory_attribute_alias.
     * 
     * @return string
     */
    protected function getWorkingDirectorySubfolder() : string
    {
        return $this->workingDirectorySubfolder ?? '';
    }
    
    /**
     * Path between the installation folder and the path in working_directory_path or working_directory_attribute_alias.
     *
     * E.g. `vendor` if you use folder paths relative to the vendor folder.
     *
     * @uxon-property working_directory_subfolder
     * @uxon-type string
     * @uxon-default ''
     *
     * @param string $pathRelativeToInstallationBase
     * @return Console
     */
    public function setWorkingDirectorySubfolder(string $pathRelativeToInstallationBase) : Console
    {
        $this->workingDirectorySubfolder = $pathRelativeToInstallationBase;
        return $this;
    }
    
    /**
     * Returns array of commands to be performed when widget is loaded
     * 
     * @return array
     */
    public function getStartCommands() : array
    {
        return $this->startCommands;    
    }

    /**
     * Set array of commands to be performed when the widget is loaded.
     * 
     * Start commands that begin with a fixed command (e.g. `action my.App:Action [#ALIAS#]`) are allowed
     * automatically - with the same strict placeholder rules as `allowed_commands`. Start commands that are or
     * start with a placeholder (e.g. `[#command#]`) are not: cover them in `allowed_commands`.
     * 
     * @uxon-property start_commands
     * @uxon-type array
     * @uxon-template [""]
     * 
     * WHY TEMPLATES ARE KEPT SEPARATELY: doPrefill() replaces the start commands with values from data.
     * Only the configured templates may grant permission, never data-produced commands.
     * 
     * @param UxonObject $uxon
     * @return Console
     */
    public function setStartCommands(UxonObject $uxon) : Console
    {
        $commands = $uxon->toArray();
        $this->startCommands = $commands;
        $this->startCommandTemplates = $commands;
        $this->effectiveCommandAllowList = null;
        return $this;
    }
    
    /**
     * Add command presets - buttons or menu items, that perform a predefined set of commands.
     * 
     * Each preset has caption, hint, visibilty and a set of commands, it performs. The commands
     * may include palceholders (e.g. `<message>`). If so, the user will be asked to provide
     * values for every placeholder once the preset is activated.
     * 
     * Captions and hints support static formulas like `=TRANSLATE()`.
     * 
     * Example:
     * 
     * ```
     * [
     *  {
     *      "caption": "Commit all",
     *      "hint": "Performs a git commit for all current changes with a default message",
     *      "visibility": "promoted",
     *      "commands": [
     *          "git add --all",
     *          "git commit -a -m \"<Commit-Message>\" --author \"[#=Concatenate(User('LAST_NAME'), ' ', User('FIRST_NAME'), '<', User('EMAIL'), '>')#]\""
     *      ]
     *  },
     *  {
     *      "caption": "=TRANSLATE('my.App', 'BTN_SHOW_CHANGES')",
     *      "hint": "=TRANSLATE('my.App', 'BTN_SHOW_CHANGES_HINT')",
     *      "commands": [
     *          "git status"
     *      ]
     *  }
     * ]
     * 
     * ```
     * 
     * @uxon-property command_presets
     * @uxon-type \exface\Core\Widgets\Parts\ConsoleCommandPreset[]
     * @uxon-template [{"caption": "", "hint": "", "commands": [""]}]
     * 
     * @param UxonObject $uxon
     * @return Console
     */
    public function setCommandPresets(UxonObject $uxon) : Console
    {
        $this->commandPresetsUxon = $uxon;
        $this->commandPresets = [];
        return $this;
    }
    
    /**
     * Return array containing command presets, that perform a predefined set of commands
     * 
     * @return ConsoleCommandPreset[]
     */
    public function getCommandPresets() : array
    {
        if (empty($this->commandPresets) && $this->commandPresetsUxon !== null) {
            foreach ($this->commandPresetsUxon as $presetUxon) {
                $preset = new ConsoleCommandPreset($this);
                $preset->importUxonObject($presetUxon);
                $this->commandPresets[] = $preset;
            }
        }
        return $this->commandPresets;
    }
    
    /**
     * Check if widget has command presets
     * 
     * @return bool
     */
    public function hasCommandPresets() : bool
    {
        return empty($this->commandPresets) === false || ($this->commandPresetsUxon !== null && $this->commandPresetsUxon->isEmpty() === false);
    }
        
    /**
     * Set timeout for the commands in seconds.
     * Default is 600.
     * 
     * @uxon-property command_timeout
     * @uxon-type integer
     * @uxon-default 600
     * 
     * @param string $timeout
     * @return Console
     */
    public function setCommandTimeout(string $timeout) : Console
    {
        $this->commandTimeout = floatval($timeout);
        return $this;
    }
    
    /**
     * Return the Timeout for the commands in seconds.
     * To deactivate timeout set it to '0.0'.
     * 
     * @return float
     */
    public function getCommandTimeout() : float
    {
        return $this->commandTimeout;
    }
    
    
    /**
     * Environment variables to be used when executing commands as key-value-pairs.
     * 
     * Static formulas like `=User('username')` are supported in values.
     * 
     * @uxon-property environment_vars
     * @uxon-type object
     * @uxon-template {"VAR_NAME": "value"}
     * 
     * @param UxonObject $uxon
     * @return Console
     */
    public function setEnvironmentVars(UxonObject $uxon) : Console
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
     * @return Console
     */
    public function setEnvironmentVarsInherit(UxonObject $uxon) : Console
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
     *
     * @return string
     */
    protected function getWorkingDirectoryAttributeAlias() : string
    {
        return $this->workingDirectoryAttributeAlias;
    }
    
    /**
     *
     * @return bool
     */
    protected function isWorkingDirectoryBoundToAttribute() : bool
    {
        return $this->workingDirectoryAttributeAlias !== null;
    }
    
    /**
     * 
     * @return MetaAttributeInterface
     */
    protected function getWorkingDirectoryAttribute() : MetaAttributeInterface
    {
        return $this->getMetaObject()->getAttribute($this->getWorkingDirectoryAttributeAlias());
    }
    
    /**
     * Alias of the attribute, that holds the relative path from the installation folder to the working directory.
     *
     * @uxon-property working_directory_attribute_alias
     * @uxon-type metamodel:attribute
     *
     * @param string $value
     * @return Console
     */
    public function setWorkingDirectoryAttributeAlias(string $value) : Console
    {
        $this->workingDirectoryAttributeAlias = $value;
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Widgets\AbstractWidget::doPrefill()
     */
    protected function doPrefill(DataSheetInterface $dataSheet)
    {
        $phs = [];
        $cmds = $this->getStartCommands();
        foreach ($cmds as $nr => $cmd) {
            $phs = StringDataType::findPlaceholders($cmd);
            $phvals = [];
            foreach ($phs as $ph) {
                if ($col = $dataSheet->getColumns()->get($ph)) {
                    $vals = [];
                    foreach ($col->getValues(false) as $val) {
                        $vals[] = $this->escapeCommandPlaceholderValue($val, $col->getDataType());
                    }
                    $phvals[$ph] = implode($this->getCommandPlaceholderValueListDelimiter(), $vals);
                }
            }
            $cmds[$nr] = StringDataType::replacePlaceholders($cmd, $phvals);
        }
        // Prefilled commands are data: store them without touching the permission templates.
        $this->startCommands = $cmds;
    }
    
    /**
     * Prepares a prefill value for use inside a start command - which means: leaves it exactly as it is.
     * 
     * WHY NO JSON ENCODING: the value is put into the start_commands ARRAY via setStartCommands() and the
     * facade encodes that array to JSON itself (see EuiConsole::buildJs()). Encoding the value here as well
     * encoded it twice: every backslash and slash came out doubled/escaped (`vendor\/bin\/action`) and every
     * double quote as `\"`. That went unnoticed while values had no quotes, because Windows accepts `\/` as
     * a separator, and broke as soon as a recorded command carried a quoted value such as
     * `--tags="@A&&@B"` - without the quotes cmd reads `&&` as a command separator.
     * This is a deliberate no-op hook for subclasses. The $type parameter is intentionally
     * unused: escaping belongs to the facade's JSON encoding and the allow-list's validated
     * shell rebuilding, not to the prefill value's data type.
     * 
     * @param string $value
     * @param DataTypeInterface $type
     * @return string
     */
    protected function escapeCommandPlaceholderValue(string $value, DataTypeInterface $type) : string
    {
        return $value;
    }
    
    /**
     * Change delimiter used to concatennate placeholder values if input has multiple rows.
     * 
     * @uxon-property command_placeholder_value_list_delimiter
     * @uxon-type string
     * @uxon-default ,
     * 
     * @param string $string
     * @return Console
     */
    public function setCommandPlaceholderValueListDelimiter(string $string) : Console
    {
        $this->commandPlaceholderValueListDelimiter = $string;
        return $this;
    }
    
    /**
     * Set to FALSE to produce an error if the `working_directory_path` does not exist.
     * 
     * @uxon-property working_directory_create
     * @uxon-type boolean
     * @uxon-default true
     * 
     * @param string $trueOrFalse
     * @return Console
     */
    public function setWorkingDirectoryCreate (string $trueOrFalse) : Console
    {
        $this->workingDirectoryCreate = $trueOrFalse;
        return $this;
    }
    
    protected function getWorkingDirectoryCreate() : bool
    {
        return $this->workingDirectoryCreate ?: false;
    }

    /**
     * 
     * @return string
     */
    protected function getCommandPlaceholderValueListDelimiter() : string
    {
        return $this->commandPlaceholderValueListDelimiter;
    }
}