<?php
namespace exface\Core\Tests\PHPUnit\Unit\CommonLogic;

use exface\Core\CommonLogic\Model\SymfonyExpressionLanguage;
use exface\Core\CommonLogic\Workbench;
use exface\Core\Factories\FormulaFactory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

class SymfonyExpressionLanguageTest extends TestCase
{
    /**
     * An invalid legacy cache entry must not prevent tool aliases from being suggested.
     */
    public function testEvaluatesToolAliasDespiteInvalidLegacyCacheEntry(): void
    {
        $workbench = new Workbench([
            'SERVER.INSTALLATION_NAME' => 'expression-language-unit-test',
            'DEBUG.LIVE_CLASS_AUTOLOADER' => false,
            'CACHE.ENABLED' => false,
        ]);
        $expression = "Concatenate(APP__ALIAS, '.', NAME)";
        $legacyCache = new ArrayAdapter();
        $item = $legacyCache->getItem(rawurlencode($expression . '//APP__ALIAS|NAME'));
        $legacyCache->save($item->set(PHP_INT_MAX));
        $workbench->getCache()->addPool('_expressions', $legacyCache);

        $formula = FormulaFactory::createFromString($workbench, $expression);
        $language = new SymfonyExpressionLanguage($workbench);

        $this->assertSame('Example.Tools.AccessTickets', $language->evaluate($formula, [
            'APP__ALIAS' => 'Example.Tools',
            'NAME' => 'AccessTickets',
        ]));
        $this->assertSame('Example.Tools.ListTickets', $language->evaluate($formula, [
            'APP__ALIAS' => 'Example.Tools',
            'NAME' => 'ListTickets',
        ]));
    }
}
