<?php
namespace exface\Core\Actions;

use exface\Core\CommonLogic\ActionInputValidator;
use exface\Core\Exceptions\Actions\ActionTaskInvalidException;
use exface\Core\Interfaces\Actions\iJoinTaskData;
use exface\Core\Facades\AbstractAjaxFacade\AbstractAjaxFacade;
use exface\Core\Interfaces\Actions\iReadData;
use exface\Core\CommonLogic\AbstractAction;
use exface\Core\Interfaces\DataSheets\DataSheetInterface;
use exface\Core\Interfaces\Tasks\TaskInterface;
use exface\Core\Interfaces\DataSources\DataTransactionInterface;
use exface\Core\Interfaces\Tasks\ResultInterface;
use exface\Core\Factories\ResultFactory;
use exface\Core\Factories\ConditionGroupFactory;
use exface\Core\Interfaces\WidgetInterface;
use exface\Core\Interfaces\Widgets\iUseInputWidget;
use exface\Core\Exceptions\Actions\ActionRuntimeError;
use exface\Core\Interfaces\Widgets\iSupportLazyLoading;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\Factories\WidgetFactory;
use exface\Core\Interfaces\Widgets\iHaveColumns;
use exface\Core\CommonLogic\DataSheets\DataCollector;
use exface\Core\CommonLogic\DataSheets\Mappings\DataJoinMapping;
use exface\Core\Factories\DataSheetFactory;
use exface\Core\Factories\DataSheetMapperFactory;
use exface\Core\Factories\RelationPathFactory;
use exface\Core\Interfaces\Debug\LogBookInterface;
use exface\Core\Templates\BracketHashStringTemplateRenderer;
use exface\Core\Templates\Placeholders\TaskParamsPlaceholders;

