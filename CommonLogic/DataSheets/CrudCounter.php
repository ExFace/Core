<?php

namespace exface\Core\CommonLogic\DataSheets;

use exface\Core\Events\DataSheet\OnBeforeCreateDataEvent;
use exface\Core\Events\DataSheet\OnBeforeDeleteDataEvent;
use exface\Core\Events\DataSheet\OnBeforeReadDataEvent;
use exface\Core\Events\DataSheet\OnBeforeUpdateDataEvent;
use exface\Core\Events\DataSheet\OnCreateDataEvent;
use exface\Core\Events\DataSheet\OnDeleteDataEvent;
use exface\Core\Events\DataSheet\OnReadDataEvent;
use exface\Core\Events\DataSheet\OnUpdateDataEvent;
use exface\Core\Exceptions\InternalError;
use exface\Core\Interfaces\Events\CrudPerformedEventInterface;
use exface\Core\Interfaces\Events\DataSheetEventInterface;
use exface\Core\Interfaces\Model\MetaObjectInterface;
use exface\Core\Interfaces\WorkbenchDependantInterface;
use exface\Core\Interfaces\WorkbenchInterface;

/**
 * Counts affected rows and collects changed objects within a scoped series of DataSheet operations.
 *
 * ## Tracking a known set of objects
 *
 * Call `start([$object])` and add further objects with `addObject()`. An empty object list tracks
 * nothing by default. Counters remain NULL until an operation supplies a known affected-row count;
 * `getWrites()` includes creates, updates and deletes. Reads do not mark objects as changed.
 *
 * ## Discovering all changed objects
 *
 * Use the explicit fourth argument of `start()` to observe all objects, including cascading writes
 * performed by behaviors. `getChangedObjects()` returns each changed object once, in first-seen order.
 * Known zero-row writes are excluded; unknown row counts are included conservatively.
 *
 * ```php
 * $counter = new CrudCounter($workbench);
 * try {
 *     $counter->start([], true, [CrudCounter::COUNT_READS], true);
 *     // Perform the operations to observe.
 * } finally {
 *     $counter->stop();
 * }
 * $changedObjects = $counter->getChangedObjects();
 * ```
 *
 * ## Lifecycle and limitations
 *
 * Always call `stop()` in `finally`: listeners otherwise remain active outside the intended scope.
 * Stop preserves results; `start(..., false)` resumes accumulation, while reset clears counters,
 * changed objects, object selection and operation exclusions. Track-all mode is selected on each start.
 * Repeated starts do not duplicate listeners, but they are not nested scopes: only the outermost caller
 * should stop tracking. Listener errors are logged without interrupting the observed operation.
 *
 * CRUD events occur before transaction commit. This counter does not track commits or rollbacks:
 * its results describe observed operations, not guaranteed persisted changes. Remote operations that
 * do not use local DataSheets cannot be observed.
 *
 * Maximum depth is measured separately per object using before/after CRUD events. `-1` means unlimited,
 * `0` excludes all operations, and positive values include operations up to that nesting depth.
 * Operations that throw without an after-event can leave depth unbalanced until `stop()`; use unlimited
 * depth when discovering changes across failure paths. Skipped operations are excluded from both counts
 * and changed objects; `COUNT_WRITES` skips creates, updates and deletes.
 * 
 * @see CrudPerformedEventInterface
 */
class CrudCounter implements WorkbenchDependantInterface
{
    public const COUNT_WRITES = 'writes';
    public const COUNT_CREATES = 'creates';
    public const COUNT_READS = 'reads';
    public const COUNT_UPDATES = 'updates';
    public const COUNT_DELETES = 'deletes';
    
    private int $maximumDepth = -1;
    private array $listeners = [];
    private array $objects = [];
    private array $currentDepth = [];
    private array $operationsToSkip = [];
    private array $eventToCounter;
    private bool $trackAllObjects = false;
    private bool $tracking = false;
    /** @var array<string, MetaObjectInterface> */
    private array $changedObjects = [];

