<?php
namespace exface\Core\Widgets;

use exface\Core\Interfaces\Widgets\iConfigureWidgets;
use exface\Core\Interfaces\Widgets\iFillEntireContainer;
use exface\Core\Interfaces\Widgets\iTakeInputAsDataSubsheet;
use exface\Core\Widgets\Traits\EditableTableTrait;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\Interfaces\Model\ExpressionInterface;
use exface\Core\Factories\ExpressionFactory;
use exface\Core\Exceptions\Widgets\WidgetConfigurationError;
use exface\Core\Widgets\Parts\DataSpreadSheetFooter;
use exface\Core\Widgets\Traits\DataTableTrait;
use exface\Core\Interfaces\Widgets\iContainOtherWidgets;
use exface\Core\Interfaces\Widgets\iCanWrapText;
use exface\Core\DataTypes\SortingDirectionsDataType;
use exface\Core\Interfaces\Widgets\iCanEditData;
use exface\Core\Interfaces\WidgetInterface;
use exface\Core\Interfaces\DataSheets\DataSheetInterface;
use exface\Core\Interfaces\Actions\iJoinTaskData;
use exface\Core\Facades\AbstractAjaxFacade\AbstractAjaxFacade;

/**
 * An Excel-like table with editable cells.
 * 
 * The spreadsheet is very handy for editing multiple rows of data. Depending on the facade used,
 * it will have Excel-like features like autofill, formulas, etc.
 * 
 * An editor widget can be defined for every column. If no editor is explicitly defined, the default
 * editor for the attribute will be used - similarly to a DataTable with editable columns.
 * 
 * In contrast to a `DataTable`, it does not offer row grouping, row details, etc. - it's focus
 * is comfortable editing of flat tabular data. Also, the `DataSpreadSheet` has different default
 * settings:
 * 
 * - `editable` is `true` by default
 * - `paginate` is `false` by default 
 * 
 * It is possible to save row numbers of the spreadsheet in an attribute using `row_number_attribute_alias`. 
 * This is important if the user should be able to insert new rows between existing ones or sort
 * rows. However, if this feature is used, you should be careful with filtering and sorting - each
 * time the data is saved, the row-number-attribute will be overwritten with the current row number
 * in the sheet!
 * 
 * @author Andrej Kabachnik
 * 
 * @method \exface\Core\Widgets\DataConfigurator getConfiguratorWidget()
 */
class DataSpreadSheet extends Data implements iFillEntireContainer, iTakeInputAsDataSubsheet, iCanEditData, iCanWrapText
{
    use EditableTableTrait;
    use DataTableTrait;
    
    private $defaultRow = null;
    
    private $allowToAddRows = null;
    
    private $allowToDeleteRows = null;
    
    private $allowToDragRows = null;
    
    private $allowEmptyRows = false;
    
    private $rowNumberAttributeAlias = null;
    
    private $rowNumberColumn = null;

    private ?array $rowKeyAttributeAliases = null;

    private $doNotValidateDynamically = false;

    private bool $nowrapCaptions = true;
    private bool $auto_column_width = false;
    
    private ?bool $allowFilteringLoadedData = null;
    private ?bool $allowSortingLoadedData = null;

    /**
     * Configures the scalar selector used to edit a child collection in a cell.
     * 
     * {@inheritDoc}
     * @see \exface\Core\Widgets\Data::configureColumn()
     */
    public function configureColumn(DataColumn $column) : void
    {
        parent::configureColumn($column);
        if (! $column->isSubsheetColumn()) {
            return;
        }
        // A child collection is not a scalar attribute for parent-level filtering or sorting.
        $column->setFilterable(false);
        $column->setSortable(false);
        $defaultName = \exface\Core\CommonLogic\DataSheets\DataColumn::sanitizeColumnName($column->getAttributeAlias());
        // Use a virtual cell name unless the column already has a custom binding name.
        if ($column->getDataColumnName() === $defaultName) {
            $column->setDataColumnName('__subsheet_' . \exface\Core\CommonLogic\DataSheets\DataColumn::sanitizeColumnName(
                $column->getSubsheetRelationAlias() . '__' . $column->getAttributeAlias()
            ));
        }
    }

