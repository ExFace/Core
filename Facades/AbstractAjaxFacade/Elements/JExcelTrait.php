<?php
namespace exface\Core\Facades\AbstractAjaxFacade\Elements;

use exface\Core\Factories\WidgetLinkFactory;
use exface\Core\Interfaces\Widgets\WidgetLinkCoordinateInterface;
use exface\Core\Exceptions\Widgets\WidgetCoordinateUnresolvableError;

use exface\Core\DataTypes\NumberEnumDataType;
use exface\Core\Interfaces\DataTypes\EnumDataTypeInterface;
use exface\Core\Widgets\ButtonGroup;
use exface\Core\Widgets\Data;
use exface\Core\Widgets\DataColumn;
use exface\Core\Interfaces\Actions\ActionInterface;
use exface\Core\Interfaces\Actions\iReplaceData;
use exface\Core\Widgets\InputSelect;
use exface\Core\Widgets\InputCombo;
use exface\Core\Exceptions\Facades\FacadeLogicError;
use exface\Core\Factories\DataSheetFactory;
use exface\Core\DataTypes\StringDataType;
use exface\Core\Widgets\InputHidden;
use exface\Core\Widgets\InputNumber;
use exface\Core\Widgets\InputCheckBox;
use exface\Core\Widgets\Display;
use exface\Core\DataTypes\NumberDataType;
use exface\Core\DataTypes\BooleanDataType;
use exface\Core\Widgets\DataSpreadSheet;
use exface\Core\Widgets\DataImporter;
use exface\Core\Exceptions\Facades\FacadeUnsupportedWidgetPropertyWarning;
use exface\Core\Widgets\Parts\ConditionalProperty;
use exface\Core\Widgets\Parts\DataSpreadSheetFooter;
use exface\Core\CommonLogic\Model\RelationPath;
use exface\Core\Widgets\InputComboTable;
use exface\Core\Exceptions\Widgets\WidgetConfigurationError;
use exface\Core\Exceptions\Facades\FacadeRuntimeError;
use exface\Core\Widgets\Input;
use exface\Core\Interfaces\Model\ExpressionInterface;
use exface\Core\Interfaces\WidgetInterface;
use exface\Core\Facades\AbstractAjaxFacade\Formatters\JsNumberFormatter;
use exface\Core\Widgets\InputText;
use exface\Core\Widgets\Text;
use exface\Core\Interfaces\Widgets\iCanBeRequired;
use exface\Core\Widgets\DataButton;
use exface\Core\Widgets\DataTable;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\Widgets\ColorIndicator;
use exface\Core\Widgets\ProgressBar;
use exface\Core\Facades\AbstractAjaxFacade\Formatters\JsBooleanFormatter;
use exface\Core\DataTypes\SortingDirectionsDataType;

/**
 * Common methods for facade elements based on the jExcel library.
 * 
 * ## API
 * 
 * ### exfWidget
 *
 * - getJExcel() : Object
 * - getDom() : DomElement
 * - getData() : array - returns the current array of data rows
 * - getDataChanged() : array - returns only the rows the user actually changed (uses the change earmark)
 * - getChangedRowIndexes() : Object - map {rowIdx: true} of rows with at least one earmarked (changed) cell
 * - getSelectedRowIndexes() : array - indexes of the selected rows (empty if nothing is selected)
 * - getDataLastLoaded() : array - returns the array of data rows as received from the server or dataGetter.
 * - getColumnName(iColIdx) : string
 * - getColumnIndex(string colName) : int
 * - setValueGetterRow(iRow) : void
 * - getValueGetterRow() : Object,
 * - getColumnModel(int iColIdx) : ColumnModel
 * - getInitValue(iCol, iRow) : mixed
 * - restoreInitValue(iCol, iRow) : void
 * - hasChanged(iCol, iRow, mValue) : bool
 * - hasChanges() : bool
 * - rememberUserInput() : void - remembers the changed cells per row key to merge them into the next loaded data (only with `lazy_loading_merges_user_data`)
 * - mergeUserInput(aRows, oDataWithUserInput) : Object - returns the remembered cells to set in refreshed rows and the number of changed rows, that are gone
 * - rememberSentRows(aRows, bPartial) : void - remembers the row keys of rows an action got if it got only some (`input_rows: selected`)
 * - markSentRowsHandled() : bool - leaves the remembered rows out when the unsaved changes are merged into refreshed data; FALSE if nothing was remembered
 * - validateValue(iCol, iRow, mValue) : mixed
 * - validateCell(cell, iCol, iRow, mValue, bParseValue) : mixed
 * - validateAll(aOnlyRowIdxs) : void - validates all rows or only the given row indexes (e.g. those an action receives)
 * - hasInvalidCells(aOnlyRowIdxs) : bool - checks for invalid cells in all rows or only in the given row indexes
 * - refreshConditionalColumnVisibility() : void
 * - refreshConditionalProperties();
 * - isDropdownValueValid (iCol, iRow, mValue = null) : bool // checks if the current dropdown value (or a passed parameter) is valid in the filter context
 * - convertArrayToData(aDataArray) : array
 * - convertDataToArray(aDataRows) : array
 * - setDisabled(bDisable) : bool
 * - isDisabled() : bool
 * - refreshDropdown(iColIdx) : Promise
 * - updateDependantColumns(iColIdx, iRowIdx, mValue) : void
 * - lockDropdownColumnWidth(iColIdx, domCell) : void // Locks the column width while a dropdown is opened (only active if auto-column-width mode is enabled.)
 * - unlockDropdownColumnWidth(iColIdx) : void
 * - unlockAllDropdownColumnWidths() : void
 * - success(data, textStatus, jqXHR)
 * - error(jqXHR, textStatus, errorThrown)
 * - bLoaded: bool // true after all constructors ran
 * - bDataLoaded: bool // true if the current data was set from server data or a data getter (rows array), false after reset/empty
 * - _autoColumnWidth: bool 
 * 
 * ### ColumnModel
 * 
 * Accessible via `{$this->buildJsJqueryElement()}[0].exfWidget.getColumnModel(iColIdx)` or similar.
 * 
 * - dataColumnName: string,
 * - caption: string,
 * - tooltip: string,
 * - parser: function(mValue),
 * - formatter: function(mValue),
 * - validator: function(mValue),
 * - hidden: bool,
 * - lazyLoading: bool,
 * - wasLazyLoaded: bool,
 * - requestConfig: Object,
 * - isRelation: bool,
 * - relatedCols: array,
 * - isSelfReferencing: bool,
 * - dropdownIdField: string,
 * - dropdownLabelField: string,
 * - system: bool,
 * - conditionizeVisibility: function(oWidget)
 * - conditionize: function(oWidget)
 * 
 * ## Usage
 * 
 * Make sure to include jExcel in the dependecies of the facade - e.g. via composer:
 * 
 * ```
 * {
 *  "require": {
 *      "npm-asset/jspreadsheet-ce" : "^4.10",
		* "npm-asset/jspreadsheet--autowidth" : "^2"
 *  }
 * }
 * 
 * ```
 * 
 * If your facade is based on the `AbstractAjaxFacade`, add these configuration options
 * to the facade config file. Make sure, each config option points to an existing
 * include file!
 * 
 * ```
 *  "LIBS.JEXCEL.JS": "npm-asset/jspreadsheet-ce/dist/index.js",
 *  "LIBS.JEXCEL.JS_JSUITES": "npm-asset/jsuites/dist/jsuites.js",
 *  "LIBS.JEXCEL.CSS": "npm-asset/jspreadsheet-ce/dist/jspreadsheet.css",
 *	"LIBS.JEXCEL.CSS_JSUITES": "npm-asset/jsuites/dist/jsuites.css"
 *  "LIBS.JEXCEL.PLUGINS": {
 *		"jss_autoWidth": "npm-asset/jspreadsheet--autowidth/plugins/dist/autoWidth.min.js"
 *	},
 * ```
 * 
 * NOTE: This trait requires the exfTools JS library to be available!
 * 
 * @method DataSpreadSheet|DataImporter getWidget()
 * 
 * @author Andrej Kabachnik
 *
 */
trait JExcelTrait 
{
    use JsDataValueTrait;

    use JsConditionalPropertyTrait;
    
    private $onInitScripts = [];
    
    /**
     * @return void
     */
    protected function registerReferencesAtLinkedElements()
    {
        $widget = $this->getWidget();
        
        if ($widget instanceof DataSpreadSheet) {
            $this->registerReferencesAtLinkedElementsForSpreadSheet($widget);
        }
    }
    
    /**
     * 
     * @param DataSpreadSheet $widget
     * @throws FacadeUnsupportedWidgetPropertyWarning
     */
    protected function registerReferencesAtLinkedElementsForSpreadSheet(DataSpreadSheet $widget)
    {
        // Add live refs links for default_row
        if ($widget->hasDefaultRow() === true) {
            foreach ($widget->getDefaultRow() as $columnName => $expr) {
                if ($expr->isReference() === true) {
                    $link = $expr->getWidgetLink($this->getWidget());
                    $linked_element = $this->getFacade()->getElement($link->getTargetWidget());
                    // TODO this does not work if another row was accidentally added. It would
                    // be better if we mark the default_row somehow.
                    if ($linked_element) {
                        $script = <<<JS
                        
    !function(){
        var jqExcel = {$this->buildJsJqueryElement()};
        var aData = jqExcel.jspreadsheet('getData');
        if (aData.length > {$this->getMinSpareRows()}) {
            return;
        }
        
        var oFirstRow = {$this->buildJsDataGetter()}.rows[0] || {};
        oFirstRow["{$columnName}"] = {$linked_element->buildJsValueGetter($link->getTargetCoordinate())};
        {$this->buildJsDataSetter('{rows: [oFirstRow]}')};
        {$this->buildJsFixedFootersSpread()}
    }();
    
JS;
                        $linked_element->addOnChangeScript($script);
                    }
                } else {
                    // TODO add support for other attributes and static values in default_row.
                    // Probably need to mark the row as default_row, so that linked values from above
                    // can be set even if the first row exists.
                    throw new FacadeUnsupportedWidgetPropertyWarning('Cannot use "' . $expr->toString() . '" in default_row property of ' . $this->getWidget()->getWidgetType() . ': only widget links currently supported!');
                }
            }
        }
        
        // add live refs for fixed footer values
        foreach ($widget->getColumns() as $col) {
            if ($col->hasFooter() === true) {
                $footer = $col->getFooter();
                if ($footer->hasFixedValue() === true) {
                    $expr = $footer->getFixedValue();
                    if ($expr->isReference()) {
                        $link = $expr->getWidgetLink($col);
                        $linked_element = $this->getFacade()->getElement($link->getTargetWidget());
                        // FIXME if multiple footers have live refs, each one will remove the value
                        // of the previous one. Need a better footer-setter here! Maybe something like
                        // in buildJsFixedFootersOnLoad()
                        if ($linked_element) {
                            $script = <<<JS
                            
    !function(){
        var jqExcel = {$this->buildJsJqueryElement()};
        var oData = {
            footer: [
                {
                    {$col->getDataColumnName()}: {$linked_element->buildJsValueGetter($link->getTargetCoordinate())}
                }
            ]
        }
        {$this->buildJsFooterRefresh('oData', 'jqExcel')}
        {$this->buildJsFixedFootersSpread()}
    }();
    
JS;
                            $linked_element->addOnChangeScript($script);
                        }
                    }
                }
            }
        }
    }
    
    /**
     * 
     * @return string[]
     */
    protected function buildHtmlHeadTagsForJExcel() : array
    {
        $facade = $this->getFacade();
        $includes = [
            '<script type="text/javascript" src="' . $facade->buildUrlToSource('LIBS.JEXCEL.JS') . '"></script>',
            '<script type="text/javascript" src="' . $facade->buildUrlToSource('LIBS.JEXCEL.JS_JSUITES') . '"></script>',
            '<link href="' . $facade->buildUrlToSource('LIBS.JEXCEL.CSS') . '" rel="stylesheet" media="screen">',
            '<link href="' . $facade->buildUrlToSource('LIBS.JEXCEL.CSS_JSUITES') . '" rel="stylesheet" media="screen">'
        ];
        $includes[] = '<script src="' . $facade->buildUrlToVendorFile('exface/core/Facades/AbstractAjaxFacade/js/exfColorTools.js') . '"></script>';
        $includes[] = '<script src="' . $facade->buildUrlToVendorFile('exface/core/Facades/AbstractAjaxFacade/js/exfJExcelDisplayRenderers.js') . '"></script>';
        $includes[] = '<link href="' . $facade->buildUrlToVendorFile('exface/core/Facades/AbstractAjaxFacade/js/exfJExcelDisplayRenderers.css') . '" rel="stylesheet" media="screen">';
        if ($facade->getConfig()->hasOption('LIBS.JEXCEL.PLUGINS')) {
            foreach ($facade->getConfig()->getOption('LIBS.JEXCEL.PLUGINS') as $path) {
                $includes[] = '<script type="text/javascript" src="' . $facade->buildUrlToVendorFile($path) . '"></script>';
            }
        }
        return $includes;
    }

    /**
     * adds a button to add one or more rows to the spreadsheet
     * 
     * @param ButtonGroup $btnGrp
     * @param int $index
     */
    protected function addNewRowsButton(ButtonGroup $btnGrp, int $index = 0) : void
    {        
        $widget = $this->getWidget();
        $translator = $widget->getWorkbench()->getCoreApp()->getTranslator();

        if ($this->getAllowAddRows()){
            $btnGrp->addButton($btnGrp->createButton(new UxonObject([
                    'widget_type' => 'Button',
                    'icon' => 'plus',
                    'caption' => $translator->translate('WIDGET.JEXCEL.ADD_ROWS_BUTTON_CAPTION'),
                    'align' => 'right',
                    'action' => [
                        'alias' => 'exface.Core.CustomFacadeScript',
                        'script' => <<<JS
                            {$this->buildJsJqueryElement()}[0].exfWidget.showAddRowsDialogue();
    JS
                    ]
                ])), $index);
        }

    }

    
    /**
     * {@inheritDoc}
     * 
     * Supported areas:
     * 
     * - `column.<data_column_name>` - the header and all cells of a column
     * - `column.<data_column_name>$<n>` - the cell of a column in the n-th row from the top of the data (1-based)
     * - `table` - the entire sheet
     * 
     * Unknown areas and columns resolve to the whole widget.
     * 
     * @see AbstractJqueryElement::buildCssFocusAreaSelector()
     */
    public function buildCssFocusAreaSelector(?string $areaId = null) : string
    {
        $sheetSelector = '#' . $this->getId();
        if ($areaId === null || $areaId === 'table') {
            return $sheetSelector;
        }
        if (! StringDataType::startsWith($areaId, 'column.')) {
            return $sheetSelector;
        }
        $columnName = StringDataType::substringAfter($areaId, 'column.');
        $rowNumber = null;
        if (strpos($columnName, '$') !== false) {
            $rowNumber = StringDataType::substringAfter($columnName, '$', false, false, true);
            $columnName = StringDataType::substringBefore($columnName, '$', false, false, true);
        }
        // jExcel cells have the index of the column in `data-x`. jExcel columns are rendered for all
        // widget columns in the same order (hidden columns included) - see buildJsJExcelColumns()
        $colIdx = null;
        foreach (array_values($this->getWidget()->getColumns()) as $idx => $col) {
            if ($col->getDataColumnName() === $columnName) {
                $colIdx = $idx;
                break;
            }
        }
        if ($colIdx === null) {
            return $sheetSelector;
        }
        if ($rowNumber !== null && is_numeric($rowNumber) && intval($rowNumber) > 0) {
            return "{$sheetSelector} tbody > tr:nth-child(" . intval($rowNumber) . ") > td[data-x=\"{$colIdx}\"]";
        }
        return "{$sheetSelector} thead > tr:first-child > td[data-x=\"{$colIdx}\"], {$sheetSelector} tbody > tr > td[data-x=\"{$colIdx}\"]";
    }
    
    /**
     * Returns the jQuery element for jExcel - e.g. $('#element_id') in most cases.
     * @return string
     */
    protected function buildJsJqueryElement() : string
    {
        return "$('#{$this->getId()}')";
    }
    
    /**
     * 
     * @return string
     */
    protected function buildHtmlJExcel() : string
    {
        return <<<JS

<div id="{$this->getId()}" class="{$this->buildCssWidgetClass()}"></div>

JS;
    }
      
