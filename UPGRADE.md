# Upgrading on significant changes

## Major version upgrades

TODO

## Minor version upgrades

### Console and CLI queue command allow-lists

Commands are now checked as complete commands instead of a substring search. Existing configurations keep
working without changes, but please review them:

- **Regular expressions** in `allowed_commands` are applied as full matches. `/whoami/` now allows `whoami`, but
  not `whoami /all`; write `/whoami.*/` or, better, the exact commands if more is needed.
- **Shell syntax** that could start another command (`&`, `;`, redirection, `$( )`, backticks, single quotes,
  unbalanced quotes) is always rejected. Commands that relied on it must use `allow_chaining` (consoles only;
  only `&&`, `||` and `|`, privileged users only) or be split into separate commands.
- **Variables** (`%`, `$`, `!`) are expanded by the shell even inside quotes, so regex entries no longer accept
  commands containing them. Example: `git log --format="%h %s"` was allowed by `/git .*/` - add it as a
  literal entry `"git log --format=\"%h %s\""` to keep it.
- **Catch-all regexes** such as `/.*/` and command chains only work in consoles and only for users with
  privileged console permissions. CLI queues never accept them: a queue with a catch-all entry rejects all its
  commands and reports a configuration error until the entry is replaced by the commands it needs. These are granted by policies of the new authorization point "Privileged console commands" -
  Core grants them to `exface.Core.SUPERUSER`. Other users keep access to the explicitly allowed commands.
  Even privileged users only get these permissions after switching on privileged mode in the console, which
  ends after `SECURITY.CONSOLE_PRIVILEGED_MODE.TIMEOUT_SECONDS`.
  The authorization point is created when installing Core: until then nobody is privileged.
- **`security_level`**: consoles and CLI queues can be set to `strict` to accept only literal commands and
  typed rules (no regular expressions, no chaining). The default `standard` keeps existing configurations
  working.
- **Start commands** that consist of or start with a placeholder (e.g. `[#command#]`) need a matching
  `allowed_commands` entry. Start commands beginning with a fixed command are allowed automatically.
- A CLI queue with an invalid `allowed_commands` entry (e.g. a broken regex) rejects its own commands instead of
  breaking other queues and actions.
- A `Console` with an invalid `allowed_commands` entry (e.g. a broken regex or a regex in a `strict` console)
  now fails when its page or dialog is loaded and names the entry.
- **Shipped consoles** keep working: the Git console of the PackageManager offers its catch-all (`/.*/`) to
  superusers only - other users keep the `git ...` commands allowed by `/git .*/`. Values containing `%`, `$`
  or `!` (e.g. a commit message like `Fix!`) are rejected by regular expressions and placeholders for every
  user, because the shell would expand them.

For new configurations prefer literal commands and typed rules over regular expressions - see
[Console permissions](Docs/Widgets/Special_widgets/Console_widget.md#which-commands-are-allowed).

### Monolog upgrade in core version 1.44

1. Change to your install directory (e.g. `C:\EDF\wamp\www\exface\exface`) and open a command prompt there or use
   ```
   cd C:\EDF\wamp\www\exface\exface
   ```

2. Run `php composer.phar update` as usual. This should fail with a fatal error and thats okay
(e.g. `Declaration of Monolog\Logger::... must be compatible with Psr\Log\LoggerInterface::...`). 
The packages and the autoloader are already updated at this point, 
and the apps to install are kept in `vendor/axenox/packagemanager/LastInstall.temp.json`.

2. Run this command from the installation folder (i.e. "C:\EDF\wamp\www\exface\exface"):
   ```
   php vendor/axenox/packagemanager/bin/composer-script.php composerFinishInstall
   ```
   If you had the legacy callbacks in your root `composer.json`, this replaces them with the new `@php` scripts and prints a notice 
for every replaced entry:
   ```
   MIGRATION: replaced legacy Composer callback "axenox\PackageManager\StaticInstaller::composerFinishInstall" 
   in "scripts.post-update-cmd" of the root composer.json by "@php vendor/axenox/packagemanager/bin/composer-script.php composerFinishInstall"
   ```
   
3. All later `composer install/update` runs work without manual steps.

**Important** - Do not use `composer update --no-scripts` for this migration: while it would avoid the crash it also skips
all the scripts in your `composer.json` - and you would have to run them manually.

## Why crash and manual run?

Composer reads the scripts of the root `composer.json` once, when it starts. It also loads the old `StaticInstaller` class 
during the first package event, before the new version of the package manager is installed. So during the first update, 
nothing in the new package manager can replace the legacy callback before it starts the workbench inside the Composer process.

Consequently, if you migrate `composer.json` by hand before the first update (see the snippet above), no manual run is needed.