<?php
namespace exface\Core\Tests\PHPUnit\Unit\CommonLogic\Security;

use exface\Core\CommonLogic\Security\CommandAllowList;
use exface\Core\Exceptions\Security\CommandAllowListConfigError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Protects typed CLI permissions and rebuilding without executing any shell command.
 */
class CommandAllowListTest extends TestCase
{
    /**
     * Provides realistic RunTest permissions so option cases share the same public contract.
     *
     * @return CommandAllowList
     */
    private function createRunTestAllowList() : CommandAllowList
    {
        return new CommandAllowList([[
            'command' => ['vendor/bin/action axenox.BDT:RunTest', 'action axenox.BDT:RunTest'],
            'options' => ['suite' => 'text', 'tags' => 'text', 'feature' => 'path', 'profile' => 'token']
        ]]);
    }

    /**
     * Keeps empty and omitted RunTest options usable regardless of their order.
     */
    public function testRunTestAllowsEmptyValuesAndEveryOptionOrder() : void
    {
        $allowList = $this->createRunTestAllowList();
        $options = ['--suite=""', '--tags="dataImporter"', '--feature=""'];
        foreach ([[0, 1, 2], [0, 2, 1], [1, 0, 2], [1, 2, 0], [2, 0, 1], [2, 1, 0]] as $order) {
            $command = 'vendor/bin/action axenox.BDT:RunTest';
            foreach ($order as $index) {
                $command .= ' ' . $options[$index];
            }
            $this->assertTrue($allowList->isCommandAllowed($command), $command);
            $this->assertSame($command, $allowList->normalizeCommand($command));
        }
        $this->assertSame('action axenox.BDT:RunTest', $allowList->normalizeCommand(' action axenox.BDT:RunTest '));
        $this->assertTrue($allowList->isCommandAllowed('action axenox.BDT:RunTest --tags=""'));
    }

    /**
     * Preserves shell-looking text as quoted data and quotes originally unquoted tokens.
     */
    public function testRebuildsOptionsWithQuotedValues() : void
    {
        $allowList = $this->createRunTestAllowList();
        $command = 'vendor/bin/action axenox.BDT:RunTest --tags="@A&&@B" --profile=default';
        $this->assertSame(
            'vendor/bin/action axenox.BDT:RunTest --tags="@A&&@B" --profile="default"',
            $allowList->normalizeCommand($command)
        );
        $this->assertTrue($allowList->isCommandAllowed('action axenox.BDT:RunTest --tags="A & B | (C)"'));
        $this->assertTrue($allowList->isCommandAllowed('action axenox.BDT:RunTest --feature="folder name\\test.feature"'));
        $this->assertTrue($allowList->isCommandAllowed('action axenox.BDT:RunTest --profile=""'));
        $this->assertTrue($allowList->isCommandAllowed('action axenox.BDT:RunTest --profile="@A_.:,~=+-9"'));
        $this->assertTrue($allowList->isCommandAllowed("action axenox.BDT:RunTest --profile=\"caf\u{00E9}\""));
    }

    /**
     * Rejects trailing commands, expansion, undeclared or duplicate options and unsafe paths.
     */
    public function testBlocksInjectionAndUnsafeOptionValues() : void
    {
        $allowList = $this->createRunTestAllowList();
        $base = 'vendor/bin/action axenox.BDT:RunTest';
        $suffixes = [
            ' --tags="safe" & whoami',
            ' --tags="safe"; whoami',
            ' --tags="safe" | whoami',
            ' --tags="safe" && whoami',
            ' --tags="$(whoami)"',
            ' --tags="`whoami`"',
            ' --unknown="value"',
            ' --tags="A" --tags="B"',
            ' --feature="..\\..\\"',
            ' --feature="folder\\"',
            ' --feature="folder/../test.feature"',
            ' --feature="folder\\..\\test.feature"',
            ' --tags="folder\\"',
            ' --tags="a%PATH%b"',
            ' --tags="a!b"',
            ' --tags="a^b"',
            ' --tags="a"b"',
            " --tags=\"a\nb\"",
            " --tags=\"a\tb\"",
            " --tags=\"a\u{0085}b\"",
            ' --profile=',
            ' --profile="two words"',
            ' --profile="A&B"',
            ' --tags="safe" extra',
            ' --tags="safe" --suite'
        ];
        foreach ($suffixes as $suffix) {
            $this->assertFalse($allowList->isCommandAllowed($base . $suffix), $suffix);
            $this->assertNull($allowList->normalizeCommand($base . $suffix), $suffix);
        }
        $this->assertFalse($allowList->isCommandAllowed($base . 'Extra --tags="safe"'));
        $this->assertFalse($allowList->isCommandAllowed('echo ' . $base));
    }

