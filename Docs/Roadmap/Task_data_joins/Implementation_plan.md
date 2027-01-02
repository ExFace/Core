# [deprecated] Implementation plan: task data joins in ReadData

> [!WARNING]
> **Deprecated:** this plan was dropped. See [Lazy refresh with user data](../Lazy_refresh_with_user_data/index.md).

## Core idea

Only the browser knows, whether data contains user input: the facade element knows, if the user changed anything.
This information is transported to the server **inside the data sheet** as `user_input: true` and is available to all
server logic via `DataSheet::hasUserInput()`.

- A sheet with user input may be enriched (missing columns added), but its existing values are never replaced by data
  from the data source.
- When user input is joined with server data, the user input wins on a match.
- The flag is request state: write operations do not reset it. The facade reports it in a response only if the action
  did not modify data (`ResultInterface::isDataModified()`).

`DataSheet::isFresh()` stays unchanged. It tells, whether the values match the last read - not, where they came from.
A prefill sheet with user values counts as fresh, because `importUxonObject()` adds its rows via `addRows()`.

## Status quo before the implementation (after `af58696c9` and `c29650dd4`)

The table lists the state this plan started from and the gap each step closes. See the [roadmap](index.md) for the
problem and the open questions.

| Component | Current behavior | Gap for this feature |
|---|---|---|
| `DataSheet` | Knows only `isFresh()`. Sheets created from UXON with rows are fresh. | No way to tell user input from server data. |
| `TaskParamsPlaceholders` | `[#~task:prefill#]` and `[#~task:data#]` / `[#~task:input#]` resolve to the exported data sheet as JSON. Without data they resolve to `null` (rendered as `""`). Constants now exist in `AbstractAjaxFacade`. | Values are not escaped by default. |
| `ReadData::perform()` | Converts `joins` to JSON, renders `[#~task:...#]` placeholders, parses JSON again. | Without escaping, the rendered JSON breaks the surrounding JSON string. |
| `DataJoinMapping::setJoinDataSheet()` | Accepts `UxonObject` only. | A placeholder is always rendered into a string, so we get a `TypeError`. |
| `DataJoinMapping::readJoinDataSheet()` | Without a mapper: calls `dataRead()` on the join sheet if it is not fresh or `join_on_filters` exist. | `dataRead()` replaces the rows - user input is lost. |
| `DataJoinMapping::map()` with `join_on_columns` | Looks up the right key columns in the **mapped** join sheet. | A mapper that only lists overwritable columns fails with "Missing JOIN key". |
| `DataSheetJoinRules::createForEnrichment()` | `overwriteLeftValues = false`: on a match, the left (server) values win, including `null`. | User input (right side) must win for the mapped columns, but never for the key columns. |
| `DataSheetMapper::map()` | Creates a new to-sheet. `prepareFromSheet()` reads **all** rows of the from-object, if the from-sheet is empty. `refresh_data_after_mapping` re-reads the to-sheet. | The to-sheet does not know about user input. An empty user input sheet triggers a full read. A refresh replaces user values. |
| `output_mapper` of `ReadData` | Runs after all joins. | `DateKind` is set too late to be used as a key of the task data join. |
| `JExcelTrait` (core, used by UI5 **and** jEasyUI) | The data setter stores loaded rows as `_initData`. `hasChanges()` compares the current cells with `_initData`. | After a merged reload, the user values become the new "initial" values: they are still visible, but no longer count as unsaved changes. |
| UI5 data loader / `UI5DataConfigurator` | Does not send current rows. Does not refresh an editable widget with unsaved changes, unless the button lists it in `refresh_widgets`. | Must send rows with `user_input: true`, if there are changes. |
| jEasyUI data loader (`EuiDataElementTrait`) | Loads via POST, does not send current rows. Refreshes regardless of unsaved changes. | Must send rows with `user_input: true` - today a refresh simply drops the user input. |
| `buildResponseData()` (UI5 / jEasyUI facade) | Returns rows, totals, paging info. | Does not tell the browser, that the result contains merged user input - done by `AbstractAjaxFacade` for the whole response. |

## Target data flow