/**
 * Reads data required for its widget or explicitly requestend in the config of the action.
 * 
 * This action reads fresh data from the data source of its object.
 * 
 * There are multiple scenarios where this action can be used:
 * 
 * - Reading data for a lazy loading widget. This is done automatically by all lazy loading widgets. In
 * this case, no explicit configuration for the action is required.
 * - Reading data for an explicitly defined widget. This is similar to the automatics of lazy loading
 * widgets, but you set the `widget_to_read_for` explicitly. 
 * - Reading arbitrary data - e.g. in `ActionChains`. In this case, the action will read fresh data
 * for the data sheet it receives as input. You can also explicitly define `columns` to read in the
 * configuration of the action.
 * 
 * ## SQL-like JOINS
 * 
 * Use `joins` to append or match data from other data sheets right after reading the regular data.
 * You can define one or more JOINs - very similarly to SQL JOINs to be applied within the read operation.
 * The result of the action will be the result of all the JOINs and that will go into the output mapping
 * and further. 
 * 
 * This action config
 * 
 * ```json
 * {
 *      "object_alias": "my.App.TABLE1",
 *      "joins": [
 *          {
 *              "join": "left",
 *              "join_data_sheet": {"object_alias": "my.App.TABLE2", "columns": []},
 *              "join_on_columns": [
 *                  {"left": "TABLE2_KEY", "right": "UID"},
 *              ],
 *              "join_on_filters": [
 *                  {"left": "=1", "right": "DELETED_FLAG"}
 *              ]
 *          }
 *      ]
 * }
 * 
 * ```
 * 
 * is equivalent to the SQL query
 * 
 * ```sql
 *  SELECT ...
 *      FROM TABLE1
 *      LEFT JOIN ( -- our `join` would be a JOIN with an SQL subquery
 *          SELECT ...
 *              FROM TABLE2 
 *          WHERE TABLE2.DELETED_FLAG = 1
 *      ) ON TABLE1.TABLE2_KEY = TABLE2.UID
 * 
 * ```
 * 
 * Each item of the `joins` is similar to a JOIN with a subquery in SQL with `join_on_columns` = SQL `ON` and 
 * `join_on_filters` = SQL `WHERE` in the subquery (same goes for `filters` inside the `join_data_sheet`).
 * 
 * JOINed reads are sorted and paged in memory; aggregations and footer totals are not supported.
 * 
 * See [ReadData joins](https://github.com/ExFace/Core/blob/1.x-dev/Docs/Creating_UIs/ReadData_joins.md)
 * for complete examples and limitations.
 * 
 * ## Examples
 * 
 * ### Read specific columns
 * 
 * A simple read action with explicitly selected columns:
 * 
 * ```json
 * {
 *   "alias": "exface.Core.ReadData",
 *   "object_alias": "exface.Core.OBJECT",
 *   "columns": [
 *     {"attribute_alias": "ALIAS"},
 *     {"attribute_alias": "NAME"}
 *   ]
 * }
 * 
 * ```
 * 
 * ### Read with SQL-like JOINs
 * 
 * This example reads `EVENT` data and JOINs some `PLAN_ITEM` to get "planned" event rows even if not all of them
 * got real events. This is done by JOINing plan data to events with a RIGHT JOIN - very similar to SQL, but using
 * DataSheets instead of SQL tables.
 * 
 * Such a read action with JOINs would be used in a data widget as `lazy_loading_action`. In the case of an editable
 * widget like `DataSpreadSheet`, we could also include current UI data in the JOIN. This is what the second JOIN
 * is for with `[#~task:prefill#]` for `join_data_sheet`. An editable spreadsheet sends its current rows as
 * prefill data marked as user input whenever it has unsaved changes. User input is never read again and its
 * values win on a match - except for the keys. The join type decides about rows without a match:
 * 
 * - `left` (recommended) - keeps all rows read from the server (e.g. rows for a new location) and drops user
 * rows without a match: the server is the source of truth.
 * - `right` - also keeps user rows without a match (e.g. rows added by the user), but drops server rows, the 
 * user did not see yet.
 * - `inner` - keeps only rows present on both sides. This would remove all new server rows!
 * 
 * Set `inherit_columns` to `false` and list only the editable columns in the mapper. The keys are added
 * automatically.
 * 
 * ```json
 *  {
 *    "alias": "exface.Core.ReadData",
 *    "object_alias": "app.Planning.EVENT",
 *    "joins": [
 *      {
 *       "join": "right",
 *        "join_data_sheet": {
 *          "object_alias": "app.Planning.PLAN_ITEM",
 *          "columns": [
 *            {"expression": "REPORT"},
 *            {"expression": "TASK"}
 *          ]
 *        },
 *       "join_on_columns": [
 *         {"left": "REPORT", "right": "REPORT"},
 *         {"left": "TASK", "right": "TASK"}
 *       ],
 *       "join_on_filters": [
 *         {"left": "REPORT", "right": "REPORT"}
 *       ]
 *     },
 *     {
 *        "join": "left",
 *        "join_on_columns": [
 *          {"left": "REPORT", "right": "REPORT"},
 *          {"left": "TASK", "right": "TASK"}
 *        ],
 *        "join_data_sheet": "[#~task:prefill#]",
 *        "join_data_sheet_mapper": {
 *          "from_object_alias": "app.Planning.EVENT",
 *          "to_object_alias": "app.Planning.EVENT",
 *          "inherit_columns": false,
 *          "column_to_column_mappings": [{"from": "PROGRESS", "to": "PROGRESS"}]
 *        }
 *      }
 *   ]
 * }
 * 
 * ```
 * 
 * ### JOINs with complex mappers
 * 
 * Here is a different approach to the same `EVENT` and `PLAN_ITEM` scenario - this time using a 
 * `join_data_sheet_mapper` instead of a `join_data_sheet`. This is more flexible and allows to explicitly 
 * transform parts of the original data sheet into the data sheet ot be JOINed before the JOIN happens.
 * 
 * ```json
 * {
 *   "alias": "exface.Core.ReadData",
 *   "object_alias": "app.Planning.PLAN_ITEM",
 *   "joins": [
 *     {
 *       "join": "left",
 *       "join_on_columns": [
 *         {"left": "REPORT", "right": "REPORT"},
 *         {"left": "TASK", "right": "TASK"}
 *       ],
 *       "join_on_filters": [
 *         {"left": "REPORT", "right": "REPORT"}
 *       ],
 *       "join_data_sheet_mapper": {
 *         "from_object_alias": "app.Planning.EVENT",
 *         "to_object_alias": "app.Planning.PLAN_ITEM",
 *         "inherit_columns": false,
 *         "column_to_column_mappings": [
 *           {"from": "REPORT", "to": "REPORT"},
 *           {"from": "TASK", "to": "TASK"},
 *           {"from": "PROGRESS", "to": "PROGRESS"}
 *         ]
 *       }
 *     }
 *   ]
 * }
 * 
 * ```
 * 
 * @author Andrej Kabachnik
 * 
 */
