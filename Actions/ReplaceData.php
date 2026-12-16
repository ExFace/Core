<?php
namespace exface\Core\Actions;

use exface\Core\CommonLogic\UxonObject;
use exface\Core\DataTypes\ComparatorDataType;
use exface\Core\Exceptions\Actions\ActionConfigurationError;
use exface\Core\Exceptions\Actions\ActionInputError;
use exface\Core\Exceptions\Actions\ActionRuntimeError;
use exface\Core\Exceptions\DataTypes\DataTypeCastingError;
use exface\Core\Exceptions\DataTypes\DataTypeValidationError;
use exface\Core\Exceptions\Widgets\WidgetConfigurationError;
use exface\Core\Factories\ResultFactory;
use exface\Core\Interfaces\Actions\iReplaceData;
use exface\Core\Interfaces\DataSheets\DataSheetInterface;
use exface\Core\Interfaces\DataSources\DataTransactionInterface;
use exface\Core\Interfaces\Debug\LogBookInterface;
use exface\Core\Interfaces\Log\LoggerInterface;
use exface\Core\Interfaces\Model\ConditionInterface;
use exface\Core\Interfaces\Model\MetaAttributeInterface;
use exface\Core\Interfaces\Model\MetaObjectInterface;
use exface\Core\Interfaces\Tasks\ResultInterface;
use exface\Core\Interfaces\Tasks\TaskInterface;
use exface\Core\Interfaces\WidgetInterface;
use exface\Core\Interfaces\Widgets\iUseInputWidget;
use exface\Core\Widgets\DataButton;
use exface\Core\Widgets\DataSpreadSheet;

/**
 * Saves all rows of the input data and deletes rows, that match its filters, but are not there anymore.
 * 
 * Use this action for a save-button of a `DataSpreadSheet` if users should be able to delete rows
 * in the spreadsheet: when the button is pressed, rows removed by the user will also be deleted in 
 * the data source. In contrast to that, `exface.Core.SaveData` only creates or updates the rows 
 * it receives, so removed rows reappear after the next refresh.
 * 
 * This is the same logic, that is applied to data of a spreadsheet, that is saved as a subsheet of
 * its parent object (e.g. order positions in an order editor). `ReplaceData` makes it available for
 * spreadsheets, that are saved on their own.
 * 
 * ## How it works
 * 
 * The spreadsheet sends all its rows together with its filters. The action will
 * 
 * 1. read the UIDs of all rows matching the filters from the data source,
 * 2. delete those rows, that are not part of the input data anymore,
 * 3. update existing rows and create new ones.
 * 
 * If the spreadsheet is empty, all rows matching the filters are deleted.
 * 
 * ## Requirements and safety measures
 * 
 * - **Supported widgets:** when the action is used in a button, the input widget of that button must be
 * a `DataSpreadSheet`. Other widgets like tables are not supported, even if they show all data: only the 
 * spreadsheet sends its filters together with all rows, and deleting rows in the UI (and saving them later) is
 * only possible in spreadsheets. In a `DataTable`, a delete button removes rows in the data source immediately. 
 * If the action is not used in a button (e.g. in a scheduler or on the command line), there is no widget 
 * to check - the input data must contain the filters then.
 * - The input data must have filters with values. Without filters, the action will throw an error (message code
 * `8M4KQ2D`: the data widget was not loaded before saving, nothing was saved or deleted - reload and try again)
 * as it would otherwise delete all data of the object. **`require_filter_attributes` is required:** it lists
 * the attributes, that must always be filtered - e.g. the relation to the parent object. The action will not run 
 * without it. These required filters must use the comparator `==` (exact match) - otherwise the action will 
 * throw an error too.
 * - Rows need their UID to be recognized as existing rows: the UID is a system attribute and thus part of the 
 * data a spreadsheet passes to actions. Rows without a UID are created as new rows.
 * - The spreadsheet must show all data matching its filters. It must not be paged and must not have
 * visible filters - otherwise rows, that were never loaded, would be deleted. The button must pass all rows 
 * (`input_rows: all` or `auto`). This is checked when the page is rendered and again every time the action is performed.
 * - The filters are the **current** values of the filters of the spreadsheet at the time of saving - they are not
 * remembered when the data is loaded. If a filter changes after loading without the spreadsheet being reloaded 
 * (e.g. a hidden filter linked to another widget), the rows shown and the filters sent to the server do not match 
 * anymore. Then, rows matching the new filters would be replaced, even if the user never saw them. Make sure, 
 * filters of the spreadsheet only change together with a reload - e.g. via `apply_on_change` of the filter.
 * - Rows without a value for an attribute from `require_filter_attributes` get the value of that filter
 * automatically - e.g. the relation to the parent object. Thus, the spreadsheet does not need a column
 * for it. Existing values are not overwritten. Other filters do not fill rows. The value of such a filter
 * must be a single value, that is valid for the data type of its attribute - otherwise the action will
 * throw an error and not save or delete anything.
 * - Rows matching the filters, that are not loaded due to data authorization policies, are not
 * visible for the action either and will not be deleted.
 * - The filter values come from the browser. The action cannot compare them with the filters of the widget
 * because filters over the relation to the parent object are added automatically when the widget is prefilled and 
 * many values are taken from other widgets at runtime (e.g. `=uid_field`). A manipulated request could thus 
 * replace the rows of another parent object. Data authorization policies of the object still apply. To make sure
 * the replacement is always restricted to the right parent, define the filter for the relation to the parent object 
 * explicitly and list it in `require_filter_attributes`.
 * - `ignore_rows_if_empty` and its variants (`ignore_rows_if_empty_column_names`,
 * `ignore_rows_if_empty_except_column_names`, `ignore_rows_if_empty_attributes`,
 * `ignore_rows_if_empty_except_attributes`) work as in `exface.Core.SaveData`, but have a stronger effect here: 
 * rows, that are removed from the input data because they are empty, are **deleted** from the data source if 
 * they exist there - they are not just skipped. Use these properties only if empty rows in the spreadsheet 
 * really mean "delete this row".
 * 
 * ## Examples
 * 
 * ### Spreadsheet with positions of an order
 * 
 * The spreadsheet shows all positions of the order selected in the dialog. Removed rows will be
 * deleted when the user presses the save button.
 * 
 * ```json
 * {
 *     "widget_type": "DataSpreadSheet",
 *     "object_alias": "my.App.ORDER_POS",
 *     "filters": [
 *         {"attribute_alias": "ORDER", "comparator": "==", "hidden": true, "required": true}
 *     ],
 *     "columns": [
 *         {"attribute_alias": "ORDER", "hidden": true},
 *         {"attribute_alias": "PRODUCT"},
 *         {"attribute_alias": "QUANTITY"}
 *     ],
 *     "buttons": [
 *         {
 *             "caption": "Save",
 *             "action": {
 *                 "alias": "exface.Core.ReplaceData",
 *                 "require_filter_attributes": ["ORDER"]
 *             }
 *         }
 *     ]
 * }
 *  
 * ```
 */
