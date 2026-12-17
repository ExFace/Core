<?php
namespace exface\Core\CommonLogic\DataSheets;

use exface\Core\CommonLogic\UxonObject;
use exface\Core\CommonLogic\Model\ConditionGroup;
use exface\Core\DataTypes\ArrayDataType;
use exface\Core\DataTypes\BinaryDataType;
use exface\Core\DataTypes\ByteSizeDataType;
use exface\Core\DataTypes\IntegerDataType;
use exface\Core\Events\DataSheet\OnBeforeCreateDataWriteEvent;
use exface\Core\Events\DataSheet\OnBeforeSaveDataEvent;
use exface\Core\Events\DataSheet\OnBeforeUpdateDataWriteEvent;
use exface\Core\Events\DataSheet\OnSaveDataEvent;
use exface\Core\Exceptions\Model\ExpressionRebaseImpossibleError;
use exface\Core\Interfaces\DataSheets\DataAggregationListInterface;
use exface\Core\Interfaces\DataSheets\DataColumnListInterface;
use exface\Core\Interfaces\DataSheets\DataSheetListInterface;
use exface\Core\Interfaces\Debug\DataLogBookInterface;
use exface\Core\Interfaces\Model\ConditionGroupInterface;
use exface\Core\Interfaces\Model\MetaObjectInterface;
use exface\Core\Exceptions\DataSheets\DataSheetMergeError;
use exface\Core\Interfaces\Log\LoggerInterface;
use exface\Core\Factories\QueryBuilderFactory;
use exface\Core\QueryBuilders\AbstractSqlBuilder;
use exface\Core\Interfaces\DataSheets\DataSheetInterface;
use exface\Core\Factories\ConditionFactory;
use exface\Core\Factories\ConditionGroupFactory;
use exface\Core\Factories\DataColumnFactory;
use exface\Core\CommonLogic\Model\RelationPath;
use exface\Core\Factories\DataColumnTotalsFactory;
use exface\Core\Interfaces\DataSheets\DataSorterListInterface;
use exface\Core\Interfaces\DataSheets\DataColumnInterface;
use exface\Core\Interfaces\DataSources\DataTransactionInterface;
use exface\Core\Factories\DataSheetFactory;
use exface\Core\Exceptions\DataSheets\DataSheetJoinError;
use exface\Core\Exceptions\DataSheets\DataSheetImportRowError;
use exface\Core\Exceptions\DataSheets\DataSheetWriteError;
use exface\Core\Exceptions\DataSheets\DataSheetColumnNotFoundError;
use exface\Core\Exceptions\DataSheets\DataSheetRuntimeError;
use exface\Core\Exceptions\Model\MetaAttributeNotFoundError;
use exface\Core\Exceptions\DataSheets\DataSheetReadError;
use exface\Core\Exceptions\DataSheets\DataSheetMissingRequiredValueError;
use exface\Core\Exceptions\DataSheets\DataSheetDeleteError;
use exface\Core\Exceptions\Model\MetaObjectHasNoDataSourceError;
use exface\Core\Interfaces\Model\ConditionalExpressionInterface;
use exface\Core\CommonLogic\QueryBuilder\RowDataArraySorter;
use exface\Core\Exceptions\DataSheets\DataSheetStructureError;
use exface\Core\Interfaces\QueryBuilderInterface;
use exface\Core\Events\DataSheet\OnBeforeValidateDataEvent;
use exface\Core\Events\DataSheet\OnValidateDataEvent;
use exface\Core\Events\DataSheet\OnBeforeReadDataEvent;
use exface\Core\Events\DataSheet\OnReadDataEvent;
use exface\Core\Events\DataSheet\OnBeforeUpdateDataEvent;
use exface\Core\Events\DataSheet\OnUpdateDataEvent;
use exface\Core\Events\DataSheet\OnBeforeCreateDataEvent;
use exface\Core\Events\DataSheet\OnCreateDataEvent;
use exface\Core\Events\DataSheet\OnBeforeDeleteDataEvent;
use exface\Core\Events\DataSheet\OnDeleteDataEvent;
use exface\Core\Events\DataSheet\OnBeforeReplaceDataEvent;
use exface\Core\Events\DataSheet\OnReplaceDataEvent;
use exface\Core\Factories\RelationPathFactory;
use exface\Core\DataTypes\DataSheetDataType;
use exface\Core\DataTypes\RelationCardinalityDataType;
use exface\Core\DataTypes\ComparatorDataType;
use exface\Core\Interfaces\Model\ConditionInterface;
use exface\Core\DataTypes\EncryptedDataType;
use exface\Core\DataTypes\StringDataType;
use exface\Core\Exceptions\InvalidArgumentException;
use exface\Core\Widgets\DebugMessage;
use exface\Core\Factories\WidgetFactory;
use exface\Core\Exceptions\DataSheets\DataSheetInvalidValueError;
use exface\Core\Exceptions\DataSheets\DataSheetExtractError;
use exface\Core\Interfaces\Model\MetaAttributeInterface;
use exface\Core\DataTypes\PhpClassDataType;
use exface\Core\DataTypes\AggregatorFunctionsDataType;
use exface\Core\Exceptions\Contexts\ContextAccessDeniedError;
use exface\Core\DataTypes\BooleanDataType;
use exface\Core\Exceptions\DataSheets\DataNotFoundError;
use exface\Core\Exceptions\UxonParserError;
use exface\Core\Uxon\DataSheetSchema;

/**
 * Default implementation of DataSheetInterface
 *  
 * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface
 * 
 * @author Andrej Kabachnik
 *        
 */
class DataSheet implements DataSheetInterface
{

    // properties to be copied on copy()
    private $cols = array();
    private $rows = array();
    private $totals_rows = array();
    private $subsheets = array();

    private $filters = null;

    private $sorters = array();
    private $autosort = true;


    private $rows_on_page = null;
    private $row_offset = 0;
    private $total_row_count = null;
    private $autocount = true;

    private $aggregation_columns = null;
    private $aggregateAll = null;

    private $uid_column_name = null;

    private $invalid_data_flag = false;
    
    private $is_fresh = true;
    private $is_fresh_tag = null;

    private bool $userInput = false;
    
    private ?bool $is_cacheable = null;

    // properties NOT to be copied on copy()
    private $exface;
    private $meta_object;
    
    private $dataSourceHasMoreRows = true;
    
    /**
     * The maximum number of characters of string data to be represented in debug data.
     * Truncate any string data to this length before displaying it for debug purposes
     * to avoid memory overflow.
     */
    private const DEBUG_STRING_MAX_LENGTH = 10000;

    public function __construct(\exface\Core\Interfaces\Model\MetaObjectInterface $meta_object)
    {
        $this->exface = $meta_object->getModel()->getWorkbench();
        $this->meta_object = $meta_object;
        $this->filters = ConditionGroupFactory::createEmpty($this->exface, EXF_LOGICAL_AND, $this->getMetaObject());
        $this->cols = new DataColumnList($this->exface, $this);
        $this->aggregation_columns = new DataAggregationList($this->exface, $this);
        $this->sorters = new DataSorterList($this->exface, $this);
        // IDEA Can we use the generic EntityListFactory here or do we need a dedicated factory for subsheet lists?
        $this->subsheets = new DataSheetList($this->exface, $this);
    }

    /**
     * 
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::addRows()
     */
    public function addRows(array $rows, bool $merge_uid_dublicates = false, bool $auto_add_columns = true) : DataSheetInterface
    {
        foreach ($rows as $row) {
            $this->addRow($row, $merge_uid_dublicates, $auto_add_columns);
        }
        return $this;
    }

    /**
     * {@inheritdoc}
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::addRow()
     */
    public function addRow(array $row, bool $merge_uid_dublicates = false, bool $auto_add_columns = true, int $index = null) : DataSheetInterface
    {
        if (! empty($row)) {
            // Compare the keys of the row with column names. If there are row keys, that are NOT column names, we
            // should do something!
            // - We can assume, that the key is actually an expression, that produces a different column name, so
            // we can check if the key matches the expression of any column.
            // - We can add a new column if allowed by $auto_add_columns. But be careful: that column could actually
            // also have a column name, that differs from the key if the latter has forbidden characters
            $colExprMap = $this->getColumns()->getColumnsExpressions();
            foreach (array_diff(array_keys($row), array_keys($colExprMap)) as $missingKey) {
                // Check if there is column, where the expression matches the array key. If so, use that
                if (false === $colName = array_search($missingKey, $colExprMap, true)) {
                    // If the column does not exist, add it unless explicitly forbidden
                    $colName = null;
                    if ($auto_add_columns === true) {
                        $col = $this->getColumns()->addFromExpression($missingKey);
                        $colName = $col->getName();
                    }
                }
                // If a column is found, BUT its name is different from the key used in the row, change the key
                // in the row!
                if ($colName !== null && $colName !== $missingKey) {
                    $row[$colName] = $row[$missingKey];
                    unset($row[$missingKey]);
                }
            }

            // Now actually add the row
            // If we merge by UID and there is a duplicate, merge the existing UID row with the new one
            if ($merge_uid_dublicates === true
                && $this->hasUidColumn() === true
                && (null !== $uid = $row[$this->getUidColumn()->getName()])
                && (false !== $uid_row_nr = $this->getUidColumn()->findRowByValue($uid))
            ) {
                $this->rows[$uid_row_nr] = array_merge($this->rows[$uid_row_nr], $row);
            } else {
                // If no $index provided, append at the end of the rows array - otherwise insert in the middle
                if ($index === null || is_numeric($index) === false) {
                    $this->rows[] = $row;
                } else {
                    array_splice($this->rows, $index, 0, [$row]);
                }
            }
            $this->setFresh(true);
        }
        return $this;
    }

    /**
     * {@inheritdoc}
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::setRowValues()
     */
    public function setRowValues(int $rowNr, array $values, bool $auto_add_columns = true, bool $overwrite = true) : DataSheetInterface
    {
        foreach ($values as $column => $value) {
            $newColAdded = false;
            if (! $col = $this->getColumns()->getByExpression($column)) {
                if ($auto_add_columns === true) {
                    $col = $this->getColumns()->addFromExpression($column);
                    $newColAdded = true;
                } else {
                    continue;
                }
            }
            if ($overwrite === true || $newColAdded === true) {
                $this->setCellValue($col->getName(), $rowNr, $value);
            } else {
                if ($col->getDataType()::isValueEmpty($this->getCellValue($col->getName(), $rowNr))) {
                    $this->setCellValue($col->getName(), $rowNr, $value);
                }
            }
        }
        return $this;
    }

    /**
     * @inheritDoc
     */
    public function aggregateLike(
        DataSheetInterface $otherSheet,
        DataColumnInterface $otherKeyColumn,
        DataColumnInterface $selfKeyColumn,
        array $aggregationsPerColumn
    ) : DataSheetInterface
    {
        if($this->countRows() === 0) {
            return $this->copy();
        }

        if($otherKeyColumn->getDataSheet() !== $otherSheet) {
            throw new DataSheetColumnNotFoundError($otherSheet, 'Cannot aggregate like: Column "' .
                $otherKeyColumn->getName() . '" does belong to the expected datasheet!');
        }

        if($selfKeyColumn->getDataSheet() !== $this) {
            throw new DataSheetColumnNotFoundError($this, 'Cannot aggregate like: Column "' .
                $selfKeyColumn->getName() . '" does belong to the expected datasheet!');
        }
        $selfKeyColumnName = $selfKeyColumn->getName();

        // Create clean copy as result sheet. We will add aggregated columns later.
        $resultSheet = $this->copy()->removeRows();
        $resultSheet->getColumns()->removeAll();
        $resultSheet->getColumns()->addFromExpression($selfKeyColumnName);

        // Pre-process our own key colum. We filter out empty keys, since they can't be matched
        // and put the remaining ones in an associative array to speed up matching keys to rows.
        $selfKeys = [];
        foreach ($selfKeyColumn->getValues() as $rowNr => $key) {
            if($key === null || $key === '') {
                continue;
            }

            $selfKeys[$key][] = $rowNr;
        }
        
        $columnValuesPerKey = [];
        $delimiter = $otherKeyColumn->getValueListDelimiter();
        
        // Now we loop through all the aggregate keys from the other sheet and collect the necessary
        // data per key. 
        foreach ($otherKeyColumn->getValues() as $otherKey) {
            // Duplicate keys are allowed, so we need to skip keys that we already processed.
            if(key_exists($otherKey, $columnValuesPerKey)) {
                continue;
            }
            
            // De-aggregate the key and match its components.
            foreach (explode($delimiter, $otherKey) as $subKey) {
                foreach ($selfKeys[$subKey] as $rowNr) {
                    if($rowNr === null) {
                        continue;
                    }

                    // If we found a matching row in our data, we extract its values per column.
                    // We ignore columns that don't have any pending aggregations.
                    foreach ($this->getRow($rowNr) as $colName => $value) {
                        if(!key_exists($colName, $aggregationsPerColumn)) {
                            continue;
                        }

                        $columnValuesPerKey[$otherKey][$colName][] = $value;
                    }
                }
            }
        }
        
        // Now we go over each data set per key we have collected, assembling them into rows for the result sheet.
        foreach ($columnValuesPerKey as $key => $columnValues) {
            // Add the key to allow for easy JOINs.
            $row = [$selfKeyColumnName => $key];
            
            // Now aggregate each column, for which we have aggregations.
            foreach ($columnValues as $colName => $values) {
                if(empty($values)) {
                    continue;
                }
                
                // Any columns that don't have pending aggregations will not appear in the result.
                $aggregations = $aggregationsPerColumn[$colName];
                if($aggregations === null) {
                    continue;
                }
                
                // Perform all pending aggregations for this column and add each one as a new column.
                foreach ($aggregations as $aggregator) {
                    $colNameWithAggregator = DataAggregation::addAggregatorToAlias($colName, $aggregator);
                    $row[$colNameWithAggregator] = ArrayDataType::aggregateValues($values, $aggregator);
                }
            }
            
            $resultSheet->addRow($row, false, true);
        }

        return $resultSheet;
    }

    /**
     *
     * {@inheritdoc}
     *
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::joinLeft()
     */
    public function joinLeft(
        DataSheetInterface $otherSheet,
        string             $leftKeyColName = null,
        string             $rightKeyColName = null,
        string             $relationPath = '',
        DataSheetJoinRules $joinRules = null
    ) : DataSheetInterface
    {
        $rules = $joinRules === null ? new DataSheetJoinRules($leftKeyColName, $rightKeyColName) : clone $joinRules;
        if ($rules->getJoinType() !== DataSheetJoinRules::JOIN_LEFT) {
            throw new DataSheetJoinError($this, 'joinLeft() requires left retention; use join() for right or inner joins.');
        }
        if ($rules->getKeyPairs() === []) {
            $rules->setLeftKeyColumnName($rules->getLeftKeyColumnName() ?? $leftKeyColName);
            $rules->setRightKeyColumnName($rules->getRightKeyColumnName() ?? $rightKeyColName);
        }
        if ($rules->getRelationPathFromLeftSheet() === null && $relationPath !== '') {
            $rules->setRelationPathFromLeftSheet(RelationPathFactory::createFromString($this->getMetaObject(), $relationPath));
        }
        return $this->join($otherSheet, $rules);
    }

    /**
     * {@inheritDoc}
     * @see DataSheetInterface::join()
     */
    public function join(DataSheetInterface $rightSheet, DataSheetJoinRules $rules) : DataSheetInterface
    {
        $pairs = $rules->getKeyPairs();
        $relationPath = $rules->getRelationPathFromLeftSheet()?->toString() ?? '';
        if ($rules->getRequireSameObject() && ! $this->getMetaObject()->isExactly($rightSheet->getMetaObject())) {
            throw new DataSheetJoinError($this, 'These join rules require both sheets to use the same object.', '89375QJ');
        }
        if (($pairs === [] && $rules->getRequireKeyPair())
            || (($rules->getLeftKeyColumnName() === null) !== ($rules->getRightKeyColumnName() === null))) {
            throw new DataSheetJoinError($this, 'At least one complete join key pair is required.', '6T5V0GU');
        }
        if ($relationPath !== '' && $rules->getJoinType() === DataSheetJoinRules::JOIN_RIGHT) {
            throw new DataSheetJoinError($this, 'Right joins through a relation path are not supported.');
        }
        if ($pairs === [] && ($relationPath !== '' || $rules->getJoinType() !== DataSheetJoinRules::JOIN_LEFT)) {
            throw new DataSheetJoinError($this, 'Row-index joins require left retention without a relation path.', '89375QL');
        }
        $leftColumns = [];
        $rightColumns = [];
        // Aggregate-like processing must not silently use only the first part of a composite key.
        $aggregate = false;
        foreach ($pairs as $pair) {
            $left = $this->getColumns()->get($pair['left']) ?? $this->getColumns()->getByExpression($pair['left']);
            $right = $rightSheet->getColumns()->get($pair['right']) ?? $rightSheet->getColumns()->getByExpression($pair['right']);
            if (! $left || ! $right) {
                throw new DataSheetJoinError($this, 'Missing join key column "' . $pair['left'] . '" or "' . $pair['right'] . '".', '6T5V6WE');
            }
            $leftColumns[] = $left;
            $rightColumns[] = $right;
            $aggregate = $aggregate || ($left->hasAggregator() && ! $right->hasAggregator());
        }
        $leftKeyColumn = $leftColumns[0] ?? null;
        $rightKeyColumn = $rightColumns[0] ?? null;
        foreach ($pairs as $i => $pair) {
            $pairs[$i] = ['left' => $leftColumns[$i]->getName(), 'right' => $rightColumns[$i]->getName()];
        }
        if (($aggregate || $rules->getAggregatorsPerColumn() !== []) && count($pairs) !== 1) {
            throw new DataSheetJoinError($this, 'Aggregate-like joins require exactly one key pair.');
        }
        if ($rules->getAggregatorsPerColumn() !== [] && ! $aggregate) {
            throw new DataSheetJoinError($this, 'Column aggregators require an aggregated left key and a non-aggregated right key.');
        }
        if ($aggregate) {
            $rightKeyColName = $rightKeyColumn->getName();
            $aggregatorsPerColumn = $rules->getAggregatorsPerColumn();
            // If no aggregators per column were specified, we aggregate the key column.
            if(empty($aggregatorsPerColumn)) {
                $alias = DataAggregation::addAggregatorToAlias(
                    $rightKeyColName,
                    AggregatorFunctionsDataType::LIST_DISTINCT
                );
                
                $aggregation = DataAggregation::getAggregatorFromAlias(
                    $this->getWorkbench(),
                    $alias
                );
                
                $aggregatorsPerColumn[$rightKeyColName][$aggregation->exportString()] = $aggregation;
            }
            
            $rightSheet = $rightSheet->aggregateLike(
                $this,
                $leftKeyColumn,
                $rightKeyColumn,
                $aggregatorsPerColumn
            );
            // aggregateLike() replaces the right sheet but keeps its key column name.
            $rightColumns = [$rightSheet->getColumns()->get($rightKeyColName)];
        }
        $leftRows = $this->getRows();
        $rightRows = $rightSheet->getRows();
        $leftEmptyRow = array_fill_keys(array_keys($this->getColumns()->getAll()), null);
        $rightColumnNames = [];
        foreach ($rightSheet->getColumns() as $column) {
            $rightColumnNames[$column->getName()] = RelationPath::join($relationPath, $column->getName());
            $definition = $column->copy();
            $definition->setFresh(false);
            $this->getColumns()->addMultiple([$definition], $rules->getRelationPathFromLeftSheet());
        }
        $emptyRow = array_fill_keys(array_keys($this->getColumns()->getAll()), null);
        $rightEmptyRow = array_fill_keys(array_values($rightColumnNames), null);
        $protectedKeys = $rules->getOverwriteKeyColumns() ? [] : array_fill_keys(array_merge(
            array_column($pairs, 'left'),
            array_map(static fn (array $pair) => $rightColumnNames[$pair['right']], $pairs)
        ), true);
        $index = [];
        foreach ($rightRows as $rowIndex => $row) {
            $key = $pairs === [] ? (string) $rowIndex : $this->buildCompositeJoinKey($row, $rightColumns, $leftColumns, $rules);
            if ($key !== null) {
                $index[$key][] = $rowIndex;
            }
        }
        $matched = [];
        $updated = [];
        $joinedRows = [];
        foreach ($leftRows as $rowIndex => $row) {
            $key = $pairs === [] ? (string) $rowIndex : $this->buildCompositeJoinKey($row, $leftColumns, $leftColumns, $rules);
            $matches = $key === null ? [] : ($index[$key] ?? []);
            if ($matches === [] && $rules->getJoinType() === DataSheetJoinRules::JOIN_LEFT) {
                if ($relationPath !== '') {
                    $row = array_replace($row, $rightEmptyRow);
                    $updated += $rightEmptyRow;
                }
                $joinedRows[] = $rules->getFillMissingCells() ? $row + $emptyRow : $row;
            }
            foreach ($matches as $rightIndex) {
                $rightRow = [];
                foreach ($rightRows[$rightIndex] as $name => $value) {
                    $target = $rightColumnNames[$name];
                    if (! isset($protectedKeys[$target])) {
                        $rightRow[$target] = $value;
                    }
                }
                $updated += $rightRow;
                $joined = $rules->getOverwriteLeftValues() ? array_replace($row, $rightRow) : ($row + $leftEmptyRow + $rightRow);
                $joinedRows[] = $rules->getFillMissingCells() ? $joined + $emptyRow : $joined;
                $matched[$rightIndex] = true;
            }
        }
        if ($rules->getJoinType() === DataSheetJoinRules::JOIN_RIGHT) {
            foreach ($rightRows as $rowIndex => $row) {
                if (isset($matched[$rowIndex])) {
                    continue;
                }
                $rightRow = $row;
                foreach ($pairs as $pair) {
                    $row[$pair['left']] = $rightRow[$pair['right']] ?? null;
                }
                $updated += $row;
                $joinedRows[] = $row + $emptyRow;
            }
        }
        // Rows are already projected; avoid addRow() marking untouched legacy columns fresh.
        $this->rows = $joinedRows;
        foreach (array_keys($updated) as $name) {
            $this->getColumns()->get($name)->setFresh(true);
        }
        if ($rightSheet->hasUserInput()) {
            $this->setUserInput(true);
        }
        return $this;
    }

