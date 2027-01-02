<?php
namespace exface\Core\Tests\PHPUnit\Unit\Templates;

use exface\Core\CommonLogic\Workbench;
use exface\Core\Exceptions\TemplateRenderer\TemplateRendererRuntimeError;
use exface\Core\Interfaces\TemplateRenderers\PlaceholderResolverInterface;
use exface\Core\Templates\BracketHashStringTemplateRenderer;
use PHPUnit\Framework\TestCase;

/**
 * Covers missing placeholder detection when resolvers also return unrelated values.
 */
class BracketHashStringTemplateRendererTest extends TestCase
{
    /**
     * An unrelated value cannot hide a missing requested placeholder in strict rendering.
     */
    public function testRejectsMissingPlaceholderDespiteExtraValues() : void
    {
        $renderer = $this->createRenderer();
        $renderer->addPlaceholder($this->createResolver(['known' => 'Known', 'extra' => 'Extra']));

        $this->expectException(TemplateRendererRuntimeError::class);
        $this->expectExceptionMessage('[#missing#]');
        $renderer->render('[#known#] [#missing#]');
    }

    /**
     * Permissive rendering preserves missing placeholders even with extra resolver values.
     */
    public function testPreservesMissingPlaceholderDespiteExtraValues() : void
    {
        $renderer = $this->createRenderer();
        $renderer->addPlaceholder($this->createResolver(['known' => 'Known', 'extra' => 'Extra']));
        $renderer->setIgnoreUnknownPlaceholders(true);

        self::assertSame('Known [#missing#]', $renderer->render('[#known#] [#missing#]'));
    }

    /**
     * The default resolver receives missing keys despite equal counts of requests and values.
     */
    public function testDefaultResolverReceivesMissingPlaceholder() : void
    {
        $renderer = $this->createRenderer();
        $renderer->addPlaceholder($this->createResolver(['known' => 'Known', 'extra' => 'Extra']));
        $default = $this->createMock(PlaceholderResolverInterface::class);
        $default->expects(self::once())->method('resolve')->with([1 => 'missing'])
            ->willReturn(['missing' => 'Resolved']);
        $renderer->setDefaultPlaceholderResolver($default);

        self::assertSame('Known Resolved', $renderer->render('[#known#] [#missing#]'));
    }

    /**
     * Extra values returned by a default resolver cannot hide its unresolved requests.
     */
    public function testRejectsMissingPlaceholderAfterDefaultResolver() : void
    {
        $renderer = $this->createRenderer();
        $renderer->setDefaultPlaceholderResolver($this->createResolver(['extra' => 'Extra']));

        $this->expectException(TemplateRendererRuntimeError::class);
        $this->expectExceptionMessage('[#missing#]');
        $renderer->render('[#missing#]');
    }

    /**
     * Empty strings and null remain resolved values rather than missing keys.
     */
    public function testAcceptsEmptyValuesAndRepeatedPlaceholders() : void
    {
        $renderer = $this->createRenderer();
        $renderer->addPlaceholder($this->createResolver(['empty' => '', 'null' => null]));

        self::assertSame('||', $renderer->render('[#empty#]|[#null#]|[#empty#]'));
    }

    /**
     * Creates a renderer with an unstarted real Workbench.
     */
    private function createRenderer() : BracketHashStringTemplateRenderer
    {
        return new BracketHashStringTemplateRenderer(new Workbench(['DEBUG.LIVE_CLASS_AUTOLOADER' => false]));
    }

    /**
     * Supplies resolver results through the narrow placeholder interface.
     *
     * @param array<string,string|null> $values
     */
    private function createResolver(array $values) : PlaceholderResolverInterface
    {
        $resolver = $this->createStub(PlaceholderResolverInterface::class);
        $resolver->method('resolve')->willReturn($values);
        return $resolver;
    }
}
