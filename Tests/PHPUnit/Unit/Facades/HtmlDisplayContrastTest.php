<?php

namespace exface\Core\Tests\PHPUnit\Unit\Facades;

use exface\Core\CommonLogic\WidgetDimension;
use exface\Core\DataTypes\NumberDataType;
use exface\Core\Facades\AbstractAjaxFacade\Elements\HtmlColorIndicatorTrait;
use exface\Core\Facades\AbstractAjaxFacade\Elements\HtmlProgressBarTrait;
use exface\Core\Widgets\ColorIndicator;
use exface\Core\Widgets\ProgressBar;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalStateDisabled;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * Covers the HTML decorators used by EasyUI without a Workbench or database.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalStateDisabled]
class HtmlDisplayContrastTest extends TestCase
{
    #[DataProvider('preferences')]
    public function testDecoratorsUseConfiguredContrast(string $trait, ?float $preference, string $expected) : void
    {
        require_once dirname(__DIR__, 4) . DIRECTORY_SEPARATOR . 'CommonLogic' . DIRECTORY_SEPARATOR . 'Constants.php';
        $progress = $trait === HtmlProgressBarTrait::class;
        $widget = $this->createStub($progress ? ProgressBar::class : ColorIndicator::class);
        $dimension = $this->createStub(WidgetDimension::class);
        $dimension->method('isUndefined')->willReturn(true);
        $widget->method('getWidth')->willReturn($dimension);
        $widget->method('getHeight')->willReturn($dimension);
        $widget->method('getValueDataType')->willReturn($this->createStub(NumberDataType::class));
        $widget->method('getColorScale')->willReturn([50 => 'black', 100 => 'white']);
        if ($progress) {
            $widget->method('getMin')->willReturn(0);
            $widget->method('getMax')->willReturn(100);
            $widget->method('getAlign')->willReturn('left');
        } else {
            $widget->method('getFill')->willReturn(true);
            $widget->method('hasColorScale')->willReturn(true);
            $widget->method('isColorScaleRangeBased')->willReturn(true);
        }
        $fixtureClass = $progress ? ProgressBarFixture::class : ColorIndicatorFixture::class;
        $element = new $fixtureClass($widget, $preference);
        $javascript = $element->buildJsValueDecorator('value');
        $colorVariable = $progress ? 'color' : 'sColor';
        self::assertStringContainsString(
            "exfColorTools.pickTextColorForBackgroundColor({$colorVariable}, {$expected})",
            $javascript
        );
        if ($progress) {
            self::assertStringContainsString(
                "exfColorTools.pickTextColorForBackgroundColor('transparent', {$expected})",
                $javascript
            );
            self::assertStringContainsString('clip-path: inset(0 calc(100% - exfph-progress%)', $javascript);
            self::assertStringContainsString('aria-hidden=', $javascript);
            self::assertStringContainsString('.replace(/exfph-progress/g,', $javascript);
        } else {
            self::assertStringContainsString('color: exfph-foreground !important', $javascript);
            self::assertStringContainsString('var sColor =', $javascript);
        }
    }

    /**
     * @return array
     */
    public static function preferences() : array
    {
        $cases = [];
        foreach ([HtmlColorIndicatorTrait::class, HtmlProgressBarTrait::class] as $trait) {
            foreach (['fallback' => [null, '0.5'], 'configured' => [0.35, '0.35'],
                'white' => [0.0, '0'], 'black' => [1.0, '1']] as $name => $values) {
                $cases[$trait . ':' . $name] = [$trait, $values[0], $values[1]];
            }
        }
        return $cases;
    }
}

/**
 * Minimal facade element stub shared by the trait fixtures below.
 */
abstract class DisplayFixtureBase
{
    /**
     * @param object $widget
     * @param float|null $preference
     */
    public function __construct(private object $widget, private ?float $preference)
    {
    }

    public function getWidget() : object
    {
        return $this->widget;
    }

    public function getFacade() : object
    {
        return $this;
    }

    public function getConfig() : object
    {
        return $this;
    }

    public function hasOption(string $key) : bool
    {
        return $this->preference !== null;
    }

    public function getOption(string $key) : ?float
    {
        return $this->preference;
    }

    public function getDataTypeFormatter($type) : object
    {
        return $this;
    }

    public function getJsEmptyText($fallback) : string
    {
        return 'null';
    }

    public function buildJsValueFormatter($valueJs) : string
    {
        return $valueJs;
    }

    public function getId() : string
    {
        return 'fixture';
    }

    public function getWidth() : string
    {
        return '100%';
    }

    public function getHeight() : string
    {
        return '20px';
    }

    public function escapeString($text) : string
    {
        return '"' . htmlspecialchars($text, ENT_QUOTES) . '"';
    }
}

/**
 * Stub element using the color indicator trait.
 */
class ColorIndicatorFixture extends DisplayFixtureBase
{
    use HtmlColorIndicatorTrait;
}

/**
 * Stub element using the progress bar trait.
 */
class ProgressBarFixture extends DisplayFixtureBase
{
    use HtmlProgressBarTrait;
}