    /**
     * Preserves the single-token literal prototype rather than interpreting specs as regexes.
     */
    public function testLiteralEntriesRetainTheirRules() : void
    {
        $allowList = new CommandAllowList(['git status', 'git checkout [#BRANCH#]', 'git commit -a -m "[#MESSAGE#]"']);
        $this->assertSame('git status', $allowList->normalizeCommand(" \tgit status\r\n"));
        $this->assertSame('git checkout feature/demo', $allowList->normalizeCommand('git checkout feature/demo'));
        $this->assertTrue($allowList->isCommandAllowed('git commit -a -m "one-token"'));
        // A placeholder written inside double quotes in the spec accepts quoted text with spaces.
        $this->assertTrue($allowList->isCommandAllowed('git commit -a -m "two words & (more)"'));
        $this->assertFalse($allowList->isCommandAllowed('git commit -a -m "a%PATH%b"'));
        $this->assertFalse($allowList->isCommandAllowed('git commit -a -m "a" & whoami'));
        foreach (['whoami', 'echo git status', 'git status --short', 'git checkout two branches',
            'git checkout main&whoami', 'git checkout "main"', 'git checkout a\\b',
            'git checkout $(whoami)', 'git checkout ', "git status\nwhoami"] as $command) {
            $this->assertNull($allowList->normalizeCommand($command), $command);
        }
        $this->assertNull((new CommandAllowList([]))->normalizeCommand('git status'));
    }

    /**
     * Rejects caller-defined value regexes at configuration time, not only at execution time.
     */
    public function testRejectsConfigurableRegexValueTypes() : void
    {
        $this->expectException(CommandAllowListConfigError::class);
        new CommandAllowList([['command' => 'action', 'options' => ['tags' => '.*']]]);
    }

    /**
     * Allows BDT records and suite buttons to omit quotes without changing execution quoting.
     */
    public function testRebuildsBareTextAndPathValues() : void
    {
        $allowList = $this->createRunTestAllowList();
        $base = 'vendor/bin/action axenox.BDT:RunTest';
        foreach ([
            '--tags=@test_7' => '--tags="@test_7"',
            '--suite=axenox.BDT' => '--suite="axenox.BDT"',
            '--feature=features/test.feature' => '--feature="features/test.feature"',
            '--feature=features\\test.feature' => '--feature="features\\test.feature"'
        ] as $input => $expected) {
            $this->assertSame($base . ' ' . $expected, $allowList->normalizeCommand($base . ' ' . $input));
        }
        $this->assertNull($allowList->normalizeCommand($base . ' --tags=two words'));
        $this->assertNull($allowList->normalizeCommand($base . ' --tags=folder/file'));
        $this->assertNull($allowList->normalizeCommand($base . ' --tags='));
    }

    /**
     * Matches Windows launchers against forward-slash rules, but executes the separators as typed.
     */
    public function testNormalizesOnlyTheLeadingCommandPathForMatching() : void
    {
        $allowList = $this->createRunTestAllowList();
        $this->assertSame(
            'vendor\\bin\\action axenox.BDT:RunTest --tags="@a" --feature="folder\\test.feature"',
            $allowList->normalizeCommand('vendor\\bin\\action axenox.BDT:RunTest --tags="@a" --feature="folder\\test.feature"')
        );
        $this->assertSame(
            'vendor\\bin\\action axenox.BDT:RunTest --tags="@a"',
            $allowList->normalizeCommand('vendor\\bin\\action axenox.BDT:RunTest --tags=@a')
        );
        $literal = new CommandAllowList(['vendor/bin/action axenox.BDT:RunTest']);
        $this->assertSame(
            'vendor\\bin\\action axenox.BDT:RunTest',
            $literal->normalizeCommand('vendor\\bin\\action axenox.BDT:RunTest')
        );
        $literal = new CommandAllowList([
            'php vendor/bin/action axenox.BDT:RunTest',
            'git show --format="folder\\name"'
        ]);
        $this->assertSame(
            'php vendor\\bin\\action axenox.BDT:RunTest',
            $literal->normalizeCommand('php vendor\\bin\\action axenox.BDT:RunTest')
        );
        $this->assertSame(
            'git show --format="folder\\name"',
            $literal->normalizeCommand('git show --format="folder\\name"')
        );
        // Values are never normalized: a backslash in an option value of a literal spec stays a mismatch.
        $this->assertNull($literal->normalizeCommand('git show --format="folder/name"'));
    }

