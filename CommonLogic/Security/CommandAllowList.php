<?php
namespace exface\Core\CommonLogic\Security;

use exface\Core\CommonLogic\UxonObject;
use exface\Core\DataTypes\FilePathDataType;
use exface\Core\DataTypes\StringDataType;
use exface\Core\Exceptions\RuntimeException;
use exface\Core\Exceptions\Security\CommandAllowListConfigError;

/**
 * Shares complete-command authorization and safe value quoting between all CLI callers (Console widget, CLI queue).
 *
 * WHY THIS CLASS EXISTS: the allow-lists used to be checked with an unanchored preg_match() per configured
 * regex. Any command that merely CONTAINED an allowed command passed, so "<allowed> & <anything>" reached the
 * shell. This class replaces that check with three layers:
 *
 * 1. A shell-syntax guard: every command is tokenized before any rule is consulted. Operators outside double
 *    quotes are detected; chaining is only possible where it was enabled explicitly and only with `&&`, `||`
 *    and `|`. Redirection, command substitution, grouping and quoting tricks that cmd.exe and sh would read
 *    differently are always rejected. Variable expansion (`%`, `$`, `!`) is only accepted where a designer
 *    wrote it into a literal command - regex rules and typed values never accept it.
 * 2. Rules for each single command: literal specs with placeholders, typed "command + declared options"
 *    rules and - for backwards compatibility - regular expressions, which are always applied as FULL matches.
 * 3. Privileges: rules that allow any command (catch-all regexes) and command chaining need a privileged
 *    user, decided by the policies of the ConsoleCommandAuthorizationPoint. The caller supplies the check as
 *    a callable, so this class stays free of workbench services and the check only runs when needed.
 *
 * Security levels: `standard` (default) supports all of the above. `strict` accepts only literal commands and
 * typed rules - no regular expressions (hence no catch-alls) and no chaining, not even for privileged users.
 *
 * Execution uses a shell line (cmd.exe or sh), not an argument vector. The value alphabets are designed for
 * values enclosed in double quotes in both shells; typed values are rebuilt with quotes only after validation,
 * so shell operators inside values remain data.
 */
class CommandAllowList
{
    /**
     * Operators that may join commands when chaining is enabled. They behave the same in cmd.exe and sh.
     * `&` (background in sh, sequence in cmd) and `;` (no separator in cmd) are deliberately not supported.
     */
    const CHAIN_OPERATORS = ['&&', '||', '|'];

    /**
     * Literal commands, typed rules and regular expressions; privileged users may use catch-alls and chains.
     */
    const LEVEL_STANDARD = 'standard';

    /**
     * Literal commands and typed rules only - no regular expressions and no chaining for anyone.
     */
    const LEVEL_STRICT = 'strict';

    /**
     * Characters that are always forbidden outside double quotes: redirection, grouping, sequencing that
     * differs between shells and the escape characters of cmd (^) and sh (').
     */
    const FORBIDDEN_UNQUOTED_CHARS = '&;<>()^\'';

    /**
     * Characters that are forbidden everywhere - even inside double quotes: command substitution in sh.
     */
    const FORBIDDEN_CHARS = '`';

    /**
     * Characters shells expand even inside double quotes: %VAR% and !VAR! in cmd.exe, $VAR and ${VAR} in sh.
     *
     * Commands containing them are only accepted by literal rules, where they can only come from the fixed text
     * the designer wrote (placeholders exclude them). Regex rules never accept them, because a regex like
     * `/echo .+/` would otherwise let any user print or inject environment variables. Typed values exclude
     * them through their alphabets.
     */
    const EXPANSION_CHARS = '%$!';

    /**
     * Probe commands no legitimate, specific rule would match. A regex matching any of them is treated as
     * catch-all. They start with different kinds of characters, so broad character classes such as
     * `[a-y].*` are detected as well. This is a heuristic: whether a regex matches "everything" cannot be
     * decided in general, so obscure patterns may still slip through - prefer literal and typed rules.
     */
    const CATCH_ALL_PROBES = [
        'zz9-unlikely-probe-command',
        'aq7-unlikely-probe-command',
        'mx4-unlikely-probe-command --flag=value arg',
        'QX8-UNLIKELY-PROBE-COMMAND',
        '7qx-unlikely-probe-command',
        '_qx-unlikely-probe-command',
        '.qx-unlikely-probe-command',
        'qx unlikely probe command'
    ];