    /**
     * Applies configured key comparison and encodes tuples without delimiter collisions.
     *
     * @param array $row
     * @param DataColumnInterface[] $columns
     * @param DataColumnInterface[] $typeColumns
     * @param DataSheetJoinRules $rules
     * @return string|null
     */
    private function buildCompositeJoinKey(array $row, array $columns, array $typeColumns, DataSheetJoinRules $rules) : ?string
    {
        $values = [];
        foreach ($columns as $i => $column) {
            $value = $row[$column->getName()] ?? null;
            if ($value === null && ! $rules->getMatchNullKeys()) {
                return null;
            }
            if ($rules->getNormalizeKeys()) {
                $value = $typeColumns[$i]->getDataType()->parse($value);
            }
            if ($value === null && ! $rules->getMatchNullKeys()) {
                return null;
            }
            if ($value !== null && ! is_scalar($value)) {
                throw new DataSheetJoinError($this, 'Join keys must contain scalar values.');
            }
            $values[] = $rules->getCaseSensitive() ? (string) $value : strtolower((string) $value);
        }
        return serialize($values);
    }

    /**
     *
     * {@inheritdoc}
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::importRows()
     */
    public function importRows(DataSheetInterface $other_sheet, bool $calculateFormulas = true) : DataSheetInterface
    {
        if (! $this->getMetaObject()->is($other_sheet->getMetaObject())) {
            // If the other object is a extended version of this one, we still can import mutual columns
            if ($other_sheet->getMetaObject()->is($this->getMetaObject())) {
                $incompatibleExprs = [];
                foreach ($this->getColumns() as $col) {
                    if (! $other_sheet->getColumns()->getByExpression($col->getExpressionObj())) {
                        $incompatibleExprs[] = $col->getExpressionObj()->__toString();
                    }
                }
                if (! empty($incompatibleExprs)) {
                    throw new DataSheetImportRowError($this, 'Cannot import rows of "' . $other_sheet->getMetaObject()->getAliasWithNamespace() . '" into "' . $this->getMetaObject()->getAliasWithNamespace() . '" - incompatible columns: `' . implode('`, `', $incompatibleExprs) . '`!', '6T5V1DR');
                }
            } else {
                throw new DataSheetImportRowError($this, 'Cannot import rows of "' . $other_sheet->getMetaObject()->getAliasWithNamespace() . '" into "' . $this->getMetaObject()->getAliasWithNamespace() . '" - the target object must be the same as the replacing object or an extension of it!', '6T5V1DR');
            }
        }
        
        // Make sure, the UID is present in the result if it is there in the other sheet
        if (! $this->getUidColumn() && $other_sheet->getUidColumn()) {
            $uid_column = $other_sheet->getUidColumn()->copy();
            $this->getColumns()->add($uid_column);
        }
        
        // Make sure, all columns for system attributes are copied too
        foreach ($this->getMetaObject()->getAttributes()->getSystem() as $attr){
            if (! $this->getColumns()->getByAttribute($attr) && $col = $other_sheet->getColumns()->getByAttribute($attr)) {
                $sys_col = $col->copy();
                $this->getColumns()->add($sys_col);
            }
        }
        
        $columns_with_formulas = array();
        foreach ($this->getColumns() as $this_col) {
            // calculate formulas again, not regarding if the sheet importing to already has values
            if ($this_col->isFormula() && $calculateFormulas === true) {
                $columns_with_formulas[] = $this_col->getName();
                continue;
            }
            if ($other_col = $other_sheet->getColumns()->get($this_col->getName())) {
                $thisColVals = $this_col->getValues(false);
                $otherColVals = $other_col->getValues(false);
                // TODO probably need to copy values to rows with matching UIDs instead of relying on identical sorting here
                if (count($thisColVals) > 0 && count($thisColVals) !== count($otherColVals)) {
                    throw new DataSheetImportRowError($this, 'Cannot replace rows of column "' . $this_col->getName() . '": source and target columns have different amount of rows!', '6T5V1XX');
                }
                $this_col->setValues($otherColVals);
            }
            // if the column is formula and still has empty values, add it to columns to be calculated again
            if ($this_col->isFormula() && $this_col->hasEmptyValues()) {                
                $columns_with_formulas[] = $this_col->getName();
            }
        }
        
        foreach ($columns_with_formulas as $name) {
            $this->getColumn($name)->setValuesByExpression($this->getColumn($name)->getFormula());
        }
        return $this;
    }

    /**
     *
     * {@inheritdoc}
     *
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::getColumnValues()
     */
    public function getColumnValues(string $column_name, bool $include_totals = false) : array
    {
        $col = array();
        $rows = $include_totals ? array_merge($this->rows, $this->totals_rows) : $this->rows;
        foreach ($rows as $row_nr => $row) {
            $col[$row_nr] = $row[$column_name];
        }
        return $col;
    }

    /**
     *
     * {@inheritdoc}
     *
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::setColumnValues()
     */
    public function setColumnValues(string $column_name, $column_values, $totals_values = null) : DataSheetInterface
    {
        // If the column is not yet there, add it, but make it hidden
        if (! $this->getColumn($column_name)) {
            $this->getColumns()->addFromExpression($column_name, null, true);
        }
        
        if (is_array($column_values)) {
            if ($this->countRows() > 0 && $this->countRows() !== count($column_values)) {
                throw new DataSheetRuntimeError($this, 'Cannot update ' . $this->countRows() . ' data rows with ' . count($column_values) . ' values: expecting as many values as rows or a single value to apply to all rows!');
            }
            // first update data rows
            foreach ($column_values as $row => $val) {
                $this->rows[$row][$column_name] = $val;
            }
        } else {
            foreach ($this->rows as $nr => $row) {
                $this->rows[$nr][$column_name] = $column_values;
            }
        }
        
        // if totals given, update the columns totals
        if ($totals_values) {
            foreach ($this->totals_rows as $nt => $row) {
                $this->totals_rows[$nt][$column_name] = (is_array($totals_values) ? $totals_values[$nt] : $totals_values);
            }
        }
        
        // Mark the column as up to date
        $this->getColumn($column_name)->setFresh(true);
        return $this;
    }

    /**
     *
     * {@inheritdoc}
     *
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::getCellValue()
     */
    public function getCellValue(string $column_name, int $row_number)
    {
        if ($row = $this->rows[$row_number]) {
            return $row[$column_name];
        } elseif ($row_number >= $this->countRows()) {
            return $this->totals_rows[$row_number - $this->countRows()][$column_name];
        }
        return null;
    }

    /**
     *
     * {@inheritdoc}
     *
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::setCellValue()
     */
    public function setCellValue(string $column_name, int $row_number, $value) : DataSheetInterface
    {
        // Create the column, if not already there
        if (! $this->getColumn($column_name)) {
            $this->getColumns()->addFromExpression($column_name);
        }
        
        // Detect, if the cell belongs to a total row
        $data_row_cnt = $this->countRows();
        $total_row_cnt = count($this->getTotalsRows());
        if ($row_number >= $data_row_cnt && $row_number < ($data_row_cnt + $total_row_cnt)) {
            $this->totals_rows[$row_number - $data_row_cnt][$column_name] = $value;
        }
        
        // Set the cell valu in the data matrix
        $this->rows[$row_number][$column_name] = $value;
        return $this;
    }

    /**
     *
     * {@inheritdoc}
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::getTotalValue()
     */
    public function getTotalValue(string $column_name, int $row_number)
    {
        return $this->totals_rows[$row_number][$column_name];
    }

    /**
     *
     * @param DataColumnInterface $col            
     * @param \exface\Core\CommonLogic\QueryBuilder\AbstractQueryBuilder $query            
     */
    protected function dataReadAddColumnToQuery(DataColumnInterface $col, QueryBuilderInterface $query)
    {
        $sheetObject = $this->getMetaObject();
        $colIsAttribute = $col->isAttribute();
        // add the required attributes
        foreach ($col->getExpressionObj()->getRequiredAttributes() as $attr) {
            try {
                $attribute = $sheetObject->getAttribute($attr);
                $attribute_aggregator = DataAggregation::getAggregatorFromAlias($this->getWorkbench(), $attr);
            } catch (MetaAttributeNotFoundError $e) {
                continue;
            }
            
            // If the sheet does not have such a column yet, add it as a hidden column. This means, that we
            // are dealing with an expression argument, that references a column, that is not explicitly
            // in the sheet.
            // Checking first, wether the column is a regular attribute reference, just prevents unneeded
            // searching through the columns. If the column represents an attribute, it is obvious that this
            // attribute is already in the sheet :)
            if (! $col->getExpressionObj()->isMetaAttribute() && ! $this->getColumns()->getByExpression($attr)) {
                $this->getColumns()->addFromExpression($attr, null, true);
            }
            
            // If the QueryBuilder for the current object can read the attribute, add it
            if ($query->canReadAttribute($attribute)) {
                // Make sure to keep custom column names for columns with attributes. In most cases, the column
                // name will be the attribute alias, but it might get overwritten explicitly!
                $query->addAttribute($attr, ($colIsAttribute ? $col->getName() : null));
            } elseif (! $attribute->getRelationPath()->isEmpty()) {
                // If the query builder cannot read the attribute, make a subsheet and ultimately a separate query.
                // To create a subsheet we need to split the relation path to the current attribute into the part 
                // leading to the foreign key in the main data source and the part in the next data source. 
                // We always split into two parts by the first data source border: if there are more data sources 
                // involved, the subsheet will take care of splitting the rest of the path. 
                
                // Here is an example: Concider comparing turnover between the point-of-sale system and
                // the backend ERP. Each system shall have stores and their turnover in different data bases: 
                // TURNOVER<-POS->FLOOR->POS_STORE<->ERP_STORE<-ERP_STATS->TURNOVER. 
                // One way to make the comparison would be creating a data sheet for the POS object with one of 
                // the columns being FLOOR__POS_STORE__ERP_STORE__ERP_STATS__TURNOVER. This relation path will need to be split 
                // into FLOOR__POS_STORE__STORE_ID and ERP_STORE__ERP_STATS__TURNOVER. The first path will make 
                // sure, the main sheet will have a key to join the subsheet afterwards, while the second part will 
                // become on of the subsheet columns.
                // In the following code, this example would result in a subsheet based on the object ERP_STORE with
                // two columns: ID (of the ERP_STORE) and ERP_STATS__TURNOVER.                 
                
                // IDEA This will probably not work, if the relation path returns to some attribute of the initial data source. Is it possible at all?!
                /* @var $relPathToSubsheet \exface\Core\Interfaces\Model\MetaRelationPathInterface 
                 * In the above example, this would be FLOOR__POS_STORE__ERP_STORE
                 */
                $relPathToSubsheet = null;
                /* @var $relPathInParentSheet \exface\Core\Interfaces\Model\MetaRelationPathInterface 
                 * In the above example, this would be FLOOR__POS_STORE
                 */
                $relPathInParentSheet = RelationPathFactory::createForObject($sheetObject);
                /* @var $relPathInSubsheet \exface\Core\Interfaces\Model\MetaRelationPathInterface 
                 * In the above example, this would be ERP_STATS
                 */
                $relPathInSubsheet = null;
                
                // Loop through the relations in the path to the target attribute, to find the
                // data source border.
                /* @var $lastRelPath \exface\Core\Interfaces\Model\MetaRelationPathInterface */
                $lastRelPath = RelationPathFactory::createForObject($sheetObject);
                $requiresAggregateLike = false;
                foreach ($attribute->getRelationPath()->getRelations() as $rel) {
                    $relPath = $lastRelPath->copy()->appendRelation($rel);
                    $relRightKey = $relPath->getAttributeOfEndObject($relPath->getRelationLast()->getRightKeyAttribute()->getAlias());
                    if (true === $query->canRead($relRightKey->getAliasWithRelationPath())) {
                        $requiresAggregateLike |= $rel->isReverseRelation();
                        $relPathInParentSheet->appendRelation($rel);
                    } else {
                        if ($relPathToSubsheet === null) {
                            // Remember the path to the relation to the object of the other query
                            $relPathToSubsheet = $relPath->copy();
                            $relPathInSubsheet = RelationPathFactory::createForObject($relPathToSubsheet->getEndObject());
                        } else {
                            // All path parts following the one to the other data source, go into the subsheet
                            $relPathInSubsheet->appendRelation($rel);
                        }
                    }
                    $lastRelPath = $relPath;
                }
                
                // Determine the attribute alias for the subsheet
                // Also find out if we will need to aggregate the subsheet
                $subsheetAttributeAlias = $relPathInSubsheet->getAttributeOfEndObject($attribute->getAlias())->getAliasWithRelationPath();
                if ($attribute_aggregator) {
                    // If both key columns would be aggregated, we instead do not aggregate the subsheet at all.
                    // Instead, we need to defer the aggregations until later.
                    if(!$requiresAggregateLike) {
                        $subsheetAttributeAlias = DataAggregation::addAggregatorToAlias($subsheetAttributeAlias, $attribute_aggregator);
                    }
                    // If the attribute, we are looking for has an aggregator, we need to aggregate
                    // the subsheet over the key, that we are going to use for our join later on.
                    $needGroup = true;
                } else {
                    $needGroup = false;
                }
                
                // Create a subsheet for the relation if not yet existent and add the required attribute
                // NOTE: if we have multiple attributes to join via the same relation, we need to do it separately for
                // those with aggregations and those without. Aggregated subsheets will not be able to read non-aggregated
                // attributes. On the other hand, we can't aggregate them automatically as we do not really know what
                // this will mean for the specific data.
                $subsheetId = $relPathToSubsheet->toString() . ($needGroup ? ':GROUPED' : '');
                if (! $subsheet = $this->getSubsheets()->get($subsheetId)) {
                    $parentSheetKeyAlias = $relPathInParentSheet->getAttributeOfEndObject($relPathToSubsheet->getRelationLast()->getLeftKeyAttribute()->getAlias())->getAliasWithRelationPath();
                    $parentSheetKeyAttr = $sheetObject->getAttribute($parentSheetKeyAlias);
                    $subsheetObj = $relPathToSubsheet->getEndObject();
                    $subsheetKeyAlias = $relPathToSubsheet->getRelationLast()->getRightKeyAttribute()->getAlias();
                    
                    // If the attribute being loaded is aggregated, there are different case to treat depending on
                    // where exactly the aggregation needs to be done: in the subsheet only or in both sheets. 
                    // Consider the following two examples for an app with a `DEPARTMENT` object, that references 
                    // a core `USER_ROLE` (thus, all members of that role are seen as department members) and a `COMPANY`
                    // inside the app itself.
                    // - if the rows of the parent sheet do not need to be aggregated, we can leave it as-is and will
                    // have a single foreign key per row. This is the case, if the relation path in the parent sheet
                    // only has forward relations. This guarantees, that each row will only have at most one key for
                    // the future JOIN. In the above example this would happen if we list all employees of a departnemnt 
                    // via `DEPARTMENT__USER_ROLE__USER__USERNAME:LIST`. The parent sheet will have `DEPARTMENT__USER_ROLE`, 
                    // which is one per department. The aggregation will only take place in the subsheet, where all users 
                    // per role will be listed.
                    // - otherwise the parent sheet rows will need to be grouped too. Thus, we need to define an aggregator
                    // for the key expressions on both sides. We will use the non-distinct LIST aggreator to make sure,
                    // the list contains as many items as there were rows - even if some rows had the same key values.
                    // In the above example that would be the case if listing all employees for an entire company:
                    // `COMPANY__DEPARTMENT__USER_ROLE__USER__USERNAME`. The parent sheet would have `COMPANY__DEPARTMENT`,
                    // which contains a reverse relation from department to company and thus, would need to be aggregated
                    // too.
                    if ($requiresAggregateLike) {
                        $groupedKeysAggr = AggregatorFunctionsDataType::LIST_ALL . '(,)';
                        $parentSheetKeyAlias = DataAggregation::addAggregatorToAlias($parentSheetKeyAlias, $groupedKeysAggr);
                        // Now, that we know, the JOIN key is an aggregation itself, we can't group the subsheet by it.
                        // Simply because it is not an attribute.
                        $needGroup = false;
                    }
                    
                    $subsheet = DataSheetFactory::createSubsheet($this, $subsheetObj, $subsheetKeyAlias, $parentSheetKeyAlias, $relPathToSubsheet);
                    $this->getSubsheets()->add($subsheet, $subsheetId);
                    // Add the foreign key to the main query
                    // If the foreign key is calculated, add all attributes required to the query, otherwise just add
                    // the attribute itself
                    if (null !== $parentSheetKeyExpr = $parentSheetKeyAttr->getCalculationExpression()) {
                        foreach ($parentSheetKeyExpr->getRequiredAttributes() as $alias) {
                            $query->addAttribute($alias);
                        }
                    } else {
                        $query->addAttribute($parentSheetKeyAlias);
                    }
                    // Also add the foreign key to this sheet
                    // IDEA do we need to add the column to the sheet? This is just useless data...
                    // Additionally it would make trouble when the column has formatters...
                    $this->getColumns()->addFromExpression($parentSheetKeyAlias, null, true);
                }
                
                // Add the current attribute to the subsheet prefixing it with it's relation path relative to the subsheet's object
                $addedColumn = $subsheet->getColumns()->addFromExpression($subsheetAttributeAlias);
                
                // Add the related object key alias of the relation to the subsheet to that subsheet. This will be the right key in the future JOIN.
                $subsheet->getColumns()->addFromExpression($subsheet->getJoinKeyAliasOfSubsheet());
                
                // Aggregate of the right key of the future JOIN if there are attributes, that need aggregation
                if ($needGroup && !$requiresAggregateLike) {
                    $subsheet->getAggregations()->addFromString($subsheet->getJoinKeyAliasOfSubsheet());
                }
                // As mentioned above, if both key columns would be aggregated, we instead defer aggregations in this
                // sheet until later. Whenever this subsheet is about to be joined these aggregations can be performed
                // beforehand.
                if($requiresAggregateLike && $attribute_aggregator) {
                    $subsheet->getJoinRules()->addAggregatorsForColumn(
                        $addedColumn->getName(), 
                        [$attribute_aggregator]
                    );
                }
            } else {
                throw new DataSheetReadError($this, 'QueryBuilder "' . get_class($query) . '" cannot read attribute "' . $attribute->getAliasWithRelationPath() . '" of object "' . $attribute->getObject()->getAliasWithNamespace() .'"!');
            }
            
            if ($attribute->hasCalculation()) {
                foreach ($attribute->getCalculationExpression()->getRequiredAttributes() as $req) {
                    if (! $this->getColumn($req)) {
                        $column = $this->getColumns()->addFromExpression($req, null, true);
                        $this->dataReadAddColumnToQuery($column, $query);
                    }
                }
            }
        }
        
        return $this;
    }

