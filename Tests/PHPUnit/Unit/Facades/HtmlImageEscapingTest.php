<?php
namespace exface\Core\Tests\PHPUnit\Unit\Facades;

use exface\Core\Facades\AbstractAjaxFacade\Elements\AbstractJqueryElement;
use exface\Core\Facades\AbstractAjaxFacade\Elements\HtmlImageTrait;
use exface\Core\Interfaces\Facades\FacadeInterface;
use exface\Core\Interfaces\WidgetInterface;
use exface\Core\Widgets\Image;
use PHPUnit\Framework\TestCase;

/**
 * Covers image-cell JavaScript serialization with jEasyUI's HTML escape default.
 */
class HtmlImageEscapingTest extends TestCase
{
    /**
     * Multiline hints must round-trip through the generated JavaScript literal.
     */
    public function testMultilineHintIsSerializedWithoutChangingHtml() : void
    {
        $element = $this->createElement();
        $javascript = $element->buildJsValueDecorator('value');
        $template = strstr($javascript, ".replace('exfph-src'", true);

        self::assertIsString($template);
        self::assertSame($element->buildHtml(), json_decode($template, true, 512, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString("\n", $javascript);
        self::assertStringNotContainsString("\r", $javascript);
        self::assertStringContainsString('function() { return value; }', $javascript);
    }

    /**
     * Configured URL literals need JavaScript escaping rather than HTML escaping.
     */
    public function testBaseAndProxyUrlsUseJavaScriptEscaping() : void
    {
        $base = "https://example.test/owner's/\"images\"/\\";
        $proxy = "api/proxy?token=\"quoted\"&path=\\images\\&url=xxurixx";
        $element = $this->createElement($base, $proxy);
        $javascript = $element->buildJsValueDecorator('value');

        self::assertStringContainsString($element->escapeString($base, true, false), $javascript);
        self::assertStringContainsString('var proxyUrl = ' . $element->escapeString($proxy, true, false), $javascript);
        self::assertStringContainsString($element->escapeString($element->buildHtml(), true, false), $javascript);
        self::assertStringContainsString('function() { return proxyUrl; }', $javascript);
    }

    /**
     * Uses the real serializer and image template without a Workbench or database.
     */
    private function createElement(?string $base = null, ?string $proxy = null) : object
    {
        $widget = $this->createStub(Image::class);
        $widget->method('getBaseUrl')->willReturn($base);
        $widget->method('getUseProxy')->willReturn($proxy !== null);
        if ($proxy !== null) {
            $widget->method('buildProxyUrl')->willReturn($proxy);
        }

        return new class($widget) extends AbstractJqueryElement {
            use HtmlImageTrait;

            /**
             * Omits facade registration for this local rendering fixture.
             */
            public function __construct(WidgetInterface $widget, ?FacadeInterface $facade = null)
            {
                $this->setWidget($widget);
            }

            /**
             * Models image attributes containing a debug hint and special characters.
             */
            protected function buildHtmlImage($src)
            {
                $hint = "Owner's \"image\" & path\\file\r\n\r\nWidget debug:\n- Widget type: Image";
                return '<img src="' . $src . '" title=' . $this->escapeString($hint, true, true) . '/>';
            }

            /**
             * Exposes the template for a serialization round-trip assertion.
             */
            public function buildHtml() : string
            {
                return $this->buildHtmlImage('exfph-src');
            }

            /**
             * Matches EuiAbstractElement's default while reusing the real serializer.
             */
            public function escapeString($string, bool $encloseInQuotes = true, bool $forUseInHtml = true) : ?string
            {
                return parent::escapeString($string, $encloseInQuotes, $forUseInHtml);
            }

            /**
             * {@inheritDoc}
             * @see AbstractJqueryElement::buildJs()
             */
            public function buildJs()
            {
                return $this->buildJsValueDecorator('value');
            }

            /**
             * {@inheritDoc}
             * @see AbstractJqueryElement::buildJsShowMessageError()
             */
            public function buildJsShowMessageError($message_body_js, $title = null)
            {
                return 'console.error(' . $message_body_js . ')';
            }

            /**
             * {@inheritDoc}
             * @see AbstractJqueryElement::buildJsShowMessageSuccess()
             */
            public function buildJsShowMessageSuccess($message_body_js, $title = null)
            {
                return 'console.log(' . $message_body_js . ')';
            }

            /**
             * {@inheritDoc}
             * @see AbstractJqueryElement::buildJsBusyIconShow()
             */
            public function buildJsBusyIconShow($global = false)
            {
                return '';
            }

            /**
             * {@inheritDoc}
             * @see AbstractJqueryElement::buildJsBusyIconHide()
             */
            public function buildJsBusyIconHide($global = false)
            {
                return '';
            }
        };
    }
}