    /**
     * Characters of a placeholder value outside quotes: one shell-safe token.
     */
    const PLACEHOLDER_UNQUOTED = '(?!-)[^\s\x00-\x1F\x7F&;|<>`$()\'"\\\\^%!*?\[\]{}~]+';

    /**
     * Characters of a placeholder value inside double quotes in a template ("[#NAME#]"): text with spaces.
     */
    const PLACEHOLDER_QUOTED = '[^"%$`\\\\!^\p{Cc}]*';

    private array $rules = [];

    private array $entries;

    private bool $allowChaining;

    private string $securityLevel;

    private array $warnings = [];

    /**
     * Compiles configuration once, so every check uses patterns built by Core.
     *
     * WHY START COMMAND TEMPLATES: a console that only defines start_commands (e.g. the app repair
     * console "action axenox.PackageManager:InstallApp [#ALIAS#]") must keep working without a second
     * copy of the same command in allowed_commands. The original vulnerability was not this auto-allow
     * itself but placeholders compiled to ".*" and start commands that consist of a placeholder only,
     * where row data defines the whole command. Templates are therefore compiled with the strict
     * literal-spec rules and only if they start with literal text. Templates must be the configured
     * values, never prefilled ones.
     *
     * @param array $entries explicitly configured allowed_commands
     * @param array $startCommandTemplates configured start_commands BEFORE prefill
     * @param bool $allowChaining TRUE to accept `&&`, `||` and `|` between allowed commands (privileged)
     * @param string $securityLevel LEVEL_STANDARD or LEVEL_STRICT
     * @throws CommandAllowListConfigError
     */
    public function __construct(array $entries, array $startCommandTemplates = [], bool $allowChaining = false, string $securityLevel = self::LEVEL_STANDARD)
    {
        if ($securityLevel !== self::LEVEL_STANDARD && $securityLevel !== self::LEVEL_STRICT) {
            throw new CommandAllowListConfigError('Invalid security_level "' . $securityLevel . '": expected "' . self::LEVEL_STANDARD . '" or "' . self::LEVEL_STRICT . '".');
        }
        // A strict console promises that nothing beyond its listed commands can ever run - chains included.
        if ($securityLevel === self::LEVEL_STRICT && $allowChaining === true) {
            throw new CommandAllowListConfigError('allow_chaining is not available with security_level "' . self::LEVEL_STRICT . '".');
        }
        $this->entries = $entries;
        $this->allowChaining = $allowChaining;
        $this->securityLevel = $securityLevel;
        foreach ($entries as $entry) {
            if (is_string($entry)) {
                // Legacy regex entries keep working, but only as full matches built by Core.
                $regex = $this->parseRegexEntry($entry);
                // Regexes cannot be parsed into a fixed command shape, so strict consoles do not accept them.
                if ($regex !== null && $this->securityLevel === self::LEVEL_STRICT) {
                    throw new CommandAllowListConfigError('Invalid allowed_commands entry "' . $entry . '": regular expressions are not allowed with security_level "' . self::LEVEL_STRICT . '". Use literal commands or typed rules.');
                }
                if ($regex !== null) {
                    $this->addRegexRule($entry, $regex['delimiter'], $regex['body'], $regex['modifiers']);
                } else {
                    $this->addLiteralRule($entry);
                }
                continue;
            }
            // UXON and programmatic arrays must share the same strict configuration checks.
            if ($entry instanceof UxonObject) {
                $entry = $entry->toArray();
            }
            $this->addTypedRule($entry);
        }
        foreach ($startCommandTemplates as $template) {
            // Empty template lines run nothing, so they need no permission and must not break the page.
            if (! is_string($template) || trim($template) === '') {
                continue;
            }
            // A placeholder-led template lets row data choose the executable, so it is never auto-allowed.
            $firstWord = preg_split('/\s+/u', trim($template), 2)[0];
            if (strpos($firstWord, '[#') !== false) {
                continue;
            }
            $this->addLiteralRule(trim($template), false);
        }
    }

    /**
     * Returns the security level the list was compiled for (LEVEL_STANDARD or LEVEL_STRICT).
     *
     * @return string
     */
    public function getSecurityLevel() : string
    {
        return $this->securityLevel;
    }