class ReadData extends AbstractAction implements iReadData, iJoinTaskData
{
    private $update_filter_context = null;
    
    private $widgetToReadFor = null;
    
    private ?UxonObject $customColumnsUxon = null;
    private ?UxonObject $customSortersUxon = null;
    private ?UxonObject $filtersUxon = null;

    private ?UxonObject $joinsUxon = null;

    /**
     * Join additional data after reading and before output mapping.
     * 
     * Configure entries like a data mapper's joins. With joins, all matching rows are read before
     * sorting and paging in memory. Aggregations and footer totals are not supported. With
     * `join_on_columns`, original values win on matches, including null values; entries using the
     * legacy single-key properties let the joined values overwrite them. Right joins can add rows
     * without a UID. If the joined data is unsaved user input (e.g. `[#~task:prefill#]` from an
     * editable spreadsheet), matched user values win instead, except for join keys. Use a mapper
     * to select the editable columns.
     * 
     * @uxon-property joins
     * @uxon-type \exface\Core\CommonLogic\DataSheets\Mappings\DataJoinMapping[]
     * @uxon-template [{"join":"right","join_on_columns":[{"left":"","right":""}],"join_data_sheet_mapper":{"from_object_alias":"","to_object_alias":"","inherit_columns":false,"column_to_column_mappings":[{"from":"","to":""}]}}]
     * 
     * @param UxonObject $joins
     * @return ReadData
     */
    protected function setJoins(UxonObject $joins) : ReadData
    {
        $this->joinsUxon = $joins;
        return $this;
    }

    /**
     * {@inheritDoc}
     * @see iJoinTaskData::getJoinKeysForTaskData()
     * 
     * Searches the parsed `joins` of the action for `join_data_sheet: "[#~task:prefill#]"`. Editable widgets use the
     * keys to find their unsaved rows in the merged data.
     */
    public function getJoinKeysForTaskData(string $taskParam = AbstractAjaxFacade::REQUEST_PARAM_PREFILL_DATA) : array
    {
        $join = $this->findJoinForTaskData($taskParam);
        return $join === null ? [] : $join->findLeftKeyExpressions();
    }

    /**
     * {@inheritDoc}
     * @see iJoinTaskData::isJoiningTaskData()
     */
    public function isJoiningTaskData(string $taskParam = AbstractAjaxFacade::REQUEST_PARAM_PREFILL_DATA) : bool
    {
        return $this->findJoinForTaskData($taskParam) !== null;
    }

    /**
     * Returns the first parsed join with `join_data_sheet: "[#~task:<taskParam>#]"` or NULL if there is none
     * 
     * The joins are parsed (not matched as text), so the check does not depend on the formatting of the UXON.
     * 
     * @param string $taskParam
     * @return DataJoinMapping|null
     */
    protected function findJoinForTaskData(string $taskParam) : ?DataJoinMapping
    {
        if ($this->joinsUxon === null || $this->joinsUxon->isEmpty() || ! $this->hasMetaObject()) {
            return null;
        }
        $object = $this->getMetaObject();
        $mapper = DataSheetMapperFactory::createFromUxon(
            $this->getWorkbench(),
            new UxonObject(['joins' => $this->joinsUxon]),
            $object,
            $object
        );
        foreach ($mapper->getMappings() as $join) {
            if ($join instanceof DataJoinMapping && $join->getJoinDataSheetTaskParam() === $taskParam) {
                return $join;
            }
        }
        return null;
    }

    /**
     * Adds fixed conditions to every read, independently of filters supplied by the caller.
     * 
     * Use these conditions to restrict which rows the action can read. User-supplied
     * filters can narrow the results further but cannot override these conditions.
     * 
     * @uxon-property filters
     * @uxon-type \exface\Core\CommonLogic\Model\ConditionGroup
     * @uxon-template {"operator": "AND", "conditions": [{"expression": "", "comparator": "==", "value": ""}]}
     * 
     * @param UxonObject $filters
     * @return ReadData
     */
    protected function setFilters(UxonObject $filters) : ReadData
    {
        $this->filtersUxon = $filters;
        return $this;
    }