    /**
     *
     * {@inheritdoc}
     *
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::dataRead()
     */
    public function dataRead(int $limit = null, int $offset = null) : int
    {
        $thisObject = $this->getMetaObject();
        
        if (is_null($limit)) {
            $limit = $this->getRowsLimit();
        }
        if (is_null($offset)) {
            $offset = $this->getRowsOffset();
        }
        
        $eventBefore = $this->getWorkbench()->eventManager()->dispatch(new OnBeforeReadDataEvent($this, $limit, $offset));
        if ($eventBefore->isPreventRead() === true) {
            if ($eventBefore->isReadPerformed()) {
                return $this->countRows();
            }
            return 0;
        }
        
        // Empty the data before reading
        // IDEA Enable incremental reading by distinguishing between reading the same page an reading a new page
        $this->removeRows();
        
        try {
            $query = $this->dataReadInitQueryBuilder($thisObject);
        } catch (DataSheetReadError $dsre) {
            throw $dsre;  
        } catch (\Throwable $e) {
            throw new DataSheetReadError($this, 'Cannot initialize query builder for object ' . $thisObject->__toString() . ': ' . $e->getMessage(), null, $e);
        }
        
        // set sorting
        $sorters = $this->getSorters();
        // If no sorters set, add default sorters from the object, UNLESS explicitly disallowed or
        // aggregated to a single line.
        if ($sorters->isEmpty() && $this->getAutoSort() === true && $this->hasAggregateAll() === false) {
            // Also do not add default sorters when aggregating over something
            // IDEA actually it is not quite clear if and how default sorters should work with aggregators.
            // Some SQL engines (like MS SQL) require sorted column to be in the SELECT or GROUP BY,
            // others sorte before doint the aggregation. For now, we just don't apply default sorters when
            // aggregating, but in future we might check if the sorted columns are being read and apply the
            // sorters then. 
            if ($this->hasAggregations() === false) {
                $sorters = $this->getMetaObject()->getDefaultSorters();
            }
        }
        $postprocessorSorters = new DataSorterList($this->getWorkbench(), $this);
        foreach ($sorters as $sorter) {
            // If the sorter can be applied by the query, pass it to the query, otherwise
            // save it for a runtime sort after reading the data.
            if (! $query->canReadAttribute($thisObject->getAttribute($sorter->getAttributeAlias()))) {
                $postprocessorSorters->add($sorter);
            } else {
                if (! $postprocessorSorters->isEmpty()) {
                    throw new DataSheetReadError($this, 'Cannot apply sorter ' . $sorter . ' after ' . $postprocessorSorters->getLast() . ', because the latter cannot be performed by the data source and, thus, must be applied after reading data.');
                }
                $query->addSorter($sorter->getAttributeAlias(), $sorter->getDirection());
            }
        }
        
        if ($limit > 0) {
            $query->setLimit($limit, $offset);
        }
        
        try {
            $result = $query->read($thisObject->getDataConnection());
        } catch (\Throwable $e) {
            throw new DataSheetReadError($this, $e->getMessage(), null, $e);
        }
        
        $this->addRows($result->getResultRows());
        $this->totals_rows = $result->getTotalsRows();
        $this->total_row_count = $result->getAllRowsCounter();
        $this->dataSourceHasMoreRows = $result->hasMoreRows();
        
        // load data for subsheets if needed
        if ($this->isEmpty() === false) {
            foreach ($this->getSubsheets() as $subsheet) {
                // Add filter over parent keys
                $parentSheetKeyCol = $subsheet->getJoinKeyColumnOfParentSheet();
                // If the foreign key column is calculated, do the calculation first!
                if (null !== $parentSheetKeyExpr = $parentSheetKeyCol->getAttribute()->getCalculationExpression()) {
                    $this->setColumnValues($parentSheetKeyCol->getName(), $parentSheetKeyExpr->evaluate($this));
                }
                if ($subsheet->getJoinKeyColumnOfSubsheet()->isAttribute() && $subsheet->getJoinKeyColumnOfSubsheet()->getAttribute()->isReadable() === false) {
                    throw new DataSheetJoinError($this, 'Cannot join subsheet based on object "' . $subsheet->getMetaObject()->getName() . '" to data sheet of "' . $this->getMetaObject()->getName() . '": the subsheet\'s key column attribute "' . $subsheet->getJoinKeyColumnOfSubsheet()->getAttribute()->getName() . '" is not readable!');
                }
                
                // Let the subsheet inherit all the filters of this sheet that apply to
                // the subsheet's object (= start with the relation path to the subsheet)
                // Do this before adding the foreign-key filter as this operation __replaces__
                // all subsheet filters.
                $subsheetRelPath = $subsheet->getRelationPathFromParentSheet()->toString();
                $subsheet->setFilters($this->getFilters()->rebase($subsheetRelPath, function(ConditionInterface $condition) use ($subsheetRelPath) {
                    return StringDataType::startsWith($condition->getAttributeAlias(), $subsheetRelPath . RelationPath::RELATION_SEPARATOR);
                }));
                
                // Add a subsheet-filter over the UIDs of this sheet for the later JOIN
                $foreignKeys = array_unique($parentSheetKeyCol->getValues(false));
                $foreignKeys = array_filter($foreignKeys, function($val) {
                    return $val !== '' && $val !== null;
                });
                // Stop here if there are no foreign key - we won't be able to JOIN anything!
                if (empty($foreignKeys)) {
                    continue;
                }
                // Otherwise add an IN-filter for foreign keys
                $foreignKeysUidAlias = DataAggregation::stripAggregator($subsheet->getJoinKeyAliasOfSubsheet());
                $foreignKeysUidAttr = $subsheet->getMetaObject()->getAttribute($foreignKeysUidAlias);
                $subsheet->getFilters()->addConditionFromString($foreignKeysUidAlias, implode($foreignKeysUidAttr->getValueListDelimiter(), $foreignKeys), EXF_COMPARATOR_IN);
                
                // Do not sort subsheets and do not count data in data source!
                $subsheet->setAutoSort(false);
                $subsheet->setAutoCount(false);
                
                // Read data
                $subsheet->dataRead();

                // Do the JOIN
                $joinRules = $subsheet->getJoinRules();
                $this->joinLeft(
                    $subsheet,
                    $subsheet->getJoinKeyColumnOfParentSheet()->getName(),
                    $subsheet->getJoinKeyColumnOfSubsheet()->getName(),
                    $joinRules->getRelationPathFromLeftSheet()?->toString() ?? '',
                    $joinRules
                );
            }
        }
        
        // Look for columns, that need calculation and perform that calculation
        foreach ($this->getColumns() as $name => $col) {
            switch (true) {
                case $col->getExpressionObj()->isFormula() === true:
                case $col->getExpressionObj()->isStatic() === true:
                    $expr = $col->getExpressionObj();
                    break;
                case $col->isAttribute() && $col->getAttribute()->hasCalculation():
                    $expr = $col->getAttribute()->getCalculationExpression();
                    break;
                default:
                    continue 2;
            }
            
            try {
                $vals = $expr->evaluate($this);
            } catch (Throwable $e) {
                throw new DataSheetReadError($this, $e->getMessage(), null, $e);
            }
            // If the result is an array, double-check to see if the number of elements matches the number of rows
            if (is_array($vals)) {
                switch (true) {
                    // See if the expression returned more results, than there were rows. If so, it was also performed on
                    // the total rows. In this case, we need to slice them off and pass to set_column_values() separately.
                    // This only works, because evaluating an expression cannot change the number of data rows! This justifies
                    // the assumption, that any values after count_rows() must be total values.
                    case $this->countRows() < count($vals):
                        $totals = array_slice($vals, $this->countRows());
                        $vals = array_slice($vals, 0, $this->countRows());
                        break;
                    // If the expression returns fewer rows, we do not know, how to distribute them - unless it is
                    // actually a single value, which means we can place it in every row.
                    case $this->countRows() > count($vals):
                        $uniqueVals = array_unique($vals);
                        if (count($uniqueVals) === 1) {
                            $vals = array_pad($vals, $this->countRows(), $uniqueVals[0]);
                        }
                }
            }
            $this->setColumnValues($name, $vals, $totals);
        }
        
        if (! $postprocessorSorters->isEmpty()) {
            if ($this->isPaged() === true) {
                throw new DataSheetReadError($this, 'Cannot sort by columns from different data sources when using pagination: either increase page length or filter data to fit on one page!');
            }
            $this->sort($postprocessorSorters);
        }
        
        // Read nested data
        foreach ($this->getColumns() as $col) {
            if (null === $col->getNestedDataTemplateUxon()) {
                continue;
            }
            $this->dataReadNestedSheet($col);            
        }
        
        $this->getWorkbench()->eventManager()->dispatch(new onReadDataEvent(
            $this,
            null,
            0,
            $result->getAffectedRowsCounter()
        ));
        
        return $result->getAffectedRowsCounter();
    }
    
    protected function dataReadInitQueryBuilder(MetaObjectInterface $object) : QueryBuilderInterface
    {
        if ($object->isReadable() === false) {
            throw new DataSheetReadError($this, 'Cannot read data for object ' . $object->getAliasWithNamespace() . ': object is marked as not readable in model!', '73H79S1');
        }
        
        // create new query for the main object
        $query = QueryBuilderFactory::createForObject($object);
        
        foreach ($this->getColumns() as $col) {
            if ($col->getExpressionObj()->isMetaAttribute() === true && $col->getAttribute()->isReadable() === false) {
                continue;
            }
            $this->dataReadAddColumnToQuery($col, $query);
            foreach ($col->getTotals()->getAll() as $row => $total) {
                $query->addTotal($col->getAttributeAlias(), $total->getAggregator(), $row);
            }
        }
        
        // Ensure, the columns with system attributes are always in the select if a row represents a
        // single UID. Adding system attributes does not make sense for aggregated rows as it is 
        // unclear, how they should be aggregated.
        // We have a similar logic in FormToolbar::addSystemAttributeWidgets() where a Form widget is automatically
        // given hidden inpiuts for all system attributes. These are using default aggregators.
        // IDEA #system-attributes add a centralize mechanism to ensure system attributes are always present?
        // FIXME With growing numbers of behaviors and system attributes, this becomes a pain, as more and more possibly
        // aggregated columns are added automatically - even if the sheet is only meant for reading. Maybe we should let
        // the code creating the sheet add the system columns. The behaviors will produce errors if this does not happen
        // anyway.
        if ($this->hasAggregateAll() === false) {
            foreach ($object->getAttributes()->getSystem()->getAll() as $attr) {
                if (! $this->getColumns()->getByAttribute($attr)) {
                    // Check if the system attribute has a default aggregator if the data sheet is being aggregated
                    if ($this->hasAggregations() && $attr->getDefaultAggregateFunction()) {
                        $col = $this->getColumns()->addFromExpression($attr->getAlias() . DataAggregation::AGGREGATION_SEPARATOR . $attr->getDefaultAggregateFunction(), null, true);
                    } else {
                        $col = $this->getColumns()->addFromAttribute($attr, true);
                    }
                    $this->dataReadAddColumnToQuery($col, $query);
                }
            }
        }
        
        // Look for conditions based on related expressions that cannot be read by the query and try to get 
        // their values here by reading them separately. 
        $foreignConditions = [];
        foreach ($this->getFilters()->getConditionsRecursive() as $cond) {
            // FIXME #condition-group-with-base check if all conditions belong to the DataSheets object!
            if ($cond->getExpression()->isMetaAttribute()) {
                $condAttr = $cond->getExpression()->getAttribute();
                if (! $condAttr->getRelationPath()->isEmpty() && ! $query->canReadAttribute($condAttr)) {
                    $foreignConditions[] = $cond;
                }
            }
        }
        // If there are no foreign conditions, just pass the filters of the data sheet to the query.
        // If foreign conditions are found, replace them with IN conditions on the foreign key in this
        // object (the relations left key attribute) having explicit key values. These key values
        // are read separately in the foreach() below. This should even work for relations over multiple
        // data sources as the $condDS might again use this technique resolve its foreign conditions, etc.
        if (empty($foreignConditions)) {
            $queryFilters = $this->getFilters();
        } else {
            $queryFilters = $this->getFilters()->copy();
            foreach ($foreignConditions as $foreignCond) {
                /* @var $cond \exface\Core\CommonLogic\Model\Condition */
                foreach ($queryFilters->getConditionsRecursive() as $cond) {
                    // FIXME #condition-group-with-base check if all conditions belong to the DataSheets object!
                    if ($cond->exportUxonObject()->toArray() === $foreignCond->exportUxonObject()->toArray()) {
                        if ($foreignCond->isEmpty()) {
                            $queryFilters->removeCondition($cond);
                        }
                        $condAttr = $cond->getExpression()->getAttribute();
                        $condRelPath = $condAttr->getRelationPath();
                        if (! $condRelPath->isEmpty()) {
                            $condRel = $condRelPath->getRelationFirst();
                            $condDS = DataSheetFactory::createFromObject($condRel->getRightObject());
                            $condCol = $condDS->getColumns()->addFromAttribute($condRel->getRightKeyAttribute());
                            $condDS->getFilters()->addConditionFromExpression($cond->getExpression()->rebase($condRel->getAliasWithModifier()), $cond->getValue(), $cond->getComparator());
                            $condDS->dataRead();
                            $newCond = ConditionFactory::createFromAttribute($condRel->getLeftKeyAttribute(), implode($condAttr->getValueListDelimiter(), array_filter(array_unique($condCol->getValues()))), ComparatorDataType::IN);
                            if ($newCond->getExpression()->getAttribute()->isFilterable() === false) {
                                throw new DataSheetReadError($this, 'Cannot use corss-data-source filter "' . $cond->toString() . '" for object ' . $this->getMetaObject()->__toString() . ': the foreign key ' . $newCond->getExpression()->getAttribute()->getAliasWithRelationPath() . ' is not filterable according to the metamodel!');
                            }
                            $queryFilters->replaceCondition($cond, $newCond);
                        }
                    }
                }
            }
        }
        
        // Set explicitly defined filters
        $query->setFiltersConditionGroup($queryFilters);
        // Add filters from the contexts
        try {
            foreach ($this->exface->getContext()->getScopeApplication()->getFilterContext()->getConditions($object) as $cond) {
                $query->addFilterCondition($cond);
            }
        } catch (ContextAccessDeniedError $e) {
            // ignore if access to context denied
        }
        
        // set aggregations
        foreach ($this->getAggregations() as $aggr) {
            if (! $query->canReadAttribute($object->getAttribute($aggr->getAttributeAlias()))) {
                throw new DataSheetReadError($this, 'Cannot apply aggregation "' . $aggr->getAttributeAlias() . '": Aggregations over attributes in other data sources, than the man sheet object are currently not supported!');
            }
            $query->addAggregation($aggr->getAttributeAlias());
        }
        
        return $query;
    }

    protected function dataReadNestedSheet(DataColumnInterface $column) : int
    {
        if (! $column->isNestedData()) {
            throw new InvalidArgumentException('Cannot read nested data for data sheet column "' . $column->getName() . '": invalid column data type "' . $column->getDataType()->getAliasWithNamespace() . '"! Expecting type "exface.Core.DataSheet" or a derivative!');
        }

        $relPathToNestedSheet = RelationPathFactory::createFromString($this->getMetaObject(), $column->getAttributeAlias());
        $relPathFromNestedSheet = $relPathToNestedSheet->reverse();
        $relThisSheetKeyAttr = $relPathFromNestedSheet->getRelationLast()->getRightKeyAttribute();
        $relThisSheetKeyCol = $this->getColumns()->getByAttribute($relThisSheetKeyAttr);
        if (! $relThisSheetKeyCol) {
            throw new DataSheetWriteError($this, 'Cannot read nested data - missing key value in main data sheet!');
        }

        // Instantiate a subsheet from the value
        $nestedSheet = DataSheetFactory::createSubsheetFromUxon(
            $this, // parent
            $column->getNestedDataTemplateUxon(), // subsheet UXON
            $relPathFromNestedSheet->toString(), // JOIN key alias in subsheet
            $relThisSheetKeyCol->getAttributeAlias(), // JOIN key alias in parent
            $relPathToNestedSheet //relation path from parent sheet to nested sheet
        );

        // Add a column with the relation to the parent sheet
        if (! $relNestedSheetCol = $nestedSheet->getColumns()->getByExpression($relPathFromNestedSheet->toString())) {
            $relNestedSheetCol = $nestedSheet->getColumns()->addFromExpression($relPathFromNestedSheet->toString());
        }
        
        $filterVals = array_unique($relThisSheetKeyCol->getValues());
        $nestedSheet->getFilters()->addConditionFromValueArray($relPathFromNestedSheet->toString(), $filterVals);
        
        // Filter the nested data using filters from the parent sheet if
        // - condition is not empty
        // - AND (
        //  - condition is based on the nested object (e.g. special filters, that are explicitly based not on the object
        //  of their data widget)
        //  - OR (
        //      - condition has a relation path, and it starts with the relation to the nested sheet
        //      - AND condition has `apply_to_aggregates` set to TRUE
        //  )
        // )
        // - condition group is based on the nested object (e.g. condition groups with a base relation path from the
        // nested sheet ot this sheet)
        // 
        // IDEA should we somehow make this configurable? It is hard for the designer to understand, which filters
        // will apply to nested data and which won't
        // NOTE: right now only level-1 conditions are applied - no nested condition groups. It is unclear, how
        // to apply nested groups reliably as they might include conditions, that cannot be rebased.
        $nestedObj = $nestedSheet->getMetaObject();
        foreach ($this->getFilters()->getConditions() as $cond) {
            if ($cond->isEmpty()) {
                continue;
            }
            $condExpr = $cond->getExpression();
            if (! $condExpr->isMetaAttribute()) {
                continue;
            }
            $condAttr = $condExpr->getAttribute();
            switch (true) {
                // If the condition is already based on the object of the nested data, use it as-is
                case $nestedObj->is($condExpr->getMetaObject()):
                    $nestedSheet->getFilters()->addCondition($cond);
                    break;
                // If the condition has a relation and that relation "goes through" the object of the nested data,
                // rebase it and use it
                case $condAttr->isRelated()
                && $condAttr->getRelationPath()->startsWith($relPathToNestedSheet)
                && $cond->willApplyToAggregatedValues():
                try {
                    $nestedCond = $cond->rebase($relPathToNestedSheet);
                    $nestedSheet->getFilters()->addCondition($nestedCond);
                } catch (ExpressionRebaseImpossibleError $e) {
                        continue 2;
                }
                    break;
                // Ignore any other conditions
                default:
                    continue 2;
            }
        }
        foreach ($this->getFilters()->getNestedGroups() as $nestedGrp) {
            switch (true) {
                case $nestedGrp->getBaseObject() === $nestedSheet->getMetaObject():
                    $pathToGrp = $nestedGrp->getBaseRelationPathFrom($this->getMetaObject());
                    if ($pathToGrp) {
                        $nestedSheet->getFilters()->addNestedGroup($nestedGrp->rebase($pathToGrp));
                    }
                    break;
                // TODO what about nested groups based on this sheet's object?
                // We could rebase them, but there is no way to control if they should apply to nested sheets or not.
                // Maybe we should ONLY allow foreign-object condition groups and not individual conditions? We could
                // guarantee, that all children of a group share the same base object - that would probably reduce
                // complexity and also make filtering conditions in QueryPartFilterGroup::createQueryPartFromConditionGroup()
                // not necessary anymore. 
                default:
                    continue 2;
            }
        }
        
        $counter = $nestedSheet->dataRead();
        
        foreach ($relThisSheetKeyCol->getValues() as $rowIdx => $thisSheetKey) {
            $rowIdxs = $relNestedSheetCol->findRowsByValue($thisSheetKey);
            $rows = $nestedSheet->getRowsByIndex($rowIdxs);
            $column->setValue($rowIdx, [
                'oId' => $nestedSheet->getMetaObject()->getId(),
                'rows' => array_values($rows)
            ]);
        }

        return $counter;
    }

    public function countRows() : int
    {
        return count($this->rows);
    }

    /**
     *
     * {@inheritdoc}
     *
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::dataSave()
     */
    public function dataSave(DataTransactionInterface $transaction = null) : int
    {
        if ($this->hasUidColumn(false) === true) {
            return $this->dataUpdate(true, $transaction);
        } else {
            return $this->dataCreate(true, $transaction);
        }
    }

