<?php

namespace exface\Core\CommonLogic\DataSheets;

use exface\Core\Interfaces\Model\AggregatorInterface;
use exface\Core\Interfaces\Model\MetaRelationPathInterface;
use exface\Core\Exceptions\InvalidArgumentException;

/**
 * Defines a set of rules for joining two data-sheets.
 * 
 * Configures key comparison, row retention, cell precedence and structural requirements.
 * Join keys can identify existing columns by name or expression; column names take precedence.
 * Use createForEnrichment() for same-object template joins that preserve original values.
 * Both DataSheet join entry points honor these rules and modify the left sheet in place.
 */
class DataSheetJoinRules
{
    const JOIN_LEFT = 'left';
    const JOIN_RIGHT = 'right';
    const JOIN_INNER = 'inner';

    private array $keyPairs = [];
    private string $joinType = self::JOIN_LEFT;
    private bool $overwriteLeftValues = true;
    private bool $overwriteKeyColumns = true;
    private bool $normalizeKeys = false;
    private bool $caseSensitive = false;
    private bool $matchNullKeys = true;
    private bool $requireSameObject = false;
    private bool $requireKeyPair = false;
    private bool $fillMissingCells = false;
    private ?string $leftKeyColumnName;
    private ?string $rightKeyColumnName;
    private ?MetaRelationPathInterface $relationPathFromLeftSheet;
    private array $aggregatorsPerColumn = [];

    /**
     * @param string|null                    $leftKeyColumnName
     * The name of the column on the LEFT side, which contains the keys that will be joined ON.
     * @param string|null                    $rightKeyColumnName
     * The name of the column on the RIGHT side, which contains the keys that will be joined FROM.
     * @param MetaRelationPathInterface|null $relationPathFromLeftSheet
     * @param null|array{
     *          columnName:string,
     *          aggregators:AggregatorInterface[]
    }                                        $aggregatorsPerColumn
     * An optional list of aggregators per column that will only be applied, if the join requires an aggregateLike.
     * This occurs, when the LEFT key column is aggregated, while the RIGHT is not. Then, the joined sheet will contain
     * one column per aggregator in this array. If you didn't specify any aggregators, the key column will be aggregated
     * with `LIST_DISTINCT`.
     */
    function __construct(
        ?string                   $leftKeyColumnName = null,
        ?string                   $rightKeyColumnName = null,
        MetaRelationPathInterface $relationPathFromLeftSheet = null,
        ?array                    $aggregatorsPerColumn = null
    )
    {
        $this->leftKeyColumnName = $leftKeyColumnName;
        $this->rightKeyColumnName = $rightKeyColumnName;
        $this->relationPathFromLeftSheet = $relationPathFromLeftSheet;
        
        if(!empty($aggregatorsPerColumn)){
            foreach ($aggregatorsPerColumn as $column => $aggregators) {
                if(!is_array($aggregators)) {
                    $aggregators = [$aggregators];
                }

                $this->addAggregatorsForColumn($column, $aggregators);
            }
        }
    }

    /**
     * The name of the column on the LEFT side, which contains the keys that will be joined ON.
     * 
     * @param string|null $leftKeyColumnName
     * @return DataSheetJoinRules
     */
    public function setLeftKeyColumnName(?string $leftKeyColumnName) : DataSheetJoinRules
    {
        if ($this->keyPairs !== []) {
            throw new InvalidArgumentException('Use either constructor/setter keys or addKeyPair(), not both.');
        }
        $this->leftKeyColumnName = $leftKeyColumnName;
        return $this;
    }

    /**
     * The name of the column on the LEFT side, which contains the keys that will be joined ON.
     * 
     * @return string|null
     */
    public function getLeftKeyColumnName() : ?string
    {
        return $this->leftKeyColumnName;
    }

    /**
     * The name of the column on the RIGHT side, which contains the keys that will be joined FROM.
     * 
     * @param string|null $rightKeyColumnName
     * @return DataSheetJoinRules
     */
    public function setRightKeyColumnName(?string $rightKeyColumnName) : DataSheetJoinRules
    {
        if ($this->keyPairs !== []) {
            throw new InvalidArgumentException('Use either constructor/setter keys or addKeyPair(), not both.');
        }
        $this->rightKeyColumnName = $rightKeyColumnName;
        return $this;
    }

