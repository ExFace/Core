<?php
namespace exface\Core\Behaviors;

use exface\Core\CommonLogic\DataSheets\DataColumn;
use exface\Core\CommonLogic\DataSheets\DataSheetMapper;
use exface\Core\CommonLogic\Model\Behaviors\AbstractBehavior;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\Events\Behavior\OnBeforeBehaviorAppliedEvent;
use exface\Core\Events\Behavior\OnBehaviorAppliedEvent;
use exface\Core\Events\DataSheet\OnBeforeReadDataEvent;
use exface\Core\Events\DataSheet\OnBeforeUpdateDataEvent;
use exface\Core\Events\DataSheet\OnCreateDataEvent;
use exface\Core\Events\DataSheet\OnReadDataEvent;
use exface\Core\Events\DataSheet\OnUpdateDataEvent;
use exface\Core\Factories\ConditionGroupFactory;
use exface\Core\Factories\DataSheetMapperFactory;
use exface\Core\Interfaces\DataSheets\DataSheetInterface;
use exface\Core\Interfaces\DataSheets\DataSheetMapperInterface;
use exface\Core\Interfaces\Events\DataSheetEventInterface;
use exface\Core\Interfaces\Events\DataTransactionEventInterface;
use exface\Core\Interfaces\Model\BehaviorInterface;
use exface\Core\Interfaces\Model\Behaviors\DataModifyingBehaviorInterface;
use exface\Core\Interfaces\Model\ConditionGroupInterface;
use exface\Core\CommonLogic\Debugger\LogBooks\BehaviorLogBook;

/**
 * Applies calculations/formulas every time data read or written - e.g. to refresh attributes, hide them, etc.
 * 
 * Calculations can be performed on any data event: e.g.
 * 
 * - `exface.Core.DataSheet.OnReadData`
 * - `exface.Core.DataSheet.OnCreateData`
 * - `exface.Core.DataSheet.OnUpdateData`
 * - `exface.Core.DataSheet.OnBeforeCreateData`
 * - `exface.Core.DataSheet.OnBeforeUpdateData`
 * 
 * You can specify one or multiple events in `calculate_on_events`. If no events are specified,
 * calculations will be performed when reading data, that includes any of the calculated columns. 
 * 
 * You can additionally restrict calculations on update flows by using `only_if_attributes_change`.
 * In that case, calculations will only be applied if at least one of the configured attributes
 * is actually changed in `OnBeforeUpdateData`.
 * 
 * ## Examples
 * 
 * ### Save a calculation result in a column
 * 
 * Lets say we have an object `my.App.DELIVERY` and we want to see a list of order numbers, that
 * are part of this delivery. We could do it with SQL, but that may be slow on large data sets.
 * We can also save the list of related orders in the delivery attribute `ORDER_NO_LIST` every time 
 * the delivery is updated.
 * 
 * ```
 * {
 *   "calculate_on_events": [
 *     "exface.Core.DataSheet.OnBeforeUpdateData"
 *   ],
 *   "calculations": [
 *     {
 *       "attribute_alias": "ORDER_NO_LIST",
 *       "calculation": "DELIVERY_POS__ORDER_POS__ORDER__NO:LIST_DISTINCT"
 *     }
 *   ]
 * }
 * 
 * ```
 * 
 * This will speed up readig deliveries, but has a couple of implications:
 * 
 * - We cannot read the orders when creating the delivery, because at that time it does not
 * have any positions yet and the relation to the orders goes over positions. A possible
 * solution would be a `CallActionBehavior` attached to `OnCreateData` of a delivery, that
 * will immediately update the data.
 * - Our calculation will not be performed if an individual position is changed, so it will
 * only work properly if the app only allows to edit the entire delivery at once - e.g. via
 * `DataSpreadSheet` widget.
 * - Our calculation will not be performed if things are changed on the DB - obviously, no
 * events will be fired. This should not happen anyway though ;)
 * 
 * ### Hide create/update username if a document is explicitly marked anonymous
 * 
 * This calculations will be performed when reading data sheets, that contain any of the
 * calculated columns.
 * 
 * ```
 * {
 *   "only_if_data_matches_conditions": {
 *     "operator": "AND",
 *     "conditions": [
 *       {"expression": "AnonymousFlag", "comparator": "==", "value": 1}
 *     ]
 *   },
 *   "calculations": [
 *     {
 *       "attribute_alias": "CREATED_BY",
 *       "calculation": "'Anonymous'"
 *     },
 *     {
 *       "attribute_alias": "CREATED_BY__LABEL",
 *       "calculation": "'Anonymous'"
 *     },
 *     {
 *       "attribute_alias": "MODIFIED_BY",
 *       "calculation": "=Calc(Status <= 20 ? 'Anonymous' : CREATED_BY)"
 *     },
 *     {
 *       "attribute_alias": "MODIFIED_BY__LABEL",
 *       "calculation": "=Calc(Status <= 20 ? 'Anonymous' : MODIFIED_BY__LABEL)"
 *     }
 *   ]
 * }
 * 
 * ```
 * 
 * @author Andrej Kabachnik
 *
 */