    /**
     *
     * {@inheritdoc}
     *
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::dataUpdate()
     */
    public function dataUpdate(bool $create_if_uid_not_found = false, DataTransactionInterface $transaction = null) : int
    {
        if ($this->getMetaObject()->isWritable() === false) {
            throw new DataSheetWriteError($this, 'Cannot update data for object ' . $this->getMetaObject()->getAliasWithNamespace() . ': object is not writeable!', '70Y6HAK');
        }
        
        $counter = 0;
        
        // Start a new transaction, if not given
        if (! $transaction) {
            $transaction = $this->getWorkbench()->data()->startTransaction();
            $commit = true;
        } else {
            $commit = false;
        }

        // Fire OnBeforeSaveData to give behaviors the chance to see the data to-be-update before anything is done with it
        $eventBefore = $this->getWorkbench()->eventManager()->dispatch(
            new OnBeforeSaveDataEvent($this, $transaction, OnBeforeSaveDataEvent::OPERATION_UPDATE)
        );
        if ($eventBefore->isDefaultPrevented() === true) {
            // IDEA not sure, if it would be correct to fire OnSaveData here?
            if ($commit && ! $transaction->isRolledBack()) {
                $transaction->commit();
            }
            return $counter;
        }
        
        // Check if the data source already contains rows with matching UIDs
        $update_ds = null;
        // Rows created here are counted separately to avoid counting them again as updates below
        $createdCnt = 0;
        /* @var int[] $rowIdxsToCreate array of row indexes of $this, that are to be created instead of an update */
        $rowIdxsToCreate = [];
        if ($create_if_uid_not_found === true) {
            if ($thisUidCol = $this->getUidColumn()) {
                // Find rows, that do not have a UID value
                $emptyUidRows = $thisUidCol->findRowsByValue('');
                // Create another data sheet selecting those UIDs currently present in the data source
                $uid_check_ds = DataSheetFactory::createFromObject($this->getMetaObject());
                $uid_check_ds->getColumns()->add($thisUidCol->copy());
                $uid_check_ds->getFilters()->addConditionFromColumnValues($thisUidCol);
                $uid_check_ds->dataRead();
                $missing_uids = $thisUidCol->diffValues($uid_check_ds->getUidColumn());
                // Filter away empty UID values, because we already have them in $emptyUidRows
                $missing_uids = array_filter($missing_uids);
                if (! empty($missing_uids) || ! empty($emptyUidRows)) {
                    // Create a separated data sheet for the new rows
                    $create_ds = $this->copy()->removeRows();
                    // For non-empty missing UIDs just add the entire row
                    foreach ($missing_uids as $missing_uid) {
                        $missingUidIdx = $thisUidCol->findRowByValue($missing_uid);
                        $rowIdxsToCreate[] = $missingUidIdx;
                        $create_ds->addRow($this->getRow($missingUidIdx));
                    }
                    // For rows with empty UIDs we will need to remember the index of
                    // each row, so we can update it with the created UID once we've received
                    // them back from the data source.
                    $emptyUidRowsInCreateSheet = [];
                    foreach ($emptyUidRows as $emptyUidIdx) {
                        // Since we may already have rows in the $create_ds, that have non-empty
                        // UIDs, we need get the exact index of the inserted row (not just
                        // count them starting with 0) - that is the next index since rows
                        // are always numbered sequentially.
                        $emptyUidRowsInCreateSheet[] = $create_ds->countRows();
                        $rowIdxsToCreate[] = $emptyUidIdx;
                        $create_ds->addRow($this->getRow($emptyUidIdx), false, false);
                    }
                    try {
                        $createdCnt = $create_ds->dataCreate(false, $transaction);
                        // Now update the columns of the original sheet with values from the create-sheet
                        // on all rows, that previously did not have a UID value. Doing this for all
                        // mutual columns instead of just the UID ensures, that default values and
                        // those altered by behaviors are not lost
                        foreach ($create_ds->getColumns() as $create_col) {
                            if ($col = $this->getColumns()->getByExpression($create_col->getExpressionObj())) {
                                foreach ($emptyUidRowsInCreateSheet as $i => $r) {
                                    $col->setValue($emptyUidRows[$i], $create_col->getValue($r));
                                }
                                // Also make sure to update all subsheets in the original data after the respective
                                // rows were created because these subsheets also received UIDs. Otherwise, if another
                                // update is done on the original sheet, subsheet rows will be treated as new ones
                                // and will be recreated. This has caused problems with file attachments, that have
                                // the attachment table UIDs in their file paths - recreating the attachment rows
                                // lead to saving files multiple times or to orphans if the FileAttachmentBehavior
                                // was configured to not actually delete the files.
                                // TODO wouldn't it actually be better to update ALL values in the original sheet?
                                // Right now it is only done if the UID was empty or the column is a subsheet. But
                                // why???
                                if ($col->isNestedData()) {
                                    foreach ($create_col->getValues() as $createdIdx => $value) {
                                        $col->setValue($rowIdxsToCreate[$createdIdx], $value);
                                    }
                                }
                            }
                        }
                        
                        /*
                         * - update(rows 101,102,103,104,201)
                         *  - create(2rows due to missing UIDs: 103,104)
                         *      - OnBeforeCreate OrderingBehavior sorts and modifies rows 103,104
                         *      - OnAfterCreate OrderingBehavior inserts 2rows, but needs to update (move) existing 101,102
                         *          - update(rows 101,102,103,104) during sorting
                         *  - create finished, created rows 103,104 merged into update-sheet. 
                         *  BUT 101,102 are now out of sync between the original update-sheet and the db causing a 
                         *  TimeStamping-error.
                         *  - FIX: we need to update 101 and 102 in the update-sheet.
                         *      a) we could put them into the create-sheet and use the existing update-mechanics
                         *      b)      
                         */
                        
                        /* FIXME #update-create-separation make separate $update_ds. See DevMan #
                        $update_ds = $this->copy();
                        // We remove all rows from the update sheet, that were created during this step,
                        // to avoid duplicate transforms and unnecessary work. Having freshly created rows
                        // updated right away can also cause duplicates in the work of behaviors
                        $update_ds->removeRows($rowIdxsToCreate);
                        // TODO if there are no rows left for a real update, maybe exit here? Do we need the OnUpdate
                        // in this case???
                        */
                    } catch (DataSheetMissingRequiredValueError | DataSheetInvalidValueError $e) {
                        // If the create-operation failed due to missing values, we will need to
                        // tell the user where they are in the original sheet (as the user does not
                        // know anything about our additional create-sheet!). Here we calculate
                        // the original sheet's row numbers an rethrow the exception with these
                        if (null !== $brokenRowsInCreateSheet = $e->getRowIndexes()) {
                            $brokenRowIdxs = [];
                            $createSheetUidCol = (! empty($missing_uids) ? $create_ds->getUidColumn() : null);
                            foreach ($brokenRowsInCreateSheet as $brokenCreateIdx) {
                                // If the create was due to missing UIDs, see if the error originated
                                // from one of the first.
                                if ($createSheetUidCol !== null && null !== $brokenUid = $createSheetUidCol->getValue($brokenCreateIdx)) {
                                    $brokenRowIdxs = array_merge($brokenRowIdxs, $this->getUidColumn()->findRowsByValue($brokenUid));
                                } else {
                                    // If not, find the corresponding row among those with empty UID
                                    $brokenRowIdxs[] = $emptyUidRows[array_search($brokenCreateIdx, $emptyUidRowsInCreateSheet)];
                                }
                            }
                        }
                        $eClass = get_class($e);
                        throw new $eClass($this, null, null, $e, $e->getColumnName(), $brokenRowIdxs);
                    }
                }
            } else {
                throw new DataSheetWriteError($this, 'Creating rows from an update statement without a UID-column not supported yet!', '6T5VBHF');
            }
        } 
        
        // FIXME #update-create-separation currently $update_ds is not created, so it will always be $this
        if($update_ds === null ) {
            $update_ds = $this;
        }
        // Rows, that existed before and are really updated (not just created above)
        $rowIdxsToUpdate = array_diff(array_keys($this->getRows()), $rowIdxsToCreate);
        
        // Fire OnBeforeUpdateDataEvent to allow additional checks, manipulations or custom update logic
        // Fire it after the create to be sure every row has UIDs now and are actually updates
        $eventBefore = $update_ds->getWorkbench()->eventManager()->dispatch(new OnBeforeUpdateDataEvent($update_ds, $transaction, $create_if_uid_not_found));
        if ($eventBefore->isPreventUpdate() === true) {
            // IDEA not sure, if it would be correct to fire OnUpdateData here?
            if ($commit && ! $transaction->isRolledBack()) {
                $transaction->commit();
            }
            return $update_ds->countRows();
        }
        
        // After all preparation is done, check to see if there are any rows to update left
        if ($update_ds->isEmpty()) {
            return $createdCnt;
        }
        
        // Create a query
        $query = QueryBuilderFactory::createForObject($update_ds->getMetaObject());
        
        // Add columns with fixed values to the data sheet
        $processed_relations = array();
        foreach ($update_ds->getColumns() as $col) {
            if (! $col->getAttribute()) {
                // throw new MetaAttributeNotFoundError($update_ds->getMetaObject(), 'Cannot find attribute for data sheet column "' . $col->getName() . '"!');
                continue;
            }
            
            // Fetch all attributes with fixed values and add them to the sheet if not already there
            
            // Make sure to search for fixed values for each object once only. To do so, remember the
            // relation paths. Direct attributes will produce an empty relation path - `""`, so direct
            // attributes will only will examied once too.
            $rel_path = $col->getAttribute()->getRelationPath()->toString();
            if (array_key_exists($rel_path, $processed_relations)) {
                continue;
            }
            
            // If there is a relation path, but the column contains subsheets, it's data will
            // be treated in the subsheet, so we don't need to process it here.
            if ($col->isNestedData()) {
                continue;
            }
            
            // Same goes for attributes, that the current query builder cannot handel
            if (! $query->canReadAttribute($col->getAttribute())) {
                continue;
            }
            
            // Since updating an attribute also means updating the corresponding object, we need
            // to apply fixed values to every attribute of the object. Note, that the updated
            // attribute may be a related one, so we need to add fixed attributes of it's (related)
            // object.
            /* @var $attr \exface\Core\Interfaces\Model\MetaAttributeInterface */
            foreach ($col->getAttribute()->getObject()->getAttributes() as $attr) {
                if ($fixedExpr = $attr->getFixedValue()) {
                    $alias_with_relation_path = RelationPath::join($rel_path, $attr->getAlias());
                    if (! $fixedCol = $update_ds->getColumn($alias_with_relation_path)) {
                        $fixedCol = $update_ds->getColumns()->addFromExpression($alias_with_relation_path, NULL, true);
                        if ($update_ds !== $this) {
                            $this->getColumns()->addFromExpression($alias_with_relation_path, NULL, true);
                        }
                    } elseif ($fixedCol->getIgnoreFixedValues()) {
                        continue;
                    }
                    $fixedCol->setValuesByExpression($fixedExpr);
                }
            }
            $processed_relations[$rel_path] = true;
        }

        $eventBefore = $update_ds->getWorkbench()->eventManager()->dispatch(
            new OnBeforeUpdateDataWriteEvent($update_ds, $transaction, $create_if_uid_not_found)
        );
        if ($eventBefore->isPreventUpdate() === true) {
            // IDEA not sure, if it would be correct to fire OnUpdateData here?
            if ($commit && ! $transaction->isRolledBack()) {
                $transaction->commit();
            }
            return $update_ds->countRows();
        }
        
        // Add filters to the query
        $query->setFiltersConditionGroup($update_ds->getFilters());
        
        // Add values to the query
        // At this point, it is important to understand, that there are different types of update data sheets possible:
        // - A "regular" sheet with one row per object identified by the UID column. In this case, that object needs to be updated by values from
        // the corresponding columns
        // - A data sheet with a single row and no UID column, where the values of that row should be saved to all object matching the filter
        // - A data sheet with a single row and a UID column, where the one row references multiple object explicitly selected by the user (the UID
        // column will have one cell with a list of UIDs in this case.
        $sheetHasUidValues = $update_ds->hasUidColumn(true);
        $relatedSheets = [];
        foreach ($update_ds->getColumns() as $col) {
            if (! $col->getExpressionObj()->isMetaAttribute()) {
                // Skip columns, that do not represent a meta attribute
                continue;
            } 
            
            $columnAttr = $col->getAttribute();
            switch (true) {
                // Skip read-only attributes unless it is the UID column (which will be used as a filter later on)
                case $col->isWritable() === false && ($update_ds->hasUidColumn() === true && $col === $update_ds->getUidColumn()) === false:
                    continue 2;
                // Update nested sheets - i.e. replace all rows in the data source, that are related to
                // the each row of the main sheet with the nested rows here.
                // NOTE: the attribute of a column with a subsheet will always have a relation because the attribute
                // is the foreign key in the subsheet. Here we need to check, if each row in that subsheet only belongs
                // to exactly one row of this sheet. This is important because otherwise we cannot just replace the
                // rows as they might belong elsewhere too! Technically this means, the relation from the subsheet to
                // this sheet must be unambiguous or the relation from this to subsheet must be unambiguous in reverse.
                // TODO this seems to work differently to dataCreate() - why?
                case $col->isNestedData() && ($columnAttr->getRelationPath()->isEmpty() || $columnAttr->getRelationPath()->isUnambiguousInReverse()):
                    $update_ds->dataUpdateNestedSheets($col, $create_if_uid_not_found, $transaction);
                    continue 2; 
                // Update related columns, that the current query builder cannot write, as
                // subsheets too. Similarly to dataCreate()
                case ! $columnAttr->getRelationPath()->isEmpty() && ! $query->canReadAttribute($columnAttr):
                    // Move related columns to subsheets based on their objects
                    // Do it before handling nested sheets as nested sheets with
                    // multi-step relations should be moved to subsheets too!
                    
                    // Regular related data always goes into a subsheet
                    $relPath = $col->getAttribute()->getRelationPath();
                    $relSheetAttrAlias = $col->getAttribute()->getAlias();
                    
                    // Do not create a subsheet if it will not have any data - that would only cause errors. This
                    // check also allow optional subsheets - no values, no subsheet.
                    if ($col->isEmpty(true)) {
                        continue 2;
                    }
                    // Now we are ready to create a subsheet and pass data to it
                    if (null === $relSheet = $relatedSheets[$relPath->toString()]) {
                        $relSheet = DataSheetFactory::createSubsheet($update_ds, $relPath->getEndObject(), $relPath->getRelationLast()->getRightKeyAttribute()->getAlias(), $relPath->getRelationFirst()->getLeftKeyAttribute()->getAlias(), $relPath);
                        $relatedSheets[$relPath->toString()] = $relSheet;
                    }
                    $relSheet->getColumns()->addFromExpression($relSheetAttrAlias)->setValues($col->getValues());

                    continue 2;               
                // Skip columns with aggregate functions
                case DataAggregation::getAggregatorFromAlias($update_ds->getWorkbench(), $col->getExpressionObj()->toString()):
                    continue 2;
            }
            
            // If the column represents a required attribute, check if all rows have values.
            // If not, make sure empty values are ignored (cannot empty a required field!)
            $ignoreEmptyValues = false;
            if ($columnAttr->isRequired() === true && $col->hasEmptyValues() === true) {
                $ignoreEmptyValues = true;
            }
            
            // Use the UID column as a filter to make sure, only these rows are affected
            if ($columnAttr->getAliasWithRelationPath() === $update_ds->getMetaObject()->getUidAttributeAlias()) {
                $uidAttr = $update_ds->getMetaObject()->getUidAttribute();
                if (! $col->isEmpty(true)) {
                    $query->addFilterFromString($uidAttr->getAlias(), implode($uidAttr->getValueListDelimiter(), array_unique($col->getValues(false))), EXF_COMPARATOR_IN);
                }
                // Do not update the UID attribute if it is neither editable nor required
                // Note, that the UID values will still be passed to the query, however not as a
                // separate value query part, but rather as references for each other value.
                // See ValueQueryPart for details.
                if ($uidAttr->isEditable() === false && $uidAttr->isRequired() === false) {
                    continue;
                }
            }
            
            // Add all other columns to values
            // First check, if the attribute belongs to a related object
            if ($rel_path = $columnAttr->getRelationPath()->toString()) {
                if ($update_ds->getMetaObject()->getRelation($rel_path)->isForwardRelation()) {
                    $uid_column_alias = $rel_path;
                } else {
                    // $uid_column = $update_ds->getColumn($update_ds->getMetaObject()->getRelation($rel_path)->getLeftKeyAttribute()->getAliasWithRelationPath());
                    throw new DataSheetWriteError($this, 'Updating attributes from reverse relations ("' . $col->getExpressionObj()->toString() . '") is not supported yet!', '6T5V4HW');
                }
            } else {
                $uid_column_alias = $update_ds->getMetaObject()->getUidAttributeAlias();
            }
            
            // Now we know, the column represents a direct attribute. So add it to the query
            
            // If the data sheet has separate values per row (identified by the UID column), add all the values 
            // to the query. In this case, each object will get its own value.
            if ($sheetHasUidValues) {
                // However, we need to ensure, that there are UIDs for each value, even if the value belongs to a related object. 
                // If there is no appropriate UID column for updated related object, the UID values must be fetched from the data 
                // source using an identical data sheet, but having only the required uid column. Since the new data sheet is 
                // cloned, it will have exactly the same filters, order, etc. so we can be sure to fetch only those UIDs, that 
                // should have been in the original sheet. Additionally, we need to add a filter over the values of the original 
                // UID column, in case the user had explicitly selected some of the rows of the original data set.
                if (! $colObjectUidColumn = $update_ds->getColumns()->getByExpression($uid_column_alias)) {
                    $uid_data_sheet = $update_ds->copy();
                    $uid_data_sheet->getColumns()->removeAll();
                    $uid_data_sheet->getColumns()->addFromExpression($update_ds->getMetaObject()->getUidAttributeAlias());
                    $uid_data_sheet->getColumns()->addFromExpression($uid_column_alias);
                    $uid_data_sheet->getFilters()->addConditionFromString($update_ds->getMetaObject()->getUidAttributeAlias(), implode($update_ds->getUidColumn()->getAttribute()->getValueListDelimiter(), $update_ds->getUidColumn()->getValues()), EXF_COMPARATOR_IN);
                    $uid_data_sheet->dataRead();
                    $colObjectUidColumn = $uid_data_sheet->getColumn($uid_column_alias);
                }
                
                $values = $col->getValuesNormalized();
                $uids = $colObjectUidColumn->getValues(false);
                if ($ignoreEmptyValues) {
                    $columnTyle = $col->getDataType();
                    foreach ($values as $r => $val) {
                        if ($columnTyle->isValueEmpty($val)) {
                            unset($values[$r]);
                            unset($uids[$r]);
                        }
                    }
                }
                // add values to query if not empty by now
                if(!empty($values)) {
                    $query->addValues($col->getExpressionObj()->toString(), $values, $uids);
                }
            } else {
                // If there is only one value for the entire data sheet (no UIDs gived), add it to the query as a single column value.
                // In this case all object matching the filter will get updated by this value
                $query->addValue($col->getExpressionObj()->toString(), $col->getValuesNormalized()[0]);
            }
        }
        
        // Run the query
        $connection = $update_ds->getMetaObject()->getDataConnection();
        $transaction->addDataConnection($connection);
        try {
            $result = $query->update($connection);
            $updatedCnt = $result->getAffectedRowsCounter() ?? 0;
        } catch (\Throwable $e) {
            $transaction->rollback();
            $commit = false;
            throw new DataSheetWriteError($this, 'Data source error. ' . $e->getMessage(), null, $e);
        }
        
        // Handle subsheets with columns with relations
        foreach ($relatedSheets as $relPathStr => $relatedSheet) {
            if ($relatedSheet->getMetaObject()->isWritable() === false) {
                continue;
            }
            $relatedSheet = $update_ds->dataSavePrepareRelatedSheet($relPathStr, $relatedSheet);
            $relatedSheet->dataUpdate($create_if_uid_not_found, $transaction);
            // TODO update data in the main sheet with values from the related sheet - only for those columns with
            // corresponding relation path. This would make the main sheet also get default values and values altered
            // be behaviors. See if($create_if_uid_not_found) {...} in dataUpdate() for similar logic. Perhaps both
            // can be combined into a new method. Using joinLeft() does not work as it would add all sorts of system
            // columns of the related sheet too.
        }
        
        // TODO use $counter from create?
        if (null !== $allRowsCnt = $result->getAllRowsCounter()) {
            $this->setCounterForRowsInDataSource($allRowsCnt);
        } elseif ($result->hasMoreRows() === false) {
            $this->setCounterForRowsInDataSource($this->countRows());
        }

        // Fire after events BEFORE commit - @see \exface\Core\Interfaces\DataSheets\DataSheetInterface
        // IDEA prevent commit or even roll back here if the event default is prevented?
        $update_ds->getWorkbench()->eventManager()->dispatch(
            new OnUpdateDataEvent($update_ds, $transaction, $updatedCnt)
        );
        $this->getWorkbench()->eventManager()->dispatch(
            new OnSaveDataEvent($this, $transaction, OnBeforeSaveDataEvent::OPERATION_UPDATE)
        );

        if ($commit && ! $transaction->isRolledBack()) {
            $transaction->commit();
        }

        // If we separated update and created data we now need to put the really updated data back into the
        // main data sheet.
        /* TODO #update-create-separation currently $this !== $update_ds is always false because $update_ds is never really created
        if ($this !== $update_ds) {
            // Double-check if some columns where added during the update operation
            if ($update_ds->getColumns()->count() !== $this->getColumns()->count()) {
                foreach ($update_ds->getColumns() as $col) {
                    if (! $this->getColumns()->getByExpression($col->getExpressionObj())) {
                        $this->getColumns()->addFromExpression($col->getExpressionObj());
                    }
                }
            }
            // Now place the rows from the update-sheet to the respective positions in the main sheet.
            // We have saved these positions above while separating creates from updates
            foreach ($rowIdxsToUpdate as $updateRowIdx => $thisRowIdx) {
                $this->rows[$thisRowIdx] = $update_ds->getRow($updateRowIdx);
            }
        }
        */
        
        // Freshly created rows are also updated above, so they must not be counted twice: only rows
        // that existed before can add to the update count.
        if ($createdCnt > 0) {
            $updatedCnt = min($updatedCnt, count($rowIdxsToUpdate));
        }
        $counter = $createdCnt + $updatedCnt;
        
        return $counter;
    }
    
    /**
     * 
     * @param string $relPathStr
     * @param DataSheetInterface $relatedSheet
     * @throws DataSheetWriteError
     * @return DataSheetInterface
     */
    protected function dataSavePrepareRelatedSheet(string $relPathStr, DataSheetInterface $relatedSheet) : DataSheetInterface
    {
        $relatedKeyCol = $relatedSheet->getColumns()->addFromExpression($relatedSheet->getJoinKeyAliasOfSubsheet());
        try {
            $thisKeyCol = $relatedSheet->getJoinKeyColumnOfParentSheet();
        } catch (DataSheetColumnNotFoundError $e) {
            // If the foreign key column is not there, but is purely calculated, attempt
            // to calculate it here.
            // This is a really rare case, which arose only once: a file attachment object
            // had the path to the file calculated. Not sure, if this is a good idea at all,
            // but it worked
            $thisKeyAttr = $this->getMetaObject()->getAttribute($relPathStr);
            if ($thisKeyAttr->getObject() === $this->getMetaObject() && $thisKeyAttr->hasCalculation()) {
                $thisKeyCol = $this->getColumns()->addFromExpression($relPathStr);
                $thisKeyCol->setValuesByExpression($thisKeyCol->getAttribute()->getCalculationExpression());
            } else {
                throw new DataSheetWriteError($this, 'Cannot save subsheet for `' . $relPathStr . '`: missing relation key column `' . $relPathStr . '` in the main data sheet!');
            }
        }
        foreach ($thisKeyCol->getValues() as $r => $val) {
            $relatedKeyCol->setValue($r, $val);
        }
        return $relatedSheet;
    }
    
