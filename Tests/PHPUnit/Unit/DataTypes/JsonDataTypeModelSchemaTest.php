<?php
namespace exface\Core\Tests\PHPUnit\Unit\DataTypes;

use exface\Core\CommonLogic\Workbench;
use exface\Core\DataTypes\JsonDataType;
use exface\Core\DataTypes\SemanticVersionDataType;
use exface\Core\Factories\DataTypeFactory;
use JsonSchema\Validator;
use PHPUnit\Framework\TestCase;

/**
 * Covers schema conversion needed by writable model configuration fields.
 */
class JsonDataTypeModelSchemaTest extends TestCase
{
    /**
     * Semantic versions in flow configuration must be exposed as strings, not rejected.
     *
     * @return void
     */
    public function testSemanticVersionSchemaAcceptsVersionStrings(): void
    {
        $type = DataTypeFactory::createFromPrototype(
            new Workbench(['DEBUG.LIVE_CLASS_AUTOLOADER' => false]),
            SemanticVersionDataType::class
        );
        $schema = (object) JsonDataType::convertDataTypeToJsonSchemaType($type);
        $value = SemanticVersionDataType::cast('1.2.3-beta');
        $validator = new Validator();
        $validator->validate($value, $schema);
        self::assertTrue($validator->isValid());
        $value = (object) ['version' => '1.2.3'];
        $validator = new Validator();
        $validator->validate($value, $schema);
        self::assertFalse($validator->isValid());
    }
}