class ReplaceData extends SaveData implements iReplaceData
{
    /**
     * Message code (see `Model/07_MESSAGE.json`) for input data without filters with values
     */
    const ERROR_CODE_NOT_LOADED = '8M4KQ2D';
    
    private array $requireFilterAttributes = [];

    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Actions\SaveData::perform()
     */
    protected function perform(TaskInterface $task, DataTransactionInterface $transaction) : ResultInterface
    {
        $this->validateConfiguration();
        $this->validateTriggerWidget();
        $dataSheet = $this->getInputDataSheet($task);
        $logbook = $this->getLogBook($task);
        $logbook->addSection('Replacing data');
        $logbook->setIndentActive(0);
        $logbook->addLine('Replacing data matching filters `' . $dataSheet->getFilters()->toString() . '` by ' . $dataSheet->countRows() . ' rows of the input data.');
        
        $this->validateFilters($dataSheet, $logbook);
        $this->applyFilterValuesToRows($dataSheet, $logbook);
        
        try {
            // Delete rows matching the filters, that are not in the input data anymore, and save the rest.
            // The filters are not removed for the update (3rd parameter) - they are applied to the update
            // query in addition to the UIDs.
            $affectedRows = $dataSheet->dataReplaceByFilters($transaction, true, false);
        } catch (\Throwable $e) {
            throw new ActionRuntimeError($this, 'Cannot replace data of object ' . $dataSheet->getMetaObject()->__toString() . '. ' . $e->getMessage(), null, $e);
        }
        $logbook->addLine($affectedRows . ' rows deleted, created or updated.');
        
        if (null !== $message = $this->getResultMessageText()) {
            $message = str_replace('%number%', $affectedRows, $message);
        } else {
            $message = $this->getWorkbench()->getCoreApp()->getTranslator()->translate('ACTION.REPLACEDATA.RESULT', ['%number%' => $affectedRows], $affectedRows);
        }
        $result = ResultFactory::createDataResult($task, $dataSheet, $message);
        // Always mark the data as modified: the result data replaces the input data in the UI, so the input
        // must not be reported as unsaved user input even if nothing had to be changed
        $result->setDataModified(true);
        
        return $result;
    }
    