    /**
     * Prevents literal placeholders from introducing options or shell-expanded argument lists.
     */
    public function testRejectsOptionAndExpansionPlaceholders() : void
    {
        $allowList = new CommandAllowList(['git checkout [#BRANCH#]']);
        foreach (['--orphan=x', '-b', '*', '?', '[ab]', 'a]b', '{--orphan,x}', '~', 'feature~1'] as $value) {
            $this->assertNull($allowList->normalizeCommand('git checkout ' . $value), $value);
        }
        $this->assertSame('git checkout feature/demo', $allowList->normalizeCommand('git checkout feature/demo'));
    }

    /**
     * Keeps path options installation-relative on both Windows and Unix hosts.
     */
    public function testRejectsAbsolutePathOptions() : void
    {
        $allowList = $this->createRunTestAllowList();
        foreach (['C:\\Windows\\win.ini', 'C:win.ini', '/etc/passwd', '\\rooted', '\\\\server\\share\\x'] as $path) {
            foreach ([$path, '"' . $path . '"'] as $value) {
                $this->assertNull(
                    $allowList->normalizeCommand('vendor/bin/action axenox.BDT:RunTest --feature=' . $value),
                    $value
                );
            }
        }
    }

    /**
     * Keeps existing regex configurations working, but only as full matches behind the shell-syntax guard.
     */
    #[DataProvider('legacyRegexEntries')]
    public function testLegacyRegexEntriesAreFullMatches(string $entry, string $allowed, string $denied) : void
    {
        $allowList = new CommandAllowList([$entry]);
        $this->assertSame($allowed, $allowList->normalizeCommand($allowed));
        $this->assertNull($allowList->normalizeCommand($denied), $denied);
        $this->assertNull($allowList->normalizeCommand($allowed . ' & whoami'));
        $this->assertNull($allowList->normalizeCommand($allowed . '; whoami'));
        $this->assertNull($allowList->normalizeCommand($allowed . ' | whoami'));
    }

    /**
     * Covers every supported delimiter and real entries from Core, BDT and PackageManager models.
     *
     * @return array
     */
    public static function legacyRegexEntries() : array
    {
        return [
            ['/whoami/', 'whoami', 'whoami /all'],
            ['#^git status$#iD', 'git status', 'git status --short'],
            ['@cd .*@', 'cd vendor', 'echo cd vendor'],
            ['~git .*~i', 'GIT log', 'rgit log'],
            ['%git .*%', 'git log', 'gitlog'],
            ['/action.*/', 'action list', 'vendor/bin/action list'],
            ['/git .*/ ', 'git pull', 'git'],
            ['#^vendor[/\\\\]bin[/\\\\]action axenox\\.BDT:Behat init$#iD', 'vendor\\bin\\action axenox.BDT:Behat init', 'vendor/bin/action axenox.BDT:Behat init --x=1']
        ];
    }

    /**
     * Like the old CLI queue check, regexes written with "/" also accept Windows separators - and the command
     * runs exactly as typed, because cmd.exe cannot start "vendor/bin/action".
     */
    public function testLegacyRegexAcceptsWindowsSeparators() : void
    {
        $allowList = new CommandAllowList(['/vendor\\/bin\\/action .*/']);
        $this->assertSame('vendor/bin/action x', $allowList->normalizeCommand('vendor/bin/action x'));
        $this->assertSame('vendor\\bin\\action x', $allowList->normalizeCommand('vendor\\bin\\action x'));
        $this->assertNull($allowList->normalizeCommand('vendor\\bin\\action x & whoami'));
    }

    /**
     * A regex that matches anything is a catch-all: only privileged users may use it, and it is flagged.
     */
    public function testCatchAllRegexRequiresPrivilege() : void
    {
        $allowList = new CommandAllowList(['/dir/', '/.*/ ']);
        $this->assertSame('dir', $allowList->normalizeCommand('dir'));
        $this->assertNull($allowList->normalizeCommand('calc.exe'));
        $this->assertSame('calc.exe', $allowList->normalizeCommand('calc.exe', fn() => true));
        // Even a privileged catch-all never lets shell syntax through.
        $this->assertNull($allowList->normalizeCommand('calc.exe & whoami', fn() => true));
        $this->assertCount(1, $allowList->getWarnings());
        $this->assertStringContainsString('allows ANY command', $allowList->getWarnings()[0]);
        $this->assertContains('Matches the pattern /.*/ (privileged users only)', $allowList->describe());
    }

