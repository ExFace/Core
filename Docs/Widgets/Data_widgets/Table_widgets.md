# Table widgets

DataTable is one of the most important widgets, but there are also other table-like widgets. As all [data widgets](index.md), they follow the same general structure, but offer table-specific featurs in. 

## Referencing column values

Widget links can reference a column by its data column name or attribute alias:

- `=myTable!Col1` uses the widget's default row context, normally the selection.
- `=myTable!Col1$2` reads row index 2 (row indexes start with zero).
- `=myTable!Col1$~loaded:LIST` concatenates the column values from all currently loaded rows.
- `=myTable!Col1$~selected:LIST` concatenates the values from selected rows.
- `=myTable!Col2$~loaded:SUM` sums the values from all currently loaded rows.

`~loaded` does not fetch unloaded pages. `~selected` uses the widget's logical selection,
including saved selections from other pages where the facade supports them.
Spreadsheet self-references without an explicit row selector retain their current-row context.

Supported aggregators are `LIST`, `LIST_DISTINCT`, `SUM`, `AVG`, `MIN`, `MAX`,
`COUNT` and `COUNT_DISTINCT`. Lists use the column attribute's value list delimiter,
or the platform's default delimiter for columns not bound to an attribute.

## Table features
### Columns and column groups

All table widgets have columns. Columns often have additional controls to quickly sort or filter them. This features work in-sync with [Data configurators and setups](Data_configurators_and_setups.md). 

Columns can be placed in column groups to have multiple heading levels. By default, every data widget has one main column group. 
### Cell widgets

The cells of the table are widgets too. Any widget, that can be bound to a data column, can be used in a table cell. 

If no `cell_widget` is specified, a table will render the default display widget for the bound attribute or the generic `Display` widget for non-attribute columns. 
### Editable tables

Using an input widget will make the table editable. Alternatively, setting `editable` to `true` on table level will make all columns bound to editable attributes of the object use default editors instead of display widgets. 

Editable tables will not save their data automatically. A button is needed to process changes. 
### Row grouper

Rows with the same value in a certain column can be displayed as a collapsible groups titled by that value. When a grouper is used, the column being grouped over must be used as the first sorter to ensure columns of a group always stay together. 
### Row details

Rows can be expanded to show a details panel with additional information loaded from the server for each row. 

### Froze columns

## Configurators and setups

TODO

## More table widgets

### DataCards

Renders rows as cards in a masonry layout. Cards can be clicked and selected just like rows - they only look differently. 

### DataList

Has only one column, where cell widgets are all put into a single cell. Alignment can be used to put them on the right or left side. Good for very narrow spaces. 

### DataTableResponsive

While shown as a DataTable on wide screens, it gradually turns into a DataList with decreasing width. Separate columns "overflow" into multi-value cells. Columns with `visibility:promoted` will always remain separate columns. 

### DataSpreadSheet 

Similar to Excel. Renders editable cells by default. Supports keyboard navigation and Excel-like pull-down replication of values. 

In contrast to regular spreadsheets, cell widgets can be combos and selects to improve input experience. 

#### Saving spreadsheets with deleted rows

A save button with `exface.Core.SaveData` only creates and updates the rows of the spreadsheet. Rows, that the 
user removed from the spreadsheet, will reappear after the next refresh. If removed rows should be deleted in 
the data source too, use `exface.Core.ReplaceData` instead. It sends all rows together with the filters of the 
spreadsheet and deletes every row matching these filters, that is not in the spreadsheet anymore - the same 
way data of a spreadsheet is saved as a subsheet of a parent object.

```json
{
    "widget_type": "DataSpreadSheet",
    "object_alias": "my.App.ORDER_POS",
    "filters": [
        {"attribute_alias": "ORDER", "comparator": "==", "hidden": true, "required": true}
    ],
    "buttons": [
        {
            "caption": "Save",
            "action": {"alias": "exface.Core.ReplaceData", "require_filter_attributes": ["ORDER"]}
        }
    ]
}
```

Keep in mind:

- `exface.Core.ReplaceData` is only supported for buttons of a `DataSpreadSheet`. Other widgets like tables are not
supported - even if they are not paged and show all rows - because only the spreadsheet sends its filters together with 
all rows and lets users remove rows in the UI first. Outside of buttons (e.g. scheduled tasks or the CLI), the
action can be used with input data containing the filters.
- The spreadsheet must show all rows matching its filters: it must not be paged and must not have visible 
filters. Otherwise the button cannot be rendered.
- If the spreadsheet has no filters with values or was not loaded yet, nothing is saved or deleted. The user sees 
the error `8M4KQ2D` ("The data cannot be saved because the table was not loaded completely") and has to reload
the table before saving again.
- **`require_filter_attributes` is required** for `ReplaceData`: it lists the attributes, that must always be filtered to 
restrict the replacement - e.g. the relation to the parent object. The action will not run without it. 
These required filters must use the comparator `==` (exact match) - set it explicitly in the filter. Filters
with any other comparator (including the default `=`, that also matches parts of texts and even numbers - e.g. 
`12` matches `1200`) are rejected. This is particularly important for hidden filters: `hidden: true` gives the 
filter a simple hidden input instead of a select or combo, so it uses `=` by default even for relations.
- The filters sent to the server are the current values of the filters at the time of saving - they are not 
remembered when the data is loaded. If a filter changes after loading without the spreadsheet being reloaded
(e.g. a hidden filter linked to another widget), the rows shown and the filters do not match anymore and rows 
matching the new filters would be replaced, even if the user never saw them. Make sure, filters only change 
together with a reload - e.g. via `apply_on_change` of the filter.
- Rows without a value for an attribute from `require_filter_attributes` get the value of that filter
automatically - e.g. the relation to the parent object. The spreadsheet does not need a column for it. Values
already present in rows are not overwritten. The value of such a filter must be a single value, that is valid for 
the data type of its attribute (e.g. a number for a numeric key) - otherwise nothing is saved or deleted and
an error is shown.

### DataMatrix

A DataTable with one or more columns "transposed". For example if you have sales values per week day, a DataMatrix can display week days as columns, putting an entire week into a single row. 

### PivotTable

Interactive data analysis tool - similar to Excel pivot allowing users to play around with the initial set of columns. 

### DataTree

TODO

### DataImporter

A special table for inputs only. It does not read data at all, but offers more tools to copy-paste data from external resources (typically Excel). 