class CalculatingBehavior extends AbstractBehavior implements DataModifyingBehaviorInterface
{
    private $onlyIfDataMatchesConditionGroupUxon = null;

    private $calculationsUxon = null;

    private $calculateOnEventNames = [];

    private array $onlyIfAttributesChange = [];

    private array $ignoreDataSheets = [];

    private array $ignoreLogbooks = [];

    private $inProgress = false;
    
    /**
     *
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\Model\Behaviors\AbstractBehavior::registerEventListeners()
     */
    protected function registerEventListeners() : BehaviorInterface
    {
        $eventMgr = $this->getWorkbench()->eventManager();

        // Register the change-check listener first to make sure it is called before the
        // calculation listener even if both listen to OnBeforeUpdateData
        if ($this->hasRestrictionOnAttributeChange()) {
            $eventMgr->addListener(OnBeforeUpdateDataEvent::getEventName(), [$this, 'onBeforeUpdateCheckChange'], $this->getPriority());
        }

        if (! empty($this->calculateOnEventNames)) {
            foreach ($this->calculateOnEventNames as $eventName) {
                $eventMgr->addListener($eventName, [$this, 'onEventCalculate'], $this->getPriority());
            }
        } else {
            $eventMgr->addListener(OnReadDataEvent::getEventName(), [$this, 'onEventCalculate'], $this->getPriority());
        }

        return $this;
    }
    
    /**
     *
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\Model\Behaviors\AbstractBehavior::unregisterEventListeners()
     */
    protected function unregisterEventListeners() : BehaviorInterface
    {
        $eventMgr = $this->getWorkbench()->eventManager();

        if (! empty($this->calculateOnEventNames)) {
            foreach ($this->calculateOnEventNames as $eventName) {
                $eventMgr->removeListener($eventName, [$this, 'onEventCalculate']);
            }
        } else {
            $eventMgr->removeListener(OnReadDataEvent::getEventName(), [$this, 'onEventCalculate']);
        }

        if ($this->hasRestrictionOnAttributeChange()) {
            $eventMgr->removeListener(OnBeforeUpdateDataEvent::getEventName(), [$this, 'onBeforeUpdateCheckChange']);
        }
        
        return $this;
    }