    private WorkbenchInterface $workbench;
    protected ?int $writes = null;
    protected ?int $creates = null;
    protected ?int $reads = null;
    protected ?int $updates = null;
    protected ?int $deletes = null;

    /**
     * @param WorkbenchInterface $workbench
     * @param int                $maximumDepth
     * Since any CRUD operation may cascade into any number of additional CRUD operations,
     * the resulting count might not reflect what you wanted to know. To avoid this,
     * you should specify a meaningful maximum depth. Any CRUD operation that occurs deeper
     * than this limit will not be counted.
     * 
     * - `-1`: Infinite depth. All CRUD operations will be counted.
     * - `0`: No operations will be counted.
     * - `1+`: All operations up to and including the specified depth will be counted.
     * 
     * **Example**: You set the depth at `2`.
     * Then, a CREATE operation causes an UPDATE, which in turn requires a READ. The counter would register +1 CREATE and
     * +1 UPDATE, ignoring the READ, because it is 3 levels deep.
     */
    public function __construct(WorkbenchInterface $workbench, int $maximumDepth = -1)
    {
        $this->workbench = $workbench;
        $this->maximumDepth = $maximumDepth;

        $this->eventToCounter = [
            OnCreateDataEvent::getEventName() => self::COUNT_CREATES,
            OnReadDataEvent::getEventName() => self::COUNT_READS,
            OnUpdateDataEvent::getEventName() => self::COUNT_UPDATES,
            OnDeleteDataEvent::getEventName() => self::COUNT_DELETES
        ];
    }

    /**
     * Starts counting all CRUD (Create, Read, Update, Delete) operations for all specified objects
     * until `stop()` is called.
     * 
     * You can add additional objects to track at any time with `addObject($object)`.
     * 
     * @param array $objects
     * The objects for which you would like to count. Any events that do not relate to one of these
     * objects will be ignored.
     * @param bool  $reset
     * If TRUE all counters and objects will be reset. If you want to continue your last count, set this value to
     *     FALSE. 
     * @param array $operationsToSkip
     * Operations contained in this array will be ignored, when counting.
     * @param bool $trackAllObjects
     * If TRUE, observe every object instead of only the explicitly registered objects.
     * @return $this
     * 
     * @see CrudCounter::stop()
     * @see CrudPerformedEventInterface
     */
    public function start(array $objects, bool $reset = true, array $operationsToSkip = [], bool $trackAllObjects = false) : CrudCounter
    {
        if($reset) {
            $this->reset();
        }
        $this->trackAllObjects = $trackAllObjects;
        $this->tracking = true;

        foreach ($objects as $object) {
            $this->addObject($object);
        }

        $this->setOperationsToSkip(array_merge($this->operationsToSkip, $operationsToSkip));

        $this->addListener(OnBeforeCreateDataEvent::getEventName(), 'crudStarted');
        $this->addListener(OnBeforeReadDataEvent::getEventName(), 'crudStarted');
        $this->addListener(OnBeforeUpdateDataEvent::getEventName(), 'crudStarted');
        $this->addListener(OnBeforeDeleteDataEvent::getEventName(), 'crudStarted');

        $this->addListener(OnCreateDataEvent::getEventName(), 'createPerformed');
        $this->addListener(OnReadDataEvent::getEventName(), 'readPerformed');
        $this->addListener(OnUpdateDataEvent::getEventName(), 'updatePerformed');
        $this->addListener(OnDeleteDataEvent::getEventName(), 'deletePerformed');

        return $this;
    }

    /**
     * Stop counting.
     *
     * @return $this
     */
    public function stop() : CrudCounter
    {
        $this->tracking = false;
        foreach ($this->listeners as $event => $listener) {
            try {
                $this->removeListener($event);
            } catch (\Throwable $error) {
                $this->logTrackingError($error);
            }
        }

        foreach ($this->currentDepth as $key => $data) {
            $this->currentDepth[$key] = 0;
        }

        return $this;
    }