    /**
     * Update nested data for a main sheet column column with nested data sheets.
     * 
     * Replaces all rows in the data source, that are related to the each row of the 
     * main sheet with the nested rows here.
     * 
     * @param DataColumnInterface $column
     * @param DataTransactionInterface $transaction
     * 
     * @throws InvalidArgumentException
     * @throws DataSheetWriteError
     * 
     * @return int
     */
    protected function dataUpdateNestedSheets(DataColumnInterface $column, bool $createIfUidNotFound, DataTransactionInterface $transaction) : int
    {
        $counter = 0;
        
        if (! $column->isNestedData()) {
            throw new InvalidArgumentException('Cannot update nested data for data sheet column "' . $column->getName() . '": invalid column data type "' . $column->getDataType()->getAliasWithNamespace() . '"! Expecting type "exface.Core.DataSheet" or a derivative!');
        }
        
        foreach ($column->getValues(false) as $rowNr => $sheetArr) {
            if (! $sheetArr) {
                continue;
            }
            
            // Use the dataReplaceByFilters() method to do the replacement. This will ensure, that
            // removed rows will be deleted from the data source - ultimately removing all rows
            // if the new nested sheet is empty.
            // Using dataReplaceByFilters() requires, that there is a filter over the relation to
            // the main sheet and that every nested row has a value in the foreign-key column of
            // that relation. The latter is actually only required if we are going to create new
            // rows, but at this point, we don't know, if this is going to be neccessary. On the
            // other hand, adding a key-column to every row also makes sure, they all really do belong
            // the main sheet's row.
            $relPathToNestedSheet = RelationPathFactory::createFromString($this->getMetaObject(), $column->getAttributeAlias());
            $relPathFromNestedSheet = $relPathToNestedSheet->reverse();
            $relThisSheetKeyAttr = $relPathFromNestedSheet->getRelationLast()->getRightKeyAttribute();
            $relThisSheetKeyCol = $this->getColumns()->getByAttribute($relThisSheetKeyAttr);
            $relThisKeyVal = $relThisSheetKeyCol->getCellValue($rowNr);
            if (! $relThisSheetKeyCol || $relThisKeyVal === '' || $relThisKeyVal === null) {
                throw new DataSheetWriteError($this, 'Cannot update nested data - missing key value in main data sheet!');
            }
            
            // Instantiate a subsheet from the value
            $nestedSheet = DataSheetFactory::createSubsheetFromUxon(
                $this, // parent
                UxonObject::fromAnything($sheetArr), // subsheet UXON
                $relPathFromNestedSheet->toString(), // JOIN key alias in subsheet
                $relThisSheetKeyCol->getAttributeAlias(), // JOIN key alias in parent
                $relPathToNestedSheet //relation path from parent sheet to nested sheet
            );
            
            $nestedSheet->getFilters()->addConditionFromString($relPathFromNestedSheet->toString(), $relThisKeyVal, ComparatorDataType::EQUALS);
            
            // If the nested data is empty (or even has rows, but no values), simply delete any nested data
            // Don't process this subesheet any further as the next step would add a relation column, which would
            // make the sheet not empty anymore. Continue with the next subsheet.
            if ($nestedSheet->isEmpty(true)) {
                $counter += $nestedSheet->dataDelete($transaction); 
                continue;
            }
            
            // Add a column with the relation to the parent sheet
            if (! $relNestedSheetCol = $nestedSheet->getColumns()->getByExpression($relPathFromNestedSheet->toString())) {
                $relNestedSheetCol = $nestedSheet->getColumns()->addFromExpression($relPathFromNestedSheet->toString());
            }
            $relNestedSheetCol->setValues($relThisKeyVal);
            
            // If the nested sheet does not have a UID column, or it is completely empty we should still check, if
            // the data source already has corresponding rows - read all of them and try to match the contents against
            // the subsheet data at hand. If they match, give the subsheet row the UID.
            // TODO this is known to cause problems with subsheets of object with FileAttachmentBehavior (e.g. a
            // ImageGallery with instant_upload:false. The subsheet contains the FILE__CONTENTS column and the
            // logic below attempts to filter for it. But attachments will mostly save their files to a path
            // containing the UID or another identifier of the attachment, so when there is no UID in the attachment
            // subsheet, there is also not file path. The filter leads to a full-scan of the base path then which
            // is useless and very slow. Maybe we should 
            if (! $nestedSheet->hasUidColumn(true) && $nestedSheet->getMetaObject()->hasUidAttribute()) {
                // If the nested sheet has data, try to find the corresponding UID values in the data source
                if (! $nestedSheet->isEmpty() && $nestedSheet->getMetaObject()->isReadable()) {
                    // Add a UID column to the original nested sheet to store looked up values
                    // Need to add it here explicitly to make sure it exists even if we don't find
                    // any UIDs, which would mean all nested rows are new ones!
                    $nestedSheet->getColumns()->addFromUidAttribute();
                    
                    // Make a copy of the nested sheet
                    $nestedUidSheet = $nestedSheet->copy();
                    // Add filters for every column in the original nested sheet
                    foreach ($nestedSheet->getColumns() as $col) {
                        // Skip the column with the relation to the main heet because we
                        // added filters for it in the previous step
                        if ($relNestedSheetCol === $col) {
                            continue;
                        }
                        if ($col->isAttribute()) {
                            // Filter the UID-lookup sheet using values of all filterable columns unless they are
                            // relations. Relations might produce foreign filters, that often lead to unexpected
                            // issues or just performance drops. See explanation above.
                            // IDEA Theoretically we could check, if the related filter will be a foreign filter
                            // and only exclude it then. It is not quite clear, if we really need to filter over
                            // relatded data - if it helps or not.
                            if ($col->getAttribute()->isFilterable() && ! $col->getAttribute()->isRelated() && ! $col->isNestedData()) {
                                $nestedUidSheet->getFilters()->addConditionFromColumnValues($col);
                            }
                        }
                    }
                    // Read the data
                    $nestedUidSheet->dataRead();
                    // Now we have read all rows from the data source, that have the same values as
                    // the nested sheet in all columns except the UID
                    // NOTE: the read data might also contain other system colums!
                    $nestedUidColName = $nestedUidSheet->getUidColumnName();
                    foreach ($nestedUidSheet->getRows() as $nestedUidRow) {
                        $nestedUid = $nestedUidRow[$nestedUidColName];
                        // Ignore empty UIDs. This has been the case, when the child object has an SQL_READ_FROM
                        // property that is a view listing all possible values without UIDs. This approach can
                        // be used to create checklists.
                        if ($nestedUid === null || $nestedUid === '') {
                            continue;
                        }
                        // Now find rows in the original nested sheet, that have the same values
                        // as this rows of the read sheet and give them the UID of this freshly read row.
                        // To do this we strip off everything from the row, that is not present in
                        // the original sheet and the UID value of course too.
                        unset($nestedUidRow[$nestedUidColName]);
                        foreach (array_keys($nestedUidRow) as $cn) {
                            if (! $nestedSheet->getColumns()->get($cn)) {
                                unset($nestedUidRow[$cn]);
                            }
                        }
                        // Search for matching rows of the original sheet
                        $nestedSheetIdxs = $nestedSheet->findRowsByValues($nestedUidRow);
                        // If it's a single row exactly - we would end up with non-unique UIDs which is bad...
                        if ((empty($nestedSheetIdxs) && $createIfUidNotFound === false) || count($nestedSheetIdxs) > 1) {
                            throw new DataSheetWriteError($this, 'Cannot process subsheet for "' . $column->getAttributeAlias() . '": UID count mismatch!');
                        }
                        // If everything worked well, put the UID into the original nested sheet
                        if (! empty($nestedSheetIdxs)) {
                            $nestedSheet->setCellValue($nestedUidColName, $nestedSheetIdxs[0], $nestedUid);
                        }
                    }
                }
            } // end if no UID column
            
            $counter += $nestedSheet->dataReplaceByFilters($transaction, true, false);
        } // Continue with the next subsheet
        
        return $counter;
    }

    /**
     *
     * {@inheritdoc}
     *
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::dataReplaceByFilters()
     */
    public function dataReplaceByFilters(DataTransactionInterface $transaction = null, bool $delete_redundant_rows = true, bool $update_by_uid_ignoring_filters = true) : int
    {
        // Start a new transaction, if not given
        if (! $transaction) {
            $transaction = $this->getWorkbench()->data()->startTransaction();
            $commit = true;
        } else {
            $commit = false;
        }
        
        $eventBefore = $this->getWorkbench()->eventManager()->dispatch(new OnBeforeReplaceDataEvent($this, $transaction));
        if ($eventBefore->isPreventReplace() === true) {
            return 0;
        }
        
        $deleteCnt = 0;
        $updateCnt = 0;
        if ($delete_redundant_rows) {
            
            // Can't delete if not filters set, as there is no way to diff sheet and data source.
            if ($this->getFilters()->isEmpty() === true) {
                throw new DataSheetWriteError($this, 'Cannot delete redundant rows while replacing data if no filter are defined! This would delete ALL data for the object "' . $this->getMetaObject()->getAliasWithNamespace() . '"!', '6T5V4TS');
            }
            
            // If thee sheet is empty, we simply need to delete everything matching the filter
            // - that's it, no need to do anything else.
            if ($this->isEmpty(true) === true) {
                return $this->dataDelete($transaction);
            } 
            
            // No we know, the sheet has filters and rows, so let's proceed with diffing.
            if ($this->hasUidColumn() === true) {
                $redundant_rows_ds = $this->copy();
                $redundant_rows_ds->getColumns()->removeAll();
                $uid_column = $this->getUidColumn()->copy();
                $redundant_rows_ds->getColumns()->add($uid_column);
                $redundant_rows_ds->dataRead();
                $redundant_rows = $redundant_rows_ds->getUidColumn()->diffValues($this->getUidColumn());
                if (! empty($redundant_rows)) {
                    $delete_ds = DataSheetFactory::createFromObject($this->getMetaObject());
                    $delete_col = $uid_column->copy();
                    $delete_ds->getColumns()->add($delete_col);
                    $delete_ds->getUidColumn()->removeRows()->setValues(array_values($redundant_rows));
                    $deleteCnt += $delete_ds->dataDelete($transaction);
                }
            } else {
                throw new DataSheetWriteError($this, 'Cannot delete redundant rows while replacing data for "' . $this->getMetaObject()->getAliasWithNamespace() . '": data sheet has no UID, so there is no way to compare its rows to the data source reliably.', '6T5V5EB');
            }
        }
        
        // If we need to update records by UID and we have a non-empty UID column, we need to remove all filters to make sure the update
        // runs via UID only. Thus, the update is being performed on a copy of the sheet, which does not have any filters. In all other
        // cases, the update should be performed on the original data sheet itself.
        if ($update_by_uid_ignoring_filters === true && $this->hasUidColumn(true) === true) {
            $update_ds = $this->copy();
            $update_ds->getFilters()->removeAll();
        } else {
            $update_ds = $this;
        }
        
        // IDEA we had check for related data at this point and an error if the sheet had related column with
        // the aim to make these cases visible to the user and avoid useless updates. However it did not work
        // out. It turned out, having related data is actually IMPORTANT for the FileAttachmentBehavior
        // that handles related data (e.g. __content of the attachment) separately. Similarly, other event
        // handlers might be interested in the related data. So the problem remains: if we have related column
        // (like PRODUCT__NAME for a ORDER_POS object), they get updated here too, but this is absolutely not
        // obvious for the app designer. Indeed, it is very hard to understand, why the timestamps of related
        // objects get updated in these cases.

        $updateCnt = $update_ds->dataUpdate(true, $transaction);
        
        // Fire after-update event BEFORE commit - @see \exface\Core\Interfaces\DataSheets\DataSheetInterface
        $this->getWorkbench()->eventManager()->dispatch(new OnReplaceDataEvent($this, $transaction));
        
        if ($commit && ! $transaction->isRolledBack()) {
            $transaction->commit();
        }
        
        return $deleteCnt+$updateCnt;
    }

    /**
     *
     * {@inheritdoc}
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::dataCreate()
     */
    public function dataCreate(bool $update_if_uid_found = true, DataTransactionInterface $transaction = null) : int
    {
        $thisObj = $this->getMetaObject();
        if ($thisObj->isWritable() === false) {
            throw new DataSheetWriteError($this, 'Cannot create data for object ' . $thisObj->getAliasWithNamespace() . ': object is not writeable!', '70Y6HAK');
        }
        
        // Start a new transaction, if not given
        if (! $transaction) {
            $transaction = $this->getWorkbench()->data()->startTransaction();
            $commit = true;
        } else {
            $commit = false;
        }

        $eventBefore = $this->getWorkbench()->eventManager()->dispatch(
            new OnBeforeSaveDataEvent($this, $transaction, OnBeforeSaveDataEvent::OPERATION_CREATE)
        );
        $preventDefault = $eventBefore->isDefaultPrevented();
        $eventBefore = $this->getWorkbench()->eventManager()->dispatch(
            new OnBeforeCreateDataEvent($this, $transaction, $update_if_uid_found)
        );
        $preventDefault = $preventDefault || $eventBefore->isDefaultPrevented();
        if ($preventDefault === true) {
            // IDEA not sure, if it would be correct to fire OnCreateData here?
            if ($commit && ! $transaction->isRolledBack()) {
                $transaction->commit();
            }
            return $this->countRows();
        }
        
        // Create a query
        $query = QueryBuilderFactory::createForObject($thisObj);
        $nestedSheetCols = [];
        
        // Add values for columns based on attributes with defaults or fixed values
        foreach ($thisObj->getAttributes()->getAll() as $attr) {
            if ($def = ($attr->getDefaultValue() ? $attr->getDefaultValue() : $attr->getFixedValue())) {
                if (! $col = $this->getColumns()->getByAttribute($attr)) {
                    $col = $this->getColumns()->addFromExpression($attr->getAlias());
                }
                try {
                    $col->setValuesFromDefaults();
                } catch (DataSheetRuntimeError $e) {
                    throw new DataSheetWriteError($this, 'Failed to create object "' . $thisObj->getName() . '" (' . $thisObj->getAliasWithNamespace() . '): missing values for required attribute "' . $attr->getName() . '" (alias ' . $attr->getAliasWithRelationPath() . ') on row(s) ' . implode(', ', $col->findEmptyRows()) . '!', null, $e);
                }
            }
        }
        
        // Check, if all required attributes are present
        foreach ($thisObj->getAttributes()->getRequired() as $req) {
            // Skip read-only attributes. They can also be marked as required if the are allways present, but
            // since they are not writeable, we cannot explicitly create tehm.
            if ($req->isWritable() === false) {
                continue;
            }
            
            if (! $req_col = $this->getColumns()->getByAttribute($req)) {
                // If there is no column for the required attribute, add one
                $req_col = $this->getColumns()->addFromExpression($req->getAlias());
                // First see if there are default values for this column
                if ($def = ($req->getDefaultValue() ? $req->getDefaultValue() : $req->getFixedValue())) {
                    $req_col->setValuesByExpression($def);
                } else {
                    // Try to get the value from the current filter contexts: if the missing attribute was used as a direct filter, we assume, that the data is saved
                    // in the same context, so we can set the attribute value to the filter value
                    // TODO Look in other context scopes, not only in the application scope. Still looking for an elegant solution here.
                    foreach ($this->exface->getContext()->getScopeApplication()->getFilterContext()->getConditions($thisObj) as $cond) {
                        if ($req->getAlias() == $cond->getExpression()->toString() && ($cond->getComparator() == EXF_COMPARATOR_EQUALS || $cond->getComparator() == EXF_COMPARATOR_IS)) {
                            $this->setColumnValues($req->getAlias(), $cond->getValue());
                        }
                    }
                }
            } else {
               $req_col->setValuesFromDefaults();
            }
            
            if ($req_col->hasEmptyValues()) {
                throw new DataSheetMissingRequiredValueError($this, null, null, null, $req_col, $req_col->findEmptyRows());
            }
        }

        $eventBefore = $this->getWorkbench()->eventManager()->dispatch(
            new OnBeforeCreateDataWriteEvent($this, $transaction, $update_if_uid_found)
        );
        if ($eventBefore->isPreventCreate() === true) {
            // IDEA not sure, if it would be correct to fire OnCreateData here?
            if ($commit && ! $transaction->isRolledBack()) {
                $transaction->commit();
            }
            return $this->countRows();
        }
        
        // Add values to the query and/or create subsheets
        $values_found = false;
        $relatedSheets = [];
        foreach ($this->getColumns() as $column) {
            // Skip columns, that do not represent a meta attribute
            if (! $column->getExpressionObj()->isMetaAttribute()) {
                continue;
            }
                        
            $columnAttr = $column->getAttribute();
            
            // Move related columns to subsheets based on their objects
            // Do it before handling nested sheets as nested sheets with
            // multi-step relations should be moved to subsheets too!
            if (! $columnAttr->getRelationPath()->isEmpty()) {
                // If the column contains nested data, its attribute alias is a relation. So we only need a subsheet
                // if the relation path has more than one relation in it (otherwise it would be regular nested data).
                // Regular related data always goes into a subsheet
                if ($column->isNestedData()) {
                    $relPath = $columnAttr->getRelationPath()->getSubpath(0, -1);
                    // If it is regular nested data, put it into the $nestedSheetCols array and skip the rest for
                    // this column.
                    if ($relPath->isEmpty()) {
                        $nestedSheetCols[] = $column;
                        continue;
                    }
                    // If it is nested data to put in a subsheet, make the subsheet be based on the second-last
                    // relation in the path - so that exactly one relation remains.
                    $relSheetAttrAlias = $columnAttr->getRelationPath()->getSubpath(-1)->toString();
                } else {
                    $relPath = $columnAttr->getRelationPath();
                    $relSheetAttrAlias = $columnAttr->getAlias();
                }
                // Do not create a subsheet if it will not have any data - that would only cause errors. This
                // check also allow optional subsheets - no values, no subsheet.
                if ($column->isEmpty(true)) {
                    continue;
                }
                // Now we are ready to create a subsheet and pass data to it
                if (null === $relSheet = $relatedSheets[$relPath->toString()]) {
                    $relSheet = DataSheetFactory::createSubsheet($this, $relPath->getEndObject(), $relPath->getRelationLast()->getRightKeyAttribute()->getAlias(), $relPath->getRelationFirst()->getLeftKeyAttribute()->getAlias(), $relPath);
                    $relatedSheets[$relPath->toString()] = $relSheet;
                }
                $relSheet->getColumns()->addFromExpression($relSheetAttrAlias)->setValues($column->getValues());
                continue;
            }
            
            // if the column contains nested data sheets, we will need to save them after we
            // created the data for the main sheet - so skip them here.
            if ($column->isNestedData()) {
                $nestedSheetCols[] = $column;
                continue;
            } 
            
            // Skip columns with read-only attributes
            if (! $column->isWritable()) {
                continue;
            }
            
            // If at least one column has values, remember this.
            if ($column->isEmpty() === false) {
                $values_found = true;
            }
            
            // Add all other columns to values
            $query->addValues($column->getExpressionObj()->toString(), $column->getValuesNormalized());
        }
        
        if (! $values_found) {
            throw new DataSheetWriteError($this, 'Cannot create data in data source: no values found to save!');
        }
        
        // If there we want an update for existing UIDs, we need to check if they exist first.
        // This is only possible for readable UIDs, because otherwise we can't check if they exist!
        if ($update_if_uid_found === true && $this->hasUidColumn(true) === true && $this->getUidColumn()->getAttribute()->isReadable() === true) {
            $checkUidsSheet = DataSheetFactory::createFromObject($thisObj);
            $checkUidsSheet->getFilters()->addConditionFromColumnValues($this->getUidColumn());
            $checkUidsCol = $checkUidsSheet->getColumns()->addFromUidAttribute();
            $checkUidsSheet->dataRead();
            if ($checkUidsSheet->isEmpty() === false) {
                throw new DataSheetWriteError($this, 'Cannot create ' . $this->getMetaObject()->__toString() . ' with UID(s) "' . implode($checkUidsCol->getAttribute()->getValueListDelimiter(), $checkUidsCol->getValues()) . '": these UIDs alread exist and a fallback to updates in this case is not supported yet in data sheets!');
            }
        }
        
        // Run the query
        $connection = $thisObj->getDataConnection();
        $transaction->addDataConnection($connection);
        try {
            $result = $query->create($connection);
            $new_uids = [];
            $uidKey = $this->hasUidColumn() ? $this->getUidColumn()->getName() : DataColumn::sanitizeColumnName($thisObj->getUidAttributeAlias());
            foreach ($result->getResultRows() as $row) {
                $new_uids[] = $row[$uidKey];
            }
        } catch (\Throwable $e) {
            try {
                $commit = false;
                $transaction->rollback();
                throw new DataSheetWriteError($this, $e->getMessage(), null, $e);
            } catch (\Throwable $eRollback) {
                $this->getWorkbench()->getLogger()->logException($eRollback);
                throw new DataSheetWriteError($this, 'Cannot rollback transaction after error! Initial error: ' . $e->getMessage(), null, $e);
            }
        }
        
        // Save the new UIDs in the data sheet
        if (! empty($new_uids)) {
            $this->setColumnValues($thisObj->getUidAttributeAlias(), $new_uids);
        }
        
        // Handle subsheets with columns with relations
        foreach ($relatedSheets as $relPathStr => $relatedSheet) {
            if ($relatedSheet->getMetaObject()->isWritable() === false) {
                continue;
            }
            $this->dataSavePrepareRelatedSheet($relPathStr, $relatedSheet);
            $relatedSheet->dataCreate($update_if_uid_found, $transaction);
            // TODO update data in the main sheet with values from the related sheet - only for those columns with
            // corresponding relation path. This would make the main sheet also get default values and values altered
            // be behaviors. See if($create_if_uid_not_found) {...} in dataUpdate() for similar logic. Perhaps both
            // can be combined into a new method. Using joinLeft() does not work as it would add all sorts of system
            // columns of the related sheet too.
        }
        
        // Create data for the nested sheets
        foreach ($nestedSheetCols as $column) {
            $this->dataCreateNestedSheets($column, $transaction, $update_if_uid_found);
        }
        
        if ($result->getAllRowsCounter() !== null) {
            $this->setCounterForRowsInDataSource($result->getAllRowsCounter());
        } elseif ($result->hasMoreRows() === false) {
            $this->setCounterForRowsInDataSource($this->countRows());
        }
        
        // Fire after-update event BEFORE commit - @see \exface\Core\Interfaces\DataSheet\DataSheetInterface
        $this->getWorkbench()->eventManager()->dispatch(new OnCreateDataEvent(
            $this, 
            $transaction, 
            $result->getAffectedRowsCounter()
        ));
        $this->getWorkbench()->eventManager()->dispatch(new OnSaveDataEvent(
            $this,
            $transaction,
            OnBeforeSaveDataEvent::OPERATION_CREATE
        ));
        // IDEA prevent commit or even roll back here if the event default is prevented?
        
        if ($commit && ! $transaction->isRolledBack()) {
            $transaction->commit();
        }
        
        return $result->getAffectedRowsCounter();
    }
    
