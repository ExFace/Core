# Enriching ReadData with joins

`exface.Core.ReadData` can join additional data into its result before output mapping. A right join
can show an existing event or an unsaved row for each event type and location required by a report.
There is no separate template-row mechanism: these are ordinary in-memory joins.

## Requirements and principles

- Configure matching keys explicitly with `join_on_columns`. All key pairs must match.
- Configure source restrictions separately with `join_on_filters`. Matching keys never implicitly
  restrict the source read.
- Map source objects into the destination object's shape with `join_data_sheet_mapper`.
  This mapper can contain its own joins.
- For server joins, keep original values when rows match, even null, empty string, zero and false. Append right-only
  columns. On an unmatched right row, retain mapped values and copy right keys into left key columns.
  Unsaved user input is the exception: its values win on a match - see
  [Joining unsaved user input](#joining-unsaved-user-input).
- Keep one result row for every match. Joining does not deduplicate distinct records with the same keys.
- Read through DataSheets so data access policies and behaviors remain applicable.
  The feature does not generate a single cross-source SQL query.

| Join | Rows retained |
|---|---|
| `left` (default) | Every original row, with all matching right rows |
| `right` | Every right row, with all matching original rows; unmatched original rows are dropped |
| `inner` | Matching pairs only |

With `join_on_columns`, null keys never match. Keys are normalized using the left key's data type
and strings compare case-sensitively. Both sheets must use the same object after source mapping.

## Components and interfaces

| Component | Responsibility |
|---|---|
| `DataSheet` | One rules-driven engine for matching, relation-column rebasing, aggregation and row retention |
| `DataSheet::join()` | Apply the rules-driven join in place and return the left sheet |
| `DataSheet::joinLeft()` | Backward-compatible in-place adapter, restricted to left retention |
| `DataSheetJoinRules` | Hold key pairs, join type, relation path, aggregators and explicit matching/overwrite options |
| `DataJoinMapping` | Resolve restrictions, read and optionally map the source, then invoke the join engine |
| `DataSheetMapper` | Execute mappings in registration order and retain existing duplicate-row post-processing |
| `DataFilterToColumnMapping` | Transfer filter values into columns by broadcasting a single value or assigning multiple values by position |
| `ReadData` | Read unpaged, apply joins in order, load missing requested related values, sort and page |
| `DataCollector` | Load related values through available relation keys rather than nonexistent template-record UIDs |

The PHP API uses **column names**; UXON resolves **expressions** into column names:

```php
$rules = DataSheetJoinRules::createForEnrichment()
    ->addKeyPair('REPORT', 'REPORT')
    ->addKeyPair('EVENT_TYPE', 'EVENT_TYPE')
    ->addKeyPair('LOCATION', 'LOCATION')
    ->setJoinType(DataSheetJoinRules::JOIN_RIGHT);

$result = $existingEvents->copy()->join($mappedTemplate, $rules);
```

### Compatibility and small rule variations

`join()` is the single rules-driven implementation. `joinLeft()` translates its positional
arguments into rules and delegates to it, rejecting non-left retention. Both update and return
the left sheet without modifying the right sheet. Copy explicitly before joining when the
original left sheet must remain unchanged, as in the example above and in mapped enrichment joins.
Do not mark `joinLeft()` deprecated: internal relation/subsheet reads and merge operations use it.+

Both entry points preserve the left sheet's freshness stamp and data-source row counter. Columns
receiving joined values are marked fresh; untouched columns keep their freshness. The source
counter does not describe the joined result; use `countRows()` for that. `ReadData` calculates
joined totals separately before paging.

| Rule | Default / existing `joinLeft()` behavior | `createForEnrichment()` |
|---|---|---|
| Matching cells | Right values overwrite left values | Original left columns win, including nulls |
| Key normalization | Compare raw scalar representations | Parse both sides with the left key data types |
| String keys | Case-insensitive | Case-sensitive |
| Null keys | Match null and empty string | Never match |
| Object / row shape | Legacy cross-object column joins; sparse rows retained | Same object required; absent cells filled with null |
| No keys | Combine rows by index for a left join without a relation path | Configuration error |

Customize comparison and precedence with `setOverwriteLeftValues()`, `setNormalizeKeys()`,
`setCaseSensitive()` and `setMatchNullKeys()`. Use either constructor/setter keys or `addKeyPair()`,
not both. `getKeyPairs()` returns `left`/`right` column-name pairs.

Relation paths and aggregate-like processing use the same engine. Column aggregators require a
single aggregated left key and a non-aggregated right key; unsupported combinations raise errors
instead of silently ignoring rules. Right retention through a relation path is not supported.
`joinLeft()` rejects rules requesting right or inner retention; use `join()` for those operations.

`DataSheetInterface` now declares `join()`.

## Join configuration

| Property | Meaning |
|---|---|
| `join` | `left`, `right` or `inner` |
| `join_on_columns` | Nonempty array of matching pairs; `left` belongs to the current destination, `right` to the source **after** mapping |
| `join_on_filters` | Pairs transferring restrictions from the destination to the source **before** mapping |
| `join_data_sheet` | Optional source sheet with its own object, columns, filters and sorters |
| `join_data_sheet_mapper` | Optional mapper from the source object to the destination object, including nested joins |

At least one source property is required. With only a mapper, its `from_object_alias` supplies the
source. When both properties are configured, their source objects must agree. The mapper's
`to_object_alias` must match the current destination object.

The same `joins` array works on a `DataSheetMapper`, including input/output mappers. Put mappings
that create destination keys **before** joins that use those keys. The mapper does not reorder them.
Missing destination keys raise a configuration error and are explained in the logbook.

The existing `join_input_data_on_attribute` and `join_data_sheet_on_attribute` properties retain
legacy single-key behavior, including cross-object joins and right-value overwrite. Legacy right
joins still swap the sheets, retaining the join source's object. The rules-driven engine is shared,
not a second matching implementation. Do not mix legacy key properties with `join_on_columns`.
Mapped sources, filter transfers and inner joins require `join_on_columns`.

### Source restrictions

For each `join_on_filters` pair:

1. Use the left expression's exact-equality (`==`) or IN (`[`) restriction from effective request
   and fixed-action filters. Intersect multiple restrictions connected by AND.
2. Otherwise use distinct, non-null, nonempty values of the corresponding destination column.
3. If neither a usable restriction nor a fallback column is available, raise a configuration error.
   An available column with no usable values means an empty source, not an unrestricted read.

Relevant OR groups and unsupported comparators are rejected rather than translated into different
restrictions. Unrelated OR groups remain untouched. Existing source-sheet filters are retained.
Transferred restrictions are ANDed with the source filters, preserving any OR group inside them.
For populated mapped sources, the combined filters are applied to the supplied rows before mapping.
Missing filter data is collected when reading missing data is allowed; otherwise it must already
be present. If no supplied rows remain, the source is not reread and no templates are invented.
Filter expressions need not be selected as columns. A reverse-relation eligibility filter must not
become a SELECT column just because a filter-to-column mapping consumes it.

## Complete example: events for a report

The following illustrative `app.Planning` objects are not included in Core. `EVENT_TYPE` has a
reverse relation to `REPORT_TYPE_EVENT_TYPE`, which links event types to report types. Reports have
locations through `REPORT_LOCATION`. Adapt these aliases to your app.

```json
{
  "widget_type": "DataSpreadSheet",
  "object_alias": "app.Planning.EVENT",
  "lazy_loading_action": {
    "alias": "exface.Core.ReadData",
    "joins": [
      {
        "join": "right",
        "join_on_columns": [
          {"left": "REPORT", "right": "REPORT"},
          {"left": "EVENT_TYPE", "right": "EVENT_TYPE"},
          {"left": "LOCATION", "right": "LOCATION"}
        ],
        "join_on_filters": [
          {"left": "REPORT", "right": "REPORT_TYPE_EVENT_TYPE__REPORT_TYPE__REPORT__ID"}
        ],
        "join_data_sheet_mapper": {
          "from_object_alias": "app.Planning.EVENT_TYPE",
          "to_object_alias": "app.Planning.EVENT",
          "inherit_columns": false,
          "column_to_column_mappings": [
            {"from": "ID", "to": "EVENT_TYPE"},
            {"from": "'PLAN'", "to": "DATE_CATEGORY"}
          ],
          "filter_to_column_mappings": [
            {"from": "REPORT_TYPE_EVENT_TYPE__REPORT_TYPE__REPORT__ID", "to": "REPORT"}
          ],
          "joins": [
            {
              "join": "inner",
              "join_on_columns": [
                {"left": "REPORT", "right": "REPORT"}
              ],
              "join_on_filters": [
                {"left": "REPORT", "right": "REPORT"}
              ],
              "join_data_sheet_mapper": {
                "from_object_alias": "app.Planning.REPORT_LOCATION",
                "to_object_alias": "app.Planning.EVENT",
                "inherit_columns": false,
                "column_to_column_mappings": [
                  {"from": "REPORT", "to": "REPORT"},
                  {"from": "LOCATION", "to": "LOCATION"}
                ]
              }
            }
          ]
        }
      }
    ]
  },
  "filters": [
    {"attribute_alias": "REPORT", "comparator": "=="},
    {"attribute_alias": "DATE_CATEGORY", "comparator": "==", "value": "PLAN"}
  ],
  "columns": [
    {"attribute_alias": "REPORT", "hidden": true},
    {"attribute_alias": "LOCATION__LABEL"},
    {"attribute_alias": "EVENT_TYPE__LABEL"},
    {"attribute_alias": "DATE_CATEGORY"},
    {"attribute_alias": "NAME"},
    {"attribute_alias": "START_DATE"},
    {"attribute_alias": "END_DATE"}
  ],
  "buttons": [
    {"action_alias": "exface.Core.SaveData", "input_rows": "changed"}
  ]
}
```

Supply one report value for this example. The eligibility filter selects the event types and the
nested inner join adds that report's locations. The outer right join matches existing events.
The quoted constant `"'PLAN'"` fills template date categories; a main-read filter alone does not.

The equivalent relational shape for one report is:

```sql
WITH template AS (
  SELECT r.Id AS REPORT, et.Id AS EVENT_TYPE, rl.LocationId AS LOCATION
  FROM EventType et
  JOIN ReportTypeEventType rte ON rte.EventTypeId = et.Id
  JOIN Report r ON r.ReportTypeId = rte.ReportTypeId
  JOIN ReportLocation rl ON rl.ReportId = r.Id
  WHERE r.Id = :report
)
SELECT e.*, t.*
FROM (SELECT * FROM Event WHERE ReportId = :report AND DateCategory = 'PLAN') e
RIGHT JOIN template t
  ON e.ReportId = t.REPORT
  AND e.EventTypeId = t.EVENT_TYPE
  AND e.LocationId = t.LOCATION
```

The platform reads separate sheets rather than executing this SQL. The requirement is one template
combination per report, event type and location. Eligibility filters can act like EXISTS: duplicate
authorizing paths must not manufacture additional combinations. Ensure unique report/location
pairs, or use source grouping or explicit mapper deduplication. The join preserves multiplicity,
including distinct existing events for one combination.

`inherit_columns: false` prevents source IDs and timestamps becoming event identity/system columns.
Existing events keep their UID and concurrency values; unmatched templates have no event UID.
An empty main read still produces eligible templates; empty sources do not manufacture templates.
Joins do not save anything. Validate changed-row saving and dialog subsheets in the owning app.

## Joining unsaved user input

An editable `DataSpreadSheet` can keep unsaved edits while it is refreshed from the server - e.g.
after the user added a new location in the same dialog and the spreadsheet needs new rows for it.
Nothing is saved during the refresh.

How it works:

1. Whenever the spreadsheet has unsaved changes, it sends its current rows with every refresh as
   `prefill` data marked as user input (`"user_input": true`). This works in UI5 (standard online
   server adapter) and jEasyUI.
2. A `ReadData` join with `join_data_sheet: "[#~task:prefill#]"` merges these rows into the data read
   from the server. Without unsaved changes the placeholder is empty and the join is skipped.
3. The response is marked as user input too. The spreadsheet finds its changed rows in the merged data
   again via `row_key_attribute_aliases` - or, if not set, the `left` keys of the `join_on_columns` of that
   join (UID column as last fallback). The changed cells stay marked, so closing
   the dialog still warns and a save button with `input_rows: "changed"` still saves exactly the changed rows.

Actions without such a join simply ignore the prefill data - the refresh drops the edits as before.

Task placeholders (`[#~task:prefill#]`, `[#~task:data#]`, `[#~task:input#]` or the name of any other task parameter) are
rendered when the action runs. Any other `[#...#]` placeholder in `joins`, including a typo like `[#~taks:prefill#]`,
makes the `ReadData` throw an error.

The design of this feature, open questions and the technical background are described in the
[roadmap](../Roadmap/Task_data_joins/index.md).

```json
{
  "widget_type": "DataSpreadSheet",
  "object_alias": "app.Planning.EVENT",
  "editable": true,
  "editable_changes_reset_on_refresh": false,
  "allow_to_add_rows": false,
  "allow_to_delete_rows": false,
  "paginate": false,
  "columns": [
    {"attribute_alias": "ID", "hidden": true},
    {"attribute_alias": "REPORT", "hidden": true},
    {"attribute_alias": "TASK", "hidden": true},
    {"attribute_alias": "TASK__LABEL"},
    {"attribute_alias": "NAME", "editable": true}
  ],
  "lazy_loading_action": {
    "alias": "exface.Core.ReadData",
    "joins": [
      {
        "join": "left",
        "join_data_sheet": "[#~task:prefill#]",
        "join_on_columns": [
          {"left": "REPORT", "right": "REPORT"},
          {"left": "TASK", "right": "TASK"}
        ],
        "join_data_sheet_mapper": {
          "from_object_alias": "app.Planning.EVENT",
          "to_object_alias": "app.Planning.EVENT",
          "inherit_columns": false,
          "column_to_column_mappings": [{"from": "NAME", "to": "NAME"}]
        }
      }
    ]
  }
}
```

Put the user input join **last**: all keys must exist before it runs. A constant needed as a key (e.g.
`'PLAN'`) must be produced by a mapper of an earlier join - the `output_mapper` of the action runs too late.

### Merge rules

- User input is never read again: `refresh_data_after_mapping` and reading missing rows are skipped
  for it automatically.
- On a match, the mapped user values win over the server values - even if the user cleared a cell.
  The `join_on_columns` keys are never overwritten.
- The mapper only needs the columns to take over from the user. The keys are added automatically
  for mappers with the same from- and to-object. They must be part of the spreadsheet columns, even if
  hidden: use raw relation keys like `TASK`, not labels like `TASK__LABEL`.
- Without a mapper, every column the UI sent overwrites the server values (except the keys).

### Rows without a match

| Join | Server rows without user row | User rows without server row |
|---|---|---|
| `left` (recommended) | kept - e.g. new rows for a new location | dropped: the server is the source of truth |
| `right` | dropped | kept - e.g. rows added by the user |
| `inner` | dropped | dropped |

Do not use the `left` join for spreadsheets, that allow users to add rows: their new rows would be lost.

### Choosing `inherit_columns`

The mapper's from- and to-object are the same, so it would inherit all columns by default. Every
inherited column would then overwrite the server value of a matched row.

| `inherit_columns` | Risk |
|---|---|
| `all` (default) | Outdated labels, formulas, read-only and calculated columns, the UID and the timestamp come from the UI. Only new rows reflect the server state. |
| `own_attributes` | Same as `all`, minus related columns like labels. |
| `own_system_attributes` / `all_system_attributes` | UID and timestamp come from the UI. If another user created the row in the meantime, the UI sends no UID and saving creates a duplicate. |
| `false` (recommended) | UID and timestamp come from the server - see the limitations below. |

### Refresh triggers

- Set `editable_changes_reset_on_refresh` to `false` on the spreadsheet. Otherwise UI5 asks the user
  to discard the edits before refreshing.
- The spreadsheet identifies its changed rows by the `left` keys of `join_on_columns` automatically, if all
  of them are columns of the spreadsheet (hidden is fine). Set `row_key_attribute_aliases` only if other
  columns are needed. Otherwise the UID column is used - this does not work for template rows without a UID:
  refreshing such a changed row shows an error and its cells are no longer marked as changed.
- If a changed row is no longer part of the refreshed data (e.g. its location was removed), the user
  gets a hint, that its unsaved changes were discarded.
- A button changing related data (e.g. adding a location) must list the spreadsheet in its
  `refresh_widgets`. Otherwise UI5 does not refresh an editable widget with unsaved changes after the action.
- A dialog containing such a spreadsheet is refreshed by action effects even if the spreadsheet has unsaved
  changes: they are not lost, so they do not block the refresh like other unsaved changes in the dialog.

### Limitations

- The merged rows carry the latest server timestamps. If another user changed a row in the meantime,
  saving does not report a conflict.
- The `user_input` flag comes from the browser. It only affects the data returned to the same user
  and must never be used for permission checks.

## Filter-to-column broadcasting and positional mapping

| Values / existing destination | Behavior |
|---|---|
| No values | No change |
| One value | Fill all destination rows |
| Several values, equal row count | Assign by position |
| Several values, unequal row count | Raise a mapping error |

Filter-to-column mappings do not multiply existing rows. A single report value fills every mapped
event-type row; the nested join supplies the matching locations.

A count-mismatch error identifies the source filter, destination column and both counts. It
explains that one value fills all destination rows, while multiple values require one value per
destination row for positional mapping. If a single parent value was expected, check the
values supplied by the source filter.

For UI loading, mark mandatory filters as `required`. Required filters prevent loading with
empty values, but do not restrict the number of selected values or themselves retry a blocked load.
For a filter populated asynchronously from a widget link (for example, a combo that first resolves
its selected key to a label), set `apply_on_change` to `true` when the data widget should load
automatically once that filter becomes ready. Otherwise an explicit refresh may be needed even
though the filter has acquired its value.

For several reports, an IN eligibility filter selects the union of eligible event types, not the
individual report/type pairs. Map actual report/type pairs from a source and join on both keys.
A later report/location join cannot recover the lost eligibility relation.

Without `from_comparator`, filter mappings accept `=`, `==` and `[`. An explicit comparator keeps
its meaning. `to_single_row` concatenation runs before broadcasting. An empty destination
retains `create_row_in_empty_data` behavior, unlike an empty join-source query, which remains empty.

## Sorting, paging and limitations

ReadData reads all matching main rows with offset zero, applies joins, then loads missing requested
forward-relation values through available keys using `DataCollector`. It preserves nonempty related
values. This targeted related-value loading is separate from original-cell precedence during joins.

Sort order is requested sorters (or applicable object defaults), then unused left-key attributes in
join configuration order, then the UID if available. Use attribute keys for ReadData joins.
Finally, the action slices the requested page. Totals reflect joined rows before slicing, including
pages beyond the end; the result message counts returned rows. Output mapping follows normally.
Joined reading works on a copy: its helper columns, tie-breaker sorters, rows and paging changes
do not modify the sheet passed to `readWithJoins()`, even if a source read fails.
Fixed action filters are not saved as request-only window-context filters.

- Joined reads load complete matching datasets before paging. Restrict sources and assess volume.
- ReadData joins reject aggregations and footer totals before reading the main sheet.
- Mapper deduplication defaults are unchanged. ReadData executes joins without adding deduplication.
- Related loading covers requested forward relations with available keys, not arbitrary collections.
- No facade changes are required by the join implementation. Validate filter initialization, editing,
  saving and authorization in the owning app's application-level tests.