    /**
     * @inheritDoc
     */
    protected function validateApplicability(TaskInterface $task) : ActionInputValidator
    {
        $validator = parent::validateApplicability($task);
        $expectedColumns = $validator->getExpectedColumns();

        try {
            $validator->validateTaskColumns($expectedColumns);
        } catch (ActionTaskInvalidException $exception) {
            $task = $validator->getTask();
            if (! $task->hasInputData()) {
                throw $exception;
            }

            // We ignore unexpected columns IF they are system columns.
            // TODO wouldn't it be easier to always add system columns to the expected list? There is also a new
            // $columnWidget->isSystem() method, that could  be used here
            $inputData = $task->getInputData();
            foreach ($exception->getIssue(ActionTaskInvalidException::ISSUE_UNEXPECTED_COLUMN) as $badColumn) {
                $col = $inputData->getColumns()->get($badColumn);
                if (
                    $col !== null &&
                    $col->isAttribute() &&
                    $col->getAttribute()->isSystem()
                ) {
                    $inputData->getColumns()->removeByKey($badColumn);
                }
            }
        }
        return $validator;
    }

    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\AbstractAction::perform()
     */
    protected function perform(TaskInterface $task, DataTransactionInterface $transaction) : ResultInterface
    {
        $data_sheet = $this->getInputDataSheet($task);
        $data_sheet->removeRows();
        $dataWidget = $this->getWidgetToReadFor($task);
        
        // If reading for a specific widget, ask the widget, what columns it needs.
        // Note: there may also be cases, where data is read for another object - e.g. if the ReadData
        // action is part of an action chain. In this case, simply read the columns there are.
        if ($dataWidget !== null && ($dataWidget instanceof iSupportLazyLoading) && $this === $dataWidget->getLazyLoadingAction()) {
            $data_sheet = $dataWidget->prepareDataSheetToRead($data_sheet);
        }

        if ($data_sheet->getColumns()->isEmpty(false)) {
            throw new ActionRuntimeError($this, 'Cannot read data for ' . $data_sheet->getMetaObject() . ' - no columns to read specified!');
        }
        
        $joinsUxon = $this->joinsUxon;
        
        // TODO rewrite this if-else-else to a sequence of steps. We should read data with all configuration
        // and do the joins after this if there are any.
        
        // Read from the data source
        if ($joinsUxon !== null && ! $joinsUxon->isEmpty()) {
            // Render placeholders in JOINs config
            $joinsRenderer = new BracketHashStringTemplateRenderer($this->getWorkbench());
            // Unresolved placeholders throw an exception - typos must not silently end up in the join config
            $joinsRenderer->addPlaceholder((new TaskParamsPlaceholders($task))->setSanitizeAsUxon(true));
            $joinsUxon = UxonObject::fromJson($joinsRenderer->render($joinsUxon->toJson()));
            // Read data
            $data_sheet = $this->readWithJoins($data_sheet, $this->getLogBook($task), $joinsUxon);
            $affected_rows = $data_sheet->countRows();
        } elseif ($this->filtersUxon === null) {
            $affected_rows = $data_sheet->dataRead();
        } else {
            $requestFilters = $data_sheet->getFilters();
            $filters = ConditionGroupFactory::createAND($data_sheet->getMetaObject());
            $filters->addNestedGroup($requestFilters);
            $filters->addNestedGroup(ConditionGroupFactory::createFromUxon(
                $this->getWorkbench(),
                $this->filtersUxon,
                $data_sheet->getMetaObject()
            ));
            $data_sheet->setFilters($filters);
            try {
                $affected_rows = $data_sheet->dataRead();
            } finally {
                // Fixed filters should not be stored in the user's window context.
                $data_sheet->setFilters($requestFilters);
            }
        }
        
        // Replace the filter conditions in the current window context by the ones in this data sheet
        // It is important to do it after the data had been read, because otherwise the newly set
        // context filters would affect the result of the read operation (context filters are automatically
        // applied to the query, each time, data is fetched)
        if ($this->getUpdateFilterContext($data_sheet)) {
            $this->updateFilterContext($data_sheet);
        }
        
        $result = ResultFactory::createDataResult($task, $data_sheet);
        if (null !== $message = $this->getResultMessageText()) {
            $message =  str_replace('%number%', $affected_rows, $message);
        } else {
            $message = $this->getWorkbench()->getCoreApp()->getTranslator()->translate('ACTION.READDATA.RESULT', ['%number%' => $affected_rows], $affected_rows);
        }
        $result->setMessage($message);
        
        return $result;
    }