    /**
     * The name of the column on the RIGHT side, which contains the keys that will be joined FROM.
     * 
     * @return string|null
     */
    public function getRightKeyColumnName(): ?string
    {
        return $this->rightKeyColumnName;
    }

    /**
     * Sets the relation path from the left sheet's object to the right sheet's object.
     * 
     * @param MetaRelationPathInterface|null $relationPathFromLeftSheet
     * @return DataSheetJoinRules
     */
    public function setRelationPathFromLeftSheet(?MetaRelationPathInterface $relationPathFromLeftSheet) : DataSheetJoinRules
    {
        $this->relationPathFromLeftSheet = $relationPathFromLeftSheet;
        return $this;
    }

    /**
     * Returns the relation path from the left sheet's object to the right sheet's object, if any.
     * 
     * @return MetaRelationPathInterface|null
     */
    public function getRelationPathFromLeftSheet() : ?MetaRelationPathInterface
    {
        return $this->relationPathFromLeftSheet;
    }

    /**
     * Adds aggregators used when the join needs an aggregate-like right sheet.
     * 
     * @param string                $columnName
     * @param AggregatorInterface[] $aggregators
     * @return $this
     */
    public function addAggregatorsForColumn(
        string $columnName,
        array $aggregators
    ) : DataSheetJoinRules
    {
        foreach ($aggregators as $aggregator) {
            $this->aggregatorsPerColumn[$columnName][$aggregator->exportString()] = $aggregator;
        }
        
        return $this;
    }

    /**
     * Returns the aggregators registered per column name.
     * 
     * @return array
     */
    public function getAggregatorsPerColumn() : array
    {
        return $this->aggregatorsPerColumn;
    }

    /**
     * Adds one pair to the composite join key.
     *
     * @param string $leftColumnName
     * @param string $rightColumnName
     * @return DataSheetJoinRules
     */
    public function addKeyPair(string $leftColumnName, string $rightColumnName) : DataSheetJoinRules
    {
        if ($this->leftKeyColumnName !== null || $this->rightKeyColumnName !== null) {
            throw new InvalidArgumentException('Use either constructor/setter keys or addKeyPair(), not both.');
        }
        if (trim($leftColumnName) === '' || trim($rightColumnName) === '') {
            throw new InvalidArgumentException('Join key column names must not be empty.');
        }
        $this->keyPairs[] = ['left' => $leftColumnName, 'right' => $rightColumnName];
        return $this;
    }

    /**
     * Returns composite keys or the single constructor/setter pair; the two cannot be mixed.
     *
     * @return array<array{left:string,right:string}>
     */
    public function getKeyPairs() : array
    {
        if ($this->keyPairs !== []) {
            return $this->keyPairs;
        }
        if ($this->leftKeyColumnName !== null && $this->rightKeyColumnName !== null) {
            return [['left' => $this->leftKeyColumnName, 'right' => $this->rightKeyColumnName]];
        }
        return [];
    }

    /**
     * Selects left, right or inner row retention.
     *
     * @param string $type
     * @return DataSheetJoinRules
     */
    public function setJoinType(string $type) : DataSheetJoinRules
    {
        $type = strtolower($type);
        if (! in_array($type, [self::JOIN_LEFT, self::JOIN_RIGHT, self::JOIN_INNER], true)) {
            throw new InvalidArgumentException('Unsupported join type "' . $type . '".');
        }
        $this->joinType = $type;
        return $this;
    }

    /**
     * Returns which side's rows the join retains.
     *
     * @return string
     */
    public function getJoinType() : string
    {
        return $this->joinType;
    }

    /**
     * Creates rules for same-object enrichment: original values win and normalized null keys never match.
     *
     * @param string|null $leftColumnName
     * @param string|null $rightColumnName
     * @return DataSheetJoinRules
     */
    public static function createForEnrichment(?string $leftColumnName = null, ?string $rightColumnName = null) : DataSheetJoinRules
    {
        $rules = new self($leftColumnName, $rightColumnName);
        return $rules->setRequireSameObject(true)
            ->setRequireKeyPair(true)
            ->setFillMissingCells(true)
            ->setOverwriteLeftValues(false)
            ->setNormalizeKeys(true)
            ->setCaseSensitive(true)
            ->setMatchNullKeys(false);
    }

    /**
     * Controls whether matched right cells overwrite left cells, including null values.
     *
     * @param bool $value
     * @return DataSheetJoinRules
     */
    public function setOverwriteLeftValues(bool $value) : DataSheetJoinRules
    {
        $this->overwriteLeftValues = $value;
        return $this;
    }