```mermaid
sequenceDiagram
    participant UI as DataSpreadSheet (UI5 / jEasyUI)
    participant MW as DataUrlParamReader
    participant RD as ReadData
    participant R as TaskParamsPlaceholders
    participant J1 as DataJoinMapping (server join)
    participant J2 as DataJoinMapping (user input join)

    UI->>UI: hasChanges()?
    UI->>MW: refresh: filters + prefill {rows, user_input: true}
    MW->>RD: HttpTask with setPrefillData() - sheet.hasUserInput() = true
    RD->>R: render joins UXON (escaped)
    R-->>RD: join_data_sheet = "{...prefill sheet incl. user_input...}"
    RD->>RD: read main sheet (Event)
    RD->>J1: map() - right join with EventType x Location
    J1-->>RD: all planned rows incl. new Location
    RD->>J2: map() - left join with the prefill sheet
    Note over J2: user input is never re-read<br/>mapper carries user_input over<br/>key columns added automatically<br/>mapped user columns overwrite server values, keys stay
    J2-->>RD: merged rows, result.hasUserInput() = true
    RD-->>UI: data result incl. user_input: true
    UI->>UI: show merged rows, keep "unsaved changes" state
```

## Who decides what

| Concern | Owner | Configured / decided by |
|---|---|---|
| Whether there is user input | Facade element (JS) | `hasChanges()` in the browser - transported as `user_input` in the sheet |
| Which rows belong together | `join_on_columns` | App designer |
| Which user columns may overwrite server values | `join_data_sheet_mapper` (its column mappings) | App designer |
| How matched rows are merged | `DataSheetJoinRules` | `DataJoinMapping` picks the rules depending on `hasUserInput()` of the join sheet |
| That user values are never re-read or overwritten | `DataSheet` flag, respected by `DataJoinMapping`, `DataSheetMapper` and `DataCollector` | Framework - no configuration |
| Whether a widget with unsaved changes is refreshed | `refresh_widgets` of the button | App designer |
| Whether the refresh asks to discard unsaved changes | `editable_changes_reset_on_refresh` of the spreadsheet | App designer - set to `false` |
| How the browser finds its changed rows in the merged result | `row_key_attribute_aliases` of the `DataSpreadSheet` | App designer - same columns as the left keys of `join_on_columns`, fallback: UID column |

### Layers and what each one knows

```mermaid
flowchart LR
    F["Facade<br/>(JExcelTrait, UI5, jEasyUI)"] -- "prefill sheet<br/>user_input: true" --> RD[ReadData]
    RD -- "rendered placeholder<br/>= JSON string" --> DJ[DataJoinMapping]
    DJ -- "from-sheet<br/>(flag included)" --> M[DataSheetMapper]
    M -- "to-sheet<br/>(flag carried over)" --> DJ
    DJ -- "createForMerge() /<br/>createForEnrichment()" --> R[DataSheetJoinRules]
    RD -- "result<br/>user_input: true" --> F
```

| Layer | Knows | Does not know |
|---|---|---|
| Facade | whether the user changed anything | joins, join keys, mappers, merge rules, which action merges |
| `ReadData` | which joins use `[#~task:...#]` placeholders, how to render them | how a join merges |
| `DataJoinMapping` | whether its join sheet has user input (`hasUserInput()`) | the task, the facade, the placeholder name |
| `DataSheetMapper` | its from-sheet incl. `hasUserInput()`, its own options | where the from-sheet came from |
| `DataSheetJoinRules` | how to merge matched rows | where either sheet came from |

No new interface is needed. The facade sends user input whenever it has changes - independently of the action. An action,
that does not join it, simply ignores the prefill data. In that case the result has no user input and the browser behaves
as today.

## Framework changes

Changed classes and interfaces (`+` = new member, `~` = changed member):