    /**
     * Executes the calculation if applicable
     * 
     * @param DataSheetEventInterface $event
     * @return void
     */
    public function onEventCalculate(DataSheetEventInterface $event)
    {
        if ($this->isDisabled()) {
            return;
        }
        
        $inputSheet = $event->getDataSheet();
        
        // Do not do anything, if the base object of the widget is not the object with the behavior and is not
        // extended from it.
        if (! $inputSheet->getMetaObject()->isExactly($this->getObject())) {
            return;
        }
		
        $ignoreKey = array_search($inputSheet, $this->ignoreDataSheets, true);
        if ($ignoreKey !== false && null !== $logbook = ($this->ignoreLogbooks[$ignoreKey] ?? null)) {
            $logbook->addSection('Proceeding with event ' . $event::getEventName());
        } else {
            $logbook = new BehaviorLogBook($this->getAlias(), $this, $event);
        }

        $logbook->addDataSheet('Event data', $inputSheet);
        $logbook->addLine('Reacting to event `' . $event::getEventName() . '`');
        $logbook->addLine('Found input data for object ' . $inputSheet->getMetaObject()->__toString());
        $logbook->setIndentActive(1);

        // Don't bother if this read is caused by the same behavior - e.g. loading additional data
        if ($this->inProgress === true) {
            $logbook->addLine('**Skipped** because of operation performed from within the same behavior (e.g. reading missing data)');
            return;
        }

        if (in_array($inputSheet, $this->ignoreDataSheets, true)) {
            $logbook->addLine('**Skipped** because of `only_if_attributes_change`');
            $this->getWorkbench()->eventManager()->dispatch(new OnBehaviorAppliedEvent($this, $event, $logbook));
            return;
        }

        // Ignore empty sheets - nothing to calculate here!
        if ($inputSheet->isEmpty()) {
            $logbook->addLine('**Skipped** because of empty data - nothing to calculate!');
            return;
        }

        $this->getWorkbench()->eventManager()->dispatch(new OnBeforeBehaviorAppliedEvent($this, $event, $logbook));

        $onlyExistingCols = ! $this->willAddColumns($event);

        // Check if the data requires calculations - e.g. has any calculated columns
        if ($onlyExistingCols && $this->hasCalculatedColumns($inputSheet) === false) {
            $logbook->addLine('**Skipped** data does not contain any of the calculated attributes');
            $this->getWorkbench()->eventManager()->dispatch(new OnBehaviorAppliedEvent($this, $event, $logbook));
            return;
        }
        
        // Find rows, for which the behavior is relevant
        if ($this->hasRestrictionConditions()) {
            $logbook->addLine('Evaluating `only_if_data_matches_conditions`)');
            $logbook->addLine($this->getOnlyIfDataMatchesConditions()->__toString());

            // Make sure this behavior does not react to reads eventually performed while extracting data
            $this->inProgress = true;
            $filteredRowIdxs = $inputSheet->findRows($this->getOnlyIfDataMatchesConditions(), true);
            $filteredSheet = $inputSheet->extractRows($filteredRowIdxs);
            $this->inProgress = false;

            if ($filteredSheet->isEmpty()) {
                $logbook->addLine('**Skipped** because of `only_if_data_matches_conditions`');
                $this->getWorkbench()->eventManager()->dispatch(new OnBehaviorAppliedEvent($this, $event, $logbook));
                return;
            }
        } else {
            $filteredRowIdxs = $inputSheet->getRowIndexes();
            $filteredSheet = $inputSheet->copy();
        }

        if (! $inputSheet->hasUidColumn(true) && $this->willNeedToUpdateData($event)) {
            $logbook->addLine('**FAILED** because of input data has no or empty UID column!');
            $this->getWorkbench()->eventManager()->dispatch(new OnBehaviorAppliedEvent($this, $event, $logbook));
            return;
        }
        
        // Apply the calculation
        $this->inProgress = true;
        $mapper = $this->getDataMapper($inputSheet, $onlyExistingCols);
        $logbook->addLine('Applying calculations to ' . $filteredSheet->countRows() . ' data rows');
        $calculatedSheet = $mapper->map($filteredSheet, true, $logbook);
        $logbook->addDataSheet('Calculation data', $calculatedSheet);
        // The calculated rows are in the same order as the rows they were calculated from (the calculation mapper
        // works row by row), so they can be matched with these rows by position. Give them the system columns
        // (UIDs, etc.) of these rows. This makes them mergeable by UID or - if some rows do not have UIDs yet - 
        // by position.
        // NOTE: extractSystemColumns() now only keeps columns of the main object removing system column of related
        // objects. It is not quite clear, if this is good or bad for this merge operation.
        $calculatedSheet->merge($filteredSheet->extractSystemColumns(), false, true);
        if ($this->willNeedToUpdateData($event)) {
            $logbook->addLine('Performing an update using the calculation data');
            $calculatedSheet->dataUpdate(false, ($event instanceof DataTransactionEventInterface) ? $event->getTransaction() : null);
        } else {
            $logbook->addLine('No update in data source required - all calculation can be directly applied to event data');
        }

        // If only some rows of the event data were calculated AND some rows have no UIDs (e.g. new rows about to 
        // be created), `DataSheet::merge()` cannot tell, which row received which values: the calculated rows are
        // written back to the rows they were calculated from instead. In all other cases merge() matches the rows 
        // either by UID or by position (if all rows were calculated).
        $inputUidCol = $inputSheet->getUidColumn();
        $hasRowsWithoutUid = $inputUidCol === null || ! empty($inputUidCol->findRowsByValue(''));
        if ($hasRowsWithoutUid && count($filteredRowIdxs) < $inputSheet->countRows() && $calculatedSheet->countRows() === count($filteredRowIdxs)) {
            $logbook->addLine('Writing calculation data into event data by row position (some rows have no UID) overwriting previous values');
            $this->mergeByRowIndexes($inputSheet, $calculatedSheet, $filteredRowIdxs);
        } else {
            $logbook->addLine('Merging calculation data into event data overwriting previous values');
            $inputSheet->merge($calculatedSheet, true);
        }
        $this->inProgress = false;

        $this->getWorkbench()->eventManager()->dispatch(new OnBehaviorAppliedEvent($this, $event, $logbook));
    }

