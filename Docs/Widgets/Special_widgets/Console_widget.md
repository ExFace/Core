# Run CLI commands from the `Console` widget

With the `Console` widget you can integrate command line (CLI) actions into the UI. It can be either used as an interactive web console or to display the output of a predefined console command in a pretty way.

In a nutshell, the `Console` widget can:

- Let the user execute allowed commands,
- Execute one or more commands automatically,
- Provide predefined commands, that users can pick from a menu and execute by click.

**WARNING**: allowing users to execute console commands on the server may be a serious security issue! Take great care to restrict the access to interactive (i.e. not disabled) `Console` widgets to high-level admins only. By default, the `Console` will not allow any commands to be executed: you need to specify, which commands the user will be able to execute. Allow as little as possible - prefer exact commands over regular expressions.

## Quick guide: configuring a console step by step

### 1. Pick the right kind of entry for each command

| What should the user be able to do? | What to write in `allowed_commands` | Example |
| --- | --- | --- |
| Nothing - the console only runs its `start_commands` | Nothing. Start commands that begin with a fixed command are allowed automatically. | `"start_commands": ["action axenox.PackageManager:InstallApp [#ALIAS#]"]` |
| Run a few fixed commands | One literal command per line | `"git status"` |
| Run a fixed command with one variable word (branch, app alias, folder) | A literal command with an unquoted placeholder | `"git checkout [#BRANCH#]"` |
| Run a fixed command with free text (commit message, description) or a value with special characters (`HEAD~1`, `stash@{0}`) | A literal command with a placeholder in double quotes | `"git commit -a -m \"[#MESSAGE#]\""` |
| Run a command with several optional `--name=value` options in any order | A command with declared options | `{"command": "vendor/bin/action axenox.BDT:RunTest", "options": {"suite": "text", "tags": "text", "feature": "path"}}` |
| Run a command with options that have no value (`--force`, `--dry-run`) | A command with declared flags | `{"command": "vendor/bin/behat", "arguments": "path", "flags": ["colors", "dry-run"]}` |
| Keep an existing configuration working | The existing regular expression. It must cover the WHOLE command including its arguments. Keep it as narrow as possible: `.*` allows any arguments. | `"/git (status\|pull)/"` |
| Let administrators run anything | A catch-all regular expression - only users with privileged console permissions (by default: superusers) can use it, all other users only get the remaining entries | `"/.*/"` |

In `allowed_commands`, placeholder names (`[#BRANCH#]`) are only labels - choose names that tell the user what to type. In `start_commands`, they are filled with values from the input data.

What a placeholder accepts:

| Placeholder | Accepts | Does NOT accept |
| --- | --- | --- |
| `[#NAME#]` (unquoted) | One word: letters, digits, `/` and most punctuation (e.g. `feature/x`, `exface.Core`, `a,b`) | A leading `-`, spaces, `\`, `~`, `* ? [ ] { }`, quotes, `& \| ; < > ( ) ^`, `% $ !` |
| `"[#NAME#]"` (in double quotes) | Text with spaces and most special characters (e.g. `fix login & logout`, `HEAD~1`, `stash@{0}`) | `"`, `\`, `^`, backticks, `% $ !`, line breaks |

Unquoted placeholders are passed to the shell as they are, so every character with a special meaning in cmd.exe or sh is rejected. Typical workarounds:

- `git checkout HEAD~1`, `git stash apply stash@{0}`: put the placeholder in double quotes - `"git checkout \"[#REF#]\""`. Users then type `git checkout "HEAD~1"`.
- `git add *`: write the complete command as a literal - `"git add *"`. Characters in literal text are allowed (except shell operators).
- `cd sub\dir`: use forward slashes (`cd sub/dir`) - they work on Windows too.
- Windows paths as values of other commands: use a command with declared options or arguments of type `path`.

### 2. Decide on the security level

- Only literal commands and commands with declared options? Set `"security_level": "strict"`. The console will then never run anything else, for no user - not even if someone adds a regular expression later (the page will show a configuration error instead).
- Any regular expression, a catch-all or `allow_chaining`? Keep the default `standard`.

### 3. Check what users can and cannot do

Example configuration:

```
{
	"widget_type": "Console",
	"allowed_commands": [
		"git status",
		"git checkout [#BRANCH#]",
		"git commit -a -m \"[#MESSAGE#]\"",
		{"command": "vendor/bin/action axenox.BDT:RunTest", "options": {"suite": "text", "tags": "text", "feature": "path"}},
		"/php -(i|v)/"
	]
}

```