    /**
     * Makes sure the action is configured safely: it is not allowed without `require_filter_attributes`.
     * 
     * Without required filters the server could only check, that there are any filters with values - a manipulated 
     * request could replace data of other parents.
     * 
     * @throws ActionConfigurationError
     * @return void
     */
    protected function validateConfiguration() : void
    {
        if (empty($this->getRequireFilterAttributes())) {
            throw new ActionConfigurationError($this, 'Action "' . $this->getAliasWithNamespace() . '" requires the property `require_filter_attributes`: list the attributes, that must be filtered to restrict the replacement - e.g. the relation to the parent object!');
        }
    }
    
    /**
     * Returns the attribute for an entry of `require_filter_attributes` or throws a clear configuration error
     * 
     * @param MetaObjectInterface $object
     * @param string $alias
     * @throws ActionConfigurationError
     * @return MetaAttributeInterface
     */
    protected function getRequiredAttribute(MetaObjectInterface $object, string $alias) : MetaAttributeInterface
    {
        try {
            return $object->getAttribute($alias);
        } catch (\Throwable $e) {
            throw new ActionConfigurationError($this, 'Invalid `require_filter_attributes` in action "' . $this->getAliasWithNamespace() . '": attribute "' . $alias . '" not found in object ' . $object->__toString() . '!', null, $e);
        }
    }
    