    /**
     * Writes the values of the calculated sheet into the given rows of the input sheet
     * 
     * Only used if just some rows of the input sheet were calculated and some rows have no UIDs: `DataSheet::merge()` 
     * cannot match these rows. The n-th row of the calculated sheet is written to the input row with the n-th 
     * index in `$rowIdxs`. This relies on the calculated rows having the same order as the rows they were
     * calculated from - the calculation mapper only maps column by column, so it does not reorder rows.
     * The UID column is not touched.
     * 
     * @param DataSheetInterface $inputSheet
     * @param DataSheetInterface $calculatedSheet
     * @param int[] $rowIdxs
     * @return void
     */
    protected function mergeByRowIndexes(DataSheetInterface $inputSheet, DataSheetInterface $calculatedSheet, array $rowIdxs) : void
    {
        $rowIdxs = array_values($rowIdxs);
        $calcRows = array_values($calculatedSheet->getRows());
        $calcUidCol = $calculatedSheet->getUidColumn();
        foreach ($calculatedSheet->getColumns() as $calcCol) {
            if ($calcCol === $calcUidCol) {
                continue;
            }
            $colName = $calcCol->getName();
            if (! $inputSheet->getColumns()->get($colName)) {
                $inputSheet->getColumns()->add($calcCol, null, false);
            }
            foreach ($rowIdxs as $i => $rowIdx) {
                $inputSheet->setCellValue($colName, $rowIdx, $calcRows[$i][$colName] ?? null);
            }
            // Same as DataSheet::merge() - the calculated values are up-to-date
            $inputSheet->getColumns()->get($colName)->setFresh(true);
        }
    }

