<?php

namespace exface\Core\Uxon;

use exface\Core\CommonLogic\DataSheets\DataSheet;

/**
 * Resolves nested data sheet configuration without inheriting the containing action or widget schema.
 */
class DataSheetSchema extends UxonSchema
{
    /**
     * {@inheritDoc}
     * @see UxonSchema::getDefaultPrototypeClass()
     */
    protected function getDefaultPrototypeClass() : string
    {
        return '\\' . DataSheet::class;
    }
}