    /**
     * Reads and joins a copy of the input, then applies result sorting and paging to that copy.
     * 
     * Fixed action filters constrain the read on the copy but are excluded from the result.
     * 
     * @param DataSheetInterface $sheet
     * @param LogBookInterface $logbook
     * @return DataSheetInterface
     */
    protected function readWithJoins(DataSheetInterface $sheet, LogBookInterface $logbook, UxonObject $joinsUxon) : DataSheetInterface
    {
        if ($sheet->hasAggregations() || $sheet->hasColumTotals()) {
            throw new ActionRuntimeError($this, 'ReadData joins do not support aggregations or footer totals.');
        }
        $sheet = $sheet->copy();
        $requestFilters = $sheet->getFilters();
        if ($this->filtersUxon !== null) {
            $filters = ConditionGroupFactory::createAND($sheet->getMetaObject());
            $filters->addNestedGroup($requestFilters);
            $filters->addNestedGroup(ConditionGroupFactory::createFromUxon(
                $this->getWorkbench(),
                $this->filtersUxon,
                $sheet->getMetaObject()
            ));
            $sheet->setFilters($filters);
        }
        $limit = $sheet->getRowsLimit();
        $offset = $sheet->getRowsOffset();
        $mapper = DataSheetMapperFactory::createFromUxon(
            $this->getWorkbench(),
            new UxonObject(['joins' => $joinsUxon]),
            $sheet->getMetaObject(),
            $sheet->getMetaObject()
        );
        /** @var DataJoinMapping[] $joins */
        $joins = $mapper->getMappings();
        $tieBreakers = [];
        foreach ($joins as $join) {
            foreach ($join->getLeftRequiredExpressions($sheet) as $expression) {
                if (! $sheet->getColumns()->getByExpression($expression)) {
                    $sheet->getColumns()->addFromExpression($expression, null, true);
                }
            }
            $tieBreakers = array_merge($tieBreakers, $join->getLeftKeyExpressions());
        }
        if ($sheet->getMetaObject()->hasUidAttribute()) {
            $tieBreakers[] = $sheet->getMetaObject()->getUidAttribute()->getAliasWithRelationPath();
        }
        if ($sheet->getSorters()->isEmpty() && $sheet->getAutoSort()) {
            foreach ($sheet->getMetaObject()->getDefaultSorters() as $sorter) {
                $sheet->getSorters()->addFromString($sorter->getAttributeAlias(), $sorter->getDirection());
            }
        }
        $used = [];
        foreach ($sheet->getSorters() as $sorter) {
            $used[] = $sorter->getAttributeAlias();
        }
        foreach (array_unique($tieBreakers) as $alias) {
            if (! in_array($alias, $used, true)) {
                $sheet->getSorters()->addFromString($alias, 'ASC');
                $used[] = $alias;
            }
        }
        foreach ($sheet->getSorters() as $sorter) {
            if (! $sheet->getColumns()->getByAttribute($sorter->getAttribute())) {
                $sheet->getColumns()->addFromAttribute($sorter->getAttribute(), true);
            }
        }
        $sheet->setRowsLimit(null)->setRowsOffset(0);
        $sheet->dataRead();
        // Execute mappings directly: mapper preparation would reread an already-read empty main sheet.
        foreach ($joins as $join) {
            $sheet = $join->map($sheet, $sheet, $logbook);
        }
        $this->reloadMissingRelatedColumns($sheet, $logbook);
        $sheet->sort();
        $total = $sheet->countRows();
        $rows = array_slice($sheet->getRows(), $offset, $limit > 0 ? $limit : null);
        $sheet->removeRows()->addRows($rows, false, false);
        $sheet->setRowsLimit($limit)->setRowsOffset($offset);
        $sheet->setCounterForRowsInDataSource($total);
        $sheet->setPaged($offset + count($rows) < $total);
        $sheet->setFresh(true);
        // Fixed filters must not become request filters in the result or window context.
        $sheet->setFilters($requestFilters);
        return $sheet;
    }

