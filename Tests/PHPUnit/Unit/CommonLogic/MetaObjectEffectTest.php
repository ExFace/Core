<?php
namespace exface\Core\Tests\PHPUnit\Unit\CommonLogic;

use exface\Core\Actions\ReadData;
use exface\Core\CommonLogic\Actions\ActionEffect;
use exface\Core\CommonLogic\Model\MetaObject;
use exface\Core\CommonLogic\Model\MetaObjectEffect;
use exface\Core\CommonLogic\Model\Model;
use exface\Core\CommonLogic\Selectors\AppSelector;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\CommonLogic\Workbench;
use exface\Core\CoreApp;
use exface\Core\Exceptions\Actions\ActionConfigurationError;
use exface\Core\Factories\ActionEffectFactory;
use exface\Core\Factories\MetaObjectEffectFactory;
use exface\Core\Factories\MetaObjectFactory;
use exface\Core\Factories\UiPageFactory;
use exface\Core\Interfaces\Model\MetaObjectEffectInterface;
use exface\Core\Widgets\Button;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;

/**
 * Covers shared effect serialization and the existing action-specific defaults without a database.
 *
 * @author GitHub Copilot
 */
final class MetaObjectEffectTest extends TestCase
{
    /**
     * Exports an instantiated object without requiring model loading or a fabricated action.
     */
    public function testDirectObjectEffectsExportResolvedStateAndOptionalChangeHandling() : void
    {
        $workbench = new Workbench(['SERVER.INSTALLATION_NAME' => 'object-effect-test']);
        $object = $this->createObject(new Model($workbench));
        $effect = new MetaObjectEffect($object);
        self::assertSame(['name' => '', 'effected_object' => 'test.Effects.ITEM'], $effect->exportUxonObject()->toArray());
        self::assertSame($object, $effect->getEffectedObject());
        self::assertNull($effect->willHandleChanges());

        $refreshEffect = MetaObjectEffectFactory::createForEffectedObject($object, null, false);
        self::assertSame([
            'name' => '',
            'effected_object' => 'test.Effects.ITEM',
            'handles_changes' => false,
        ], $refreshEffect->exportUxonObject()->toArray());

        $effect->importUxonObject(new UxonObject(['name' => 'Saved items', 'handles_changes' => true]));
        self::assertSame([
            'name' => 'Saved items',
            'effected_object' => 'test.Effects.ITEM',
            'handles_changes' => true,
        ], $effect->exportUxonObject()->toArray());
    }

    /**
     * Preserves action defaults, explicit empty names and selector-based export.
     */
    public function testActionEffectsRetainTheirConstructorAndExportShape() : void
    {
        $workbench = new Workbench(['SERVER.INSTALLATION_NAME' => 'action-effect-test']);
        $model = new Model($workbench);
        (new ReflectionProperty(Workbench::class, 'mm'))->setValue($workbench, $model);
        $object = $this->createObject($model);
        $action = new ReadData(new CoreApp(new AppSelector($workbench, 'exface.Core')));
        $action->setName('Read items');
        $action->setMetaObject($object);

        // Seed only this in-memory object, and remove it even if an export assertion fails.
        try {
            (new ReflectionMethod(MetaObjectFactory::class, 'setCache'))->invoke(null, $object);
            $effect = ActionEffectFactory::createForEffectedObject($action, $object, null, false);
            self::assertInstanceOf(MetaObjectEffectInterface::class, $effect);
            self::assertInstanceOf(MetaObjectEffect::class, $effect);
            self::assertSame($action, $effect->getAction());
            self::assertSame([
                'name' => 'Read items',
                'effected_object' => 'test.Effects.ITEM',
                'handles_changes' => false,
            ], $effect->exportUxonObject()->toArray());

            $effect->importUxonObject(new UxonObject(['name' => '']));
            self::assertSame('', $effect->exportUxonObject()->getProperty('name'));
        } finally {
            MetaObjectFactory::clearCache($object, false);
        }
    }

    /**
     * Preserves relation references without resolving them during export, and resolves targets on demand.
     */
    public function testRelationEffectsKeepRelativeSerializationAndTargetResolution() : void
    {
        $workbench = new Workbench(['SERVER.INSTALLATION_NAME' => 'relation-effect-test']);
        $object = $this->createObject(new Model($workbench));
        $action = new ReadData(new CoreApp(new AppSelector($workbench, 'exface.Core')));
        $action->setName('Read items');
        $action->setMetaObject($object);
        $effect = new ActionEffect($action, new UxonObject([
            'relation_path_to_effected_object' => '',
            'handles_changes' => true,
        ]));
        self::assertSame($object, $effect->getEffectedObject());
        self::assertSame([
            'name' => 'Read items',
            'relation_path_to_effected_object' => '',
            'handles_changes' => true,
        ], $effect->exportUxonObject()->toArray());

        $effect->importUxonObject(new UxonObject(['relation_path_to_effected_object' => 'NOT_LOADED']));
        self::assertSame('NOT_LOADED', $effect->exportUxonObject()->getProperty('relation_path_to_effected_object'));
    }

    /**
     * Keeps the triggering widget caption as the default action effect name.
     */
    public function testActionEffectNameDefaultsToTriggerCaption() : void
    {
        $workbench = new Workbench([
            'SERVER.INSTALLATION_NAME' => 'effect-widget-name-test',
            'WIDGET.BUTTON.HIDDEN_IF_ACCESS_DENIED' => true,
        ]);
        $button = new Button(UiPageFactory::createEmpty($workbench));
        $button->setCaption('Refresh items');
        $action = new ReadData(new CoreApp(new AppSelector($workbench, 'exface.Core')), $button);
        $action->setName('Read items');
        $effect = new ActionEffect($action, new UxonObject(['relation_path_to_effected_object' => 'ITEM']));
        self::assertSame('Refresh items', $effect->getName());
        self::assertSame('Refresh items', $effect->exportUxonObject()->getProperty('name'));
    }

    /**
     * Retains action-specific diagnostics when neither target configuration is present.
     */
    public function testMissingActionTargetStillRaisesActionConfigurationError() : void
    {
        $workbench = new Workbench(['SERVER.INSTALLATION_NAME' => 'effect-missing-target-test']);
        $action = new ReadData(new CoreApp(new AppSelector($workbench, 'exface.Core')));
        $action->setName('Read items');
        $effect = new ActionEffect($action, new UxonObject());
        $this->expectException(ActionConfigurationError::class);
        $effect->getEffectedObject();
    }

    /**
     * Creates an object whose identity is local to these fixtures.
     *
     * @param Model $model
     * @return MetaObject
     */
    private function createObject(Model $model) : MetaObject
    {
        $object = new MetaObject($model);
        $object->setAlias('ITEM');
        $object->setNamespace('test.Effects');
        $object->setId('0x1234567890abcdef1234567890abcdef');
        return $object;
    }
}
