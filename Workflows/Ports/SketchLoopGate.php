<?php
namespace exface\Core\Workflows\Ports;

use exface\Core\CommonLogic\UxonObject;

/**
 * A gate of a loop - like any other gate, but out-gates also define, what they do with the results of the iterations.
 * 
 * The purpose of a loop gate depends on its direction and `collector`:
 * 
 * - **Start** - every in-gate. Connect the previous step of the workflow to it from the outside and draw edges
 * from it to the first nodes inside the loop. They receive the current item in every iteration.
 * - **Collector** - every out-gate. Draw edges from the last nodes inside the loop to it. It aggregates the 
 * results of all iterations as defined in its `collector` and passes them on to the next step outside the loop.
 * - **Failure** - an out-gate with `collector` = `failures`. It collects the iterations, that failed. Errors 
 * inside the loop lead here automatically. Draw edges from nodes inside the loop to it to mark an iteration 
 * as failed explicitly.
 * 
 * ## Collectors
 * 
 * | Collector | Icon | Result of the gate | Result for zero iterations |
 * | --------- | ---- | ------------------ | -------------------------- |
 * | `last_value` (default) | `step-forward` | the result of the last iteration | `null` |
 * | `count` | `hashtag` | the number of iterations | `0` |
 * | `collect_rows` | `list` | the data rows of all iterations | empty data |
 * | `combine_json` | `code` | all JSON results as one JSON | `null` |
 * | `failures` | `exclamation-triangle` | the failed iterations | empty data |
 * 
 * The result for zero iterations can be changed via `value_if_empty`. The icon inside the gate depends
 * on its purpose: a play icon for starts and the icon of the collector for out-gates. Set `icon` to use 
 * a different one.
 * 
 * Like all sketch prototypes, loop gates are sketches: unknown collectors are kept and shown with a cog icon.
 * 
 * ## Example
 * 
 * ```json
 * {
 *     "alias": "count",
 *     "name": "Count",
 *     "direction": "out",
 *     "position": "right",
 *     "collector": "count",
 *     "value_if_empty": 0
 * }
 *  
 * ```
 * 
 * @author Andrej Kabachnik
 *
 */
class SketchLoopGate extends SketchGate
{
    const COLLECTOR_LAST_VALUE = 'last_value';
    
    const COLLECTOR_FAILURES = 'failures';
    
    const ICON_START = 'play';
    
    const ICON_UNKNOWN_COLLECTOR = 'cog';
    
    /**
     * Known collectors with their caption, icon and result for zero iterations
     */
    const COLLECTORS = [
        'last_value' => ['name' => 'Last value', 'icon' => 'step-forward', 'value_if_empty' => null],
        'count' => ['name' => 'Count', 'icon' => 'hashtag', 'value_if_empty' => 0],
        'collect_rows' => ['name' => 'Collect rows', 'icon' => 'list', 'value_if_empty' => []],
        'combine_json' => ['name' => 'Combine JSON', 'icon' => 'code', 'value_if_empty' => null],
        'failures' => ['name' => 'Failed iterations', 'icon' => 'exclamation-triangle', 'value_if_empty' => []]
    ];
    
    private ?string $collector = null;
    
    private bool $hasValueIfEmpty = false;
    
    private $valueIfEmpty = null;
    
    /**
     * Returns the collector of an out-gate (`last_value` by default) or NULL for in-gates
     * 
     * @return string|NULL
     */
    public function getCollector() : ?string
    {
        if ($this->isIn()) {
            return null;
        }
        return $this->collector ?? self::COLLECTOR_LAST_VALUE;
    }
    
    /**
     * What to do with the results of the iterations - only for out-gates
     * 
     * - `last_value` (default) - pass on the result of the last iteration
     * - `count` - the number of iterations
     * - `collect_rows` - the data rows of all iterations
     * - `combine_json` - all JSON results combined to one JSON
     * - `failures` - the failed iterations. Errors inside the loop lead to this gate automatically.
     * 
     * @uxon-property collector
     * @uxon-type [last_value,count,collect_rows,combine_json,failures]
     * @uxon-default last_value
     * 
     * @param string|NULL $value
     * @return SketchLoopGate
     */
    protected function setCollector(?string $value) : SketchLoopGate
    {
        $this->collector = ($value === '' ? null : $value);
        return $this;
    }
    
    /**
     * Returns TRUE if this gate collects failed iterations
     * 
     * @return bool
     */
    public function isFailureGate() : bool
    {
        return $this->getCollector() === self::COLLECTOR_FAILURES;
    }
    
    /**
     * Returns the human-readable name of the collector or NULL for in-gates
     * 
     * @return string|NULL
     */
    public function getCollectorName() : ?string
    {
        $collector = $this->getCollector();
        if ($collector === null) {
            return null;
        }
        return self::COLLECTORS[$collector]['name'] ?? $collector;
    }
    
    /**
     * Returns the result of the gate if the loop had no iterations - NULL for in-gates
     * 
     * @return mixed
     */
    public function getValueIfEmpty()
    {
        if ($this->hasValueIfEmpty) {
            return $this->valueIfEmpty;
        }
        $collector = $this->getCollector();
        return $collector === null ? null : (self::COLLECTORS[$collector]['value_if_empty'] ?? null);
    }
    
    /**
     * Result of this out-gate if the loop had no iterations - each collector has its own default
     * 
     * Any JSON value is allowed: e.g. `0`, `null`, `[]` or a string.
     * 
     * @uxon-property value_if_empty
     * @uxon-type string
     * 
     * @param mixed $value
     * @return SketchLoopGate
     */
    protected function setValueIfEmpty($value) : SketchLoopGate
    {
        $this->valueIfEmpty = $value instanceof UxonObject ? $value->toArray() : $value;
        $this->hasValueIfEmpty = true;
        return $this;
    }
    
    /**
     * Returns the icon to show inside the gate: the configured `icon` or one depending on its purpose
     * 
     * @return string
     */
    public function getIconForPurpose() : string
    {
        if (null !== $icon = $this->getIcon()) {
            return $icon;
        }
        if ($this->isIn()) {
            return self::ICON_START;
        }
        return self::COLLECTORS[$this->getCollector()]['icon'] ?? self::ICON_UNKNOWN_COLLECTOR;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Workflows\Ports\SketchGate::exportUxonObject()
     */
    public function exportUxonObject()
    {
        $uxon = parent::exportUxonObject();
        if ($this->collector !== null) {
            $uxon->setProperty('collector', $this->collector);
        }
        if ($this->hasValueIfEmpty) {
            $uxon->setProperty('value_if_empty', $this->valueIfEmpty);
        }
        return $uxon;
    }
}