```mermaid
classDiagram
    direction LR

    class DataSheetInterface {
        <<interface>>
        +hasUserInput() bool
        +setUserInput(bool value) DataSheetInterface
    }

    class DataSheet {
        -bool userInput
        +hasUserInput() bool
        +setUserInput(bool value) DataSheetInterface
        ~importUxonObject(UxonObject uxon)
        ~exportUxonObject() UxonObject
        ~join(DataSheetInterface right, DataSheetJoinRules rules) DataSheetInterface
        ~merge(DataSheetInterface other, bool overwriteValues, bool addColumns) DataSheetInterface
        ~dataUpdate() int
        ~dataSave() int
        ~dataReplaceByFilters() int
    }

    class DataSheetMapper {
        ~map(DataSheetInterface from, bool readMissing, LogBookInterface logbook, DataSheetInterface to) DataSheetInterface
        ~prepareFromSheet(DataSheetInterface sheet, bool readMissing, LogBookInterface logbook) DataSheetInterface
    }

    class DataJoinMapping {
        ~setJoinDataSheet(UxonObject|string value) DataJoinMapping
        ~readJoinDataSheet(DataSheetInterface left, LogBookInterface logbook) DataSheetInterface
        ~map(DataSheetInterface from, DataSheetInterface to, LogBookInterface logbook)
        -createJoinRules(DataSheetInterface joinSheet) DataSheetJoinRules
        -addKeyMappings(UxonObject mapperUxon) UxonObject
    }

    class DataSheetJoinRules {
        createForEnrichment()$ DataSheetJoinRules
        +createForMerge()$ DataSheetJoinRules
        +setOverwriteKeyColumns(bool value) DataSheetJoinRules
        +getOverwriteKeyColumns() bool
    }

    class ReadData {
        ~perform(TaskInterface task, DataTransactionInterface tx) ResultInterface
    }

    class UI5Facade {
        ~buildResponseData(DataSheetInterface sheet, WidgetInterface widget) array
    }

    class JEasyUIFacade {
        ~buildResponseData(DataSheetInterface sheet, WidgetInterface widget) array
    }

    class JExcelTrait {
        +bUserInputMerged bool
        +buildJsUserInputPrefillGetter() string
        +buildJsUserInputPrefillAdder(string oParamsJs) string
        +rememberUserInput() JS
        +restoreUserInput(aRows, oBaseline) JS
        +getRowKey(oRow) JS
        -buildJsRowKeyColumnNamesJson() string
        -buildJsUserInputMessage(string key, string countJs) string
        ~buildJsDataSetter() string
        ~hasChanges() bool
    }

    class DataSpreadSheet {
        +setRowKeyAttributeAliases(string[] value) DataSpreadSheet
        +getRowKeyColumns() DataColumn[]
    }

    class UI5DataSpreadSheet {
        ~buildJsDataLoaderParams() string
        ~buildJsEditableChangesApplyToModel() string
    }

    class EuiDataElementTrait {
        ~buildJsDataLoadFunctionBody() string
        +buildJsDataLoaderParams(string oLoadParamsJs) string
    }

    class EuiDataSpreadSheet {
        ~buildJsDataLoaderParams(string oLoadParamsJs) string
    }

    DataSheetInterface <|.. DataSheet
    ReadData --> DataJoinMapping : executes
    DataJoinMapping --> DataSheetMapper : maps join sheet
    DataJoinMapping --> DataSheetJoinRules : picks rules
    DataJoinMapping --> DataSheet : join()
    DataSheetMapper ..> DataSheetInterface : carries hasUserInput() over
    UI5DataSpreadSheet --> JExcelTrait : prefill with user_input
    EuiDataSpreadSheet --> JExcelTrait : prefill with user_input
    EuiDataSpreadSheet --> EuiDataElementTrait : overrides params hook
    JExcelTrait ..> DataSpreadSheet : row key columns
    UI5Facade ..> DataSheetInterface : reports hasUserInput()
    JEasyUIFacade ..> DataSheetInterface : reports hasUserInput()
```

### Step 1 - User input flag in data sheets (`DataSheet`)

Files: `Interfaces/DataSheets/DataSheetInterface.php`, `CommonLogic/DataSheets/DataSheet.php`

- `hasUserInput() : bool` and `setUserInput(bool $value) : DataSheetInterface`. Default `false`.
- UXON property `user_input`: read in `importUxonObject()`, written by `exportUxonObject()` only if `true`.
  `copy()` and `extract()` use the UXON export, so they keep the flag automatically.
- Requests: the facade sends `"user_input": true` inside the prefill JSON. `DataUrlParamReader` creates the sheet from
  UXON, so no change is needed there.
- `join()`: the result has user input if the **right** sheet has user input. The left sheet is not checked: it is the
  server data of the current request. Joins in `ReadData` and data mappers always put the task data on the right side.