    /**
     * Applies collection-level defaults to child selector editors.
     * 
     * {@inheritDoc}
     * @see \exface\Core\Widgets\Data::createColumnCellWidget()
     */
    public function createColumnCellWidget(DataColumn $column, UxonObject $uxon, ?string $fallbackWidgetType = null) : WidgetInterface
    {
        if (! $column->isSubsheetColumn()) {
            return parent::createColumnCellWidget($column, $uxon, $fallbackWidgetType);
        }
        $uxon = $uxon->copy();
        // A required foreign key within a child row does not make the collection required.
        if (! $uxon->hasProperty('required')) {
            $uxon->setProperty('required', false);
        }
        // The editor binds to the child; its relation attribute supplies the suggestion object.
        if ($uxon->hasProperty('object_alias')
            && $uxon->getProperty('object_alias') !== $column->getMetaObject()->getAliasWithNamespace()) {
            throw new WidgetConfigurationError($column, 'A spreadsheet subsheet cell_widget must inherit the child object. Remove cell_widget.object_alias; the relation attribute determines the dropdown suggestion object.');
        }
        $cell = parent::createColumnCellWidget($column, $uxon, $fallbackWidgetType);
        if ($cell instanceof InputSelect && ! $uxon->hasProperty('multi_select')) {
            $cell->setMultiSelect(true);
        }
        return $cell;
    }

