# Release history

## 1.44 - in development

Big points

- Markdown editing and display now use Markian Editor; the legacy Toast UI Editor has been replaced.
- Security: Console widgets and CLI queues check commands as complete commands and reject shell syntax that
  could start another command. Existing allow-lists keep working for ordinary commands; commands with chains,
  redirection or variables (`%`, `$`, `!`) and catch-all regexes need attention. See
  [upgrade notes](UPGRADE.md#console-and-cli-queue-command-allow-lists).
- Security: privileged console permissions (catch-all regexes, command chains) are only active in a console's
  privileged mode, which the user switches on per console and which ends after a configurable timeout.
- Fixed the unsaved changes warning of actions being switched off as soon as
  it was read for the first time. Dialogs closed with the default Close button
  did not warn about unsaved changes. This affected all facades and every action
  with `confirmation_for_unsaved_changes`. Note that JEasyUI still does not warn about unsaved changes in default close buttons.
- `ReadData` can now join additional data into its result via `joins` - similar to SQL JOINs, but working
  with data sheets of any data source. Joins support `left`, `right` and `inner` joins, multiple key columns
  (`join_on_columns`), source restrictions (`join_on_filters`) and mapped sources (`join_data_sheet_mapper`).
  This allows, for example, to show a row for every planned event even if it does not exist yet. The same
  improvements are available in the `joins` of every data mapper. See
  [ReadData joins](Docs/Creating_UIs/ReadData_joins.md).
- New action `exface.Core.ReplaceData` saves all rows of a `DataSpreadSheet` and deletes rows, that the
  user removed from it - previously only spreadsheets saved as subsheets of a parent object did that.
  See [Table widgets](Docs/Widgets/Data_widgets/Table_widgets.md#saving-spreadsheets-with-deleted-rows).
  The action is supported for buttons of a `DataSpreadSheet` only. The property `require_filter_attributes` is
  mandatory. Filters listed there must use the comparator `==`. Their value is written into rows
  without a value for that attribute (e.g. the parent object), so the spreadsheet does not need a column for it.
  The value must be a single value valid for the data type of the attribute - otherwise nothing is saved or deleted.
- NEW generic workflow storage and node graph framework (phase P0 of the
  [workflows roadmap](Docs/Roadmap/Workflows.md)): workflows and other node graphs can be stored in the new
  objects `exface.Core.WORKFLOW`, `WORKFLOW_NODE` and `WORKFLOW_EDGE`, are listed in
  `Administration > Metamodel > Workflows` and are exported with the model of their app. The new prototypes
  `SketchGraph` and `GenericWorkflow` (both based on `AbstractCoreWorkflow`) with `SketchNode`, `GroupNode` and `SketchEdge` are loaded and
  saved via the `NodeEditor` widget and its API middleware. The interactive editor is a facade-independent JS
  library based on AntV X6 and Dagre - currently integrated in the jEasyUI facade.
- `DataSpreadSheet` can keep unsaved changes while being refreshed: set `lazy_loading_merges_user_data` to `true` and
  list the attributes identifying a row in `lazy_row_matching_attribute_aliases`. The spreadsheet remembers
  its rows before the refresh and merges the changed cells into the new data in the front-end (UI5 and
  jEasyUI). Changed cells stay marked, so `input_rows: "changed"` keeps working. See the
  [roadmap](Docs/Roadmap/Lazy_refresh_with_user_data/index.md).
- `DataSpreadSheet` can now render colors in information columns: non-editable columns with a `ColorIndicator` or
  `ProgressBar` as cell widget are displayed as such in UI5 and jEasyUI - including color scales, hint and text
  scales, color bindings to other columns and progress texts bound to an attribute. Stored cell values, copy/paste
  and export still contain the raw values. See
  [spreadsheet editor architecture](Docs/developer_docs/Facades/Common_JS_libraries/jSpreadsheet/Spreadsheet_editor_architecture.md).

Improvements

- `GenerateModelFromDataSource` does not fail anymore if a table has multiple foreign keys pointing to the
  same table - the second relation keeps its column-based alias instead of a duplicate one.
- `[#~task:prefill#]` and `[#~task:data#]` now resolve to data sheet JSON. This also affects
  `CustomDataSourceQuery`.
- `DataSheet::merge()` matches rows by position if both sheets have the same UIDs in the same order - this
  also works for new rows without UIDs. If several rows without UIDs cannot be matched unambiguously, they are still joined by UID as before, but a warning is logged because these rows may be duplicated. This affects all callers of `merge()`: prefilling widgets (`iPrefillWidgetTrait`), `CreateData`
  (with `ignore_related_objects_in_input_data`), `CallActionBehavior` and `CalculatingBehavior`.
- `NotifyingBehavior` can now react to multiple events via the new `notify_on_events` property.
  Existing configurations with `notify_on_event` or `notify_on_action` work as before.
- `CalculatingBehavior` now uses `DataSheet::merge()` to write calculated values back into the event data. 
  Only if some rows without UIDs were not calculated (`only_if_data_matches_conditions`), the calculated rows are 
  written back by their position. This way, new rows without UIDs now receive calculated values too. Before,
  these rows could not be matched. Rows with UIDs are still matched by UID.
- Dialogs with a `DataSpreadSheet` with unsaved changes are now refreshed by action effects (e.g. after adding
  a related object), if the spreadsheet has `lazy_loading_merges_user_data` enabled. The
  unsaved changes are merged back, so they do not block the refresh anymore.
- A `DataSpreadSheet` with `lazy_loading_merges_user_data` keeps the unsaved changes of all other rows if an action 
  with `input_rows: "selected"` (e.g. deleting selected rows) is performed. Only the selected rows are treated as handled.
- Text colors on colored backgrounds in `ColorIndicator` and `ProgressBar` are now chosen the same way in
  spreadsheets and in regular widgets - according to the facade option `WIDGET.OBJECT_STATUS.TEXT_COLOR_PREFERENCE`.
- Improved column and filter naming in UI5 data configurators to avoid visually duplicate entries.

Important fixes

- Improved handling refreshes of widgets when data is saved
  - Fixed the unsaved changes warning of actions being switched off as soon as
    it was read for the first time. Dialogs closed with the default Close button
    did not warn about unsaved changes. This affected all facades and every action
    with `confirmation_for_unsaved_changes`. Note that JEasyUI still does not warn about unsaved changes in default close buttons.
  - Dialogs and other containers no longer show "not refreshed to keep unsaved changes" after an action, that handled the changes itself (e.g. `SaveData`): the changes are stored by then.
  - UI5: a dialog being closed no longer shows "not refreshed to keep unsaved changes" for the effects of the
    action, that opened it. Before, this toast appeared together with the success message of the action
    performed in that dialog (e.g. "1 item created").
  - Buttons of a `DataSpreadSheet` with `input_rows: "selected"` now pass only the selected rows to the
    action. Before, the automatic modes for actions modifying data took precedence and passed all rows.
    Selected rows are now matched by their spreadsheet row index, so skipped empty rows do not shift the
    selection anymore.
  - `ReadData` now throws an error for unknown placeholders in its `joins` instead of keeping them as text.
    Only task placeholders like `[#~task:prefill#]` are supported there.
  - Dialogs no longer reload after saving data of a related object if the relation is inherited (e.g. the dialog
    is based on a child object, while the relation of the saved object points to its base object). Action
    effects now keep the relation path **and** the inheriting `effected_object` together, so these effects
    count as secondary. Widgets on the child and on the base object still get refreshed.
- Fixed the row count in the success message of `SaveData` and `ReplaceData`: rows created while saving were
  counted twice - as created and as updated again right after. `OnUpdateDataEvent` of
  `DataSheet::dataUpdate()` with `$create_if_uid_not_found = true` (used by `dataSave()` and
  `dataReplaceByFilters()`) now reports only the rows of the UPDATE query. Before, it contained the number of
  rows created beforehand too.
- UI5: tables with `multi_select_saved_on_navigation` now deselect saved rows, that cannot be found in the table
  anymore after an action - e.g. because they were deleted or do not match a hidden, disabled, readonly or linked
  filter anymore. Before, such rows remained selected invisibly and were passed to subsequent actions. Rows, that
  only do not match filters set by the user, remain selected. The check uses the new task parameter
  `skip_filter_context` of `ReadData` to keep the filter context of the window unchanged.

Breaking changes for developers

- `DataConfigurator::getFilterableAttributes()` and `DataConfigurator::getSortableAttributes()`
  now return `attribute_alias => caption` instead of `caption => attribute_alias`. Captions are
  not unique, so keying by caption silently dropped attributes. Custom facades iterating over
  these arrays must swap key and value: `foreach (... as $alias => $caption)`.


## 1.43 - in development

Big points

- All new data configurator dialog in jEasyUI

## 1.42 - 10.09.2026

Big points

- Saved widget setups are now accessible accross all screens showing the 
  same table widget - independently of the navigation path.
- Much improved data filtering in UI5: advanced search now offers many more
  comparators and turns incomplete dates into range filters.
- Table header filters in jEasyUI facade
- New experimental `PivotTable` renderer based on Perspective in the UI5 and
  JEasyUI facades, including preconfigured layouts, rollups and localized date
  formatting - needs to be turned on via `WIDGET.PIVOTTABLE.RENDERER` in 
  facade config!
- AI agents now can use skills - preconfigured sets of instructions, tools 
  and concepts.

New features

- New action to export `Gantt` data to Excel.
- Export actions can estimate their runtime and stop early if the configured
  time limit is likely to be exceeded. They also avoid reading non-exportable 
  columns and optimize pagination if possible.
- Editable data widgets can pass only changed rows to their buttons via
  `input_rows:changed`.
- New `Gantt` options for task padding and popup styling.
- `OrderingBehavior` can now define default values.
- Authenticator settings in `System.config.json` now support environment,
  configuration and formula placeholders.
- New `selectable_none` option for optional `InputSelect` widgets.
- `ShowLookupDialog` now supports a custom confirmation button.
- Action `GenerateModelFromDataSource` can now be called from the command line.

Improvements

- New options to hide data-widget toolbars and control the priority and
  overflow behavior of page buttons.
- New data-widget properties `empty_text_if_invalid_filters` and
  `empty_text_if_autoload_disabled`.
- SQL model builders can now create relations from database foreign keys in 
  addition to column name conventions.
- Greatly improved validation performance in `DataSpreadSheet` widgets and
  rendering performance for `DisplayTemplate` columns in UI5 tables.
- Model search and the component registry now cover more component types and
  display richer technical details.
- Added more human-readable MySQL constraint error messages.
- `SpinnerFilter` now supports numeric and combo-table inputs.
- Improved wizard steps in UI5 with custom hints and permanently visible step
  buttons.

Important fixes

- Fixed action input validation for nested widgets and first-level subsheets.
- Fixed web-server configuration issues and blocked direct access to Composer
  and other sensitive files in nginx installations.
- Fixed login password encryption.
- Fixed several race conditions and duplicate-column issues in
  `InputComboTable` widgets.
- Fixed JavaScript errors when Markdown widgets contain JavaScript code.

## 1.41 - 18.08.2026

Big points

- Brand new SQL admin based on AdminNeo (successor of Adminer).
  - Can view/edit functions and stored procedures
  - Much better auto-completion and syntax highlighting
  - Better foreign key tree browser - now accessible right from the beginning of every row
  - Foreign key editor now works accross schemas too
  - Much improved performance when editing tables
- Major improvements to the UI5 `Gantt` widget, including row zoom, more
  reliable scrolling and dragging, and better positioning of task titles.
- Built-in SwaggerUI browser for HTTP connections with OpenAPI specs (right 
  next to SQL admin)

New features

- `LookupMapping` can now look up values contained in delimited lists.
- New `IS_IN` and `NOT_IS_IN` comparators.
- `DataMatrix` can now format values in transposed columns.
- Page mutations can control menu visibility and define custom icons.
- SAP OpenUI5 facade
  - UI5 data-widget context menus can open records in a new tab; navigation tiles
    and navigation menus support the same workflow.
  - UI5 multi-selection indicators can now deselect all rows at once.

Improvements

- Improved handling of optional and conditionally hidden table columns in UI5
  data configurators and responsive tables.
- UI5 table row grouping now supports descending order and restores grouping
  more reliably.
- Improved captions and hints for enum and aggregated attributes.
- Improved validation feedback and conditional validation in
  `DataSpreadSheet` widgets.
- Improved `OrderingBehavior` for parent keys with mixed data types.
- Custom relation-key selection in the attribute editor now includes inherited
  attributes.
- Text and Markdown inputs can show a character counter for their configured
  length limit.
- Export actions can output labels instead of technical values for booleans.

Important fixes

- Fixed escaping of page data loaded from Microsoft SQL Server.
- Fixed restricted `CalculatingBehavior` rules clearing values in rows outside
  their conditions.
- Fixed lookup dialogs overwriting designer-defined columns.
- Fixed stale content in Markdown widgets and notification messages.
- Fixed the CommentsFeed dependency in the JEasyUI facade.

## 1.40 - 11.07.2026

Big points

- Autonomous AI agents in [axenox.GenAI](https://github.com/axenox/genai)
- New Gantt widget in [exface.UI5Facade](https://github.com/exface/ui5facade)
with much more interactivity, horizontal and vertical stripes, customizable 
tooltips, etc.

New features

- New widget `DisplayTemplate` with support in Form, DataTable and DataMatrix 
  widgets.
- Action `DownloadFile` can now open results instead of downloading them (via
  `mode:open`).
- New [Deployer](https://github.com/axenox/deployer) host config option `local_packages`.
- New Azure mail sync and `sync_mail_flag` support for action 
  `axenox.Microsoft365Connector.SyncEntraIdRoles`.
- New formulas `=VersionCompare()` and `=FilterValue()`.
- Much improved `SqlDataBaseInstaller` schema compare output.
- `Icon` widget now supports `empty_icon` setting.
- Custom colors for `Button` and `Tile` widgets in UI5 facade via `color` property.
- SQL admin now supports copying tables in PostgreSQL

Improvements

- Improved ETL webservice routing and new JSON export web route.
- `DataSheets` can now update subsheets via relation paths with more than one
  relations.
- `DataCollector` can now load related data even for foreign key columns with emtpy values.
- `OData4JsonUrlBuilder` now supports the `$select` URL parameter.
- `mappers` can now map from parent to child objects when source data is
  available only on the parent.
- Scheduled task logs now have detailed logbooks similar to log entries.
- Improved debug/log output in CLI actions

Important fixes

- Markdown editor now renders mermaid diagrams correctly.

## 1.39 - 04.06.2026

Big points

- New navigation controls in UI5 facade. Much improved side navigation and 
tiles with more interactivity, search, etc.
- All new Cloud IDE with Monaco Code editor, Toast UI markdown editor, image 
  preview, Side-by-side diffs and more.

New features

- [axenox.Deployer](https://github.com/axenox/deployer) can now deploy to
  mutiple hosts at once and also build+deploy in one step.
- AI in [axenox.GenAI app](https://github.com/axenox/genai)
  - Much improved agent editor with a dedicated markdown editor for the instructuons
  - New AI tools: `ReadFileTool`, `ReadFolderTool`, `WriteFileTool`, 
    `ReadDataSheetTool`, `ImportTool`, `FindObjectTool`, `GetTimeTool`
  - Now displaying errors and warnings directly in the conversation logs
  - Built-in agents
    - The SQL assistant from axenox.IDE can now create migration file automatically
    - Custom Formula generator agent to create formulas in any project
- Added data flow mutations in [axenox.ETL](https://github.com/axenox/etl) app
- UI5 facade - [exface.UI5Facade](https://github.com/exface/ui5facade)
  - Tours
    - Fully preconfigured tours with all steps defined in the tour as an 
      alternative to waypoint-driven tours
    - Support for auto-starting tours
    - Binding widget function to the "Next" button of a tour step
  - Improved functionality of widget setups
    - Users can now make their setups public
    - Setups now include header filters
- New health check facade at `api/health` to check if system is up
- New formulas: `=CaseWhen()`, `=VersionIncrease()`, `=JsonList()`
- New human-friendly error messages for SQL errors in MS SQL and PostgreSQL - in 
  particular, constraint errors. This reduces the need for 
  `PreventDuplicatesBehavior` for many tables with unique constraints.
- Advanced "techie" mode for SQL filters: e.g. `sql:like:%[0-9]`
- New `StaticEventListenerInstaller` to register static event listeners in
  apps other than the Core.
- Background user-sync in [axenox.Microsoft365Connector](https://github.com/axenox/microsoft365connector/)
- `examples` property in service parameter models
- Placeholders in function `run_command` of `Console` widgets allowing to 
  use input data in CLI commands

Improvements

- Improved DataCarousel widget in UI5 - now keeps table setups, filter and 
  sorting when moving the carousel
- PostgreSQL database installer now support schema compare
- Customizable filter for tasks in `Gantt` widget via `data` property in 
  `tasks` model
- Improved action `CustomDataSourceQuery` to run only once for multiple 
  input rows if possible
- Added `skip_action_if_input_invalid` to `ActionChain`
- Added `required` property for `ImageGallery` widget
- Many improvements in [axenox.BDT](https://github.com/axenox/bdt) app for automated tests

## 1.38 - 16.04.2026

Big Points:

- All new usage analytics app [axenox.Analytics](https://github.com/axenox/analytics) 
- Visually improved `DataSpreadSheet` widget with lots of improvements and
  clear separation between editable and non-editable areas.
- Metrics framework for automated tests in [axenox.BDT](https://github.
  com/axenox/bdt) app

New features:

- AI in [axenox.GenAI app](https://github.com/axenox/genai)
  - File uploads to the AI chat
  - New agent versions will automatically inherit connections from previous 
    versions
  - New AI tool `MockTool` for testing prompts with tools
- New data mapper `column_dictionary_mapping`
- `wrap_lines` property for `InputCode` widget
- Action `DownloadFile` no automatically converts file contents to binary if 
  needed

Improvements:

- Support `[#placeholders#]` in data addresses of file query builders
- Validating behaviors now support `only_if_data_matches_conditions` - e.g. 
  `ValidatingBehavior` and `ChecklistingBehavior`
- `CalculatingBehavior` now supports `only_if_attributes_change`

## 1.37 - 19.03.2026

New features:

- [SAP OpenUI5 facade](https://github.com/ExFace/UI5Facade/):
  - Big Update to OpenUI5 version 1.144
  - New Theme `Fiori 4 (Horizon)` now supported
  - JavaScript errors are now sent to the main server log and available for administrators (if front-end tracing is on!)
  - Widget highlight mode in debug context for app designers (highlights widgets when hovering over them)
  - Support for colored SVG icons (icon set `svg_colored`)
- Attributes can now have icons and abbrevations, that will be used as captions for narrow data colums
- Dedicated log for app install/repair operation
- New features for [axenox.GenAI](https://github.com/axenox/genai/) app
  - Support for ChatGPT 5 and OpenAI "responses API"
  - Universal chat page in AI administration to try/test any agent - even inactive or unpublished versions
- New formulas `=Right()`, `=Substring()`, `=TimeFromSeconds()` and `=JsonPrettify()`

Experimental features:

- New authenticator for Microsoft Azure AppRegistration tokens in the [axenox.Microsoft365Connector](https://github.
  com/axenox/microsoft365connector/) app
- Tours to guide users through the app and its features (experimental!)
- New docs editor in Administration > Docs with a tree structure for better organization of documentation (experimental!)

Improvements:

- Export actions (e.g. `exface.Core.ExportXLSX`) now include optional columns and other configurator options of their data widget.
- Behaviors can now be `disabled_if_app_not_installed`
- Improved admininistration UI:
  - List of attributes for attribute groups now includes custom attributes and inherited attributes
- Improved logs
  - More links to related documentation and other log messages
- New option `exclude_options` for `InputSelect` and similar widgets to exclude certain options from being shown
- Improved widget `DataCarousel`: added `details_title_column` and improved prefill handling
- New option `hidden_if_no_columns` for data widgets
- Many improvements in the `Map` widget
- New option `call_after_all_actions_complete` for `CallActionBehavior` to postone action execution until all other actions, chains, behaviors, etc. are done
- Completely reworked monitoring long running requests, improved configuration
- Many improvements for PostgreSQL - in particular improved error handling
- Custom `lookup_sheet` template for `LookupMapping`s
- Improvements in the SAP OpenUI5 facade:
  - Widgets `DataTree` and `Gantt` now supports `freeze_columns`

## 1.36 - 09.02.2026

New features:

- Long running action log

Improvements:

- Property to hide tables without visible columns
- Config option to block tracing on a system
- Input row count check for `CallActionBehavior`

## 1.35 - 23.01.2026

## 1.34 - 10.12.2025

New features:

- Installation on PostgreSQL now possible
- Log entries now have clickable links to related documentation
- New widget `InputCode` with syntax highlighting an automatic code formatting
- Background task to clean up webservice logs in DataFlowFacade
- AI news
    - Log analyzer agent to help with errors and log messages
    - Multiple new AI tools: `GetPrintPreviewTool`, `GetUxonPrototypeTool`, `GetObjectTool`, `GetCodeTool`
    - `ToolCallConcept` to include prerenderd tool calls in system prompt
- UI5 facade news
  - AI chat widget
  - Quick-select menu for widget setups
  - Dialog sidebars
  - Adaptive text colors in `ColorIndicator` and `ProgressBar` widgets
- Deployer news: live logs for OTA updates via `axenox.PackageManager.SelfUpdate` action

Improvements:

- Data widgets can skip `autoload_data` if located in an inactive tab (set the property to `if_visible`)
- Scheduler items can now be force-started
- Caching for custom attribute definitions in `CustomAttributeDefinitionBehavior` for improved performance
- Many improvements in `Gantt` widget
- Improved `SoftDeleteBehavior` to better interact with other behaviors
- Added option to `PreventDuplicatesBehavior` to control if soft-deleted items are duplicates or not
- Better display of SQL statements in log entries using the new `InputCode` widget
- Separated installers for different web servers: Apache, Microsoft IIS and nginx
- Ability to link page group assignments with apps explicitly

## 1.33 - 13.11.2025

New features:

- UXON snippet mutations
- Much improved `Gantt` widget now able to display multiple bars per row
- Added `AzureGraphApiEmailConnector` to send Emails via Microsoft GraphAPI
- Added PostreSQL connector & query builder
- New widget `InputColorPalette` - a color picker with a palette of preset colors
- New formulas:
  - `=TimeDiff()`
  - `=RowExpressionValue()`

Improvements:

- One-Time-Links in the HttpFileServerFacade now use the permalink framework
- Improved profiler in traced server requests
- Improved handling of column widths in widget setups for tables
- Added option `read_all` to improve performance of lookup-mappings
- `FileAttachmentBehavior` can now generate and save file storage paths via formula in `file_path_calculation `
- `CallActionBehavior` can now read required data in-advance from a configurable `input_data_event_alias`
- Action `CallWebService` now has more configurable `result_data_sheet` 
  instead of `result_data_columns`
- Improved data imports via [axenox.ETL](https://github.com/axenox/etl) app
  - Added profiler tab to data flow step run details
  - Improved performance of duplicate checks in API-to-DataSheet flow steps

## 1.32 - 08.10.2025

Global news:

- All new AI testing framework in [axenox GenAI](https://github.com/axenox/GenAI) app.
- Completely reworked administration UI for automated tests in [axenox.BDT](https://github.com/axenox/bdt) app.

New features:

- Action `CalculateData` to let server apply mappers to arbitrary data and simply return the result.
- Model builder configuration options to selectively update existing parts of the model when re-running th model 
  builder for an existing object or app. For example, to overwrite data type settings like maximum string length.
- Built-in SQL admin now can show MS SQL execution plans
- Mentions (e.g. hash-tags or @-mentions) for `InputMarkdown` widget
- Widgets created from others via `extend_widget` now can be modified using mutations - much more flexible, that 
  simply overwriting properties previously.
- `SoftDeleteBehavior` will now hide rows marked as deleted from read operations automatically. However, this can be reverted using the new `filter_deleted_on_read` property.
- Many new options for `HttpConnector` and `CallWebService` action:
  - Customize cURL parameters via `curl_options`
  - Service parameters can now have custom `empty_expression` and `empty_as_null` to
    normalize empty values
  - Simplified parameter configuration if a separate metaobject is created to describe the data structure of a web 
    service or a set of webservices. Parametes can now be created semi-automatically from attributes via 
    `parameters_use_attributes` or `parameters_for_all_attributes`.
  - `timeout` option for the `HttpConnector`
  - Support for XPath-like attribute addresses in JSON-based `CallWebService` actions
- New formulas:
  - `=ObjectProperty()` returns metaobject name, alias, data address, etc.
  - `=RowUID()` returns the value of the UID attribute for the current row.
  - `=Distinct()` to keep only unique values in a list

Improvements:

- The UI5 facade will now remember the last applied widget setup and re-apply it automatically every time the page 
  is opened again.
- Widget `InputButton` can now be used to generate values (e.g. a human readable id of something) with a server 
  action. It will now update its value if it gets a new version of it from the server when performing its button action.
- Improved action authorization policy restrictions. Added `apply_if_input_columns_exists` to allow separate sets of 
  policies for differnt input structures (e.g. input mapped from different objects).
- New configuration options for `CallActionBehavior`: `input_data_event_alias` and `input_data_mapper`.

Important fixes:

- Fixed lots of edge cases with `InputComboTable`s inside `DataSpreadSheet`
- Fixed unwanted dialog refreshes in UI5 on non-critical actions
- Fixed issues with uploads to file storages with `FlysystemConnector` when files did not have an extension or had duplicate filenames.
- Fixed issues on strictly case sensitive servers like Google Cloud AppEngine.

## 1.31 - 18.09.2025

New features:

- Widget setups. Users can now save their setup for tables - columns, sorters, etc. (currently only in UI5 facade)
- CLI task queue to run regular CLI commands, not just actions
- Many new features for DataSpreadSheets based on JExcel
  - If a related object is selected in a dropdown, all columns showing data from that relation are auto-updated
  - Filters can now use widget links to other columns in the same spreadsheet: e.g. `=~data!OtherCol`
  - Conditional properties `disabled_if` and `required_if` also support references to other columns
- Data addresses in meta objects now support default values for placeholders: `[#MYATTR|?NA#]`.
- Ability to apply `mutations` when using `extend_widget`
- AI agents can now have multiple versions similarly to data flows
- Action `DownloadZIP` to download multiple attachments in a ZIP archive
- Formula `=Distinct()`

Improvements:

- Data type option `empty_text` now supported in most JS formatters
- SelfUpdate action can now be run in containers, where PHP is not available globally
- Task queues can now prevent parallel execution of the same task - see `skip_task_if_already_running`
- Ability to use attribute data addresses in parameters of the `CallWebservice` action: `parameters_use_attributes`, `parameters_for_all_attributes`, etc.
- Improvements for HTTP connectors: e.g. `timeout` option
- Option `default_time` to change the time assumed when selecting a data in an `InputDateTime`

## 1.30 - 07.08.2025

New features:

- SQL installers can now execute PHP plugins from inside SQL migrations

Improvements:

- Many improvements for the mutation framework
- Option `auto_column_width` for table widgets
- Improved handling of action effects in widgets, that produce subsheets
- Added debug tooltips for conditional properties like `disabled_if` and `required_if`
- Improved notes an tracking logic in OpenAPI based webserivces

## 1.29 - 19.06.2025

New features:

- Mutation framework to selectively change things in other apps
- `apply_if_exists` and `apply_if_not_exists` for action authorization policies
- New formulas `=isActionAuthorized()`, `=ObjectName()`

Improvements:

- CustomAttributeDefinitionBehavior now supports placeholders in attribute models, making them even more flexible!
- `hidden_if_access_denied` now can evaluate expected input data of Button widgets making it much more accurate. You can control its logic by using different values for this property: `to_action_for_button_input_data`, `to_action_generally`, etc. 
- Further improved attribute list icons in object editor
- Improved policy debug dialogs
- DataTable `row_grouper` can now work with formulas and custom data columns
- Debug tooltips for widgets now include all sorts of `_if` proerties

Important fixes:

- SingleWidget-snippets now working properly

## 1.28 - 13.05.2025

New features:

- Flow notes now give an overview of key facts when a data flow is run - see [axenox.ETL](https://github.com/axenox/ETL/).
- Redesigned attribute tab in object editor to show all attributes and not only direct attributes of the object. Now inherited and generated/custom attributes are visible in all in the same place.
- Attributes produced by the `CustomAttributesJsonBehavior` now can have custom SQL in their data addresses - they support `@SQL` dialect tags.
- Attribute groups in widgets can now be used with aggregators: e.g. `"attribute_group_alias": "ORDER_POS__~DEFAULT_DISPLAY:LIST_DISTINCT"`.
- New formulas `=EnumLookup()` and `=JsonExtract()`

Improvements

- Improved `unpivot_mappings`
	- Added option `from_columns_calculation` to transpose columns dynamically without knowing their names
	- Added option ` ignore_if_missing_from_column`
- Improved rendering of DialogHeader widgets in [JEasyUI facade](https://github.com/exface/jEasyUIFacade/)

## 1.27 - 20.04.2025

New features:

- Automated testing via [axenox.BDT](https://github.com/axenox/BDT/) app
- UXON snippets to create reusable bits of UXON models for widgets, actions, etc.
- Generic excel paste-action `exface.Core.ShowDataImportDialog`
- `UneditableBehavior` to prevent changes on objects on certain conditions
- `lookup_mappings` to look up UIDs of objects in input mappers, etc.
- `column_to_json_mappings` and `json_to_rows_mappings` for data mappers
- Ability to add mappers to the output of export actions via `export_mapper`

Improvements

- Greatly improved web services in [axenox.ETL](https://github.com/axenox/ETL/) to simplify creation of OpenAPI import services
- All filters have `multi_select` enabled now by default
- In-app notifications are now automatically deleted after a configurable time period
- Improved server traces list in DebugContext with better filters
- Attribute groups now can be accessed via relation path: e.g. `RELATED_OBJECT__~editable`.
- Many improvements for custom attributes

## 1.26 - 18.03.2025

New features:

- Custom attributes: using a set of behaviors, you can new dynamically add attributes to meta object from a flexible configuration in the master data of a payload app. See `CustomAttributeDefinitionBehavior`, `CustomAttributesJsonBehavior` and `CustomAttributesLookupBehavior` for details.
- Attribute groups: you can now group attributes in the model of an object and use them in container widgets via `attribute_group_alias`.
- Confirmation popups for actions. Every action can now trigger a confirmation when its button is pressed. The contents is configurable.

Improvements:

- Greatly improved ER diagram in built-in SQL admin (see [axenox.IDE](https://github.com/axenox/IDE/) app)
- Tracer performance summary now includes search & filter controls
- Improved debug output for MS SQL errors
- Improved OrderingBehavior

## 1.25 - 14.02.2025

New features:

- API list in the Administration section to keep track of all web endpoints, their settings and possible connections
- SQL query builders can now use JOINs across multiple data connections if they point to the same DB server
- JSONpath data addresses in SQL query builders
- Added formulas `=If()`, `=IsTrue()`
- Support for SSL connections to MySQL Azure DBs

Improvements:

- Improved action debug output to show all behaviors and sub-action triggered by while the action is performed
- Dashboard filters configuration can now be `disabled_for_widget_ids`

## 1.24 - 22.01.2025

New features:

- AI agents - see app [axenox.GenAI](https://github.com/axenox/GenAI/)
- ChildObjectBehavior
- ChecklistingBehavior
- Hierarchical DataFlow steps
- Behavior configuration can now be translated
- Added formulas `=Filename()`, `=Transliterate()`
- Console widget function `run_command` to trigger commands via button

Improvements:

- Greatly improved model export structure to simplify tracking changes
- Values aggregated to lists (e.g. `DATE:LIST_DISTINCT`) are now properly formatted
- Users can be disabled at a specific date
- `selectable_options` in InputSelect now translatable
- `CallActionBehavior` now allows multiple events

## 1.23 - 26.11.2024

New features:

- Announcements communication channel showing global message strips on top of the app
- New action `ActionChainPerRow`
- New formula `ToHtml`

Improvements:

- Greatly improve multiselect logic in the UI5 facade
- SQL data address properties now support multi-dialect statements with `@T-SQL`, `@MySQL`, etc.

## 1.22 - 12.11.2024

## 1.20 - 01.10.2024

New features:

- `ValidatingBehavior` to define `invalid_if`s on object-level - being applied on every write operation
- `PrintExcel` action using Excel files as templates
- File uploads for DataFlows in axenox.ETL app including the ability to combine web services with Excel upload using extended OpenAPI syntax. That is, you can define OpenAPI web services and "feed" them with uploaded Excels as an alternative.
- Export charts as images
- Detection of corrupted uploads in file connectors
- Ability to create temporary meta objects from code

Improvements

- ExcelBuilder can now read table columns in Excel by name, not only ba coordinate
- Button to repair broken logs in administration UI
- HTTP facade responses can now include `Server-Timing` headers for advanced performance monitoring

## 1.19 - 03.09.2024

New features:

- Manual offline mode ("semi offline")
- Detecting slow networks and going offline automatically
- DiffHtml widget to vizualize diffs for print previews and any HTMLs in general

Improvements:

- Read and export actions now support explicit definition of `columns`
- Data mappers can now inherit columns of `matching_attributes` if to- and from-object have similar attribute names
- Improved print template preview with HTML validation

## 1.18 - 10.07.2024

## 1.17 - 26.04.2024

## 1.16 - 20.03.2024

## 1.14 - 12.01.2023

## 1.13 - 18.12.2023

New features:

- Copy to clipboard from right-click menu in most UI templates
- Quick filters in right-click menu in SAP UI5/Fiori templates
- Indicators with additional colors (e.g. to visualize status) for events in Scheduler widgets
- WYSIWYG and preview modes in InputMarkdown widgets

Improvements:

- InputCombo can now be forced to actively search for a single possible value via `autosearch_single_suggestion`
- Improved Browser cache buster in jEasyUI Facade
- Improvements in the query builders of the UrlDataConnector

## 1.12 - 20.11.2023

New features: 

- New Comparator `][` and `!][` to check for intersections in two value lists
- Added administration dialog to search the entire model
- New option for HTTP facades to include external scripts (e.g. counters) in all templates
- Selected objects from an app (e.g. master data) can now be included in its model via `MetamodelAdditionInstaller`
- New data timeline granularity `all` to show all item in a single view

Improvements: 

- Improved `Scheduler` widget in UI5 facade
- Improved model editors for objects and data types, added more buttons to open relations, etc.
- `TreeTable` and Gantt widgets now allow hiding empty folders
- Added option to commit transactions before the action in `CallActionBehavior`
- Better support for complex inline widgets in UI5 dialog headers: e.g. `ColorIndicator`, `ProgressBar`

## 1.11 - 26.10.2023

New features:

- Entirely new file system model with a universal `FileBuilder` and the possibility to access remote or virtual file systems by using compatible connectors. Added optional app [FlysystemConnector](https://github.com/axenox/FlysystemConnector) with a generic Connector to use with the popular PHP library Flysystem.
- Added aggregators `:MIN_OF()` and `:MAX_OF()` to quickly get the text of the newest comment and similar data
- New `JournalingBehavior` to save entries in a history-table every time certain things happen to an object
- New features for data flows in [axenox.ETL](https://github.com/axenox/ETL/):
	- Added `DataFlowFacade` to build web services for data flows.
	- New flow step `DataSheetToSQL` to import large data sets with better performance

Improvements:

- `DataSpreadSheet` widgets now support copy/paste dropdown values to and from excel using visible names and not techical ids.
- Various improvements in [axenox.ETL](https://github.com/axenox/ETL/)
- Improved performance of the `ExcelBuilder`
- Widget `ImageGallery` does not required file-related configuration anymore for objects with `FileBehavior`
- Fixed prefill issues with multi-select `InputComboTable`

## 1.10 - 07.08.2023

## 1.9 - 27.06.2023

## 1.8 - 27.04.2023

New features:

- NEW Configurable offline apps (PWA) with greatly improved offline data storage. Entire pages can be made offline capable fully automatically with all neccessary data being determined in advance and visualized in `Administration > Pages > Offline apps`.
- NEW Second factor authentication can now be added to any authenticator
- NEW Support for different time zones in data sources
- NEW Data mapper types `row_filter` and `subsheet_mappers`
- NEW Advanced debug output for behaviors + behaviors now visible in the performance chart
- NEW Built-in JavaScript inspector and console, that can be used even without browser support (e.g. on mobile browsers)

Improvements:

- IMPROVED MS SQL queries by allowing to add `WITH NOLOCK` to certain meta objects
- IMPROVED behavior models: order of execution (priority) now configurable

- FIX data authorization point now correctly handles multiple roles assigned to a user

## 1.7 - February 2023

New features:

- NEW app [axenox.IDE](https://github.com/axenox/ide) providing an integrated development environment for files and SQL schemas
- NEW Widget for Gantt charts (experimental)
- NEW `WidgetModifyingBehavior` to modify widget in selected pages
- NEW Pivot-sheets to transpose data sheets in-memory

Improvements:

- IMPROVED `NotifyingBehavior` can now send notifications after all transactions committed
- IMPROVED Action `CallAction`

## 1.6 - December 2022

New features:

- NEW Auto-refresh for dashboards
- NEW Data mapper type `unpivot mapper`
- NEW Action `CallAction` to select the right action depending on the input

Improvements:

- Improved `FileBehavior` to save files in any data source transparently
- Improved security
- Improved action debugger

## 1.5 - October 2022

New features:

- NEW Communication framework to send emails, Teams messages, etc.
- NEW Full JSON support in HTTP task facade
- NEW Data authorization point
- NEW configurable action input validation via `input_invalid_if`

Improvements:

- Improved debugger menu
- Improved `ActionChain` configuration
- Improved Git console in `Administration > Metamodel > Apps`

## 1.4 - March 2022

New features:

- NEW GUI to install payload packages on a workbench(`Administration > Package manager`)
- NEW Single-sign-on via SQL query to validate passwords against hashes stored in a database by other applications
- NEW PDF layout printer
- NEW Widget function framework + action `CallWidgetFunction`
- NEW Map widget layers `DataLines` and `DataPoints`
- NEW Widget `InputSelectButtons`

Improvements:

- Improved `disabled_if` and `hidden_if` configuration of widgets
- Improved `StateMachineBehavior`, added automatically generated flow diagrams
- Improved widget `DataSpreadsheet`
- Improved data mappers now allowing explicit ordering and adding using custom classes
- Much improved form layouts in the UI5 facade

## 1.3 - may 2021

New features:

- NEW action scheuler: `Administration > BG Processing > Scheduler`
- NEW infrastructure app [axenox.ETL](https://github.com/axenox/ETL) to build and run ETL processes
- NEW Single-Sign-On via OAuth 2.0: e.g. with [Microsoft 365 / Azure](https://github.com/axenox/Microsoft365Connector), [Google](https://github.com/axenox/GoogleConnector), etc.
- NEW OAuth2 authentication for HTTP data connections
- NEW data connector apps for [Google APIs](https://github.com/axenox/GoogleConnector) and [Microsoft Graph](https://github.com/axenox/Microsoft365Connector) 
- NEW Error monitor to keep track of recent errors incl. dashboard for support user group
- NEW configurable home-pages for user groups
- NEW widgets 
	- `Map` for interactive maps with various layers
	- `InputCustom` to hook-in arbitrary JS libraries easily (WYSIWYG editors, etc.)
	- `InputTags` to quickly select tags, categories, etc.
	- `InputMarkdown` - WYSIWYG MarkDown editor
- NEW query builder to read Excel files (*.xlsx)

Improvements:

- Improved prefill debugger
- Much improved auto-detection of objects and widgets affected by an action + custom `effects` in action models

## 1.2

New features:

- NEW Task queues to process tasks in the background: `Administration > BG Processing`
- NEW generic offline queue for server actions available for PWA facades - see `exface.UI5Facade` for an example.
- NEW Built-in usage monitor: `Administration > Monitor`.
- NEW wireframe-previews in widget presets.
- NEW improved UXON editor incl. code-editor, copy/paste support and more.

Improvements:

- FIX improved exception handling in command line actions

## 1.1

New features:

- NEW Translation module. 
	- Now most components of the meta model are now translatable right inside their model editors: meta objects, attributes, action models, pages and messages.
	- Comfortale translation UI with complete key listing, a second reference language, etc.
- NEW support for running the workbench on Microsoft IIS and SQL Server
- NEW static event listeners now configurable in the `System.config.json` allowing handlers to react to events without being previously registered from PHP code.

## 1.0

First stand-alone release without the dependency on an external CMS-system.

New features:

- NEW page editor.
- NEW Security system based on authorization points and flexible policies.

## 0.x

Before version 1.0, the workbench relied on an external CMS system, that would provide frontend-rendering, routing, menus and access permissions to those things. The CMS was attached using a special connector, like the `ModxCmsConnector` for the Evolution CMS (formally MODx Evolution).