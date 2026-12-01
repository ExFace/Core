<?php

namespace exface\Core\Tests\PHPUnit\Unit\Uxon;

use exface\Core\CommonLogic\DataSheets\DataSheet;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\CommonLogic\Workbench;
use exface\Core\Uxon\ActionSchema;
use exface\Core\Uxon\DataSheetSchema;
use PHPUnit\Framework\TestCase;

/**
 * Covers schema selection for a data sheet nested in an action.
 */
class DataSheetSchemaTest extends TestCase
{
    /**
     * A nested prefill sheet must not be resolved as an action prototype.
     */
    public function testActionSchemaDelegatesToDataSheetSchema() : void
    {
        $actionSchema = new ActionSchema(new Workbench());
        $schema = $actionSchema->getSchemaForClass('\\' . DataSheet::class);

        self::assertInstanceOf(DataSheetSchema::class, $schema);
        self::assertSame($actionSchema, $schema->getParentSchema());
        self::assertSame('\\' . DataSheet::class, $schema->getPrototypeClass(new UxonObject(), []));
    }
}