    /**
     * The privilege check must only run when a privilege is actually needed - and at most once.
     */
    public function testPrivilegeCheckIsLazy() : void
    {
        $calls = 0;
        $check = function() use (&$calls) { $calls++; return false; };
        $allowList = new CommandAllowList(['git status', '/.*/']);
        $this->assertSame('git status', $allowList->normalizeCommand('git status', $check));
        $this->assertSame(0, $calls);
        $this->assertNull($allowList->normalizeCommand('calc.exe', $check));
        $this->assertSame(1, $calls);
    }

    /**
     * Invalid regular expressions are configuration errors, not silent denials.
     */
    public function testRejectsInvalidRegex() : void
    {
        $this->expectException(CommandAllowListConfigError::class);
        $this->expectExceptionMessage('not a valid regular expression');
        new CommandAllowList(['/(unclosed/']);
    }

    /**
     * Preserves path-like literals without weakening errors for obsolete compact regex wrappers.
     */
    public function testAllowsPathLikeLiteralWithMatchingDelimiters() : void
    {
        $allowList = new CommandAllowList(['/bin/ls /']);
        $this->assertSame('/bin/ls /', $allowList->normalizeCommand('/bin/ls /'));
    }

    /**
     * Gives every configuration failure the same typed cause for widget and queue diagnostics.
     */
    #[DataProvider('invalidEntries')]
    public function testRejectsInvalidConfigurationWithTypedError($entry) : void
    {
        $this->expectException(CommandAllowListConfigError::class);
        new CommandAllowList([$entry]);
    }

    /**
     * Exercises distinct malformed configuration boundaries without relying on an installed model.
     *
     * @return array
     */
    public static function invalidEntries() : array
    {
        return [
            'scalar' => [42],
            'no arguments, options or flags' => [['command' => 'echo']],
            'flags not a list' => [['command' => 'echo', 'flags' => 'force']],
            'invalid flag name' => [['command' => 'echo', 'flags' => ['a b']]],
            'flag and option with the same name' => [['command' => 'echo', 'options' => ['force' => 'token'], 'flags' => ['force']]],
            'extra property' => [['command' => 'echo', 'options' => [], 'extra' => true]],
            'empty alternatives' => [['command' => [], 'options' => []]],
            'invalid options map' => [['command' => 'echo', 'options' => 'text']],
            'invalid name' => [['command' => 'echo', 'options' => ['a b' => 'text']]],
            'unknown type' => [['command' => 'echo', 'options' => ['value' => 'regex']]],
            'nonstring type' => [['command' => 'echo', 'options' => ['value' => []]]],
            'unknown argument type' => [['command' => 'action', 'arguments' => 'regex', 'options' => []]],
            'null argument type' => [['command' => 'action', 'arguments' => null, 'options' => []]],
            'nonstring argument type' => [['command' => 'action', 'arguments' => [], 'options' => []]],
            'unknown wildcard type' => [['command' => 'action', 'options' => ['*' => 'regex']]],
            'partial wildcard name' => [['command' => 'action', 'options' => ['*name' => 'text']]],
            'nonstring command' => [['command' => [42], 'options' => []]],
            'empty literal' => [''],
            'surrounding spaces' => [' echo '],
            'control character' => ["echo\nvalue"]
        ];
    }

    /**
     * Keeps the administrative action console flexible while executing only rebuilt, quoted input.
     */
    #[DataProvider('administrativeCommands')]
    public function testRebuildsAdministrativeCommands(string $command, string $expected) : void
    {
        $allowList = new CommandAllowList([[
            'command' => 'action',
            'arguments' => 'token',
            'options' => ['*' => 'text']
        ]]);
        $this->assertSame($expected, $allowList->normalizeCommand($command));
    }

    /**
     * Covers the start command, action aliases, multiple positional values and valued or valueless options.
     *
     * @return array
     */
    public static function administrativeCommands() : array
    {
        return [
            ['action', 'action'],
            ['action list', 'action "list"'],
            ['action exface.Core:ClearCache', 'action "exface.Core:ClearCache"'],
            ['action axenox.BDT:Behat init --addApp=my.APP', 'action "axenox.BDT:Behat" "init" --addApp="my.APP"'],
            ['action exface.Core:Foo --force', 'action "exface.Core:Foo" --force'],
            ['action exface.Core:Foo --tags="@A&&@B"', 'action "exface.Core:Foo" --tags="@A&&@B"'],
            ['action "list" --force --tags=@test_7 --dry-run', 'action "list" --force --tags="@test_7" --dry-run'],
            ['action --empty=""', 'action --empty=""']
        ];
    }

