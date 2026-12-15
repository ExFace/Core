<?php
namespace exface\Core\CommonLogic\DataSheets\Mappings;

use exface\Core\Interfaces\DataSheets\DataSheetInterface;
use exface\Core\Interfaces\Model\ConditionInterface;
use exface\Core\Interfaces\Model\ExpressionInterface;
use exface\Core\DataTypes\ComparatorDataType;
use exface\Core\Interfaces\DataSheets\DataFilterToColumnMappingInterface;
use exface\Core\Interfaces\Model\ConditionGroupInterface;
use exface\Core\Interfaces\Debug\LogBookInterface;
use exface\Core\Exceptions\DataSheets\DataMappingFailedError;

/**
 * Maps all filters matching the given expression from one sheet to a column of another sheet.
 * 
 * This mapping searches all filter conditions of the input data sheet for those, where the
 * left expression matches the from-expression and puts their values into a (new) column of the
 * to-sheet, that is created via the to-expression.
 * 
 * By setting the mapping-properties `to_single_row` and `to_single_row_separator` you can
 * make all values concatenated into a single value, that will be put in the first row of
 * the to-sheet.
 * 
 * By default, all filter conditions (even those in nested condition groups) are used as
 * source for the mapping. However, if `from_comparator` is provided, only those filters
 * matching this comparator will be used.
 * 
 * Multi-select filters yield multiple values resulting in multiple rows in the to-sheet
 * unless `to_single_row` is set to `true`. A single value fills all existing destination rows.
 * Multiple values are assigned by position when row counts match; mismatched counts are an error.
 * Without `from_comparator`, the mapping accepts `=`, `==` and `[` conditions.
 * 
 * If `inherit_filters` is set in the mapper, matching filters will NOT be inherited by
 * default (because they are transformed to columns). If you want them to get inherited,
 * set `prevent_inheriting_filter` to `false` for this mapping.
 * 
 * Example mapper for a single order: copy the selected product rows, then fill every row's
 * order reference from an exact filter. The illustrative objects belong to a payload app.
 * 
 * ```json
 * {
 *   "from_object_alias": "app.Shop.PRODUCT",
 *   "to_object_alias": "app.Shop.ORDER_LINE",
 *   "inherit_columns": false,
 *   "column_to_column_mappings": [
 *     {"from": "ID", "to": "PRODUCT"}
 *   ],
 *   "filter_to_column_mappings": [
 *     {"from": "ORDER_LINE__ORDER", "to": "ORDER"}
 *   ]
 * }
 * 
 * ```
 * 
 * @see \exface\Core\Interfaces\DataSheets\DataColumnMappingInterface
 * 
 * @author Andrej Kabachnik
 * 
 */
class DataFilterToColumnMapping extends DataColumnMapping implements DataFilterToColumnMappingInterface 
{
    private ?string $comparator = null;
    
    private ?string $toSingleRowSeparator = null;
    
    private bool $toSingleRow = false;
    
    private bool $removeFilter = true;

    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSheets\DataMappingInterface::map()
     */
    public function map(DataSheetInterface $fromSheet, DataSheetInterface $toSheet, LogBookInterface $logbook = null)
    {
        $fromExpr = $this->getFromExpression();
        $toExpr = $this->getToExpression();
        
        $conditions = $this->findFilterConditions($fromSheet->getFilters(), $fromExpr, $this->getFromComparator());
        $values = [];
        foreach ($conditions as $cond) {
            /* @var $cond ConditionInterface */
            if ($cond->getValue() === '' || $cond->getValue() === null) {
                continue;
            }
            if ($cond->getComparator() === ComparatorDataType::IN) {
                if (is_array($cond->getValue()) === true) {
                    $condVals = $cond->getValue();
                } else {
                    $delim = $cond->getExpression()->isMetaAttribute() ? $cond->getExpression()->getAttribute()->getValueListDelimiter() : EXF_LIST_SEPARATOR;
                    $condVals = explode($delim, $cond->getValue());
                }
                $values = array_merge($values, $condVals);
            } else {
                $values[] = $cond->getValue();
            }
        }
        
        if (empty($values) === true) {
            return $toSheet;
        }

        $values = array_values(array_unique($values));
        
        if ($this->getToSingleRow() === true) {
            if ($this->getToSingleRowSeparator() !== null) {
                $separator = $this->getToSingleRowSeparator();
            } elseif ($toExpr->isMetaAttribute() === true) {
                $separator = $toExpr->getAttribute()->getValueListDelimiter();
            } else {
                $separator = EXF_LIST_SEPARATOR;
            }
            $values = [implode($separator, $values)];
        }
        
        $column = $toSheet->getColumns()->getByExpression($toExpr)
            ?: $toSheet->getColumns()->addFromExpression($toExpr);
        switch (true) {
            // Empty destinations only gain rows when row creation is enabled.
            case $toSheet->isEmpty():
                if ($this->getCreateRowInEmptyData()) {
                    $column->setValues($values);
                }
                break;
            // One distinct value applies to every row without multiplying rows.
            case count($values) === 1:
                $column->setValueOnAllRows($values[0]);
                break;
            // Matching counts permit positional assignment without duplication.
            case count($values) === $toSheet->countRows():
                $column->setValues($values);
                break;
            // Other counts are ambiguous; never truncate or multiply implicitly.
            default:
                throw new DataMappingFailedError(
                    $this,
                    $fromSheet,
                    $toSheet,
                    'Cannot map ' . count($values) . ' distinct values from filter "' . $fromExpr->toString()
                    . '" to column "' . $toExpr->toString() . '": the destination has ' . $toSheet->countRows()
                    . ' rows. Supply one value to fill all destination rows, or one value per destination row for positional mapping.',
                    null,
                    null,
                    $logbook
                );
        }
        $logbook?->addLine('Mapped ' . count($values) . ' filter values to `' . $toExpr->toString() . '`; result: ' . $toSheet->countRows() . ' rows.');
        
        return $toSheet;
    }
    
