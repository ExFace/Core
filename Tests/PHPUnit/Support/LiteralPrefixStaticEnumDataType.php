<?php
namespace exface\Core\Tests\PHPUnit\Support;

/**
 * Static enum whose label contains a literal value-like prefix.
 */
class LiteralPrefixStaticEnumDataType extends NumericStaticEnumDataType
{
    /**
     * {@inheritDoc}
     * @see NumericStaticEnumDataType::getLabels()
     */
    public function getLabels() : array
    {
        return [self::NEW => '10 New'];
    }
}
