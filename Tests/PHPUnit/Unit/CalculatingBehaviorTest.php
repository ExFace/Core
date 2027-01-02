<?php
namespace exface\Core\Tests\PHPUnit\Unit;

use exface\Core\Behaviors\CalculatingBehavior;
use exface\Core\CommonLogic\DataManager;
use exface\Core\CommonLogic\DataTransaction;
use exface\Core\CommonLogic\Model\Model;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\CommonLogic\Workbench;
use exface\Core\DataConnectors\TransparentConnector;
use exface\Core\Events\DataSheet\OnBeforeCreateDataEvent;
use exface\Core\Events\DataSheet\OnBeforeReadDataEvent;
use exface\Core\Factories\BehaviorFactory;
use exface\Core\Factories\DataConnectionFactory;
use exface\Core\Factories\DataSheetFactory;
use exface\Core\Factories\MetaObjectFactory;
use exface\Core\Interfaces\DataSheets\DataSheetInterface;
use exface\Core\QueryBuilders\DummyQueryBuilder;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Tests how the CalculatingBehavior writes calculated values back into the event data.
 * 
 * Uses temporary objects and a real Workbench without database access: the behavior reacts to
 * `OnBeforeCreateData`, which requires no data source operations.
 * 
 * @author Miriam Seitz
 */
class CalculatingBehaviorTest extends TestCase
{
    private Workbench $workbench;
    private CalculatingBehavior $behavior;
    private DataSheetInterface $sheet;

    /**
     * {@inheritDoc}
     * @see TestCase::setUp()
     */
    protected function setUp() : void
    {
        $this->workbench = new Workbench(['SERVER.INSTALLATION_NAME' => 'calculating-behavior-test']);
        (new ReflectionProperty(Workbench::class, 'mm'))->setValue($this->workbench, new Model($this->workbench));
        $connection = DataConnectionFactory::createFromPrototype($this->workbench, TransparentConnector::class);
        $object = MetaObjectFactory::createTemporary($this->workbench, 'Calculating fixture', '', DummyQueryBuilder::class, $connection);
        foreach (['ID', 'FLAG', 'NAME', 'NAME_UPPER'] as $alias) {
            MetaObjectFactory::addAttributeTemporary($object, $alias, $alias, $alias);
        }
        $object->setUidAttributeAlias('ID');
        $this->sheet = DataSheetFactory::createFromObject($object);
        // Rows with UIDs make the mapper read missing columns: answer these reads without a data source
        $this->workbench->eventManager()->addListener(OnBeforeReadDataEvent::getEventName(), function (OnBeforeReadDataEvent $event) use ($object) {
            $readSheet = $event->getDataSheet();
            if ($event->isPreventRead() || ! $readSheet->getMetaObject()->isExactly($object)) {
                return;
            }
            // The mapper reads by the UIDs of the rows it processes
            foreach (array_filter(array_map('trim', explode(',', (string) $readSheet->getFilters()->getConditions()[0]->getValue()))) as $uid) {
                $readSheet->addRow(['ID' => $uid]);
            }
            $readSheet->setFresh(true);
            $event->preventRead(true);
        });
        $this->behavior = BehaviorFactory::createFromUxon($object, CalculatingBehavior::class, new UxonObject([
            'calculate_on_events' => [OnBeforeCreateDataEvent::getEventName()],
            'only_if_data_matches_conditions' => [
                'operator' => 'AND',
                'conditions' => [['expression' => 'FLAG', 'comparator' => '==', 'value' => 1]]
            ],
            'calculations' => [
                ['attribute_alias' => 'NAME_UPPER', 'calculation' => '=Left(NAME, 3)']
            ]
        ]));
        $this->behavior->register();
    }

    /**
     * {@inheritDoc}
     * @see TestCase::tearDown()
     */
    protected function tearDown() : void
    {
        $this->behavior->disable();
        MetaObjectFactory::clearCache(null, true, true);
    }

    /**
     * Fires the event the behavior listens to for the sheet of the test.
     */
    private function dispatch() : void
    {
        $transaction = new DataTransaction(new DataManager($this->workbench));
        $this->workbench->eventManager()->dispatch(new OnBeforeCreateDataEvent($this->sheet, $transaction));
    }

    /**
     * Returns the values of the calculated column per row - NULL for rows without a value.
     */
    private function getCalculatedValues() : array
    {
        return array_map(fn($row) => $row['NAME_UPPER'] ?? null, $this->sheet->getRows());
    }

    /**
     * New rows without UIDs get their calculated values by position - only those rows matching the
     * conditions are changed.
     */
    public function testRowsWithoutUidAreCalculatedByPosition() : void
    {
        $this->sheet->addRows([
            ['ID' => null, 'FLAG' => 0, 'NAME' => 'skipped'],
            ['ID' => null, 'FLAG' => 1, 'NAME' => 'first'],
            ['ID' => null, 'FLAG' => 1, 'NAME' => 'second']
        ]);
        $this->dispatch();
        self::assertSame([null, 'fir', 'sec'], $this->getCalculatedValues());
        self::assertSame(['skipped', 'first', 'second'], $this->sheet->getColumnValues('NAME'));
    }

    /**
     * Rows with UIDs still take the regular merge by UID.
     */
    public function testRowsWithUidAreMergedByUid() : void
    {
        $this->sheet->addRows([
            ['ID' => '1', 'FLAG' => 1, 'NAME' => 'first'],
            ['ID' => '2', 'FLAG' => 0, 'NAME' => 'skipped'],
            ['ID' => '3', 'FLAG' => 1, 'NAME' => 'third']
        ]);
        $this->dispatch();
        self::assertSame(['1', '2', '3'], $this->sheet->getColumnValues('ID'));
        self::assertSame(['fir', null, 'thi'], $this->getCalculatedValues());
    }
}