    /**
     * Prevents administrative flexibility from accepting shell syntax, option ambiguity or duplicate names.
     */
    #[DataProvider('unsafeAdministrativeCommands')]
    public function testRejectsUnsafeAdministrativeCommands(string $command) : void
    {
        $allowList = new CommandAllowList([[
            'command' => 'action',
            'arguments' => 'token',
            'options' => ['*' => 'text']
        ]]);
        $this->assertNull($allowList->normalizeCommand($command));
    }

    /**
     * Exercises boundaries where permissive argument or wildcard parsing could change shell interpretation.
     *
     * @return array
     */
    public static function unsafeAdministrativeCommands() : array
    {
        return [
            ['action list & whoami'],
            ['action "$(whoami)"'],
            ['action -x'],
            ['action "-x"'],
            ['action foo --bad name=1'],
            ['action foo --x=1 --x=2'],
            ['action foo --x value'],
            ['action foo --x --x=2'],
            ['action foo --x=1 --x'],
            ['action foo --9name=1'],
            ['action foo --_name=1'],
            ['action foo --x='],
            ['action foo --x="safe"; whoami'],
            ['action foo --x="$(whoami)"'],
            ['action foo --x="safe" positional']
        ];
    }

    /**
     * Keeps application rules strict unless they deliberately opt into positional input or wildcard flags.
     */
    public function testArgumentsAndFlagsRemainOptIn() : void
    {
        $withoutArguments = new CommandAllowList([['command' => 'action', 'options' => ['*' => 'text']]]);
        $this->assertNull($withoutArguments->normalizeCommand('action exface.Core:ClearCache'));
        $withoutWildcard = new CommandAllowList([[
            'command' => 'action',
            'arguments' => 'token',
            'options' => ['force' => 'token']
        ]]);
        $this->assertNull($withoutWildcard->normalizeCommand('action foo --force'));
        $this->assertNull($withoutWildcard->normalizeCommand('action foo --other=1'));
        $this->assertSame('action "foo" --force="1"', $withoutWildcard->normalizeCommand('action foo --force=1'));
    }

    /**
     * Stops wildcard backtracking from overriding a declared option's stricter alphabet or path constraints.
     */
    public function testDeclaredTypesWinOverWildcardRegardlessOfOrder() : void
    {
        foreach ([
            ['*' => 'text', 'profile' => 'token', 'feature' => 'path'],
            ['profile' => 'token', 'feature' => 'path', '*' => 'text']
        ] as $options) {
            $allowList = new CommandAllowList([['command' => 'action', 'options' => $options]]);
            $this->assertNull($allowList->normalizeCommand('action --profile="A&B"'));
            $this->assertNull($allowList->normalizeCommand('action --feature="/etc/passwd"'));
            $this->assertSame('action --other="A&B"', $allowList->normalizeCommand('action --other="A&B"'));
            $this->assertSame('action --profile-extra="A&B"', $allowList->normalizeCommand('action --profile-extra="A&B"'));
            $this->assertSame('action --profile="safe"', $allowList->normalizeCommand('action --profile=safe'));
            $this->assertSame(
                'action --feature="folder\\test.feature"',
                $allowList->normalizeCommand('action --feature=folder\\test.feature')
            );
        }
    }

    /**
     * Keeps wildcard values constrained by their configured type rather than treating every unknown option as text.
     */
    public function testWildcardOptionsUseTheirConfiguredType() : void
    {
        $tokens = new CommandAllowList([['command' => 'action', 'options' => ['*' => 'token']]]);
        $this->assertNull($tokens->normalizeCommand('action --other="A&B"'));
        $this->assertSame('action --other="safe"', $tokens->normalizeCommand('action --other=safe'));
        $paths = new CommandAllowList([['command' => 'action', 'options' => ['*' => 'path']]]);
        $this->assertNull($paths->normalizeCommand('action --other="../outside"'));
        $this->assertSame('action --other="folder/test"', $paths->normalizeCommand('action --other=folder/test'));
    }

    /**
     * Reuses option alphabets and path protections for positional values without altering their contents.
     */
    #[DataProvider('typedArguments')]
    public function testTypedArguments(string $type, string $argument, ?string $expected) : void
    {
        $allowList = new CommandAllowList([['command' => 'action', 'arguments' => $type, 'options' => []]]);
        $this->assertSame($expected, $allowList->normalizeCommand('action ' . $argument));
    }