    /**
     * 
     * @param DataSheetInterface $fromSheet
     * @param ExpressionInterface $fromExpression
     * @param string $comparator
     * @return ConditionInterface[]
     */
    protected function findFilterConditions(ConditionGroupInterface $fromConditionGroup, ExpressionInterface $fromExpression, string $comparator = null) : array
    {
        $exprString = $fromExpression->__toString();
        $preventInheriting = $this->getPreventInheritingFilter();
        $result = [];
        
        foreach ($fromConditionGroup->getConditions() as $condition) {
            $condComp = $condition->getComparator();
            if (strcasecmp($condition->getExpression()->__toString(), $exprString) === 0) {
                if ($comparator === $condComp || (($comparator === null || $comparator === '')
                    && in_array($condComp, [ComparatorDataType::IS, ComparatorDataType::EQUALS, ComparatorDataType::IN], true))) {
                    $result[] = $condition;
                    if ($preventInheriting) {
                        $fromConditionGroup->removeCondition($condition);
                    }
                }
            }
        }
        
        foreach ($fromConditionGroup->getNestedGroups() as $group) {
            $result = array_merge($result, $this->findFilterConditions($group, $fromExpression, $comparator));
        }
        
        return $result;
    }

    /**
     * Filters supply values directly; their expressions must not become SELECT columns.
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSheets\DataMappingInterface::getRequiredExpressions()
     */
    public function getRequiredExpressions(DataSheetInterface $dataSheet) : array
    {
        return [];
    }
    
    /**
     * @return string|NULL $comparator
     */
    protected function getFromComparator() : ?string
    {
        return $this->comparator;
    }

    /**
     * Take only filters with this comparator.
     * 
     * @uxon-property from_comparator
     * @uxon-type metamodel:comparator
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSheets\DataFilterToColumnMappingInterface::setFromComparator()
     */
    public function setFromComparator(string $comparator) : DataFilterToColumnMappingInterface
    {
        $this->comparator = $comparator;
        return $this;
    }
    
    /**
     *
     * @return bool
     */
    protected function getToSingleRow() : bool
    {
        return $this->toSingleRow;
    }
    
    /**
     * Set to TRUE to concatenate all values into a single row in the resulting column using the `to_single_row_separator`
     * 
     * @uxon-property to_single_row
     * @uxon-type boolean
     * @uxon-default false
     * 
     * @param bool $value
     * @return DataFilterToColumnMappingInterface
     */
    public function setToSingleRow(bool $value) : DataFilterToColumnMappingInterface
    {
        $this->toSingleRow = $value;
        return $this;
    }
    
    /**
     *
     * @return string|null
     */
    protected function getToSingleRowSeparator() : ?string
    {
        return $this->toSingleRowSeparator;
    }
    
    /**
     * A separator to concatenate all values into a single row in the resulting column.
     * 
     * If set, `to_single_row` is automatically assumed to be `true`.
     * 
     * @uxon-property to_single_row_separator
     * @uxon-type string
     * 
     * @param string $value
     * @return DataFilterToColumnMappingInterface
     */
    public function setToSingleRowSeparator(string $value) : DataFilterToColumnMappingInterface
    {
        $this->toSingleRowSeparator = $value;
        $this->toSingleRow = true;
        return $this;
    }
    
    /**
     *
     * @return bool
     */
    public function getPreventInheritingFilter() : bool
    {
        return $this->removeFilter;
    }
    
    /**
     * Set to FALSE if you want the to-sheet to inherit the filter if possible.
     * 
     * @uxon-property prevent_inheriting_filter
     * @uxon-type boolean
     * @uxon-default true 
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSheets\DataFilterToColumnMappingInterface::setPreventInheritingFilter()
     */
    public function setPreventInheritingFilter(bool $value) : DataFilterToColumnMappingInterface
    {
        $this->removeFilter = $value;
        return $this;
    }
}