    /**
     * Stops the counter and resets all tracked variables to their default (usually `null`).
     *
     * @return void
     */
    public function reset() : void
    {
        $this->stop();

        $this->writes = null;
        $this->creates = null;
        $this->reads = null;
        $this->updates = null;
        $this->deletes = null;

        $this->objects = [];
        $this->currentDepth = [];
        $this->operationsToSkip = [];
        $this->trackAllObjects = false;
        $this->changedObjects = [];
    }

    /**
     * @param string $eventName
     * @param string $functionName
     * @return void
     */
    protected function addListener(string $eventName, string $functionName) : void
    {
        if(key_exists($eventName, $this->listeners)) {
            return;
        }

        $listener = function (DataSheetEventInterface $event) use ($functionName) : void {
            if (!$this->tracking) {
                return;
            }
            try {
                $this->{$functionName}($event);
            } catch (\Throwable $error) {
                $this->logTrackingError($error);
            }
        };
        $this->getWorkbench()->eventManager()->addListener(
            $eventName,
            $listener
        );

        $this->listeners[$eventName] = $listener;
    }

    /**
     * @param string $eventName
     * @return void
     */
    protected function removeListener(string $eventName) : void
    {
        if(!key_exists($eventName, $this->listeners)) {
            return;
        }

        $listener = $this->listeners[$eventName];
        $this->getWorkbench()->eventManager()->removeListener(
            $eventName,
            $listener
        );

        unset($this->listeners[$eventName]);
    }

    /**
     * Logs optional instrumentation failures without letting a failed logger interrupt data operations.
     *
     * @param \Throwable $error
     * @return void
     */
    private function logTrackingError(\Throwable $error) : void
    {
        try {
            $this->getWorkbench()->getLogger()->logException(
                new InternalError('Could not track DataSheet CRUD operations: ' . $error->getMessage(), null, $error)
            );
        } catch (\Throwable $loggingError) {
            error_log('CrudCounter: ' . $error->getMessage() . '; logging failed: ' . $loggingError->getMessage());
        }
    }

    /**
     * Returns deduplicated objects with observed writes, excluding known zero-row and skipped operations.
     *
     * @return MetaObjectInterface[]
     */
    public function getChangedObjects() : array
    {
        return array_values($this->changedObjects);
    }

    /**
     * Add another object to be tracked. 
     * 
     * The object will not be added a second time if it is already being tracked.
     * 
     * @param MetaObjectInterface $object
     * @return $this
     */
    public function addObject(MetaObjectInterface $object) : CrudCounter
    {
        $objectAlias = $object->getAliasWithNamespace();

        if(key_exists($objectAlias, $this->objects)) {
            return $this;
        }

        $this->objects[$objectAlias] = $object;
        $this->currentDepth[$objectAlias] = 0;

        return $this;
    }

    /**
     * Remove an object from being tracked.
     *
     * @param MetaObjectInterface $object
     * @return $this
     */
    public function removeObject(MetaObjectInterface $object) : CrudCounter
    {
        $objectAlias = $object->getAliasWithNamespace();

        unset($this->objects[$objectAlias]);
        $this->currentDepth[$objectAlias] = 0;

        return $this;
    }

    /**
     * Event hook.
     *
     * @param DataSheetEventInterface $event
     * @return void
     */
    public function crudStarted(DataSheetEventInterface $event) : void
    {
        $object = $event->getDataSheet()->getMetaObject();
        if(!$this->appliesToObject($object)) {
            return;
        }

        $objectAlias = $object->getAliasWithNamespace();

        if(key_exists($objectAlias, $this->currentDepth)) {
            $this->currentDepth[$objectAlias] += 1;
        } else {
            $this->currentDepth[$objectAlias] = 1;
        }
    }

