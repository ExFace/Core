<?php
namespace exface\Core\Workflows\Nodes;

use exface\Core\CommonLogic\Model\Behaviors\StateMachineState;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\CommonLogic\Workflows\AbstractGraphNode;
use exface\Core\DataTypes\NodeShapeDataType;
use exface\Core\Exceptions\Workflows\NodeGraphValidationError;
use exface\Core\Interfaces\Workflows\GraphPortInterface;
use exface\Core\Workflows\Implications\CommunicationImplication;
use exface\Core\Workflows\Implications\LockImplication;
use exface\Core\Workflows\Ports\GenericPort;

/**
 * A state of a `StateMachineBehavior` shown as a node - its transitions are the edges leading away from it.
 * 
 * The node wraps the configuration of a single state of the behavior (`state`). Its name, description, color 
 * and icon are taken from that configuration. Start and end states are pointed like start and end nodes of 
 * workflows, all other states are plain rectangles - in contrast to the rounded steps of workflows.
 * 
 * Implications show, what happens in the state: every notification is a `CommunicationImplication` and 
 * disabled editing or deleting as well as read-only attributes are summarized in a `LockImplication`.
 * 
 * Each state node has one in-port `in` on the left and an out-port for every transition on the right - 
 * `to_<target_state_id>`. Thus, transitions leave the state separately and are easy to tell apart. Transitions 
 * are edges from these out-ports to the `in` of the target state.
 * 
 * State nodes are created by the `StateMachineBehaviorGraph` - they are not meant to be added manually.
 * 
 * @author Andrej Kabachnik
 *
 */
class StateMachineStateNode extends AbstractGraphNode
{
    /**
     * Read-only properties exported for the NodeEditor - they are ignored when importing UXON
     */
    const READ_ONLY_PROPERTIES = [...AbstractGraphNode::READ_ONLY_PROPERTIES, 'shape', 'color', 'icon', 'icon_set', 'ports', 'hide_port_labels'];
    
    const PORT_IN = 'in';
    
    const PORT_OUT_PREFIX = 'to_';
    
    const ICON_DEFAULT = 'circle-o';
    
    private ?string $stateId = null;
    
    private ?UxonObject $state = null;
    
    private bool $startState = false;
    
    private ?array $ports = null;
    
    private ?array $implications = null;
    
    /**
     * Returns the id of the state - the value of the state attribute
     * 
     * @return string
     */
    public function getStateId() : string
    {
        if ($this->stateId === null || $this->stateId === '') {
            throw new NodeGraphValidationError($this->getGraph(), 'State node "' . ($this->getAlias() ?? '') . '" has no state id!');
        }
        return $this->stateId;
    }
    
    /**
     * Id of the state - the value of the state attribute (e.g. `10`)
     * 
     * @uxon-property state_id
     * @uxon-type string
     * @uxon-required true
     * 
     * @param string|int $value
     * @return StateMachineStateNode
     */
    public function setStateId($value) : StateMachineStateNode
    {
        $this->stateId = (string) $value;
        return $this;
    }
    
    /**
     * Returns the UXON configuration of the state as defined in the `states` of the `StateMachineBehavior`
     * 
     * @return UxonObject
     */
    public function getStateUxon() : UxonObject
    {
        return $this->state ?? new UxonObject();
    }
    
    /**
     * Configuration of the state exactly as in the `states` of the `StateMachineBehavior`
     * 
     * @uxon-property state
     * @uxon-type \exface\Core\CommonLogic\Model\Behaviors\StateMachineState
     * @uxon-template {"name": ""}
     * 
     * @param UxonObject $value
     * @return StateMachineStateNode
     */
    public function setState(UxonObject $value) : StateMachineStateNode
    {
        $this->state = $value;
        $this->implications = null;
        $this->ports = null;
        return $this;
    }
    
    /**
     * Returns TRUE if objects can start their life in this state
     * 
     * @return bool
     */
    public function isStartState() : bool
    {
        return $this->startState;
    }
    
    /**
     * Marks the node as start state - set by the graph, which knows the `default_state` of the behavior
     * 
     * This is not a UXON property of the state - it is only part of the editor model.
     * 
     * @param bool $value
     * @return StateMachineStateNode
     */
    public function setIsStartState(bool $value) : StateMachineStateNode
    {
        $this->startState = $value;
        return $this;
    }
    
