<?php
namespace exface\Core\Tests\PHPUnit\Unit\Facades;

use exface\Core\CommonLogic\Model\Attribute;
use exface\Core\CommonLogic\Model\MetaObject;
use exface\Core\CommonLogic\Model\Model;
use exface\Core\CommonLogic\Workbench;
use exface\Core\Facades\AbstractAjaxFacade\Elements\HtmlBrowserTrait;
use exface\Core\Factories\UiPageFactory;
use exface\Core\Widgets\Browser;
use PHPUnit\Framework\TestCase;

/**
 * Covers shared browser listener generation without a persisted metamodel.
 */
class HtmlBrowserActionEffectsTest extends TestCase
{
    /**
     * A static URL must not subscribe to changes of the widget's main object.
     */
    public function testUnboundBrowserDoesNotListenToActionEffects() : void
    {
        $widget = $this->createBrowser();
        $widget->setValue('https://example.com', false);

        self::assertStringNotContainsString('actionperformed', $this->buildJs($widget));
    }

    /**
     * Both facades initialize a namespaced listener for an attribute-bound URL.
     */
    public function testBoundBrowserRegistersItsAttributeObjectAndRefreshTargets() : void
    {
        $widget = $this->createBrowser();
        $widget->setAttributeAlias('URL');
        $js = $this->buildJs($widget);

        self::assertStringContainsString('off("actionperformed.browser-dom")', $js);
        self::assertStringContainsString('on("actionperformed.browser-dom"', $js);
        self::assertStringContainsString('oEffect.effected_object === "test.Service"', $js);
        self::assertStringContainsString('refresh_not_widgets.indexOf("browser-widget")', $js);
        self::assertStringContainsString('refresh_widgets.indexOf("browser-widget")', $js);
        self::assertStringContainsString("document.getElementById('browser-dom') === null", $js);
        self::assertStringContainsString('contentWindow.location.reload()', $js);
    }

    /**
     * Builds a real attribute-bound widget without loading a model from a database.
     */
    private function createBrowser() : Browser
    {
        $workbench = new Workbench(['SERVER.BASE_URLS' => ['https://example.com/']]);
        $object = new MetaObject(new Model($workbench));
        $object->setNamespace('test');
        $object->setAlias('Service');
        $object->getAttributes()->add(new Attribute($object, 'URL', 'URL'));
        $widget = new Browser(UiPageFactory::createBlank($workbench, ''));
        $widget->setId('browser-widget');
        $widget->setMetaObject($object);
        return $widget;
    }

    /**
     * Omits only facade-specific busy indicators from the shared initialization.
     */
    private function buildJs(Browser $widget) : string
    {
        $element = new class($widget) {
            use HtmlBrowserTrait {
                buildJsIFrameInit as public buildJs;
            }

            private Browser $widget;

            /**
             * Keeps the real widget available to the generator.
             */
            public function __construct(Browser $widget)
            {
                $this->widget = $widget;
            }

            /**
             * Returns the widget under test.
             */
            public function getWidget() : Browser
            {
                return $this->widget;
            }

            /**
             * Uses a DOM ID different from the logical refresh target ID.
             */
            public function getId() : string
            {
                return 'browser-dom';
            }

            /**
             * Leaves busy indicator rendering to the facade.
             */
            public function buildJsBusyIconShow() : string
            {
                return '';
            }

            /**
             * Leaves busy indicator rendering to the facade.
             */
            public function buildJsBusyIconHide() : string
            {
                return '';
            }
        };
        return $element->buildJs();
    }
}
