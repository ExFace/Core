# Privileged console commands

This authorization point decides which users may use the **privileged** permissions of `Console` widgets:

- regular expressions in `allowed_commands` that match any command (catch-all patterns like `/.*/`),
- command chains with `&&`, `||` and `|` in consoles with `"allow_chaining": true`.

Everything else a console allows (literal commands, commands with declared options, specific regular expressions) is available to every user who can open the console - this authorization point only grants the additional, risky permissions.

A policy does not make these permissions active all the time: it allows the user to switch on **privileged mode** in a console. The mode only applies to that console and ends automatically after a timeout. See [Console widget](../../../Widgets/Special_widgets/Console_widget.md#which-commands-are-allowed) for details.

CLI task queues (`CliTaskQueue`) never use privileged permissions, because they often run without an interactive user (e.g. from the scheduler). A catch-all entry in a queue is a configuration error, and queues do not support command chains. See [Console widget](../../../Widgets/Special_widgets/Console_widget.md#which-commands-are-allowed) for details.

The authorization point is restrictive:

- The `Default Effect` is `Deny`: if no policy applies to a user, the user is not privileged.
- The `Policy combining algorithm` is `Deny overrides`: an explicit `Deny` policy for a role wins over any `Permit`.
- Disabling the authorization point removes all privileged permissions - it does **not** grant them to everyone.

Core comes with one policy: **Privileged console commands for superusers** - `Permit` for the role `exface.Core.SUPERUSER`.

Switching privileged mode on and off and every use of a privileged permission is logged as a `notice` with the user, the console and the command. Like other notices (e.g. user logins), it only reaches the log file if the same request also logs something at or above `LOG.PERSIST_LOG_LEVEL` (default `critical`). To keep a permanent record of every privileged command, lower `LOG.PERSIST_LOG_LEVEL` to `notice` in the configuration of `exface.Core` - this will also persist all other notices and make the logs considerably larger.

## Grant privileged console commands to another role

Add a policy to this authorization point:

- Effect: `Permit`
- User role: the role, that should be privileged - e.g. a dedicated "Server administrator" role

## Take privileged console commands away from superusers

Add a policy with the effect `Deny` and the role `exface.Core.SUPERUSER`, or disable the Core policy. Consoles with a `security_level` of `strict` never offer privileged permissions, regardless of policies.