    /**
     * Collects missing related cells through relation keys, never through a template row's absent UID.
     * 
     * @param DataSheetInterface $sheet
     * @param LogBookInterface $logbook
     * @return void
     */
    protected function reloadMissingRelatedColumns(DataSheetInterface $sheet, LogBookInterface $logbook) : void
    {
        foreach ($sheet->getColumns() as $column) {
            if (! $column->isAttribute() || ! $column->getAttribute()->isRelated()) {
                continue;
            }
            $path = $column->getAttribute()->getRelationPath();
            $keyColumn = null;
            $keyPath = RelationPathFactory::createForObject($sheet->getMetaObject());
            foreach ($path->getRelations() as $relation) {
                if (! $relation->isForwardRelation()) {
                    continue 2;
                }
                $keyPath = $keyPath->appendRelation($relation);
                if ($candidate = $sheet->getColumns()->getByExpression($keyPath->toString())) {
                    $keyColumn = $candidate;
                }
            }
            if ($keyColumn === null) {
                continue;
            }
            $indexes = [];
            $collection = DataSheetFactory::createFromObject($sheet->getMetaObject());
            $collectionKey = $collection->getColumns()->addFromExpression($keyColumn->getExpressionObj());
            foreach ($sheet->getRows() as $index => $row) {
                $value = $row[$column->getName()] ?? null;
                $key = $row[$keyColumn->getName()] ?? null;
                if (($value === null || $value === '') && $key !== null && $key !== '') {
                    $indexes[] = $index;
                    $collection->addRow([$collectionKey->getName() => $key], false, false);
                }
            }
            if ($indexes === []) {
                continue;
            }
            $collector = new DataCollector($sheet->getMetaObject());
            $collector->addExpression($column->getExpressionObj());
            $data = $collector->enrich($collection, $logbook)->getRequiredData();
            $collected = $data->getColumns()->getByExpression($column->getExpressionObj());
            foreach ($indexes as $position => $index) {
                $column->setValue($index, $collected->getValue($position));
            }
        }
    }
    
    /**
     * 
     * @param DataSheetInterface $data_sheet
     * @return \exface\Core\Actions\ReadData
     */
    protected function updateFilterContext(DataSheetInterface $data_sheet)
    {
        $context = $this->getApp()->getWorkbench()->getContext()->getScopeWindow()->getFilterContext();
        $context->removeConditionsForObject($data_sheet->getMetaObject());
        foreach ($data_sheet->getFilters()->getConditions() as $condition) {
            if (! $condition->isEmpty()){
                $context->addCondition($condition);
            } 
        }
        return $this;
    }

    /**
     * 
     * @return bool
     */
    public function getUpdateFilterContext(DataSheetInterface $data) : bool
    {
        return $this->update_filter_context ?? ! $data->hasAggregations();
    }

    /**
     * Set to TRUE/FALSE to force passing the filters of this action to the filter context (or not).
     * 
     * By default, any explicit read-operation (not autosuggest or so) without
     * aggregation will update the filter context
     * 
     * @uxon-property update_filter_context
     * @uxon-type boolean
     * 
     * @param bool $value
     * @return \exface\Core\Actions\ReadData
     */
    public function setUpdateFilterContext(bool $value) : ReadData
    {
        $this->update_filter_context = $value;
        return $this;
    }
    
    /**
     * The id of the widget to read the data for.
     * 
     * If not set, the input widget, of the trigger of the task will be used.
     * 
     * Setting a custom target widget allows to create buttons, that load/refresh data 
     * in a specific widget.
     * 
     * @uxon-property widget_id_to_read_for
     * @uxon-type string
     * 
     * @param string $value
     * @return ReadData
     */
    public function setWidgetIdToReadFor(string $value) : ReadData
    {
        $this->widgetToReadFor = $value;
        return $this;
    }
    
