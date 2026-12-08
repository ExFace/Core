<?php
namespace exface\Core\Tests\PHPUnit\Support;

use exface\Core\CommonLogic\DataTypes\EnumStaticDataTypeTrait;
use exface\Core\DataTypes\StringDataType;
use exface\Core\Interfaces\DataTypes\EnumDataTypeInterface;

/**
 * Static string enum without translated labels or metamodel dependencies.
 */
class StringStaticEnumDataType extends StringDataType implements EnumDataTypeInterface
{
    use EnumStaticDataTypeTrait;

    const FIRST = 'FIRST';
    const SECOND = 'SECOND';
    const OPEN = 'OPEN';

    /**
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataTypes\EnumDataTypeInterface::getLabels()
     */
    public function getLabels() : array
    {
        return [self::FIRST => 'New', self::SECOND => 'NEW', self::OPEN => "\u{00D6}ffnen"];
    }
}