    /**
     * Exposes the original permissions so owners do not maintain a second configuration copy.
     *
     * @return array
     */
    public function getEntries() : array
    {
        return $this->entries;
    }

    /**
     * Returns configuration risks (catch-all and open-ended regexes) so designers can be warned without
     * blocking the console.
     *
     * @return string[]
     */
    public function getWarnings() : array
    {
        return $this->warnings;
    }

    /**
     * Returns the configured entries that need a privileged user (catch-all regular expressions).
     *
     * WHY: callers without users who could be privileged (e.g. CLI queues) must reject such entries as a
     * configuration error instead of silently ignoring them.
     *
     * @return string[]
     */
    public function getPrivilegedEntries() : array
    {
        $entries = [];
        foreach ($this->rules as $rule) {
            if (($rule['privileged'] ?? false) === true) {
                $entries[] = $rule['entry'];
            }
        }
        return $entries;
    }

    /**
     * Describes every explicit permission in a readable form, so a denied user learns what IS possible.
     *
     * @return string[]
     */
    public function describe() : array
    {
        $lines = [];
        foreach ($this->rules as $rule) {
            if ($rule['explicit'] ?? true) {
                $lines[] = $rule['description'] . (($rule['privileged'] ?? false) ? ' (privileged users only)' : '');
            }
        }
        if ($this->allowChaining) {
            $lines[] = 'Commands may be chained with ' . implode(', ', self::CHAIN_OPERATORS) . ' (privileged users only)';
        }
        return array_values(array_unique($lines));
    }

    /**
     * Returns the command to execute, or NULL if it is not allowed.
     *
     * Literal and regex rules return the command as typed. Typed rules return a rebuilt command with all
     * values double-quoted. Chains are rebuilt from their individually checked parts.
     *
     * @param string $command
     * @param callable|null $privilegeCheck see ConsoleCommandAuthorizationPoint::createPrivilegeCheck(); NULL means "not privileged"
     * @return string|null
     * @throws RuntimeException
     */
    public function normalizeCommand(string $command, ?callable $privilegeCheck = null) : ?string
    {
        $segments = $this->normalizeCommandSegments($command, $privilegeCheck);
        if ($segments === null) {
            return null;
        }
        $result = '';
        foreach ($segments as $segment) {
            $result .= ($segment['operator'] !== null ? ' ' . $segment['operator'] . ' ' : '') . $segment['command'];
        }
        return $result;
    }

    /**
     * Same as normalizeCommand(), but keeps the checked single commands apart, so callers can treat each
     * executable of a chain separately (e.g. normalize its path separators).
     *
     * @param string $command
     * @param callable|null $privilegeCheck
     * @return array|null list of ['operator' => NULL|'&&'|'||'|'|', 'command' => string]; NULL means denied
     * @throws RuntimeException
     */
    public function normalizeCommandSegments(string $command, ?callable $privilegeCheck = null) : ?array
    {
        // Ask for the privilege at most once per command, and only if it is really needed.
        $privileged = null;
        $isPrivileged = function() use (&$privileged, $privilegeCheck) : bool {
            if ($privileged === null) {
                $privileged = $privilegeCheck !== null && $privilegeCheck() === true;
            }
            return $privileged;
        };

        $chain = $this->splitChain(trim($command));
        // Forbidden shell syntax is never allowed, whatever the rules say.
        if ($chain === null) {
            return null;
        }
        // A chain needs both the console's consent and a privileged user.
        if (count($chain) > 1 && ($this->allowChaining === false || $isPrivileged() === false)) {
            return null;
        }
        $result = [];
        foreach ($chain as $part) {
            $normalized = $this->normalizeSingleCommand($part['command'], $isPrivileged);
            // One forbidden part denies the whole chain - nothing runs partially.
            if ($normalized === null) {
                return null;
            }
            $result[] = ['operator' => $part['operator'], 'command' => $normalized];
        }
        return $result;
    }

    /**
     * Keeps boolean authorization consistent with the command actually prepared for execution.
     *
     * @param string $command
     * @param callable|null $privilegeCheck
     * @return bool
     */
    public function isCommandAllowed(string $command, ?callable $privilegeCheck = null) : bool
    {
        return $this->normalizeCommand($command, $privilegeCheck) !== null;
    }