| Command typed by the user | Result | Why |
| --- | --- | --- |
| `git status` | allowed | Exactly the literal command |
| `git status -s` | **denied** | Literal commands must match completely - add `"git status -s"` if needed |
| `git checkout develop` | allowed | `[#BRANCH#]` accepts one word |
| `git checkout -f` | **denied** | A placeholder never accepts a word starting with `-` (an option) |
| `git commit -a -m "fix login & logout"` | allowed | Inside double quotes, `&` is part of the message |
| `git commit -a -m "costs 5$"` | **denied** | `$`, `%` and `!` are variables in the shell - see below |
| `vendor/bin/action axenox.BDT:RunTest --tags="@A&&@B" --suite=""` | allowed | Declared options, any order, each at most once |
| `vendor\bin\action axenox.BDT:RunTest --suite=axenox.BDT` | allowed | Windows and Linux path separators are both accepted in the command |
| `vendor/bin/action axenox.BDT:RunTest --profile=x` | **denied** | `profile` is not a declared option |
| `vendor/bin/action axenox.BDT:RunTest --feature="..\..\x.feature"` | **denied** | `path` values must stay inside the installation |
| `php -i` | allowed | The regular expression matches the whole command |
| `php -v` | allowed | Same regular expression |
| `php -i -d x` | **denied** | The regular expression does not allow additional arguments |
| `php -i \| findstr curl` | **denied** | Chains are only possible with `allow_chaining` and only for privileged users |
| `git checkout develop & whoami` | **denied** | `&` outside of quotes is always rejected - this is the injection the checks prevent |
| `whoami` | **denied** | Not in the list - privileged users cannot run it either, because there is no catch-all |

### 4. When something does not work

- **The console prints `Command not allowed! This console accepts:`** followed by a list - the command is not completely covered by any entry. Compare it with the list: missing option, extra argument, a word starting with `-` in a placeholder, or a variable character (`%`, `$`, `!`).
- **The page or dialog shows a configuration error** when it is opened - an entry is invalid: a broken regular expression, an unknown value type (only `token`, `text` and `path` exist), a misspelled key in a command with declared options, a name used as option and flag, or a regular expression / `allow_chaining` in a `strict` console (in CLI queues also: a catch-all regular expression). The message names the entry. The whole page or dialog fails, like with any other invalid widget property - fix the entry to load it again. CLI queues report this error only when they are asked to run a command, so other actions keep working.
- **A command preset does not work** - presets are checked like typed commands, but only when they run. Every preset command must be covered by `allowed_commands`.
- **An existing button stopped working** - the start command starts with a placeholder (e.g. `[#command#]`) and is not covered by `allowed_commands`, or an existing regular expression only matched a part of the command. Regular expressions now have to match the complete command.
- **It works for you, but not for other users** - you are probably a superuser and the command is only covered by a catch-all regular expression. Add an explicit entry for the command.

## Which commands are allowed

Every command a user types - and every command a console or a CLI queue runs - is checked against `allowed_commands` as a **complete** command. A command that merely contains an allowed one is not allowed.

`allowed_commands` can mix three kinds of entries:

| Entry | Example | When to use |
| --- | --- | --- |
| Literal command | `"git status"`, `"git checkout [#BRANCH#]"`, `"git commit -a -m \"[#MESSAGE#]\""` | Fixed commands. An unquoted `[#PLACEHOLDER#]` matches one word that cannot start with `-`; a placeholder inside double quotes also accepts text with spaces. |
| Command with declared options | `{"command": "vendor/bin/action axenox.BDT:RunTest", "options": {"suite": "text", "tags": "text", "feature": "path"}, "flags": ["rerun"]}` | Commands with optional options in any order - see below. |
| Regular expression | `"/git .*/"` | Existing configurations. Always applied as a full match: `/whoami/` allows `whoami`, but not `whoami /all`. Like before, a regex written with `/` also accepts Windows separators (`vendor\bin\action`). |

A command with declared options is an object with these keys:

| Key | Required | Meaning |
| --- | --- | --- |
| `command` | yes | The fixed command, e.g. `"vendor/bin/action axenox.BDT:RunTest"`. A list of commands (`["...:RunTest", "...:RunParallel"]`) gives all of them the same options. |
| `arguments` | no | Value type of positional values after the command (e.g. `"token"` for `InstallApp exface.Core axenox.BDT`). Positional values must come before options and cannot start with `-`. |
| `options` | no | Options with a value: `{"name": "<type>"}` allows `--name=value`. `{"*": "<type>"}` allows any option, with or without a value - for administrative consoles only. |
| `flags` | no | Options without a value: `["force"]` allows `--force`, but not `--force=1`. |

