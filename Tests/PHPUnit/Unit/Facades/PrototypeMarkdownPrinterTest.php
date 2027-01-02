<?php
namespace exface\Core\Tests\PHPUnit\Unit\Facades;

use exface\Core\CommonLogic\Workbench;
use exface\Core\Facades\DocsFacade\MarkdownPrinters\QueryBuilderMarkdownPrinter;
use exface\Core\Interfaces\DataSheets\DataSheetInterface;
use exface\Core\Interfaces\Facades\MarkdownPrinterInterface;
use exface\Core\QueryBuilders\MySqlBuilder;
use exface\Core\Uxon\QueryBuilderSchema;
use exface\Core\Uxon\UxonSchema;
use PHPUnit\Framework\TestCase;

/**
 * Covers schema resolution and query-builder property formatting without a metamodel database.
 */
class PrototypeMarkdownPrinterTest extends TestCase
{
    /**
     * Query builders expose their specialized schema without supporting UXON import or export.
     */
    public function testResolvesQueryBuilderSchema(): void
    {
        $schema = (new UxonSchema(new Workbench()))->getSchemaForClass(MySqlBuilder::class);

        self::assertInstanceOf(QueryBuilderSchema::class, $schema);
    }

    /**
     * The common entry point preserves the prototype and heading when a schema selects its own printer.
     */
    public function testDelegatesPrinterSelectionToSchema(): void
    {
        $printer = $this->createStub(MarkdownPrinterInterface::class);
        $prototypeSchema = $this->createMock(UxonSchema::class);
        $prototypeSchema->expects(self::once())
            ->method('getPrototypeDocsPrinter')
            ->with(MySqlBuilder::class, 2)
            ->willReturn($printer);
        $schema = new class(new Workbench(), $prototypeSchema) extends UxonSchema {
            /**
             * Supplies a specialized schema without loading annotation data.
             */
            public function __construct(Workbench $workbench, private UxonSchema $prototypeSchema)
            {
                parent::__construct($workbench);
            }

            /**
             * {@inheritDoc}
             * @see UxonSchema::getSchemaForClass()
             */
            public function getSchemaForClass(string $prototypeClass): UxonSchema
            {
                return $this->prototypeSchema;
            }
        };

        self::assertSame($printer, $schema->getPrototypeDocsPrinter(MySqlBuilder::class, 2));
    }

    /**
     * Keeps both address targets and untargeted annotations visible in separate sections.
     */
    public function testGroupsDataAddressPropertiesByTarget(): void
    {
        $sheet = $this->createStub(DataSheetInterface::class);
        $sheet->method('getRows')->willReturn([
            [
                'PROPERTY' => 'SQL_READ_FROM',
                'TYPE' => 'string',
                'TARGET' => 'object',
                'DESCRIPTION' => 'Override the source table.',
            ],
            [
                'PROPERTY' => 'SQL_SELECT',
                'TYPE' => 'string',
                'TARGET' => 'Attribute',
                'DESCRIPTION' => 'Override the selected expression.',
            ],
            [
                'PROPERTY' => 'SHARED_OPTION',
                'TYPE' => 'boolean',
                'TARGET' => null,
                'DESCRIPTION' => 'An option without a target.',
            ],
        ]);
        $printer = new class(new Workbench(), $sheet) extends QueryBuilderMarkdownPrinter {
            /**
             * Supplies annotation rows to the formatting-only fixture.
             */
            public function __construct(Workbench $workbench, private DataSheetInterface $sheet)
            {
                parent::__construct($workbench, MySqlBuilder::class);
            }

            /**
             * Skips database-backed annotation loading for this formatting fixture.
             *
             * {@inheritDoc}
             * @see QueryBuilderMarkdownPrinter::init()
             */
            public function init(?UxonSchema $schema = null): self
            {
                return $this;
            }

            /**
             * Renders only the real property-formatting path.
             *
             * {@inheritDoc}
             * @see QueryBuilderMarkdownPrinter::getMarkdown()
             */
            public function getMarkdown(): string
            {
                return $this->buildMarkdownTableForProperties($this->sheet, 3);
            }
        };

        $markdown = $printer->getMarkdown();

        self::assertStringContainsString('## Object data address properties', $markdown);
        self::assertStringContainsString('#### Property `SQL_READ_FROM`', $markdown);
        self::assertStringContainsString('Override the source table.', $markdown);
        self::assertStringContainsString('## Attribute data address properties', $markdown);
        self::assertStringContainsString('#### Property `SQL_SELECT`', $markdown);
        self::assertStringContainsString('Override the selected expression.', $markdown);
        self::assertStringContainsString('## Shared data address properties', $markdown);
        self::assertStringContainsString('#### Property `SHARED_OPTION`', $markdown);
        self::assertStringContainsString('An option without a target.', $markdown);

        $sections = preg_split('/^## /m', $markdown);
        self::assertCount(4, $sections);
        self::assertStringNotContainsString('SQL_SELECT', $sections[1]);
        self::assertStringNotContainsString('SHARED_OPTION', $sections[1]);
        self::assertStringNotContainsString('SQL_READ_FROM', $sections[2]);
        self::assertStringNotContainsString('SHARED_OPTION', $sections[2]);
        self::assertStringNotContainsString('SQL_READ_FROM', $sections[3]);
        self::assertStringNotContainsString('SQL_SELECT', $sections[3]);
    }
}