    /**
     * Rules to merge user input into data read from the data source.
     * 
     * Same as enrichment, but matched right values overwrite left values - including `null`, because a user may
     * have cleared a cell on purpose. Key columns are never overwritten: keys are equal on a match anyway, but
     * may differ in format (e.g. `"1053"` vs. `1053`) - the left (server) value is kept.
     * 
     * @return DataSheetJoinRules
     */
    public static function createForMerge() : DataSheetJoinRules
    {
        return static::createForEnrichment()
            ->setOverwriteLeftValues(true)
            ->setOverwriteKeyColumns(false);
    }

    /**
     * Controls whether matched rows take key values from the right sheet (default) or keep their own.
     * 
     * Unmatched right rows of a right join always get their keys.
     *
     * @param bool $value
     * @return DataSheetJoinRules
     */
    public function setOverwriteKeyColumns(bool $value) : DataSheetJoinRules
    {
        $this->overwriteKeyColumns = $value;
        return $this;
    }

    /**
     * Returns whether matched rows take key values from the right sheet.
     * 
     * @return bool
     */
    public function getOverwriteKeyColumns() : bool
    {
        return $this->overwriteKeyColumns;
    }

    /**
     * Returns whether matched right cells overwrite left cells, including null values.
     *
     * @return bool
     */
    public function getOverwriteLeftValues() : bool
    {
        return $this->overwriteLeftValues;
    }

    /**
     * Controls parsing both key tuples with the left columns' data types before comparing them.
     *
     * @param bool $value
     * @return DataSheetJoinRules
     */
    public function setNormalizeKeys(bool $value) : DataSheetJoinRules
    {
        $this->normalizeKeys = $value;
        return $this;
    }

    /**
     * Returns whether both key tuples are parsed with the left columns' data types.
     *
     * @return bool
     */
    public function getNormalizeKeys() : bool
    {
        return $this->normalizeKeys;
    }

    /**
     * Controls case-sensitive string-key comparison.
     *
     * @param bool $value
     * @return DataSheetJoinRules
     */
    public function setCaseSensitive(bool $value) : DataSheetJoinRules
    {
        $this->caseSensitive = $value;
        return $this;
    }

    /**
     * Returns whether string keys are compared case-sensitively.
     *
     * @return bool
     */
    public function getCaseSensitive() : bool
    {
        return $this->caseSensitive;
    }

    /**
     * Controls whether null keys participate as empty strings.
     *
     * @param bool $value
     * @return DataSheetJoinRules
     */
    public function setMatchNullKeys(bool $value) : DataSheetJoinRules
    {
        $this->matchNullKeys = $value;
        return $this;
    }

    /**
     * Returns whether null keys participate as empty strings instead of remaining unmatched.
     *
     * @return bool
     */
    public function getMatchNullKeys() : bool
    {
        return $this->matchNullKeys;
    }

    /**
     * Controls whether both sheets must be based on the same meta object.
     *
     * @param bool $value
     * @return DataSheetJoinRules
     */
    public function setRequireSameObject(bool $value) : DataSheetJoinRules
    {
        $this->requireSameObject = $value;
        return $this;
    }

    /**
     * Whether both sheets must be based on the same meta object.
     *
     * @return bool
     */
    public function getRequireSameObject() : bool
    {
        return $this->requireSameObject;
    }

    /**
     * Controls whether at least one complete key pair is required (instead of joining by row index).
     *
     * @param bool $value
     * @return DataSheetJoinRules
     */
    public function setRequireKeyPair(bool $value) : DataSheetJoinRules
    {
        $this->requireKeyPair = $value;
        return $this;
    }

    /**
     * Whether at least one complete key pair is required.
     *
     * @return bool
     */
    public function getRequireKeyPair() : bool
    {
        return $this->requireKeyPair;
    }

    /**
     * Controls whether cells missing on either side are filled with null, so every result row has all columns.
     *
     * @param bool $value
     * @return DataSheetJoinRules
     */
    public function setFillMissingCells(bool $value) : DataSheetJoinRules
    {
        $this->fillMissingCells = $value;
        return $this;
    }

    /**
     * Whether cells missing on either side are filled with null.
     *
     * @return bool
     */
    public function getFillMissingCells() : bool
    {
        return $this->fillMissingCells;
    }
}