<?php
namespace exface\Core\Interfaces\DataTypes;

use exface\Core\CommonLogic\UxonObject;

interface EnumDataTypeInterface extends DataTypeInterface
{

    /**
     * Returns an array with the enum values and numeric keys
     * 
     * @return array
     */
    public function getValues();
    
    /**
     * 
     * @param UxonObject|array $uxon_or_array
     * @return EnumDataTypeInterface
     */
    public function setValues($uxon_or_array);

    /**
     * 
     * @return string[]
     */
    public function getValueHints() : array;
    
    /**
     * Returns an array with enum values for keys and their respective labels for array values.
     * 
     * @return array [ $value => $label ]
     */
    public function getLabels();
    
    /**
     * Returns the text label for the current internal value or the given value.
     * 
     * Returns NULL if the value does not fit the enumeration. If you need to check if
     * the value is valid, use the explicit `isValidValue()`, `cast()` or `parse()` instead!
     * 
     * @param mixed $value
     * 
     * @return string|NULL
     */
    public function getLabelOfValue($value = null) : ?string;

    /**
     * Returns the value of a display label, ignoring case and surrounding whitespace.
     *
     * Duplicate labels resolve to the first match. Numeric enums return numbers.
     * Returns NULL when no label matches; use parse() to validate user input.
     *
     * @param string $label
     * @return string|int|float|null
     */
    public function getValueOfLabel(string $label) : string|int|float|null;

    /**
     * 
     * @param mixed $value
     * @return string|null
     */
    public function getHintOfValue($value) : ?string;
    
    /**
     * Returns an array [ value => label ].
     * 
     * @return array
     */
    public function toArray() : array;
}
?>