<?php
namespace exface\Core\Tests\PHPUnit\Unit\CommonLogic;

use exface\Core\Actions\ActionChain;
use exface\Core\Actions\ReadData;
use exface\Core\CommonLogic\AbstractAction;
use exface\Core\CommonLogic\Actions\ActionEffect;
use exface\Core\CommonLogic\Model\Model;
use exface\Core\CommonLogic\Selectors\AppSelector;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\CommonLogic\Workbench;
use exface\Core\CoreApp;
use exface\Core\DataConnectors\TransparentConnector;
use exface\Core\Exceptions\Actions\ActionConfigurationError;
use exface\Core\Factories\DataConnectionFactory;
use exface\Core\Factories\MetaObjectFactory;
use exface\Core\Factories\RelationPathFactory;
use exface\Core\Interfaces\Model\MetaObjectInterface;
use exface\Core\QueryBuilders\DummyQueryBuilder;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;

/**
 * Covers action effects having a relation path AND an effected object inheriting from the end of that path.
 *
 * The empty relation path ends at the object of the action, which is enough to test the inheritance logic
 * without a persisted metamodel.
 */
final class ActionEffectInheritanceTest extends TestCase
{
    private Workbench $workbench;
    private MetaObjectInterface $base;
    private MetaObjectInterface $child;
    private MetaObjectInterface $unrelated;
    private ReadData $action;

    /**
     * {@inheritDoc}
     * @see TestCase::setUp()
     */
    protected function setUp() : void
    {
        $this->workbench = new Workbench(['SERVER.INSTALLATION_NAME' => 'effect-inheritance-test']);
        (new ReflectionProperty(Workbench::class, 'mm'))->setValue($this->workbench, new Model($this->workbench));
        $connection = DataConnectionFactory::createFromPrototype($this->workbench, TransparentConnector::class);
        $this->base = MetaObjectFactory::createTemporary($this->workbench, 'base', '', DummyQueryBuilder::class, $connection);
        $this->child = MetaObjectFactory::createTemporary($this->workbench, 'child', '', DummyQueryBuilder::class, $connection);
        $this->unrelated = MetaObjectFactory::createTemporary($this->workbench, 'unrelated', '', DummyQueryBuilder::class, $connection);
        $this->child->extendFromObject($this->base, false);
        $this->action = $this->createAction($this->base);
    }

    /**
     * {@inheritDoc}
     * @see TestCase::tearDown()
     */
    protected function tearDown() : void
    {
        MetaObjectFactory::clearCache(null, true, true);
    }

    /**
     * Creates a read action for the given object.
     *
     * @param MetaObjectInterface $object
     * @return ReadData
     */
    private function createAction(MetaObjectInterface $object) : ReadData
    {
        $action = new ReadData(new CoreApp(new AppSelector($this->workbench, 'exface.Core')));
        $action->setName('Read items');
        $action->setMetaObject($object);
        return $action;
    }

    /**
     * Returns the effects added explicitly to an action.
     *
     * @param AbstractAction $action
     * @return ActionEffect[]
     */
    private function getCustomEffects(AbstractAction $action) : array
    {
        return (new ReflectionProperty(AbstractAction::class, 'customEffects'))->getValue($action);
    }

    /**
     * The effected object wins over the end of the path - regardless of the order of the UXON properties.
     */
    public function testExplicitObjectInheritingFromPathEndIsKeptInAnyPropertyOrder() : void
    {
        $childAlias = $this->child->getAliasWithNamespace();
        $objectFirst = new ActionEffect($this->action, new UxonObject([
            'effected_object' => $childAlias,
            'relation_path_to_effected_object' => ''
        ]));
        $pathFirst = new ActionEffect($this->action, new UxonObject([
            'relation_path_to_effected_object' => '',
            'effected_object' => $childAlias
        ]));
        foreach ([$objectFirst, $pathFirst] as $effect) {
            self::assertSame($childAlias, $effect->getEffectedObject()->getAliasWithNamespace());
            self::assertNotNull($effect->getRelationPathToEffectedObject());
            $export = $effect->exportUxonObject()->toArray();
            self::assertSame('', $export['relation_path_to_effected_object']);
            self::assertSame($childAlias, $export['effected_object']);
        }
    }