    /**
     * Finalize a CRUD operation, by checking whether its in tracking range and updating the current
     * depth afterward.
     *
     * NOTE: This function always reduces the depth counter for the specified object by 1 (to a minimum of 0).
     *
     * @param MetaObjectInterface     $object
     * @param DataSheetEventInterface $event
     * @return bool
     */
    protected function finalizeOperation(MetaObjectInterface $object, DataSheetEventInterface $event) : bool
    {
        $objectAlias = $object->getAliasWithNamespace();

        $inRange = $this->inTrackingRange($objectAlias);
        $this->currentDepth[$objectAlias] = Max(0, ($this->currentDepth[$objectAlias] ?? 0) - 1);

        $counter = $this->eventToCounter[$event::getEventName()];
        $skipOperation = in_array($counter, $this->operationsToSkip);

        if (!$inRange || $skipOperation) {
            return false;
        }
        if ($counter !== self::COUNT_READS && $event instanceof CrudPerformedEventInterface) {
            $affectedRows = $event->getAffectedRowsCount();
            if ($affectedRows === null || $affectedRows > 0) {
                $this->changedObjects[$objectAlias] = $object;
            }
        }

        return true;
    }

    /**
     * Event hook.
     *
     * @param CrudPerformedEventInterface $event
     * @return void
     *
     * @see OnCreateDataEvent
     */
    public function createPerformed(CrudPerformedEventInterface $event) : void
    {
        $object = $event->getDataSheet()->getMetaObject();
        if(!$this->appliesToObject($object)) {
            return;
        }

        if(!$this->finalizeOperation($object, $event)) {
            return;
        }

        $this->addValueToCounter($event->getAffectedRowsCount(), self::COUNT_CREATES);
        $this->addValueToCounter($event->getAffectedRowsCount(), self::COUNT_WRITES);
    }

    /**
     * Event hook.
     *
     * @param CrudPerformedEventInterface $event
     * @return void
     *
     * @see OnReadDataEvent
     */
    public function readPerformed(CrudPerformedEventInterface $event) : void
    {
        $object = $event->getDataSheet()->getMetaObject();
        if(!$this->appliesToObject($object)) {
            return;
        }

        if(!$this->finalizeOperation($object, $event)) {
            return;
        }

        $this->addValueToCounter($event->getAffectedRowsCount(), self::COUNT_READS);
    }

    /**
     * Event hook.
     *
     * @param CrudPerformedEventInterface $event
     * @return void
     *
     * @see OnUpdateDataEvent
     */
    public function updatePerformed(CrudPerformedEventInterface $event) : void
    {
        $object = $event->getDataSheet()->getMetaObject();
        if(!$this->appliesToObject($object)) {
            return;
        }

        if(!$this->finalizeOperation($object, $event)) {
            return;
        }

        $this->addValueToCounter($event->getAffectedRowsCount(), self::COUNT_UPDATES);
        $this->addValueToCounter($event->getAffectedRowsCount(), self::COUNT_WRITES);
    }

    /**
     * Event hook.
     *
     * @param CrudPerformedEventInterface $event
     * @return void
     *
     * @see OnDeleteDataEvent
     */
    public function deletePerformed(CrudPerformedEventInterface $event) : void
    {
        $object = $event->getDataSheet()->getMetaObject();
        if(!$this->appliesToObject($object)) {
            return;
        }

        if(!$this->finalizeOperation($object, $event)) {
            return;
        }

        $this->addValueToCounter($event->getAffectedRowsCount(), self::COUNT_DELETES);
        $this->addValueToCounter($event->getAffectedRowsCount(), self::COUNT_WRITES);
    }

