<?php
namespace exface\Core\Tests\PHPUnit\Support;

use exface\Core\CommonLogic\DataTypes\EnumStaticDataTypeTrait;
use exface\Core\DataTypes\NumberDataType;
use exface\Core\Interfaces\DataTypes\EnumDataTypeInterface;

/**
 * Static numeric enum without translated labels or metamodel dependencies.
 */
class NumericStaticEnumDataType extends NumberDataType implements EnumDataTypeInterface
{
    use EnumStaticDataTypeTrait;

    const NONE = 0;
    const NEW = 10;
    const PARTIAL = 2.5;

    /**
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataTypes\EnumDataTypeInterface::getLabels()
     */
    public function getLabels() : array
    {
        return [self::NONE => 'None', self::NEW => 'New', '2.5' => 'Partial'];
    }
}
