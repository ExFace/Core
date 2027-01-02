<?php
namespace exface\Core\Tests\PHPUnit\Unit\CommonLogic\DataSheets;

use exface\Core\CommonLogic\DataSheets\DataSheet;
use exface\Core\CommonLogic\Model\Attribute;
use exface\Core\CommonLogic\Model\Model;
use exface\Core\CommonLogic\Model\Relation;
use exface\Core\CommonLogic\Workbench;
use exface\Core\DataConnectors\TransparentConnector;
use exface\Core\DataTypes\RelationCardinalityDataType;
use exface\Core\Factories\DataConnectionFactory;
use exface\Core\Factories\DataSheetFactory;
use exface\Core\Factories\MetaObjectFactory;
use exface\Core\QueryBuilders\DummyQueryBuilder;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Covers system column extraction with an in-memory model and real Workbench.
 */
class DataSheetExtractSystemColumnsTest extends TestCase
{
    /**
     * {@inheritDoc}
     * @see TestCase::tearDown()
     */
    protected function tearDown() : void
    {
        MetaObjectFactory::clearCache(null, true, true);
    }

    /**
     * Defaults retain base-object aggregates, exclude related columns and leave the source intact.
     */
    public function testDefaultsPreserveBaseSystemValuesAndSource() : void
    {
        $sheet = $this->createSheet();
        $columns = $sheet->getColumns()->getColumnsExpressions();
        $rows = $sheet->getRows();

        $extracted = $sheet->extractSystemColumns();

        $this->assertSame(['ID', 'ID:MAX'], array_values($extracted->getColumns()->getColumnsExpressions()));
        $this->assertSame([['ID' => '1', 'ID_MAX' => '2']], $extracted->getRows());
        $this->assertSame($columns, $sheet->getColumns()->getColumnsExpressions());
        $this->assertSame($rows, $sheet->getRows());
    }

    /**
     * Keeping related columns must still respect the aggregate exclusion flag.
     */
    public function testExcludingAggregatesWhileKeepingRelatedColumns() : void
    {
        $extracted = $this->createSheet()->extractSystemColumns(false, true);

        $this->assertSame(['ID', 'ID__ID'], array_values($extracted->getColumns()->getColumnsExpressions()));
        $this->assertSame([['ID' => '1', 'ID__ID' => '3']], $extracted->getRows());
    }

    /**
     * Both flags can preserve all system columns or restrict extraction to plain base columns.
     */
    public function testBothFlagsControlSystemColumnsIndependently() : void
    {
        $sheet = $this->createSheet();

        $this->assertSame(
            ['ID', 'ID:MAX', 'ID__ID', 'ID__ID:MAX'],
            array_values($sheet->extractSystemColumns(true, true)->getColumns()->getColumnsExpressions())
        );
        $this->assertSame(
            ['ID'],
            array_values($sheet->extractSystemColumns(false, false)->getColumns()->getColumnsExpressions())
        );
    }

    /**
     * Creates system, non-system, related, aggregated and constant columns without database access.
     *
     * @return DataSheet
     */
    private function createSheet() : DataSheet
    {
        $workbench = new Workbench(['SERVER.INSTALLATION_NAME' => 'extract-system-columns-unit-test']);
        $workbench->getConfig()->loadConfigFile(dirname(__DIR__, 5) . '\\Config\\exface.Core.config.json');
        $model = new Model($workbench);
        (new ReflectionProperty(Workbench::class, 'mm'))->setValue($workbench, $model);
        $connection = DataConnectionFactory::createFromPrototype($workbench, TransparentConnector::class);
        $object = MetaObjectFactory::createTemporary($workbench, 'EXAMPLE', '', DummyQueryBuilder::class, $connection);
        foreach (['ID', 'NAME'] as $alias) {
            $attribute = new Attribute($object, $alias, $alias);
            $attribute->setSystem($alias === 'ID');
            $object->addAttribute($attribute);
        }
        $key = $object->getAttribute('ID');
        $key->setRelationFlag(true);
        $relation = new Relation(
            $workbench,
            RelationCardinalityDataType::N_TO_ONE($workbench),
            $key->getId(),
            'ID',
            '',
            $object,
            $key,
            $key->getId()
        );
        $rightObject = new ReflectionProperty(Relation::class, 'rightObject');
        $rightObject->setAccessible(true);
        $rightObject->setValue($relation, $object);
        $object->addRelation($relation);

        $sheet = DataSheetFactory::createFromObject($object);
        foreach (['ID', 'ID:MAX', 'ID__ID', 'ID__ID:MAX', 'NAME', 'ID__NAME', "'constant'"] as $expression) {
            $sheet->getColumns()->addFromExpression($expression);
        }
        $sheet->addRow(['ID' => '1', 'ID_MAX' => '2', 'ID__ID' => '3', 'ID__ID_MAX' => '4', 'NAME' => 'Example']);
        return $sheet;
    }
}
