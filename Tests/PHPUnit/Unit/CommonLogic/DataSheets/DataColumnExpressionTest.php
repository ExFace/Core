<?php
namespace exface\Core\Tests\PHPUnit\Unit\CommonLogic\DataSheets;

use exface\Core\CommonLogic\DataSheets\DataColumn;
use exface\Core\CommonLogic\Model\Model;
use exface\Core\CommonLogic\Model\Relation;
use exface\Core\CommonLogic\Workbench;
use exface\Core\DataConnectors\TransparentConnector;
use exface\Core\DataTypes\RelationCardinalityDataType;
use exface\Core\Exceptions\DataSheets\DataSheetRuntimeError;
use exface\Core\Factories\DataConnectionFactory;
use exface\Core\Factories\DataSheetFactory;
use exface\Core\Factories\ExpressionFactory;
use exface\Core\Factories\MetaObjectFactory;
use exface\Core\Interfaces\Model\MetaObjectInterface;
use exface\Core\QueryBuilders\DummyQueryBuilder;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Verifies column expression compatibility without a persisted metamodel.
 */
class DataColumnExpressionTest extends TestCase
{
    private Workbench $workbench;
    private MetaObjectInterface $base;
    private MetaObjectInterface $child;
    private MetaObjectInterface $unrelated;

    /**
     * {@inheritDoc}
     * @see TestCase::setUp()
     */
    protected function setUp() : void
    {
        $this->workbench = new Workbench(['SERVER.INSTALLATION_NAME' => 'column-expression-test']);
        $model = new ReflectionProperty(Workbench::class, 'mm');
        $model->setAccessible(true);
        $model->setValue($this->workbench, new Model($this->workbench));
        $connection = DataConnectionFactory::createFromPrototype($this->workbench, TransparentConnector::class);
        $this->base = $this->createObject('base', $connection);
        $this->child = $this->createObject('child', $connection);
        $this->unrelated = $this->createObject('unrelated', $connection);
        $this->child->extendFromObject($this->base, false);
    }

    /**
     * Creates a temporary object with a NAME attribute.
     *
     * @param string $name
     * @param \exface\Core\Interfaces\DataSources\DataConnectionInterface $connection
     * @return MetaObjectInterface
     */
    private function createObject(string $name, $connection) : MetaObjectInterface
    {
        $object = MetaObjectFactory::createTemporary(
            $this->workbench, $name, '', DummyQueryBuilder::class, $connection
        );
        MetaObjectFactory::addAttributeTemporary($object, 'NAME', 'Name', 'NAME');
        return $object;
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
     * Expressions without a base object acquire the sheet's object.
     *
     * @return void
     */
    public function testBindsUnboundExpressionToSheet() : void
    {
        $expression = ExpressionFactory::createFromString($this->workbench, 'NAME');
        $column = new DataColumn($expression, DataSheetFactory::createFromObject($this->base));

        $this->assertSame($expression, $column->getExpressionObj());
        $this->assertSame($this->base, $expression->getMetaObject());
    }

    /**
     * Compatible expressions retain their original object and identity.
     *
     * @return void
     */
    public function testAcceptsExpressionForSameObject() : void
    {
        $expression = ExpressionFactory::createForObject($this->base, 'NAME');
        $column = new DataColumn($expression, DataSheetFactory::createFromObject($this->base));

        $this->assertSame($expression, $column->getExpressionObj());
        $this->assertSame($this->base, $expression->getMetaObject());
    }

    /**
     * A child sheet can use expressions defined on its parent object.
     *
     * @return void
     */
    public function testAcceptsParentExpressionOnChildSheet() : void
    {
        $expression = ExpressionFactory::createForObject($this->base, 'NAME');
        $column = new DataColumn($expression, DataSheetFactory::createFromObject($this->child));

        $this->assertSame($expression, $column->getExpressionObj());
        $this->assertSame($this->base, $expression->getMetaObject());
    }

    /**
     * Child-specific expressions cannot be used on a parent sheet.
     *
     * @return void
     */
    public function testRejectsChildExpressionOnParentSheet() : void
    {
        $this->expectException(DataSheetRuntimeError::class);
        $this->expectExceptionMessage('Cannot add expression "NAME"');

        new DataColumn(
            ExpressionFactory::createForObject($this->child, 'NAME'),
            DataSheetFactory::createFromObject($this->base)
        );
    }

    /**
     * An incompatible replacement must leave the existing column unchanged.
     *
     * @return void
     */
    public function testRejectsUnrelatedExpressionWithoutReplacingColumn() : void
    {
        $original = ExpressionFactory::createForObject($this->base, 'NAME');
        $column = new DataColumn($original, DataSheetFactory::createFromObject($this->base));
        $replacement = ExpressionFactory::createForObject($this->unrelated, 'NAME');

        try {
            $column->setExpression($replacement);
            $this->fail('Expected an incompatible expression to be rejected.');
        } catch (DataSheetRuntimeError $error) {
            $this->assertSame($original, $column->getExpressionObj());
            $this->assertSame($this->unrelated, $replacement->getMetaObject());
        }
    }

    /**
     * String expressions continue to be parsed relative to the sheet object.
     *
     * @return void
     */
    public function testParsesStringExpressionForSheet() : void
    {
        $column = new DataColumn('NAME', DataSheetFactory::createFromObject($this->base));

        $this->assertTrue($column->getExpressionObj()->isMetaAttribute());
        $this->assertSame($this->base, $column->getExpressionObj()->getMetaObject());
    }

    /**
     * Joining related columns validates their rebased expression on the destination sheet.
     *
     * @return void
     */
    public function testJoinsRelatedColumnsWithoutChangingSourceExpressions() : void
    {
        $key = $this->base->getAttribute('NAME');
        $key->setRelationFlag(true);
        $this->unrelated->setUidAttributeAlias('NAME');
        $this->base->addRelation(new Relation(
            $this->workbench,
            RelationCardinalityDataType::N_TO_ONE($this->workbench),
            $key->getId(),
            'NAME',
            '',
            $this->base,
            $key,
            $this->unrelated->getId()
        ));
        $left = DataSheetFactory::createFromObject($this->base);
        $left->getColumns()->addFromExpression('NAME');
        $left->addRow(['NAME' => 'matched']);
        $right = DataSheetFactory::createFromObject($this->unrelated);
        $sourceColumn = $right->getColumns()->addFromExpression('NAME');
        $right->addRow(['NAME' => 'matched']);

        $left->joinLeft($right, 'NAME', 'NAME', 'NAME');

        $joined = $left->getColumns()->getByExpression('NAME__NAME');
        $this->assertNotNull($joined);
        $this->assertSame($left, $joined->getDataSheet());
        $this->assertSame($this->base, $joined->getExpressionObj()->getMetaObject());
        $this->assertSame(['matched'], $joined->getValues());
        $this->assertSame($this->unrelated, $sourceColumn->getExpressionObj()->getMetaObject());
        $this->assertSame('NAME', $sourceColumn->getExpressionObj()->toString());
    }
}