    /**
     * Creates nested data for a column of the main sheet, that contains data sheets as values.
     * 
     * @param DataColumnInterface $column
     * @param bool $updateIfUidFound
     * @param DataTransactionInterface $transaction
     * 
     * @throws InvalidArgumentException
     * @throws DataSheetWriteError
     * 
     * @return int
     */
    protected function dataCreateNestedSheets(DataColumnInterface $column, DataTransactionInterface $transaction, bool $updateIfUidFound) : int
    {
        $thisObj = $this->getMetaObject();
        $counter = 0;
        
        if (! $column->isNestedData()) {
            throw new InvalidArgumentException('Cannot create nested data for data sheet column "' . $column->getName() . '": invalid column data type "' . $column->getDataType()->getAliasWithNamespace() . '"! Expecting type "exface.Core.DataSheet" or a derivative!');
        }
        
        $nestedRel = $thisObj->getRelation($column->getAttributeAlias());
        $thisSheetKeyAttr = $nestedRel->getLeftKeyAttribute();
        
        // Find foreign keys in the parent data sheet - the UIDs in most cases, but eventually also a custom key column
        if ($thisSheetKeyAttr->isExactly($this->getUidColumn()->getAttribute())) {
            $newKeys = $this->getUidColumn()->getValues(false);
        } else {
            // If the foreign key is not the UID, see if the corresponding column exists. If not, try to read it using
            // the UIDs for filtering. Keep in mind, that additionally read rows may be in another order!
            if ($thisSheetKeyCol = $this->getColumns()->getByAttribute($thisSheetKeyAttr)) {
                $newKeys = $thisSheetKeyCol->getValues(false);
            } elseif ($this->hasUidColumn(true) && $this->getMetaObject()->isReadable()) {
                $keysReadSheet = DataSheetFactory::createFromObject($this->getMetaObject());
                $keysReadSheet->getFilters()->addConditionFromColumnValues($this->getUidColumn());
                $keysReadSheet->getColumns()->addFromUidAttribute();
                $keysReadCol = $keysReadSheet->getColumns()->addFromAttribute($thisSheetKeyAttr);
                $keysReadSheet->dataRead();
                foreach ($this->getUidColumn()->getValues() as $rowNo => $keyUid) {
                    $newKeys[$rowNo] = $keysReadCol->getValueByUid($keyUid);
                }
            } else {
                throw new DataSheetWriteError($this, 'Cannot create nested data: no columns for foreign key "' . $thisSheetKeyAttr->__toString() . '" found and no UID values exist to load the keys from the data source.');
            }
        }
        
        if (count($newKeys) !== count($column->getValues(false))) {
            throw new DataSheetWriteError($this, 'Cannot create nested data: ' . count($column->getValues(false)) . ' nested data sheets found for ' . count($newKeys) . ' foreign keys in the parent sheet.');
        }
        
        $nestedFKeyAttr = $nestedRel->getRightKeyAttribute();
        foreach ($column->getValues(false) as $rowNr => $sheetArr) {
            if (! $sheetArr) {
                continue;
            }
            
            $nestedSheet = DataSheetFactory::createSubsheetFromUxon(
                $this, 
                UxonObject::fromAnything($sheetArr), 
                $nestedFKeyAttr->getAlias(), 
                $thisSheetKeyAttr->getAliasWithRelationPath()
            );
            
            if ($nestedSheet === null || $nestedSheet->isEmpty(true) === true) {
                continue;
            }
            
            if ($nestedRel->getCardinality()->__toString() !== RelationCardinalityDataType::ONE_TO_N) {
                throw new DataSheetWriteError($this, 'Cannot create nested data for "' . $thisObj->getName() . '" (' . $nestedRel->getRightObject()->getAliasWithNamespace() . ') within "' . $thisObj->getRightObject()->getName() . '": only one-to-many relations allowed!');
            }
            
            $rowKey = $newKeys[$rowNr];
            
            if ($rowKey === null || $rowKey === '') {
                throw new DataSheetWriteError($this, 'Number of created head-rows does not match the number of children rows!', '75TPT5L');
            }
            
            if ($updateIfUidFound === false && $nestedSheet->hasUidColumn() === true) {
                $nestedSheet->getUidColumn()->setValueOnAllRows('');
            }
            
            $nestedFKeyCol = $nestedSheet->getColumns()->addFromAttribute($nestedFKeyAttr);
            $nestedFKeyCol->setValueOnAllRows($rowKey);
            
            // set the filter value in the nested sheet for filter to parent sheet to the new value
            // else behaviors reacting on create events might fail because timestampingbehavior
            foreach ($nestedSheet->getFilters()->getConditionsRecursive() as $cond) {
                if ($cond->getLeftExpression()->isMetaAttribute() && $nestedFKeyAttr->isExactly($cond->getLeftExpression()->getAttribute())) {
                    $cond->setValue($rowKey);
                }
            }
            
            $counter += $nestedSheet->dataCreate(false, $transaction);
        }
        
        return $counter;
    }

    /**
     * TODO Ask the user before a cascading delete!
     *
     * {@inheritdoc}
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::dataDelete()
     */
    public function dataDelete(DataTransactionInterface $transaction = null, bool $cascading = true) : int
    {
        if ($this->getMetaObject()->isWritable() === false) {
            throw new DataSheetWriteError($this, 'Cannot delete data for object ' . $this->getMetaObject()->getAliasWithNamespace() . ': object is not writeable!', '70Y6HAK');
        }
        
        // Start a new transaction, if not given
        if (! $transaction) {
            $transaction = $this->getWorkbench()->data()->startTransaction();
            $commit = true;
        } else {
            $commit = false;
        }
        
        if ($this->isUnfiltered()) {
            throw new DataSheetWriteError($this, 'Cannot delete all instances of "' . $this->getMetaObject()->getAliasWithNamespace() . '": forbidden operation!', '6T5VCA6');
        }
        
        $affected_rows = 0;

        // Fire OnBeforeSaveDataEvent
        $this->getWorkbench()->eventManager()->dispatch(
            new OnBeforeSaveDataEvent($this, $transaction, OnBeforeSaveDataEvent::OPERATION_DELETE)
        );
        // IDEA prevent commit or even roll back here if the event default is prevented?
        
        // Fire OnBeforeDeleteDataEvent to allow preprocessing and alternative deletion logic
        $eventBefore = $this->getWorkbench()->eventManager()->dispatch(
            new OnBeforeDeleteDataEvent($this, $transaction)
        );
        
        // create new query for the main object
        $query = QueryBuilderFactory::createForObject($this->getMetaObject());
                
        // Add a UID-filter if we know, which UIDs are to be deleted
        // Otherwise just use all filters of the data sheet
        $uidsToDelete = [];
        if (($uidCol = $this->getUidColumn()) && ! $uidCol->isEmpty(true)) {
            if ($uidsToDelete = $uidCol->getValues(false)) {
                $query->addFilterCondition(ConditionFactory::createFromExpression($this->exface, $this->getUidColumn()->getExpressionObj(), implode($this->getUidColumn()->getAttribute()->getValueListDelimiter(), $uidsToDelete), EXF_COMPARATOR_IN));
            }
        } else {
            $query->setFiltersConditionGroup($this->getFilters());
        }
        
        if ($cascading === true && $eventBefore->isPreventDeleteCascade() === false) {
            // Check if there are dependent object, that require cascading deletes. If so we gather all necessary data and do the delete afterwards.
            // Else it can causes errors when there are dependencies, especially via permissions.      
            $dataSheetsToDelete = [];
            foreach ($this->getSubsheetsForCascadingDelete() as $ds) {
                try {
                    // Just perform the delete if there really is some data to delete. This sure means an extra data source connection, but
                    // preventing delete operations on empty data sheets also prevents calculating their cascading deletes, etc. This saves
                    // a lot of iterations and reduces the risc of unwanted deletes due to some unforseeable filter constellations.
                    
                    // First check if the sheet theoretically can have data - that is, if it has UIDs in it's rows or at least some filters
                    // This makes sure, reading data in the next step will not return the entire table, which would then get deleted of course!
                    if ((! $ds->hasUidColumn() || $ds->getUidColumn()->isEmpty()) && $ds->getFilters()->isEmpty()) {
                        continue;
                    }
                    
                    // See if the data sheet has any columns and add the system attributes if not
                    // We need some columns as we will read data later on
                    if ($ds->getColumns()->isEmpty()) {
                        $ds->getColumns()->addFromSystemAttributes();
                    }
                                            
                    // If the there can be data, but there are no rows, read the data
                    switch (true) {
                        // If there are no columns, delete without reading current data. This still can happen
                        // even after we added system columns a few lines ago - there may not be any system columns
                        // - e.g. for a SQL view which was accidently marked as writable in the metamodel
                        case $ds->getColumns()->isEmpty():
                            $dataSheetsToDelete[] = $ds;
                            break;
                        // Read current data to double-check there is something to delete
                        case $ds->dataRead() > 0:                    
                            // If the sheet has a filled UID column, better replace all filters
                            // by a simple IN-filter over UIDs. This simplifies the logic in most
                            // query builders a lot! No all data sources can delete filtering over
                            // relations, but most will be able to delete by UID.
                            if ($ds->hasUidColumn(true)) {
                                $dsUidCol = $ds->getUidColumn();
                                // Remove all filters except for those over the UID column
                                foreach ($ds->getFilters()->getConditions(function(ConditionInterface $cond) use ($dsUidCol) {
                                    return $cond->getExpression()->toString() !== $dsUidCol->getAttributeAlias();
                                }) as $cond) {
                                    $ds->getFilters()->removeCondition($cond);
                                }
                                // Add an IN-filter for the UID column
                                $ds->getFilters()->addConditionFromColumnValues($ds->getUidColumn());
                            }
                            $dataSheetsToDelete[] = $ds;
                            break;
                    }
                } catch (MetaObjectHasNoDataSourceError $e) {
            // Just ignore objects without data sources - there is nothing to delete there!
                } catch (\Throwable $e) {
                    throw new DataSheetDeleteError($ds, 'Cannot delete related data for ' . $this->getMetaObject()->__toString() . ': ' . rtrim($e->getMessage(), ".!") . '. Please remove related ' . $ds->getMetaObject()->__toString() . ' manually and try again.', '6ZISUAJ', $e);
                }                      
            }
            foreach ($dataSheetsToDelete as $ds) {
                try {
                    $ds->dataDelete($transaction, $cascading);
                } catch (MetaObjectHasNoDataSourceError $e) {
                // Just ignore objects without data sources - there is nothing to delete there!
                } catch (\Throwable $e) {
                    throw new DataSheetDeleteError($ds, 'Cannot delete related data for ' . $this->getMetaObject()->__toString() . ': ' . rtrim($e->getMessage(), ".!") . '. Please remove related ' . $ds->getMetaObject()->__toString() . ' manually and try again.', '6ZISUAJ', $e);
                }                    
            }            
        }
        
        if ($eventBefore->isPreventDelete() === false) {
            // run the query
            $connection = $this->getMetaObject()->getDataConnection();
            $transaction->addDataConnection($connection);
            try {
                $result = $query->delete($connection);
                $affected_rows += $result->getAffectedRowsCounter();
            } catch (\Throwable $e) {
                $transaction->rollback();
                throw new DataSheetWriteError($this, 'Data source error. ' . $e->getMessage(), null, $e);
            }
            
            if ($result->getAllRowsCounter() !== null) {
                $this->setCounterForRowsInDataSource($result->getAllRowsCounter());
            } elseif ($result->hasMoreRows() === false) {
                $this->setCounterForRowsInDataSource(0);
            }
        } else {
            $affected_rows = $this->countRows();
        }
        
        // Fire after-update event BEFORE commit - @see \exface\Core\Interfaces\DataSheets\DataSheetInterface
        $this->getWorkbench()->eventManager()->dispatch(
            new OnDeleteDataEvent($this, $transaction, $affected_rows)
        );
        $this->getWorkbench()->eventManager()->dispatch(
            new OnSaveDataEvent($this, $transaction, OnBeforeSaveDataEvent::OPERATION_DELETE)
        );
        // IDEA prevent commit or even roll back here if the event default is prevented?
        
        if ($commit && ! $transaction->isRolledBack()) {
            $transaction->commit();
        }
        
        return $affected_rows;
    }

    /**
     * Returns an array with data sheets containig all instances, that would need to be deleted cascadingly if the
     * data of this sheet would be deleted.
     *
     * @return DataSheetInterface[]
     */
    public function getSubsheetsForCascadingDelete()
    {
        $subsheets = array();
        // Check if there are dependent objects, that require cascading deletes
        // This is the case, if the deleted object has reverse relations (1-to-many), where the relation is marked
        // with the "Delete with related object" flag.
        $thisObj = $this->getMetaObject();
        /* @var $rel \exface\Core\Interfaces\Model\MetaRelationInterface */
        foreach ($thisObj->getRelations() as $rel) {
            try {
                if ($rel->getCardinality() == RelationCardinalityDataType::N_TO_ONE) {
                    continue;
                }
                if ($rel->getCardinality() == RelationCardinalityDataType::ONE_TO_ONE) {
                    // for 1-to-1 relaitons it is important, for which object the relation was defined.
                    if ($rel->getRightKeyAttribute()->isRelation() === true && $rel->getRightKeyAttribute()->getRelation()->reverse() === $rel) {
                        // If the 1-to-1 relation actually belongs to the right object, we need
                        // to see if that object must be deleted (just like with 1-to-n relations)
                        // TODO #1-to-1-relations
                        continue;
                    } else {
                        continue;
                    }
                }
                // Skip objects, that are not writable
                if ($rel->getRightObject()->isWritable() === false) {
                    continue;
                }
                
                // See if the relation is marked to delete its right object (= related) together with the left object
                if ($rel->isRightObjectToBeDeletedWithLeftObject()) {
                    $ds = DataSheetFactory::createFromObject($rel->getRightObject());
                    // Use all filters of the original query in the cascading queries
                    $ds->setFilters($this->getFilters()->rebase($rel->getAliasWithModifier()));
                    // Additionally add a filter over UIDs in the original query, if it has data with UIDs. This makes sure, the cascading deletes
                    // only affect the loaded rows and nothing "invisible" to the user!
                    if ($thisUidCol = $this->getUidColumn()) {
                        $uids = $thisUidCol->getValues(false);
                        if (! empty($uids)) {
                            // Add a filter of the key attribute of the relation on its right side (e.g. if deleting USERs, we
                            // would also delete USER_ROLE_USERS with a filter over the USER attribute - which is the right key
                            // of the reverse relation from USER to USER_ROLE_USERS)
                            $ds->getFilters()->addConditionFromValueArray($rel->getRightKeyAttribute()->getAlias(), $uids);
                        }
                        
                        // For self-relations some additional filters need to be done on cascading delete sheets!
                        if ($this->getMetaObject()->isExactly($ds->getMetaObject()) === true) {
                            // The cascading delete should not attempt to delete the rows already taken care
                            // of by this sheet - so exclude them by filter! Otherwise we will get infinite 
                            // recursion!
                            $ds->getFilters()->addConditionFromString($thisUidCol->getAttributeAlias(), implode(',', $uids), ComparatorDataType::NOT_IN);
                            // Also keep UID-filters of the main sheet in addition to the rebased filters
                            // to make sure, that if we have excluding filters (= meaning DO NOT DELETE 
                            // certain UIDs), the cascading deletes will not delete the corresponding items
                            // either.
                            // For example: concider nested categories via PARENT attribute. If we delete
                            // all with UID!=2, the cascading deletes might kill category 2 too if it is a child
                            // of any other category being deleted. Adding UID!=2 to the cascading subsheets will 
                            // ensure, that category 2 survives in any case!
                            foreach ($this->getFilters()->getConditions(function(ConditionInterface $cond) use ($thisUidCol) {
                                return $cond->getExpression()->toString() === $thisUidCol->getAttributeAlias();
                            }) as $cond) {
                                $ds->getFilters()->addCondition($cond->copy());
                            }
                        }
                    }
                    $subsheets[] = $ds;
                }
            } catch (\Throwable $e) {
                throw new DataSheetDeleteError($this, 'Cannot read data for cascading delete of ' . $rel->getRightObject()->__toString() . ': ' . $e->getMessage(), null, $e);
            }
        }
        return $subsheets;
    }

    /**
     *
     * @return DataSheetList|DataSheetSubsheet[]
     */
    public function getSubsheets() : DataSheetListInterface
    {
        return $this->subsheets;
    }

    /**
     * Array of sorters to apply when reading from the data source
     * 
     * @uxon-property sorters
     * @uxon-type \exface\Core\CommonLogic\DataSheets\DataSorter[]
     * @uxon-template [{"attribute_alias": "","direction": "ASC"}]
     * 
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::getSorters()
     */
    public function getSorters() : DataSorterListInterface
    {
        return $this->sorters;
    }

