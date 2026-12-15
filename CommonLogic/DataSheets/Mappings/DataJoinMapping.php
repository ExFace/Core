<?php
namespace exface\Core\CommonLogic\DataSheets\Mappings;

use exface\Core\Interfaces\DataSheets\DataSheetInterface;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\Factories\DataSheetFactory;
use exface\Core\Factories\ExpressionFactory;
use exface\Core\Interfaces\Model\ExpressionInterface;
use exface\Core\Interfaces\DataSheets\DataColumnInterface;
use exface\Core\Interfaces\DataSheets\DataColumnMappingInterface;
use exface\Core\Interfaces\Debug\LogBookInterface;
use exface\Core\Exceptions\DataSheets\DataMappingConfigurationError;
use exface\Core\Exceptions\UxonSyntaxError;
use exface\Core\CommonLogic\DataSheets\DataSheetJoinRules;
use exface\Core\DataTypes\ComparatorDataType;
use exface\Core\Factories\DataSheetMapperFactory;
use exface\Core\Factories\ConditionGroupFactory;
use exface\Core\Interfaces\Model\ConditionGroupInterface;
use exface\Core\Templates\Placeholders\TaskParamsPlaceholders;

/**
 * Joins additional data to the current mapped destination using left, right or inner joins.
 * 
 * Use `join_on_columns` for one or more matching key pairs. `join_on_filters` explicitly limits
 * source reads; it never follows automatically from the matching keys. The optional
 * `join_data_sheet_mapper` maps a source object into the destination object's shape and may contain
 * nested joins. When it is provided, `join_data_sheet` may be omitted.
 * 
 * Put mappings creating destination keys before joins. With `join_on_columns`, original destination values win on matches,
 * including nulls. Multiple matches produce multiple rows; the enclosing mapper's existing
 * `remove_duplicate_rows` behavior is unchanged.
 * 
 * If the join data contains unsaved user input (e.g. `[#~task:prefill#]` with the current rows of an editable widget),
 * it is never read again and its values win on matches instead - except for the `join_on_columns` keys. A
 * `join_data_sheet_mapper` with the same from- and to-object only needs to list the columns to take over: the
 * keys are added automatically.
 * 
 * Example with composite keys, a filtered source and a mapper (mocked objects of an example app):
 * 
 * ```json
 * {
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
 * See [ReadData joins](https://github.com/ExFace/Core/blob/1.x-dev/Docs/Creating_UIs/ReadData_joins.md)
 * for more examples. The following cross-object example uses the legacy single-key
 * configuration, whose existing behavior is retained: right values overwrite existing ones.
 * 
 * This allows to append columns from one data sheet to another even if the objects
 * of the two sheets have no relations between each other. All you need to known,
 * is which columns on both sides should have the same values!
 * 
 * **NOTE for legacy configurations:** This mapper does not change the meta object of the data - it just adds
 * columns. It is your responsibility to watch out for conflicts between attribute names
 * of the object of the input data and that of the `join_data_sheet`. Also keep in mind,
 * that the added column do not have correct data types.
 * 
 * For example, concider a data sheet with the number of deliveries per estimated time of
 * arrival (OTA) date. We can use a JOIN-mapping to include ALL dates now and not only
 * those that have deliveries:
 * 
 * ```json
 *  {
 *     "joins": [
 *        {
 *          "join": "right",
 *          "join_input_data_on_attribute": "OTA",
 *          "join_data_sheet_on_attribute": "DATE",
 *          "join_data_sheet": {
 *            "object_alias": "exface.Core.DATE_DIMENSION",
 *            "filters": {
 *              "operator": "AND",
 *              "conditions": [
 *                {"expression": "START_DATE", "comparator": "==", "value": -30},
 *                {"expression": "END_DATE", "comparator": "==", "value": 0}
 *              ]
 *            },
 *            "columns": [
 *              {"attribute_alias": "DATE"}
 *            ]
 *         }
 *        }
 *     ]
 * }
 * 
 * ```
 * 
 * The result will have a row for every day and all columns of the mappers input sheet
 * with corresponding values if the match the day.
 * 
 * @author Andrej Kabachnik
 * 
 */
class DataJoinMapping extends AbstractDataSheetMapping 
{
    const JOIN_TYPE_LEFT = 'left';
    
    const JOIN_TYPE_RIGHT = 'right';

    const JOIN_TYPE_INNER = 'inner';