    /**
     * Check, whether this counter applies to a given object.
     *
     * @param MetaObjectInterface $objectToCheck
     * @return bool
     */
    public function appliesToObject(MetaObjectInterface $objectToCheck) : bool
    {
        if ($this->trackAllObjects) {
            return true;
        }
        foreach ($this->objects as $object) {
            if($object->isExactly($objectToCheck)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check, whether a given object is still in tracking range, i.e. if the corresponding event
     * cascade os no deeper than the maximum depth of this instance.
     *
     * @param string $objectAlias
     * @return bool
     *
     * @see CrudCounter::getMaximumDepth()
     */
    public function inTrackingRange(string $objectAlias) : bool
    {
        if($this->maximumDepth < 0) {
            return true;
        }

        return ($this->currentDepth[$objectAlias] ?? 0) <= $this->maximumDepth;
    }

    /**
     * Add a value to one of the tracked counters.
     *
     * @param int|null $value
     * @param string   $counter
     * The counter you wish to modify. Use one of the `COUNT_` constants, such as `COUNT_WRITES`
     * @return void
     */
    public function addValueToCounter(?int $value, string $counter) : void
    {
        if($value === null || !property_exists($this, $counter)) {
            return;
        }

        if($this->{$counter} === null) {
            $this->{$counter} = $value;
        } else {
            $this->{$counter} += $value;
        }
    }

    /**
     * Get the number of WRITES since the last reset.
     *
     * Returns NULL if the number is unknown.
     *
     * @return int|null
     */
    public function getWrites() : ?int
    {
        return $this->writes;
    }

    /**
     * Get the number of CREATES since the last reset.
     *
     * Returns NULL if the number is unknown.
     *
     * @return int|null
     */
    public function getCreates() : ?int
    {
        return $this->creates;
    }

    /**
     * Get the number of READS since the last reset.
     *
     * Returns NULL if the number is unknown.
     *
     * @return int|null
     */
    public function getReads() : ?int
    {
        return $this->reads;
    }

    /**
     * Get the number of UPDATES since the last reset.
     *
     * Returns NULL if the number is unknown.
     *
     * @return int|null
     */
    public function getUpdates() : ?int
    {
        return $this->updates;
    }

    /**
     * Get the number of DELETES since the last reset.
     *
     * Returns NULL if the number is unknown.
     *
     * @return int|null
     */
    public function getDeletes() : ?int
    {
        return $this->deletes;
    }

    /**
     * @inheritdoc
     * @see WorkbenchDependantInterface::getWorkbench()
     */
    public function getWorkbench() : WorkbenchInterface
    {
        return $this->workbench;
    }

    /**
     * Set the maximum depth of this instance.
     *
     * Since any CRUD operation may cascade into any number of additional CRUD operations,
     * the resulting count might not reflect what you wanted to know. To avoid this,
     * you should specify a meaningful maximum depth. Any CRUD operation that occurs deeper
     * than this limit will not be counted.
     *
     * - `-1`: Infinite depth. All CRUD operations will be counted.
     * - `0`: No operations will be counted.
     * - `1+`: All operations up to and including the specified depth will be counted.
     *
     * **Example**: You set the depth at `2`.
     * Then, a CREATE operation causes an UPDATE, which in turn requires a READ. The counter would register +1 CREATE
     * and
     * +1 UPDATE, ignoring the READ, because it is 3 levels deep.
     *
     * @param int $value
     * @return $this
     */
    public function setMaximumDepth(int $value) : CrudCounter
    {
        $this->maximumDepth = $value;
        return $this;
    }

    /**
     * @return int
     */
    public function getMaximumDepth() : int
    {
        return $this->maximumDepth;
    }

    /**
     * Define which operations should be skipped when counting.
     *
     * @param array $operationsToSkip
     * @return $this
     */
    public function setOperationsToSkip(array $operationsToSkip) : CrudCounter
    {
        if(in_array(self::COUNT_WRITES, $operationsToSkip)) {
            $operationsToSkip[] = self::COUNT_CREATES;
            $operationsToSkip[] = self::COUNT_UPDATES;
            $operationsToSkip[] = self::COUNT_DELETES;
        }

        $this->operationsToSkip = array_unique($operationsToSkip);

        return $this;
    }

    /**
     * @return array
     */
    public function getOperationsToSkip() : array
    {
        return $this->operationsToSkip;
    }
}