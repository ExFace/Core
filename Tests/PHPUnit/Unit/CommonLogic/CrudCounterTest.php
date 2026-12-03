<?php

namespace exface\Core\Tests\PHPUnit\Unit\CommonLogic;

use exface\Core\CommonLogic\DataManager;
use exface\Core\CommonLogic\DataSheets\CrudCounter;
use exface\Core\CommonLogic\DataSheets\DataSheet;
use exface\Core\CommonLogic\DataTransaction;
use exface\Core\CommonLogic\Model\MetaObject;
use exface\Core\CommonLogic\Model\Model;
use exface\Core\CommonLogic\Workbench;
use exface\Core\Events\DataSheet\OnCreateDataEvent;
use exface\Core\Events\DataSheet\OnDeleteDataEvent;
use exface\Core\Events\DataSheet\OnReadDataEvent;
use exface\Core\Events\DataSheet\OnUpdateDataEvent;
use exface\Core\Interfaces\Events\CrudPerformedEventInterface;
use exface\Core\Interfaces\Log\LoggerInterface;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Covers scoped CRUD observation without database access or a mocked Workbench.
 */
final class CrudCounterTest extends TestCase
{
    /**
     * Tracks all writes, including deletes, but excludes reads and known zero-row writes.
     */
    public function testAllObjectsAreDiscoveredAndDeduplicatedAcrossScopes() : void
    {
        $workbench = new Workbench(['SERVER.INSTALLATION_NAME' => 'crud-counter-test']);
        $first = $this->createSheet($workbench, 'FIRST');
        $second = $this->createSheet($workbench, 'SECOND');
        $untouched = $this->createSheet($workbench, 'UNTOUCHED');
        $transaction = new DataTransaction(new DataManager($workbench));
        $counter = new CrudCounter($workbench);
        try {
            $counter->start([], true, [], true);
            $workbench->eventManager()->dispatch(new OnReadDataEvent($untouched, null, 0, 5));
            $workbench->eventManager()->dispatch(new OnUpdateDataEvent($untouched, $transaction, 0));
            $workbench->eventManager()->dispatch(new OnCreateDataEvent($first, $transaction, 2));
            $workbench->eventManager()->dispatch(new OnUpdateDataEvent($first, $transaction, null));
            $counter->stop();
            $workbench->eventManager()->dispatch(new OnDeleteDataEvent($untouched, $transaction, 4));
            $counter->start([], false, [], true);
            $workbench->eventManager()->dispatch(new OnDeleteDataEvent($second, $transaction, 3));
        } finally {
            $counter->stop();
        }
        self::assertSame([$first->getMetaObject(), $second->getMetaObject()], $counter->getChangedObjects());
        self::assertSame(5, $counter->getWrites());
        self::assertSame(3, $counter->getDeletes());
        self::assertSame(5, $counter->getReads());
        $counter->reset();
        self::assertSame([], $counter->getChangedObjects());
        self::assertNull($counter->getWrites());
    }

    /**
     * Preserves explicit object filtering and excludes all write types when COUNT_WRITES is skipped.
     */
    public function testObjectFilteringAndWriteExclusionsRemainExplicit() : void
    {
        $workbench = new Workbench(['SERVER.INSTALLATION_NAME' => 'crud-counter-filter-test']);
        $sheet = $this->createSheet($workbench, 'SELECTED');
        $transaction = new DataTransaction(new DataManager($workbench));
        $counter = new CrudCounter($workbench);
        try {
            $counter->start([]);
            $workbench->eventManager()->dispatch(new OnDeleteDataEvent($sheet, $transaction, 1));
            self::assertSame([], $counter->getChangedObjects());
            $counter->start([$sheet->getMetaObject()]);
            $workbench->eventManager()->dispatch(new OnDeleteDataEvent($sheet, $transaction, 1));
            self::assertSame([$sheet->getMetaObject()], $counter->getChangedObjects());
            $counter->start([], true, [CrudCounter::COUNT_WRITES], true);
            $workbench->eventManager()->dispatch(new OnCreateDataEvent($sheet, $transaction, 1));
            $workbench->eventManager()->dispatch(new OnUpdateDataEvent($sheet, $transaction, 1));
            $workbench->eventManager()->dispatch(new OnDeleteDataEvent($sheet, $transaction, 1));
            self::assertSame([], $counter->getChangedObjects());
            self::assertNull($counter->getWrites());
        } finally {
            $counter->stop();
        }
    }

    /**
     * Logs listener failures while allowing the remaining event listeners to run.
     */
    public function testTrackingFailureDoesNotInterruptDataEvents() : void
    {
        $workbench = new Workbench(['SERVER.INSTALLATION_NAME' => 'crud-counter-error-test']);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('logException')->with(self::callback(
            static fn (\Throwable $error) : bool => str_contains($error->getMessage(), 'Broken observer')
        ));
        (new ReflectionProperty(Workbench::class, 'logger'))->setValue($workbench, $logger);
        $counter = new class($workbench) extends CrudCounter {
            /**
             * {@inheritDoc}
             * @see CrudCounter::createPerformed()
             */
            public function createPerformed(CrudPerformedEventInterface $event) : void
            {
                throw new \RuntimeException('Broken observer');
            }
        };
        $event = new OnCreateDataEvent(
            $this->createSheet($workbench, 'FIRST'),
            new DataTransaction(new DataManager($workbench)),
            1
        );
        $received = false;
        $listener = static function () use (&$received) : void {
            $received = true;
        };
        try {
            $counter->start([], true, [], true);
            $workbench->eventManager()->addListener(OnCreateDataEvent::getEventName(), $listener);
            $workbench->eventManager()->dispatch($event);
        } finally {
            $counter->stop();
            $workbench->eventManager()->removeListener(OnCreateDataEvent::getEventName(), $listener);
        }
        self::assertTrue($received);
        self::assertSame([], $workbench->eventManager()->getListeners(OnCreateDataEvent::getEventName()));
    }

    /**
     * Creates a real in-memory object and DataSheet.
     */
    private function createSheet(Workbench $workbench, string $alias) : DataSheet
    {
        $object = new MetaObject(new Model($workbench));
        $object->setAlias($alias);
        $object->setNamespace('test.App');
        $object->setId($alias);
        return new DataSheet($object);
    }
}