    /**
     * Covers quoted text, bare paths and the path-specific rejection boundaries shared with options.
     *
     * @return array
     */
    public static function typedArguments() : array
    {
        return [
            ['text', 'bare_value', 'action "bare_value"'],
            ['text', '"two words & (more)"', 'action "two words & (more)"'],
            ['text', '""', 'action ""'],
            ['text', '"-option"', null],
            ['text', '"$(whoami)"', null],
            ['path', 'folder/test.feature', 'action "folder/test.feature"'],
            ['path', '"folder name\\test.feature"', 'action "folder name\\test.feature"'],
            ['path', '"C:\\Windows\\win.ini"', null],
            ['path', '"/etc/passwd"', null],
            ['path', '"\\\\server\\share\\x"', null],
            ['path', '"folder\\..\\test.feature"', null],
            ['path', '"folder\\"', null]
        ];
    }

    /**
     * Shell syntax that is never allowed, whatever the rules permit (here: a privileged catch-all).
     */
    #[DataProvider('forbiddenShellSyntax')]
    public function testShellSyntaxGuard(string $command) : void
    {
        $allowList = new CommandAllowList(['/.*/'], [], true);
        $this->assertNull($allowList->normalizeCommand($command, fn() => true), $command);
    }

    /**
     * Covers redirection, grouping, expansion and the quoting tricks cmd.exe and sh read differently.
     *
     * @return array
     */
    public static function forbiddenShellSyntax() : array
    {
        return [
            ['git status & whoami'],
            ['git status ; whoami'],
            ['whoami > index.php'],
            ['whoami >> index.php'],
            ['sort < secrets.txt'],
            ['(whoami)'],
            ['echo $(whoami)'],
            ['echo "$(whoami)"'],
            ['echo `whoami`'],
            ['echo $HOME'],
            ['echo %PATH%'],
            ['echo !VAR!'],
            ['echo "%PATH%"'],
            ['echo "${HOME}"'],
            ['echo "$HOME"'],
            ['echo "!VAR!"'],
            ['git status ^" & whoami "'],
            ["echo '\" & whoami '\""],
            ['echo "a\\" & whoami "b"'],
            ['echo "unclosed'],
            ["git status\nwhoami"],
            ['git status &&'],
            ['&& whoami'],
            ['git status && && whoami']
        ];
    }

    /**
     * Variable expansion is only accepted where the designer wrote it literally - never through a regex or a
     * typed value, so no user can print or inject environment variables.
     */
    public function testExpansionCharactersOnlyInLiteralRules() : void
    {
        $allowList = new CommandAllowList([
            'git log --format="%h %s"',
            '/git .*/',
            ['command' => 'echo', 'options' => ['text' => 'text']]
        ]);
        $this->assertSame('git log --format="%h %s"', $allowList->normalizeCommand('git log --format="%h %s"'));
        $this->assertSame('git log --oneline', $allowList->normalizeCommand('git log --oneline'));
        $this->assertNull($allowList->normalizeCommand('git log --format="%PATH%"'));
        $this->assertNull($allowList->normalizeCommand('git log "$HOME"'));
        $this->assertNull($allowList->normalizeCommand('git log "!VAR!"'));
        $this->assertNull($allowList->normalizeCommand('echo --text="%PATH%"'));
        $this->assertNull($allowList->normalizeCommand('echo --text=$HOME'));
        // Literal placeholders never accept expansion characters either.
        $placeholder = new CommandAllowList(['git checkout [#BRANCH#]', 'git commit -m "[#MESSAGE#]"']);
        $this->assertNull($placeholder->normalizeCommand('git checkout %PATH%'));
        $this->assertNull($placeholder->normalizeCommand('git commit -m "Fix!"'));
    }

    /**
     * Broad character classes are detected as catch-all, not only ".*".
     */
    #[DataProvider('catchAllRegexes')]
    public function testCatchAllDetection(string $regex, bool $isCatchAll) : void
    {
        $allowList = new CommandAllowList([$regex]);
        $this->assertSame($isCatchAll, $allowList->normalizeCommand('whoami') === null, $regex);
        $this->assertSame('whoami', $allowList->normalizeCommand('whoami', fn() => true), $regex);
    }

    /**
     * Catch-all patterns from the review and real configurations, plus specific patterns that must stay usable.
     *
     * @return array
     */
    public static function catchAllRegexes() : array
    {
        return [
            ['/.*/', true],
            ['/.+/', true],
            ['/[a-y].*/', true],
            ['/[a-z]+.*/i', true],
            ['/\\S+.*/', true],
            ['/(whoami|.*)/', true],
            ['/whoami/', false],
            ['/who.*/', false]
        ];
    }

