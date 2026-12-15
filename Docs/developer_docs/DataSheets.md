# Data sheets

> [!NOTE]
> **TODO:** This page is a stub. A complete documentation of data sheets is still missing and should be added here:
> structure (columns, rows, filters, sorters, aggregations), reading and writing data, subsheets, transactions,
> data events, data collectors and mappers. Until then, see the PHPdoc of
> `exface\Core\Interfaces\DataSheets\DataSheetInterface` and `exface\Core\CommonLogic\DataSheets\DataSheet`.

## Merging sheets

`DataSheetInterface::merge($otherSheet, $overwriteValues = true, $addColumns = true)` combines two sheets of the **same
meta object**: values and (optionally) columns of the other sheet are added to the rows of this sheet. Typical callers are
`iPrefillWidgetTrait` (fresh data into prefill data), `CreateData`, `CallActionBehavior` and `CalculatingBehavior`
(calculated values back into the input data).

| Argument | Meaning |
|---|---|
| `$overwriteValues` | `TRUE`: values of the other sheet replace existing values. `FALSE`: existing values of this sheet win. |
| `$addColumns` | `TRUE`: columns that only exist in the other sheet are added. `FALSE`: only columns of this sheet are filled. |

### How rows are matched

| Situation | Behavior |
|---|---|
| Both sheets have the same UIDs in the same order - empty UIDs included | Rows are matched by **position**. This is the usual case if one sheet was calculated from the other. It also works for new rows, that do not have a UID yet. |
| Rows have UIDs in different order or only partly overlap | Rows are matched by UID. |
| Sheets have no UID column and the same number of rows | Rows are matched by position (left join). |
| Sheets have no UID column and a different number of rows | `DataSheetMergeError` |
| Several rows without UID cannot be matched by position | The legacy join by UID is performed and a **warning** is logged: empty UIDs match each other, so rows may be duplicated. |

Rows without UIDs are a regular case, since the rows of editable widgets (e.g. planned rows not created yet) are used as
input and prefill data. Do not rely on UID matching for them: keep the row order of both sheets identical (e.g. build the
other sheet from the first one via `extractSystemColumns()`), so the merge can match by position.

Merging does not throw an error for ambiguous rows without UIDs to keep existing logic working. Check the log for the
warning "Merging data sheets with N and M rows without UID values" if rows are duplicated unexpectedly.

## Unsaved user input

A data sheet can be marked as containing unsaved user input - values a user entered in the UI, that are not stored
in the data source yet. Typical example: the current rows of an editable `DataSpreadSheet` with unsaved changes.

- UXON: `"user_input": true` (only exported if `true`)
- PHP: `DataSheetInterface::hasUserInput()` and `setUserInput(bool)`

### Where the flag comes from

Facades set it: an editable spreadsheet with unsaved changes sends its current rows with every refresh as `prefill`
data with `"user_input": true`. A `ReadData` action can merge these rows into the data read from the data source via
`join_data_sheet: "[#~task:prefill#]"`. See
[Joining unsaved user input](../Creating_UIs/ReadData_joins.md#joining-unsaved-user-input).

### How the flag travels

| Operation | Behavior |
|---|---|
| `copy()`, `extract()`, UXON export/import | The flag is kept |
| `join()` | The result has user input if the joined (right) sheet has |
| Data mappers | The to-sheet has user input if the from-sheet has |
| `dataCreate()`, `dataUpdate()`, `dataSave()`, `dataReplaceByFilters()` | The flag is not changed - it is request state |

The facades report the flag back to the browser as `"user_input": true` in the data response, if the result sheet has
user input and the action did not modify data (`ResultInterface::isDataModified()` is `false`). After a write, the
values are stored, so they are not unsaved anymore. Actions modifying data must call `setDataModified(true)`.

### Rules for logic working with user input

- Missing columns may be added, but existing values must **never** be replaced by data from the data source -
  regardless of `isFresh()`. `DataCollector::enrich()` already follows this rule.
- Data mappers do not read anything for an empty sheet with user input - an empty user input sheet means the user has
  no rows. They also skip `refresh_data_after_mapping` and write a warning to the logbook.
- Joins never read a join sheet with user input again. On a match, the user values win over the data source -
  including `null`, because a user may have cleared a cell on purpose. Key columns are never overwritten. See
  `DataSheetJoinRules::createForMerge()`.

### Limits

- **Not for security:** the flag comes from the browser and can be manipulated freely. It only affects data returned
  to the same user and must never be used for permission checks. To know what a user really changed, compare the data
  with the data source on the server.
- **Sheet level only:** the flag marks the whole sheet, not single columns or cells. Columns the user did not edit
  (labels, timestamps) are sent along. Mappers decide which columns are taken over.
