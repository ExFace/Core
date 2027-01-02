# Roadmap: lazy refresh with user data

This page describes how an editable `DataSpreadSheet` keeps unsaved changes while its data is refreshed from the
server, and why we do not merge this data on the server.

It replaces the idea of [joining task data in ReadData](../Task_data_joins/index.md), which is deprecated.

## Problem

An editable `DataSpreadSheet` with unsaved changes would lose them whenever its data is loaded again - e.g. if the user
adds a new related object (a `Location` of a report) in the same dialog and all tables of the dialog must show new rows
for it. The workaround was to save the whole report first. This gives the user no feedback and fails if required
fields are still empty.

The goal: refresh the data from the server and keep the unsaved changes of the user. Nothing is saved on the way.

## What it does

Two properties of the `DataSpreadSheet` control the behavior:

| Property | Meaning |
|---|---|
| `lazy_loading_merges_user_data` | `true` turns the feature on. Default is `false` - the refresh drops unsaved changes as before. |
| `lazy_row_matching_attribute_aliases` | Attributes, that identify a row. Required if the feature is on. They must be columns of the spreadsheet (hidden is fine). Use raw keys, not labels. |

```json
{
  "widget_type": "DataSpreadSheet",
  "object_alias": "app.Planning.EVENT",
  "lazy_loading_merges_user_data": true,
  "lazy_row_matching_attribute_aliases": ["REPORT", "TASK"],
  "columns": [
    {"attribute_alias": "REPORT", "hidden": true},
    {"attribute_alias": "TASK", "hidden": true},
    {"attribute_alias": "NAME"}
  ]
}
```

The flow in the front-end (shared code in `JExcelTrait`, used by UI5 and jEasyUI):

1. Before a lazy loading request is sent, the spreadsheet checks for unsaved changes. If there are some and the
   feature is on, it remembers only the changed rows and in each of them only the changed cells (raw values),
   identified by the matching attributes.
2. The server answers as for any other read: it does not know anything about the user data.
3. The data setter treats the server data as the initial data. It looks up every remembered row with changes in the
   fresh data by its matching values and sets the changed cells like a manual edit. This marks them as changed and
   validates them, so closing the dialog still warns and a save button with `input_rows: "changed"` still sends
   exactly the changed rows.
4. Rows only present in the remembered data are dropped. If they had changes, the user gets a message to check the
   entries. The same happens for changed rows without values in the matching columns.

Containers (e.g. dialogs) may refresh despite unsaved changes of such a spreadsheet, because they are not lost.

If the configuration does not match, the platform reacts as follows (checked when the widget is loaded):

- `lazy_loading_merges_user_data` without matching attributes (or with an alias, that is not a column) throws a
  `WidgetConfigurationError`.
- Matching attributes without the feature, or the feature with `lazy_loading: false` have no effect and are logged as
  notices.

## Why not join the data on the server?

We implemented the opposite first: the spreadsheet sent its rows as `prefill` marked with `user_input: true`, a
`ReadData` join with `join_data_sheet: "[#~task:prefill#]"` merged them and the response was marked as user input
again. It worked, but we are going back to the front-end approach for these reasons:

- **The server must learn about user input everywhere.** Data sheets got a `user_input` flag, which data mappers,
  joins, the response writer and the join rules had to respect. All of this is only relevant for one widget.
- **Joins got a second responsibility.** A join combines data from data sources. Deciding whose values win for data
  typed by a user, mixed with merge rules, key protection and `inherit_columns` pitfalls, made the configuration
  hard to understand for app designers.
- **The facades needed to know the join configuration.** To find its rows again, the spreadsheet had to analyze the
  joins of its lazy loading action (`iJoinTaskData`).
- **Trust.** The flag and the data come from the browser and can be manipulated. The server would have to handle
  crafted `prefill` sheets safely.
- **Transport.** Large sheets had to be sent as POST, which required changes in the server adapter of the UI5 facade.
- **Rows without UID.** New rows, that are not saved yet, needed special handling while merging on the server.

The front-end approach needs no change of the server logic: `ReadData` and its joins stay as they were. In
particular, `ReadData` does not resolve task placeholders like `[#~task:prefill#]` in its `joins`: that would send
data entered by users to the server and use it in the configuration of the action. This was removed on purpose.
The approach with task data in joins was never part of a released version, so removing it is not a breaking change
and nothing needs to be migrated.

## Decisions and limitations

The merge happens in the browser, so some things work differently from a server-side merge. These decisions are
intentional:

- **User values win.** For a changed cell the value of the user replaces the value of the refreshed data - even
  if the server value changed in the meantime. Cells the user did not change take the new server values.
- **Rows only in the user input are dropped.** The refreshed data is the source of truth for which rows exist. If a
  changed row has no counterpart in it anymore (e.g. its location was removed), its changes are discarded and the
  user gets a message to check the entries. Rows added by the user cannot be kept this way. There is no use case
  for them yet - e.g. a server-side `right` join keeping user rows was never needed. If this changes, the
  spreadsheet needs a way to match rows without matching values (see open questions).
- **No conflict detection.** The merged rows carry the latest timestamps of the server because the refreshed data is
  the initial data. If another user changed a row in the meantime, saving the merged row does not report a
  conflict for the cells the user changed.
- **Matching needs values.** Changed rows without values in all `lazy_row_matching_attribute_aliases` columns cannot be
  matched. The user gets a message and their changes are not restored.

## Implementation notes

- `DataSpreadSheet::getLazyLoadingMergesUserData()` and `getLazyRowMatchingColumns()` provide the configuration
  to facades and validate it.
- `JExcelTrait::buildJsUserInputRemember()` is called by the facades right before a lazy loading request is sent.
  It does nothing if the feature is off.
- `UI5DataSpreadSheet` and `EuiDataSpreadSheet` call it in their data loader hooks.
- Actions processing only some rows (`input_rows: selected`) do not reset the changes of the other rows: the data getter
  remembers the row keys of the selected rows (`rememberSentRows()`), and once the action effect arrives,
  `markSentRowsHandled()` leaves these rows out when the changes are remembered and merged (`rememberUserInput()`).
  The initial data is not reset in this case, so `hasChanges()` stays `true` for the other rows and they are merged into
  the refreshed data. Rows are matched by the row matching attributes, so selected rows without values in these
  columns (e.g. new rows) cannot be left out. Without row matching attributes and for all other `input_rows` modes
  the whole data becomes the initial data as before.
- The UI5 data configurator only refreshes after an action if no unsaved changes would be lost
  (`buildJsEditableChangesLostOnRefreshChecker()`). A spreadsheet merging its changes reports, that nothing is lost, so
  the remaining changes of other rows do not block the refresh.
- Generic fixes made on the way stay: containers do not claim "not refreshed" after actions handling their changes
  themselves, `input_rows: "selected"` passes only the selected rows, and `DataSheet::merge()` matches rows without
  UIDs by position.

## Open questions

- Selected rows without values in the matching columns cannot be left out after an action: their changes are kept
  and reported as lost after the refresh. Should they be matched by their row position?
- The changes of a spreadsheet are not merged with new values of the server for the same cell: the user value wins.
  Is this always desired?
- The row matching needs values in all matching columns. Rows created in the UI without these values cannot be kept.
  Should the spreadsheet fall back to the row position?