    /**
     * Operators inside double quotes are data, not chains.
     */
    public function testQuotedOperatorsAreData() : void
    {
        $allowList = new CommandAllowList([['command' => 'action', 'options' => ['tags' => 'text']]]);
        $this->assertSame('action --tags="@A&&@B | (C)"', $allowList->normalizeCommand('action --tags="@A&&@B | (C)"'));
    }

    /**
     * Chaining needs the console's consent and a privileged user; every part is checked on its own.
     */
    public function testChaining() : void
    {
        $rules = ['git status', 'git pull', [
            'command' => 'action',
            'arguments' => 'token',
            'options' => ['*' => 'text']
        ]];
        $chain = 'git status && action exface.Core:ClearCache --x="a b" | git pull';
        $expected = 'git status && action "exface.Core:ClearCache" --x="a b" | git pull';

        $disabled = new CommandAllowList($rules);
        $this->assertNull($disabled->normalizeCommand($chain, fn() => true));

        $enabled = new CommandAllowList($rules, [], true);
        $this->assertNull($enabled->normalizeCommand($chain));
        $this->assertNull($enabled->normalizeCommand($chain, fn() => false));
        $this->assertSame($expected, $enabled->normalizeCommand($chain, fn() => true));
        $this->assertSame('git status || git pull', $enabled->normalizeCommand('git status||git pull', fn() => true));
        // One forbidden part denies the whole chain.
        $this->assertNull($enabled->normalizeCommand('git status && whoami', fn() => true));
        // Only &&, || and | join commands.
        $this->assertNull($enabled->normalizeCommand('git status & git pull', fn() => true));
        $this->assertNull($enabled->normalizeCommand('git status; git pull', fn() => true));

        $segments = $enabled->normalizeCommandSegments('git status && git pull', fn() => true);
        $this->assertSame([
            ['operator' => null, 'command' => 'git status'],
            ['operator' => '&&', 'command' => 'git pull']
        ], $segments);
    }

    /**
     * Quoted placeholders in start command templates accept text with spaces (Deployer, Scheduler).
     */
    public function testQuotedTemplatePlaceholdersAcceptText() : void
    {
        $allowList = new CommandAllowList([], [
            'action axenox.Deployer:Deploy [#build__name#] "[#host__name#]"',
            'action exface.Core:RunScheduler --task="[#NAME#]"'
        ]);
        $this->assertTrue($allowList->isCommandAllowed('action axenox.Deployer:Deploy 1.2.3 "Prod Server, Test Server"'));
        $this->assertTrue($allowList->isCommandAllowed('action exface.Core:RunScheduler --task="Nightly cleanup"'));
        $this->assertFalse($allowList->isCommandAllowed('action axenox.Deployer:Deploy 1.2.3 "a" & whoami "b"'));
        $this->assertFalse($allowList->isCommandAllowed('action axenox.Deployer:Deploy two words "x"'));
        $this->assertFalse($allowList->isCommandAllowed('action exface.Core:RunScheduler --task="%PATH%"'));
        // Start command templates are permissions, but not listed as explicit allowed commands.
        $this->assertSame([], $allowList->describe());
    }

    /**
     * The description tells a denied user what the console accepts.
     */
    public function testDescribe() : void
    {
        $allowList = new CommandAllowList([
            'git checkout [#BRANCH#]',
            ['command' => 'action', 'arguments' => 'token', 'options' => ['tags' => 'text', '*' => 'text']],
            '/dep.*/'
        ], [], true);
        $this->assertSame([
            'git checkout <BRANCH>',
            'action [<token> ...] [--tags=<text> --<any option>[=<text>]]',
            'Matches the pattern /dep.*/',
            'Commands may be chained with &&, ||, | (privileged users only)'
        ], $allowList->describe());
        $this->assertCount(1, $allowList->getWarnings());
    }

    /**
     * A strict list accepts literal commands and typed rules exactly like a standard one.
     */
    public function testStrictLevelAcceptsLiteralAndTypedRules() : void
    {
        $allowList = new CommandAllowList([
            'git status',
            ['command' => 'action', 'arguments' => 'token', 'options' => ['*' => 'text']]
        ], ['action my.App:Do [#ALIAS#]'], false, CommandAllowList::LEVEL_STRICT);
        $this->assertSame(CommandAllowList::LEVEL_STRICT, $allowList->getSecurityLevel());
        $this->assertSame('git status', $allowList->normalizeCommand('git status'));
        $this->assertSame('action "list"', $allowList->normalizeCommand('action list'));
        // Start command templates stay allowed (here also covered by the typed rule, which comes first).
        $this->assertTrue($allowList->isCommandAllowed('action my.App:Do my.Alias'));
        $this->assertSame('git status', (new CommandAllowList([], ['git status'], false, CommandAllowList::LEVEL_STRICT))->normalizeCommand('git status'));
        // Even a privileged user cannot chain in a strict list.
        $this->assertNull($allowList->normalizeCommand('git status && action list', fn() => true));
    }