    /**
     * 
     * @return string
     */
    protected function buildJsJExcelInit() : string
    {
        $widget = $this->getWidget();
        $colNamesJson = json_encode($this->makeUniqueColumnNames());
        $allowInsertRow = $this->getAllowAddRows() ? 'true' : 'false';
        $allowDragRow = $this->getAllowToDragRows() ? 'true' : 'false';
        $allowDeleteRow = $this->getAllowDeleteRows() ? 'true' : 'false';
        $allowEmptyRows = $this->getAllowEmptyRows() ? 'true' : 'false';
        $wordWrap = $widget->getNowrap() ? 'false' : 'true';
        $wrapCaptions = $this->escapeBool(!$widget->getNowrapCaptions());
        $autoColumnWidth = $this->escapeBool($widget->getAutoColumnWidth());
        $stripeTable = $this->escapeBool($widget->getStriped());
        $disabledJs = $widget->isDisabled() ? 'true' : 'false';
        // The ID is part of a jQuery event namespace (see the ajaxError listener in the JS below), which makes the
        // listener unique per spreadsheet: `.off()` removes only the listener of this widget, so it is not
        // registered twice if the widget is initialized again and does not affect other spreadsheets.
        // jQuery splits namespaces at dots (`ajaxError.a.b` means the two namespaces `a` and `b`), but widget IDs
        // may contain dots and other special characters. Replacing every non-word character by `_` keeps the
        // whole ID in one namespace.
        $ajaxErrorNamespace = preg_replace('/\W/', '_', $this->getId());

        $translator = $widget->getWorkbench()->getCoreApp()->getTranslator();
        
        if (($widget instanceof DataSpreadSheet) && $widget->hasRowNumberAttribute()) {
            $rowNumberCol = $widget->getRowNumberColumn();
            $rowNumberColNameJs =  "'{$rowNumberCol->getDataColumnName()}'";
        } else {
            $rowNumberCol = null;
            $rowNumberColNameJs = 'null';
        }
        
        $columnsJson = $this->buildJsJExcelColumnModels($rowNumberCol);
        
        return <<<JS

    {$this->buildJsJqueryElement()}
    {$this->buildJsResetSelection('')}
    .jspreadsheet({
        data: [ [] ],
        columnSorting: {$this->escapeBool($this->getWidget()->getAllowSortingLoadedData())},
        filters: {$this->escapeBool($this->getWidget()->getAllowFilteringLoadedData())},
        allowRenameColumn: false,
        allowInsertColumn: false,
        allowDeleteColumn: false,
        allowInsertRow: $allowInsertRow,
        rowDrag: $allowDragRow,
        allowDeleteRow: $allowDeleteRow,
        wordWrap: $wordWrap,
        tableOverflow: {$autoColumnWidth},
        allowDeletingAllRows: true, 
        {$this->buildJsJExcelColumns()}
        {$this->buildJsJExcelMinSpareRows()}
        text:{
            noRecordsFound: '{$translator->translate('WIDGET.JEXCEL.NO_RECORDS_FOUND')}',
            showingPage: '{$translator->translate('WIDGET.JEXCEL.SHOWING_PAGE')}',
            show: '{$translator->translate('WIDGET.JEXCEL.SHOW')}',
            entries: '{$translator->translate('WIDGET.JEXCEL.ENTRIES')}',
            insertANewColumnBefore: '{$translator->translate('WIDGET.JEXCEL.INSERT_NEW_COLUMN_BEFORE')}',
            insertANewColumnAfter: '{$translator->translate('WIDGET.JEXCEL.INSERT_NEW_COLUMN_AFTER')}',
            deleteSelectedColumns: '{$translator->translate('WIDGET.JEXCEL.DELETE_SELECTED_COLUMNS')}',
            renameThisColumn: '{$translator->translate('WIDGET.JEXCEL.RENAME_COLUMN')}',
            orderAscending: '{$translator->translate('WIDGET.JEXCEL.ORDER_ASCENDING')}',
            orderDescending: '{$translator->translate('WIDGET.JEXCEL.ORDER_DESCENDING')}',
            insertANewRowBefore: '{$translator->translate('WIDGET.JEXCEL.INSERT_NEW_ROW_BEFORE')}',
            insertANewRowAfter: '{$translator->translate('WIDGET.JEXCEL.INSERT_NEW_ROW_AFTER')}',
            deleteSelectedRows: '{$translator->translate('WIDGET.JEXCEL.DELETE_SELECTED_ROWS')}',
            editComments: '{$translator->translate('WIDGET.JEXCEL.EDIT_COMMENTS')}',
            addComments: '{$translator->translate('WIDGET.JEXCEL.ADD_COMMENTS')}',
            comments: '{$translator->translate('WIDGET.JEXCEL.COMMENTS')}',
            clearComments: '{$translator->translate('WIDGET.JEXCEL.CLEAR_COMMENTS')}',
            clearColumnFilter: '{$translator->translate('WIDGET.JEXCEL.CLEAR_COLUMN_FILTER')}',
            copy: '{$translator->translate('WIDGET.JEXCEL.COPY')}',
            paste: '{$translator->translate('WIDGET.JEXCEL.PASTE')}',
            saveAs: '{$translator->translate('WIDGET.JEXCEL.SAVE_AS')}',
            areYouSureToDeleteTheSelectedRows: '{$translator->translate('WIDGET.JEXCEL.CONFIRM_DELETE_ROWS')}',
            areYouSureToDeleteTheSelectedColumns: '{$translator->translate('WIDGET.JEXCEL.CONFIRM_DELETE_COLUMNS')}',
            thisActionWillDestroyAnyExistingMergedCellsAreYouSure: '{$translator->translate('WIDGET.JEXCEL.CONFIRM_DESTROY_MERGED_CELLS')}',
            thisActionWillClearYourSearchResultsAreYouSure: '{$translator->translate('WIDGET.JEXCEL.CONFIRM_CLEAR_SEARCH')}',
            thereIsAConflictWithAnotherMergedCell: '{$translator->translate('WIDGET.JEXCEL.ERROR_MERGED_CELL_CONFLICT')}',
            invalidMergeProperties: '{$translator->translate('WIDGET.JEXCEL.ERROR_INVALID_MERGE_PROPERTIES')}',
            cellAlreadyMerged: '{$translator->translate('WIDGET.JEXCEL.ERROR_CELL_ALREADY_MERGED')}',
            noCellsSelected: '{$translator->translate('WIDGET.JEXCEL.NO_CELLS_SELECTED')}',
        },
        contextMenu: function(obj, x, y, e) {
            // in order to add/remove items we need to overwrite the entire context menu.
            // seems like an unfortunate implementation on their side, but there is no way to just add/remove items from the default menu.
            // https://bossanova.uk/jspreadsheet/v4/examples/contextmenu

            var items = [];

            if (y == null) {
                // Insert a new column
                if (obj.options.allowInsertColumn == true) {
                    items.push({
                        title:obj.options.text.insertANewColumnBefore,
                        onclick:function() {
                            obj.insertColumn(1, parseInt(x), 1);
                        }
                    });
                }

                if (obj.options.allowInsertColumn == true) {
                    items.push({
                        title:obj.options.text.insertANewColumnAfter,
                        onclick:function() {
                            obj.insertColumn(1, parseInt(x), 0);
                        }
                    });
                }

                // Delete a column
                if (obj.options.allowDeleteColumn == true) {
                    items.push({
                        title:obj.options.text.deleteSelectedColumns,
                        onclick:function() {
                            obj.deleteColumn(obj.getSelectedColumns().length ? undefined : parseInt(x));
                        }
                    });
                }

                // Rename column
                if (obj.options.allowRenameColumn == true) {
                    items.push({
                        title:obj.options.text.renameThisColumn,
                        onclick:function() {
                            obj.setHeader(x);
                        }
                    });
                }

                // Sorting
                if (obj.options.columnSorting == true) {
                    // Line
                    items.push({ type:'line' });

                    items.push({
                        title:obj.options.text.orderAscending,
                        onclick:function() {
                            obj.orderBy(x, 0);
                        }
                    });
                    items.push({
                        title:obj.options.text.orderDescending,
                        onclick:function() {
                            obj.orderBy(x, 1);
                        }
                    });
                }
            } else {
                // Insert new row
                if (obj.options.allowInsertRow == true) {
                    items.push({
                        title:obj.options.text.insertANewRowBefore,
                        onclick:function() {
                            obj.insertRow(1, parseInt(y), 1);
                        }
                    });
                    
                    items.push({
                        title:obj.options.text.insertANewRowAfter,
                        onclick:function() {
                            obj.insertRow(1, parseInt(y));
                        }
                    });
                }

                if (obj.options.allowDeleteRow == true) {
                    items.push({
                        title:obj.options.text.deleteSelectedRows,
                        onclick:function() {
                            obj.deleteRow(obj.getSelectedRows().length ? undefined : parseInt(y));
                        }
                    });
                }

                if (x) {
                    if (obj.options.allowComments == true) {
                        items.push({ type:'line' });

                        var title = obj.records[y][x].getAttribute('title') || '';

                        items.push({
                            title: title ? obj.options.text.editComments : obj.options.text.addComments,
                            onclick:function() {
                                obj.setComments([ x, y ], prompt(obj.options.text.comments, title));
                            }
                        });

                        if (title) {
                            items.push({
                                title:obj.options.text.clearComments,
                                onclick:function() {
                                    obj.setComments([ x, y ], '');
                                }
                            });
                        }
                    }
                }
            }

            // Clear all column filters
            if (obj.options.filters == true && x !== null && x !== undefined) {
                if (obj.filters) {
                    items.push({ type: 'line' });
                    items.push({
                        title: obj.options.text.clearColumnFilter,
                        onclick: function() {
                            obj.resetFilters();
                        }
                    });
                }
            }

            // Line
            items.push({ type:'line' });

            // Copy
            items.push({
                title: obj.options.text.copy,
                shortcut: 'Ctrl + C',
                onclick: function() {
                    obj.copy(true);
                }
            });

            // Paste
            if (navigator && navigator.clipboard) {
                items.push({
                    title: obj.options.text.paste,
                    shortcut: 'Ctrl + V',
                    onclick: function() {
                        if (obj.selectedCell) {
                            navigator.clipboard.readText().then(function(text) {
                                if (text) {
                                    obj.paste(obj.selectedCell[0], obj.selectedCell[1], text);
                                }
                            });
                        }
                    }
                });
            }

            // Save
            if (obj.options.allowExport) {
                items.push({
                    title: obj.options.text.saveAs,
                    shortcut: 'Ctrl + S',
                    onclick: function () {
                        obj.download();
                    }
                });
            }

            // NOTE: we removed 'about' item here

            return items;
        },
        onload: function(instance) {
            var jqSelf = {$this->buildJsJqueryElement()};
            var oWidget = jqSelf[0].exfWidget;
            {$this->buildJsFixedFootersOnLoad('jqSelf')}
            
            try {
                if (instance.exfWidget !== undefined) {
                    jqSelf.find('thead > tr > td').each(function(iIdx, oTD) {
                        var iX = $(oTD).data('x');
                        if (iX !== undefined) {
                            oTD.title = instance.exfWidget.getColumnModel(iX).tooltip;
                        }
                    });
                }
            } catch (e) {
                console.warn('Cannot set tooltips for columns:', e);
            }

            if (oWidget !== undefined && oWidget.isDisabled() === true) {
                {$this->buildJsSetDisabled(true)}
            }

            // custom styling flags
            if ({$wrapCaptions} === true) {
                jqSelf.addClass('exf-wrap-captions');
            }
            if ({$stripeTable} === true) {
                jqSelf.addClass('exf-stripe-table');
            }
            if ({$autoColumnWidth} === true) {
                jqSelf.addClass('exf-auto-column-width');
            }

            // adding a custom onclick event to the table, in oder to open the editor of dropdowns with a single click
            // Idea based off https://github.com/jspreadsheet/ce/issues/1029 , 
            // as other solutions using onSelect or similar functions broke a lot of other logic, such as keyboard navigation
            // UPDATE: the originally proposed invisible <i> element showed up as table data in some cases, for example when filtering content
            // new approach: we now listen to onclick events for the dropdown cells in general, and if they are within the 35px area from the right edge we open the editor
            // we use a pseudo :after element to visually highlight the area, but unfortunalety pseudo elements are not truly within the dom, so we cant use onclick directly
            // Track whether the gesture started in an open dropdown.
            // Native arrow/Done closes on mouseup and removes its DOM before click;
            // the browser can then retarget that click to the surviving cell.
            jqSelf.off('pointerdown.exfDropdownOpener', '.jexcel_dropdown')
                .on('pointerdown.exfDropdownOpener', '.jexcel_dropdown', function() {
                    this._exfDropdownGestureStartedOpen = this.classList.contains('editor');
                });
            jqSelf.off('click', '.jexcel_dropdown').on('click', '.jexcel_dropdown', function(e) {
                var bStartedOpen = this._exfDropdownGestureStartedOpen === true;
                delete this._exfDropdownGestureStartedOpen;
                // Option/input clicks bubble through the cell too. Reopening replaces
                // the live editor with the saved value and loses pending selections.
                // Check the target as well: single-select can close before click fires.
                if ($(e.target).closest('.jdropdown').length) {
                    return;
                }
                if (this.classList.contains('editor')) {
                    if (e.target === this && e.offsetX >= this.offsetWidth - 35) {
                        instance.jexcel.closeEditor(this, true);
                    }
                    return;
                }
                if (bStartedOpen) {
                    return;
                }
                // only open editor if were in the area around the dropdown button (35px from right side)
                if (e.offsetX >= this.offsetWidth - 35) {
                    var iColIdx = $(this).data("x");
                    var iRowIdx = $(this).data("y");

                    if (iColIdx !== undefined && iRowIdx !== undefined) {
                        // lock the current dropdown column width while the editor is open
                        // to avoid temporary collapse when dropdown content is re-rendered.
                        instance.exfWidget.lockDropdownColumnWidth(iColIdx, this);
                        instance.jexcel.openEditor(instance.jexcel.records[iRowIdx][iColIdx], true);
                    }
                }
            });

            // single-click logic for filter row dropdown cells
            jqSelf.off('click', '.jexcel_column_filter').on('click', '.jexcel_column_filter', function(e) {
                // only open editor if were in the area around the dropdown button (35px from right side)
                if (e.offsetX >= this.offsetWidth - 35) {
                    var iColIdx = $(this).data("x");
                    if (iColIdx !== undefined) {
                        instance.jexcel.openFilter(iColIdx);
                    }
                }
            });

            // show hover highlight if were hovering over dropdwn area (35 px from right side), since we do not use a proper html element
            // otherwise on hover would always be called when hovering over entire cell
            jqSelf.off('mousemove', '.jexcel_dropdown').on('mousemove', '.jexcel_dropdown', function(e) {
                if (e.offsetX >= this.offsetWidth - 35) {
                    $(this).addClass('exf-dropdown-hitbox-hover');
                } else {
                    $(this).removeClass('exf-dropdown-hitbox-hover');
                }
            });
            jqSelf.off('mouseleave', '.jexcel_dropdown').on('mouseleave', '.jexcel_dropdown', function() {
                $(this).removeClass('exf-dropdown-hitbox-hover');
            });

            // open context menu for the first visible data cell when clicking the select-all cell (top-left corner)
            // (this is meant to raise more awareness that the context menu exists at all)
            jqSelf.off('click', '.jexcel_selectall').on('click', '.jexcel_selectall', function(e) {
                e.preventDefault();
                e.stopPropagation();
                if (!instance.jexcel.records || !instance.jexcel.records[0]) return;
                var iFirstVisibleCol = instance.jexcel.options.columns.findIndex(function(col) { return col.type !== 'hidden'; });
                if (iFirstVisibleCol === -1) return;
                var iFirstVisibleRow = 0;
                if (instance.jexcel.rows) {
                    for (var i = 0; i < instance.jexcel.rows.length; i++) {
                        if (instance.jexcel.rows[i] && instance.jexcel.rows[i].style.display !== 'none') {
                            iFirstVisibleRow = i;
                            break;
                        }
                    }
                }
                var oFirstCell = instance.jexcel.records[iFirstVisibleRow] && instance.jexcel.records[iFirstVisibleRow][iFirstVisibleCol];
                
                // open conext menu on first visible cell 
                if (oFirstCell) {
                    var oContextMenuEvent = new MouseEvent('contextmenu', {
                        bubbles: true,
                        cancelable: true,
                        clientX: e.clientX,
                        clientY: e.clientY
                    });
                    oFirstCell.dispatchEvent(oContextMenuEvent);
                }
            });

            // wrap/replace the original keydown listener of JExcel, in order to overwrite the tab functionality
            if (!jspreadsheet._exfKeyDownControlWrapped) {
                jspreadsheet._exfKeyDownControlWrapped = true;
                var _origKeyDownControls = jspreadsheet.keyDownControls;

                jspreadsheet.keyDownControls = function(e) {
                    if (e.key === 'Tab' && jspreadsheet.current) {
                        var oInst = jspreadsheet.current;
                        var aSelectedCol = oInst.getSelectedColumns();
                        var aSelectedRow = oInst.getSelectedRows(true);
                        if (aSelectedCol.length > 0 && aSelectedRow.length > 0) {
                            var iLastVisibleColIdx = oInst.options.columns.findLastIndex(function(col) { return col.type !== 'hidden'; });
                            var iFirstVisibleColIdx = oInst.options.columns.findIndex(function(col) { return col.type !== 'hidden'; });

                            // tab at last visible column -> move to first column of next row
                            // shift + tab at first visible column -> move to last column of previous row
                            if (!e.shiftKey && aSelectedCol[0] === iLastVisibleColIdx) {
                                oInst.down();
                                oInst.first();
                                e.preventDefault();
                                return;
                            }
                            else if (e.shiftKey && aSelectedCol[0] === iFirstVisibleColIdx) {
                                oInst.up();
                                oInst.last();
                                e.preventDefault();
                                return;
                            }
                        }
                    }
                    return _origKeyDownControls.call(this, e);
                };

                // replace old event listener (otherwise its still pointing to original function)
                document.removeEventListener('keydown', _origKeyDownControls);
                document.addEventListener('keydown', jspreadsheet.keyDownControls);
            }
        },
        updateTable: function(instance, cell, col, row, value, label, cellName) {
            {$this->buildJsOnUpdateTableRowColors('row', 'cell')} 
        },
        onbeforechange: function(instance, cell, x, y, value) {
            if (instance.jexcel.options.columns[x].editor?._exfDisplay) {
                return value;
            }
            var fnParser = instance.exfWidget.getColumnModel(x).parser;
            var fnFormatter = instance.exfWidget.getColumnModel(x).formatter;
            var mValueParsed, mValidated;

            if (value === undefined) {
                return;
            }

            /*
                Note sah: this whole setup seems to work based on a number of somewhat odd side-effects, im not sure if that behaviour was indended:
                - the formatter/parser functions return empty strings for illegal values.
                - those are then fed into the validator, which return the original value of the cell, if the value is invalid. For empty spreadsheet cells that are being filled, this is 'undefined'
                - this 'undefined' is then returned as the mValidated value here, which is mean to override the value that was entered into the cell (return value of onbeforechange overrides value)
                - however, the library/jexcel doesnt seem to do that properly with undefined (empty string however, DO work, they set the cell to empty), so the illegal value stays
                - the illegal value stays in the spreadsheet and is marked as invalid by the validator (red, with the error message as tooltip) which is the intended user experience (i assume?)

                If we move the validation logic into the onchange event (which would fix some issues with self-referencing cells), and return the formatted/parsed value here, the return value for illegal 
                values would be an empty string, which clears the cell. In that case, the spreadsheet would instantly delete illegal values, not giving the user a chance to correct their entry, which is 
                not a good user experience. So instead we re-validate self-referencing cells in onchange now, as a workaround to not change the UX here.
            */

            mValueParsed = fnParser ? fnParser(value) : value;
            if ((mValueParsed === '' || mValueParsed === null) && mValueParsed !== value) {
                mValidated = instance.exfWidget.validateCell(cell, x, y, value);
            } else {
                mValidated = instance.exfWidget.validateCell(cell, x, y, mValueParsed);
            }
            
            if (mValueParsed === mValidated && fnFormatter) {
                mValidated = fnFormatter(mValueParsed);
            }

            return mValidated;
        },
        oncreateeditor: function(el, cell, x, y, value) {
            let columnType = el.jexcel.options.columns[x].type;

            // when opening a dropdown, the previous content int he cell is removed.
            // this causes layout collapse issues if we are using auto-column width mode, 
            // where the width of the column is determined based on the content 
            // solution: we briefly lock the column width to a a fixed pixel value while the dropdown is openend
            if (x !== undefined && x !== null && columnType === 'autocomplete') {
                el.exfWidget.lockDropdownColumnWidth(x, cell);
            }

            // only request data if column type is autocomplete, everything is fully rendered, lazy loading is true for column
            if (columnType === 'autocomplete' && el.exfWidget.bLoaded && el.exfWidget.getColumnModel(x).lazyLoading && !el.exfWidget.getColumnModel(x).wasLazyLoaded && !el.isLazyLoadingInProgress) {
                
                let colName = el.exfWidget.getColumnName(x);
                if (colName) {
                    // set flag to avoid multiple requets when re-opening editor
                    el.isLazyLoadingInProgress = true;

                    // remove readonly classes (disabled-if) from column before loading data,
                    // then re-conditionize everything after data has loaded
                    var aCells = [];
                    el.jexcel.getColumnData(x).forEach(function(mVal, iRowIdx){
                        aCells.push(el.jexcel.getCellFromCoords(x , (iRowIdx)));
                    });
                    aCells.forEach(function(domCell, iRowIdx){
                        if (! domCell) return;
                        domCell.classList.remove('readonly');
                    });

                    // request data for dropdown, then re-render
                    el.exfWidget.refreshDropdown(x).then(() => {
                        el.jexcel.closeEditor(el.jexcel.records[y][x]);
                        let rows = el.jexcel.getData().length;
                        // re-set values in column to re-render
                        for (let rowIndex = 0; rowIndex < rows; rowIndex++) {
                            let value = el.jexcel.getValueFromCoords(x, rowIndex);
                            if (value){
                                el.jexcel.setValueFromCoords(x, rowIndex, value); 
                            }
                        }
                    }).catch((err) => {
                        console.error('Failed to update dropdown data:', err);
                    }).then(() => {
                        //reopen dropdown to re-render and set loaded flag for column true
                        el.jexcel.openEditor(el.jexcel.records[y][x]);
                        el.exfWidget.getColumnModel(x).wasLazyLoaded = true;
                    })
                    .finally(() => {
                        // set loading flag false and re-conditionize table
                        el.isLazyLoadingInProgress = false;
                        el.exfWidget.refreshConditionalProperties();
                    });
                }
            }  
            
        },
        oncloseeditor: function(el, cell, x, y, value, save) {
            let columnType = el.jexcel.options.columns[x].type;

            // after closing the dropdown we can use the auto width again
            if (x !== undefined && x !== null && columnType === 'autocomplete') {
                el.exfWidget.unlockDropdownColumnWidth(x);
            }
        },
        onchange: function(instance, cell, col, row, value, oldValue) {
            // setTimeout ensures, the minSpareRows are always added before the subsequent logic runs. This is
            // important for value/data getters to work properly as they will ignore spare rows
            {$this->buildJsOnUpdateApplyValuesFromWidgetLinks('instance', 'col', 'row')};

            setTimeout(function(){

                // If we have a self-referencing column, we need to validate it again after the value has been committed to the spreadsheet, 
                // otherwise the validation will lag behind, because the validation uses the valueGetter, which is still the old value in onbeforechange
                // This is only relevant for self-referencing columns, as they depend on the current value of the cell to validate themselves.
                if (instance.exfWidget.bLoaded && instance.exfWidget.getColumnModel(col).isSelfReferencing === true) {
                    instance.exfWidget.validateCell(cell, col, row, value, true);
                }

                // Calculate footer
                {$this->buildJsFixedFootersSpread()}

    
                // if a dropdown column is updated,
                // check if there are related columns that should be updated too
                // also re-add the hitbox for single-click, as they get cleared when selcting a value
                let sColumnType = instance.jexcel.options.columns[col].type;
                if (instance.exfWidget.bLoaded && sColumnType === 'autocomplete') { 
                    // reset the column with to auto/previous mode 
                    instance.exfWidget.unlockDropdownColumnWidth(col);

                    // update the related cols
                    if (instance.exfWidget.getColumnModel(col).dependantCols.length > 0){
                        instance.exfWidget.updateDependantColumns(col, row, value);
                    }
                }

                // refresh the conditional properties of spreadsheet onchange
                // dont conditionize while lazy loading is in progress, otherwise disabled cells do not load data
                if (!instance.isLazyLoadingInProgress && value != oldValue){
                    instance.exfWidget.refreshConditionalProperties();
                }
            }, 0);
        },
        oninsertrow: function(el, rowNumber, numOfRows, rowTDs, insertBefore) {
            el.exfWidget.refreshConditionalColumnVisibility(true);
        },
        onbeforedeleterow: function(el, rowNumber, numOfRows, rowDOMElements, rowData, cellAttributes) {
            // deleting the last row isnt allowed within Jexcel (by default), because otherwise the users have no way
            // of adding new rows again. see https://github.com/jspreadsheet/ce/issues/1244
            // Usually this fails slilently (JS console error), but normal user cant see those
            // as a workaround, we allow it programatically, (allowDeletingAllRows: true), 
            // so we can throw an explicit alert here (and return false to cancel the deletion)
            
            var aAllRows = (el && el.jexcel && typeof el.jexcel.getData === 'function') ? (el.jexcel.getData() || []) : [];
            var bIsDeletingAllMultiselect = (aAllRows.length === numOfRows) && aAllRows.length > 1;
            if ((aAllRows.length === 1 && rowNumber === 0) || bIsDeletingAllMultiselect) {
                window.alert('{$translator->translate('WIDGET.JEXCEL.CANNOT_DELETE_LAST_ROW')}');

                if (bIsDeletingAllMultiselect){
                    // if we have all/multiple rows selected, the default behaviour would be to delete all except hte last row
                    // so we try and recreate that by removing all rows except the last one here 
                   el.jexcel.setData([aAllRows[aAllRows.length - 1] || []]); 
                   el.exfWidget.refreshConditionalColumnVisibility(true);
                }

                return false;
            }
        },
        ondeleterow: function(el, rowNumber, numOfRows, rowDOMElements, rowData, cellAttributes) {
            {$this->buildJsFixedFootersSpread()}
        },
        onselection: function(el, x1, y1, x2, y2, origin) {
            // jexcel v4 seems to have issues with the initial onclick event https://github.com/jspreadsheet/ce/issues/1183, 
            // on the first click this event is called once (correctly) and then multiple more times with values 0,0,0,0; which effectively resets the selection to the first row
            // This causes issues with the context menu and our restore logic onBlur (deleting wrong rows ets)
            // Example: user clicks row 3 once; event for row 3 gets fired, followed by multiple events with 0,0,0,0 in short succession. When the user then uses the context menu (rightclick -> delete)
            // the onblur event gets called (when the context menu is used) and resets the last selection (0,0,0,0). This then deletes row 0 instead of row 3

            let iTimeDiff = new Date().getTime() - $(el).data('_exfSelection')?.timeLastUpdated;

            // so here, we try and fix this by only updating the selection data when the selection appears to be human (timeDiff > 15ms)
            if (Number.isNaN(iTimeDiff) || iTimeDiff > 15){
                $(el).data('_exfSelection', {
                    timeLastUpdated: new Date().getTime(),
                    x1: x1,
                    y1: y1,
                    x2: x2,
                    y2: y2
                });
            }
        },
        onblur: function(el) {
            var oSel = $(el).data('_exfSelection');
            if (oSel.x1 !== null) {
                $(el).jspreadsheet('updateSelectionFromCoords', oSel.x1, oSel.y1, oSel.x2, oSel.y2);
            }

            // unlock column widths, in case dropdown wasnt closed properly
            el.exfWidget.unlockAllDropdownColumnWidths();
        },
        onundo: function(el, historyRecord) {
            el.exfWidget.validateAll();
        },
        onredo: function(el, historyRecord) {
            el.exfWidget.validateAll();
        },
        onevent: function(event) {
            var oWidget = {$this->buildJsJqueryElement()}[0].exfWidget;
            if (oWidget) {
                exfJExcelDisplayRenderers.onEvent(oWidget, event, arguments[4]);
            }
            ({$this->buildJsJqueryElement()}[0].jssPlugins || []).forEach(function(oPlugin) {
                oPlugin.onevent(event);
            });
        },

        /**
        * Before the paste action is performed. Can return parsed or filtered data, can cancel the action when return false.
        *
        * @param el: Object
        * @param data: Array
        * @param x: Number
        * @param y: Number
        * @param style: Array
        * @param processedData: String
        */
        onbeforepaste: function(el, data, x, y, style, processedData) {
            var oDropdownVals = {};
            var oDropdownFiters = {};
            var aPastedData = [];
            var aProcessedData = [];
            var iXStart = parseInt(x);
            var iXEnd = iXStart;
            var oColOpts = {};
            var iMaxPastedCells = 10000; 

            // Issue: in csv, umatched double quotes treat everything after it as a string (until the next quotes), breaking the parsing logic here
            // see https://github.com/jspreadsheet/ce/blob/7668cf06a067476f430b5f10cacda77c989fdd3f/src/utils/helpers.js#L102
            // paste event itself apparently ALSO uses parseCSV -> so they need to be replaced or escaped before 
            // paste function: (see https://github.com/jspreadsheet/ce/blob/7668cf06a067476f430b5f10cacda77c989fdd3f/src/utils/copyPaste.js#L221)

            // people had similar issues with Jexcel before:
            // https://github.com/jspreadsheet/ce/issues/1139
            // https://github.com/jspreadsheet/ce/issues/176 (exactly the same use case/issue)
            // this works as a workaround, but might cause other issues?
            //  data = data.replace(/"{1,3}/g, 'â€³');

            // OLD PARSING
            // el.jspreadsheet.parseCSV(data, "\\n").forEach(function(aRow){
            //     aPastedData.push(aRow[0].split("\\t"));
            // });

            let aPreprocessedData = [];

            // preprocess data to allow singular double quotation marks in cells
            // split input by new line 
            data.split("\\n").forEach(function(line){
                
                // skip empty lines and trim line endings 
                if (line.trim() === '') return; 
                line = line.trimEnd();

                // split input by tab and trim each cell
                let cells = line.split("\\t").map(function(cell) {
                    cell = cell.trim();

                    // if the cell contains an uneven number of quotation marks,
                    // assume it is wanted and escape them by wrapping the cell in double quotes
                    // - csv standard: https://stackoverflow.com/questions/17808511/how-to-properly-escape-a-double-quote-in-csv
                    let quoteCount = (cell.match(/"/g) || []).length;
                    if (quoteCount % 2 === 1) {
                        cell = '"' + cell.replace(/"/g, '""') + '"';
                    }

                    return cell;
                });

                aPastedData.push(cells);
            });

            // if a very large spreadsheet (>10k cells) is pasted, give JS warning and option to cancel paste
            if (aPastedData.length > 0 && aPastedData.length * aPastedData[0].length > iMaxPastedCells){
                let bIsOk = window.confirm('{$this->getWorkbench()->getCoreApp()->getTranslator()->translate('WIDGET.JEXCEL.CONFIRM_PASTE_PROMPT')}');
                if (bIsOk === false){
                    return false;
                }
            }
            
            // if pasted data contains dropdown columns, get the source arrays
            // this way, we can then set the actual value (id) and not just the label on paste
            var iPastedColIdx = 0;
            var iTableColIdx = iXStart;
            while (iPastedColIdx < aPastedData[0].length && iTableColIdx < el.jspreadsheet.options.columns.length) {
                var oColOpts = el.jspreadsheet.options.columns[iTableColIdx];

                // skip hidden columns in the table (otherwise the pasted indices will be messed up)
                if (oColOpts !== undefined && oColOpts.type === 'hidden') {
                    iTableColIdx++;
                    continue;
                }

                // only process autocomplete columns with a source
                if (oColOpts !== undefined && oColOpts.type === 'autocomplete' && Array.isArray(oColOpts.source) && oColOpts.source.length > 0) {
                    
                    // dropdown validation is now handled via isDropdownValueValid, so we dont need to filter here
                    // otherwise we might run into issues with dynamic filters here (?)

                    // save unfiltered dropdown source
                    oDropdownVals[iPastedColIdx] = oColOpts.source;
                }

                iPastedColIdx++;
                iTableColIdx++;
            }

            if (oDropdownVals === {}) {
                return selectedCells;
            }

            // for each value in a dropdown column, set the id not the label value
            // if no fitting id is found, set empty
            aPastedData.forEach(function(aRow) {  
                var aValRows, mVal, oValRow, bKeyFound;
                for (var iCol in oDropdownVals) {
                    bKeyFound = false;
                    aValRows = oDropdownVals[iCol];
                    mVal = aRow[iCol];
                    for (var i = 0; i < aValRows.length; i++) {
                        oValRow = aValRows[i];
                        if (oValRow.name == mVal) {
                            aRow[iCol] = oValRow.id;
                            bKeyFound = true;
                            break;
                        }
                    }
                    if (bKeyFound === false) {
                        aRow[iCol] = '';
                    }
                }
                aProcessedData.push(aRow.join("\t"));
            });

            // If a single value is pasted and it does not represent a valid dropdown value
            // we have to return false, else the original value will still be pasted into the cell
            // even when we did overwrite it with an empty string.
            // Seems like an unfortunate implemantation in the jspreadsheet library.
            if (aProcessedData.length === 1 && aProcessedData[0] === '') {
                return false;
            }
            return aProcessedData.join("\\r\\n");
        },

        /**
        * When a copy is performed in the spreadsheet. 
        * Any string returned will overwrite the user data or return null to progress with the default behavior.
        * NOTE: returning a string does not work though!
        * @param el: Object
        * @param selectedCells: Array
        * @param data: String
        */
        oncopy: function(el, selectedCells, data) {
            var oDropdownVals = {};
            var aSelectedData = [];

            el.jspreadsheet.getSelectedColumns().forEach(function(iX, iCol){
                var oColOpts = el.jspreadsheet.getColumnOptions(iX);
                if (oColOpts.type === 'autocomplete' && Array.isArray(oColOpts.source) && oColOpts.source.length > 0) {
                    oDropdownVals[iCol] = oColOpts.source;
                }
            });

            if (oDropdownVals === {}) {
                return selectedCells;
            }

            selectedCells.forEach(function(sRow, iX) {
                var aRow = sRow.split("\t");
                var aValRows, mVal, oValRow;
                for (var iCol in oDropdownVals) {
                    aValRows = oDropdownVals[iCol];
                    mVal = aRow[iCol];
                    for (var i = 0; i < aValRows.length; i++) {
                        oValRow = aValRows[i];
                        if (oValRow.id == mVal) {
                            aRow[iCol] = oValRow.name;
                            break;
                        }
                    }
                }
                aSelectedData.push(aRow.join("\t"));
            });

            this.data = aSelectedData.join("\\r\\n");

            // Create a hidden textarea to copy the values
            this.textarea.value = this.data;
            this.textarea.select();
            document.execCommand("copy");

            return this.data;
        }
    });

    {$this->buildJsJqueryElement()}[0].exfWidget = {
        _dom: {$this->buildJsJqueryElement()}[0],
        _colNames: {$colNamesJson},
        _cols: {$columnsJson},
        _rowNumberColName: $rowNumberColNameJs,
        _initData: [],
        bDataLoaded: false,
        _rowKeyColNames: {$this->buildJsRowMatchingColumnNamesJson()},
        _dataWithUserInput: null,
        _sentRowKeys: null,
        _handledRowKeys: null,
        _disabled: $disabledJs,
        _autoColumnWidth: {$autoColumnWidth},
        _dropdownColWidthLocks: {},
        _valueGetterRow: null,
        _doNotValidate: {$this->escapeBool($this->getWidget()->getDoNotValidateDynamically())}, 
        getDoNotValidate: function(){
            return this._doNotValidate;
        },
        setDoNotValidate: function(bVal){
            // set to true, to disable at runtime validation until DataGetter() is called
            this._doNotValidate = bVal;
        },
        getJExcel: function(){
            return this._dom.jspreadsheet;
        },
        getDom: function(){
            return this._dom;
        },
        getData: function() {
            return this.convertArrayToData(this.getJExcel().getData(false, true));
        },
        getDataChanged: function() {
            return this.convertArrayToData(this.getJExcel().getData(false, true), true);
        },
        getDataSelected: function() {
            return this.convertArrayToData(this.getJExcel().getData(false, true), false, this.getJExcel().getSelectedRows(true));
        },
        getDataSelected: function() {
            return this.convertArrayToData(this.getJExcel().getData(false), false, this.getJExcel().getSelectedRows(true));
        },
        getChangedRowIndexes: function() {
            // Rows are earmarked cell-wise with the `exf-spreadsheet-change` class in validateCell().
            // Reading that marker back is far cheaper than re-comparing every cell of every row.
            var oChangedRows = {};
            $(this._dom).find('tbody td.exf-spreadsheet-change').each(function(){
                var sY = this.getAttribute('data-y');
                if (sY !== null && sY !== '') {
                    oChangedRows[parseInt(sY, 10)] = true;
                }
            });
            return oChangedRows;
        },
        getDataLastLoaded: function(){
            return this._initData;
        },
        getColumnName: function(iColIdx) {
            return this._colNames[this.getJExcel().getHeader(iColIdx)];
        },
        getColumnIndex: function(colName) {
            let keys = Object.keys(this._colNames);
            for (let i = 0; i < keys.length; i++) {
                if (this._colNames[keys[i]] === colName) {
                    return i;
                }
            }
            return -1;
        },
        setValueGetterRow: function(iRow) {
            this._valueGetterRow = iRow;
        },
        getValueGetterRow: function() {
            return this._valueGetterRow;
        },
        getColumnModel: function(iColIdx) {
            return (this._cols[this.getColumnName(iColIdx)] || {});
        },
        getJExcelColumnConfig: function(iColIdx) {
            return (this.getJExcel().options.columns[iColIdx] || {});
        },
        lockDropdownColumnWidth: function(iColIdx, domCell) {
            // only needed in auto column width mode
            if (this._autoColumnWidth !== true || iColIdx === undefined || iColIdx === null) {
                return;
            }

            iColIdx = parseInt(iColIdx);
            if (Number.isNaN(iColIdx) || this._dropdownColWidthLocks[iColIdx] !== undefined) {
                return;
            }

            // get the current width of the header cell of this colmun
            var jqSelf = $(this.getDom());
            var jqHeaderCell = jqSelf.find('thead > tr:first-child > td[data-x="' + iColIdx + '"]').first();
            var oMeasureCell = jqHeaderCell[0];
            var iColWidth = oMeasureCell ? Math.ceil(oMeasureCell.getBoundingClientRect().width) : 0;

            if (!iColWidth || iColWidth < 1) {
                return;
            }

            // save the old width to restore it later and set the current width as a fixed px width
            var oCellToLock = jqHeaderCell[0];
            if (!oCellToLock || !oCellToLock.style) {
                return;
            }

            var oCellStyle = {
                el: oCellToLock,
                width: oCellToLock.style.width,
                minWidth: oCellToLock.style.minWidth,
                maxWidth: oCellToLock.style.maxWidth
            };

            oCellToLock.style.width = iColWidth + 'px';
            oCellToLock.style.minWidth = iColWidth + 'px';
            oCellToLock.style.maxWidth = iColWidth + 'px';

            this._dropdownColWidthLocks[iColIdx] = oCellStyle;
        },
        unlockDropdownColumnWidth: function(iColIdx) {
            // only needed in auto column width mode
            if (this._autoColumnWidth !== true || iColIdx === undefined || iColIdx === null) {
                return;
            }

            // get stored col width for this column
            iColIdx = parseInt(iColIdx);
            if (Number.isNaN(iColIdx)) {
                return;
            }
            var oCellStyle = this._dropdownColWidthLocks[iColIdx];
            if (!oCellStyle || !oCellStyle.el || !oCellStyle.el.style) {
                return;
            }

            // Restore the original sizing to the column header cell
            oCellStyle.el.style.width = oCellStyle.width;
            oCellStyle.el.style.minWidth = oCellStyle.minWidth;
            oCellStyle.el.style.maxWidth = oCellStyle.maxWidth;

            delete this._dropdownColWidthLocks[iColIdx];
        },
        unlockAllDropdownColumnWidths: function() {
            if (this._autoColumnWidth !== true) {
                return;
            }

            var oWidget = this;
            Object.keys(this._dropdownColWidthLocks).forEach(function(iColIdx) {
                oWidget.unlockDropdownColumnWidth(iColIdx);
            });
        },
        getInitValue: function(iCol, iRow) {
            var oCol = this.getColumnModel(iCol);
            if (oCol.subsheet) {
                var oBinding = oCol.subsheet;
                var mUid = this.getJExcel().getValueFromCoords(this.getColumnIndex(oBinding.parentUid), iRow);
                var oOriginal = (this.getDataLastLoaded() || []).find(function(oRow) {
                    return mUid !== undefined && mUid !== null && mUid !== ''
                        && String(oRow[oBinding.parentUid]) === String(mUid);
                });
                return this.getSubsheetCellValue(oOriginal || {}, oBinding);
            }
            return (this.getDataLastLoaded()[iRow] || {})[this.getColumnName(iCol)];
        },
        restoreInitValue: function(iCol, iRow) {

            var oJExcel = this.getJExcel();
            var mInitVal = this.getInitValue(iCol, iRow);

            // if a dropdown cell with a filter is being restored, check if the intital value is still valid in the current context
            // otherwise set empty
            if (!this.getColumnModel(iCol).subsheet && oJExcel.getColumnOptions(iCol).type == 'autocomplete'
                && typeof(oJExcel.getColumnOptions(iCol).filter) == 'function'
                && !this.isDropdownValueValid(iCol, iRow, mInitVal))
            {
                 mInitVal = '';
            }

            if (mInitVal === undefined) {
                mInitVal = '';
            }

            this.getJExcel().setValueFromCoords(iCol, iRow, mInitVal, true);            
        },
        hasChanged: function(iCol, iRow, mValue){
            var mInitVal = this.getInitValue(iCol, iRow);
            var oCol = this.getColumnModel(iCol);
            
            mValue = mValue === undefined ? this.getJExcel().getValueFromCoords(iCol, iRow) : mValue;
            mValue = oCol.parser ? oCol.parser(mValue) : mValue;
            if (mValue === undefined || mValue === null) {
                mValue = '';
            }
            if (mInitVal === undefined || mInitVal === null) {
                mInitVal = '';
            } else {
                // Make sure to parse the initial value too! For example, a decimal would be `100.00`
                // as raw (initial) data and `100` once edited in the spreadsheet.
                mInitVal = oCol.parser ? oCol.parser(mInitVal) : mInitVal;
            }

            // Checkboxes cannot distinguish `false` and `null` or empty. Catch that here 
            if (this.getJExcelColumnConfig(iCol).type === 'checkbox') {
                if (mValue === false && (mInitVal === null || mInitVal === '' || mInitVal === undefined) && mInitVal !== true && mInitVal !== 1) {
                    return false;
                }
            }

            return mInitVal.toString() != mValue.toString();
        },
        hasChanges: function() {
            var aData = this.getJExcel().getData() || [];
            var bChanged = false;
            var oWidget = this;
            var oRow;
            for (var iRowIdx = 0; iRowIdx < aData.length - {$this->getMinSpareRows()}; iRowIdx++) {
                oRow = aData[iRowIdx];
                for (var iColIdx = 0; iColIdx < oRow.length; iColIdx++) {
                    bChanged = oWidget.hasChanged(iColIdx, iRowIdx, oRow[iColIdx]);
                    if (bChanged) {
                        break;
                    }
                }
                if (bChanged) {
                    break;
                }
            }
            return bChanged;
        },
        // Returns a string key for a row object (column name => value) or null if a key value is missing
        getRowKey: function(oRow) {
            var aVals = [];
            var mVal;
            if (this._rowKeyColNames.length === 0) {
                return null;
            }
            for (var i = 0; i < this._rowKeyColNames.length; i++) {
                mVal = oRow[this._rowKeyColNames[i]];
                if (mVal === undefined || mVal === null || mVal === '') {
                    return null;
                }
                aVals.push(String(mVal));
            }
            return JSON.stringify(aVals);
        },
        // Keeps the unsaved user input in the widget: only the rows the user changed and in each of them only the
        // changed cells as raw cell values - identified by the row key. Rows an action handled (see markSentRowsHandled())
        // are left out. The data setter merges the remembered input into the data returned by the server.
        // Always drops previously remembered input first: if an earlier request failed, its data would be stale.
        rememberUserInput: function() {
            var oWidget = this;
            this._dataWithUserInput = null;
            if (! this.hasChanges()) {
                return;
            }
            var aData = this.getJExcel().getData() || [];
            var oDataWithUserInput = {rows: {}, unidentified: 0};
            for (var iRow = 0; iRow < aData.length - {$this->getMinSpareRows()}; iRow++) {
                var oChanges = {};
                var bChanged = false;
                var oRow = {};
                aData[iRow].forEach(function(mVal, iCol) {
                    var sColName = oWidget.getColumnName(iCol);
                    var oCol = oWidget.getColumnModel(iCol);
                    if (! sColName || oCol.subsheet) {
                        return;
                    }
                    oRow[sColName] = oCol.parser ? oCol.parser(mVal) : mVal;
                    if (oWidget.hasChanged(iCol, iRow, mVal)) {
                        oChanges[sColName] = mVal;
                        bChanged = true;
                    }
                });
                if (! bChanged) {
                    continue;
                }
                var sKey = this.getRowKey(oRow);
                if (sKey === null) {
                    oDataWithUserInput.unidentified++;
                } else if (this._handledRowKeys === null || this._handledRowKeys[sKey] !== true) {
                    oDataWithUserInput.rows[sKey] = {changes: oChanges};
                }
            }
            this._dataWithUserInput = oDataWithUserInput;
        },
        // Remembers the row keys of the rows an action gets as input if it gets only some of them (input_rows: selected).
        // Every call replaces the previous ones - an action getting all or the changed rows leaves nothing to remember.
        // Without row matching columns there are no row keys, so everything counts as processed (see markSentRowsHandled()).
        rememberSentRows: function(aRows, bPartial) {
            var oWidget = this;
            this._handledRowKeys = null;
            if (bPartial !== true || this._rowKeyColNames.length === 0) {
                this._sentRowKeys = null;
                return;
            }
            this._sentRowKeys = {};
            aRows.forEach(function(oRow) {
                var sKey = oWidget.getRowKey(oRow);
                if (sKey !== null) {
                    oWidget._sentRowKeys[sKey] = true;
                }
            });
        },
        // Marks the remembered rows as handled by the action: their changes are not kept when the data is refreshed
        // (see rememberUserInput()) - the refreshed data replaces them. The changes of all other rows stay.
        // Returns FALSE if no rows were remembered - the caller must then reset all changes.
        markSentRowsHandled: function() {
            this._handledRowKeys = this._sentRowKeys;
            this._sentRowKeys = null;
            return this._handledRowKeys !== null;
        },
        // Merges the remembered user input into the rows returned by the server. The server data stays the 
        // initial data and wins for rows and cells, that were not changed by the user. Changed cells always take the
        // value of the user - even if the server value changed meanwhile. Rows, that are only in the user input
        // (e.g. their parent was removed), are dropped on purpose: the refreshed data decides, which rows exist.
        // Returns the cells to set as [iRow, sColName, mValue] and the number of changed rows, that are not 
        // in the server data anymore. See Docs/Roadmap/Lazy_refresh_with_user_data/index.md
        mergeUserInput: function(aRows, oDataWithUserInput) {
            var oWidget = this;
            var aChangedCells = [];
            var oFound = {};
            aRows.forEach(function(oRow, iRow) {
                var sKey = oWidget.getRowKey(oRow);
                var oUserRow = sKey === null ? undefined : oDataWithUserInput.rows[sKey];
                if (oUserRow === undefined) {
                    return;
                }
                oFound[sKey] = true;
                for (var sColName in oUserRow.changes) {
                    aChangedCells.push([iRow, sColName, oUserRow.changes[sColName]]);
                }
            });
            return {
                changedCells: aChangedCells,
                lost: Object.keys(oDataWithUserInput.rows).filter(function(sKey){
                    return oFound[sKey] !== true;
                }).length
            };
        },
        validateValue: function(iCol, iRow, mValue) {
            if (this.getDoNotValidate() === true) {
                return true;
            }

            var oColModel = this.getColumnModel(iCol);
            var fnValidator = oColModel.validator;

            if (fnValidator === null || fnValidator === undefined || oColModel.hidden === true) {
                return true;
            }
            // Provide row context so self-referencing conditional validation
            // (e.g. invalid_if in table cells) can resolve values from the same row.
            this.setValueGetterRow(iRow);
            var mResult = fnValidator(mValue);
            this.setValueGetterRow(null);
            
            return mResult;
        },
        validateCell: function (cell, iCol, iRow, mValue, bParseValue, iTotalRows) {
            var mValidationResult;
            var oCol = this.getColumnModel(iCol);
            var bRequired = oCol.checkRequired(iRow);
            var bDisabled = $(cell).children('input').prop('disabled');
            var bEmpty = false;
            var mValueRaw = mValue;
            if (mValue === '\u0000') {
                mValue = '';
            }

            // if were in a spare row, we dont need to validate
            // Only the row count is needed here; callers doing a full pass (validateAll) pass it
            // in to avoid rebuilding the whole data array via getData() for every single cell.
            var iRowCount = (iTotalRows === undefined || iTotalRows === null) ? (this.getJExcel().getData() || []).length : iTotalRows;
            var iSpareRows = {$this->getMinSpareRows()}; 

            // spare rows do not need to be validated, however if a new value is entered into that otherwise empty (spare) row, we still need to validate it. 
            // the issue here is that jexcel adds a new spare rows AFTER this validation has run, so we would otherwise skip the validation for the new value.
            var bIsSpareRow = (iRow >= iRowCount - iSpareRows);
            var bValueEmpty = (mValue === '' || mValue === null || mValue === undefined);
            if (this.getDoNotValidate() === true || (bIsSpareRow && bValueEmpty)) {
                return mValue;
            }

            bParseValue = bParseValue === undefined ? false : true;
            if (bParseValue === true) {
                mValue = oCol.parser ? oCol.parser(mValue) : mValue;
            }
            bEmpty = (mValue === '' || mValue === null || mValue === undefined);

            // If parsing collapses invalid text to empty/null, validate the raw value,
            // similar to handling in onbeforechange 
            if ((mValue === '' || mValue === null) && mValue !== mValueRaw) {
                mValidationResult = this.validateValue(iCol, iRow, mValueRaw);
            } else {
                mValidationResult = this.validateValue(iCol, iRow, mValue);
            }
            if (mValidationResult === true && bRequired === true && bDisabled !== true && bEmpty) {
                mValidationResult = {$this->escapeString($this->getWorkbench()->getCoreApp()->getTranslator()->translate('WIDGET.INPUT.VALIDATION_REQUIRED'))};
            }
            
            if (this.hasChanged(iCol, iRow, mValue)) {
                $(cell).addClass('exf-spreadsheet-change');
            } else {
                $(cell).removeClass('exf-spreadsheet-change');
                mValue = this.getInitValue(iCol, iRow);
            }

            // only remove invalid class if it is not explicitly set for required-if (in conditionize())
            if (mValidationResult === true) {
                $(cell).removeClass('exf-spreadsheet-invalid');
                cell.title = '';
            } else {
                $(cell).addClass('exf-spreadsheet-invalid');
                cell.title = (mValidationResult || '');
            }

            return mValue;
        },
        /**
         * Validates all rows or only the given row indexes (e.g. only those an action will receive)
         */
        validateAll: function(aOnlyRowIdxs) {
            if (this.getDoNotValidate() === true) {
                return;
            }

            var aData = this.getJExcel().getData() || [];
            var iDataCnt = aData.length;
            var iSpareRows = {$this->getMinSpareRows()};
            var oWidget = this;
            
            aData.forEach(function(aRow, iRowIdx) {
                var bRowEmpty = true;
                var aCells = [];
                // Spare rows cannot be invalid
                if (iRowIdx >= iDataCnt - iSpareRows) {
                    return;
                }
                if (Array.isArray(aOnlyRowIdxs) && aOnlyRowIdxs.indexOf(iRowIdx) === -1) {
                    return;
                }
                
                aRow.forEach(function(mValue, iColIdx) {
                    var mValidated;                    
                    var oCell = oWidget.getJExcel().getCell(jspreadsheet.getColumnName(iColIdx) + (iRowIdx + 1));
                    aCells.push(oCell);
                    mValidated = oWidget.validateCell(oCell, iColIdx, iRowIdx, mValue, true, iDataCnt);
                    if (mValidated !== '' && mValidated !== null && mValidated !== undefined) {
                        bRowEmpty = false;
                    }                   
                });
                if (bRowEmpty === true) {
                    aCells.forEach(function(oCell) {
                        $(oCell).removeClass('exf-spreadsheet-invalid');
                    });
                }
            });
        },
        getSelectedRowIndexes: function() {
            return this.getJExcel().getSelectedRows(true) || [];
        },
        /**
         * Returns TRUE if there are invalid cells in all rows or only in the given row indexes
         */
        hasInvalidCells: function(aOnlyRowIdxs) {
            if (! Array.isArray(aOnlyRowIdxs)) {
                return $(this._dom).find('.exf-spreadsheet-invalid').length > 0;
            }
            var bInvalid = false;
            $(this._dom).find('tbody td.exf-spreadsheet-invalid').each(function(){
                var sY = this.getAttribute('data-y');
                if (sY !== null && aOnlyRowIdxs.indexOf(parseInt(sY, 10)) !== -1) {
                    bInvalid = true;
                    return false;
                }
            });
            return bInvalid;
        },
        refreshConditionalColumnVisibility: function(bForce) {
            for (var i in this._cols) {
                if (bForce === true) {
                    this._cols[i].hiddenByCondition = null;
                }
                this._cols[i].conditionizeVisibility(this);
            }
        },
        refreshConditionalProperties: function() {
            var oWidget = this;
            var oJExcel = oWidget.getJExcel();

            this.refreshConditionalColumnVisibility();

            if (this.getDoNotValidate() === true) {
                return;
            }

            let numRows = oJExcel.getData().length;

            // do not refresh if nothing is there 
            if (numRows === 0) {
                return;
            }

            for (var i in this._cols) {
                this._cols[i].conditionize(this);
            }

            // if a dropdown source has filters, check if the set value is in the filtered source (jexcel by default just consideres the unfiltered source array)
            // if not, set to empty
            for (i = 0; i < oJExcel.options.columns.length; i++) {
                if (!this.getColumnModel(i).subsheet && oJExcel.getColumnOptions(i).type == 'autocomplete' && typeof(oJExcel.getColumnOptions(i).filter) == 'function' ) {
                    for (let rowIndex = 0; rowIndex < numRows; rowIndex++) {
                        
                        // Clear the cell if value is not in filtered source array
                        if (!this.isDropdownValueValid(i, rowIndex)){
                            oJExcel.setValueFromCoords(i, rowIndex, '', true);
                        }
                    }
                }
            }
        },
        isDropdownValueValid: function(iCol, iRow, mValue = null) {
            if (this.getDoNotValidate() === true) {
                return true;
            }

            var oWidget = this;
            var oJExcel = oWidget.getJExcel();

            // if data is not loaded yet, or column is not filtered, dont validate. otherwise all dropdowns would be emptied  
            if (!{$this->buildJsJqueryElement()}[0].exfWidget.bLoaded || oJExcel.getColumnOptions(iCol).source.length === 0 || typeof(oJExcel.getColumnOptions(iCol).filter) != 'function'){
                return true;
            }

            let aFilteredSrc = oJExcel.getColumnOptions(iCol).filter(null, null, iCol, iRow, oJExcel.getColumnOptions(iCol).source);
            let mCellValue = (mValue !== null) ? mValue : oJExcel.getValueFromCoords(iCol, iRow);

            
            // empty values are always valid
            if (mCellValue === null || mCellValue === undefined || mCellValue === '') {
                return true;
            }

            // value is invalid if it does not match any id or name in the filtered source 
            // (check name, in case inital value is passed as parameter (label))
            // values that were loaded but are not selectable (see _exfKeep) stay valid
            if (oJExcel.getColumnOptions(iCol).source.some(entry => entry._exfKeep && entry.id == mCellValue)) {
                return true;
            }
            if (!aFilteredSrc.some(entry => entry.id == mCellValue || entry.name == mCellValue)) {
                return false;
            }

            return true;
        },
        getSubsheet: function(oRow, oBinding) {
            // Accept both the sanitized data-column name and the relation alias in row payloads.
            var oSheet = Object.prototype.hasOwnProperty.call(oRow, oBinding.column)
                ? oRow[oBinding.column] : oRow[oBinding.relation];
            if (typeof oSheet === 'string' && oSheet !== '') {
                oSheet = JSON.parse(oSheet);
            }
            if (oSheet && !Array.isArray(oSheet.rows)) {
                throw new Error('Invalid subsheet for ' + oBinding.relation);
            }
            return oSheet || null;
        },
        getSubsheetSelectedValues: function(mValue, oBinding) {
            var aValues = mValue === undefined || mValue === null || mValue === '' ? []
                : (Array.isArray(mValue) ? mValue : String(mValue).split(oBinding.delimiter));
            // Ignore empty dropdown entries, but retain zero-valued relation keys.
            return aValues.filter(function(mSelected) {
                return mSelected !== undefined && mSelected !== null && String(mSelected).trim() !== '';
            });
        },
        initSubsheetEditors: function() {
            var oWidget = this;
            var oJExcel = this.getJExcel();
            if (oJExcel._exfSubsheetEditorsInitialized) return;
            oJExcel._exfSubsheetEditorsInitialized = true;
            var fnGetLabel = oJExcel.getDropDownValue;
            oJExcel.getDropDownValue = function(iCol, mValue) {
                var oBinding = oWidget.getColumnModel(iCol).subsheet;
                if (!oBinding) return fnGetLabel.apply(this, arguments);
                return oWidget.getSubsheetSelectedValues(mValue, oBinding).map(function(mKey) {
                    return fnGetLabel.call(oJExcel, iCol, [mKey]);
                }).join(oBinding.delimiter);
            };
            var fnOpenEditor = oJExcel.openEditor;
            oJExcel.openEditor = function(domCell) {
                var iCol = parseInt(domCell.getAttribute('data-x'));
                var iRow = parseInt(domCell.getAttribute('data-y'));
                var oBinding = oWidget.getColumnModel(iCol).subsheet;
                if (!oBinding) return fnOpenEditor.apply(this, arguments);
                // Native Jspreadsheet/jsuites use semicolons. Pass keys as an array
                // when opening, and join its selected-key array when committing.
                var mOriginal = oJExcel.options.data[iRow][iCol];
                var mResult;
                oJExcel.options.data[iRow][iCol] = oWidget.getSubsheetSelectedValues(mOriginal, oBinding);
                try {
                    mResult = fnOpenEditor.apply(this, arguments);
                } finally {
                    // Only the native editor needs an array; keep the stored cell value scalar.
                    oJExcel.options.data[iRow][iCol] = mOriginal;
                }
                var oDropdown = domCell.children[0] && domCell.children[0].dropdown;
                if (oDropdown) {
                    var fnGetText = oDropdown.getText;
                    oDropdown.getText = function(bAsArray) {
                        var aLabels = fnGetText.call(this, true);
                        return bAsArray ? aLabels : aLabels.join(oBinding.delimiter);
                    };
                    var fnClose = oDropdown.close;
                    oDropdown.close = function() {
                        fnClose.apply(this, arguments);
                        return oWidget.getSubsheetSelectedValues(this.getValue(true), oBinding).join(oBinding.delimiter);
                    };
                }
                return mResult;
            };
        },
        getSubsheetCellValue: function(oRow, oBinding) {
            var oSheet = this.getSubsheet(oRow, oBinding);
            var aValues = (oSheet ? oSheet.rows : []).map(function(oChild) {
                return oChild[oBinding.attribute];
            }).filter(function(mValue) {
                return mValue !== undefined && mValue !== null && mValue !== '';
            });
            if (!oBinding.multiple && aValues.length > 1) {
                throw new Error('Multiple child records require multi_select for ' + oBinding.relation);
            }
            if (aValues.some(function(mValue) { return String(mValue).indexOf(oBinding.delimiter) !== -1; })) {
                throw new Error('Subsheet selector values must not contain their attribute list delimiter.');
            }
            return aValues.join(oBinding.delimiter);
        },
        buildSubsheet: function(mValue, oBinding, oParent) {
            var mUid = oParent[oBinding.parentUid];
            // Visual row indexes change when sorting or inserting rows; parent UIDs do not.
            var oOriginal = (this.getDataLastLoaded() || []).find(function(oRow) {
                return mUid !== undefined && mUid !== null && mUid !== ''
                    && String(oRow[oBinding.parentUid]) === String(mUid);
            });
            var oSheet = oOriginal ? this.getSubsheet(oOriginal, oBinding) : null;
            if (mUid !== undefined && mUid !== null && mUid !== '' && !oSheet) {
                throw new Error('Cannot replace an unloaded subsheet: ' + oBinding.relation);
            }
            var aSelected = this.getSubsheetSelectedValues(mValue, oBinding);
            if (!oBinding.multiple && aSelected.length > 1) {
                throw new Error('Multiple child records require multi_select for ' + oBinding.relation);
            }
            var aChildren = oSheet ? oSheet.rows : [];
            var aRows = [];
            Array.from(new Set(aSelected.map(String))).forEach(function(sValue) {
                // Keep every matching child, including its UID and system values.
                var aMatches = aChildren.filter(function(oChild) {
                    return String(oChild[oBinding.attribute]) === sValue;
                });
                if (aMatches.length) {
                    aMatches.forEach(function(oChild) { aRows.push(Object.assign({}, oChild)); });
                } else {
                    var oChild = {};
                    oChild[oBinding.attribute] = sValue;
                    aRows.push(oChild);
                }
            });
            // Never carry read filters/pagination into the authoritative replacement.
            return {object_alias: oBinding.object, rows: aRows};
        },
        convertArrayToData: function(aDataArray, bChangedOnly, aOnlyRowIdxs) {
            var aData = [];
            var iDataCnt = aDataArray.length;
            var jExcel = $(this._dom);
            var oColNames = this._colNames;
            var oWidget = this;
            var bAllowEmptyRows = {$allowEmptyRows};
            // Only visit rows the user actually changed, using the visual earmark instead of
            // comparing every cell of every row (see getChangedRowIndexes()).
            var oChangedRows = bChangedOnly === true ? this.getChangedRowIndexes() : null;
            aDataArray.forEach(function(aRow, i){
                var oRow = {};
                var bEmptyRow = true;

                if (i >= (iDataCnt - {$this->getMinSpareRows()})) {
                    return;
                }

                if (bChangedOnly === true && oChangedRows[i] !== true) {
                    return;
                }

                // Filter by original spreadsheet row indexes here - skipped empty rows would shift
                // the indexes of the resulting data rows.
                if (Array.isArray(aOnlyRowIdxs) && aOnlyRowIdxs.indexOf(i) === -1) {
                    return;
                }

                aRow.forEach(function(val, iColIdx){
                    var oCol = oWidget.getColumnModel(iColIdx);
                    var sColName = oWidget.getColumnName(iColIdx);
                    if (sColName) {
                        val = oCol.parser ? oCol.parser(val) : val;
                        if (val !== undefined && val !== '' && val !== null && oCol.hidden === false) {
                            bEmptyRow = false;
                        }
                        oRow[sColName] = val;
                    }
                });

                if (bEmptyRow === false || bAllowEmptyRows === true) {
                    aRow.forEach(function(val, iColIdx) {
                        var oCol = oWidget.getColumnModel(iColIdx);
                        if (oCol.subsheet) {
                            oRow[oCol.subsheet.relation] = oWidget.buildSubsheet(val, oCol.subsheet, oRow);
                            delete oRow[oCol.dataColumnName];
                        }
                    });
                    if (oWidget._rowNumberColName !== null) {
                        oRow[oWidget._rowNumberColName] = (i+1);
                    }
                    aData.push(oRow);
                }
            });

            return aData;
        },
        convertDataToArray: function(aDataRows) {
            var aData = [];
            var domEl = this._dom;
            var oWidget = this;
            var oColNames = this._colNames;
            var aColHeaders = domEl.jspreadsheet.getHeaders().split(',');
            var oColIdxCache = {};
            aDataRows.forEach(function(oRow, i){
                oRow = Object.assign({}, oRow);
                Object.keys(oWidget._cols).forEach(function(sName) {
                    var oCol = oWidget._cols[sName];
                    if (oCol.subsheet) {
                        oRow[oCol.dataColumnName] = oWidget.getSubsheetCellValue(oRow, oCol.subsheet);
                    }
                });
                var oRowIndexed = {};
                var aRow = [];
                var sHeaderName, iColIdx, iLastIdx;
                for (var sColName in oRow) {
                    if (oColIdxCache[sColName] !== undefined) {
                        oColIdxCache[sColName].forEach(function(iColIdx) {
                            oRowIndexed[iColIdx] = oRow[sColName];
                        });
                    }
        
                    Object.keys(oColNames)
                    .filter(key => oColNames[key] === sColName)
                    .forEach(function(sHeaderName) {
                        var fnFormatter;
                        if (! sHeaderName) return;
                        iColIdx = aColHeaders.indexOf(sHeaderName);
                        if (iColIdx >= 0) {
                            fnFormatter = oWidget.getColumnModel(iColIdx).formatter;
                            oRowIndexed[iColIdx] = fnFormatter ? fnFormatter(oRow[sColName]) : oRow[sColName];
                            oColIdxCache[sColName] = [...(oColIdxCache[sColName] || []), ...[iColIdx]];
                        }
                    });
                }
                
                iLastIdx = -1;
                Object.keys(oRowIndexed).sort(function(a, b){return a-b}).forEach(function(iIdx) {
                    while (iIdx > iLastIdx + 1) {
                        aRow.push(null);
                        iLastIdx++;
                    }
                    aRow.push(oRowIndexed[iIdx]);
                    iLastIdx++;
                });
                
                aData.push(aRow);
            });

            return aData;
        },
        setDisabled: function(bDisable) {
            var oWidget = this;
            var oJExcel = oWidget.getJExcel();
            var iColNo = 1;
            oWidget._disabled = bDisable;
            oJExcel.options.columns.forEach(function(oColCfg, iColIdx){
                var fnDisabler;
                var aCells = [];
                if (oColCfg.type === 'hidden') {
                    return;
                }
                iColNo++;
                if (oColCfg.readOnly === true) {
                    return;
                }
                switch (true) {
                    case oColCfg.type === 'checkbox':
                        fnDisabler = function(domCell){
                            $(domCell).children('input').prop('disabled', bDisable);
                        };
                        break;
                }
                oJExcel.getColumnData(iColNo).forEach(function(mVal, iRowIdx){
                    aCells.push(oJExcel.getCell(jspreadsheet.getColumnName(iColNo) + (iRowIdx + 1)));
                });
                aCells.forEach(function(domCell, iRowIdx){
                    // Do nothing if no cell was (yet) rendered
                    if (! domCell) return;
                    if (bDisable) {
                        if (oWidget.hasChanged(iColIdx, iRowIdx)) {
                            oWidget.restoreInitValue(iColIdx, iRowIdx); 
                        }
                        domCell.classList.add('readonly');
                    } else {
                        domCell.classList.remove('readonly');
                    }
                    if (fnDisabler !== undefined) {
                        fnDisabler(domCell);
                    }
                });
            });
        },
        isDisabled: function(){
            return this._disabled;
        },
        refreshDropdown(iColIdx) {
            return new Promise((resolve, reject) => { 
                // load config and additional data for dropdown
                var oJExcel = this.getJExcel(); 
                var requestConfig = this.getColumnModel(iColIdx).requestConfig;
                var isRelation = this.getColumnModel(iColIdx).isRelation;
                var dropdownLabel = this.getColumnModel(iColIdx).dropdownLabelField;
                var dropdownId = this.getColumnModel(iColIdx).dropdownIdField;
                
                // TODO: if dropdowns have filters applied to them, lazy loading the data might disable them 
                // -> if filters are applied on a column name that doesnt exist in dropdown src (after lazy loading)
                $.ajax({
                    type: 'GET',
                    url: '{$this->getAjaxUrl()}',
                    headers: requestConfig.headers,
                    data: { 
                        action: requestConfig.action_alias,
                        resource: requestConfig.page_id,
                        element: requestConfig.element_id,
                        object: requestConfig.object_id
                    },
                    success: function(data, textStatus, jqXHR) {
                        if (typeof data === 'object') {
                            response = data;
                        } else {
                            var response = {};
                            try {
                                response = $.parseJSON(data);
                            } catch (e) {
                                response.error = data;
                            }
                        }
                        if (response.success){
                            newData = response.rows;
                            // if it is relation, use requested data and set id and label names
                            if (isRelation && dropdownLabel && dropdownId) {
                                newData = newData.map(row => {
                                    const transformedRow = {};
                                    if (row[dropdownId]) {
                                        transformedRow['id'] = row[dropdownId];
                                    }
                                    if (row[dropdownLabel]) {
                                        transformedRow['name'] = row[dropdownLabel];
                                    }
                                    // append all keys marked with underscore
                                    Object.keys(row).forEach(key => {
                                        transformedRow['_'+key] = row[key];
                                    });
                                    return transformedRow;
                                });
                                //overwrite dropdown source array and resolve promise
                                if (newData != null){
                                    oJExcel.options.columns[iColIdx].source = newData;
                                }
                                resolve();
                            }
                        } else {
                            {$this->buildJsShowError('jqXHR.responseText', "(jqXHR.statusCode+' '+jqXHR.statusText)")}
                            reject("Lazy loading request failed");
                        }
                    },
                    error: function(jqXHR, textStatus, errorThrown){
                        {$this->buildJsShowError('jqXHR.responseText', "(jqXHR.statusCode+' '+jqXHR.statusText)")}
                        reject("Lazy loading request failed");
                    }
                })
            });
        },
        updateDependantColumns: function(iColIdx, iRowIdx, mValue) {
            let oJExcel = this.getJExcel();
            
            // loop through each dependency/relation
            for (let depColName of this.getColumnModel(iColIdx).dependantCols) {

                // check if current dropdown source contains the relevant key for the relation
                let sColRelationKey = depColName.replace(new RegExp('^' + this.getColumnModel(iColIdx).dataColumnName+'_'), '');
                if (oJExcel.getColumnOptions(iColIdx).source.length > 0 && sColRelationKey in oJExcel.getColumnOptions(iColIdx).source[0]) {

                    // if it does contain the key, then check if spreadsheet contains the relevant column 
                    // and update the value in the current row
                    let iDepColIdx = this.getColumnIndex(depColName);
                    if (iDepColIdx !== -1) {

                        // if new value is empty, clear the related field too
                        if (mValue === ''){
                            oJExcel.setValueFromCoords(iDepColIdx, iRowIdx, mValue, true); 
                        }

                        // find dropdown source of new selected value
                        let oDropdownSrc = oJExcel.getColumnOptions(iColIdx).source.find(item => item.id == mValue);
                        if (oDropdownSrc) {
                            oJExcel.setValueFromCoords(iDepColIdx, iRowIdx, oDropdownSrc[sColRelationKey], true); 
                        } 
                    } 
                }
                else {
                    console.warn('Relation key ' + sColRelationKey + ' not found in dropdown source');
                }
            }
        },
        showAddRowsDialogue: function() {
            let oJExcel = this.getJExcel();

            // prompt for number of rows to add
            let sInputNumber = window.prompt('{$this->getWidget()->getWorkbench()->getCoreApp()->getTranslator()->translate('WIDGET.JEXCEL.ADD_ROWS_BUTTON_PROMPT')}', "1"); 
            let iParsedNumber = Number(sInputNumber);

            if (iParsedNumber !== NaN && iParsedNumber > 0) {
                
                // if nothing is selected, add rows at the end
                // otherwise at end of selection
                let iLastRow = oJExcel.getData().length;
                let aSelectedRows = oJExcel.getSelectedRows(true);
                if (aSelectedRows.length > 0) {
                    iLastRow = aSelectedRows[aSelectedRows.length -1];
                }

                // insert rows
                oJExcel.insertRow(iParsedNumber, iLastRow, false);
            } 
        }

    };

    {$this->buildJsJqueryElement()}[0].exfWidget.initSubsheetEditors();
    exfJExcelDisplayRenderers.install({$this->buildJsJqueryElement()}[0].exfWidget);
    {$this->buildJsJqueryElement()}[0].exfWidget.refreshConditionalColumnVisibility();
    
    {$this->buildJsInitPlugins()}
    {$this->buildJsFixContextMenuPosition()}

    {$this->buildJsOnInitScript()}
    
    // set loaded flag to allow onclick lazy loading for dropdowns
    {$this->buildJsJqueryElement()}[0].exfWidget.bLoaded = true;

    // A failed request means, the action did not process the rows remembered by rememberSentRows(). Forget them,
    // so a later action effect does not treat them as handled. Without remembered rows, all changes are reset
    // as for any other action - a safe fallback.
    $(document).off('ajaxError.exfSentRows{$ajaxErrorNamespace}').on('ajaxError.exfSentRows{$ajaxErrorNamespace}', function() {
        var oEl = {$this->buildJsJqueryElement()}[0];
        if (oEl && oEl.exfWidget) {
            oEl.exfWidget._sentRowKeys = null;
        }
    });

JS;
    }
    
    /**
     * Validates the child-collection selectors supported by this renderer.
     *
     * @return void
     * @throws WidgetConfigurationError
     */
    protected function validateSubsheetColumns() : void
    {
        $widget = $this->getWidget();
        $relations = [];
        foreach ($widget->getColumns() as $column) {
            if (! $column->isSubsheetColumn()) {
                continue;
            }
            $relation = $column->getSubsheetRelationAlias();
            $path = $column->getObjectRelationPathToParent();
            // The selector currently replaces children through one direct parent relation.
            if (count($path->getRelations()) !== 1 || ! $path->getRelationFirst()->isForwardRelation()) {
                throw new WidgetConfigurationError($column, 'Spreadsheet subsheet selectors require a direct forward object_relation_path_to_parent from the child object to the spreadsheet object.');
            }
            // Stable parent and child identities are needed to retain existing linking records.
            if (! $widget->getMetaObject()->hasUidAttribute()
                || $path->getRelationFirst()->getRightKeyAttribute()->getAlias() !== $widget->getMetaObject()->getUidAttribute()->getAlias()) {
                throw new WidgetConfigurationError($column, 'Spreadsheet subsheet selectors require a relation to the parent UID attribute.');
            }
            if (! $column->getMetaObject()->hasUidAttribute()) {
                throw new WidgetConfigurationError($column, 'Spreadsheet subsheet selectors require a child UID attribute.');
            }
            // Multiple selectors could otherwise replace the same collection independently.
            if (isset($relations[$relation]) || ! ($column->getCellWidget() instanceof InputSelect)
                || ! $column->isBoundToAttribute() || ! $column->getAttribute()->isRelation()
                || $column->isCalculated() || $column->hasFooter()) {
                throw new WidgetConfigurationError($column, 'Subsheet editing supports one relation selector column per child relation, without calculations or footers.');
            }
            $relations[$relation] = true;
        }
    }

    protected function buildJsJExcelColumnModels(?DataColumn $rowNumberCol = null) : string
    {
        $this->validateSubsheetColumns();
        $widget = $this->getWidget();
        $columnsJson = '';
        /* @var $col \exface\Core\Widgets\DataColumn */
        foreach ($widget->getColumns() as $colIdx => $col) {
            $cellWidget = $col->getCellWidget();
            $subsheetJs = 'null';
            if ($col->isSubsheetColumn()) {
                $relation = $col->getSubsheetRelationAlias();
                $subsheetJs = json_encode([
                    'relation' => $relation,
                    'column' => \exface\Core\CommonLogic\DataSheets\DataColumn::sanitizeColumnName($relation),
                    'attribute' => \exface\Core\CommonLogic\DataSheets\DataColumn::sanitizeColumnName($col->getAttributeAlias()),
                    'object' => $col->getMetaObject()->getAliasWithNamespace(),
                    'parentUid' => $widget->getUidColumn()->getDataColumnName(),
                    'delimiter' => $col->getAttribute()->getValueListDelimiter(),
                    'multiple' => $cellWidget->getMultiSelect()
                ]);
            }
            // If the values were formatted according to their data types in buildJsConvertDataToArray()
            // parse them back here
            if ($this->needsDataFormatting($col)) {
                $formatter = $this->getFacade()->getDataTypeFormatter($col->getDataType());
                if (($cellWidget instanceof InputNumber) && ($formatter instanceof JsNumberFormatter)) {
                    $formatter->setDecimalSeparator($cellWidget->getDecimalSeparator());
                    $formatter->setThousandsSeparator($cellWidget->getThousandsSeparator());
                }
                $parserJs = 'function(value){ return ' . $formatter->buildJsFormatParser('value') . '}';
                // For those cells, that do not have a specific editor, use the data type formatter
                // to format the values before showing them and parse them back in buildJsConvertArrayToData()
                $formatterJs = 'function(value){ return ' . $formatter->buildJsFormatter('value') . '}';
            } else {
                $parserJs = 'function(value){ return value; }';
                $formatterJs = 'function(value){ return value; }';
            }

            $validatorJs = '';
            if (! $col->isHidden() && $col->isEditable()) {
                $cellEl = $this->getFacade()->getElement($cellWidget);
                if ($cellWidget instanceof Input) {
                    $validatorJs = <<<JS
                        function(value){ 
                            var bValid = {$cellEl->buildJsValidator('value')};
                            var sInvalidHint = {$this->escapeString($cellEl->getValidationErrorText(), true, false)};
                            return bValid ? true : sInvalidHint;
                        }
JS;
                }
            }
            if (! $validatorJs) {
                $validatorJs = 'function(value){return true}';
            }
            if ($col->isSubsheetColumn()) {
                $delimiterJs = json_encode($col->getAttribute()->getValueListDelimiter());
                $validatorJs = "(function(fn, delimiter){return function(value){var values = value === null || value === undefined || value === '' ? [] : (Array.isArray(value) ? value : String(value).split(delimiter)); for (var i = 0; i < values.length; i++) {if (values[i] === null || values[i] === undefined || String(values[i]).trim() === '') continue; var result = fn(values[i]); if (result !== true) return result;} return true;};})({$validatorJs}, {$delimiterJs})";
            }

            $hiddenFlagJs = $col->isHidden() ? 'true' : 'false';
            $systemFlagJs = $col->isBoundToAttribute() && $col->getAttribute()->isSystem() ? 'true' : 'false';

            // Check for self-referencing conditions in invalid_if, disabled_if, required_if
            $hasSelfReference = false;
            
            // Check invalid_if on cell widget
            if ($cellWidget instanceof Input && ($condProp = $cellWidget->getInvalidIf())) {
                if ($this->hasSelfReference($condProp)) {
                    $hasSelfReference = true;
                }
            }
            
            // Check disabled_if on column
            if (null !== $condProp = $col->getDisabledIf()) {
                if ($this->hasSelfReference($condProp)) {
                    $hasSelfReference = true;
                }
            }
            
            // Check required_if on cell widget
            if ($cellWidget instanceof Input && ($condProp = $cellWidget->getRequiredIf())) {
                if ($this->hasSelfReference($condProp)) {
                    $hasSelfReference = true;
                }
            }

            // Disabling conditions
            $conditionsJs = '';
            if (null !== $condProp = $col->getDisabledIf()) {
                $conditionsJs .= $this->buildJsColumnDisabledIf($condProp, 'aCells');
            }

            // Visibility conditions apply to the entire column and do not depend on validation.
            $visibilityConditionsJs = '';
            if ($col->isHidden() === false && null !== $condProp = $col->getHiddenIf()) {
                $visibilityConditionsJs = $this->buildJsColumnHiddenIf($condProp, $colIdx);
            }

            // Required conditions
            $requiredCheckerJs = '';
            if ($cellWidget instanceof Input && ($condProp = $cellWidget->getRequiredIf())) {
                $conditionsJs .= $this->buildJsColumnRequiredIf($condProp, 'oJExcel', 'aCells', 'iColIdx');
                $requiredCheckerJs = <<<JS
                    
                        var oWidget = {$this->buildJsJqueryElement()}[0].exfWidget;
                        var bRequired = false;
                        oWidget.setValueGetterRow(iRowIdx);
                        {$this->buildJsConditionalProperty($condProp, 'bRequired = true', 'bRequired = false')};
                        oWidget.setValueGetterRow(null);
                        return bRequired;
JS;
            } elseif ($cellWidget instanceof iCanBeRequired) {
                $requiredCheckerJs = 'return ' . $this->escapeBool($cellWidget->isRequired());
            } else {
                $requiredCheckerJs = 'return false;';
            }

            // Build condition script
            if ('' !== trim($conditionsJs)) {
                $conditionsJs = <<<JS

                        var iColIdx = {$colIdx};
                        var oJExcel = oWidget.getJExcel();
                        var aCells = [];
                        oJExcel.getColumnData(iColIdx).forEach(function(mVal, iRowIdx){
                            aCells.push(oJExcel.getCell(jspreadsheet.getColumnName(iColIdx) + (iRowIdx + 1)));
                        });
                        $conditionsJs
JS;
            }

            // only set lazy loading set to true if explicitly set (e.g. in uxon)
            $lazyLoadingFlagJs = (($cellWidget instanceof InputComboTable) && ($cellWidget->getLazyLoading(null) === true)) ? 'true' : 'false';
            $wasLazyLoaded = 'false';

            $lazyLoadingRequestJs = json_encode("");
            $jsRelatedCols = [];
            $isRelation = false;
            $dropdownLabel = '';
            $dropdownId = '';

            // request config for ajax request to refresh dropdown data 
            if ($cellWidget instanceof InputComboTable && $cellWidget->getAttribute()->isRelation()) {
                
                $lazyLoadingRequestOptions = [
                    'action_alias' => $cellWidget->getLazyLoadingActionAlias(),
                    'page_id' => $this->getPageId(),
                    'element_id' => $cellWidget->getTable()->getId(),
                    'object_id' => $cellWidget->getTable()->getMetaObject()->getId(),
                    'headers' => ! empty($this->getAjaxHeaders()) ? 'headers: ' . json_encode($this->getAjaxHeaders()) . ',' : ''
                ];
                $lazyLoadingRequestJs = json_encode($lazyLoadingRequestOptions);

                // get id and label names for dropdown formatting
                $srcIdName = $cellWidget->getValueColumn()->getDataColumnName();
                $srcLabelName = $cellWidget->getTextColumn()->getDataColumnName();

                $dropdownLabel = $srcLabelName;
                $dropdownId = $srcIdName;
                $isRelation = true;
                
                // get related columns (if any exist), and add them to the column model
                // so they can be updated when the dropdown value changes
                $relatedCols = $col->getDependentColumns($cellWidget->getAttributeAlias()); 
                if (! empty($relatedCols)) {
                    foreach ($relatedCols as $relCol) {
                        $jsRelatedCols[] = $relCol->getDataColumnName();
                    }
                }
            }
            
            $jsRelatedColsJson = json_encode($jsRelatedCols);

            $columnsJson .= <<<JS
                "{$col->getDataColumnName()}": {
                    dataColumnName: "{$col->getDataColumnName()}",
                    subsheet: {$subsheetJs},
                    caption: {$this->escapeString($col->getCaption(), true, false)},
                    tooltip: {$this->escapeString($col->getHint() ?? '', true, false)},
                    parser: {$parserJs},
                    formatter: {$formatterJs},
                    validator: {$validatorJs},
                    checkRequired: function(iRowIdx){
                        {$requiredCheckerJs}
                    },
                    hidden: {$hiddenFlagJs},
                    hiddenByCondition: null,
                    lazyLoading: {$lazyLoadingFlagJs},
                    wasLazyLoaded: {$wasLazyLoaded},
                    requestConfig: {$lazyLoadingRequestJs},
                    isRelation: {$this->escapeBool($isRelation)},
                    dependantCols: {$jsRelatedColsJson},
                    isSelfReferencing: {$this->escapeBool($hasSelfReference ?? false)},
                    dropdownIdField: {$this->escapeString($dropdownId)},
                    dropdownLabelField: {$this->escapeString($dropdownLabel)},
                    system: {$systemFlagJs},
                    conditionizeVisibility: function(oWidget){
                        var iColIdx = {$colIdx};
                        var oJExcel = oWidget.getJExcel();
                        $visibilityConditionsJs
                    },
                    conditionize: function(oWidget){
                        $conditionsJs
                    }
                }, 

JS;
            // If there is a row_number_attribute_alias, double check if the same attribute is also used
            // as a regular column. This does not make sense, as the row numbers cannot be explicitly edited.
            // It is also a technical problem because 
            if ($rowNumberCol !== null && $col !== $rowNumberCol && $col->getDataColumnName() === $rowNumberCol->getDataColumnName()) {
                throw new WidgetConfigurationError($widget, 'Cannot use the row number column of a DataSpreadSheet as a regular column too!');
            }
        }
        return '{' . $columnsJson . '}';
    }
    
    /**
     * 
     * @return string
     */
    protected function buildJsInitPlugins() : string
    {
        $pluginsJs = '';
        $cfg = $this->getFacade()->getConfig();
        if ($cfg->hasOption('LIBS.JEXCEL.PLUGINS')) {
            foreach ($cfg->getOption('LIBS.JEXCEL.PLUGINS') as $var => $path) {
                $pluginsJs = "{$var}({$this->buildJsJqueryElement()}[0].exfWidget.getJExcel())";
            }
        }
        return <<<JS
        
        {$this->buildJsJqueryElement()}[0].jssPlugins = [
            $pluginsJs
        ];
JS;
    }
    
    /**
     * 
     * @return string
     */
    protected function buildJsFixContextMenuPosition() : string
    {
        // Move contex menu to body to fix positioning errors when there is a parent with position:relative
        return "{$this->buildJsJqueryElement()}.find('.jexcel_contextmenu').detach().addClass('exf-partof-{$this->getId()}').appendTo($('body'));";
    }
          
    /**
     * Returns an array with unique column headers as keys and corresponding data column names as values.
     * 
     * If the table contains multiple columns with equal headings (captions), they will be made unique
     * by adding suffixes. If this happens, the caption of the column widget will be changed, so the suffix
     * becomes visible for all subsequent processes. The data column name remains unchanged!
     * 
     * @return string[]
     */
    protected function makeUniqueColumnNames() : array
    {
        $colNames = [];
        foreach ($this->getWidget()->getColumns() as $col) {
            // Add a hidden indicator to hidden column captions, so they do not interfere
            // with visible columns. This is important because a user would not understand
            // why his column keeps gettin a sequence-number even if there are no visible
            // naming conflicts.
            if ($col->getCellWidget() instanceof iCanBeRequired && $col->getCellWidget()->isRequired() && $col->isEditable()) {
                $col->setCaption($col->getCaption() . ' *');
            }
            
            if ($col->isHidden() === true) {
                $col->setCaption($col->getCaption() . ' (hidden)');
            }
            
            // Now see if there already was a column with the same name as the current one.
            // If so, check if the name with the next sequential number is still vailable
            // and either use that number or perform the check with the next number, and
            // so on.
            $cap = $col->getCaption();
            $capCount = 1;
            while (array_key_exists($cap . ($capCount > 1 ? ' (' . $capCount . ')' : ''), $colNames)) {
                $capCount++;
            }
            if ($capCount > 1) {
                $col->setCaption($col->getCaption() . ' (' . $capCount . ')');
            }
            
            // Build a mapping from caption to data column name, so it can be used in data getters/setters
            // later on.
            $colNames[$col->getCaption()] = $col->getDataColumnName();
        }
        return $colNames;
    }
        
    /**
     * 
     * @param string $rowNrJs
     * @param string $cellNodeJs
     * @return string
     */
    protected function buildJsOnUpdateTableRowColors(string $rowNrJs, string $cellNodeJs) : string
    {
        if ($this->getWidget()->getStriped() === true) {
            return <<<JS

            // Odd row colours
            if ($rowNrJs % 2) {
                $cellNodeJs.parentNode.classList.add('{$this->buildCssClassForStripedRows()}');
            }

JS;
        }
        return '';
    }
    
    /**
     * 
     * @return string
     */
    protected function buildCssClassForStripedRows() : string
    {
        return 'datagrid-row-alt';
    }
    
    /**
     * 
     * @param string $jqSelfJs
     * @return string
     */
    protected function buildJsFixedFootersOnLoad(string $jqSelfJs) : string
    {
        $js = '';
        if ($this->hasFooter() === true) {
            $js = <<<JS

            var jqFooter = {$this->buildJsFooterGetter($jqSelfJs)};
JS;
            foreach ($this->getWidget()->getColumns() as $colIdx => $col) {
                if ($col->hasFooter() === false) {
                    continue;
                }
                
                $footer = $col->getFooter();
                if ($footer->hasFixedValue() === false) {
                    continue;
                }
                
                $expr = $footer->getFixedValue();
                    if ($expr->isReference()) {
                        $link = $expr->getWidgetLink($col);
                        $linked_element = $this->getFacade()->getElement($link->getTargetWidget());
                        if ($linked_element) {
                            $js .= <<<JS
                    
             jqFooter.find('td[data-x="{$colIdx}"]').text({$linked_element->buildJsValueGetter($link->getTargetCoordinate())});
    
JS;
                    }
                }
            }
        }
        return $js;
    }
    
    /**
     * 
     * @return string
     */
    protected function buildJsFixedFootersSpreadFunctionName() : string
    {
        return $this->buildJsFunctionPrefix() . 'fixedFootersSpread';
    }
    
    /**
     * 
     * @return string
     */
    protected function buildJsFixedFootersSpread() : string
    {
        return $this->buildJsFixedFootersSpreadFunctionName() . '()';
    }
    
    /**
     * 
     * @return string
     */
    protected function buildJsFixedFootersSpreadFunction() : string
    {
        return 'function ' . $this->buildJsFixedFootersSpreadFunctionName() . '() {' . $this->buildJsFixedFootersSpreadFunctionBody() . '}';
    }
    
    /**
     * 
     * @throws FacadeUnsupportedWidgetPropertyWarning
     * @return string
     */
    protected function buildJsFixedFootersSpreadFunctionBody() : string
    {
        $js = '';
        foreach ($this->getWidget()->getColumns() as $idx => $col) {
            if ($col->hasFooter() === false) {
                continue;
            }
            
            $footer = $col->getFooter();
            if ($footer->hasFixedValue() === false) {
                continue;
            }
            
            if ($col->getDataType() instanceof NumberDataType) {
                $precision = $col->getDataType()->getPrecisionMax();
                if ($precision !== null) {
                    $toFixedJs = '.toFixed(' . $precision . ')';
                }
            }
            
            switch ($footer->getFixedValueSpread()) {
                case DataSpreadSheetFooter::SPREAD_TO_FIRST_ONLY:
                    $spreadJS = <<<JS

                        if (fDif != 0) {
                            var sFirstVal = Number(aData[0][$idx]);
                            if (isNaN(sFirstVal)) {
                                sFirstVal = 0;
                            }
                            aData[0][$idx] = (sFirstVal + fDif){$toFixedJs};
                            jqSelf.jspreadsheet('setData', aData);
                            jqSelf[0].exfWidget.refreshConditionalColumnVisibility(true);
                        }

JS;
                    break;
                default:
                    throw new FacadeUnsupportedWidgetPropertyWarning('Spreading fixed totals via "' . $footer->getFixedValueSpread() . '" not yet supported!');
            }
            
            // IDEA this will probably not work if we allow column dragging because $idx has only the initial state...
            $js .= <<<JS
                        
                        var fTotal = Number({$this->buildJsFooterValueGetterByColumnIndex('jqSelf', $idx)});
                        var fSum = 0;
                        var fDif = 0;
                        aData.forEach(function(aRow) {
                            fSum += aRow[$idx] == 'NaN' ? 0 : Number(aRow[$idx]);
                        });
                        fDif = fTotal - fSum;
                        $spreadJS

JS;
        }
        return <<<JS

                        var jqSelf = {$this->buildJsJqueryElement()};
                        var aData = jqSelf.jspreadsheet('getData');

                        if (aData.length <= {$this->getMinSpareRows()}) return;
                        
                        $js

JS;
    }
       
    /**
     * 
     * @param string $jqSelfJs
     * @param string $idxJs
     * @return string
     */
    protected function buildJsFooterValueGetterByColumnIndex(string $jqSelfJs, string $idxJs) : string
    {
        return $jqSelfJs . ".find('thead.footer td[data-x=\"' + {$idxJs} + '\"]').text()";
    }
    
    /**
     * 
     * @param string $dataJs
     * @param string $jqSelfJs
     * @return string
     */
    protected function buildJsFooterRefresh(string $dataJs, string $jqSelfJs) : string
    {
        if ($this->hasFooter() === false) {
            return '';
        }
        return <<<JS

            !function(){
                if ($dataJs.footer === undefined || Array.isArray($dataJs.footer) === false || $dataJs.footer.length === 0) return;
                var aFooterRows = {$this->buildJsConvertDataToArray($dataJs . '.footer')};
                var jqFooter = {$this->buildJsFooterGetter($jqSelfJs)};
                aFooterRows[0].forEach(function(val, iColIdx) {
                    if (val !== undefined && val !== null) {
                        jqFooter.find('td[data-x="' + iColIdx + '"]').text(val);
                    }
                });
            }()

JS;
    }
        
    /**
     * 
     * @param string $jqSelfJs
     * @return string
     */
    protected function buildJsFooterGetter(string $jqSelfJs) : string
    {
        return <<<JS

            function(){
                var jqFooter = {$jqSelfJs}.find('table.jexcel thead.footer').first();
                if (jqFooter.length === 0) {
                    jqFooter = {$jqSelfJs}.find('table.jexcel thead').first().clone();
                    jqFooter.addClass('footer');
                    jqFooter.find('td').empty();
                    jqFooter.find('td:first-of-type').html('&nbsp;');
                    $jqSelfJs.find('table.jexcel').append(jqFooter);
                }
                return jqFooter;
            }()

JS;
    }
     
    /**
     * 
     * @return string
     */
    protected function buildJsJExcelColumns() : string
    {
        $columns = [];

        // if percentual widths are provided, check that the total sum does not exceed 100%
        // otherwise columns will be added but not visible 
        $totalWidthPercentage = 0;
        foreach ($this->getWidget()->getColumns() as $col) {
            $width = $col->getWidth();
            if ($width->isPercentual()){
                $totalWidthPercentage += $width->getValue();
            }
        }

        if ($totalWidthPercentage > 100){
            throw new WidgetConfigurationError($this->getWidget(), 'When setting column widths as percentages in a DataSpreadsheet, the provided column widths should not exceed 100% when summed up.');
        }


        foreach ($this->getWidget()->getColumns() as $col) {
            $columns[] = $this->buildJsJExcelColumn($col);
        }
            
        return "
        columns: [ " . implode(',', $columns) . " ],";
    }
    
    /**
     * Returns the column properties to create an editor appropriate the columns cell widget.
     * 
     * Returns NULL if a standard editor is to be used (just an editable cell)!
     * 
     * @param DataColumn $col
     * @return string|NULL
     */
    protected function buildJsJExcelColumnEditorOptions(DataColumn $col) : ?string
    {
        $cellWidget = $col->getCellWidget();
        $options = '';
        $align = null;
        switch (true) {
            case $col->isHidden() === true:
            case $cellWidget instanceof InputHidden:
                $type = "hidden";
                break;
            case $this->hasJExcelDisplayRenderer($col):
                return $this->buildJsJExcelDisplayEditorOptions($col);
            case $cellWidget instanceof InputNumber:
            case $cellWidget instanceof Display && $cellWidget->getValueDataType() instanceof NumberDataType:
                $numberType = $cellWidget->getValueDataType();
                if ($numberType->getBase() === 10) {
                    $decSep = ($cellWidget instanceof InputNumber) ? $cellWidget->getDecimalSeparator() : $numberType->getDecimalSeparator();
                    $tsdSep = ($cellWidget instanceof InputNumber) ? $cellWidget->getThousandsSeparator() : $numberType->getGroupSeparator();
                    $options .= "allowEmpty: true, decimal:'{$decSep}',";
                    // FIXME what to do with the thousands/group-separator???
                    $type = "numeric";
                    // Add a mask for DataSpreadSheet but not for the DataImporter (it needs to accept any number format!)
                    if ($this->getWidget() instanceof DataSpreadSheet) {
                        $options .= "mask: '{$this->buildMaskNumeric($numberType, $decSep, $tsdSep)}',";
                    }
                    //$type = "numeral";
                    //$options .= "mask: '0', decimal:'{$decimal}', thousands:'{$thousands}',";
                }
                $align = EXF_ALIGN_RIGHT;
                break;
            case $cellWidget instanceof InputCheckBox:
            case $cellWidget instanceof Display && $cellWidget->getValueDataType() instanceof BooleanDataType:
                $type = "checkbox";
                $align = "center";
                break;
            case $cellWidget instanceof InputText:
            case $cellWidget instanceof Text:
                $type = "text";
                $options = 'wordWrap: true,';
                break;
            case $cellWidget instanceof InputSelect:
                $type = 'autocomplete';
                $align = EXF_ALIGN_LEFT;
                if ($col->isSubsheetColumn()) {
                    $options .= 'multiple: ' . $this->escapeBool($cellWidget->getMultiSelect()) . ',';
                }
                $options .= $this->buildJsJExcelColumnDropdownOptions($cellWidget, $col);
                break;
            default:
                return null;
        }
        
        $align = $align ? 'align: "' . $align . '",' : 'align: "left",';
        return <<<JS
                type: "$type",
                $options
                $align

JS;
    }

    /**
     * Only visible, non-editable display widgets opt into the custom column lifecycle.
     *
     * @param DataColumn $col
     * @return bool
     */
    protected function hasJExcelDisplayRenderer(DataColumn $col) : bool
    {
        return $col->isHidden() === false && $col->isEditable() === false
            && ($col->getCellWidget() instanceof ColorIndicator || $col->getCellWidget() instanceof ProgressBar);
    }

    /**
     * Emits configuration and display-only formatters for the external v4 column adapters.
     * Ingestion and action-data parsers remain identity functions for these columns.
     *
     * @param DataColumn $col
     * @return string
     */
    protected function buildJsJExcelDisplayEditorOptions(DataColumn $col) : string
    {
        $widget = $col->getCellWidget();
        $isProgress = $widget instanceof ProgressBar;
        if ($isProgress && (! is_numeric($widget->getMin()) || ! is_numeric($widget->getMax())
            || ! is_finite((float) $widget->getMin()) || ! is_finite((float) $widget->getMax())
            || $widget->getMax() <= $widget->getMin())) {
            throw new WidgetConfigurationError($widget, 'Spreadsheet ProgressBar requires finite min < max.');
        }
        $dataType = $widget->getValueDataType();
        $hintScale = $widget->getHintScale();
        $toPairs = static function (array $scale) : array {
            $pairs = [];
            foreach ($scale as $key => $value) {
                $pairs[] = [$key, $value];
            }
            return $pairs;
        };
        $config = [
            'numeric' => $dataType instanceof NumberDataType,
            'formatNumeric' => ! $widget->getDisableFormatting() && $dataType instanceof NumberDataType
                && ! ($dataType instanceof \exface\Core\Interfaces\DataTypes\EnumDataTypeInterface),
            'decimalSeparator' => $dataType instanceof NumberDataType ? $dataType->getDecimalSeparator() : null,
            'groupSeparator' => $dataType instanceof NumberDataType ? $dataType->getGroupSeparator() : null,
            'color' => null,
            'colorColumn' => null,
            'colorNumeric' => $dataType instanceof NumberDataType,
            'colorScale' => $toPairs($widget->getColorScale()),
            'colorRange' => $isProgress || $widget->isColorScaleRangeBased(),
            'semanticColors' => $this->getFacade()->getSemanticColors(),
            'textColorPreference' => $this->getFacade()->getConfig()->hasOption('WIDGET.OBJECT_STATUS.TEXT_COLOR_PREFERENCE')
                ? (float) $this->getFacade()->getConfig()->getOption('WIDGET.OBJECT_STATUS.TEXT_COLOR_PREFERENCE') : 0.5,
            'hint' => $widget->getHint(false) ?? '',
            'hintScale' => $toPairs($hintScale->getScaleValues()),
            'hintRange' => $hintScale->isRangeBased()
        ];
        $formatter = $this->getFacade()->getDataTypeFormatter($dataType);
        $formatJs = $widget->getDisableFormatting() ? 'value' :
            ($formatter instanceof JsBooleanFormatter ? $formatter->buildJsFormatter('value', false) : $formatter->buildJsFormatter('value'));
        $textFormatterJs = '';
        if ($isProgress) {
            $config['min'] = $widget->getMin();
            $config['max'] = $widget->getMax();
            $config['color'] = $widget->getColor();
            $config['text'] = $widget->getText();
            $config['textScale'] = $toPairs($widget->getTextScale());
            $config['textColumn'] = $widget->isTextBoundToAttribute() ? $widget->getTextDataColumnName() : null;
            if ($widget->isTextBoundToAttribute()) {
                $textType = $widget->getTextAttribute()->getDataType();
                $config['textNumeric'] = ! $widget->getDisableFormatting() && $textType instanceof NumberDataType
                    && ! ($textType instanceof \exface\Core\Interfaces\DataTypes\EnumDataTypeInterface);
                $config['textDecimalSeparator'] = $textType instanceof NumberDataType ? $textType->getDecimalSeparator() : null;
                $config['textGroupSeparator'] = $textType instanceof NumberDataType ? $textType->getGroupSeparator() : null;
                $textFormatter = $this->getFacade()->getDataTypeFormatter($textType);
                $textFormatJs = $widget->getDisableFormatting() ? 'value' :
                    ($textFormatter instanceof JsBooleanFormatter ? $textFormatter->buildJsFormatter('value', false) : $textFormatter->buildJsFormatter('value'));
                $textFormatterJs = ", formatText: function(value) { return {$textFormatJs}; }";
            }
        } else {
            $binding = $widget->getColorBinding();
            $colorType = $binding->getDataType();
            $config['colorNumeric'] = $colorType instanceof NumberDataType;
            $config['colorDecimalSeparator'] = $colorType instanceof NumberDataType ? $colorType->getDecimalSeparator() : null;
            $config['colorGroupSeparator'] = $colorType instanceof NumberDataType ? $colorType->getGroupSeparator() : null;
            $config['colorColumn'] = $binding->isBoundToDataColumn() ? $binding->getDataColumnName() : null;
            $config['color'] = $binding->isBoundToDataColumn() === false && $binding->hasValue() ? $binding->getValue() : null;
            $config['fill'] = $widget->getFill();
            $config['colorOnly'] = $widget->getColorOnly();
        }
        $align = $col->getAlign();
        if ($align === EXF_ALIGN_DEFAULT || $align === EXF_ALIGN_OPPOSITE || ! $align) {
            $defaultAlign = $this->getFacade()->getConfig()->getOption('WIDGET.ALL.DEFAULT_ALIGNMENT');
            $align = $align === EXF_ALIGN_OPPOSITE ?
                ($defaultAlign === EXF_ALIGN_LEFT ? EXF_ALIGN_RIGHT : EXF_ALIGN_LEFT) : $defaultAlign;
        }
        $configJs = json_encode($config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $factory = $isProgress ? 'createProgressBar' : 'createColorIndicator';
        $type = $dataType instanceof NumberDataType ? 'numeric' :
            ($dataType instanceof BooleanDataType ? 'checkbox' : 'text');
        return <<<JS
                type: "{$type}",
                align: {$this->escapeString($align)},
                editor: exfJExcelDisplayRenderers.{$factory}(
                    Object.assign({$configJs}, {format: function(value) { return {$formatJs}; } {$textFormatterJs}}),
                    function() { return {$this->buildJsJqueryElement()}[0].exfWidget; }
                ),

JS;
    }
    
    /**
     * 
     * @param DataColumn $col
     * @return string
     */
    protected function buildJsJExcelColumn(DataColumn $col) : string
    {
        $options = $this->buildJsJExcelColumnEditorOptions($col);
        
        if ($options === null) {
            $options = <<<JS
                type: "text",
                align: "left",

JS;
        }
        
        if ($col->isEditable() === false) {
            $options .= 'readOnly: true,';
        }
        
        $width = $col->getWidth();
        $widthJs = '';
        switch (true) {
            case $width->isFacadeSpecific() === true && StringDataType::endsWith($width->getValue(), 'px'):
                $widthJs = str_replace('px', '', $width->getValue());
                break;
            case $width->isFacadeSpecific():
            case $width->isPercentual():
                $widthJs = $this->escapeString($width->getValue());
                break;
            case $width->isRelative():
                $widthJs = $this->getWidthRelativeUnit() * $width->getValue();
                break;
            default:
                $widthJs = "'auto'";
        }
        
        if ($widthJs) {
            $widthJs = "width: {$widthJs},";
        }
        
        return <<<JS

            {
                title: "{$col->getCaption()}",
                {$widthJs}
                {$options}
            }
JS;
    }
      
    /**
     * 
     * @param InputSelect $cellWidget
     * @throws FacadeLogicError
     * @throws FacadeUnsupportedWidgetPropertyWarning
     * @return string
     */
    protected function buildJsJExcelColumnDropdownOptions(InputSelect $cellWidget, ?DataColumn $dataCol = null) : string
    {
        if ($cellWidget->isBoundToAttribute() === false) {
            throw new FacadeLogicError('Dropdowns that are used in a DataSpreadSheet must be bound to an attribute.');
        }
        $filterJs = '';
        $keepUnknownJs = '';

        // only use lazy loading is it is explicitly set (e.g. in uxon)
        if (! ($cellWidget instanceof InputCombo) || $cellWidget->getLazyLoading(null) !== true) {

            if ($cellWidget->getAttribute()->isRelation()) {
                $rel = $cellWidget->getAttribute()->getRelation();
                
                if ($cellWidget instanceof InputComboTable) {
                    $srcSheet = $cellWidget->getOptionsDataSheet();

                    // See if the widget has additional filters
                    // If so, add any attributes required for them to the $srcSheet
                    $filters = $cellWidget->getFilters();
                    if ($filters !== null) {
                        foreach ($filters->getConditions() as $cond) {
                            $expr = $cond->getValueLeftExpression();
                            if (! $expr->isReference() && ! $expr->isConstant()) {
                                $srcSheet->getColumns()->addFromExpression($expr);
                            }  
                            $expr = $cond->getValueRightExpression();
                            if (! $expr->isReference() && ! $expr->isConstant()) {
                                $srcSheet->getColumns()->addFromExpression($expr);
                            } 
                        }
                    }
                    foreach ($srcSheet->getFilters()->getConditions() as $cond) {
                        if ($cond->getRightExpression()->isReference()) {
                            $srcSheet->getFilters()->removeCondition($cond);
                        }
                    }
                    $srcIdName = $cellWidget->getValueColumn()->getDataColumnName();
                    $srcLabelName = $cellWidget->getTextColumn()->getDataColumnName();
                    $srcSheet->dataRead(0, 0); // Read all rows regardless of the settings in the data sheet!!!

                    // If the widget has additional filters, generate the JS to evaluate them
                    // here and put it into the `filter` property of the column
                    if ($filters !== null) {
                        $conditionJs = <<<JS

            var aSourcenew = [];
            var oConditionGroup = {'operator': "{$filters->getConditionGroup()->getOperator()}"};
            var aConditions = [];
JS;
                        foreach ($filters->getConditions() as $key => $cond) {
                            $valueExpr = $cond->getValueRightExpression();
                            $colName = \exface\Core\CommonLogic\DataSheets\DataColumn::sanitizeColumnName($cond->getValueLeftExpression()->toString());
                            $conditionJs .= <<<JS

            var sFilterValue_{$key} = {$this->buildJsFilterPropertyValue($valueExpr, $cellWidget)};
            var sColumnName_{$key} = '_' + "{$colName}";
            aConditions.push({'columnName': sColumnName_{$key}, 'comparator': "{$cond->getComparator()}", 'value':sFilterValue_{$key}})
JS;
                        }
                        $conditionJs .= <<<JS

            oConditionGroup.conditions = aConditions;
JS;
                        $filterJs = <<<JS

filter: function(instance, cell, x, y, source) {
{$conditionJs}
            aSourceNew = exfTools.data.filterRows(source, oConditionGroup);
            return aSourceNew;
        },
JS;
                    }
                } else {
                    $srcSheet = DataSheetFactory::createFromObject($rel->getRightObject());
                    
                    $srcIdAttr = $srcSheet->getMetaObject()->getUidAttribute();
                    $srcIdCol = $srcSheet->getColumns()->addFromAttribute($srcIdAttr);
                    $srcIdName = $srcIdCol->getName();
                    
                    $srcLabelAttr = $srcSheet->getMetaObject()->getLabelAttribute();
                    if ($srcLabelAttr->isRelation() === true && $srcLabelAttr->getRelation()->getRightObject()->hasLabelAttribute() === true) {
                        $srcLabelCol = $srcSheet->getColumns()->addFromExpression(RelationPath::join($srcLabelAttr->getAlias(), 'LABEL'));
                    } else {
                        $srcLabelCol = $srcSheet->getColumns()->addFromAttribute($srcLabelAttr);
                    }
                    $srcLabelName = $srcLabelCol->getName();
                    
                    $srcSheet->dataRead();
                }
                
                $srcData = [];
                foreach ($srcSheet->getRows() as $row) {
                    $data = ['id' => $row[$srcIdName], 'name' => $row[$srcLabelName]];
                    
                    foreach ($srcSheet->getColumns() as $col) {
                        $key = '_' . \exface\Core\CommonLogic\DataSheets\DataColumn::sanitizeColumnName($col->getExpressionObj()->toString());
                        $data[$key] = $row[$col->getName()];
                    }
                    $srcData[] = $data;
                }
            } else {

                $srcData = [];

                if ($cellWidget->getValueDataType() instanceof NumberEnumDataType || $cellWidget->getValueDataType() instanceof BooleanDataType) {

                    // Having numerical ids (0 specifically) seems to cause problems with JExcel; seems to be an unfortunate implementation on their side
                    // 0 gets replaced with an empty value when selecting via the dropdown (probably a truthy check somewhere, all other numerical values are fine) 
                    // -> their example dropdown sources are also strings and not 0-indexed https://bossanova.uk/jspreadsheet/v4/examples/dropdown-and-autocomplete
                    foreach ($cellWidget->getSelectableOptions() as $key => $val) {
                        // use strignified ids in this case
                        $srcData[] = ['id' => strval($key), 'name' => $val]; 
                    }       
                }
                else{
                    foreach ($cellWidget->getSelectableOptions() as $key => $val) {
                        $srcData[] = ['id' => $key, 'name' => $val]; 
                    } 
                }
                $keepUnknownJs = 'exfKeepUnknownValues: true,';
                $valueType = $cellWidget->getValueDataType();
                if ($valueType instanceof EnumDataTypeInterface) {
                    // Labels of all enum values: used to display loaded values, that are not selectable
                    $keepUnknownJs .= 'exfAllLabels: ' . json_encode((object) $valueType->getLabels()) . ',';
                }
                $filterJs = 'filter: function(instance, cell, x, y, source) { return source.filter(function(oOpt) { return ! oOpt._exfKeep; }); },';
            }
            $srcJson = json_encode($srcData);
        } else {
            // Lazy Loading:
            // loads column src data when dropdown is opened (see oneditorcreate event)
            // sets placeholder text while loading data

            if ($cellWidget instanceof InputComboTable && $cellWidget->getAttribute()->isRelation()) {
                $srcData[] = ['id' => 1, 'name' => '...'];
                $srcJson = json_encode($srcData);
            }
            else{
                throw new FacadeUnsupportedWidgetPropertyWarning('Lazy loading is not supported for this type of attribute in Jexcel.');
            }
        }

        // Update dropdown values on action effects that might affect them
        if ($cellWidget instanceof InputComboTable && $cellWidget->getAttribute()->isRelation()) {

            // get affected objects
            $colTable = $cellWidget->getTable();
            foreach ($colTable->getMetaObjectsEffectingThisWidget() as $object) {
                if ($object->getAliasWithNamespace() !== null) {
                    $effectedAliases[] = $object->getAliasWithNamespace();
                }
            }
            $effectedAliasesJs = json_encode(array_values(array_unique($effectedAliases)));
            $actionperformed = AbstractJqueryElement::EVENT_NAME_ACTIONPERFORMED;

            // js to remove old event listeners
            // TODO: check in ui5
            $removeDropdownRefreshListeners = <<<JS

                       $( document ).off( '{$actionperformed}.{$this->getId()}' );
JS;
            $this->addOnInitScript($removeDropdownRefreshListeners);

            // event listeners for action effects
            $refreshDropdownJs = <<<JS

                        $( document ).on( '{$actionperformed}.{$this->getId()}', function( oEvent, oParams ) {
                    
                            var oEffect = {};
                            var aUsedObjectAliases = {$effectedAliasesJs};
                            var oDomEl = {$this->buildJsJqueryElement()}[0];
                            if (oDomEl === undefined) {
                                return;
                            }
                            var oWidget = oDomEl.exfWidget;
                            let iColIdx = oWidget.getColumnIndex('{$dataCol->getDataColumnName()}');
                            if (iColIdx === -1) {
                                return;
                            }

                            var fnRefresh = function() {
                                oWidget.refreshDropdown(iColIdx);
                            };
                        
                            for (var i = 0; i < oParams.effects.length; i++) {
                                oEffect = oParams.effects[i];
                                if (aUsedObjectAliases.indexOf(oEffect.effected_object) !== -1) {
                                    // refresh immediately if directly affected
                                    // (indirect effects waere causing issues in some dialogues with filters)
                                    if (oEffect.effected_object === '{$this->getWidget()->getMetaObject()->getAliasWithNamespace()}') {
                                        fnRefresh();
                                    } 
                                    return;
                                }
                            }
                            
                        });
JS;
            $this->addOnInitScript($refreshDropdownJs);
        }
        
        return "options: {newOptions: false}, source: {$srcJson}, {$keepUnknownJs} {$filterJs}";
    }
    
    /**
     * 
     * @return bool
     */
    protected function hasFooter() : bool
    {
        foreach ($this->getWidget()->getColumns() as $col) {
            if ($col->hasFooter() === true) {
                return true;
            }
        }
        return false;
    }
        
    /**
     * 
     * @return int
     */
    protected function getMinSpareRows() : int
    {
        return $this->getAllowAddRows() === true ? 1 : 0;
    }
    
    /**
     * 
     * @return bool
     */
    protected function getAllowAddRows() : bool
    {
        $widget = $this->getWidget();
        return ($widget instanceof DataImporter) || ($widget instanceof DataSpreadSheet && $widget->getAllowToAddRows());
    }
    
    /**
     * 
     * @return bool
     */
    protected function getAllowDeleteRows() : bool
    {
        $widget = $this->getWidget();
        return ($widget instanceof DataImporter) || ($widget instanceof DataSpreadSheet && $widget->getAllowToDeleteRows() === true);
    }
    
    /**
     *
     * @return bool
     */
    protected function getAllowToDragRows() : bool
    {
        $widget = $this->getWidget();
        return ($widget instanceof DataSpreadSheet) && $widget->getAllowToDragRows() === true;
    }
    
    /**
     * 
     * @return bool
     */
    protected function getAllowEmptyRows() : bool
    {
        $widget = $this->getWidget();
        return ($widget instanceof DataSpreadSheet) && $widget->getAllowEmptyRows() === true;
    }
     
    /**
     * 
     * @return string
     */
    protected function buildJsJExcelMinSpareRows() : string
    {
        return 'minSpareRows: ' .  $this->getMinSpareRows() . ',';
    }
        
    /**
     * Determines, which rows of the spreadsheet an action will receive
     * 
     * Returns one of the `DataButton::INPUT_ROWS_*` constants - either the explicitly configured `input_rows`
     * of the button or the mode determined automatically for the action:
     * 
     * - `SELECTED` - only selected rows
     * - `CHANGED` - only changed rows
     * - `ALL` - all rows (also for actions replacing data by filters - they need additional filters, but
     * that is handled separately)
     * - `NONE` - no rows
     * - `ALL_AS_SUBSHEET` - all rows wrapped in a subsheet of another object
     * - `AUTO` - none of the above: read actions get configurator data (filters, etc.), all other actions
     * get the selected rows like a regular table would do
     * 
     * The order of the checks is important: the first match wins.
     * 
     * @param ActionInterface|null $action
     * @return string
     */
    protected function getInputRowsScope(?ActionInterface $action = null) : string
    {
        $widget = $this->getWidget();
        $widgetObj = $widget->getMetaObject();
        
        // Actions replacing data by filters need all rows: rows not being in the data anymore will be deleted
        if ($action instanceof iReplaceData) {
            return DataButton::INPUT_ROWS_ALL;
        }
        
        $customMode = $this->getInputRowsMode($action);
        
        if ($customMode === DataButton::INPUT_ROWS_SELECTED || $customMode === DataButton::INPUT_ROWS_CHANGED) {
            return $customMode;
        }
        if ($customMode === DataButton::INPUT_ROWS_ALL || $action === null) {
            return DataButton::INPUT_ROWS_ALL;
        }
        
        $dataObj = $this->getMetaObjectForDataGetter($action);
        $relPathToParent = $widget->getObjectRelationPathToParent();
        $hasRelToParent = $relPathToParent !== null && $relPathToParent->isEmpty() === false && $relPathToParent->getEndObject()->isExactly($dataObj);
        $isEditableModifier = $widget->isEditable() && $action->implementsInterface('iModifyData');
        
        // The action is based on the same object (really the same one, not even a self-relation)
        if ($isEditableModifier && $dataObj->is($widgetObj) && ! $hasRelToParent) {
            return DataButton::INPUT_ROWS_ALL;
        }
        if ($customMode === DataButton::INPUT_ROWS_NONE) {
            return DataButton::INPUT_ROWS_NONE;
        }
        if ($customMode === DataButton::INPUT_ROWS_ALL_AS_SUBSHEET
            || ($isEditableModifier && (! $dataObj->is($widgetObj) || $hasRelToParent) && $action->getInputMapper($widgetObj) === null)
        ) {
            return DataButton::INPUT_ROWS_ALL_AS_SUBSHEET;
        }
        return DataButton::INPUT_ROWS_AUTO;
    }
    
    /**
     * Returns the `input_rows` mode explicitly configured in the button of the action (if any)
     * 
     * @param ActionInterface|null $action
     * @return string|NULL one of the `DataButton::INPUT_ROWS_*` constants or NULL if not configured
     */
    protected function getInputRowsMode(?ActionInterface $action = null) : ?string
    {
        if ($action !== null && $action->isDefinedInWidget() && $action->getWidgetDefinedIn() instanceof DataButton) {
            return $action->getWidgetDefinedIn()->getInputRows();
        }
        return null;
    }
    
    /**
     * Returns a JS expression with the indexes of the rows to validate for the given action
     * 
     * The expression is `undefined` if all rows must be validated. It is an array of row indexes if the
     * action receives only some rows:
     * 
     * - selected rows for `input_rows: selected` and for actions with the automatic mode. The latter get the
     * selected rows too, so without a selection there is nothing to validate.
     * - changed rows for `input_rows: changed`
     * - no rows for `input_rows: none` and for read actions: they do not receive any rows, but filters from
     * the configurator - invalid cells must not block them
     * 
     * The expression needs the variable `oWidget` pointing to the JS widget object (`exfWidget`)
     * 
     * @param ActionInterface|null $action
     * @param string|null $scope the result of getInputRowsScope() if already known
     * @return string
     */
    protected function buildJsRowIdxsToValidate(?ActionInterface $action = null, ?string $scope = null) : string
    {
        $scope = $scope ?? $this->getInputRowsScope($action);
        switch (true) {
            case $scope === DataButton::INPUT_ROWS_SELECTED:
            case $scope === DataButton::INPUT_ROWS_AUTO && ! $this->isReadAction($action):
                return 'oWidget.getSelectedRowIndexes()';
            case $scope === DataButton::INPUT_ROWS_CHANGED:
                return 'Object.keys(oWidget.getChangedRowIndexes()).map(Number)';
            case $scope === DataButton::INPUT_ROWS_NONE:
            case $scope === DataButton::INPUT_ROWS_AUTO:
                return '[]';
            default:
                return 'undefined';
        }
    }
    
    /**
     * Returns TRUE if the action reads data and gets filters from the configurator instead of rows
     * 
     * This is only relevant for the scope `INPUT_ROWS_AUTO`: read actions get configurator data, while all other
     * actions get the selected rows. Data getter and validation must use the same check.
     * 
     * @param ActionInterface|null $action
     * @return bool
     */
    protected function isReadAction(?ActionInterface $action = null) : bool
    {
        return $action instanceof iReadData;
    }
    
    /**
     *
     * {@inheritdoc}
     * @see AbstractJqueryElement::buildJsDataGetter()
     */
    public function buildJsDataGetter(ActionInterface $action = null)
    {
        $widget = $this->getWidget();
        $widgetObj = $widget->getMetaObject();
        $dataObj = $this->getMetaObjectForDataGetter($action);
        
        // Determine the columns we need in the actions data
        $colNames = $widget->getActionDataColumnNames();
        foreach ($widget->getColumns() as $col) {
            if ($col->isSubsheetColumn()) {
                $colNames = array_diff($colNames, [$col->getDataColumnName()]);
                if (! $col->isReadonly()) {
                    $colNames[] = $col->getSubsheetRelationAlias();
                }
            }
        }
        $colNamesJson = json_encode(array_values(array_unique($colNames)));
        
        $customMode = $this->getInputRowsMode($action);
        
        // By default all rows are passed to the action. If the button explicitly requests only
        // changed rows via `input_rows: changed`, use the getDataChanged() getter instead.
        $dataGetterFn = 'getData';
        $scope = $this->getInputRowsScope($action);
        $rowIdxsToValidateJs = $this->buildJsRowIdxsToValidate($action, $scope);
        
        switch (true) {
            // Actions replacing data by filters (e.g. ReplaceData) need ALL rows and the filters of the configurator:
            // rows matching the filters, that are not in the data anymore, will be deleted. This must be
            // checked before all other cases as sending only selected or changed rows would delete all other rows!
            case $action instanceof iReplaceData:
                $data = $this->buildJsReplaceDataInput($action, $customMode);
                break;
                
            // If the button explicitly asks for only selected rows. This must be checked before the
            // automatic modes below as they would pass all rows to actions modifying data.
            case $scope === DataButton::INPUT_ROWS_SELECTED:
                $dataGetterFn = 'getDataSelected';
                $data = <<<JS
    {
        oId: '{$widgetObj->getId()}',
        rows: aRows
    }
    
JS;
                break;
                
            // If the button explicitly asks for only changed rows
            case $scope === DataButton::INPUT_ROWS_CHANGED:
                $dataGetterFn = 'getDataChanged';
                $data = <<<JS
    {
        oId: '{$widgetObj->getId()}',
        rows: aRows
    }
    
JS;
                break;
                
            // If there is no action or the action is based on the same object (really the same one, not
            // even a self-relation) - see getInputRowsScope()
            case $scope === DataButton::INPUT_ROWS_ALL:
                $data = <<<JS
    {
        oId: '{$widgetObj->getId()}',
        rows: aRows
    }
    
JS;
                break;
                
            // If the button requires none of the rows explicitly
            case $scope === DataButton::INPUT_ROWS_NONE:
                return '{}';
                
            // If we have an action, that 
            // - is based on another object OR the same object with an explicitly defined relation
            // - AND does not have an input mapper for
            // the widgets's object, the data should become a subsheet.
            case $scope === DataButton::INPUT_ROWS_ALL_AS_SUBSHEET:
                // If the action is based on the same object as the widget's parent, use the widget's
                // logic to find the relation to the parent. Otherwise try to find a relation to the
                // action's object and throw an error if this fails.
                if ($widget->hasParent() && $dataObj->is($widget->getParent()->getMetaObject()) && null !== $relPathFromParent = $widget->getObjectRelationPathFromParent()) {
                    $relAlias = $relPathFromParent->toString();
                } elseif (null !== $relPathFromDataObj = $dataObj->findRelationPath($widgetObj)) {
                    $relAlias = $relPathFromDataObj->toString();
                }
                
                if ($relAlias === null || $relAlias === '') {
                    throw new WidgetConfigurationError($widget, 'Cannot use data from widget "' . $widget->getId() . '" with action on object "' . $dataObj->getAliasWithNamespace() . '": no relation can be found from widget object to action object', '7CYA39T');
                }
                
                $configurator_element = $this->getFacade()->getElement($widget->getConfiguratorWidget());
                
                // FIXME the check for visibility in case of empty data is there to prevent data loss if
                // jExcel was hidden. This happened in UI5 in a Tab, that got hidden after a certain action.
                // The jExcel in that tab was visible and got an HTML element. Once the dialog was closed and
                // reopened, the tab was not visible anymore and for some reason the jExce inside did not get
                // proper data. Not sure, if hidden subsheet excels shoud maybe be excluded from the data in
                // general?
                $data = <<<JS
    {
        oId: '{$dataObj->getId()}',
        rows: [
            {
                '{$relAlias}': function(){
                    var oData = {$configurator_element->buildJsDataGetter()};
                    if (aRows.length === 0 && {$this->buildJsCheckHidden('jqEl')}) {
                        return {};
                    }
                    oData.rows = aRows;
                    return oData;
                }()
            }
        ],
        filters: [
            
        ]
    }
    
JS;
                break;
                
            // If we are reading, than we need the special data from the configurator
            // widget: filters, sorters, etc.
            case $scope === DataButton::INPUT_ROWS_AUTO && $this->isReadAction($action):
                return $this->getFacade()->getElement($widget->getConfiguratorWidget())->buildJsDataGetter($action);
            
            // In all other cases, get the selected rows as a regular table would do
            default:
                $dataGetterFn = 'getDataSelected';
                $data = <<<JS
    {
        oId: '{$widgetObj->getId()}',
        rows: aRows
    }

JS;         
        }
        
        $partialRowsJs = $dataGetterFn === 'getDataSelected' ? 'true' : 'false';
            
        return <<<JS
        (function(){ 
            var jqEl = {$this->buildJsJqueryElement()};
            if (jqEl.length === 0) return {};

            // if do_not_validate_dynamically is set to true,
            // we only validate once when getting the data here
            // then we set the flag back to true
            if (jqEl[0].exfWidget.getDoNotValidate() === true){
                var oWidget = jqEl[0].exfWidget;
                oWidget.setDoNotValidate(false);
                oWidget.refreshConditionalProperties();
                oWidget.validateAll({$rowIdxsToValidateJs});
                oWidget.setDoNotValidate(true);
            }

            var aRows;            
            aRows = jqEl[0].exfWidget.{$dataGetterFn}();
            
            // Remember which rows the action is going to commit so they can be marked as handled later
            jqEl[0].exfWidget.rememberSentRows(aRows, {$partialRowsJs});
            
            // Remove any keys, that are not in the columns of the widget
            aRows = aRows.map(function(oRow) {
                var oResult = {};
                {$colNamesJson}.forEach(function(sName) {
                    if (Object.prototype.hasOwnProperty.call(oRow, sName)) oResult[sName] = oRow[sName];
                });
                return oResult;
            });

            {$this->buildJsFixedFootersSpread()}; 

            return {$data} 
        })()
JS;
    }
     
    /**
     * Returns the JS expression for the data of a button with an action replacing data by filters (e.g. ReplaceData)
     * 
     * Actions replacing data delete all rows matching the filters, that are not part of the input data. Thus, they
     * need all rows of the spreadsheet and the filters of its configurator.
     * 
     * **NOTE:** these are the filter values at the time of saving. If a filter changes after the data was loaded 
     * (e.g. a hidden filter linked to another widget) without the spreadsheet being reloaded, the shown rows and 
     * the filters sent to the server do not match anymore. The filters are not remembered at loading time.
     * 
     * The filters are omitted if the spreadsheet did not load data (or was emptied or is hidden and empty). The 
     * action will refuse to replace anything then instead of deleting rows by wrong filters.
     * 
     * The code is based on the variables `aRows` and `jqEl` of `buildJsDataGetter()`.
     * 
     * @param iReplaceData $action
     * @param string|null $customMode value of `input_rows` of the trigger button
     * 
     * @throws WidgetConfigurationError if the widget cannot be replaced safely
     * @return string
     */
    protected function buildJsReplaceDataInput(iReplaceData $action, ?string $customMode) : string
    {
        $widget = $this->getWidget();
        // Fails with a widget configuration error if the widget cannot be replaced safely. The same check 
        // is performed by the action on the server every time it is called.
        $action->validateInputWidget($widget, $customMode);
        $configuratorElement = $this->getFacade()->getElement($widget->getConfiguratorWidget());
        return <<<JS
    (function(oWidget, oConfig){
        var oData = {
            oId: '{$widget->getMetaObject()->getId()}',
            rows: aRows
        };
        if (oWidget.bDataLoaded !== true || (aRows.length === 0 && {$this->buildJsCheckHidden('jqEl')})) {
            return oData;
        }
        if (oConfig.filters) {
            oData.filters = oConfig.filters;
        }
        return oData;
    })(jqEl[0].exfWidget, {$configuratorElement->buildJsDataGetter()})
    
JS;
    }
     
    /**
     * 
     * {@inheritdoc}
     * @see AbstractJqueryElement::buildJsDataSetter()
     */
    public function buildJsDataSetter(string $jsData) : string
    {
        // The '!' in front of the IFFE is required because it would not get executed stand alone
        // resulting in a "SyntaxError: Function statements require a function name" instead.
        return <<<JS
!function() {    
    var oData = {$jsData};    
    var aData = [];
    var jqCtrl = {$this->buildJsJqueryElement()};
    if (jqCtrl.length === 0) {
        return;
    }

    // when re-setting data (e.g. zwischenspeichern), the element doesnt get destroyed, 
    // so we need to set the loading flag again
    jqCtrl[0].exfWidget.bLoaded = false;
    var oDataWithUserInput = jqCtrl[0].exfWidget._dataWithUserInput;
    var oMerged = null;
    jqCtrl[0].exfWidget._dataWithUserInput = null;
    if (oDataWithUserInput) {
        // The refreshed data replaces the rows handled by the action - see markSentRowsHandled()
        jqCtrl[0].exfWidget._handledRowKeys = null;
    }

    if (oData !== undefined && Array.isArray(oData.rows)) {
        aData = {$this->buildJsConvertDataToArray('oData.rows')};
        // The server data is the initial data - cells with user input differ from it and thus count as changed
        jqCtrl[0].exfWidget._initData = oData.rows;
        jqCtrl[0].exfWidget.bDataLoaded = true;
        if (oDataWithUserInput) {
            // Merge the remembered user input into the server data here in the browser. The cells with user input
            // are set after rendering (see below), so they are marked as changed and validated like manual input.
            if (oDataWithUserInput.unidentified > 0) {
                // Details for app designers - the user only gets a hint to check the entries
                console.warn('DataSpreadSheet: ' + oDataWithUserInput.unidentified + ' changed rows have no values in the row matching columns ' + JSON.stringify(jqCtrl[0].exfWidget._rowKeyColNames) + '. Their changes cannot be restored after refreshing. Check lazy_row_matching_attribute_aliases of the spreadsheet.');
                {$this->buildJsShowMessageError($this->buildJsUserInputMessage('WIDGET.DATASPREADSHEET.USER_INPUT_ROW_MATCHING_MISSING', 'oDataWithUserInput.unidentified'), $this->buildJsUserInputMessage('WIDGET.DATASPREADSHEET.USER_INPUT_TITLE'))}
            }
            oMerged = jqCtrl[0].exfWidget.mergeUserInput(oData.rows, oDataWithUserInput);
            if (oMerged.lost > 0) {
                {$this->buildJsShowMessageError($this->buildJsUserInputMessage('WIDGET.DATASPREADSHEET.USER_INPUT_ROWS_LOST', 'oMerged.lost'), $this->buildJsUserInputMessage('WIDGET.DATASPREADSHEET.USER_INPUT_TITLE'))}
            }
        }
    } else {
        jqCtrl[0].exfWidget._initData = [];
        jqCtrl[0].exfWidget.bDataLoaded = false;
    }
    if (aData.length === 0) {
        for (var i = 0; i < {$this->getMinSpareRows()}; i++) {
            aData.push([]);
        }
    }
    // Make sure values missing in the static dropdown options are still displayed.
    // They are marked as `_exfKeep` and hidden from the dropdown list by the column filter.
    jqCtrl[0].exfWidget.getJExcel().options.columns.forEach(function(oColCfg, iColIdx) {
        if (! oColCfg.exfKeepUnknownValues || ! Array.isArray(oColCfg.source)) {
            return;
        }
        var aKnown = {};
        oColCfg.source.forEach(function(oOpt) { aKnown[String(oOpt.id)] = true; });
        aData.forEach(function(aRow) {
            var mVal = aRow[iColIdx];
            if (mVal === undefined || mVal === null || mVal === '' || aKnown[String(mVal)]) {
                return;
            }
            aKnown[String(mVal)] = true;
            var sLabel = (oColCfg.exfAllLabels || {})[String(mVal)];
            oColCfg.source.push({id: String(mVal), name: sLabel !== undefined && sLabel !== null ? String(sLabel) : String(mVal), _exfKeep: true});
        });
    });
    exfJExcelDisplayRenderers.setData(jqCtrl[0].exfWidget, aData, oData ? oData.rows : null);
    {$this->buildJsJExcelSortIndicators('jqCtrl[0].exfWidget.getJExcel()')};
    jqCtrl[0].exfWidget.refreshConditionalColumnVisibility(true);
    {$this->buildJsResetSelection('jqCtrl')};

    // Wait for setData to finish rendering before setting loaded and refreshing
    setTimeout(function() {
        var oWidget = jqCtrl[0].exfWidget;
        oWidget.bLoaded = true;
        // Set the cells with user input like a manual edit: this marks them as changed and validates them
        if (oMerged !== null) {
            oMerged.changedCells.forEach(function(aCell) {
                var iCol = oWidget.getColumnIndex(aCell[1]);
                if (iCol !== undefined) {
                    oWidget.getJExcel().setValueFromCoords(iCol, aCell[0], aCell[2], true);
                }
            });
        }
        oWidget.refreshConditionalProperties();
    },0);

    /*
        TODO: When re-setting data (zwischenspeichern), validation seems to briefly fail (cells flash red)
        this is likely some timing issue with retrieving/setting the data (?)

        If we refresh the conditional properties here while bLoaded is still set to false, it fixes this issue, 
        but then the data is not correctly conditionized on initial load..

    */
    
    
}()

JS;
    }
       
    /**
     * Returns JS code, that handles the unsaved changes after an action saved them - to be run before refreshing the data
     * 
     * If the action got only some of the rows (`input_rows: selected`) and the widget has row matching columns
     * (see `lazy_row_matching_attribute_aliases`), only these rows are marked as handled: their changes are not
     * merged into the refreshed data, while the changes of all other rows stay untouched and are merged as usual.
     * Otherwise, the current data becomes the initial data of the spreadsheet, so all changes are reset.
     * 
     * @return string
     */
    public function buildJsCommitChangesHandledByAction() : string
    {
        return <<<JS

(function(oWidget) {
    if (oWidget && oWidget.markSentRowsHandled() === true) {
        return;
    }
    {$this->buildJsDataSetter($this->buildJsDataGetter())}
})(({$this->buildJsJqueryElement()}[0] || {}).exfWidget);

JS;
    }
    
    /**
     * 
     * @param string $arrayOfArraysJs
     * @return string
     */
    protected function buildJsConvertArrayToData(string $arrayOfArraysJs) : string
    {
        return "{$this->buildJsJqueryElement()}[0].exfWidget.convertArrayToData({$arrayOfArraysJs})";
    }
    
    /**
     * 
     * @param string $arrayOfObjectsJs
     * @return string
     */
    protected function buildJsConvertDataToArray(string $arrayOfObjectsJs) : string
    {
        return "{$this->buildJsJqueryElement()}[0].exfWidget.convertDataToArray({$arrayOfObjectsJs})";
    }
    
    /**
     * 
     * @param DataColumn $col
     * @return bool
     */
    protected function needsDataFormatting(DataColumn $col) : bool
    {
        switch (true) {
            case $this->hasJExcelDisplayRenderer($col):
                return false;
            // No formatting if explicitly disabled
            case $col->getCellWidget() instanceof Display && $col->getCellWidget()->getDisableFormatting():
                return false;
            // No formatting for dropdowns (need raw values here!)
            case $col->getCellWidget() instanceof InputSelect:
                return false;
            // Force formatting for numbers and columns without special editors
            case $col->getDataType() instanceof NumberDataType:
            case $this->buildJsJExcelColumnEditorOptions($col) === null:
                return true;
        }
        // No formatting by default
        return false;
    }
    
    /**
     * 
     * @return string
     */
    public function buildJsDataResetter() : string
    {
        return "(function(jqEl){ if (jqEl.length > 0) { jqEl[0].exfWidget._initData = []; jqEl[0].exfWidget._dataWithUserInput = null; jqEl[0].exfWidget.bDataLoaded = false; jqEl[0].exfWidget._sentRowKeys = null; jqEl[0].exfWidget._handledRowKeys = null; jqEl.jspreadsheet('setData', [ [] ]); jqEl[0].exfWidget.refreshConditionalColumnVisibility(true); {$this->buildJsResetSelection('jqEl')} } })({$this->buildJsJqueryElement()});";
    }

    /**
     * Returns TRUE if unsaved user input is merged into lazy loaded data
     * 
     * This option exists in the DataSpreadSheet only - the DataImporter never merges user data.
     * 
     * @return bool
     */
    protected function getLazyLoadingMergesUserData() : bool
    {
        $widget = $this->getWidget();
        return $widget instanceof DataSpreadSheet && $widget->getLazyLoadingMergesUserData();
    }

    /**
     * Returns JS code, that remembers the current rows including unsaved changes to merge them into the next loaded data
     * 
     * The code does nothing if the widget has `lazy_loading_merges_user_data` disabled. Otherwise it replaces
     * any previously remembered rows - by the current rows if there are unsaved changes or by nothing if not.
     * Facades call this right before a lazy loading data request is sent. The data setter merges the 
     * remembered rows into the response (see `rememberUserInput()` and `mergeUserInput()` in the widget JS), so 
     * call it only for requests, that are really sent.
     * 
     * @return string
     */
    public function buildJsUserInputRemember() : string
    {
        if (! $this->getLazyLoadingMergesUserData()) {
            return '';
        }
        return <<<JS

(function(oWidget) {
    if (oWidget) {
        oWidget.rememberUserInput();
    }
})(({$this->buildJsJqueryElement()}[0] || {}).exfWidget);
JS;
    }

    /**
     * Returns a JSON array with the data column names, that match rows of the refreshed data with unsaved rows
     * 
     * Empty if `lazy_loading_merges_user_data` is disabled - see `DataSpreadSheet::getLazyRowMatchingColumns()`.
     * 
     * @return string
     */
    protected function buildJsRowMatchingColumnNamesJson() : string
    {
        $names = [];
        if ($this->getLazyLoadingMergesUserData()) {
            foreach ($this->getWidget()->getLazyRowMatchingColumns() as $col) {
                $names[] = $col->getDataColumnName();
            }
        }
        return json_encode($names);
    }

    /**
     * Returns a JS string with a translated message for end users about unsaved changes after a refresh
     * 
     * The placeholder `%table%` is replaced by the caption of the spreadsheet (or its object name), so users
     * know which table the message is about if a dialog contains multiple spreadsheets. `%count%` is replaced
     * by the given JS expression.
     * 
     * @param string $translationKey
     * @param string|null $countJs
     * @return string
     */
    protected function buildJsUserInputMessage(string $translationKey, ?string $countJs = null) : string
    {
        $widget = $this->getWidget();
        $table = $widget->getCaption() ?: $widget->getMetaObject()->getName();
        $text = $this->getWorkbench()->getCoreApp()->getTranslator()->translate($translationKey, ['%table%' => $table]);
        $js = $this->escapeString($text);
        if ($countJs !== null) {
            $js .= ".replace('%count%', {$countJs})";
        }
        return $js;
    }
    
    /**
     * 
     * @return string
     */
    protected function buildJsFunctionsForJExcel() : string
    {
        return <<<JS

    {$this->buildJsFixedFootersSpreadFunction()}

JS;
    }
    
    /**
     * 
     * @see AbstractJqueryElement::buildJsDestroy()
     */
    public function buildJsDestroy() : string
    {
        return "jspreadsheet.destroy({$this->buildJsJqueryElement()}[0], false); $('.exf-partof-{$this->getId()}').remove();";
    }
    
    /**
     * 
     * @param NumberDataType $dataType
     * @param string $decimalSeparator
     * @return string
     */
    protected function buildMaskNumeric(NumberDataType $dataType, string $decimalSeparator = null, string $groupSeparator = null, int $groupLenght = 3) : string
    {
        $groupSeparator = $groupSeparator ?? $dataType->getGroupSeparator();
        $decimalSeparator = $decimalSeparator ?? $dataType->getDecimalSeparator();
        
        $format = '';
        if ($groupSeparator) {
            $format = '#' . $groupSeparator . '##';
        }
        $format .= '0';
        
        $minPrecision = $dataType->getPrecisionMin() ?? 0;
        if ($minPrecision > 0) {
            $format .= $decimalSeparator;
            for ($i = 1; $i <= $minPrecision; $i++) {
                $format .= '0';
            }
        }
        
        return $format;
    }
    
    /**
     * Remove 'use strict'; from all JS files loaded via jQuery.ajax because otherwise they
     * won't be able to create global variables, which will prevent many vanilla-js libs
     * from working (e.g. jExcel)
     * 
     * @return string
     */
    protected function buildJsFixJqueryImportUseStrict() : string
    {
        return <<<JS

$.ajaxSetup({
    dataFilter: function(data, type) {
        if (type === 'script') {
        	var regEx = /['"]use strict['"];/;
        	if (regEx.test(data.substring(0, 500)) === true) {
            	data = data.replace(regEx, '');
        	}
        }
        return data;
    }
});

JS;
    }
    
    /**
     * 
     * @param string $oExcelElJs
     * @param string $iColJs
     * @param string $iRowJs
     * @return string
     */
    protected function buildJsOnUpdateApplyValuesFromWidgetLinks(string $oExcelElJs, string $iColJs, string $iRowJs) : string
    {
        $linkedColIdxsJs = '[';
        /* @var $col \exface\Core\Widgets\DataColumn */
        foreach ($this->getWidget()->getColumns() as $colIdx => $col) {
            // Look for columns with a widget link in the value of the cell widget
            $cellWidget = $col->getCellWidget();
            if ($cellWidget->hasValue() === false) {
                continue;
            }
            $valueExpr = $cellWidget->getValueExpression();
            if ($valueExpr->isReference() === true) {
                $linkedColIdxsJs .= $colIdx . ',';
                $link = $valueExpr->getWidgetLink($cellWidget);
                $linkedEl = $this->getFacade()->getElement($link->getTargetWidget());
                $addLocalValuesToRowJs .= <<<JS
                $oExcelElJs.jspreadsheet.setValueFromCoords({$colIdx}, parseInt({$iRowJs}), {$linkedEl->buildJsValueGetter($link->getTargetCoordinate())}, true);

JS;
            } 
        }
        
        $linkedColIdxsJs .= ']';
        return <<<JS

            var aLinkedCols = $linkedColIdxsJs;
            if (! aLinkedCols.includes($iColJs)) {
                $addLocalValuesToRowJs
            }
JS;
    }
    
    /**
     * Supports the spreadsheet row-count coordinate and standard data coordinates.
     *
     * {@inheritDoc}
     * @see AbstractJqueryElement::validateValueGetterCoordinate()
     */
    protected function validateValueGetterCoordinate(WidgetLinkCoordinateInterface $coord) : void
    {
        $column = $coord->getColumnCoordinate();
        if ($column !== null && mb_strtolower($column) === Data::COORDINATE_ROWCOUNT) {
            return;
        }
        $this->validateDataValueGetterCoordinate($coord);
    }

    /**
     * {@inheritDoc}
     * @see AbstractJqueryElement::buildJsValueGetter()
     */
    public function buildJsValueGetter(string|WidgetLinkCoordinateInterface|null $coord = null) : string
    {
        return $this->buildJsSpreadsheetValueGetter(WidgetLinkFactory::createCoordinateFromAnything($coord));
    }

    /**
     * Keeps current-row spreadsheet filter evaluation separate from explicit link coordinates.
     *
     * @param \exface\Core\Interfaces\Widgets\WidgetLinkCoordinateInterface $coord
     * @param bool $filterTargetIsSpreadsheet
     * @return string
     */
    protected function buildJsSpreadsheetValueGetter(WidgetLinkCoordinateInterface $coord, bool $filterTargetIsSpreadsheet = false) : string
    {
        $this->validateValueGetterCoordinate($coord);
        $columnName = $coord->getColumnCoordinate();
        // handle rowcount col for ui5 facade
        if ($columnName !== null && mb_strtolower($columnName) === Data::COORDINATE_ROWCOUNT) {
                return $this->buildJsCountRows();
        }
        $col = $coord->findColumn($this->getWidget());
        if ($col === null) {
            throw new WidgetCoordinateUnresolvableError($this->getWidget(), $coord, 'Cannot create a filter for column "' . $columnName . '" in the spreadsheet widget "' . $this->getWidget()->getId() . '": column does not exist!');
        }

        $delimiter = $col->isBoundToAttribute() ? $col->getAttribute()->getValueListDelimiter() : EXF_LIST_SEPARATOR;
        $row = $coord->getRowCoordinate();
        if ($row !== null) {
            if ($coord->isTargetingRowNumber()) {
                $rowsJs = "rows[{$row}] === undefined ? [] : [rows[{$row}]]";
            } elseif ($coord->isTargetingLoadedRows() === true) {
                $rowsJs = 'rows';
            } else {
                $rowsJs = "jqEl.jspreadsheet('getSelectedRows', true).map(function(index){ return rows[index]; }).filter(function(row){ return row !== undefined; })";
            }
            $nameJs = json_encode($col->getDataColumnName(), JSON_THROW_ON_ERROR);
            $valueJs = $coord->isTargetingRowNumber() && ! $coord->hasAggregator()
                ? "(selected[0] === undefined ? '' : (selected[0][{$nameJs}] ?? ''))"
                : $this->buildJsAggregateColumnValues('selected', $col, $coord);
            return <<<JS
(function(jqEl){
    var widget = jqEl[0]?.exfWidget;
    if (! widget || widget.bLoaded !== true) {
        return '';
    }
    var rows = widget.getData() || [];
    var selected = {$rowsJs};
    return {$valueJs};
})({$this->buildJsJqueryElement()})
JS;
        }

        // check if requested data is for filter, or conditionize (disabled if/required if)
        // -> if it is for a self-referencing filter, use value from the current row
        // -> if it is for conditionize, use current value from saved exfwidget row idx
        // otherwise return values from seleted indices

        if ($filterTargetIsSpreadsheet === true){
            // if filter target is the spreadsheet itself, get filter value from current spreadsheet row
            return <<<JS

(function(oWidget){

        if (oWidget && oWidget.bLoaded === true){

            var aAllRows = oWidget.getData(); 
            var aVals = [];

            // skip automatically added empty rows (when adding new rows is allowed)
            if (aAllRows.length === 0 || aAllRows[y] === undefined){
                return "";
            }

            if (aAllRows[y]['{$col->getDataColumnName()}'] === undefined) {
                console.warn('Column {$col->getDataColumnName()} does not exist in the current spreadsheet'); 
            } else {
                aVals.push(aAllRows[y]['{$col->getDataColumnName()}']); 
            }

            return aVals.join('{$delimiter}');
        }

        return '';
})({$this->buildJsJqueryElement()}[0].exfWidget)
JS;
        } else{
            // if filter target is not the spreadsheet itself, get values from selected indices
            // or return data from saved row idx if exfwidget data getter is not null (for disabled if)
            return <<<JS
(function(jqEl){
        const oWidget = jqEl ? jqEl[0]?.exfWidget : undefined;
        if (oWidget === undefined) {
            return null;
        }
        var aAllRows = oWidget.getData() || []; 

        // for disabled if and required-if: use current rowIdx saved in exfwidget 
        if (oWidget && oWidget.bLoaded === true){
            if (oWidget.getValueGetterRow() !== null){
                var iRowIdx = oWidget.getValueGetterRow();

                // skip automatically added empty rows (when adding new rows is allowed)
                if (aAllRows[iRowIdx] === undefined){
                    return "";
                }

                let mValue = aAllRows[iRowIdx]['{$col->getDataColumnName()}'];

                // get current column type
                let iCurrentCol = oWidget.getColumnIndex('{$col->getDataColumnName()}');
                if (iCurrentCol === -1){
                    return "";
                }
                
                let oColModel = oWidget.getColumnModel(iCurrentCol);
                let mParsed = oColModel.parser(mValue);
                var aVals = [];
                aVals.push(mParsed); 
                return aVals.join('{$delimiter}');
            }

            // otherwise: return vals from currently selected rows
            var aSelectedIdxs = jqEl.jspreadsheet('getSelectedRows', true);
            var aVals = [];

            aSelectedIdxs.forEach(function(iRowIdx){
                if (aAllRows.length === 0|| aAllRows[iRowIdx]['{$col->getDataColumnName()}'] === undefined) {
                    console.warn('Data is not loaded yet, or column {$col->getDataColumnName()} does not exist in the current spreadsheet.'); 
                } else {
                    aVals.push(aAllRows[iRowIdx]['{$col->getDataColumnName()}']);
                }
            })

            return aVals.join('{$delimiter}');
        }

        // if spreadsheet is not loaded, return empty
        return "";
        
})({$this->buildJsJqueryElement()})
JS;
        }
    }
    
    protected function hasSelfReference(ConditionalProperty $condProp) : bool
    {
        foreach ($condProp->getConditions() as $condition) {
            $expr = $condition->getValueLeftExpression();
            if ($expr->isReference()) {
                $targetWidget = $expr->getWidgetLink($condProp->getWidget())->getTargetWidget();
                if ($targetWidget === $this->getWidget()) {
                    return true;
                }
            }
        }
        return false;
    }
    
    protected function buildJsColumnRequiredIf(ConditionalProperty $requiredIf, string $oJExcelJs, string $aCellsJs = 'aCells', string $iColIdxJs) : string
    {
        $conditionsJs = '';
        // check for self-references
        $hasSelfReference = $this->hasSelfReference($requiredIf);

        if ($hasSelfReference) {
            $conditionsJs .= <<<JS

                            {$aCellsJs}.forEach(function(domCell, iRowIdx){
                                var oWidget = {$this->buildJsJqueryElement()}[0].exfWidget;
                                var mVal, mValidationResult;
                                // apply required only if cell is empty 
                                // (and also not a checkbox, as they cannot/should not be required)
                                if (domCell.innerHTML.trim() !== ''){
                                    domCell.classList.remove('exf-spreadsheet-invalid', 'required-if');
                                    return;
                                }
                                
                                oWidget.validateCell(domCell, {$iColIdxJs}, iRowIdx, mVal);
                                if (domCell.classList.contains('exf-spreadsheet-invalid')) {
                                    domCell.classList.add('required-if');
                                } else {
                                    domCell.classList.remove('required-if');
                                }
                            });
    JS;
        }

        return $conditionsJs;
    }
    
    protected function buildJsColumnDisabledIf(ConditionalProperty $condProp, string $aCellsJs) {
        $conditionsJs = '';

        // if it is self-referencing, apply conditions per cell
        // otherwise apply to entire column
        if ($this->hasSelfReference($condProp)) {
            $conditionsJs .= <<<JS
                    var oColOpts = oJExcel.options.columns[iColIdx];
                    if (oColOpts !== undefined && oColOpts.type === 'checkbox'){
                        // checkboxes need to be disabled, not set to readonly
                        {$aCellsJs}.forEach(function(domCell, iRowIdx){
                            {$this->buildJsJqueryElement()}[0].exfWidget.setValueGetterRow(iRowIdx);

                            {$this->buildJsConditionalProperty(
                                $condProp,
                                "$(domCell).children('input').prop('disabled', true); ",
                                "$(domCell).children('input').prop('disabled', false);"
                            )}
                            
                            {$this->buildJsJqueryElement()}[0].exfWidget.setValueGetterRow(null);
                        });

                    } else {
                        // other column types can be set to readonly
                        {$aCellsJs}.forEach(function(domCell, iRowIdx){
                            {$this->buildJsJqueryElement()}[0].exfWidget.setValueGetterRow(iRowIdx);

                            {$this->buildJsConditionalProperty(
                                $condProp,
                                "if (oWidget.hasChanged(iColIdx, iRowIdx)) { oWidget.restoreInitValue(iColIdx, iRowIdx); } domCell.classList.add('readonly'); ",
                                "domCell.classList.remove('readonly');"
                            )}

                            {$this->buildJsJqueryElement()}[0].exfWidget.setValueGetterRow(null);
                        });
                    }
                    
JS;

        } else {
            // If no self-ref
            $conditionsJs .= $this->buildJsConditionalProperty(
                $condProp,
                "{$aCellsJs}.forEach(function(domCell, iRowIdx){
                            if (oWidget.hasChanged(iColIdx, iRowIdx)) {
                                oWidget.restoreInitValue(iColIdx, iRowIdx); 
                            }
                            domCell.classList.add('readonly');
                        });",
                "{$aCellsJs}.forEach(function(domCell){domCell.classList.remove('readonly')});"
            );
        }
        
        return $conditionsJs;
    }

    /**
     * Builds the JavaScript that applies a hidden_if condition to an entire spreadsheet column.
     *
     * @param ConditionalProperty $condProp
     * @param int $colIdx
     * @return string
     */
    protected function buildJsColumnHiddenIf(ConditionalProperty $condProp, int $colIdx) : string
    {
        return $this->buildJsConditionalProperty(
            $condProp,
            "if (this.hiddenByCondition !== true) {
                oJExcel.hideColumn(iColIdx);
                this.hiddenByCondition = true;
            }",
            "if (this.hiddenByCondition !== false) {
                oJExcel.showColumn(iColIdx);
                this.hiddenByCondition = false;
            }"
        );
    }

    /**
     * @return string
     */
    protected function buildJsCountRows() : string
    {
        return "{$this->buildJsJqueryElement()}[0].exfWidget.getDataLastLoaded().length";
    }
    
    /**
     * 
     * @param string $elementJs
     * @return string
     */
    protected function buildJsResetSelection(string $elementJs) : string
    {
        return "$elementJs.data('_exfSelection', {x1: null, y1: null, x2: null, y2: null})";
    }
    
    private function buildJsFilterPropertyValue(ExpressionInterface $expr, WidgetInterface $cellWidget = null) : string
    {
        switch (true) {
            case $expr->isReference() === true:
                $link = $expr->getWidgetLink($cellWidget);
                if ($linked_element = $this->getFacade()->getElement($link->getTargetWidget())) {

                    // check if current spreadsheet is filter target to enable live relations
                    $targetWidget = $expr->getWidgetLink($cellWidget)->getTargetWidget()->getId(); 
                    $isTargetWidget = ($targetWidget === $this->getWidget()->getId(true)) ? true : false;

                    $valueJs = $isTargetWidget
                        ? $this->buildJsSpreadsheetValueGetter(WidgetLinkFactory::createCoordinateFromAnything($link->getTargetCoordinate()), true)
                        : $linked_element->buildJsValueGetter($link->getTargetCoordinate());
                }
                break;
            case $expr->isFormula() === false && $expr->isMetaAttribute() === false:
                $valueJs = "'" . str_replace('"', '\"', $expr->toString()) . "'";
                break;
            default:
                throw new WidgetConfigurationError($this->getWidget(), 'Cannot use expression "' . $expr->toString() . '" in the filter value: only scalar values and widget links supported!');
        }
        
        return $valueJs;
    }
    
    /**
     * @return void
     */
    protected function registerConditionalPropertiesOfColumns() 
    {
        foreach ($this->getWidget()->getColumns() as $col) {
            $conditionalProperties = [$col->getDisabledIf()];
            if ($col->isHidden() === false) {
                $conditionalProperties[] = $col->getHiddenIf();
            }
            foreach ($conditionalProperties as $condProp) {
                if ($condProp === null) {
                    continue;
                }
                $this->registerConditionalPropertyUpdaterOnLinkedElements(
                    $condProp,
                    "{$this->buildJsJqueryElement()}[0].exfWidget.refreshConditionalProperties()",
                    "{$this->buildJsJqueryElement()}[0].exfWidget.refreshConditionalProperties()"
                );
            }
        }
    }
    
    /**
     * Validates all rows of the spreadsheet and returns TRUE if there are no invalid cells.
     * 
     * {@inheritDoc}
     * @see \exface\Core\Facades\AbstractAjaxFacade\Elements\AbstractJqueryElement::buildJsValidator()
     */
    public function buildJsValidator(?string $valJs = null) : string
    {
        return $this->buildJsValidatorForRows('undefined');
    }
    
    /**
     * Validates only the rows, that the given action will receive (e.g. only selected rows).
     * 
     * {@inheritDoc}
     * @see \exface\Core\Facades\AbstractAjaxFacade\Elements\AbstractJqueryElement::buildJsValidatorForAction()
     */
    public function buildJsValidatorForAction(?ActionInterface $action = null) : string
    {
        return $this->buildJsValidatorForRows($this->buildJsRowIdxsToValidate($action));
    }
    
    /**
     * Builds the validator JS for the given rows: it validates them and returns TRUE if none is invalid.
     * 
     * Rows with invalid cells outside of the given rows do not make the result FALSE. 
     * 
     * @param string $rowIdxsJs JS expression with row indexes or `undefined` for all rows (needs `oWidget`)
     * @return string
     */
    protected function buildJsValidatorForRows(string $rowIdxsJs) : string
    {
        // Make sure to avoid errors if JExcel is not (yet) initialized in the DOM
        // This might happen for example if it is placed inside a (temporary) invisible
        // dev.
        $required = $this->getWidget() instanceof iCanBeRequired ? $this->getWidget()->isRequired() : false;
        $bRequiredJs = $required ? 'true' : 'false';
        return <<<JS
        
(function(jqExcel) {
    var bRequired = $bRequiredJs;
    if (jqExcel.length === 0) {
        return bRequired ? false : true;
    }
    var oWidget = jqExcel[0].exfWidget;
    var aRowIdxs = {$rowIdxsJs};
    oWidget.validateAll(aRowIdxs);
    return ! oWidget.hasInvalidCells(aRowIdxs);
})({$this->buildJsJqueryElement()})

JS;
    }
    
    /**
     * Validates all rows and highlights the invalid cells - without showing a message.
     * 
     * {@inheritDoc}
     * @see \exface\Core\Facades\AbstractAjaxFacade\Elements\AbstractJqueryElement::buildJsValidationError()
     */
    public function buildJsValidationError()
    {
        return $this->buildJsValidationErrorForRows('undefined');
    }
    
    /**
     * Builds the JS to validate the given rows and highlight their invalid cells.
     * 
     * @param string $rowIdxsJs JS expression with row indexes or `undefined` for all rows (needs `oWidget`)
     * @return string
     */
    protected function buildJsValidationErrorForRows(string $rowIdxsJs) : string
    {
        $required = $this->getWidget() instanceof iCanBeRequired ? $this->getWidget()->isRequired() : false;
        $bRequiredJs = $required ? 'true' : 'false';
        return <<<JS

(function(jqExcel) {
    var bRequired = $bRequiredJs;
    if (jqExcel.length === 0) {
        return bRequired ? false : true;
    }
    var oWidget = jqExcel[0].exfWidget;
    oWidget.validateAll({$rowIdxsJs});
})({$this->buildJsJqueryElement()})

JS;
    }
    
    /**
     * Shows an error message in addition to highlighting invalid cells.
     * 
     * Used when a button is placed directly at the spreadsheet. Buttons of a surrounding container
     * (e.g. a dialog) show the message of the container and only highlight the cells via 
     * buildJsValidationError() - this avoids duplicate messages.
     * 
     * {@inheritDoc}
     * @see \exface\Core\Facades\AbstractAjaxFacade\Elements\AbstractJqueryElement::buildJsValidationErrorOnTrigger()
     */
    public function buildJsValidationErrorOnTrigger(?ActionInterface $action = null)
    {
        $message = $this->escapeString($this->getWorkbench()->getCoreApp()->getTranslator()->translate('WIDGET.DATASPREADSHEET.VALIDATION_FAILED'));
        return $this->buildJsValidationErrorForRows($this->buildJsRowIdxsToValidate($action)) . ';' . $this->buildJsShowMessageError($message);
    }
    
    protected function buildJsCheckHidden(string $jqElement) : string
    {
        return "($jqElement.parents().filter(':visible').length !== $jqElement.parents().length)";
    }
    
    /**
     *
     * @return string
     */
    protected function buildJsEmpty() : string
    {
        return $this->buildJsDataSetter('[]');
    }
    
    /**
     * Return a JS snippet to call a widget function if that function is supported this trait and NULL otherwise.
     * 
     * In classes, that use this trait, you can include this method like this:
     * 
     * ```
     * public function buildJsCallFunction(string $functionName = null, array $parameters = [], ?string $jsRequestData = null) : string
     * {
     *     if (null !== $js = $this->buildJsCallFunctionOfJExcel($functionName, $parameters)) {
     *         return $js;
     *     }
     *     return parent::buildJsCallFunction($functionName, $parameters);
     * }
     * 
     * ```
     * 
     * @param string $functionName
     * @param array $parameters
     * @return string|null
     */
    protected function buildJsCallFunctionOfJExcel(string $functionName = null, array $parameters = [], ?string $jsRequestData = null) : ?string
    {
        switch (true) {
            case $functionName === DataTable::FUNCTION_EMPTY:
                return "setTimeout(function(){ {$this->buildJsEmpty()} }, 0);";
        }
        return null;
    }
    
    public function buildJsSetDisabled(bool $trueOrFalse) : string
    {
        $disableJs = $trueOrFalse ? 'true' : 'false';
        return <<<JS
        
        (function(jqEl, bDisable){
            if (jqEl.length === 0) {
                return;
            }
            jqEl[0].exfWidget.setDisabled($disableJs);
        })({$this->buildJsJqueryElement()}, $disableJs);

JS;
    }
    
    protected function addOnInitScript(string $js) : self
    {
        $this->onInitScripts[] = $js;
        return $this;
    }
    
    protected function buildJsOnInitScript() : string
    {
        $scripts = array_unique($this->onInitScripts);
        return implode("\n", $scripts);
    }

        /**
     * Reflect server-side sorting without reordering rows or creating edit history.
     */
    protected function buildJsJExcelSortIndicators(string $jExcelJs) : string
    {
        $sorters = [];
        foreach ($this->getWidget()->getSorters() as $sorter) {
            $sorters[$sorter->getProperty('attribute_alias')] =
                strtoupper($sorter->getProperty('direction') ?? '') === SortingDirectionsDataType::DESC
                    ? 'arrow-up'
                    : 'arrow-down';
        }
        $classes = [];
        foreach ($this->getWidget()->getColumns() as $column) {
            $classes[] = $sorters[$column->getAttributeAlias()] ?? null;
        }
        $classesJs = json_encode($classes);
        return <<<JS
    (function(oJExcel) {
        var aSortClasses = {$classesJs};
        oJExcel.headers.forEach(function(oHeader, iCol) {
            oHeader.classList.remove('arrow-up', 'arrow-down');
            if (aSortClasses[iCol] !== null && aSortClasses[iCol] !== undefined) {
                oHeader.classList.add(aSortClasses[iCol]);
            }
        });
    })({$jExcelJs});
JS;
    }

}