    /**
     * Splits a command at chain operators outside double quotes and rejects shell syntax that is never allowed.
     *
     * WHY ONLY DOUBLE QUOTES COUNT AS QUOTING: cmd.exe knows no other quoting. Single quotes, `^` (cmd escape)
     * and `\"` (sh escape) would make cmd and sh disagree about where a quoted value ends - an operator one
     * shell sees as data could be live in the other. Those characters are rejected instead of interpreted.
     *
     * @param string $command
     * @return array|null list of ['operator' => NULL|string, 'command' => string]; NULL = forbidden syntax
     */
    private function splitChain(string $command) : ?array
    {
        // Control characters (except tab) could hide a second command line.
        if ($command === '' || preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $command) === 1) {
            return null;
        }
        // Command substitution works even inside double quotes in sh.
        if (strpbrk($command, self::FORBIDDEN_CHARS) !== false || strpos($command, '$(') !== false) {
            return null;
        }
        // An escaped quote (sh) would desynchronize where cmd.exe and sh think a quoted value ends.
        if (strpos($command, '\\"') !== false) {
            return null;
        }
        $parts = [];
        $operator = null;
        $current = '';
        $inQuotes = false;
        $length = strlen($command);
        for ($i = 0; $i < $length; $i++) {
            $char = $command[$i];
            if ($char === '"') {
                $inQuotes = ! $inQuotes;
                $current .= $char;
                continue;
            }
            // Inside double quotes everything is data; the value alphabets restrict it further.
            if ($inQuotes) {
                $current .= $char;
                continue;
            }
            $two = substr($command, $i, 2);
            if ($two === '&&' || $two === '||' || $char === '|') {
                $found = ($two === '&&' || $two === '||') ? $two : '|';
                $parts[] = ['operator' => $operator, 'command' => trim($current)];
                $operator = $found;
                $current = '';
                $i += strlen($found) - 1;
                continue;
            }
            if (strpos(self::FORBIDDEN_UNQUOTED_CHARS, $char) !== false) {
                return null;
            }
            $current .= $char;
        }
        // An unclosed quote would make the shell read the rest of the line differently.
        if ($inQuotes) {
            return null;
        }
        $parts[] = ['operator' => $operator, 'command' => trim($current)];
        foreach ($parts as $part) {
            // "a && && b" or a leading/trailing operator leaves an empty command.
            if ($part['command'] === '') {
                return null;
            }
        }
        return $parts;
    }

    /**
     * Checks one command (no chain operators left) against all rules.
     *
     * @param string $command
     * @param callable $isPrivileged
     * @return string|null
     */
    private function normalizeSingleCommand(string $command, callable $isPrivileged) : ?string
    {
        // Variable expansion is only acceptable where a designer wrote it literally (see EXPANSION_CHARS).
        $hasExpansion = strpbrk($command, self::EXPANSION_CHARS) !== false;
        foreach ($this->rules as $rule) {
            // Catch-all permissions are skipped unless the current user is privileged.
            if (($rule['privileged'] ?? false) === true && $isPrivileged() === false) {
                continue;
            }
            switch ($rule['type']) {
                case 'regex':
                    if ($hasExpansion) {
                        break;
                    }
                    // Legacy regexes cannot be parsed, so the (guarded) command runs as typed. Like the old CLI
                    // queue check, a regex written with "/" also accepts Windows separators ("vendor\bin\action").
                    if ($this->match($rule['pattern'], $command, $matches)
                        || $this->match($rule['pattern'], str_replace('\\', '/', $command), $matches)) {
                        return $command;
                    }
                    break;
                case 'literal':
                    $normalized = $this->normalizeLeadingPath($command, $rule['prefixLength']);
                    if ($this->match($rule['pattern'], $normalized, $matches)) {
                        return $this->restoreLeadingPath($command, $normalized, $rule['prefixLength']);
                    }
                    break;
                case 'typed':
                    $rebuilt = $this->rebuildTypedCommand($rule, $this->normalizeLeadingPath($command, $rule['prefixLength']));
                    if ($rebuilt !== null) {
                        return $this->restoreLeadingPath($command, $rebuilt, $rule['prefixLength']);
                    }
                    break;
            }
        }
        // No complete rule survived validation; partial matches never grant permission.
        return null;
    }

    /**
     * Makes Windows-style launchers (vendor\bin\action) match rules written with forward slashes.
     *
     * Only the fixed command text is normalized; values keep their meaning.
     *
     * @param string $command
     * @param int $prefixLength
     * @return string
     */
    private function normalizeLeadingPath(string $command, int $prefixLength) : string
    {
        return str_replace('\\', '/', substr($command, 0, $prefixLength)) . substr($command, $prefixLength);
    }

    /**
     * Puts the separators the user typed back into the fixed command text after matching.
     *
     * WHY: matching uses forward slashes, but cmd.exe cannot start "vendor/bin/action". Callers that execute
     * the result directly (e.g. the CLI queue) must get the executable exactly as configured by the caller.
     * The normalization only swaps backslashes and slashes one by one, so both strings have the same prefix length.
     *
     * @param string $original
     * @param string $result
     * @param int $prefixLength
     * @return string
     */
    private function restoreLeadingPath(string $original, string $result, int $prefixLength) : string
    {
        return substr($original, 0, $prefixLength) . substr($result, $prefixLength);
    }

    /**
     * Matches a typed rule and rebuilds the command with every value double-quoted.
     *
     * @param array $rule
     * @param string $command
     * @return string|null
     */
    private function rebuildTypedCommand(array $rule, string $command) : ?string
    {
        if (! $this->match($rule['pattern'], $command, $matches)) {
            return null;
        }
        $rebuilt = $matches['command'];
        $arguments = $matches['arguments'];
        $tail = $matches['tail'];
        // Arguments precede all options so "--name value" can never become an accepted value form.
        while ($arguments !== '') {
            // A matched argument sequence must remain parseable with the same Core-defined alphabet.
            if (! $this->match($rule['argumentPattern'], $arguments, $argumentMatches)) {
                throw new RuntimeException('Cannot parse a matched command allow-list argument.');
            }
            $value = $this->normalizeValue($argumentMatches['value'], $rule['argumentType']);
            // Unsafe paths discard the entire rule, not just the offending positional argument.
            if ($value === null) {
                return null;
            }
            $rebuilt .= ' "' . $value . '"';
            $arguments = $argumentMatches['tail'];
        }
        $seen = [];
        while ($tail !== '') {
            // A full match must remain parseable; a broken internal pattern is not an ordinary denial.
            if (! $this->match($rule['partPattern'], $tail, $matches)) {
                throw new RuntimeException('Cannot parse a matched command allow-list option.');
            }
            $option = explode('=', $matches['part'], 2);
            $name = $option[0];
            // Repeated options have parser-dependent precedence, so this rule cannot authorize them.
            if (isset($seen[$name])) {
                return null;
            }
            $seen[$name] = true;
            // Missing "=" means a declared or wildcard-enabled flag, not an option with an empty value.
            if (count($option) === 1) {
                $rebuilt .= ' --' . $name;
            } else {
                // Explicit names keep their declared type regardless of wildcard configuration order.
                $type = $rule['options'][$name] ?? $rule['options']['*'];
                $value = $this->normalizeValue($option[1], $type);
                if ($value === null) {
                    return null;
                }
                $rebuilt .= ' --' . $name . '="' . $value . '"';
            }
            $tail = $matches['tail'];
        }
        return $rebuilt;
    }

    /**
     * Recognizes legacy regex entries (e.g. "/whoami/", "#^git status$#iD", "/git (status|pull)/ ").
     *
     * A string wrapped in the same / # @ ~ or % delimiter counts as a regex if it has modifier letters,
     * contains regex metacharacters, or has no whitespace inside - so a path-like literal command such as
     * "/bin/ls /" stays a literal. Surrounding whitespace is ignored, as preg_match() itself ignores it.
     *
     * @param string $entry
     * @return array|null ['delimiter', 'body', 'modifiers'] or NULL for a literal spec
     */
    private function parseRegexEntry(string $entry) : ?array
    {
        if (! $this->match('/^([\/#@~%])(?<body>.*)\1(?<modifiers>[A-Za-z]*)$/sD', trim($entry), $matches)) {
            return null;
        }
        $isRegex = $matches['modifiers'] !== ''
            || strpbrk($matches['body'], '^$.*+?()[]{}|\\') !== false
            || ! $this->match('/\s/u', $matches['body'], $whitespace);
        if (! $isRegex) {
            return null;
        }
        return ['delimiter' => $matches[1], 'body' => $matches['body'], 'modifiers' => $matches['modifiers']];
    }

    /**
     * Compiles a legacy regex entry as a FULL match and classifies its risk.
     *
     * WHY KEEP REGEX: existing apps (BDT, PackageManager, Deployer, project apps) configure their consoles
     * with regexes. Rejecting them would break every installation at once. Anchoring plus the shell-syntax
     * guard closes the injection without any migration.
     *
     * @param string $entry
     * @param string $delimiter
     * @param string $body
     * @param string $modifiers
     * @throws CommandAllowListConfigError
     */
    private function addRegexRule(string $entry, string $delimiter, string $body, string $modifiers) : void
    {
        // The anchors wrap the whole alternative list, so "a|b" cannot become "^a|b$".
        $pattern = $delimiter . '^(?:' . $body . ')$' . $delimiter . str_replace('D', '', $modifiers) . 'D';
        if (@preg_match($pattern, '') === false) {
            throw new CommandAllowListConfigError('Invalid allowed_commands entry "' . $entry . '": not a valid regular expression.');
        }
        $privileged = false;
        foreach (self::CATCH_ALL_PROBES as $probe) {
            if (preg_match($pattern, $probe) === 1) {
                $privileged = true;
                break;
            }
        }
        if ($privileged) {
            $this->warnings[] = 'allowed_commands entry "' . $entry . '" allows ANY command: it is only available to privileged users.';
        } elseif (preg_match('/\.[*+]/', $body) === 1) {
            $this->warnings[] = 'allowed_commands entry "' . $entry . '" accepts arbitrary arguments; prefer literal commands or typed option rules.';
        }
        $this->rules[] = [
            'type' => 'regex',
            'entry' => $entry,
            'pattern' => $pattern,
            'privileged' => $privileged,
            'description' => 'Matches the pattern ' . trim($entry)
        ];
    }

    /**
     * Compiles a literal spec. Start command templates use the same rules as explicit entries.
     *
     * @param string $spec
     * @param bool $explicit FALSE for start command templates, which are not listed by describe()
     * @throws CommandAllowListConfigError
     */
    private function addLiteralRule(string $spec, bool $explicit = true) : void
    {
        $this->validateCommand($spec);
        $this->rules[] = [
            'type' => 'literal',
            'explicit' => $explicit,
            'pattern' => $this->buildLiteralPattern($spec),
            'prefixLength' => $this->getLiteralPrefixLength($spec),
            'description' => preg_replace('/\[#([^#\]]+)#\]/', '<$1>', $spec)
        ];
    }

    /**
     * Compiles a typed "command + arguments + declared options + flags" rule.
     *
     * Keys: `command` (string or list of alternatives, required), `arguments` (value type of positional values),
     * `options` (map of `--name=value` options to value types) and `flags` (list of option names without a
     * value, e.g. `--force`). At least one of `arguments`, `options` or `flags` is required - otherwise a literal
     * command is the simpler choice.
     *
     * WHY FLAGS: without them, `--force` was only possible with the `*` wildcard, which opens every option.
     *
     * @param mixed $entry
     * @throws CommandAllowListConfigError
     */
    private function addTypedRule($entry) : void
    {
        // Reject misspelled or incomplete objects rather than silently changing their permissions.
        if (! is_array($entry) || ! isset($entry['command'])
            || array_diff(array_keys($entry), ['command', 'arguments', 'options', 'flags']) !== []
            || ! (array_key_exists('arguments', $entry) || array_key_exists('options', $entry) || array_key_exists('flags', $entry))) {
            throw new CommandAllowListConfigError('Invalid command allow-list entry: expected a literal string, a regular expression or an object with "command" and at least one of "arguments", "options" or "flags".');
        }
        // Compile one string and a list of alternatives identically so their permissions cannot diverge.
        $commands = $entry['command'] instanceof UxonObject ? $entry['command']->toArray() : $entry['command'];
        $commands = is_string($commands) ? [$commands] : $commands;
        // Nested UXON maps and lists need the same validation as native arrays.
        $options = $entry['options'] ?? [];
        $options = $options instanceof UxonObject ? $options->toArray() : $options;
        $flags = $entry['flags'] ?? [];
        $flags = $flags instanceof UxonObject ? $flags->toArray() : $flags;
        if (! is_array($commands) || ! array_is_list($commands) || $commands === [] || ! is_array($options)
            || ! is_array($flags) || ! array_is_list($flags)) {
            throw new CommandAllowListConfigError('Invalid command allow-list rule: expected a nonempty command list, an options map and a list of flags.');
        }
        // Positional input is opt-in; even null must fail type validation rather than disable it silently.
        $argumentType = array_key_exists('arguments', $entry) ? $entry['arguments'] : null;
        $argumentPart = array_key_exists('arguments', $entry)
            ? '(?!-)(?!"-)' . $this->buildValuePattern($argumentType)
            : '(?!)';
        $argumentTail = '(?: ' . $argumentPart . ')*';
        $parts = [];
        $names = [];
        $describedOptions = [];
        $hasWildcard = array_key_exists('*', $options);
        $wildcardValue = $hasWildcard ? $this->buildValuePattern($options['*']) : null;
        foreach ($options as $name => $type) {
            if ($name === '*') {
                continue;
            }
            // Option names become syntax, so they cannot contain separators or shell metacharacters.
            if (! is_string($name) || ! $this->match('/^[A-Za-z0-9_-]+$/Du', $name, $matches)) {
                throw new CommandAllowListConfigError('Invalid command allow-list option name.');
            }
            $names[] = preg_quote($name, '/');
            $valuePart = '=' . $this->buildValuePattern($type);
            // Flags are allowed only when the rule explicitly enables wildcard administrative options.
            $parts[] = preg_quote($name, '/') . ($hasWildcard ? '(?:' . $valuePart . ')?' : $valuePart);
            $describedOptions[] = '--' . $name . '=<' . $type . '>';
        }
        foreach ($flags as $flag) {
            // Same name rules as options; a name cannot be a flag and an option at the same time.
            if (! is_string($flag) || ! $this->match('/^[A-Za-z0-9_-]+$/Du', $flag, $matches)) {
                throw new CommandAllowListConfigError('Invalid command allow-list flag name.');
            }
            if (array_key_exists($flag, $options)) {
                throw new CommandAllowListConfigError('Invalid command allow-list rule: "' . $flag . '" cannot be an option and a flag.');
            }
            $names[] = preg_quote($flag, '/');
            // A flag never takes a value: "--force=1" does not match.
            $parts[] = preg_quote($flag, '/');
            $describedOptions[] = '--' . $flag;
        }
        // Exclude declared names from the wildcard so backtracking cannot bypass their stricter types.
        if ($hasWildcard) {
            $excludedNames = $names === [] ? '' : '(?!(?:' . implode('|', $names) . ')(?:=| |$))';
            $parts[] = $excludedNames . '[A-Za-z][A-Za-z0-9_-]*(?:=' . $wildcardValue . ')?';
            $describedOptions[] = '--<any option>[=<' . $options['*'] . '>]';
        }
        // An empty options map never grants arbitrary options, even when positional arguments are enabled.
        $part = $parts === [] ? '(?!)' : '(?:' . implode('|', $parts) . ')';
        $tail = '(?: --' . $part . ')*';
        foreach ($commands as $command) {
            $this->validateCommand($command);
            $description = $command
                . ($argumentType !== null ? ' [<' . $argumentType . '> ...]' : '')
                . ($describedOptions !== [] ? ' [' . implode(' ', $describedOptions) . ']' : '');
            $this->rules[] = [
                'type' => 'typed',
                'pattern' => '/^(?<command>' . preg_quote($command, '/') . ')(?<arguments>' . $argumentTail . ')(?<tail>' . $tail . ')$/Du',
                'prefixLength' => $this->getLiteralPrefixLength($command),
                'partPattern' => '/^ --(?<part>' . $part . ')(?<tail>' . $tail . ')$/Du',
                'argumentPattern' => '/^ (?<value>' . $argumentPart . ')(?<tail>' . $argumentTail . ')$/Du',
                'argumentType' => $argumentType,
                'options' => $options,
                'description' => $description
            ];
        }
    }

    /**
     * Limits separator normalization to fixed command text so supplied values keep their meaning.
     *
     * A placeholder or the first long option ends the literal prefix, even in a string spec.
     *
     * @param string $command
     * @return int
     */
    private function getLiteralPrefixLength(string $command) : int
    {
        return strlen(explode(' --', explode('[#', $command, 2)[0], 2)[0]);
    }

    /**
     * Rejects unusable command specs consistently for both string and typed configuration.
     *
     * @param mixed $command
     * @throws CommandAllowListConfigError
     */
    private function validateCommand($command) : void
    {
        // Surrounding whitespace and controls cannot be part of an exact executable command.
        if (! is_string($command) || trim($command) !== $command || $command === ''
            || ! $this->match('/^[^\p{Cc}]*$/Du', $command, $matches)) {
            throw new CommandAllowListConfigError('Invalid command allow-list command: expected nonempty literal text without surrounding whitespace or controls.');
        }
    }

    /**
     * Shares decoding and path restrictions so positional and named values have identical shell guarantees.
     *
     * @param string $value Already matched against its Core-defined type alphabet.
     * @param string $type
     * @return string|null Unquoted value, or null when the path is unsafe.
     */
    private function normalizeValue(string $value, string $type) : ?string
    {
        // Bare and quoted input must produce the same double-quoted execution value.
        $value = $value !== '' && $value[0] === '"' ? substr($value, 1, -1) : $value;
        if ($type === 'path') {
            // Absolute, drive-relative, home (~) and parent (..) paths can leave the folder the CLI resolves them
            // against. No parent segments at all: the CLI may resolve symlinks differently than a string check.
            if (! FilePathDataType::isContainedRelative($value)) {
                return null;
            }
            // A final backslash can escape the double quote appended during rebuilding.
            if (substr($value, -1) === '\\') {
                return null;
            }
        }
        return $value;
    }

    /**
     * Builds the full-match pattern of a literal spec.
     *
     * A placeholder written inside double quotes ("[#NAME#]") may contain spaces - e.g. host names or
     * scheduler task names - but none of the characters a shell expands inside quotes. Any other
     * placeholder is a single shell-safe token that cannot start with "-".
     *
     * @param string $commandSpec
     * @return string
     */
    private function buildLiteralPattern(string $commandSpec) : string
    {
        $rule = preg_quote($commandSpec, '/');
        foreach (StringDataType::findPlaceholders($commandSpec) as $placeholder) {
            $quoted = preg_quote('[#' . $placeholder . '#]', '/');
            $rule = str_replace('"' . $quoted . '"', '"' . self::PLACEHOLDER_QUOTED . '"', $rule);
            $rule = str_replace($quoted, self::PLACEHOLDER_UNQUOTED, $rule);
        }
        return '/^' . $rule . '$/Du';
    }

    /**
     * Fixes value alphabets in Core so configuration cannot weaken shell quoting guarantees.
     *
     * @param mixed $type
     * @return string
     * @throws CommandAllowListConfigError
     */
    private function buildValuePattern($type) : string
    {
        if (! is_string($type)) {
            throw new CommandAllowListConfigError('Invalid command allow-list option type: expected token, text or path.');
        }
        switch ($type) {
            case 'token':
                // Bare tokens must be nonempty; quoted empty values remain valid CLI inputs.
                return '(?:[\p{L}0-9@_.:,~=+\-]+|"[\p{L}0-9@_.:,~=+\-]*")';
            case 'text':
                // Bare values use the token alphabet; quoted text excludes cross-shell expansion and escapes.
                return '(?:[\p{L}0-9@_.:,~=+\-]+|"[^"%$`\\\\!^\p{Cc}]*")';
            case 'path':
                // Path separators are data, with traversal and closing-quote hazards checked after matching.
                return '(?:[\p{L}0-9@_.:,~=+\/\\\\\-]+|"[^"%$`!^\p{Cc}]*")';
            default:
                // Unknown types must not silently become permissive text values.
                throw new CommandAllowListConfigError('Invalid command allow-list option type: expected token, text or path.');
        }
    }

    /**
     * Surfaces PCRE failures instead of silently treating a broken permission rule as usable.
     *
     * @param string $pattern
     * @param string $subject
     * @param array|null $matches
     * @return bool
     * @throws RuntimeException
     */
    private function match(string $pattern, string $subject, ?array &$matches) : bool
    {
        $result = preg_match($pattern, $subject, $matches);
        if ($result === false) {
            throw new RuntimeException('Cannot match command allow-list (PCRE error ' . preg_last_error() . ').');
        }
        return $result === 1;
    }
}