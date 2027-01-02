# Login cases and conflicts

This page explains, how the workbench links its users with accounts of external identity providers (e.g. Microsoft
Entra ID, Google or any other OAuth 2.0 / OpenID provider) and lists the normal cases and edge cases, that can occur
when logging in. For every case, it explains when it happens, how the workbench reacts and what an admin can do if a
user cannot log in.

Authenticators of specific apps may add their own details. See e.g.
[Role sync cases and conflicts](https://github.com/axenox/Microsoft365Connector/blob/master/Docs/Role_sync_cases_and_conflicts.md)
in the Microsoft365Connector.

## Basics

The workbench links a workbench user with an external account via an entry in
`Administration > Users & Security > Users > Authenticators` (metaobject `exface.Core.USER_AUTHENTICATOR`). Such an
entry is called a "mapping" below. Every mapping belongs to one authenticator and contains:

- `Authenticator username` - the username of the external account (e.g. the login name or mail address). It can
change in the external system, e.g. after marriage.
- `Authenticator user id` - the stable id of the external account (e.g. the `sub` claim of OpenID or the `oid` in
Entra ID). It never changes for an account. It is saved automatically by the login. Admins should normally not enter
it by hand.
- `Disabled` - if set, this mapping cannot be used to log in.

Rules for mappings of one authenticator:

- An external user id can only be used in one mapping - across all users.
- A username without an id can only be used in one mapping - across all users.
- One workbench user may have multiple mappings with different ids (e.g. two external accounts).

### Which authenticators use external user ids?

Only authenticators, that can read a stable id of the external account, save and use it. Currently, these are the
OAuth 2.0 / OpenID authenticators of the [OAuth2Connector](https://github.com/axenox/OAuth2Connector/blob/master/Docs/index.md)
and all authenticators based on them (e.g. Microsoft 365 / Azure, Google).

All other authenticators (e.g. [LDAP](LDAP.md), [SSO via SQL](SSO_via_SQL.md), passwords) only use the username: they
skip step 1 of the search below and never save an id. For them, only the cases 1-3, 5, 8, 9 and 11 below are relevant.

### How the login finds the workbench user

The login searches strictly in this order. The next step is only used if the previous one found nothing:

1. the mapping with the external user id of the account
2. a mapping with the username of the account, that has no id yet
3. the workbench username (`USERNAME`) - after applying `username_replace_characters` of the authenticator

If a step finds a disabled user or more than one user, the login fails - there is no fallback to the next step.

## Login cases

| # | Case | When does it happen? | How does the workbench react? | What can the admin do if the login fails? |
|---|---|---|---|---|
| 1 | First login of a new user | No mapping and no workbench user match the external account. `create_new_users` is enabled. | A new workbench user and a mapping with username and id (if supported) are created. | - |
| 2 | First login, no user creation | Like case 1, but `create_new_users` is disabled. | Login fails: "no workbench user ... exists". | Create the workbench user with a matching username (or add a mapping with the external username to an existing user) or enable `create_new_users`. |
| 3 | Existing workbench user without mapping | The workbench username matches the external username (step 3), the user has no mapping with another id. | Login works. A mapping with username and id (if supported) is created. | - |
| 4 | Old mapping without id | Mapping was created before the id was saved, or was entered by hand. Found by username (step 2). | Login works. The id is saved in this mapping. | - |
| 5 | Regular login | Mapping with this id exists (step 1). Without ids: mapping with this username exists (step 2). | Login works. `LAST_AUTHENTICATED_ON` is updated. | - |
| 6 | Username changed in the external system | The account was renamed. The mapping still has the old username, but the same id. | Login works (found by id). The username of the mapping is updated, the rename is logged as info. | - |
| 7 | Id cannot be read | The authenticator supports ids, but cannot read it - e.g. unusual token contents or provider problems. | A warning is logged. The login works by username only (steps 2 and 3), no id is saved. | Check the warning in the logs. |
| 8 | Workbench user disabled | The user is disabled or his `DISABLE_DATE` has passed (e.g. by a role sync). | Login fails with "User ... is disabled". | If the user should have access again, enable the user. |
| 9 | Mapping disabled | `Disabled` is set in the mapping, that the login finds (the mapping with the id, otherwise the one with the username and no id). | Login fails: "Authenticator ... disabled for username ...". | Check why it was disabled. Remove the flag only if the mapping is correct. |
| 10 | Successor with an old username (leaver/successor) | A new external account (new id) has a username equal to the workbench username of a user, who already has a mapping with another id. Typical: an employee left, a successor gets the same mail address. | Login fails: "... is already bound to another external account ...". The successor does not get the access and roles of the former employee. | **Same person with a new external account:** delete the old mapping or empty its `Authenticator user id`. **Different person:** create a separate workbench user for the successor and add a mapping with his external username (without id) to this user. The next login saves the id. |
| 11 | Reused username, different workbench username | Like case 10, but the workbench username of the former employee does not match the external username. | The old mapping is not used (different id). A warning is logged: "The external username ... was already used by another external account ...". The successor is treated as a new user: case 1 or 2. | If this is the same person with a new external account: delete the old mapping or empty its `Authenticator user id`. Otherwise see case 2. |
| 12 | Same username in several mappings, no id known | Only if the id cannot be read (case 7) and mappings with ids of different users share the same username - e.g. an old and a new account. | Login fails: "more than one user has the AUTHENTICATOR_USERNAME ...". | Fix the reason for case 7. Delete mappings of accounts, that do not exist anymore. |
| 13 | Account of another user | The id of the external account is saved in the mapping of another workbench user (e.g. entered by hand). | The user is logged in as the owner of the id (step 1) - not as the user with the matching username. | Find the mapping with this id (search by `Authenticator user id`) and correct it: delete it or empty the id at the wrong user. |
