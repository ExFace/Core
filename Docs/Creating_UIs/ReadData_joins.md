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
  Joins are not responsible for unsaved user input of editable widgets - see
  [Unsaved user input](#unsaved-user-input-is-not-part-of-joins).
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
$rules = (new DataSheetJoinRules())
    ->addKeyPair('REPORT', 'REPORT')
    ->addKeyPair('EVENT_TYPE', 'EVENT_TYPE')
    ->addKeyPair('LOCATION', 'LOCATION')
    ->setJoinType(DataSheetJoinRules::JOIN_RIGHT)
    // Rules applied by `DataJoinMapping` for `join_on_columns`: original values win, keys are compared normalized
    ->setRequireSameObject(true)
    ->setRequireKeyPair(true)
    ->setFillMissingCells(true)
    ->setOverwriteLeftValues(false)
    ->setNormalizeKeys(true)
    ->setCaseSensitive(true)
    ->setMatchNullKeys(false);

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

| Rule | Default / existing `joinLeft()` behavior | Set by `DataJoinMapping` for `join_on_columns` |
|---|---|---|
| Matching cells (`setOverwriteLeftValues()`) | Right values overwrite left values | Original left columns win, including nulls |
| Key normalization (`setNormalizeKeys()`) | Compare raw scalar representations | Parse both sides with the left key data types |
| String keys (`setCaseSensitive()`) | Case-insensitive | Case-sensitive |
| Null keys (`setMatchNullKeys()`) | Match null and empty string | Never match |
| Object / row shape (`setRequireSameObject()`, `setFillMissingCells()`) | Legacy cross-object column joins; sparse rows retained | Same object required; absent cells filled with null |
| No keys (`setRequireKeyPair()`) | Combine rows by index for a left join without a relation path | Configuration error |

Every rule is independent and can be set separately. There is no preset: `DataJoinMapping` sets all rules of
the right-hand column explicitly. Use either constructor/setter keys or `addKeyPair()`,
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

## Unsaved user input is not part of joins

Joins only merge data from the data sources. They know nothing about values a user typed into an editable
widget and did not save yet: the server does not see these values and must not decide, which of them win.
Task placeholders (`[#~task:param_name#]`) are intentionally **not** resolved in `joins` anymore: task data (input data
or prefill data of the current request) comes from the browser and resolving it would send data entered by users into
the configuration of the action.

An approach with task data in joins was implemented first: the `DataSpreadSheet` sent its rows to the server as
`prefill` and a `ReadData` join with `join_data_sheet: "[#~task:prefill#]"` merged them. It was dropped before
it was released in any version, so there is nothing to migrate. The server had to learn about user input everywhere
(data sheets, mappers, joins, responses) and the facades needed to know the join configuration of the lazy loading
action. Merging in the front-end is simpler: the spreadsheet remembers its rows before a refresh and puts the
changed cells back into the fresh data.

If an editable `DataSpreadSheet` must keep unsaved changes while it is refreshed (e.g. after the user added a new
location in the same dialog and the spreadsheet needs new rows for it), set `lazy_loading_merges_user_data` and
`lazy_row_matching_attribute_aliases` on the widget - see the
[roadmap](../Roadmap/Lazy_refresh_with_user_data/index.md). The `ReadData` of the spreadsheet needs no special
configuration.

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