    private array $joinOnColumns = [];

    private array $joinOnFilters = [];

    private ?UxonObject $joinMapperUxon = null;
    
    private $joinType = self::JOIN_TYPE_LEFT;
    
    private $joinSheet = null;

    private bool $joinSheetPlaceholderEmpty = false;

    private ?string $joinSheetTaskParam = null;
    
    private $inputSheetKey = null;
    
    private $inputSheetKeyExpression = null;
    
    private $joinSheetKey = null;
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSheets\DataMappingInterface::map()
     */
    public function map(DataSheetInterface $fromSheet, DataSheetInterface $toSheet, LogBookInterface $logbook = null)
    {
        if ($this->joinSheetPlaceholderEmpty) {
            $logbook?->addLine('Skipping JOIN: `join_data_sheet` is empty - e.g. a `[#~task:prefill#]` placeholder without data on the first load.');
            return $toSheet;
        }
        if ($this->joinSheetTaskParam !== null) {
            throw new DataMappingConfigurationError($this, 'The placeholder `[#' . TaskParamsPlaceholders::DEFAULT_PREFIX . $this->joinSheetTaskParam . '#]` in join_data_sheet was not replaced by task data. It can only be used in actions, that render task placeholders in their joins - e.g. ReadData.');
        }
        if ($this->joinOnColumns !== []) {
            if ($this->inputSheetKey !== null || $this->joinSheetKey !== null) {
                throw new DataMappingConfigurationError($this, 'Use either join_on_columns or the legacy single-key JOIN properties, not both.');
            }
            $joinSheet = $this->readJoinDataSheet($toSheet, $logbook);
            $rules = $this->createJoinRules($joinSheet);
            foreach ($this->joinOnColumns as $pair) {
                $left = $toSheet->getColumns()->getByExpression($pair['left']);
                $right = $joinSheet->getColumns()->getByExpression($pair['right']);
                if (! $left || ! $right) {
                    $logbook?->addLine('JOIN cannot run: destination key `' . $pair['left'] . '` or mapped-source key `' . $pair['right'] . '` is missing. Mappings execute in registration order.');
                    throw new DataMappingConfigurationError($this, 'Missing JOIN key "' . $pair['left'] . '" or "' . $pair['right'] . '". Place mappings producing destination keys before joins and map the source key explicitly in the join_data_sheet_mapper.');
                }
                $rules->addKeyPair($left->getName(), $right->getName());
            }
            $result = $toSheet->copy()->join($joinSheet, $rules);
            $logbook?->addLine(ucfirst($this->getJoinType()) . ' join: ' . $toSheet->countRows() . ' left rows, ' . $joinSheet->countRows() . ' right rows, ' . $result->countRows() . ' result rows.');
            return $result;
        }
        if ($this->joinMapperUxon !== null || $this->joinOnFilters !== [] || $this->getJoinType() === self::JOIN_TYPE_INNER) {
            throw new DataMappingConfigurationError($this, 'Mapped sources, join_on_filters and inner joins require join_on_columns.');
        }
        $joinSheet = $this->getJoinDataSheet();
        if ($joinSheet === null) {
            throw new DataMappingConfigurationError($this, 'A join_data_sheet is required for a legacy JOIN.');
        }
        // Never re-read user input - it would replace the user's values with those from the data source
        if (! $joinSheet->isFresh() && ! $joinSheet->hasUserInput()) {
            $joinSheet->dataRead();
        }
        // Legacy right joins also retain their source object's identity and overwrite direction.
        $left = $this->getJoinType() === self::JOIN_TYPE_RIGHT ? $joinSheet : $toSheet;
        $right = $this->getJoinType() === self::JOIN_TYPE_RIGHT ? $toSheet : $joinSheet;
        $inputKey = $this->getJoinInputDataKeyColumn($fromSheet)->getName();
        $sourceKey = $this->getJoinDataKeyColumn($joinSheet)->getName();
        $rules = $this->getJoinType() === self::JOIN_TYPE_RIGHT
            ? new DataSheetJoinRules($sourceKey, $inputKey)
            : new DataSheetJoinRules($inputKey, $sourceKey);
        $logbook?->addLine('Applying legacy JOIN rules: case-insensitive keys, right values overwrite; source/destination swap for right retention.');
        return $left->join($right, $rules);
    }
    
    /**
     * 
     * @return string
     */
    protected function getJoinType() : string
    {
        return $this->joinType;
    }
    
