<?php
namespace exface\Core\Interfaces;

/**
 * Identifies prototypes whose configuration or data addresses have a UXON schema.
 *
 * Unlike iCanBeConvertedToUxon, this does not require importing or exporting UXON.
 */
interface UxonPrototypeInterface
{
    /**
     * Returns the UXON schema class, or NULL to use the generic UxonSchema.
     *
     * @return class-string<UxonSchemaInterface>|null
     */
    public static function getUxonSchemaClass() : ?string;
}
