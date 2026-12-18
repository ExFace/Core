<?php
namespace exface\Core\Tests\PHPUnit\Unit\CommonLogic\Actions;

use exface\Core\Actions\DeleteObject;
use exface\Core\Actions\GoBack;
use exface\Core\CommonLogic\ContextManager;
use exface\Core\CommonLogic\Model\Model;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\CommonLogic\Workbench;
use exface\Core\DataConnectors\TransparentConnector;
use exface\Core\Factories\DataConnectionFactory;
use exface\Core\Factories\MetaObjectFactory;
use exface\Core\Factories\UiPageFactory;
use exface\Core\QueryBuilders\DummyQueryBuilder;
use exface\Core\Widgets\Container;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Covers the lazily created default confirmation for unsaved changes in `ActionConfirmationList`.
 * 
 * `GoBack` is used as an action, that enables the warning by default - e.g. the default Close
 * action of dialogs. `DeleteObject` represents an action with a confirmation for the action itself.
 */
class ActionConfirmationListTest extends TestCase
{
    /**
     * Removes the temporary meta object created by the fixture to keep tests independent.
     */
    protected function tearDown() : void
    {
        MetaObjectFactory::clearCache(null, true, true);
    }

    /**
     * Creates a container widget, that actions can be defined in, using a real workbench.
     */
    private function createContainer() : Container
    {
        $workbench = new Workbench(['SERVER.INSTALLATION_NAME' => 'action-confirmation-list-test']);
        $workbench->getCoreApp()->getConfig()->setOption('WIDGET.BUTTON.HIDDEN_IF_ACCESS_DENIED', true);
        (new ReflectionProperty(Workbench::class, 'context'))->setValue($workbench, new ContextManager($workbench));
        (new ReflectionProperty(Workbench::class, 'mm'))->setValue($workbench, new Model($workbench));
        $connection = DataConnectionFactory::createFromPrototype($workbench, TransparentConnector::class);
        $object = MetaObjectFactory::createTemporary($workbench, 'Confirmation fixture', '', DummyQueryBuilder::class, $connection);
        $container = new Container(UiPageFactory::createEmpty($workbench));
        $container->setMetaObject($object);
        return $container;
    }

    /**
     * Creates the same fallback action UI5 uses for a dialog without a configured close action.
     */
    private function createGoBack() : GoBack
    {
        $container = $this->createContainer();
        return new GoBack($container->getWorkbench()->getCoreApp(), $container);
    }

    /**
     * Reading the default warning must not disable it or create another warning.
     */
    public function testDefaultWarningRemainsEnabledAfterReading() : void
    {
        $confirmations = $this->createGoBack()->getConfirmations();
        $warning = $confirmations->getConfirmationsForUnsavedChanges()->getFirst();
        self::assertNotTrue($warning->isDisabled());
        self::assertSame($warning, $confirmations->getConfirmationsForUnsavedChanges()->getFirst());
        self::assertNotTrue($warning->isDisabled());
        self::assertCount(1, $confirmations->getConfirmationsForUnsavedChanges());
        self::assertCount(1, $confirmations);
    }

    /**
     * An explicit action setting can still turn the warning off.
     */
    public function testWarningCanBeDisabled() : void
    {
        $action = $this->createGoBack();
        $action->importUxonObject(new UxonObject(['confirmation_for_unsaved_changes' => false]));
        self::assertTrue($action->getConfirmations()->getConfirmationsForUnsavedChanges()->getFirst()->isDisabled());
    }

    /**
     * A custom text takes precedence over the default warning and is not disabled or replaced by reading.
     */
    public function testExplicitTextStaysEnabledAfterReading() : void
    {
        $action = $this->createGoBack();
        $action->importUxonObject(new UxonObject(['confirmation_for_unsaved_changes' => 'Really discard?']));
        $confirmations = $action->getConfirmations();

        $warning = $confirmations->getConfirmationsForUnsavedChanges()->getFirst();
        self::assertSame('Really discard?', $warning->getQuestionText());
        self::assertNotTrue($warning->isDisabled());

        self::assertSame($warning, $confirmations->getConfirmationsForUnsavedChanges()->getFirst());
        self::assertNotTrue($warning->isDisabled());
        // GoBack creates its default warning in init(), so the custom one is added in front of it
        self::assertCount(2, $confirmations->getConfirmationsForUnsavedChanges());
    }

    /**
     * Turning the warning off and on again must reuse the existing confirmation.
     */
    public function testDisablingAndEnablingAgainKeepsExactlyOneWarning() : void
    {
        $confirmations = $this->createGoBack()->getConfirmations();
        $warning = $confirmations->getConfirmationsForUnsavedChanges()->getFirst();

        $confirmations->disableConfirmationsForUnsavedChanges(true);
        self::assertTrue($warning->isDisabled());
        $confirmations->disableConfirmationsForUnsavedChanges(false);

        self::assertNotTrue($warning->isDisabled());
        self::assertSame($warning, $confirmations->getConfirmationsForUnsavedChanges()->getFirst());
        self::assertCount(1, $confirmations->getConfirmationsForUnsavedChanges());
        self::assertCount(1, $confirmations);
    }

    /**
     * Actions, that do not enable the warning, get no default warning - reading does not create one.
     */
    public function testNoWarningWithoutOptIn() : void
    {
        $container = $this->createContainer();
        $action = new DeleteObject($container->getWorkbench()->getCoreApp(), $container);
        $confirmations = $action->getConfirmations();
        $countBefore = $confirmations->count();

        self::assertTrue($confirmations->getConfirmationsForUnsavedChanges()->isEmpty());
        self::assertSame($countBefore, $confirmations->count());
    }

    /**
     * Reading the unsaved changes warnings must not affect the confirmations for the action itself.
     */
    public function testConfirmationsForActionAreUnaffected() : void
    {
        $container = $this->createContainer();
        $delete = new DeleteObject($container->getWorkbench()->getCoreApp(), $container);
        $deleteConfirmations = $delete->getConfirmations();
        $deleteConfirmations->getConfirmationsForUnsavedChanges();
        $actionConfirmation = $deleteConfirmations->getConfirmationsForAction()->getFirst();
        self::assertNotNull($actionConfirmation);
        self::assertNotTrue($actionConfirmation->isDisabled());
        self::assertCount(1, $deleteConfirmations->getConfirmationsForAction());

        // The default warning of GoBack is not a confirmation for the action
        $goBackConfirmations = $this->createGoBack()->getConfirmations();
        $goBackConfirmations->getConfirmationsForUnsavedChanges();
        self::assertTrue($goBackConfirmations->getConfirmationsForAction()->isEmpty());
    }
}