    /**
     * Choose which rows to retain: left, right or only matching rows (inner).
     * 
     * @uxon-property join
     * @uxon-type [left,right,inner]
     * @uxon-default left
     * 
     * @param string $type
     * @return DataJoinMapping
     */
    protected function setJoin(string $type) : DataJoinMapping
    {
        $this->joinType = mb_strtolower($type);
        if (! in_array($this->joinType, [self::JOIN_TYPE_LEFT, self::JOIN_TYPE_RIGHT, self::JOIN_TYPE_INNER], true)) {
            throw new DataMappingConfigurationError($this, 'Unsupported JOIN type "' . $type . '".');
        }
        return $this;
    }
    
    /**
     * 
     * @return DataSheetInterface|null
     */
    protected function getJoinDataSheet() : ?DataSheetInterface
    {
        return $this->joinSheet;
    }
    
    /**
     * The data sheet to join - can be based on any (even unrelated) object.
     *
     * Instead of a data sheet you can also use a placeholder for data sent with the current request.
     * In particular, `[#~task:prefill#]` in a `ReadData` action contains the current rows of an
     * editable widget (e.g. a `DataSpreadSheet`), if the user changed something there. These rows
     * are marked as user input: they are never read again and their values win over the data from
     * the data source on a match - except for the `join_on_columns` keys. Use the
     * `join_data_sheet_mapper` to choose, which columns may be taken from the user input.
     * 
     * If the placeholder has no data (e.g. on the first load), the join is skipped.
     * 
     * @uxon-property join_data_sheet
     * @uxon-type \exface\Core\CommonLogic\DataSheets\DataSheet|string
     * @uxon-template {"object_alias":"","columns":[{"attribute_alias":""}],"filters":{"operator":"AND","conditions":[{"expression":"","comparator":"==","value":""}]}}
     * 
     * @param UxonObject|string $value
     * @return DataJoinMapping
     */
    protected function setJoinDataSheet(UxonObject|string $value) : DataJoinMapping
    {
        $this->joinSheetPlaceholderEmpty = false;
        $this->joinSheetTaskParam = null;
        if (is_string($value)) {
            // A task placeholder, that was not rendered yet: remember it, so the action can tell, which
            // task data this join is waiting for (see getJoinDataSheetTaskParam())
            if (null !== $taskParam = TaskParamsPlaceholders::findTaskParamInPlaceholder($value)) {
                $this->joinSheet = null;
                $this->joinSheetTaskParam = $taskParam;
                return $this;
            }
            // An empty string is a rendered placeholder without data
            if (trim($value) === '') {
                $this->joinSheet = null;
                $this->joinSheetPlaceholderEmpty = true;
                return $this;
            }
            try {
                $value = UxonObject::fromJson($value);
            } catch (UxonSyntaxError $e) {
                throw new DataMappingConfigurationError($this, 'Expected a data sheet as JSON in join_data_sheet.', null, $e);
            }
            if (! $value->hasProperty('object_alias')) {
                throw new DataMappingConfigurationError($this, 'The data sheet JSON in join_data_sheet requires an object_alias.');
            }
        }
        $this->joinSheet = DataSheetFactory::createFromUxon($this->getWorkbench(), $value);
        return $this;
    }
    
    /**
     * 
     * @return string
     */
    protected function getJoinInputDataOnAttributeAlias() : string
    {
        return $this->inputSheetKey;
    }
    
    /**
     * 
     * @return ExpressionInterface
     */
    protected function getJoinInputDataOnExpression() : ExpressionInterface
    {
        if ($this->inputSheetKey === null) {
            throw new DataMappingConfigurationError($this, 'Please configure join_on_columns.');
        }
        if ($this->inputSheetKeyExpression === null) {
            $this->inputSheetKeyExpression = ExpressionFactory::createForObject($this->getMapper()->getFromMetaObject(), $this->inputSheetKey);
        }
        return $this->inputSheetKeyExpression;
    }
    
    /**
     * 
     * @param DataSheetInterface $fromSheet
     * @return DataColumnInterface
     */
    protected function getJoinInputDataKeyColumn(DataSheetInterface $fromSheet) : DataColumnInterface
    {
        $col = $fromSheet->getColumns()->getByExpression($this->getJoinInputDataOnExpression());
        if (! $col) {
            throw new DataMappingConfigurationError($this, 'JOIN key column "' . $this->getJoinInputDataOnExpression()->__toString() . '" not found in input data!');
        }
        return $col;
    }
    