- Write operations (`dataCreate()`, `dataUpdate()`, `dataSave()`, `dataReplaceByFilters()`) do **not** reset the flag.
  Instead, `ResultInterface::isDataModified()` (default `false`, set to `true` by actions modifying data) tells the
  facade whether the data was stored (see step 7 - facades).
- Rule for all logic working with sheets: if `hasUserInput()` is `true`, missing columns may be added, but existing values
  must never be replaced by data from the data source - regardless of `isFresh()`.
- `DataCollector::enrich()` already follows this rule: it only adds missing columns and reads them into a separate sheet.
  No change needed.

### Step 1b - Merge rows without UIDs (`DataSheet::merge()`)

File: `CommonLogic/DataSheets/DataSheet.php`

This step became necessary because template rows without a UID are now a regular case. The rows an editable
`DataSpreadSheet` sends as prefill (e.g. planned rows for a report that were not created yet) are exactly such rows, and
the same applies to `CalculatingBehavior`, which now calculates on them. Before, `merge()` was mostly used for rows from
the data source, which always have UIDs. `merge()` joins by the UID column. Joining over empty UIDs matches every empty row
of one sheet with every empty row of the other and multiplies the rows - the new rows would then be created several times.

- If both sheets have the same UIDs in the same order (empty UIDs included), the rows are matched by their position.
  This is the typical case if one sheet was calculated from the other one.
- Otherwise, the legacy join by UID is kept. If both sheets have rows without UID and at least one of them has more than
  one, a warning is logged (`DataSheetMergeError`, level `WARNING`), because the rows may be duplicated. No exception is
  thrown, as existing logic might rely on the old behavior.
- Callers of `merge()`: `iPrefillWidgetTrait`, `CreateData` and `CallActionBehavior` benefit from this too, `CalculatingBehavior`
  uses it to write calculated values back (see the `HISTORY.md` note).

