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