    /**
     * Legacy input attribute to match; use join_on_columns for new configurations.
     * 
     * @uxon-property join_input_data_on_attribute
     * @uxon-type metamodel:attribute
     * 
     * @param string $value
     * @return DataJoinMapping
     */
    protected function setJoinInputDataOnAttribute(string $value) : DataJoinMapping
    {
        $this->inputSheetKey = $value;
        $this->inputSheetKeyExpression = null;
        return $this;
    }
    
    /**
     * 
     * @return string
     */
    protected function getJoinDataSheetOnAttributeAlias() : string
    {
        return $this->joinSheetKey;
    }
    
    /**
     * 
     * @param DataSheetInterface $toSheet
     * @return DataColumnInterface
     */
    protected function getJoinDataKeyColumn(DataSheetInterface $toSheet) : DataColumnInterface
    {
        $col = $toSheet->getColumns()->getByExpression($this->getJoinDataSheetOnAttributeAlias());
        if (! $col) {
            throw new DataMappingConfigurationError($this, 'JOIN key column "' . $this->getJoinDataSheetOnAttributeAlias() . '" not found in input data!');
        }
        return $col;
    }
    
    /**
     * Legacy join-source attribute to match; use join_on_columns for new configurations.
     * 
     * @uxon-property join_data_sheet_on_attribute
     * @uxon-type metamodel:attribute
     * 
     * @param string $value
     * @return DataJoinMapping
     */
    protected function setJoinDataSheetOnAttribute(string $value) : DataJoinMapping
    {
        $this->joinSheetKey = $value;
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSheets\DataMappingInterface::getRequiredExpressions()
     */
    public function getRequiredExpressions(DataSheetInterface $dataSheet) : array
    {
        if ($this->joinOnColumns !== []) {
            // Destination keys produced by preceding mappings must not be read from another source object.
            if (! $this->getMapper()->getFromMetaObject()->isExactly($this->getMapper()->getToMetaObject())) {
                return [];
            }
            $produced = [];
            foreach ($this->getMapper()->getMappings() as $mapping) {
                if ($mapping === $this) {
                    break;
                }
                if ($mapping instanceof DataColumnMappingInterface) {
                    $produced[] = $mapping->getToExpression()->toString();
                }
            }
            return array_values(array_filter($this->getLeftRequiredExpressions($dataSheet), static function (ExpressionInterface $expression) use ($produced) {
                return ! in_array($expression->toString(), $produced, true);
            }));
        }
        return [$this->getJoinInputDataOnExpression()];
    }

    /**
     * Match all listed column pairs against the current mapped destination sheet.
     * 
     * Each pair has a `left` expression of the destination sheet and a `right` expression of the
     * join source. Original values win on matches, including empty values. Multiple matches produce
     * multiple rows.
     * 
     * @uxon-property join_on_columns
     * @uxon-type object[]
     * @uxon-template [{"left":"","right":""}]
     * 
     * @param UxonObject $pairs
     * @return DataJoinMapping
     */
    protected function setJoinOnColumns(UxonObject $pairs) : DataJoinMapping
    {
        $this->joinOnColumns = $this->parsePairs($pairs);
        if ($this->joinOnColumns === []) {
            throw new DataMappingConfigurationError($this, 'join_on_columns must contain at least one key pair.');
        }
        return $this;
    }

    /**
     * Explicitly transfer equality/IN restrictions, falling back to distinct destination-column values.
     * 
     * The right expression belongs to the join source before its mapper runs. Unsupported relevant
     * OR restrictions and unresolved inputs are errors; empty value sets produce an empty source.
     * Each pair has a `left` expression of the destination sheet and a `right` expression of the
     * join source.
     * 
     * @uxon-property join_on_filters
     * @uxon-type object[]
     * @uxon-template [{"left":"","right":""}]
     * 
     * @param UxonObject $pairs
     * @return DataJoinMapping
     */
    protected function setJoinOnFilters(UxonObject $pairs) : DataJoinMapping
    {
        $this->joinOnFilters = $this->parsePairs($pairs);
        return $this;
    }

    /**
     * Map the join source into the destination object's shape before joining it.
     * 
     * Without join_data_sheet, the mapper's from-object supplies the source. Place mappings that
     * create left keys before nested joins. An empty source query never creates template rows.
     * 
     * @uxon-property join_data_sheet_mapper
     * @uxon-type \exface\Core\CommonLogic\DataSheets\DataSheetMapper
     * @uxon-template {"from_object_alias":"","to_object_alias":"","inherit_columns":false,"column_to_column_mappings":[{"from":"","to":""}]}
     * 
     * @param UxonObject $mapper
     * @return DataJoinMapping
     */
    protected function setJoinDataSheetMapper(UxonObject $mapper) : DataJoinMapping
    {
        $this->joinMapperUxon = $mapper;
        return $this;
    }

    /**
     * @param UxonObject $pairs
     * @return array<array{left:string,right:string}>
     */
    private function parsePairs(UxonObject $pairs) : array
    {
        $result = [];
        foreach ($pairs as $pair) {
            if (! ($pair instanceof UxonObject) || ! is_string($pair->getProperty('left')) || ! is_string($pair->getProperty('right'))
                || trim($pair->getProperty('left')) === '' || trim($pair->getProperty('right')) === '') {
                throw new DataMappingConfigurationError($this, 'JOIN pairs require non-empty left and right expressions.');
            }
            $result[] = ['left' => $pair->getProperty('left'), 'right' => $pair->getProperty('right')];
        }
        return $result;
    }

    /**
     * Exposes configured left keys for ReadData preparation and deterministic sorting.
     * 
     * @return string[]
     */
    public function getLeftKeyExpressions() : array
    {
        if ($this->joinOnColumns === [] && $this->inputSheetKey === null) {
            throw new DataMappingConfigurationError($this, 'Configure at least one JOIN key.');
        }
        return $this->joinOnColumns === []
            ? [$this->getJoinInputDataOnAttributeAlias()]
            : array_column($this->joinOnColumns, 'left');
    }

    /**
     * Returns the name of the task parameter, if `join_data_sheet` is a `[#~task:...#]` placeholder
     * 
     * E.g. `prefill` for `"join_data_sheet": "[#~task:prefill#]"`. Returns NULL if the join sheet is
     * something else - or if the placeholder was already rendered into data.
     * 
     * @return string|null
     */
    public function getJoinDataSheetTaskParam() : ?string
    {
        return $this->joinSheetTaskParam;
    }

    /**
     * Returns the left key expressions of `join_on_columns` or the legacy input key - or an empty array if there are none
     * 
     * Unlike `getLeftKeyExpressions()` this does not throw for joins without keys.
     * 
     * @return string[]
     */
    public function findLeftKeyExpressions() : array
    {
        if ($this->joinOnColumns === [] && $this->inputSheetKey === null) {
            return [];
        }
        return $this->getLeftKeyExpressions();
    }

    /**
     * Returns only requirements belonging to the current left sheet, not a mapper's source object.
     * 
     * @param DataSheetInterface $leftSheet
     * @return ExpressionInterface[]
     */
    public function getLeftRequiredExpressions(DataSheetInterface $leftSheet) : array
    {
        $expressions = $this->getLeftKeyExpressions();
        foreach ($this->joinOnFilters as $pair) {
            if ($this->findFilterValues($leftSheet->getFilters(), $pair['left']) === null) {
                $expressions[] = $pair['left'];
            }
        }
        return array_map(function (string $expression) use ($leftSheet) {
            return ExpressionFactory::createForObject($leftSheet->getMetaObject(), $expression);
        }, array_unique($expressions));
    }

    /**
     * Builds a fresh source for each invocation, constrains it and applies the optional mapper.
     * 
     * @param DataSheetInterface $leftSheet
     * @param LogBookInterface|null $logbook
     * @return DataSheetInterface
     */
    private function readJoinDataSheet(DataSheetInterface $leftSheet, ?LogBookInterface $logbook) : DataSheetInterface
    {
        $mapperUxon = $this->joinMapperUxon?->copy();
        $mapper = $mapperUxon === null ? null : DataSheetMapperFactory::createFromUxon($this->getWorkbench(), $mapperUxon);
        if ($this->joinSheet === null && $mapper === null) {
            throw new DataMappingConfigurationError($this, 'Configure join_data_sheet or join_data_sheet_mapper.');
        }
        $source = $this->joinSheet === null
            ? DataSheetFactory::createFromObject($mapper->getFromMetaObject())
            : $this->joinSheet->copy();
        if ($mapper !== null && (! $source->getMetaObject()->isExactly($mapper->getFromMetaObject())
            || ! $leftSheet->getMetaObject()->isExactly($mapper->getToMetaObject()))) {
            throw new DataMappingConfigurationError($this, 'JOIN mapper objects do not match the join source and destination.');
        }
        $userInput = $source->hasUserInput();
        if ($userInput) {
            $logbook?->addLine('JOIN source contains unsaved user input: it is not read again and its values win on a match (except for keys).');
        }
        // A same-object mapper only needs to list the columns to take over - the keys are added here
        if ($mapper !== null && $source->getMetaObject()->isExactly($leftSheet->getMetaObject())) {
            $keyedMapperUxon = $this->addKeyMappings($mapperUxon, $source);
            if ($keyedMapperUxon !== $mapperUxon) {
                $mapper = DataSheetMapperFactory::createFromUxon($this->getWorkbench(), $keyedMapperUxon);
            }
        }
        // Transferred restrictions must narrow the source, including sources with OR filters.
        if ($this->joinOnFilters !== [] && strtoupper($source->getFilters()->getOperator()) !== EXF_LOGICAL_AND) {
            $filters = ConditionGroupFactory::createAND($source->getMetaObject());
            if (! $source->getFilters()->isEmpty()) {
                $filters->addNestedGroup($source->getFilters());
            }
            $source->setFilters($filters);
        }
        $emptySource = false;
        foreach ($this->joinOnFilters as $pair) {
            $values = $this->findFilterValues($leftSheet->getFilters(), $pair['left']);
            if ($values === null) {
                $column = $leftSheet->getColumns()->getByExpression($pair['left']);
                if (! $column) {
                    throw new DataMappingConfigurationError($this, 'Cannot resolve JOIN filter "' . $pair['left'] . '": no equality/IN restriction or fallback column.');
                }
                $values = array_values(array_unique(array_filter($column->getValues(), static function ($value) {
                    return $value !== null && $value !== '';
                })));
            }
            if ($values === []) {
                $emptySource = true;
                continue;
            }
            $logbook?->addLine('Restricting JOIN source `' . $pair['right'] . '` from `' . $pair['left'] . '` (' . count($values) . ' values).');
            if (count($values) === 1) {
                $source->getFilters()->addConditionFromString($pair['right'], $values[0], ComparatorDataType::EQUALS);
            } else {
                $source->getFilters()->addConditionFromValueArray($pair['right'], $values, false);
            }
        }
        // Mapper preparation loads missing columns; it does not filter rows already supplied.
        // User input is never read, so its rows must be filtered in memory too.
        if (! $emptySource && ($mapper !== null || $userInput) && $this->joinOnFilters !== [] && ! $source->isEmpty()) {
            $source = $source->extract(
                $source->getFilters(),
                ! $userInput && $this->joinMapperUxon?->getProperty('read_missing_from_data') !== false
            );
            $emptySource = $source->isEmpty();
            $logbook?->addLine('Applied JOIN source restrictions to supplied rows; ' . $source->countRows() . ' rows remain.');
        }
        if ($emptySource) {
            $logbook?->addLine('Skipping JOIN source read: restrictions resolve to no source rows or values.');
            $result = $mapper === null ? $source->removeRows() : DataSheetFactory::createFromObject($mapper->getToMetaObject());
        } elseif ($mapper !== null) {
            $result = $mapper->map($source, true, $logbook);
            // Mapper preparation mutates the source; filter-only mappings must not invent source records.
            if ($source->isEmpty()) {
                $result->removeRows();
            }
        } else {
            if (! $userInput && (! $source->isFresh() || $this->joinOnFilters !== [])) {
                $source->dataRead();
            }
            $result = $source;
        }
        if ($emptySource || $result->isEmpty()) {
            foreach ($this->joinOnColumns as $pair) {
                if (! $result->getColumns()->getByExpression($pair['right'])) {
                    $result->getColumns()->addFromExpression($pair['right']);
                }
            }
        }
        return $result;
    }

    /**
     * Picks the merge rules depending on the (mapped) join sheet.
     * 
     * User input is newer than the data in the data source, so it wins on a match. Any other data only
     * enriches the left sheet.
     * 
     * @param DataSheetInterface $joinSheet
     * @return DataSheetJoinRules
     */
    private function createJoinRules(DataSheetInterface $joinSheet) : DataSheetJoinRules
    {
        $rules = $joinSheet->hasUserInput()
            ? DataSheetJoinRules::createForMerge()
            : DataSheetJoinRules::createForEnrichment();
        return $rules->setJoinType($this->getJoinType());
    }

    /**
     * Returns a copy of the mapper UXON with a column mapping for every right key, that is not mapped yet.
     * 
     * `join_on_columns` defines identity, the mapper defines the payload. This way, a mapper only needs to
     * list the columns, that may be taken over from the join sheet. This is only used for mappers with the
     * same from- and to-object, so the key expressions are valid on both sides. Keys produced by any
     * column or filter mapping and keys missing in the rows of the join sheet are not added. Returns the
     * given UXON if nothing needs to be added.
     * 
     * @param UxonObject $mapperUxon
     * @param DataSheetInterface $source
     * @throws DataMappingConfigurationError if user input rows do not contain a key, that is not mapped
     * @return UxonObject
     */
    private function addKeyMappings(UxonObject $mapperUxon, DataSheetInterface $source) : UxonObject
    {
        if ($source->isEmpty()) {
            return $mapperUxon;
        }
        $mapped = [];
        foreach (['column_to_column_mappings', 'filter_to_column_mappings'] as $property) {
            foreach ($mapperUxon->getProperty($property) ?? [] as $mapping) {
                if ($mapping instanceof UxonObject && null !== $to = $mapping->getProperty('to')) {
                    $mapped[] = mb_strtolower($to);
                }
            }
        }
        $missing = [];
        foreach (array_unique(array_column($this->joinOnColumns, 'right')) as $key) {
            if (in_array(mb_strtolower($key), $mapped, true)) {
                continue;
            }
            if (! $source->getColumns()->getByExpression($key)) {
                // User input rows without a key cannot be matched - tell the designer to include the key in the widget
                if ($source->hasUserInput()) {
                    throw new DataMappingConfigurationError($this, 'Missing JOIN key "' . $key . '" in the user input rows. Include the key in the widget (it may be hidden) or map it explicitly in the join_data_sheet_mapper.');
                }
                continue;
            }
            $missing[] = $key;
        }
        if ($missing === []) {
            return $mapperUxon;
        }
        $result = $mapperUxon->copy();
        $mappings = $result->getProperty('column_to_column_mappings') ?? new UxonObject();
        foreach ($missing as $key) {
            $mappings->append(new UxonObject(['from' => $key, 'to' => $key]));
        }
        $result->setProperty('column_to_column_mappings', $mappings);
        return $result;
    }

    /**
     * Resolves conjunctive equality/IN restrictions without flattening relevant OR branches.
     * 
     * @param ConditionGroupInterface $group
     * @param string $expression
     * @return array|null Null means no usable restriction was found.
     */
    private function findFilterValues(ConditionGroupInterface $group, string $expression) : ?array
    {
        $values = null;
        foreach ($group->getConditions() as $condition) {
            if (strcasecmp($condition->getExpression()->toString(), $expression) !== 0 || $condition->isEmpty()) {
                continue;
            }
            if (! in_array($condition->getComparator(), [ComparatorDataType::EQUALS, ComparatorDataType::IN], true)) {
                throw new DataMappingConfigurationError($this, 'JOIN filter "' . $expression . '" requires an equality or IN restriction.');
            }
            $part = $condition->getValue();
            if ($condition->getComparator() === ComparatorDataType::IN) {
                $delimiter = $condition->getExpression()->isMetaAttribute()
                    ? $condition->getExpression()->getAttribute()->getValueListDelimiter()
                    : EXF_LIST_SEPARATOR;
                $part = is_array($part) ? $part : explode($delimiter, $part);
            } else {
                $part = [$part];
            }
            $values = $values === null ? $part : array_values(array_intersect($values, $part));
        }
        foreach ($group->getNestedGroups() as $nested) {
            $part = $this->findFilterValues($nested, $expression);
            if ($part !== null) {
                $values = $values === null ? $part : array_values(array_intersect($values, $part));
            }
        }
        if ($values !== null && strtoupper($group->getOperator()) !== EXF_LOGICAL_AND) {
            throw new DataMappingConfigurationError($this, 'Cannot safely transfer JOIN filter "' . $expression . '" from a non-AND condition group.');
        }
        return $values === null ? null : array_values(array_unique($values));
    }
}