    /**
     * Checks if any of the `only_if_attributes_change` attributes are about to change
     * 
     * @param OnBeforeUpdateDataEvent $event
     * @return void
     */
    public function onBeforeUpdateCheckChange(OnBeforeUpdateDataEvent $event)
    {
        if ($this->isDisabled()) {
            return;
        }

        if ($this->inProgress === true) {
            return;
        }

        // Do not do anything, if the base object of the widget is not the object with the behavior and is not
        // extended from it.
        if (! $event->getDataSheet()->getMetaObject()->isExactly($this->getObject())) {
            return;
        }

        if (! empty($this->getOnlyIfAttributesChange())) {
            $logbook = new BehaviorLogBook($this->getAlias(), $this, $event);
            $logbook->setIndentActive(1);
            $logbook->addLine('Checking `only_if_attributes_change`: ' . implode(', ', $this->getOnlyIfAttributesChange()));

            $ignore = true;
            foreach ($this->getOnlyIfAttributesChange() as $attrAlias) {
                if ($event->willChangeColumn(DataColumn::sanitizeColumnName($attrAlias))) {
                    $ignore = false;
                    $logbook->addLine('Detected change in column "' . $attrAlias . '"', 1);
                    break;
                }
            }

            if ($ignore === true) {
                $this->ignoreDataSheets[] = $event->getDataSheet();
                $this->ignoreLogbooks[] = $logbook;
            }
        }
    }

    /**
     * 
     * @return array
     */
    protected function getOnlyIfAttributesChange() : array
    {
        return $this->onlyIfAttributesChange ?? [];
    }

    /**
     * Only apply calculations if any of these attributes change (list of aliases)
     * 
     * @uxon-property only_if_attributes_change
     * @uxon-type metamodel:attribute[]
     * @uxon-template [""]
     * 
     * @param UxonObject $value
     * @return CalculatingBehavior
     */
    protected function setOnlyIfAttributesChange(UxonObject $value) : CalculatingBehavior
    {
        $this->onlyIfAttributesChange = $value->toArray();
        return $this;
    }

    /**
     * 
     * @return bool
     */
    protected function hasRestrictionOnAttributeChange() : bool
    {
        return !empty($this->getOnlyIfAttributesChange());
    }

    /**
     * 
     * @param \exface\Core\Interfaces\Events\DataSheetEventInterface $event
     * @return bool
     */
    protected function willAddColumns(DataSheetEventInterface $event) : bool
    {
        return ! ($event instanceof OnReadDataEvent) && ! ($event instanceof OnBeforeReadDataEvent);
    }

    /**
     * 
     * @param \exface\Core\Interfaces\Events\DataSheetEventInterface $event
     * @return bool
     */
    protected function willNeedToUpdateData(DataSheetEventInterface $event) : bool
    {
        return $event instanceof OnCreateDataEvent || $event instanceof OnUpdateDataEvent;
    }
    
    /**
     * 
     * @return bool
     */
    protected function hasRestrictionConditions() : bool
    {
        return $this->onlyIfDataMatchesConditionGroupUxon !== null;
    }
    
    /**
     * 
     * @return ConditionGroupInterface|NULL
     */
    protected function getOnlyIfDataMatchesConditions() : ?ConditionGroupInterface
    {
        if ($this->onlyIfDataMatchesConditionGroupUxon === null) {
            return null;
        }
        return ConditionGroupFactory::createFromUxon($this->getWorkbench(), $this->onlyIfDataMatchesConditionGroupUxon, $this->getObject());
    }
    
    /**
     * Only apply calculations to data rows, that match these conditions
     * 
     * @uxon-property only_if_data_matches_conditions
     * @uxon-type \exface\Core\CommonLogic\Model\ConditionGroup
     * @uxon-template {"operator": "AND","conditions":[{"expression": "","comparator": "==","value": ""}]}
     * 
     * @param UxonObject $uxon
     * @return CalculatingBehavior
     */
    protected function setOnlyIfDataMatchesConditions(UxonObject $uxon) : CalculatingBehavior
    {
        $this->onlyIfDataMatchesConditionGroupUxon = $uxon;
        return $this;
    }

    /**
     * List of calculations to apply
     * 
     * @uxon-property calculations
     * @uxon-type object
     * @uxon-template [{"attribute_alias": "", "calculation": "=Calc()"}]
     * 
     * @param \exface\Core\CommonLogic\UxonObject $uxon
     * @return \exface\Core\Behaviors\CalculatingBehavior
     */
    protected function setCalculations(UxonObject $uxon) : CalculatingBehavior
    {
        $this->calculationsUxon = $uxon;
        return $this;
    }