At least one of `arguments`, `options` or `flags` is required. Every option and flag may occur at most once, in any order. Only the form `--name=value` is supported - `--name value` (with a space) and short options (`-f`) are not; write such commands as literal commands.

Value types of declared options and arguments:

| Type | Accepts |
| --- | --- |
| `token` | One word: letters, digits and `@ _ . : , ~ = + -`, optionally in double quotes. |
| `text` | A `token`, or double-quoted text including spaces and `& \| ( )`. Not allowed inside the quotes: `"`, `%`, `$`, backticks, `\`, `!`, `^`. |
| `path` | Like `text`, plus `/` and `\`. Absolute paths, drive letters, a leading `~` (home folder), `..` and a trailing `\` are rejected. |

Core puts every option and argument value in double quotes before executing the command, so users do not need to escape anything.

**Shell syntax is always checked first.** Whatever the entries allow, Core rejects anything that could start a second command: `&`, `;`, `<`, `>`, `( )`, `^` and single quotes outside of double quotes, as well as `$( )`, backticks, `\"`, line breaks and unbalanced quotes anywhere.

**Variables** (`%VAR%`, `!VAR!`, `$VAR`) are expanded by the shell even inside double quotes. Commands containing `%`, `$` or `!` are therefore only accepted by literal commands, where these characters are part of the text you wrote - e.g. `"git log --format=\"%h %s\""`. Regular expressions, placeholders and typed values never accept them.

**Privileged permissions.** Two things are only available to users with privileged console permissions in privileged mode (see below; every use is recorded as a log `notice` - see [Privileged console commands](../../Security/Authorization/Authorization_points/Console_command_AP.md)):

- a regular expression that matches any command (e.g. `/.*/`) - other users can still run the remaining, explicitly allowed commands. Core detects such catch-all patterns by testing them against a set of unusual commands. This catches the common cases (`.*`, `.+`, `[a-z].*` and the like), but not every conceivable pattern - prefer literal commands and typed rules;
- command chains with `&&`, `||` and `|`, if the console sets `"allow_chaining": true` - every part of the chain must be allowed on its own. `&` and `;` are never accepted, because cmd.exe and sh interpret them differently.

Who is privileged is defined by policies of the authorization point [Privileged console commands](../../Security/Authorization/Authorization_points/Console_command_AP.md). By default, only the `SUPERUSER` role is privileged.

**Privileged mode.** Privileged permissions are never active by default - also not for privileged users. In consoles with privileged permissions, privileged users see a **Privileged mode** button below the console. Users without the policy, `strict` consoles and consoles without catch-all entries or `allow_chaining` do not show it.

1. The user clicks **Privileged mode**.
2. Privileged mode is now active for **this console only** - other consoles stay in normal mode. The console gets a red frame and the prompt shows the remaining time, e.g. `PRIVILEGED (14:39 left)`. Reloading the page keeps the mode, because it is stored in the server session.
3. The mode ends after `SECURITY.CONSOLE_PRIVILEGED_MODE.TIMEOUT_SECONDS` (configuration of `exface.Core`, default 900 seconds = 15 minutes), when the user clicks **End privileged mode**, or when the session ends (logout, another user logs in).

If a privileged command is typed in normal mode, the console tells the user to switch on privileged mode. Switching the mode on and off is logged as a `notice` - like every privileged command.

Note: privileged mode protects against running a privileged command by mistake and limits how long privileged permissions are active. It does not ask the user to log in again, so it does not protect against a stolen or unattended session while the user has the policy.

**Security levels.** Set `security_level` to choose how much a console may allow:

| `security_level` | Allowed entries | Privileged users additionally get |
| --- | --- | --- |
| `standard` (default) | Literal commands, commands with declared options, regular expressions | Catch-all regular expressions, command chains (with `allow_chaining`) - in privileged mode |
| `strict` | Literal commands and commands with declared options only | Nothing - regular expressions and `allow_chaining` are configuration errors |

Use `strict` for consoles that must never run anything beyond their listed commands.

**Start commands.** Start commands that begin with a fixed command (e.g. `action my.App:Install [#ALIAS#]`) are allowed automatically, with the same strict placeholder rules. Start commands that are or start with a placeholder (e.g. `[#command#]`) must be covered by `allowed_commands`, because row data would choose the executable. Values filled in from data never grant permission.