See [DataSheets](../../developer_docs/DataSheets.md#merging-sheets).

### Step 2 - Render task data placeholders safely (`ReadData`)

File: `Actions/ReadData.php`

- Escape placeholder values as JSON string content: `(new TaskParamsPlaceholders($task, '~task:'))->setSanitizeAsUxon(true)`.
  This also escapes all other `[#~task:xxx#]` parameters, so request values cannot change the joins configuration.
- Unknown placeholders in `joins` throw an error (a typo like `[#~taks:prefill#]` must not go unnoticed). Formulas
  and other expressions in the joins must not use `[#...#]` placeholders.
- A known task parameter without a value (e.g. no prefill on the first load) renders as an empty string. The join
  is skipped (see step 4).
- A `[#~task:xxx#]` placeholder, that is still present when `DataJoinMapping::map()` runs, throws a configuration error
  instead of being silently ignored.
- `iJoinTaskData::isJoiningTaskData()` and `getJoinKeysForTaskData()` do not search the raw UXON text. They parse the
  `joins` and ask `DataJoinMapping::getJoinDataSheetTaskParam()`, so they find exactly the joins that would be
  resolved by `ReadData`. A string is a task placeholder if `TaskParamsPlaceholders::findTaskParamInPlaceholder()`
  says so: it uses the same placeholder detection as the template renderers
  (`StringDataType::findPlaceholders()`), so whitespace inside the brackets is not tolerated - just like everywhere else.
- `TaskParamsPlaceholders` exports the prefill sheet via `exportUxonObject()`, so `user_input` is part of the rendered JSON.
- The result of `readWithJoins()` keeps `hasUserInput()` from the joins (see step 1 - `join()`).
- Fix the docblock example: the user input join must be a `left` join, not `inner`. An `inner` join would remove all
  server rows, that the user did not see yet (e.g. rows for a new `Location`). Explain how each join type translates to
  user input joins.

### Step 3 - Mappers carry and respect user input (`DataSheetMapper`)

File: `CommonLogic/DataSheets/DataSheetMapper.php`

The mapper respects the flag on its own - switching `prepareFromSheet()` to the `DataCollector` is not part of this plan.

- `map()`: `$toSheet->setUserInput($fromSheet->hasUserInput())` - the mapped data is still user input. This applies to
  every mapper (input mappers, output mappers, join mappers), not only to joins.
- `prepareFromSheet()` with user input:
  - empty from-sheet: do **not** read all rows of the from-object. An empty user input sheet means the user has no rows.
  - from-sheet with UID column: reading missing columns stays as it is. It reads into a separate sheet and only sets
    columns, that did not exist before - user values are not touched.
- `refresh_data_after_mapping` with user input: do not call `dataRead()` on the to-sheet, as it would replace all user
  values. Write a logbook warning instead.

As a result, `read_missing_from_data` and `refresh_data_after_mapping` no longer need special values for user input.
`inherit_columns` still does - see step 4.

### Step 4 - Accept user input as join sheet (`DataJoinMapping`)

File: `CommonLogic/DataSheets/Mappings/DataJoinMapping.php`

- `setJoinDataSheet(UxonObject|string $value)`:
  - `UxonObject` - regular join sheet as before.
  - non-empty `string` - data sheet JSON, e.g. a rendered `[#~task:prefill#]` placeholder. Create the sheet via
    `UxonObject::fromAnything()`. A string, that is not valid data sheet JSON, is a configuration error with a clear message.
  - empty `string` - the placeholder had no data (e.g. first load). The join is skipped and the logbook says why.
- Update the UXON annotation: `@uxon-type \exface\Core\CommonLogic\DataSheets\DataSheet|string` and explain the
  `[#~task:prefill#]` placeholder for app designers.
- `readJoinDataSheet()` - a join sheet with user input is never re-read:
  - no `dataRead()` if `hasUserInput()` is `true`. Join sheets without user input keep the current behavior;
  - `join_on_filters` are applied in memory with `extract()`;
  - the `join_data_sheet_mapper` is called like for any other source. It carries the flag over and respects it (step 3).
- The legacy single-key branch of `map()` must not call `dataRead()` for sheets with user input either.

#### Risks of `inherit_columns` with user input

If the mapper's from- and to-object are the same - always the case for prefill data - `inherit_columns` defaults to `all`.
With the merge rules, every inherited column overwrites the server value of a matched row. Keys are the only exception.

| `inherit_columns` | Risk |
|---|---|
| `all` (default) | Everything the UI sent overwrites the server: outdated labels (`Location__LABEL`), formulas, read-only and calculated columns, the UID and the timestamp. The server values the refresh should deliver are lost - only new rows reflect the server state. |
| `own_attributes` | Same as `all`, minus related columns like labels. Calculated or read-only attributes of the object are still overwritten. |
| `own_system_attributes` / `all_system_attributes` | UID and timestamp (`Id`, `ModifiedOn`) come from the UI. If another user created the row in the meantime, the server row has an `Id`, the UI row has `null`. The `null` overwrites the `Id` and saving creates a duplicate. |
| `none` / `false` (recommended) | UID and timestamp come from the server. If another user changed the row in the meantime, the UI receives the new `ModifiedOn`, and the user's unsaved values are saved on top of the other user's change without a conflict message from the `TimeStampingBehavior`. |

Recommendation: `inherit_columns: false` and only the editable columns in `column_to_column_mappings`. The remaining risk
(the timestamp refreshed under unsaved values) only applies to rows changed by another user during editing. It must be
documented for app designers; detecting it would require comparing the UI timestamp with the server timestamp and is
not part of this plan.

### Step 5 - Join keys and merge rules (`DataJoinMapping` + `DataSheetJoinRules`)

Files: `CommonLogic/DataSheets/Mappings/DataJoinMapping.php`, `CommonLogic/DataSheets/DataSheetJoinRules.php`, `CommonLogic/DataSheets/DataSheet.php`

#### Key columns come from `join_on_columns`

`join_on_columns` defines identity, the mapper defines the payload. The mapper only lists the columns that may be
overwritten - it does not need to repeat the keys.

- Before running the mapper, `DataJoinMapping::addKeyMappings()` adds a `{"from": "<right>", "to": "<right>"}` mapping
  to a copy of the mapper UXON for every right key, that no existing column mapping produces.
- This is only done for mappers with the same from- and to-object, so the key expressions are valid on both sides.
  Cross-object mappers must still map their keys explicitly - the "Missing JOIN key" error stays, now with a hint
  to map the key explicitly.
- Keys produced by a `filter_to_column_mappings` entry are not added again, and keys missing in the rows of a server
  join sheet are skipped. This keeps existing server joins unchanged. Missing keys in user input rows are a
  configuration error: include the key in the widget (it may be hidden).
- Server joins like the first join (`EventType` → `Event`) are not affected: their keys are produced explicitly
  (`Id` → `EventType`) or by nested joins.

#### Merge rules depend on user input

The rules stay in `DataSheetJoinRules`. `DataJoinMapping` only picks them depending on the (mapped) join sheet:

```php
private function createJoinRules(DataSheetInterface $joinSheet) : DataSheetJoinRules
{
    // User input is newer than the data in the data source, so it wins on a match
    $rules = $joinSheet->hasUserInput()
        ? DataSheetJoinRules::createForMerge()
        : DataSheetJoinRules::createForEnrichment();
    return $rules->setJoinType($this->getJoinType());
}
```

New factory in `DataSheetJoinRules`:

```php
/**
 * Rules to merge user input into data read from the data source.
 * 
 * Same as enrichment, but matched right values overwrite left values - including `null`, because a user may
 * have cleared a cell on purpose. Key columns are never overwritten.
 */
public static function createForMerge() : DataSheetJoinRules
{
    return static::createForEnrichment()
        ->setOverwriteLeftValues(true)
        ->setOverwriteKeyColumns(false);
}
```

- New rule flag `overwriteKeyColumns` (default `true` - current behavior). `DataSheet::join()` skips right key columns
  when overwriting a matched row if it is `false`. Keys are equal on a match anyway, but may differ in format
  (`"1053"` vs. `1053`) - the server value is kept.
- Unmatched right rows of a right join still get their keys as today.

This answers the open questions of the discussion:

- **Which columns are taken from the user input?** Exactly the columns of the `join_data_sheet_mapper`. Keys are never overwritten.
- **Fallback without a mapper?** The whole prefill sheet overwrites matched rows (except keys). A mapper is strongly
  recommended for user input joins.
- **What happens to user rows without a match?** With `join: left` they are removed - the server is the source of truth.
  With `join: right` they would be kept. So it is configurable via the existing `join` property.

### Step 6 - Produce join keys before the user input join (configuration only)

The `output_mapper` runs after all joins, so `DateKind = 'PLAN'` is not available as a key of the user input join.
Move the constant into the mapper of the first (server) join instead - no framework change needed:

```json
{
  "from": "'PLAN'",
  "to": "DateKind"
}
```

Joins run in their configured order in `ReadData::readWithJoins()`, so the user input join already sees `DateKind`.
To verify during implementation: constants as `from` expressions in `column_to_column_mappings` of a join mapper.

### Step 7 - Send user input and keep unsaved changes (core `JExcelTrait`, UI5 and jEasyUI)

The spreadsheet logic is shared in the core `JExcelTrait`, so most of the work is done once for both facades. The
facade does not need to know, which action merges user input - only the browser decides, whether there are changes.

#### Sending user input

**Core - `Facades/AbstractAjaxFacade/Elements/JExcelTrait.php`**

- `buildJsUserInputPrefillGetter()`: if `hasChanges()` is `true`, returns the current rows (object alias + rows, without
  spare rows) with `user_input: true`. Otherwise returns nothing. It has no side effects.
- `buildJsUserInputPrefillAdder()`: adds the result of the getter to the request params (`params.prefill`). If there is
  user input, it calls `rememberUserInput()` first (see below). The facades only call the adder.

**UI5 - `Facades/Elements/UI5DataSpreadSheet.php`**

- `buildJsDataLoaderParams()`: adds `params.prefill = <buildJsUserInputPrefillGetter()>` if it returns data. Only for
  the default server adapter (`UI5FacadeServerAdapter`).
- `UI5FacadeServerAdapter`: requests with prefill data are always sent as POST, so the rows do not hit URL length limits.

**jEasyUI - `Facades/Elements/Traits/EuiDataElementTrait.php` + `EuiDataSpreadSheet.php`**

- New hook `buildJsDataLoaderParams($oLoadParamsJs)` in `buildJsDataLoadFunctionBody()` (empty by default).
- `EuiDataSpreadSheet` overrides it to add `prefill` in the same way. jEasyUI already loads via POST and does not block
  refreshes on unsaved changes.

**Facades - `AbstractAjaxFacade::createResponseFromTaskResult()`**

- Add `"user_input": true` to the response of a data result, if `$result->getData()->hasUserInput()` is `true` and
  `$result->isDataModified()` is `false`. Facade-specific `buildResponseData()` implementations stay unchanged.

#### Finding changed rows again after the merge

After a merged reload the merged values are both shown and part of the new "initial" data (`_initData`). Without
further steps they would no longer count as changed: no cell markers, no close warning and `input_rows: "changed"`
would not save them.

The browser fixes this on its own - no additional information is sent back and forth:

- New widget property `row_key_attribute_aliases` on the `DataSpreadSheet` (`getRowKeyColumns()`). Without it, the
  left keys of the `join_on_columns` of the user input join of the `lazy_loading_action` are used
  (`ReadData::getJoinKeysForTaskData()`) if all of them are columns. The UID column is the last fallback. Unknown
  attributes or attributes without a column throw a `WidgetConfigurationError` when rendering.
- `rememberUserInput()`: before the rows are sent, the widget remembers the initial values of all changed cells per
  row key (`getRowKey()` = JSON of the key column values).
- Data setter: if the response has `user_input: true`, `restoreUserInput()` finds the rows again by these keys and
  puts the remembered initial values into `_initData`. The changed cells are marked again. Cell markers, `hasChanges()`,
  restoring single cells and `input_rows: "changed"` work exactly like without a merge.
- `bUserInputMerged` is only a fallback if nothing was remembered: `hasChanges()` then returns `true` for the whole sheet.

#### Messages for users

Both messages are shown in a dialog titled "Please check your entries" and name the table (`%table%` = caption of the
spreadsheet or name of its object), because a dialog may contain multiple spreadsheets.

| Case | Translation key | Details for app designers |
|---|---|---|
| A changed row has no values in the key columns (e.g. template row, no `row_key_attribute_aliases`, no UID) | `WIDGET.DATASPREADSHEET.USER_INPUT_ROW_KEY_MISSING` | Console warning with the key columns and a hint to configure `row_key_attribute_aliases` |
| A changed row is no longer part of the refreshed data (e.g. its location was removed) | `WIDGET.DATASPREADSHEET.USER_INPUT_ROWS_LOST` | - |

#### Refreshing with unsaved changes

- `editable_changes_reset_on_refresh: false` on the spreadsheet: otherwise UI5 asks to discard the edits before
  refreshing.
- `UI5DataSpreadSheet::buildJsEditableChangesApplyToModel()` returns nothing: spreadsheet edits never reach the UI5
  model, but the UI5 changes model would collect differences of template rows under the UID `null` and overwrite
  the merged values after every refresh.
- The button changing related data (e.g. adding a `Location`) lists the spreadsheet in `refresh_widgets`.
  `UI5DataConfigurator::registerRefreshListeners()` already refreshes such widgets.

### Step 8 - Optional clean-up [out of scope]

- Move `REQUEST_PARAM_INPUT_DATA` / `REQUEST_PARAM_PREFILL_DATA` from `AbstractAjaxFacade` to `HttpTaskInterface` (or a
  similar task-level place). `TaskParamsPlaceholders` is a core class and should not depend on a specific facade.
  Until then, all PHP code uses the two constants instead of the literals `'data'` and `'prefill'`.

## Limits of the `user_input` flag

The flag is set by the browser. A manipulated request can set `user_input` to `true` or `false` freely, so the server
cannot trust it.

- **Fine for merging:** the flag only makes the server more careful (no re-read, user input wins on a match). A wrong
  flag only affects the data returned to the same user - it does not change any stored data.
- **Not suitable for security:** the planned security improvements need to know, what the user changed, to check whether
  that is allowed. This must be determined on the server by comparing the data with the data source. Do not build any
  permission check on `hasUserInput()`.
- **Sheet level only:** the flag marks the whole sheet. Columns the user did not edit (labels, `ModifiedOn`) are sent along.
  The mapper decides which columns are merged. A flag per column would be a later extension.

## Documentation

- `Docs/Creating_UIs/ReadData_joins.md`: new chapter "Joining unsaved user input" with the complete UXON example, the merge
  rules (user input wins, keys never change), the `inherit_columns` recommendation, `refresh_widgets` on the triggering
  button and the behavior for unmatched rows.
- Docs for data sheets: new page `Docs/developer_docs/DataSheets.md` with the `user_input` property, the
  `hasUserInput()` rule and its limits (the page itself starts with a TODO for a complete data sheet documentation).
  It also explains how `merge()` handles rows without UIDs.
- UXON annotations in `ReadData` (`joins`), `DataJoinMapping` (`join_data_sheet`, `join_data_sheet_mapper`) and
  `DataSpreadSheet` (`row_key_attribute_aliases`).
- PHPdoc of `DataSheetJoinRules::createForMerge()` and the new `overwriteKeyColumns` flag.
- Note in `HISTORY.md`: `[#~task:prefill#]` and `[#~task:data#]` now resolve to data sheet JSON - this also affects
  `CustomDataSourceQuery`. Mappers now carry `user_input` over and do not re-read sheets with user input.

## Tests

PHPUnit in `Tests/PHPUnit/Unit/CommonLogic/DataSheets/DataSheetUserInputTest.php` and
`Tests/PHPUnit/Unit/Actions/ReadDataTaskJoinTest.php`:

- `DataSheet::join()` with `createForMerge()` rules and composite keys (matched rows, unmatched left rows,
  unmatched right rows, `null` values on the right side, key values in a different format are not overwritten, result
  has user input if one side has).
- `user_input` survives `exportUxonObject()` / `importUxonObject()`, `copy()` and `extract()`.
- `DataSheetMapper` carries the flag over, does not read all rows for an empty user input sheet and skips
  `refresh_data_after_mapping` for user input.
- `DataJoinMapping` adds missing key mappings to a same-object mapper and keeps the "Missing JOIN key" error
  for a cross-object mapper without key mappings. An empty placeholder skips the join.
- `DataSheet::merge()` (`DataSheetJoinTest`): rows without UIDs are matched by position, rows with UIDs by UID regardless
  of the order, ambiguous rows without UIDs are still merged and log exactly one warning, unambiguous merges log nothing.
  Also covers the callers `iPrefillWidgetTrait`, `CreateData` and `CallActionBehavior`.
- `TaskParamsPlaceholders` with and without prefill data, escaped with `setSanitizeAsUxon(true)`.
- `ReadData` with a `[#~task:prefill#]` join: first load without prefill, refresh with user input (not read again,
  keys and server-only rows kept).

The browser logic (sending user input, finding changed rows again, messages) is generated JavaScript. Verify it
manually in the browser with both use cases: events of a report (template rows with business keys) and
progress tracking (`input_rows: "changed"` on the save button). Edit, refresh several times, check the cell
markers, close the dialog without saving.

## Open questions

- Should UI5 include `prefill` when comparing overlapping refresh requests? Today UI5 compares only
  `data`. If a second refresh sends newer edits with the same filters, sorting and paging while the
  first read is still running, it may be skipped as a duplicate. Leave the comparison unchanged
  for the first proof of concept and verify whether this overlap occurs in practice.
- Should unmatched user rows (rows the user created in the UI) really be removed? With `join: left` they are lost on
  refresh. This is safe for prefilled "plan" tables, but not for tables where users add free rows. Today the user at
  least gets the message `USER_INPUT_ROWS_LOST` for changed rows, that are no longer part of the refreshed data.
- ~~The row keys are configured twice~~ - resolved: the spreadsheet derives them from the `join_on_columns` of the
  user input join of its `lazy_loading_action` (`ReadData::getJoinKeysForTaskData()`). `row_key_attribute_aliases`
  remains as an override.
- Should the merge detect concurrent changes? A matched row whose UI timestamp differs from the server timestamp was
  changed by another user during editing (see the risks of `inherit_columns`). Ignore, warn in the logbook, or keep the
  UI timestamp for that row so the `TimeStampingBehavior` reports the conflict on save?
- Which other actions should merge user input in the future (e.g. `CalculateData`)? The flag is generic, but this plan
  only covers `ReadData` joins.

Further open questions about the feature itself - in particular the trust in prefill data sent by the browser - are
listed in the [roadmap](index.md#open-questions).

## Preconditions

- The join keys of the user input join must be unique in the result of the previous joins. In the report use case this
  holds: the first (right) join merges existing events and planned rows by `ReportId`, `EventType` and `Location`,
  so every key exists only once before the user input join.