    /**
     * 
     * @param \exface\Core\Interfaces\DataSheets\DataSheetInterface $inputSheet
     * @return bool
     */
    protected function hasCalculatedColumns(DataSheetInterface $inputSheet) : bool
    {
        foreach ($this->calculationsUxon->getPropertiesAll() as $calcUxon) {
            $attrAlias = $calcUxon->getProperty('attribute_alias');
            // TODO what about attributes, that are relations? Do we need a configuration
            // to handle related columns somehow. If we change the value of the relation
            // itself, this impacts ALL attributes of the related object, right?
            foreach ($inputSheet->getColumns() as $col) {
                if ($col->isAttribute()) {
                    if ($col->getAttributeAlias() === $attrAlias) {
                        return true;
                    }
                }               
            }
        }
        return false;
    }

    /**
     * 
     * @param \exface\Core\Interfaces\DataSheets\DataSheetInterface $inputSheet
     * @return \exface\Core\Interfaces\DataSheets\DataSheetMapperInterface
     */
    protected function getDataMapper(DataSheetInterface $inputSheet, bool $onlyExistingColumns = true) : DataSheetMapperInterface
    {
        $uxon = new UxonObject([
            'inherit_columns' => DataSheetMapper::INHERIT_NONE,
            'column_to_column_mappings' => [
                [
                    'from' => $this->getObject()->getUidAttributeAlias(),
                    'to' => $this->getObject()->getUidAttributeAlias()
                ]
            ]
        ]);
        foreach ($this->calculationsUxon->getPropertiesAll() as $calcUxon) {
            $attrAlias = $calcUxon->getProperty('attribute_alias');
            if ($onlyExistingColumns === true && ! $inputSheet->getColumns()->getByExpression($attrAlias)) {
                continue;
            }
            $mapUxon = new UxonObject([
                'from' => $calcUxon->getProperty('calculation'),
                'to' => $attrAlias
            ]);
            $uxon->appendToProperty('column_to_column_mappings', $mapUxon);
        }
        $mapper = DataSheetMapperFactory::createFromUxon($this->getWorkbench(), $uxon, $this->getObject(), $this->getObject());
        return $mapper;
    }
    
    /**
     * Names of data events, that should trigger the notification
     * 
     * If not specified, calculations will be performed after reading data, 
     * that includes any of the calculated columns - i.e. `exface.Core.DataSheet.OnReadData`. 
     * 
     * @uxon-property calculate_on_events
     * @uxon-type metamodel:event[]
     * @uxon-template ["exface.Core.DataSheet.OnReadData"]
     * 
     * @param \exface\Core\CommonLogic\UxonObject $arrayOfEvents
     * @return \exface\Core\Behaviors\CalculatingBehavior
     */
    public function setCalculateOnEvents(UxonObject $arrayOfEvents) : CalculatingBehavior
    {
        $this->calculateOnEventNames = $arrayOfEvents->toArray();
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Model\Behaviors\DataModifyingBehaviorInterface::getAttributesModified()
     */
    public function getAttributesModified(DataSheetInterface $inputSheet): array
    {
        if (! $inputSheet->getMetaObject()->isExactly($this->getObject())) {
            return [];
        }
        
        $mapper = $this->getDataMapper($inputSheet, false);
        $attrs = [];
        foreach ($mapper->getMappings() as $map) {
            foreach ($map->getRequiredExpressions($inputSheet) as $expr) {
                if ($expr->isMetaAttribute()) {
                    $attrs[] = $expr->getAttribute();
                }
            }
        }
        return $attrs;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Model\Behaviors\DataModifyingBehaviorInterface::canAddColumnsToData()
     */
    public function canAddColumnsToData(): bool
    {
        return true;
    }
}