    /**
     * Keeps parent identity available for retaining child UIDs after sorting or reordering.
     * 
     * {@inheritDoc}
     * @see \exface\Core\Widgets\Data::prepareDataSheetToRead()
     */
    public function prepareDataSheetToRead(DataSheetInterface $data_sheet = null)
    {
        $data_sheet = parent::prepareDataSheetToRead($data_sheet);
        if ($data_sheet->getMetaObject()->is($this->getMetaObject())) {
            foreach ($this->getColumns() as $column) {
                if ($column->isSubsheetColumn()) {
                    $data_sheet->getColumns()->addFromUidAttribute();
                    break;
                }
            }
        }
        return $data_sheet;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Widgets\AbstractWidget::init()
     */
    protected function init()
    {
        parent::init();
        $this->setPaginate(false);
        $this->setEditable(true);
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Widgets\AbstractWidget::getWidth()
     */
    public function getWidth()
    {
        if (parent::getWidth()->isUndefined()) {
            $this->setWidth('max');
        }
        return parent::getWidth();
    }
    
    /**
     *
     * {@inheritdoc}
     *
     * @see \exface\Core\Interfaces\Widgets\iFillEntireContainer::getAlternativeContainerForOrphanedSiblings()
     */
    public function getAlternativeContainerForOrphanedSiblings() : ?iContainOtherWidgets
    {
        return null;
    }
    
    /**
     *
     * @return array
     */
    public function getDefaultRow() : array
    {
        foreach ($this->defaultRow as $alias => $expr) {
            if (! $expr instanceof ExpressionInterface) {
                $col = $this->getColumnByAttributeAlias($alias);
                if (! $col) {
                    throw new WidgetConfigurationError('Cannot use "' . $expr . '" as key in the default row of ' . $this->getWidgetType() . ': it does not match the attribute_alias of any existing column!');
                }
                $expression = ExpressionFactory::createForObject($this->getMetaObject(), $expr);
                $this->defaultRow[$col->getDataColumnName()] = $expression;
            }
        }
        return $this->defaultRow;
    }
    
    /**
     * Make empty spreadsheets autocreate a first row from given column values.
     * 
     * This property takes key-value-pairs as a UXON object with `attribute_alias`
     * of the column to fill for keys and expressions for values: formulas, widget 
     * links, numbers, quoted strings or other attribute aliases.
     * 
     * Here is an example for a spreadsheet over an object with `date` and 'qty'
     * among it's attributes.
     * 
     * ```
     * "default_row": {
     *  "date": "=NOW()",
     *  "qty": 1 
     * }
     * 
     * ```
     * 
     * @uxon-property default_row
     * @uxon-type {metamodel:attribute => metamodel:expression}
     * @uxon-template {"// attribute alias": "// =formula, another attribute alias, number or quoted string"}
     * 
     * @param array $uxon
     * @return DataSpreadSheet
     */
    public function setDefaultRow(UxonObject $uxon) : DataSpreadSheet
    {
        $this->defaultRow = $uxon->toArray();
        return $this;
    }
    
    public function hasDefaultRow() : bool
    {
        return $this->defaultRow !== null;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Widgets\Data::getFooterWidgetPartClass()
     */
    public function getFooterWidgetPartClass() : string
    {
        return '\\' . DataSpreadSheetFooter::class;
    }
    
    /**
     *
     * @return bool
     */
    public function getAllowToAddRows() : bool
    {
        return $this->allowToAddRows ?? $this->isEditable();
    }
    
    /**
     * Set to FALSE to disable adding new rows.
     * 
     * @uxon-property allow_to_add_rows
     * @uxon-type boolean
     * @uxon-default true
     * 
     * @param bool $value
     * @return DataSpreadSheet
     */
    public function setAllowToAddRows(bool $value) : DataSpreadSheet
    {
        $this->allowToAddRows = $value;
        return $this;
    }
    
    
    /**
     *
     * @return bool
     */
    public function getAllowToDeleteRows() : bool
    {
        return $this->allowToDeleteRows ?? $this->isEditable();
    }
    
    /**
     *
     * Set to FALSE to disable deleting rows.
     * 
     * @uxon-property allow_to_delete_rows
     * @uxon-type boolean
     * @uxon-default true
     * 
     * @param bool $value
     * @return DataSpreadSheet
     */
    public function setAllowToDeleteRows(bool $value) : DataSpreadSheet
    {
        $this->allowToDeleteRows = $value;
        return $this;
    }
    
    /**
     * 
     * @return bool
     */
    public function getAllowToDragRows() : bool
    {
        return $this->allowToDragRows ?? $this->hasRowNumberAttribute();
    }
    
    /**
     * Set to TRUE to allow reordering rows by drag and drop.
     * 
     * Draggin rows is enabled automatically once a `row_number_attribute_alias` is set. You
     * can disable it manually in this case.
     * 
     * Should dragging rows be enabled without `row_number_attribute_alias`, make sure the
     * order of rows is stored in some other way - otherwise the position of a dragged row
     * will not be saved and will be restored after the data has been read again.
     * 
     * @uxon-property allow_to_drag_rows
     * @uxon-type boolean
     * 
     * @param bool $value
     * @return DataSpreadSheet
     */
    public function setAllowToDragRows(bool $value) : DataSpreadSheet
    {
        $this->allowToDragRows = $value;
        return $this;
    }
    
    /**
     * 
     * @return bool
     */
    public function getAllowEmptyRows() : bool
    {
        return $this->allowEmptyRows;
    }
    
    /**
     * Set to TRUE to include empty rows in action data
     * 
     * By default, visually empty rows (= empty except for hidden columns) are ignored and
     * not treated as part of the data passed to actions.
     * 
     * @uxon-property allow_empty_rows
     * @uxon-type boolean
     * @uxon-default false
     * 
     * @param bool $value
     * @return DataSpreadSheet
     */
    public function setAllowEmptyRows(bool $value) : DataSpreadSheet
    {
        $this->allowEmptyRows = $value;
        return $this;
    }
    
    /**
     * Save row numbers to an attribute.
     * 
     * This option binds the row number column of the spreadsheet (the one a the very left) to an
     * attribute. This will result in row numbers being saved to the data source. This is very
     * usefull for all sorts of child-objets, that need to be explicitly ordererd (i.e. by
     * drag and drop) - e.g. tasks in a project or similar.
     * 
     * NOTE: this will automatically add a sorter over this attribute if no sorters are explicitly
     * defined for the widget. However, if sorters are manually set, they should take care of
     * the proper sorting of row numbers!
     * 
     * @uxon-property row_number_attribute_alias
     * @uxon-type metamodel:attribute
     * 
     * @param string $value
     * @return DataSpreadSheet
     */
    public function setRowNumberAttributeAlias(string $value) : DataSpreadSheet
    {
        if (! $col = $this->getColumnByAttributeAlias($value)) {
            $col = $this->createColumnFromAttribute($this->getMetaObject()->getAttribute($value), null, true);
            $this->addColumn($col);
        }
        $this->rowNumberAttributeAlias = $value;
        $this->rowNumberColumn = $col;
        return $this;
    }

    /**
     * Columns, that identify a row - needed to keep unsaved changes while refreshing.
     * 
     * When an editable spreadsheet with unsaved changes is refreshed, it sends its rows to the server.
     * A `ReadData` join with `join_data_sheet: "[#~task:prefill#]"` can merge them into the new data.
     * Afterwards, the spreadsheet uses these columns to find its changed rows in the new data. This
     * keeps the changed cells marked, so `input_rows: "changed"` of a save button still works.
     * 
     * Use the same attributes as the `join_on_columns` of that join and add them as columns to the
     * spreadsheet (they may be hidden). Use raw relation keys, not labels.
     * 
     * If not set, the left keys of the `join_on_columns` of that join are used if all of them are
     * columns of the spreadsheet. Otherwise the UID column is used. Template rows without a UID cannot 
     * be identified this way: if such a row is changed and refreshed, an error is shown.
     * 
     * ```json
     * {
     *   "widget_type": "DataSpreadSheet",
     *   "object_alias": "my.App.PLANNED_EVENT",
     *   "row_key_attribute_aliases": ["REPORT", "TASK"],
     *   "lazy_loading_action": {
     *     "alias": "exface.Core.ReadData",
     *     "joins": [
     *       {
     *         "join": "left",
     *         "join_data_sheet": "[#~task:prefill#]",
     *         "join_on_columns": [
     *           {"left": "REPORT", "right": "REPORT"},
     *           {"left": "TASK", "right": "TASK"}
     *         ],
     *         "join_data_sheet_mapper": {
     *           "from_object_alias": "my.App.PLANNED_EVENT",
     *           "to_object_alias": "my.App.PLANNED_EVENT",
     *           "inherit_columns": false,
     *           "column_to_column_mappings": [
     *             {"from": "COMMENT", "to": "COMMENT"}
     *           ]
     *         }
     *       }
     *     ]
     *   },
     *   "columns": [
     *     {"attribute_alias": "REPORT", "hidden": true},
     *     {"attribute_alias": "TASK", "hidden": true},
     *     {"attribute_alias": "COMMENT"}
     *   ]
     * }
     * 
     * ```
     * 
     * @uxon-property row_key_attribute_aliases
     * @uxon-type metamodel:attribute[]
     * @uxon-template [""]
     * 
     * @param UxonObject|string[] $value
     * @return DataSpreadSheet
     */
    public function setRowKeyAttributeAliases($value) : DataSpreadSheet
    {
        $this->rowKeyAttributeAliases = $value instanceof UxonObject ? $value->toArray() : $value;
        return $this;
    }

    /**
     * Returns the columns, that identify a row.
     * 
     * Uses `row_key_attribute_aliases` if set. Otherwise the left keys of the user input join of the
     * lazy loading action (`join_data_sheet: "[#~task:prefill#]"`) if all of them are columns. Falls back 
     * to the UID column. Returns an empty array if neither is available.
     * 
     * @throws WidgetConfigurationError if a configured attribute is not a column of the spreadsheet
     * @return DataColumn[]
     */
    public function getRowKeyColumns() : array
    {
        if ($this->rowKeyAttributeAliases === null) {
            if ($cols = $this->findUserInputJoinKeyColumns()) {
                return $cols;
            }
            return $this->hasUidColumn() ? [$this->getUidColumn()] : [];
        }
        $cols = [];
        foreach ($this->rowKeyAttributeAliases as $alias) {
            if (! $col = $this->getColumnByAttributeAlias($alias)) {
                throw new WidgetConfigurationError($this, 'Invalid row_key_attribute_aliases: "' . $alias . '" is not a column of the spreadsheet. Add it as a (hidden) column.');
            }
            $cols[] = $col;
        }
        return $cols;
    }

    /**
     * Returns TRUE if unsaved changes survive a refresh of the data from the server
     * 
     * This is the case if the lazy loading action merges user input sent as `prefill` - e.g. a `ReadData`
     * with a join with `join_data_sheet: "[#~task:prefill#]"`. Containers like dialogs may refresh
     * in this case even if the spreadsheet has unsaved changes.
     * 
     * @return bool
     */
    public function isUserInputKeptOnRefresh() : bool
    {
        $action = $this->getLazyLoadingAction();
        return $action instanceof iJoinTaskData && $action->isJoiningTaskData(AbstractAjaxFacade::REQUEST_PARAM_PREFILL_DATA);
    }

    /**
     * Returns the columns for the left keys of the user input join of the lazy loading action
     * 
     * Returns an empty array if there is no such join or one of its keys is not a column of the spreadsheet.
     * 
     * @return DataColumn[]
     */
    protected function findUserInputJoinKeyColumns() : array
    {
        $action = $this->getLazyLoadingAction();
        if (! $action instanceof iJoinTaskData) {
            return [];
        }
        $cols = [];
        foreach ($action->getJoinKeysForTaskData(AbstractAjaxFacade::REQUEST_PARAM_PREFILL_DATA) as $key) {
            if (! $col = ($this->getColumnByAttributeAlias($key) ?? $this->getColumnByDataColumnName($key))) {
                return [];
            }
            $cols[] = $col;
        }
        return $cols;
    }

    /**
     * [EXPERIMENTAL] Set TRUE to disable validation at runtime. The data will only be validated when the DataGetter is called, for example, before an action is performed with the data.
     * This might help with performance when working with large spreadsheets.
     * 
     * @uxon-property do_not_validate_dynamically
     * @uxon-type boolean
     * @uxon-default false
     * 
     * @param bool $value
     * @return DataSpreadSheet
     */
    public function setDoNotValidateDynamically(bool $value) : DataSpreadSheet
    {
        $this->doNotValidateDynamically = $value;
        return $this;
    }

    /**
     * @return bool
     */
    public function getDoNotValidateDynamically() : bool
    {
        return $this->doNotValidateDynamically;
    }

    /**
     * Set to FALSE to allow caption text to wrap in column headers. Default is TRUE, which means text will have an overflow with ellipsis (...)
     * 
     * @uxon-property nowrap_captions
     * @uxon-type boolean
     * @uxon-default true
     * 
     * @param bool $value
     * @return DataSpreadSheet
     */
    public function setNowrapCaptions(bool $value) : DataSpreadSheet
    {
        $this->nowrapCaptions = $value;
        return $this;
    }

    /**
     * @return bool
     */
    public function getNowrapCaptions() : bool
    {
        return $this->nowrapCaptions;
    }
    
    /**
     * Set to TRUE to automatically adjust column widths to fit content. This might make the spreadsheet extend horizontally, and enable horizontal scrolling.
     * 
     * Might be used in combination with nowrap:false, to also allow text wrap within the columns.
     * 
    * @uxon-property auto_column_width
     * @uxon-type boolean
     * @uxon-default false
     * 
     * @param bool $value
     * @return DataSpreadSheet
     */
    public function setAutoColumnWidth(bool $value) : DataSpreadSheet
    {
        $this->auto_column_width = $value;
        return $this;
    }

    /**
     * @return bool
     */
    public function getAutoColumnWidth() : bool
    {
        return $this->auto_column_width;
    }
    
    /**
     * 
     * @return DataColumn|NULL
     */
    public function getRowNumberColumn() : ?DataColumn
    {
        return $this->rowNumberColumn;
    }
    
    /**
     * 
     * @return bool
     */
    public function hasRowNumberAttribute() : bool
    {
        return $this->rowNumberAttributeAlias !== null;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Widgets\Data::getSorters()
     */
    public function getSorters() : array 
    {
        $sorters = parent::getSorters();
        // Sort over the row number attribute if applicable
        if (empty($sorters) && $this->rowNumberAttributeAlias !== null) {
            $sorters[] = new UxonObject([
                'attribute_alias' => $this->rowNumberAttributeAlias,
                'direction' => SortingDirectionsDataType::ASC
            ]);
        }
        return $sorters;
    }

    /**
     * @return bool
     */
    public function getAllowFilteringLoadedData() : bool
    {
        return $this->allowFilteringLoadedData ?? $this->willLoadAllData();
    }

    /**
     * Set to TRUE or FALSE to explicitly control if filtering loaded data via column headers is allowed or not
     * 
     * By default, filtering and sorting loaded data is allowed if we can safely assume, that all data for this
     * widget was already loaded - that is, if there is no pagination, not additional filters the user can set, etc.
     * 
     * @uxon-property allow_filtering_loaded_data
     * @uxon-type boolean
     * 
     * @param bool $value
     * @return $this
     */
    public function setAllowFilteringLoadedData(bool $value) : DataSpreadSheet
    {
        $this->allowFilteringLoadedData = $value;
        return $this;
    }

    /**
     * @return bool
     */
    public function getAllowSortingLoadedData() : bool
    {
        return $this->allowSortingLoadedData ?? $this->willLoadAllData();
    }

    /**
     * Set to TRUE or FALSE to explicitly control if sorting loaded data via column headers is allowed or not
     * 
     * By default, filtering and sorting loaded data is allowed if we can safely assume, that all data for this
     * widget was already loaded - that is, if there is no pagination, not additional filters the user can set, etc.
     * 
     * @uxon-property allow_sorting_loaded_data
     * @uxon-type boolean
     *
     * @param bool $value
     * @return $this
     */
    public function setAllowSortingLoadedData(bool $value) : DataSpreadSheet
    {
        $this->allowSortingLoadedData = $value;
        return $this;
    }

    /**
     * Returns TRUE if the widget will have all available data loaded at once
     * 
     * It is important to know if the user is able to request more data from the server - e.g. via filtering,
     * pagination or similar. If not, we can assume, that we have all data available for the current use case
     * at hand, so we can safely work with it in the front-end - filter it, sort it, etc.
     * 
     * @return bool
     */
    public function willLoadAllData() : bool
    {
        return ! $this->isPaged()
            && ! $this->hasRowNumberAttribute()
            && $this->getConfiguratorWidget()->getFilterTab()->countWidgetsVisible() === 0;
    }

    /**
     * Returns TRUE if data of the spreadsheet can safely replace all data matching its filters
     * 
     * Actions replacing data by filters (see `iReplaceData`) delete every row matching the filters, that
     * is not part of the spreadsheet anymore. This is only safe if the spreadsheet always shows all of these
     * rows: it must not be paged and the user must not be able to change filters without the data being
     * reloaded - i.e. there must not be visible filters.
     * 
     * This is intentionally separate from `willLoadAllData()`: that method also requires the absence of a row
     * number attribute, which matters for filtering and sorting the loaded data in the browser, but not for the
     * question, whether all rows were loaded.
     * 
     * @return bool
     */
    public function isReplacingDataByFiltersSafe() : bool
    {
        return ! $this->isPaged()
            && $this->getConfiguratorWidget()->getFilterTab()->countWidgetsVisible() === 0;
    }
}