Note: an allowed start command is a pattern, not a single command. In an interactive console, users may also type it with other values (e.g. `action my.App:Install other.App`). A `disabled` console hides the input field, but the server does not distinguish typed commands from start commands - only the allow-list decides. Do not rely on `disabled` to restrict which values can be used.

When a command is denied, the console shows which commands it accepts. Catch-all regular expressions are marked as "privileged users only".

CLI task queues (`CliTaskQueue`) use the same rules and `security_level`, but never privileged permissions, because they often run without an interactive user (e.g. from the scheduler): a catch-all regular expression is a configuration error, and there is no `allow_chaining` - pass several commands as a list in the task instead. A queue with an invalid `allowed_commands` entry rejects all its commands and reports the configuration error until it is fixed; other queues keep working.

## Opening an interactive console

Here is how to create a button, that openes a dialog with an interactive console, that can change the directory, list files, check the Git status and switch branches. The button will create a dailog with a single widget inside - the `Console`.

```
{
	"widget_type": "Button",
	"action": {
		"alias": "exface.Core.ShowDialog",
		"widget": {
			"widget_type": "Dialog",
			"widgets": [
				{
					"widget_type": "Console",
					"allowed_commands": [
						"cd [#DIRECTORY#]",
						"dir",
						"git status",
						"git checkout [#BRANCH#]"
					]
				}
			]
		}
	}
}

```

**Note:** By default, the Console will start in the current installation folder. You can change this by adding a `cd` command to `start_commands`.

## Providing a button to perform a CLI command

In many cases, only a small number of commands is required: e.g. to allow users to preform a composer update, you won't need an interactive console - a single button executing `php composer update` will be enough. However, the result of the command should still be displayed in console style.

Use disabled `Console` widgets with `start_commands` to achieve this behavior. Here is the code for the composer update:

```
{
	"widget_type": "Button",
	"caption": "Composer Update",
	"action": {
		"alias": "exface.Core.ShowDialog",
		"widget": {
			"widgets": [
				{
					"widget_type": "Console",
					"disabled": true,
					"start_commands": [
						"php composer.phar update"
					]
				}
			]
		}
	}
}

```

This button will open a console dialog and run composer update automatically. The result will be displayed in the console, but the user will not be able to add other commands.

The command will be run in the installaton folder. If your command requires another folder, add a `cd` command before.

## Using data placeholders

If the commands are somehow related to data, the user previously worked on, you can use `[#column#]` placeholders similarly to actions like `GoToUrl`. The following button will perform a composer update on a specific app and show the result in a console dialog:

```
{
	"caption": "Composer Update",
	"action": {
		"alias": "exface.Core.ShowDialog",
		"object_alias": "exface.Core.APP",
		"input_rows_min": 1,
		"input_rows_max": 1,
		"widget": {
			"widgets": [
				{
					"widget_type": "Console",
					"disabled": true,
					"start_commands": [
						"php composer.phar update [#PACKAGE#]"
					]
				}
			]
		}
	}
}

```

The placeholder `[#PACKAGE#]` will be automatically replaced by the the value of the `PACKAGE` attribute of the selected app.

## Adding command presets to an interactive console

The following example creates a simple git console, that let's the user commit and push all changes, list branches and switch between them. Depending on the facade implementation, the user will be able to pick a preset from a menu or type any of these commands manually.

```
{
	"widget_type": "Console",
	"allowed_commands": [
		"git commit -a -m \"[#MESSAGE#]\"",
		"git push",
		"git branch -a",
		"git checkout [#BRANCH#]"
	],
	"command_presets": [
		{
			"caption": "Commit/Push all",
			"hint": "Commits all local changes and pushes them to the current remote",
			"commands": [
				"git commit -a -m \"<message>\"",
				"git push"
			]
		},
		{
			"caption": "List branches",
			"commands": [
				"git branch -a"
			]
		},
		{
			"caption": "Switch branch",
			"commands": [
				"git checkout <branch>"
			]
		}
	]
}

```

A preset may contain a single command or an array with commands. If at least one of the commands contains a placeholder (e.g. `<message>`), the user will be asked to fill-in values for all placeholders in the preset befor the commands are executed: most facades will show a small input-dialog when the user presses the preset-button.

**Note:** command presets do not grant permission by themselves - every preset command must be covered by `allowed_commands`, as in the example above.