    /**
     * Strict lists reject regular expressions and chaining at configuration time, so the promise is visible.
     */
    #[DataProvider('invalidStrictConfigurations')]
    public function testStrictLevelRejectsRegexAndChaining(array $entries, bool $allowChaining, string $message) : void
    {
        $this->expectException(CommandAllowListConfigError::class);
        $this->expectExceptionMessage($message);
        new CommandAllowList($entries, [], $allowChaining, CommandAllowList::LEVEL_STRICT);
    }

    /**
     * Regexes, catch-alls and chaining are exactly what strict excludes.
     *
     * @return array
     */
    public static function invalidStrictConfigurations() : array
    {
        return [
            [['git status', '/git .*/'], false, 'regular expressions are not allowed'],
            [['/.*/'], false, 'regular expressions are not allowed'],
            [['git status'], true, 'allow_chaining is not available']
        ];
    }

    /**
     * Unknown levels are configuration errors, never a silent fallback to standard.
     */
    public function testRejectsUnknownSecurityLevel() : void
    {
        $this->expectException(CommandAllowListConfigError::class);
        $this->expectExceptionMessage('Invalid security_level "open"');
        new CommandAllowList(['git status'], [], false, 'open');
    }

    /**
     * Declared flags allow options without a value - without opening every option like the "*" wildcard.
     *
     * WHY: commands such as `behat --colors --dry-run` or `RunTest --rerun` need value-less options. A flag never
     * accepts a value, may occur only once and is not treated as a wildcard option.
     */
    public function testDeclaredFlagsAreAcceptedWithoutValues() : void
    {
        $allowList = new CommandAllowList([
            ['command' => 'vendor/bin/behat', 'arguments' => 'path', 'flags' => ['colors', 'dry-run']],
            ['command' => 'vendor/bin/action axenox.BDT:RunTest', 'options' => ['suite' => 'text'], 'flags' => ['rerun']]
        ]);
        $this->assertSame(
            'vendor/bin/behat "vendor/axenox/bdt/Tests/x.feature" --colors --dry-run',
            $allowList->normalizeCommand('vendor/bin/behat "vendor/axenox/bdt/Tests/x.feature" --colors --dry-run')
        );
        $this->assertSame(
            'vendor/bin/action axenox.BDT:RunTest --rerun --suite="a"',
            $allowList->normalizeCommand('vendor/bin/action axenox.BDT:RunTest --rerun --suite=a')
        );
        foreach ([
                     'vendor/bin/behat x.feature --colors=1',
                     'vendor/bin/behat x.feature --colors --colors',
                     'vendor/bin/action axenox.BDT:RunTest --other',
                     'vendor/bin/action axenox.BDT:RunTest --suite a'
                 ] as $command) {
            $this->assertNull($allowList->normalizeCommand($command), $command);
        }
        $this->assertContains('vendor/bin/action axenox.BDT:RunTest [--suite=<text> --rerun]', $allowList->describe());
    }

    /**
     * A declared flag keeps its meaning next to a wildcard: the wildcard cannot give it a value.
     */
    public function testDeclaredFlagIsNotOpenedByWildcard() : void
    {
        $allowList = new CommandAllowList([['command' => 'action', 'options' => ['*' => 'text'], 'flags' => ['force']]]);
        $this->assertSame('action --force', $allowList->normalizeCommand('action --force'));
        $this->assertNull($allowList->normalizeCommand('action --force=1'));
        $this->assertSame('action --other="1" --x', $allowList->normalizeCommand('action --other=1 --x'));
    }

    /**
     * Callers without privileged users (CLI queues) can find catch-all entries to reject them.
     */
    public function testPrivilegedEntriesAreListed() : void
    {
        $allowList = new CommandAllowList(['git status', '/git .*/', '/.*/ ']);
        $this->assertSame(['/.*/ '], $allowList->getPrivilegedEntries());
        $this->assertSame([], (new CommandAllowList(['git status', '/git .*/']))->getPrivilegedEntries());
    }
}
