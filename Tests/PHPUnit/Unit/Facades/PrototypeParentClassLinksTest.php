<?php
namespace exface\Core\Tests\PHPUnit\Unit\Facades;

use exface\Core\CommonLogic\Workbench;
use exface\Core\Facades\DocsFacade\MarkdownPrinters\UxonPrototypeMarkdownPrinter;
use exface\Core\Formulas\Sum;
use exface\Core\QueryBuilders\MySqlBuilder;
use exface\Core\Uxon\UxonSchema;
use PHPUnit\Framework\TestCase;

/**
 * Covers ancestor documentation links without reading persisted annotations.
 */
class PrototypeParentClassLinksTest extends TestCase
{
    /**
     * Lists all eligible ancestors below the file path, nearest parent first.
     */
    public function testLinksQueryBuilderAncestors(): void
    {
        $markdown = $this->createPrinter(MySqlBuilder::class)->getMarkdown();

        $expected = '- File path: `fixture.php`' . "\n"
            . '- Based on: [AbstractSqlBuilder](api/docs/exface/Core/Docs/UXON/UXON_prototypes.md?selector=%5Cexface%5CCore%5CQueryBuilders%5CAbstractSqlBuilder), '
            . '[AbstractQueryBuilder](api/docs/exface/Core/Docs/UXON/UXON_prototypes.md?selector=%5Cexface%5CCore%5CCommonLogic%5CQueryBuilder%5CAbstractQueryBuilder)';
        self::assertStringContainsString($expected, $markdown);
        self::assertStringNotContainsString('[MySqlBuilder]', $markdown);
    }

    /**
     * Omits the list item when ancestors do not implement UxonPrototypeInterface.
     */
    public function testOmitsAncestorsWithoutUxonSchema(): void
    {
        $markdown = $this->createPrinter(Sum::class)->getMarkdown();

        self::assertStringNotContainsString('- Based on:', $markdown);
        self::assertStringNotContainsString('[Formula]', $markdown);
    }

    /**
     * Uses real rendering with fixture metadata instead of database-backed annotations.
     */
    private function createPrinter(string $prototypeClass): UxonPrototypeMarkdownPrinter
    {
        return new class(new Workbench(), $prototypeClass) extends UxonPrototypeMarkdownPrinter {
            /**
             * Keeps the real constructor's heading initialization and substitutes annotation metadata.
             */
            public function __construct(Workbench $workbench, private string $fixtureClass)
            {
                parent::__construct($workbench, $fixtureClass);
            }

            /**
             * {@inheritDoc}
             * @see UxonPrototypeMarkdownPrinter::init()
             */
            public function init(?UxonSchema $schema = null): self
            {
                return $this;
            }

            /**
             * {@inheritDoc}
             * @see UxonPrototypeMarkdownPrinter::getPrototypeClass()
             */
            public function getPrototypeClass(): string
            {
                return $this->fixtureClass;
            }

            /**
             * {@inheritDoc}
             * @see UxonPrototypeMarkdownPrinter::getFilepathRelative()
             */
            public function getFilepathRelative(): string
            {
                return 'fixture.php';
            }

            /**
             * {@inheritDoc}
             * @see UxonPrototypeMarkdownPrinter::getComponentType()
             */
            public function getComponentType(): string
            {
                return 'Fixture';
            }
        };
    }
}