    /**
     * Checks the input widget of the trigger button if the action was called from a widget.
     * 
     * The checks of the data widget cannot be skipped by manipulating the request: they
     * are performed on the server for every call and do not depend on the facade.
     * 
     * @throws WidgetConfigurationError
     * @return void
     */
    protected function validateTriggerWidget() : void
    {
        if (! $this->isDefinedInWidget()) {
            return;
        }
        $trigger = $this->getWidgetDefinedIn();
        if (! ($trigger instanceof iUseInputWidget)) {
            return;
        }
        $inputRowsMode = $trigger instanceof DataButton ? $trigger->getInputRows() : null;
        $this->validateInputWidget($trigger->getInputWidget(), $inputRowsMode);
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Actions\iReplaceData::validateInputWidget()
     */
    public function validateInputWidget(WidgetInterface $inputWidget, ?string $inputRowsMode = null) : void
    {
        $this->validateConfiguration();
        if ($inputRowsMode !== null && $inputRowsMode !== DataButton::INPUT_ROWS_ALL && $inputRowsMode !== DataButton::INPUT_ROWS_AUTO) {
            throw new WidgetConfigurationError($inputWidget, 'Cannot use action "' . $this->getAliasWithNamespace() . '" with `input_rows: ' . $inputRowsMode . '` for widget "' . $inputWidget->getId() . '": actions replacing data require all rows of the widget!');
        }
        if (! ($inputWidget instanceof DataSpreadSheet) || ! $inputWidget->isReplacingDataByFiltersSafe()) {
            throw new WidgetConfigurationError($inputWidget, 'Cannot use action "' . $this->getAliasWithNamespace() . '" with widget "' . $inputWidget->getId() . '": actions replacing data require a DataSpreadSheet without pagination and visible filters. Otherwise, rows, that are not loaded, would be deleted!');
        }
        // The spreadsheet sends its rows and filters for its own object - other objects (e.g. as a subsheet of 
        // a parent object) are not supported
        if (! $inputWidget->getMetaObject()->is($this->getMetaObject())) {
            throw new WidgetConfigurationError($inputWidget, 'Cannot use action "' . $this->getAliasWithNamespace() . '" with object ' . $this->getMetaObject()->__toString() . ' for widget "' . $inputWidget->getId() . '" with object ' . $inputWidget->getMetaObject()->__toString() . ': actions replacing data must be based on the object of the spreadsheet!');
        }
        foreach ($this->getRequireFilterAttributes() as $alias) {
            $this->getRequiredAttribute($inputWidget->getMetaObject(), $alias);
        }
    }
    
    /**
     * Makes sure, the filters of the input data restrict the replacement to the data the user really saw.
     * 
     * Empty filters must be rejected explicitly: `ignore_empty_values` conditions without values do not 
     * restrict the data, so the replacement would delete all rows of the object.
     * 
     * @param DataSheetInterface $dataSheet
     * @param LogBookInterface $logbook
     * @throws ActionInputError
     * @return void
     */
    protected function validateFilters(DataSheetInterface $dataSheet, LogBookInterface $logbook) : void
    {
        $filters = $dataSheet->getFilters();
        if ($filters->isEmpty(true)) {
            $logbook->addLine('**FAILED**: the input data has no filters with values for ' . $dataSheet->getMetaObject()->__toString() . '. Replacing would delete all data of the object. Make sure the data widget has filters and was loaded before saving.');
            // This happens if the user saves before the data was loaded: it is a user error, not a system failure.
            // The message model (see message code) explains it to end users and lowers the log level. The exception
            // message stays a technical explanation, which is shown in the details.
            $error = new ActionInputError(
                $this,
                'Cannot replace data of object ' . $dataSheet->getMetaObject()->__toString() . ': the input data has no filters with values, so the data widget was probably not loaded before saving. Replacing would delete all data of the object.',
                self::ERROR_CODE_NOT_LOADED
            );
            $error->setLogLevel(LoggerInterface::WARNING);
            throw $error;
        }
        
        foreach ($this->getRequireFilterAttributes() as $alias) {
            $condition = $this->findRequiredCondition($dataSheet, $alias);
            if ($condition === null) {
                throw new ActionInputError($this, 'Cannot replace data of object ' . $dataSheet->getMetaObject()->__toString() . ': missing required filter over "' . $alias . '" in the input data!');
            }
            // Only exact matches are allowed for now to keep the replacement strictly restricted to a single
            // value (e.g. one parent object). Other comparators may be allowed later if really needed.
            if ($condition->getComparator() !== ComparatorDataType::EQUALS) {
                throw new ActionInputError($this, 'Cannot replace data of object ' . $dataSheet->getMetaObject()->__toString() . ': required filter over "' . $alias . '" must use the comparator "' . ComparatorDataType::EQUALS . '", but "' . $condition->getComparator() . '" was used! Set `"comparator": "' . ComparatorDataType::EQUALS . '"` for this filter in the widget.');
            }
            $logbook->addLine('Required filter `' . $condition->toString() . '` found.', 1);
        }
        return;
    }
    
    /**
     * Copies values of the required filters (`require_filter_attributes`) into rows without a value for that attribute.
     * 
     * This works like nested sheets, where the relation to the parent is set from the parent automatically.
     * Thus, the spreadsheet does not need a column for the parent relation (e.g. `ORDER`). Existing
     * values in rows are never overwritten.
     * 
     * Every required filter must hold exactly one value, that is valid for the data type of its attribute -
     * otherwise rows could not be assigned to the filtered data and the replacement would work on the wrong rows.
     * This is checked even if the input data is empty.
     * 
     * @param DataSheetInterface $dataSheet
     * @param LogBookInterface $logbook
     * @throws ActionInputError
     * @return void
     */
    protected function applyFilterValuesToRows(DataSheetInterface $dataSheet, LogBookInterface $logbook) : void
    {
        $objName = $dataSheet->getMetaObject()->__toString();
        foreach ($this->getRequireFilterAttributes() as $alias) {
            $condition = $this->findRequiredCondition($dataSheet, $alias);
            // validateFilters() makes sure, there is an exact-match condition for every required attribute
            if ($condition === null || $condition->getComparator() !== ComparatorDataType::EQUALS) {
                continue;
            }
            $attribute = $this->getRequiredAttribute($dataSheet->getMetaObject(), $alias);
            $value = $condition->getValue();
            
            // The value is written into rows, so it must be a single non-empty value
            if ($value === null || $value === '') {
                throw new ActionInputError($this, 'Cannot replace data of object ' . $objName . ': required filter over "' . $alias . '" has no value!');
            }
            if (is_array($value) || (is_string($value) && strpos($value, $attribute->getValueListDelimiter()) !== false)) {
                throw new ActionInputError($this, 'Cannot replace data of object ' . $objName . ': required filter over "' . $alias . '" must have a single value, but "' . (is_array($value) ? json_encode($value) : $value) . '" is a list!');
            }
            $dataType = $attribute->getDataType();
            // parse() wraps casting errors in a validation error - this also covers validation rules of the type
            try {
                $value = $dataType->parse($value);
            } catch (DataTypeValidationError | DataTypeCastingError $e) {
                throw new ActionInputError($this, 'Cannot replace data of object ' . $objName . ': value "' . $value . '" of the required filter over "' . $alias . '" is not valid for data type "' . $dataType->getAliasWithNamespace() . '": ' . $e->getMessage(), null, $e);
            }
            
            if ($dataSheet->isEmpty()) {
                continue;
            }
            $col = $dataSheet->getColumns()->getByExpression($alias);
            if (! $col) {
                $col = $dataSheet->getColumns()->addFromExpression($alias);
            }
            $name = $col->getName();
            $filled = 0;
            foreach ($dataSheet->getRows() as $rowNo => $row) {
                $current = $row[$name] ?? null;
                if ($current === null || $current === '') {
                    $dataSheet->setCellValue($name, $rowNo, $value);
                    $filled++;
                }
            }
            if ($filled > 0) {
                $logbook->addLine('Set `' . $alias . '` = `' . $value . '` in ' . $filled . ' rows from the required filter.', 1);
            }
        }
        return;
    }
    
    /**
     * Returns the top-level condition with a value for the given attribute or NULL if there is none
     * 
     * Only conditions of a top-level `AND` group are considered: conditions in nested groups or
     * `OR` groups do not necessarily restrict the data. The comparator is not checked here.
     * 
     * @param DataSheetInterface $dataSheet
     * @param string $attributeAlias
     * @return ConditionInterface|NULL
     */
    protected function findRequiredCondition(DataSheetInterface $dataSheet, string $attributeAlias) : ?ConditionInterface
    {
        $filters = $dataSheet->getFilters();
        if ($filters->getOperator() !== EXF_LOGICAL_AND) {
            return null;
        }
        $attribute = $this->getRequiredAttribute($dataSheet->getMetaObject(), $attributeAlias);
        $found = null;
        foreach ($filters->getConditions() as $condition) {
            if ($condition->isEmpty()) {
                continue;
            }
            $expr = $condition->getExpression();
            if (! $expr->isMetaAttribute() || ! $expr->getAttribute()->is($attribute)) {
                continue;
            }
            // Prefer an exact match if there are multiple conditions for the same attribute
            if ($condition->getComparator() === ComparatorDataType::EQUALS) {
                return $condition;
            }
            $found = $found ?? $condition;
        }
        return $found;
    }
    
    /**
     * 
     * @return string[]
     */
    protected function getRequireFilterAttributes() : array
    {
        return $this->requireFilterAttributes;
    }
    
    /**
     * Attributes, that must be filtered with an exact match to restrict the replacement to the right data (required).
     * 
     * The action will throw an error if this property is missing or if the input data has no filter with a value for one 
     * of these attributes. Only top-level filters are taken into account (no nested condition groups).
     * 
     * Required filters must use the comparator `==` (exact match). Filters with any other comparator - 
     * including the default `=`, that also matches parts of texts and even numbers (e.g. `12` matches 
     * `1200`) - are rejected. Set `"comparator": "=="` explicitly for these filters in the widget. 
     * 
     * This is particularly important for hidden filters: `hidden: true` gives the filter a simple hidden
     * input instead of a select or combo, so it will use `=` by default even for relations. Only visible
     * relation filters with selects or combos use `==` automatically.
     * 
     * Use this to make sure the replacement is always restricted to a certain parent object - e.g.
     * `["ORDER"]` for order positions. This protects against misconfigured widgets and manipulated
     * requests.
     * 
     * ```json
     * {
     *     "widget_type": "DataSpreadSheet",
     *     "filters": [
     *         {"attribute_alias": "ORDER", "comparator": "==", "hidden": true, "required": true}
     *     ],
     *     "buttons": [
     *         {"action": {"alias": "exface.Core.ReplaceData", "require_filter_attributes": ["ORDER"]}}
     *     ]
     * }
     *  
     * ```
     * 
     * @uxon-property require_filter_attributes
     * @uxon-type metamodel:attribute[]
     * @uxon-template [""]
     * @uxon-required true
     * 
     * @param UxonObject|string[] $value
     * @return ReplaceData
     */
    public function setRequireFilterAttributes($value) : ReplaceData
    {
        $this->requireFilterAttributes = $value instanceof UxonObject ? $value->toArray() : $value;
        return $this;
    }
}