    /**
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::hasSorters()
     */
    public function hasSorters() : bool
    {
        if (! $this->getSorters()->isEmpty()) {
            return true;
        } else {
            return false;
        }
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::getAutoSort()
     */
    public function getAutoSort() : bool
    {
        return $this->autosort;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::setAutoSort()
     */
    public function setAutoSort(bool $value) : DataSheetInterface
    {
        $this->autosort = $value;
        return $this;
    }

    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::setCounterForRowsInDataSource()
     */
    public function setCounterForRowsInDataSource(int $count = null) : DataSheetInterface
    {
        $this->total_row_count = $count;
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::setAutoCount()
     */
    public function setAutoCount(bool $trueOrFalse) : DataSheetInterface
    {
        $this->autocount = $trueOrFalse;
        return $this;
    }
    
    /**
     * 
     * @return bool
     */
    public function getAutoCount() : bool
    {
        return $this->autocount;
    }
    
    /**
     *
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::getRowIndexes()
     */
    public function getRowIndexes() : array
    {
        return array_keys($this->rows);
    }

    
    function getRows(int $how_many = 0, int $offset = 0) : array
    {
        $return = array();
        if ($how_many > 0 || $offset > 0) {
            foreach ($this->rows as $nr => $row) {
                if ($nr >= $offset && $how_many < count($return)) {
                    $return[$nr] = $row;
                }
            }
        } else {
            $return = $this->rows;
        }
        return $return;
    }

    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::getRowsByIndex()
     */
    public function getRowsByIndex(array $indexes) : array
    {
        $result = [];
        foreach ($this->getRows() as $i => $row) {
            if (in_array($i, $indexes, true)) {
                $result[$i] = $row;
            }
        }
        return $result;
    }

    /**
     *
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::getRowsByIndex()
     */
    function getRow(int $row_number = 0) : ?array
    {
        return $this->rows[$row_number];
    }

    /**
     * @inheritdocs 
     */
    public function getRowFirst() : ?array
    {
        return empty($this->rows) ? null : $this->rows[min(array_keys($this->rows))];
    }

    /**
     * Returns the first row, that contains a given value in the specified column.
     * Returns NULL if no row matches.
     *
     * @param string $column_name            
     * @param mixed $value            
     * @throws DataSheetColumnNotFoundError
     * @return array|null
     */
    public function getRowByColumnValue(string $column_name, $value) : ?array
    {
        $column = $this->getColumn($column_name);
        if (! $column) {
            throw new DataSheetColumnNotFoundError($this, 'Cannot find row by column value: invalid column name "' . $column_name . '"!');
        }
        
        $rowNr = $column->findRowByValue($value);
        if($rowNr === false) {
            return null;
        }
        
        return $this->getRow($rowNr);
    }

    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::getTotalsRows()
     */
    public function getTotalsRows(bool $onlyTotaledCols = true) : array
    {
        if ($onlyTotaledCols === true) {
            return $this->totals_rows;
        } else {
            $cnt = count($this->totals_rows);
            $rows = [];
            for ($i = 0; $i < $cnt; $i++) {
                $rows[$i] = $this->getTotalsRow($i, $onlyTotaledCols);
            }
            return $rows;
        }
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::getTotalsRow()
     */
    public function getTotalsRow(int $idx = 0, bool $onlyTotaledCols = true) : ?array
    {
        $row = $this->getTotalsRows()[$idx];
        if ($row !== null && $onlyTotaledCols === false) {
            foreach ($this->getColumns() as $col) {
                if (! array_key_exists($col->getName(), $row)) {
                    $row[$col->getName()] = null;
                }
            }
        }
        return $row;
    }

    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::countRowsInDataSource()
     */
    public function countRowsInDataSource() : ?int
    {
        // FIXME need to check if the sheet is fresh at this point. On the other hand,
        // the sheet must get marked not fresh if filters change as they have direct
        // effect on the number of rows available in the data source.
        if ($this->total_row_count === null && $this->autocount === true && $this->getMetaObject()->isReadable() === true) {
            return $this->dataCount();
        }
        return $this->total_row_count;
    }

    /**
     *
     * {@inheritdoc}
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::getColumns()
     */
    public function getColumns() : DataColumnListInterface
    {
        return $this->cols;
    }

    /**
     * Replaces the columns of the sheet with the given list of column definitions 
     * 
     * @uxon-property columns
     * @uxon-type \exface\Core\CommonLogic\DataSheets\DataColumn
     * @uxon-template [{"attribute_alias": ""}]
     * 
     * WARNING: This method replaces the columns of the data sheet without 
     * changing anything in the rows! This may result in rows data, that does
     * not belong to any column!
     * 
     * Use with care! This may cause inconsistensies or unwanted data reads!
     * 
     * TODO This method seams to dangerous. Need to find out, when columns are 
     * actually marked out of date!
     *
     * @param DataColumnList $columns            
     */
    public function setColumns(DataColumnList $columns)
    {
        $columns->setParent($this);
        $this->cols = $columns;
        return $this;
    }

    /**
     *
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::removeRowsForColumn()
     */
    public function removeRowsForColumn(string $column_name) : DataSheetInterface
    {
        foreach (array_keys($this->getRows()) as $id) {
            unset($this->rows[$id][$column_name]);
            if (empty($this->rows[$id])) {
                $this->removeRow($id);
            }
        }
        return $this;
    }

    /**
     * Returns a data column object by column name.
     * This is an alias for get_columns()->get($name)!
     * FIXME Remove in favor of get_columns()->get($name). This method is just temporarily here as long as the
     * strange bug with the wrong parent sheet is not fixed.
     *
     * @param string $name
     * @return DataColumn
     */
    public function getColumn($name)
    {
        if ($result = $this->getColumns()->get($name)) {
            if ($result->getDataSheet() !== $this) {
                // TODO The next line is a workaround for a strange bug: calling $this->getColumn('X')->setValues() would not update the data sheet and thus the result
                // of calling $this->getColumnValues('X') was different from this->getColumn('X')->getValues(). I have no idea why... This line sure fixes the problem
                // but it needs to be investigated at some point as it might also hit other parent-child-combinations!
                $result->setDataSheet($this);
                throw new DataSheetRuntimeError($this, 'Column "' . $result->getName() . '" belongs to the wrong data sheet!');
            }
            return $result;
        }
        return false;
    }

    /**
     *
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::getUidColumn()
     */
    public function getUidColumn() : ?DataColumnInterface
    {
        return $this->getColumns()->get($this->getUidColumnName());
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::hasUidColumn()
     */
    public function hasUidColumn(bool $checkValues = false) : bool
    {
        $col = $this->getUidColumn();
        if ($col === null){
            return false;
        }
        
        if ($checkValues === true && $col->isEmpty(true)) {
            return false;
        }
        
        return true;
    }

    /**
     * The main meta object of the sheet
     * 
     * @uxon-property object_alias
     * @uxon-type metamodel:object
     * @uxon-required true
     * 
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::getMetaObject()
     */
    public function getMetaObject() : MetaObjectInterface
    {
        return $this->meta_object;
    }

    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::getAggregations()
     */
    public function getAggregations() : DataAggregationListInterface
    {
        return $this->aggregation_columns;
    }

    /**
     *
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::hasAggregations()
     */
    public function hasAggregations() : bool
    {
        if (! $this->getAggregations()->isEmpty()) {
            return true;
        } else {
            return false;
        }
    }

    /**
     *
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::ConditionGroupInterface()
     */
    public function getFilters() : ConditionGroupInterface
    {
        return $this->filters;
    }

    /**
     * Condition group to filter the data when reading from the data source.
     * 
     * @uxon-property filters
     * @uxon-type \exface\Core\CommonLogic\Model\ConditionGroup
     * @uxon-template {"operator": "AND","conditions":[{"expression": "","comparator": "=","value": ""}]}
     * 
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::setFilters()
     */
    public function setFilters(ConditionGroup $condition_group)
    {
        $this->filters = $condition_group;
        return $this;
    }

    /**
     * Returns a JSON representation of the data sheet with all it's data.
     * This JSON can be used to recreate the data
     * sheet later or just to make the data well readable.
     *
     * @return string JSON
     */
    public function toUxon()
    {
        return $this->exportUxonObject()->toJson(true);
    }

    /**
     *
     * {@inheritdoc}
     *
     * @see \exface\Core\Interfaces\iCanBeConvertedToUxon::exportUxonObject()
     */
    public function exportUxonObject()
    {
        $arr = [];
        $arr['object_alias'] = $this->getMetaObject()->getAliasWithNamespace();
        
        $cols = [];
        foreach ($this->getColumns() as $col) {
            $cols[] = $col->exportUxonObject()->toArray();
        }
        if (empty($cols) === false) {
            $arr['columns'] = $cols;
        }
        
        if ($this->isEmpty() === false) {
            $arr['rows'] = $this->getRows();
        }
        
        $arr['totals_rows'] = $this->getTotalsRows();
        $arr['filters'] = $this->getFilters()->exportUxonObject()->toArray();
        $arr['rows_limit'] = $this->getRowsLimit();
        $arr['rows_offset'] = $this->getRowsOffset();
        
        foreach ($this->getSorters() as $sorter) {
            $arr['sorters'][] = $sorter->exportUxonObject()->toArray();
        }
        
        if ($this->getAutoSort() !== true) {
            $arr['auto_sort'] = $this->getAutoSort();
        }
        
        if ($this->getAutoCount() !== true) {
            $arr['auto_count'] = $this->getAutoSort();
        }
        
        foreach ($this->getAggregations() as $aggr) {
            $arr['aggregators'][] = $aggr->exportUxonObject()->toArray();
        }
        
        if ($this->hasUserInput()) {
            $arr['user_input'] = true;
        }
        
        return new UxonObject($arr);
    }

    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\iCanBeConvertedToUxon::importUxonObject()
     */
    public function importUxonObject(UxonObject $uxon)
    {
        // Columns
        if ($uxon->hasProperty('columns')) {
            foreach ($uxon->getProperty('columns') as $col) {
                if ($col instanceof UxonObject) {
                    $definitions = $col->hasProperty('attribute_group_alias')
                        ? $this->expandColumnAttributeGroup($col)
                        : [$col];
                    foreach ($definitions as $definition) {
                        $column = DataColumnFactory::createFromUxon($this, $definition);
                        $this->getColumns()->add($column);
                    }
                } else {
                    $this->getColumns()->addFromExpression($col);
                }
            }
        }
        
        // Rows
        if ($uxon->hasProperty('rows')) {
            $rows = $uxon->getProperty('rows')->toArray();
            if (! empty($rows)) {
                $this->addRows($rows);
            }
        }
        
        // Totals - ony for backwards compatibilty for times, where the totals functions were
        // defined outside the column definition.
        // IMPORTANT: This must happen AFTER columns and row were created, since totals are added to existing columns!
        if ($uxon->hasProperty('totals_functions')) {
            foreach ($uxon->getProperty('totals_functions') as $column_name => $functions) {
                if (! $column = $this->getColumns()->get($column_name)) {
                    $column = $this->getColumns()->addFromExpression($column_name);
                }
                if ($functions instanceof UxonObject) {
                    foreach ($functions as $func) {
                        $total = DataColumnTotalsFactory::createFromString($column, $func->getProperty('function'));
                        $column->getTotals()->add($total);
                    }
                } else {
                    $total = DataColumnTotalsFactory::createFromString($column, $func->getProperty('function'));
                    $column->getTotals()->add($total);
                }
            }
        }
        
        if ($uxon->hasProperty('filters')) {
            $this->setFilters(ConditionGroupFactory::createFromUxon($this->exface, $uxon->getProperty('filters'), $this->getMetaObject()));
        }

        // Limit. Still support old property name rows_on_page.
        $val = $uxon->hasProperty('rows_limit') ? $uxon->getProperty('rows_limit') : $uxon->getProperty('rows_on_page');
        if ($val !== null) {
            $this->setRowsLimit(IntegerDataType::cast($val));
        }
        
        // Offset. Still support old property name row_offset.
        $val = $uxon->hasProperty('rows_offset') ? $uxon->getProperty('rows_offset') : $uxon->getProperty('row_offset');
        if ($val !== null && $val !== '') {
            $this->setRowsOffset(IntegerDataType::cast($val));
        }
        
        if ($uxon->hasProperty('sorters')) {
            $this->getSorters()->importUxonObject($uxon->getProperty('sorters'));
        }
        
        if ($uxon->hasProperty('aggregators')) {
            $this->getAggregations()->importUxonObject($uxon->getProperty('aggregators'));
        }
        
        if (null !== $val = $uxon->getProperty('auto_sort')) {
            $val = BooleanDataType::cast($val);
            $this->setAutoSort($val);
        }
        
        if (null !== $val = $uxon->getProperty('auto_count')) {
            $val = BooleanDataType::cast($val);
            $this->setAutoCount($val);
        }
        
        if (null !== $val = $uxon->getProperty('user_input')) {
            $this->setUserInput(BooleanDataType::cast($val) === true);
        }
    }

    /**
     * Expands a sheet column template without modifying its source UXON or model group.
     *
     * @param UxonObject $uxon
     * @return UxonObject[]
     */
    private function expandColumnAttributeGroup(UxonObject $uxon) : array
    {
        // Require an explicit group selector before resolving attributes.
        $groupAlias = $uxon->getProperty('attribute_group_alias');
        if (! is_string($groupAlias) || trim($groupAlias) === '') {
            throw new UxonParserError($uxon, 'Data sheet column attribute_group_alias must be a non-empty string');
        }
        // A group selects multiple attributes, so single-column identities would be ambiguous.
        foreach (['attribute_alias', 'expression', 'name'] as $property) {
            if ($uxon->hasProperty($property)) {
                throw new UxonParserError($uxon, 'Cannot combine attribute_group_alias with "' . $property . '" in a data sheet column');
            }
        }

        // Only a colon outside group modifiers and relation brackets starts an aggregator.
        $bracketDepth = 0;
        $aggregatorStart = false;
        for ($i = 0, $length = strlen($groupAlias); $i < $length; $i++) {
            if ($groupAlias[$i] === '[') {
                // Ignore separators inside sort modifiers or qualified relation segments.
                $bracketDepth++;
            } elseif ($groupAlias[$i] === ']') {
                // Resume looking for an aggregator after leaving the brackets.
                $bracketDepth--;
            } elseif ($groupAlias[$i] === DataAggregation::AGGREGATION_SEPARATOR && $bracketDepth === 0) {
                // The first unbracketed separator starts the suffix for every generated column.
                $aggregatorStart = $i;
                break;
            }
        }
        // Resolve the group without its aggregator; apply the suffix to individual attributes later.
        $aggregator = null;
        if ($aggregatorStart !== false) {
            $aggregator = substr($groupAlias, $aggregatorStart + 1);
            $groupAlias = substr($groupAlias, 0, $aggregatorStart);
        }

        // Let the metamodel resolve built-in, named, combined and related groups in their own order.
        $group = $this->getMetaObject()->getAttributeGroup($groupAlias);
        // Keep shared column properties, but remove the shorthand rejected by ordinary columns.
        $template = $uxon->copy()->unsetProperty('attribute_group_alias');
        $definitions = [];
        foreach ($group->getAttributes() as $attribute) {
            // Preserve full relation paths and raw attribute identities rather than display labels.
            $alias = $attribute->getAliasWithRelationPath();
            if ($aggregator !== null) {
                // Aggregate each attribute separately, not the group selector.
                $alias = DataAggregation::addAggregatorToAlias($alias, $aggregator);
            }
            // Give each column its own template copy without changing the caller's UXON.
            $definitions[] = $template->copy()->setProperty('attribute_alias', $alias);
        }
        // A valid empty group naturally yields no column definitions.
        return $definitions;
    }

    /**
     *
     * {@inheritdoc}
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::removeRows()
     */
    public function removeRows(array $rowIndexes = null, bool $reindex = true) : DataSheetInterface
    {
        if ($rowIndexes !== null) {
            $rowIndexes = array_unique($rowIndexes);
            rsort($rowIndexes);
            foreach ($rowIndexes as $i) {
                $this->removeRow($i, $reindex);
            }
        } else {
            $this->rows = array();
        }
        return $this;
    }

    /**
     *
     * {@inheritdoc}
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::removeRow()
     */
    public function removeRow(int $row_number, bool $reindex = true) : DataSheetInterface
    {
        unset($this->rows[$row_number]);
        if ($reindex === true) {
            $this->rows = array_values($this->rows);
        }
        return $this;
    }

    /**
     *
     * {@inheritdoc}
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::removeRowsByUid()
     */
    public function removeRowsByUid(string $uid) : DataSheetInterface
    {
        // Do nothing if there is no UID column
        if (! $this->getUidColumn()) {
            return $this;
        }
        
        // Find all rows matching the UID and remove them starting with the
        // row with the highest number. This is important as removing a row
        // will reindex the $this->rows, changing the indexes of subsequent
        // rows. Removing higher row numbers first will leave lower row indexes
        // untouched, so the initially calculated numbers array will remain
        // valid.
        $rowNumbers = $this->getUidColumn()->findRowsByValue($uid);
        rsort($rowNumbers);
        foreach ($rowNumbers as $row_number) {
            $this->removeRow($row_number);
        }
        return $this;
    }

    /**
     *
     * {@inheritdoc}
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::isEmpty()
     */
    public function isEmpty(bool $checkValues = false) : bool
    {
        if (empty($this->rows)) {
            return true;
        } elseif ($checkValues === false) {
            return false;
        }
        
        foreach ($this->getColumns() as $col) {
            if (! $col->isEmpty(true)) {
                return false;
            }
        }
        return true;
    }

    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::isBlank()
     */
    public function isBlank() : bool
    {
        return ($this->isUnfiltered() === true && $this->isEmpty() === true);
    }

    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::isUnsorted()
     */
    public function isUnsorted() : bool
    {
        return $this->getSorters()->isEmpty() ? true : false;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::isPaged()
     */
    public function isPaged() : bool
    {
        return $this->getRowsLimit() > 0 && $this->dataSourceHasMoreRows === true;
    }

    /**
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::setPaged()
     */
    public function setPaged(bool $value) : DataSheetInterface
    {
        $this->dataSourceHasMoreRows = $value;
        return $this;
    }

    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::setFresh()
     */
    public function setFresh(bool $value) : DataSheetInterface
    {
        foreach ($this->getColumns() as $col) {
            $col->setFresh($value);
        }
        $this->is_fresh = $value;
        $this->is_fresh_tag = uniqid($this->getColumns()->count(), true);
        return $this;
    }

    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::isFresh()
     */
    public function isFresh() : bool
    {
        foreach ($this->getColumns() as $col) {
            if ($col->isFresh() === false) {
                return false;
            }
        }
        return $this->is_fresh;
    }
    
    public function getFreshStamp() : ?string
    {
        return $this->is_fresh_tag;
    }

    /**
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::hasUserInput()
     */
    public function hasUserInput() : bool
    {
        return $this->userInput;
    }

    /**
     * Set to `true` if the sheet contains values entered by a user, that are not saved yet.
     * 
     * Logic working with such a sheet may add missing columns, but never replaces existing values with data
     * from the data source. Facades set this flag for the current rows of editable widgets.
     * 
     * @uxon-property user_input
     * @uxon-type boolean
     * @uxon-default false
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::setUserInput()
     */
    public function setUserInput(bool $value) : DataSheetInterface
    {
        $this->userInput = $value;
        return $this;
    }

    public function getRowsLimit() : ?int
    {
        return $this->rows_on_page;
    }

    /**
     * Max. number of rows to read (all if not set explicitly)
     * 
     * @uxon-property rows_limit
     * @uxon-type int|null
     * 
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::setRowsLimit()
     */
    public function setRowsLimit(?int $value) : DataSheetInterface
    {
        if ($value !== null && $value < 0) {
            throw new DataSheetRuntimeError($this, 'Invalid limit "' . $value . '" for data sheet. Expecting 0 or positive values!');
        }
        $this->rows_on_page = $value;
        return $this;
    }

    public function getRowsOffset() : int
    {
        return $this->row_offset;
    }

    /**
     * Number of rows to skip when reading.
     * 
     * @uxon-property rows_offset
     * @uxon-type integer
     * 
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::setRowsOffset()
     */
    public function setRowsOffset(int $value) : DataSheetInterface
    {
        if ($value < 0) {
            throw new DataSheetRuntimeError($this, 'Invalid offset "' . $value . '" for data sheet. Expecting 0 or positive values!');
        }
        $this->row_offset = $value;
        return $this;
    }

    /**
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::removePagination()
     */
    public function removePagination() : DataSheetInterface
    {
        $this->setRowsLimit(null);
        $this->setRowsOffset(0);
        return $this;
    }

    /**
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::merge()
     */
    public function merge(DataSheetInterface $other_sheet, bool $overwriteValues = true, bool $addColumns = true) : DataSheetInterface
    {
        // Ignore empty other sheets
        if ($other_sheet->isEmpty() && $other_sheet->getFilters()->isEmpty()) {
            return $this;
        }
        // Check if both sheets are identical
        if ($this === $other_sheet) {
            return $this;
        }
        
        // Check if the sheets are based on the same object
        if ($this->getMetaObject()->getId() !== $other_sheet->getMetaObject()->getId()) {
            throw new DataSheetMergeError($this, 'Cannot merge non-empty data sheets for different objects ("' . $this->getMetaObject()->getAliasWithNamespace() . '" and "' . $other_sheet->getMetaObject()->getAliasWithNamespace() . '"): not implemented!', '6T5E8GM');
        }

        $removeColNames = [];
        if ($addColumns === false) {
            foreach ($other_sheet->getColumns() as $otherCol) {
                if (! $this->getColumns()->get($otherCol->getName())) {
                    $removeColNames[] = $otherCol->getName();
                }
            }
        }
        
        // Check if both sheets have UID columns if they are not empty
        if ((! $this->isEmpty() && ! $this->getUidColumn()) || (! $other_sheet->isEmpty() && ! $other_sheet->getUidColumn())) {
            if ($this->countRows() == $other_sheet->countRows()) {
                $this->joinLeft($other_sheet);
            } else {
                throw new DataSheetMergeError($this, 'Cannot merge data sheets without UID columns!', '6T5E8Q6');
            }
        }
        
        // TODO Merge filters too! Pay attention to the fact, that filters will be stored in the filter context,
        // so if this action is called again right away, they will come from different sources. It is important no
        // to dublicate them!
        
        // Merge columns
        // Rows are matched by UID. If both sheets have the same UIDs in the same order (e.g. because one
        // of them was calculated from the other one), the rows are matched by their position instead. This
        // also allows to merge rows, that do not have a UID yet - e.g. new rows about to be created. If that
        // is not possible and several rows have no UID, the rows may be duplicated: this is logged as a warning.
        $joinKey = $this->getMetaObject()->getUidAttributeAlias();
        if ($this->hasSameUidsInSameOrder($other_sheet)) {
            $joinKey = null;
        } else {
            $this->logMergeUidsAmbiguous($other_sheet);
        }
        if ($overwriteValues) {
            $this->joinLeft($other_sheet, $joinKey, $joinKey);
        } else {
            $baseSheet = $other_sheet->copy();
            $baseSheet->joinLeft($this, $joinKey, $joinKey);
            $this->removeRows()->addRows($baseSheet->getRows());
        }
        
        // Remove any columns, that were not there previously
        // TODO is it really a good idea to add columns and remove them afterwards? They might be
        // needed for formulas. But are formulas recalculated here anyway? If not, is that correct?
        foreach ($removeColNames as $colName) {
            $this->getColumns()->removeByKey($colName);
        }

        return $this;
    }

    /**
     * Returns TRUE if both sheets have UID columns with exactly the same values in the same row order
     * 
     * Empty UIDs are compared too, so rows without UIDs are only matched with rows at the same position.
     * 
     * @param DataSheetInterface $otherSheet
     * @return bool
     */
    protected function hasSameUidsInSameOrder(DataSheetInterface $otherSheet) : bool
    {
        $thisUidCol = $this->getUidColumn();
        $otherUidCol = $otherSheet->getUidColumn();
        if (! $thisUidCol || ! $otherUidCol || $this->countRows() !== $otherSheet->countRows()) {
            return false;
        }
        $otherUids = array_values($otherUidCol->getValues(false));
        foreach (array_values($thisUidCol->getValues(false)) as $i => $uid) {
            if ((string) $uid !== (string) $otherUids[$i]) {
                return false;
            }
        }
        return true;
    }

    /**
     * Logs a warning if rows without UIDs cannot be matched unambiguously while merging
     * 
     * Joining over empty UIDs matches every empty row of one sheet with every empty row of the
     * other sheet and multiplies the rows. These new rows may then be created multiple times when saving.
     * The merge is still performed to keep existing logic working - the log entry helps to find the cause.
     * 
     * @param DataSheetInterface $otherSheet
     * @return void
     */
    protected function logMergeUidsAmbiguous(DataSheetInterface $otherSheet) : void
    {
        $thisEmptyCnt = count($this->getUidColumn()?->findRowsByValue('') ?? []);
        $otherEmptyCnt = count($otherSheet->getUidColumn()?->findRowsByValue('') ?? []);
        if ($thisEmptyCnt > 0 && $otherEmptyCnt > 0 && ($thisEmptyCnt > 1 || $otherEmptyCnt > 1)) {
            $this->getWorkbench()->getLogger()->logException(
                new DataSheetMergeError($this, 'Merging data sheets with ' . $thisEmptyCnt . ' and ' . $otherEmptyCnt . ' rows without UID values: these rows cannot be matched unambiguously and may be duplicated!'),
                LoggerInterface::WARNING
            );
        }
    }

    public function getMetaObjectRelationPath(MetaObjectInterface $related_object)
    {
        // TODO First try to determine the path by searching for the related object among columns, filters, sorters, etc.
        // It is verly likely, that the user is interested in exactly the one relation already used! This is expecially important for
        // reverse relations, which can be ambiguous.
        return $this->getMetaObject()->findRelationPath($related_object);
    }

    /**
     * Clones the data sheet and returns the new copy.
     * The copy will point to the same meta object, but will
     * have it's own columns, filters, aggregations, etc.
     *
     * @return DataSheetInterface
     */
    public function copy() : self
    {
        $copy = DataSheetFactory::createFromUxon($this->getWorkbench(), $this->exportUxonObject());
        // Copy internal properties, that do not get exported to UXON
        foreach ($this->getColumns() as $key => $col) {
            if ($col->getIgnoreFixedValues()) {
                $copy->getColumns()->get($key)->setIgnoreFixedValues($col->getIgnoreFixedValues());
            }
        }
        
        $copy->setAutoCount($this->getAutoCount());
        if ($this->total_row_count !== null) {
            $copy->setCounterForRowsInDataSource($this->countRowsInDataSource());
        }
        
        return $copy;
    }

    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\WorkbenchDependantInterface::getWorkbench()
     */
    public function getWorkbench()
    {
        return $this->exface;
    }

    /**
     *
     * {@inheritdoc}
     *
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::getUidColumnName()
     */
    public function getUidColumnName() : ?string
    {
        if (! $this->uid_column_name) {
            $this->uid_column_name = $this->getMetaObject()->getUidAttributeAlias();
        }
        return $this->uid_column_name;
    }

    /**
     *
     * {@inheritdoc}
     *
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::setUidColumn()
     */
    public function setUidColumn(DataColumnInterface $column) : DataSheetInterface
    {
        $this->uid_column_name = $column->getName();
        return $this;
    }

    /**
     *
     * {@inheritdoc}
     *
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::dataValidate()
     */
    public function dataValidate() : bool
    {
        $this->getWorkbench()->eventManager()->dispatch(new OnBeforeValidateDataEvent($this));
        if ($this->invalid_data_flag !== true) {
            // TODO Add data type validation here
            $this->invalid_data_flag = false;
        }
        $this->getWorkbench()->eventManager()->dispatch(new OnValidateDataEvent($this));
        return $this->invalid_data_flag;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::dataCount()
     */
    public function dataCount() : ?int
    {
        try {
            $query = $this->dataReadInitQueryBuilder($this->getMetaObject());
        } catch (DataSheetReadError $dsre) {
            throw $dsre;
        } catch (\Throwable $e) {
            throw new DataSheetReadError($this, 'Cannot initialize query builder for object ' . $this->getMetaObject()->__toString() . ': ' . $e->getMessage(), null, $e);
        }
        
        try {
            $result = $query->count($this->getMetaObject()->getDataConnection());
        } catch (\Throwable $e) {
            throw new DataSheetReadError($this, $e->getMessage(), null, $e);
        }
        
        $this->setCounterForRowsInDataSource($result->getAllRowsCounter());
        return $result->getAllRowsCounter();
    }

    /**
     *
     * {@inheritdoc}
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::estimateReadDuration()
     */
    public function estimateReadDuration(int $sampleSize) : ?float
    {
        if ($sampleSize < 1) {
            throw new DataSheetRuntimeError($this, 'Cannot estimate read duration: sample size must be a positive integer, "' . $sampleSize . '" given!');
        }

        // TODO geb 2026-08-24: decide how to handle non-SQL sources. Where the underlying COUNT
        // reads every row (e.g. file or web-service objects), sampling plus counting is as
        // expensive as the full read, so estimation is pointless. For now we bail out for anything
        // but SQL - this needs a proper cross-source decision (e.g. a query-builder capability flag).
        try {
            $queryBuilder = QueryBuilderFactory::createForObject($this->getMetaObject());
        } catch (\Throwable $e) {
            return null;
        }
        if (! ($queryBuilder instanceof AbstractSqlBuilder)) {
            return null;
        }

        // Time the sample read on a copy so this sheet's rows, limit and counter stay untouched.
        $sampleSheet = $this->copy();
        $sampleSheet->setAutoCount(false);
        $sampleSheet->removeRows();
        $sampleSheet->setRowsLimit($sampleSize);

        $tStart = microtime(true);
        // TODO geb 2026-08-24: It would be nice, if we could make this data available for processing, since we've already read it.
        $sampleSheet->dataRead();
        $sampleDuration = microtime(true) - $tStart;
        $sampledRows = $sampleSheet->countRows();

        // Empty result - nothing to read.
        if ($sampledRows === 0) {
            return 0.0;
        }
        // The sample already holds every matching row, so its duration is the full read time.
        if ($sampledRows < $sampleSize) {
            return $sampleDuration;
        }

        // Extrapolate the sample duration linearly to the total number of matching rows.
        $totalRows = $this->copy()->dataCount();
        if ($totalRows === null) {
            return null;
        }
        if ($totalRows <= $sampledRows) {
            return $sampleDuration;
        }
        return $sampleDuration * ($totalRows / $sampledRows);
    }

    /**
     *
     * {@inheritdoc}
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::dataMarkInvalid()
     */
    public function dataMarkInvalid() : DataSheetInterface
    {
        $this->invalid_data_flag = true;
        return $this;
    }

    /**
     *
     * {@inheritdoc}
     *
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::isUnfiltered()
     */
    public function isUnfiltered() : bool
    {
        if ((! $this->getUidColumn() || $this->getUidColumn()->isEmpty()) && $this->getFilters()->isEmpty()) {
            return true;
        } else {
            return false;
        }
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::hasColumTotals()
     */
    public function hasColumTotals() : bool
    {
        foreach ($this->getColumns() as $col){
            if ($col->hasTotals()){
                return true;
            }
        }
        return false;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::extract()
     */
    public function extract(ConditionalExpressionInterface $conditionOrGroup, bool $readMissingData = false, ?DataLogBookInterface $logbook = null) : DataSheetInterface
    {
        $foundIdxs = $this->findRows($conditionOrGroup, $readMissingData, $logbook);
        return $this
            ->copy()
            ->removeRows()
            ->addRows($this->getRowsByIndex($foundIdxs), false, false);
    }

    /**
     *
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::findRows()
     */
    public function findRows(ConditionalExpressionInterface $conditionOrGroup, bool $readMissingData = false, ?DataLogBookInterface $logbook = null) : array
    {
        $condGrp = $conditionOrGroup->toConditionGroup();

        if ($readMissingData === true) {
            $collector = new DataCollector($this->getMetaObject());
            // IDEA prevent the collector from evaluating formulas? See previous behavior below
            $collector->addExpressions($condGrp->getRequiredExpressions());
            /*
            // TODO #DataCollector needs to be used here instead of all the following logic
            foreach ($condGrp->getRequiredExpressions($this->getMetaObject()) as $expr) {
                // IMPORTANT: only include treat attribute aliases as missing data! We do NOT need
                // formulas as columns to evaluate the respective conditions - conditions will evaluate
                // formulas on-the-fly. If added to $missingCols formulas will greatly increase probability
                // of errors in data without UIDs!
                foreach ($expr->getRequiredAttributes() as $attrAlias) {
                    if (! $this->getColumns()->getByExpression($attrAlias)) {
                        $missingCols[] = $attrAlias;
                    }
                }
            }*/
            
            try {
                $collector->collectFrom($this, $logbook);
                $checkSheet = $collector->getRequiredData();
                if ($checkSheet !== $this && $logbook !== null) {
                    $logbook->addDataSheet('Extract-data', $checkSheet);
                }
            } catch (\Throwable $e) {
                throw new DataSheetExtractError($this, 'Cannot filter/extract data rows! ' . $e->getMessage(), null, $e, $condGrp);
            }
        } else {
            $checkSheet = $this;
        }

        $foundIdxs = [];
        foreach (array_keys($this->getRows()) as $rowNr) {
            if ($condGrp->evaluate($checkSheet, $rowNr) === true) {
                $foundIdxs[] = $rowNr;
            }
        }

        return $foundIdxs;
    }
    
    /**
     * {@inheritDoc}
     * @see DataSheetInterface::extractSystemColumns()
     */
    public function extractSystemColumns(bool $keepAggregated = true, bool $keepRelated = false) : DataSheetInterface
    {
        $copy = $this->copy();
        foreach ($copy->getColumns() as $col) {
            switch (true) {
                case ! $col->isAttribute():
                case ! $col->getAttribute()->isSystem():
                case $keepAggregated === false && $col->hasAggregator():
                case $keepRelated === false && $col->getAttribute()->isRelated():
                    $copy->getColumns()->remove($col);
                    break;
            }
        }
        return $copy;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::sort()
     */
    public function sort(DataSorterListInterface $sorters = null, bool $normalizeValues = true) : DataSheetInterface
    {
        if ($this->isEmpty()) {
            return $this;
        }
        
        if ($sorters === null) {
            $sorters = $this->getSorters();
            if ($sorters->isEmpty() && $this->getAutoSort() === true) {
                $sorters = $this->getMetaObject()->getDefaultSorters();
            }
        }
        
        $sorter = new RowDataArraySorter();
        foreach ($sorters as $s) {
            $col = $this->getColumns()->getByAttribute($s->getAttribute());
            if ($col === false) {
                throw new DataSheetStructureError($this, 'Cannot sort data sheet via ' . $s->getAttributeAlias() . ': no corresponding column found!');
            }
            // Values like numbers and dates can only be sorted reliably if they are normalized!
            if ($normalizeValues === true) {
                $col->normalizeValues();
            }
            $sorter->addCriteria($col->getName(), $s->getDirection());
        }
        $this->rows = $sorter->sort($this->getRows());
        return $this;
    }

    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::sortLike()
     */
    public function sortLike(DataSheetInterface $otherSheet) : DataSheetInterface
    {
        if (! $this->getMetaObject()->isExactly($otherSheet->getMetaObject())) {
            throw new DataSheetRuntimeError($this, 'Cannot sort data sheet based on ' . $this->getMetaObject()->__toString() . ' like another sheet based on a different object! The objects must be the same!');
        }
        if (! $this->hasUidColumn(true) || ! $otherSheet->hasUidColumn(true)) {
            throw new DataSheetRuntimeError($this, 'Cannot sort data sheet based on ' . $this->getMetaObject()->__toString() . ' like another sheet: both data sheet must have UID columns filled with values!');
        }
        $orderedRowUids = $otherSheet->getUidColumn()->getValues();
        $bkpSheet = $this->copy();
        $bkpRows = $this->getRows();
        $bkpUidCol = $bkpSheet->getUidColumn();
        $this->removeRows();
        foreach ($orderedRowUids as $uid) {
            $bkpIdx = $bkpUidCol->findRowByValue($uid);
            if ($uid === false || $uid === null) {
                throw new DataSheetRuntimeError($bkpSheet, 'Cannot sort data sheet based on ' . $this->getMetaObject()->__toString() . ' like another sheet: row UID "' . $uid . '" found in sorted sheet, but not in the other sheet!');
            }
            $this->addRow($bkpRows[$bkpIdx], false, false);
        }
        if ($this->countRows() !== $bkpSheet->countRows()) {
            throw new DataSheetRuntimeError($bkpSheet, 'Cannot restore sorting order: row count mismatch!');
        }
        return $this;
    }

    /**
     *
     * {@inheritdoc}
     * @see \exface\Core\Interfaces\iCanBeConvertedToUxon::getUxonSchemaClass()
     */
    public static function getUxonSchemaClass() : ?string
    {
        return DataSheetSchema::class;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::hasAggregateAll()
     */
    public function hasAggregateAll() : bool
    {
        if ($this->aggregateAll === null) {
            if ($this->hasAggregations() === true) {
                return false;
            }
            
            if ($this->getColumns()->isEmpty()) {
                return false;
            }
            
            foreach ($this->getColumns() as $col) {
                if ($col->hasAggregator() === false && ! $col->isCalculated()) {
                    return false;
                }
            }
            
            return true;
        }
        return $this->aggregateAll;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::getRowsDecrypted()
     */
    public function getRowsDecrypted(int $how_many = 0, int $offset = 0, string $secret = null) : array
    {
        $encryptedRows = $this->getRows($how_many, $offset);
        if (empty($encryptedRows)) {
            return $encryptedRows;
        }
        $secret = $secret ?? EncryptedDataType::getSecret($this->getWorkbench());
        $rows = array_slice($encryptedRows, 0);
        $columns = $this->getColumns();
        foreach ($rows as $idx => $row) {
            foreach ($columns as $col) {
                $datatype = $col->getDataType();
                if ($datatype instanceof EncryptedDataType) {
                    $colName = $col->getName();
                    $encrypted = $row[$colName];
                    if ($datatype->isValueEncrypted($encrypted)) {
                        $decrypted = EncryptedDataType::decrypt($secret, $encrypted, $datatype->getEncryptionPrefix());
                        $row[$colName] = $decrypted;
                    }
                }
            }
            $rows[$idx] = $row;
        }
        return $rows;
    }

    /**
     * @param array $rowData
     * @return int[]
     */
    public function findRowsByValues(array $rowData) : array
    {
        $result = [];
        foreach ($this->getRows() as $idx => $row) {
            foreach ($rowData as $fld => $val) {
                if ($row[$fld] !== $val) {
                    continue 2;
                }
            }
            $result[] = $idx;
        }
        return $result;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\iCanGenerateDebugWidgets::createDebugWidget()
     */
    public function createDebugWidget(DebugMessage $debug_widget, string $tabCaption = 'Data Sheet')
    {
        // Add a tab with the data sheet UXON
        $uxon_tab = $debug_widget->createTab();
        $uxon_tab->setCaption($tabCaption);
        $debugSheet = $this->createDebugSheet();
        $uxon_widget = WidgetFactory::createFromUxonInParent($uxon_tab, new UxonObject([
            'widget_type' => 'InputUxon',
            'caption' => PhpClassDataType::findClassNameWithoutNamespace(get_class($this)),
            'hide_caption' => true,
            'width' => '100%',
            'height' => '100%',
            'disabled' => true,
            'root_prototype' => '\\' . DataSheet::class,
            'root_object' => $this->getMetaObject()->getAliasWithNamespace(),
            'value' => $debugSheet->exportUxonObject()->toJson(true)
        ]));
        $uxon_tab->addWidget($uxon_widget);
        $debug_widget->addTab($uxon_tab);
        return $debug_widget;
    }

    /**
     * Creates a debug version of this instance, censoring and truncating data as needed
     * for presentation in debug widgets and messages. 
     * 
     * Works recursively.
     * 
     * @return DataSheetInterface
     */
    protected function createDebugSheet() : DataSheetInterface
    {
        $debugSheet = $this->getCensoredDataSheet();
        if (! $debugSheet->isEmpty()) {
            foreach ($debugSheet->getColumns() as $col) {
                $dataType = $col->getDataType();

                // Reduce displayed data to prevent memory overflow.
                switch (true) {
                    case $dataType instanceof BinaryDataType:
                        // Binary data is not human-readable and can be discarded.
                        $col->setValueOnAllRows(null);
                        break;
                    case $dataType instanceof StringDataType:
                        // Truncate strings that go beyond human-readable lengths.
                        foreach ($col->getValues() as $rowNo => $value) {
                            if($value !== null && is_string($value) && mb_strlen($value) > self::DEBUG_STRING_MAX_LENGTH) {
                                $col->setValue($rowNo, mb_substr($value, 0, self::DEBUG_STRING_MAX_LENGTH) . '... (truncated value of ' . ByteSizeDataType::formatWithScale(mb_strlen($value)) . ')');
                            }
                        }
                        break;
                    case $dataType instanceof DataSheetDataType:
                        // Truncate strings that go beyond human-readable lengths.
                        foreach ($col->getValues() as $rowNo => $value) {
                            switch (true) {
                                case $value instanceof DataSheetInterface:
                                    $subsheet = $value;
                                    break;
                                case is_array($value):
                                case $value instanceof UxonObject: 
                                    $subsheet = DataSheetFactory::createFromAnything($this->getWorkbench(), $value);
                                    break;
                                default:
                                    $subsheet = null;
                            }
                            if ($subsheet !== null) {
                                $col->setValue($rowNo, $subsheet->createDebugSheet()->exportUxonObject()->toArray());
                            }
                        }
                        break;
                }
            }
        }
        return $debugSheet;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::getCensoredDataSheet()
     */
    public function getCensoredDataSheet() : DataSheetInterface
    {
        $dataSheet = $this->copy();
        foreach ($dataSheet->getColumns() as $col) {
            if ($col->getDataType()->isSensitiveData() === true) {
                for ($i = 0; $i < $dataSheet->countRows(); $i++) {
                    $col->setValue($i, 'CENSORED');
                }
            }
        }
        return $dataSheet;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::getRowsDiff()
     */
    public function getRowsDiff(DataSheetInterface $otherSheet, array $exclude = [], bool $ignoreEmptyCols = false) : array
    {
        $diffRows = [];
        $diffIdxs = [];
        
        $excludeColumns = [];
        foreach ($exclude as $excl) {
            switch (true) {
                case $excl instanceof MetaAttributeInterface:
                    if ($col = $this->getColumns()->getByAttribute($excl)) {
                        $excludeColumns[] = $col;
                    }
                    break;
                case $excl instanceof DataColumnInterface:
                    $excludeColumns[] = $excl;
                    break;
                default:
                    if ($col = $this->getColumns()->getByExpression($excl)) {
                        $excludeColumns[] = $col;
                    }
                    break;                
            }
        }
        
        foreach ($this->getColumns() as $thisCol) {
            if (in_array($thisCol, $excludeColumns)) {
                continue;
            }
            switch (true) {
                // If both sheets have the column, diff values in the
                case $otherCol = $otherSheet->getColumns()->get($thisCol->getName()):
                    $diffIdxs = array_merge($diffIdxs, array_keys($thisCol->diffRows($otherCol)));
                    break;
                // If the other sheet has no corresponding colum AND we can ignore empty columns, ignore this column
                // if it is empty.
                case $ignoreEmptyCols === true && $thisCol->isEmpty(true):
                    break;
                // Otherwise treat ALL rows as diffs
                default:
                    $diffIdxs = array_merge($diffIdxs, array_keys($thisCol->getValues(false)));
                    break;
            }
        }
        $diffIdxs = array_unique($diffIdxs);
        sort($diffIdxs);
        foreach ($diffIdxs as $i) {
            $diffRows[$i] = $this->getRow($i);
        }
        return $diffRows;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::removeRowDuplicates()
     */
    public function removeRowDuplicates() : array
    {
        $rowHashes = [];
        $removeRows = [];
        if ($this->hasUidColumn() && count(array_unique($this->getUidColumn()->getValues(false))) === $this->countRows()) {
            return $removeRows;
        }
        foreach ($this->getRows() as $i => $row) {
            $rowHash = json_encode($row);
            if (in_array($rowHash, $rowHashes)) {
                $removeRows[$i] = $row;
            } else {
                $rowHashes[$i] = $rowHash;
            }
        }
        if (! empty($removeRows)) {
            foreach (array_reverse(array_keys($removeRows)) as $i) {
                $this->removeRow($i);
            }
        }
        return $removeRows;
    }

    /**
     *
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::getSingleRow()
     */
    public function getSingleRow(string $errorOnNotFound = null, string $errorOnMultiple = null) : array
    {
        $cnt = $this->countRows();
        if ($cnt === 0) {
            // TODO #translate
            if ($errorOnNotFound !== null) {
                $msg = StringDataType::replacePlaceholders($errorOnNotFound, [
                    'filters' => $this->getFilters()->__toString()
                ]);
            } else {
                $msg = 'No data for ' . $this->getMetaObject()->__toString() . ' was found while expacting exaclty one row for filter "' . $this->getFilters()->__toString() . '"';
                if (! $this->getFilters()->isEmpty()) {
                    $msg .= 'Using filters "' . $this->getFilters()->__toString() . '"';
                }
            }
            throw new DataNotFoundError($this, $msg);
        }
        if ($cnt > 1) {
            // TODO #translate
            if ($errorOnMultiple !== null) {
                $msg = StringDataType::replacePlaceholders($errorOnMultiple, [
                    'filters' => $this->getFilters()->__toString()
                ]);
            } else {
                $msg = 'Found multiple data rows for ' . $this->getMetaObject()->__toString() . ' while expecting exaclty one row for filter "' . $this->getFilters()->__toString() . '"';
            }
            throw new DataNotFoundError($this, $msg);
        }
        return $this->rows[0];
    }
    
    /**
     *
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::extractRows()
     */
    public function extractRows(array $rowIndexes, bool $reindex = true) : DataSheetInterface
    {
        $copy = $this->copy();
        $allIdx = $this->getRowIndexes();
        $removeIdx = array_diff($allIdx, $rowIndexes);
        return $copy->removeRows($removeIdx, $reindex);
    }

    /**
     *
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::isCacheable()
     */
    public function isCacheable() : bool
    {
        return $this->is_cacheable;
    }

    /**
     *
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSheets\DataSheetInterface::setCacheable()
     */
    public function setCacheable(bool $trueOrFalse) : DataSheetInterface
    {
        $this->is_cacheable = $trueOrFalse;
        return $this;
    }
}