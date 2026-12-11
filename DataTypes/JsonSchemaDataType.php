<?php
namespace exface\Core\DataTypes;

use exface\Core\CommonLogic\Debugger;
use exface\Core\Exceptions\DataTypes\DataTypeCastingError;
use exface\Core\Exceptions\RuntimeException;
use exface\Core\Exceptions\InvalidArgumentException;
use exface\Core\Exceptions\DataTypes\JsonSchemaValidationError;
use exface\Core\Interfaces\DataTypes\DataTypeInterface;
use exface\Core\Interfaces\DataTypes\EnumDataTypeInterface;
use JsonSchema\Validator;

class JsonSchemaDataType extends JsonDataType
{
    /**
     * Builds a JSON schema for DataSheet column definitions.
     *
     * @return array
     */
    public static function buildSchemaForDataSheetColumn() : array
    {
        return [
            'type' => 'object',
            'description' => 'DataSheet column definition',
            'additionalProperties' => false,
            'required' => ['expression'],
            'properties' => [
                'expression' => [
                    'type' => 'string',
                    'description' => 'Expression (attribute alias, formula or constant)'
                ]
            ]
        ];
    }

    /**
     * Builds a JSON schema for DataSheet sorter definitions.
     *
     * @return array
     */
    public static function buildSchemaForDataSheetSorter() : array
    {
        return [
            'type' => 'object',
            'required' => ['attribute_alias', 'direction'],
            'additionalProperties' => false,
            'properties' => [
                'attribute_alias' => [
                    'type' => 'string',
                    'description' => 'Attribute alias to sort by'
                ],
                'direction' => [
                    'type' => 'string',
                    'description' => 'Sort direction',
                    'enum' => [SortingDirectionsDataType::ASC, SortingDirectionsDataType::DESC]
                ]
            ]
        ];
    }

    /**
     * Builds a JSON schema for DataSheet aggregation definitions.
     *
     * @return array
     */
    public static function buildSchemaForDataSheetAggregators() : array
    {
        return [
            'type' => 'array',
            'description' => 'Array of aggregation definitions',
            'items' => [
                'type' => 'string',
                'description' => 'Aggregation expression string'
            ]
        ];
    }

    public static function buildSchemaForConditionGroup(int $depth = 1, bool $requireAllProperties = true) : array
    {
        $schema = [
            'type' => 'object',
            'description' => 'Condition group to filter the data',
            'required' => ['operator', 'conditions'],
            'additionalProperties' => false,
            'properties' => [
                'operator' => [
                    'type' => 'string',
                    'description' => 'Logical operator to combine conditions',
                    'enum' => [EXF_LOGICAL_AND, EXF_LOGICAL_OR, EXF_LOGICAL_XOR]
                ],
                'conditions' => [
                    'type' => 'array',
                    'description' => 'Array of conditions in this group',
                    'items' => self::buildSchemaForCondition()
                ]
            ]
        ];
        if ($depth > 0){
            $schema['properties']['nested_groups'] = [
                'type' => 'array',
                'description' => 'Nested condition groups for complex logic',
                'items' => self::buildSchemaForConditionGroup($depth-1)
            ];
        }

        if ($requireAllProperties) {
            $schema['required'] = array_keys($schema['properties']);
        }
        
        return $schema;
    }
    
    /**
     * Builds a condition schema with comparator symbols and their ComparatorDataType names.
     *
     * @return array
     */
    public static function buildSchemaForCondition() : array
    {
        $comparators = ComparatorDataType::getValuesStatic();
        $comparatorDescriptions = [];
        foreach ($comparators as $comparator) {
            $comparatorDescriptions[] = $comparator . ' (' . ComparatorDataType::findConstant($comparator) . ')';
        }

        return [
            'type' => 'object',
            'required' => ['expression', 'comparator', 'value'],
            'additionalProperties' => false,
            'properties' => [
                'expression' => [
                    'type' => 'string',
                    'description' => 'Attribute alias or expression (left side)'
                ],
                'comparator' => [
                    'type' => 'string',
                    'description' => 'Comparison operator: ' . implode(', ', $comparatorDescriptions) . '.',
                    'enum' => $comparators
                ],
                'value' => [
                    'type' => 'string',
                    'description' => 'Value to compare against (right side)'
                ]
            ]
        ];
    }
}