<?php
namespace exface\Core\Tests\PHPUnit\Unit\CommonLogic;

use exface\Core\CommonLogic\Model\SymfonyExpressionLanguage;
use exface\Core\CommonLogic\Workbench;
use exface\Core\Factories\FormulaFactory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\ExpressionLanguage\Node\ConstantNode;
use Symfony\Component\ExpressionLanguage\ParsedExpression;
use Symfony\Component\Filesystem\Filesystem;

class PersistentParsedExpressionCacheTest extends TestCase
{
    private const EXPRESSION = 'Sum(AMOUNT, TAX)';
    private const POOL = '_parsed_expressions_v2';

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'exface-parsed-expressions-' . bin2hex(random_bytes(8));
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    /**
     * A new workbench can read the stored parse tree and evaluate it with different row values.
     */
    public function testPersistsParsedExpressionAcrossWorkbenches(): void
    {
        $this->assertSame(12, $this->evaluate($this->createWorkbench(), ['AMOUNT' => 10, 'TAX' => 2]));
        $cache = new FilesystemAdapter(self::POOL, 0, $this->directory);
        $item = $cache->getItem($this->getExpressionKey());
        $this->assertTrue($item->isHit());
        $this->assertInstanceOf(ParsedExpression::class, $item->get());

        $this->assertSame(16, $this->evaluate($this->createWorkbench(), ['TAX' => 1, 'AMOUNT' => 15]));
    }

    /**
     * A fresh workbench uses the persisted tree rather than reparsing the formula text.
     */
    public function testUsesPersistedTreeOnCacheHit(): void
    {
        $cache = new FilesystemAdapter(self::POOL, 0, $this->directory);
        $item = $cache->getItem($this->getExpressionKey());
        $this->assertTrue($cache->save($item->set(new ParsedExpression(self::EXPRESSION, new ConstantNode(42)))));

        $this->assertSame(42, $this->evaluate($this->createWorkbench(), ['TAX' => 1, 'AMOUNT' => 15]));
    }

    /**
     * An integer in the active persistent cache is replaced by a parsed expression.
     */
    public function testReplacesInvalidPersistentEntry(): void
    {
        $cache = new FilesystemAdapter(self::POOL, 0, $this->directory);
        $key = $this->getExpressionKey();
        $this->assertTrue($cache->save($cache->getItem($key)->set(PHP_INT_MAX)));

        $this->assertSame(12, $this->evaluate($this->createWorkbench(), ['AMOUNT' => 10, 'TAX' => 2]));
        $this->assertInstanceOf(ParsedExpression::class, $cache->getItem($key)->get());
    }

    private function createWorkbench(): Workbench
    {
        return new Workbench([
            'SERVER.INSTALLATION_NAME' => 'parsed-expression-cache-unit-test',
            'DEBUG.LIVE_CLASS_AUTOLOADER' => false,
            'CACHE.ENABLED' => true,
            'CACHE.USE_APCU' => false,
            'FOLDERS.CACHE_PATH_ABSOLUTE' => $this->directory,
        ]);
    }

    private function getExpressionKey(): string
    {
        return hash('sha256', serialize([self::EXPRESSION, ['AMOUNT', 'TAX']]));
    }

    private function evaluate(Workbench $workbench, array $row): int
    {
        $formula = FormulaFactory::createFromString($workbench, self::EXPRESSION);
        return (new SymfonyExpressionLanguage($workbench))->evaluate($formula, $row);
    }
}