    /**
     * Returns TRUE if this is an end state of the state machine - explicitly or because it leads to no other state
     * 
     * Uses the same logic as `StateMachineState::isEndState()`.
     * 
     * @return bool
     */
    public function isEndState() : bool
    {
        $state = $this->getStateUxon();
        $flag = $state->getProperty('end_state');
        if (is_bool($flag)) {
            return $flag;
        }
        $transitions = $state->getProperty('transitions');
        return StateMachineState::isEndStateByTransitions($transitions instanceof UxonObject ? $transitions->toArray() : null, $this->getStateId());
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphNodeInterface::getTypeName()
     */
    public function getTypeName() : string
    {
        return $this->getWorkbench()->getCoreApp()->getTranslator()->translate('WORKFLOWS.STATE_MACHINE.STATE', [
            '%id%' => $this->stateId ?? ''
        ]);
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphNodeInterface::getIcon()
     */
    public function getIcon() : ?string
    {
        $icon = $this->getStateUxon()->getProperty('icon');
        return is_string($icon) && $icon !== '' ? $icon : self::ICON_DEFAULT;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphNodeInterface::getIconSet()
     */
    public function getIconSet() : ?string
    {
        $iconSet = $this->getStateUxon()->getProperty('icon_set');
        return is_string($iconSet) && $iconSet !== '' ? $iconSet : null;
    }
    
    /**
     * Returns the color of the state - may also be a semantic color like `~ERROR`
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphNodeInterface::getColor()
     */
    public function getColor() : ?string
    {
        $color = $this->getStateUxon()->getProperty('color');
        return is_string($color) && $color !== '' ? $color : null;
    }
    
    /**
     * Returns `start` or `end` for start and end states and `rect` for all others
     * 
     * @return string
     */
    public function getShape() : string
    {
        switch (true) {
            case $this->isStartState(): return NodeShapeDataType::START;
            case $this->isEndState(): return NodeShapeDataType::END;
        }
        return NodeShapeDataType::RECT;
    }
    
    /**
     * Returns the alias of the out-port for the transition to the given state
     * 
     * @param string $targetStateId
     * @return string
     */
    public static function getPortAliasForTransition(string $targetStateId) : string
    {
        return self::PORT_OUT_PREFIX . $targetStateId;
    }
    
    /**
     * Returns the transitions of the state as `[target_state_id => action_alias_or_name]` - see `parseTransitions()`
     * 
     * @return string[]
     */
    public function getTransitions() : array
    {
        return static::parseTransitions($this->getStateUxon(), $this->stateId ?? '');
    }
    
    /**
     * Returns the transitions of a state configuration as `[target_state_id => action_alias_or_name]`
     * 
     * Plain self-transitions (without action or name) are not included: they only allow to edit data in the
     * state and are no real transitions (like in the diagram of the behavior). Supports the legacy notation, 
     * where `transitions` is a plain list of target state ids. Returns an empty array if the state has no 
     * `transitions` at all (i.e. transitions to all states are allowed).
     * 
     * @param UxonObject $stateUxon
     * @param string $stateId
     * @return string[]
     */
    public static function parseTransitions(UxonObject $stateUxon, string $stateId) : array
    {
        $transitions = $stateUxon->getProperty('transitions');
        if (! $transitions instanceof UxonObject) {
            return [];
        }
        $result = [];
        foreach ($transitions->toArray() as $key => $value) {
            if ($transitions->isArray()) {
                $targetId = is_scalar($value) ? (string) $value : null;
                $value = '';
            } else {
                $targetId = (string) $key;
                $value = is_scalar($value) ? trim((string) $value) : '';
            }
            if ($targetId === null || ($targetId === $stateId && $value === '')) {
                continue;
            }
            $result[$targetId] = $value;
        }
        return $result;
    }
    
    /**
     * One in-port on the left and an out-port for every transition on the right
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphNodeInterface::getPorts()
     */
    public function getPorts() : array
    {
        if ($this->ports === null) {
            $this->ports = [
                new GenericPort($this, new UxonObject(['alias' => self::PORT_IN, 'direction' => GraphPortInterface::DIRECTION_IN, 'position' => GraphPortInterface::POSITION_LEFT]))
            ];
            foreach (array_keys($this->getTransitions()) as $targetId) {
                $this->ports[] = new GenericPort($this, new UxonObject([
                    'alias' => static::getPortAliasForTransition((string) $targetId), 
                    'direction' => GraphPortInterface::DIRECTION_OUT, 
                    'position' => GraphPortInterface::POSITION_RIGHT
                ]));
            }
        }
        return $this->ports;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphNodeInterface::isGroup()
     */
    public function isGroup() : bool
    {
        return false;
    }
    
    /**
     * Every notification of the state is a communication implication, all locks are summarized in a lock implication
     * 
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\Workflows\AbstractGraphNode::getImplications()
     */
    public function getImplications() : array
    {
        if ($this->implications === null) {
            $state = $this->getStateUxon();
            $implications = [];
            $notifications = $state->getProperty('notifications');
            if ($notifications instanceof UxonObject) {
                $i = 0;
                foreach ($notifications->getPropertiesAll() as $messageUxon) {
                    if ($messageUxon instanceof UxonObject) {
                        $i++;
                        $implications[] = CommunicationImplication::fromMessageUxon($this, 'notification_' . $i, $messageUxon);
                    }
                }
            }
            $readOnlyAttrs = $state->getProperty('disabled_attributes_aliases');
            $lock = LockImplication::fromRestrictions(
                $this, 
                $state->getProperty('disable_editing') === true, 
                $state->getProperty('disable_delete') === true,
                $readOnlyAttrs instanceof UxonObject ? array_values(array_filter($readOnlyAttrs->toArray(), 'is_scalar')) : []
            );
            if ($lock !== null) {
                $implications[] = $lock;
            }
            $this->implications = $implications;
        }
        return $this->implications;
    }
    
    /**
     * Exports the look and the ports of the state for the editor (read-only)
     * 
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\Workflows\AbstractGraphNode::exportUxonObject()
     */
    public function exportUxonObject()
    {
        $uxon = parent::exportUxonObject();
        if ($this->isStartState()) {
            $uxon->setProperty('is_start_state', true);
        }
        $uxon->setProperty('shape', $this->getShape());
        $uxon->setProperty('icon', $this->getIcon());
        if (null !== $iconSet = $this->getIconSet()) {
            $uxon->setProperty('icon_set', $iconSet);
        }
        if (null !== $color = $this->getColor()) {
            $uxon->setProperty('color', $color);
        }
        $ports = [];
        foreach ($this->getPorts() as $port) {
            $ports[] = $port->exportUxonObject()->toArray();
        }
        $uxon->setProperty('ports', $ports);
        // Transitions are labeled on the edges - the names of the out-ports would only repeat them
        $uxon->setProperty('hide_port_labels', true);
        return $uxon;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphNodeInterface::exportUxonConfig()
     */
    public function exportUxonConfig() : UxonObject
    {
        return new UxonObject([
            'state_id' => $this->stateId,
            'state' => $this->getStateUxon()->toArray()
        ]);
    }
}