    /**
     * Returns the widget for which the data is to be read.
     * 
     * @param TaskInterface $task
     * 
     * @return WidgetInterface|NULL
     */
    public function getWidgetToReadFor(TaskInterface $task) : ?WidgetInterface
    {
        if ($this->widgetToReadFor !== null) {
                $widget = $task->getPageTriggeredOn()->getWidget($this->widgetToReadFor);
        } else {
                if ($task->isTriggeredByWidget()) {
                    $trigger = $task->getWidgetTriggeredBy();
                } elseif ($this->isDefinedInWidget()) {
                    $trigger = $this->getWidgetDefinedIn();
                }
                
                if ($trigger !== null) {
                    if ($trigger instanceof iUseInputWidget) {
                        $widget = $trigger->getInputWidget();
                    } else {
                        $widget = $trigger;
                    }
                }
        }
        
        $widget = $this->applyCustomWidgetProperties($task, $widget);
        
        return $widget;
    }
    
    /**
     * 
     * @return UxonObject|NULL
     */
    protected function getCustomColumnsUxon() : ?UxonObject
    {
        return $this->customColumnsUxon;
    }
    
    /**
     * Explicitly specify the column to be read
     * 
     * By default this action will read the columns of its input widget. However, you can also define your
     * own set of columns here explicitly. In this case, only the filters will be inherited from the input
     * widget.
     * 
     * @uxon-property columns
     * @uxon-type \exface\Core\Widgets\DataColumn[]|\exface\Core\Widgets\DataColumnGroup[]
     * @uxon-template [{"attribute_alias": ""}]
     * 
     * @param UxonObject $value
     * @return ReadData
     */
    protected function setColumns(UxonObject $value) : ReadData
    {
        $this->customColumnsUxon = $value;
        return $this;
    }
    
    /**
     * 
     * @return bool
     */
    protected function hasCustomColumns() : bool
    {
        return $this->customColumnsUxon !== null;
    }

    /**
     *
     * @return UxonObject|NULL
     */
    protected function getCustomSortersUxon() : ?UxonObject
    {
        return $this->customSortersUxon;
    }

    /**
     * Explicitly specify sorting for this read operation
     *
     * @uxon-property sorters
     * @uxon-type \exface\Core\CommonLogic\DataSheets\DataSorter
     * @uxon-template [{"attribute_alias": "", "directions": "ASC"}]
     *
     * @param UxonObject $value
     * @return ReadData
     */
    protected function setSorters(UxonObject $value) : ReadData
    {
        $this->customSortersUxon = $value;
        return $this;
    }

    /**
     *
     * @return bool
     */
    protected function hasCustomSorters() : bool
    {
        return $this->customSortersUxon !== null;
    }
    
    /**
     * Modifies the given base widget adding `columns` and other properties explicitly defined in this action
     * 
     * @return WidgetInterface|NULL
     */
    protected function applyCustomWidgetProperties(TaskInterface $task, WidgetInterface $baseWidget = null) : ?WidgetInterface
    {
        $uxonForCols = $this->getCustomColumnsUxon();
        $uxonForSorters = $this->getCustomSortersUxon();
        if ($uxonForCols === null && $uxonForSorters === null) {
            return $baseWidget;
        }
        
        // Use the input widget if the object of the exported data is the same as 
        // that of the widget or inherits from it (= if we know, that the data sheet 
        // can read all the attributes required).
        // That is, is we have a `LOCATION` and a `FACTORY`, that extends `LOCATION`,
        // we can prefill a LOCATION-widget with FACTORY-data, but not the other way
        // around.
        if ($baseWidget !== null && ($baseWidget instanceof iHaveColumns) && $this->getMetaObject()->is($baseWidget->getMetaObject())) {
            $page = $baseWidget->getPage();
            $uxon = $baseWidget->exportUxonObject();
            // Remove any explicitly set widget id because we are going to instantiate
            // a new widget, which will fail with the same explicit id
            $uxon->unsetProperty('id');
        } else {
            $page = $task->getPageTriggeredOn();
            $uxon = new UxonObject([
                'widget_type' => 'Data',
                'object_alias' => $this->getMetaObject()->getAliasWithNamespace()
            ]);
        }
        if ($uxonForCols !== null) {
            $uxon->setProperty('columns', $uxonForCols);
        }
        if ($uxonForSorters !== null) {
            $uxon->setProperty('sorters', $uxonForSorters);
        }
        
        return WidgetFactory::createFromUxon($page, $uxon);
    }
}