    /**
     * A path alone still resolves to the end of the path and exports no object.
     */
    public function testPathWithoutObjectResolvesToPathEnd() : void
    {
        $effect = new ActionEffect($this->action, new UxonObject(['relation_path_to_effected_object' => '']));
        self::assertSame($this->base, $effect->getEffectedObject());
        self::assertArrayNotHasKey('effected_object', $effect->exportUxonObject()->toArray());
    }

    /**
     * An object not inheriting from the end of the path is a configuration error.
     */
    public function testExplicitObjectNotInheritingFromPathEndThrows() : void
    {
        $effect = new ActionEffect($this->action, new UxonObject([
            'relation_path_to_effected_object' => '',
            'effected_object' => $this->unrelated->getAliasWithNamespace()
        ]));
        $this->expectException(ActionConfigurationError::class);
        $effect->getEffectedObject();
    }

    /**
     * `addEffect()` keeps an inheriting object together with the path.
     */
    public function testAddEffectKeepsInheritingObjectWithPath() : void
    {
        $this->action->addEffect($this->child, 'Child', RelationPathFactory::createForObject($this->base));
        $effects = $this->getCustomEffects($this->action);
        self::assertCount(1, $effects);
        self::assertSame($this->child, $effects[0]->getEffectedObject());
        self::assertNotNull($effects[0]->getRelationPathToEffectedObject());
    }

    /**
     * An inherited relation produces two derived effects (parent and child) - both with the relation path.
     * The UXON passed by the caller stays untouched.
     */
    public function testInheritedRelationCreatesTwoDerivedEffects() : void
    {
        $uxon = new UxonObject(['name' => 'Test', 'effected_object' => $this->child->getAliasWithNamespace()]);
        $method = new ReflectionMethod(AbstractAction::class, 'createEffectsForRelatedObject');
        $effects = $method->invoke($this->action, $uxon, $this->child, RelationPathFactory::createForObject($this->base));

        self::assertCount(2, $effects);
        self::assertSame($this->base, $effects[0]->getEffectedObject());
        self::assertSame($this->child, $effects[1]->getEffectedObject());
        foreach ($effects as $effect) {
            self::assertNotNull($effect->getRelationPathToEffectedObject());
        }
        self::assertSame(['name' => 'Test', 'effected_object' => $this->child->getAliasWithNamespace()], $uxon->toArray());
    }

    /**
     * Without inheritance one derived effect is enough - the path resolves the object on its own.
     */
    public function testRelationWithoutInheritanceCreatesOneDerivedEffect() : void
    {
        $uxon = new UxonObject(['effected_object' => $this->base->getAliasWithNamespace()]);
        $method = new ReflectionMethod(AbstractAction::class, 'createEffectsForRelatedObject');
        $effects = $method->invoke($this->action, $uxon, $this->base, RelationPathFactory::createForObject($this->base));

        self::assertCount(1, $effects);
        self::assertSame($this->base, $effects[0]->getEffectedObject());
        self::assertNotNull($effects[0]->getRelationPathToEffectedObject());
    }

    /**
     * A direct effect of a sub-action is not hidden by a derived effect on the same object of the chain.
     */
    public function testActionChainKeepsDirectEffectNextToDerivedOne() : void
    {
        $chain = new ActionChain(new CoreApp(new AppSelector($this->workbench, 'exface.Core')));
        $chain->setMetaObject($this->base);
        $chain->addEffect($this->child, 'Derived', RelationPathFactory::createForObject($this->base));

        $sub = $this->createAction($this->base);
        $sub->addEffect($this->child, 'Direct');
        (new ReflectionMethod(ActionChain::class, 'addAction'))->invoke($chain, $sub);

        $effects = $chain->getEffects();
        $direct = array_filter($effects, fn($e) => $e->getRelationPathToEffectedObject() === null && $e->getEffectedObject() === $this->child);
        $derived = array_filter($effects, fn($e) => $e->getRelationPathToEffectedObject() !== null && $e->getEffectedObject() === $this->child);
        self::assertCount(1, $direct);
        self::assertCount(1, $derived);
    }
}
