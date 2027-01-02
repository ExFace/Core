<?php
namespace exface\Core\Workflows;

use exface\Core\CommonLogic\Model\Behaviors\StateMachineState;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\CommonLogic\Workflows\AbstractBehaviorGraph;
use exface\Core\CommonLogic\Workflows\AbstractNodeGraph;
use exface\Core\CommonLogic\Workflows\GraphLayoutRules;
use exface\Core\Interfaces\Workflows\GraphEdgeInterface;
use exface\Core\Interfaces\Workflows\GraphLayoutRulesInterface;
use exface\Core\Interfaces\Workflows\GraphNodeInterface;
use exface\Core\Workflows\Edges\ActionEdge;
use exface\Core\Workflows\Edges\GenericEdge;
use exface\Core\Workflows\Nodes\StateMachineStateNode;

/**
 * Shows the states and transitions of a `StateMachineBehavior` as a graph and allows to edit them in the NodeEditor.
 * 
 * Every state of the behavior is a node (`StateMachineStateNode`), every transition is an edge leading from
 * its state to the target state:
 * 
 * - transitions bound to an action (e.g. `"50": "my.App.ApproveDialog"`) are `ActionEdge`s showing the name and
 * icon of the action. Double-click them to edit the action.
 * - named transitions without an action (e.g. `"50": "Set by the API"`) and plain transitions (`"50": ""`) are 
 * dashed, non-editable `GenericEdge`s. They are part of the state configuration and cannot be edited separately.
 * - states without `transitions` allow transitions to any state - they have no edges (like in the diagram of
 * the behavior).
 * 
 * Start states (the `default_state` or those with `start_state`) and end states are pointed like start and 
 * end nodes of workflows. Notifications and locks of states are shown as implications.
 * 
 * ## Editing
 * 
 * Double-click a state to edit its configuration. Transitions are edited there too - the edges change as soon 
 * as the state is applied. Use the graph properties (the regular behavior editor) to edit the whole behavior
 * configuration - including the states. States 
 * cannot be added or removed in the graph - add them to the behavior configuration instead.
 * 
 * Everything is saved in the configuration of the behavior. The positions of the states and the routes of the
 * transitions are saved in the property `_diagram` of the behavior.
 * 
 * @author Andrej Kabachnik
 *
 */
class StateMachineBehaviorGraph extends AbstractBehaviorGraph
{
    const CONFIG_PROPERTY_STATES = 'states';
    
    const CONFIG_PROPERTY_DEFAULT_STATE = 'default_state';
    
    /**
     * Start states on the very left, end states on the very right and edges kept apart from each other
     * 
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\Workflows\AbstractNodeGraph::getLayoutRules()
     */
    public function getLayoutRules() : GraphLayoutRulesInterface
    {
        return new GraphLayoutRules(new UxonObject([
            'direction' => GraphLayoutRulesInterface::DIRECTION_LEFT_TO_RIGHT,
            'start_nodes_first' => true,
            'end_nodes_last' => true,
            'port_order' => GraphLayoutRulesInterface::PORT_ORDER_BY_POSITION,
            'avoid_edge_overlaps' => true
        ]));
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\Workflows\AbstractBehaviorGraph::getGraphOwnedConfigProperties()
     */
    protected function getGraphOwnedConfigProperties() : array
    {
        return [self::CONFIG_PROPERTY_STATES];
    }
    
    /**
     * Builds a node for every state and an edge for every transition
     * 
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\Workflows\AbstractBehaviorGraph::buildGraphUxon()
     */
    protected function buildGraphUxon(UxonObject $behaviorConfig, UxonObject $previousGraph) : UxonObject
    {
        $previous = static::indexPreviousGraph($previousGraph);
        $states = $behaviorConfig->getProperty(self::CONFIG_PROPERTY_STATES);
        $states = $states instanceof UxonObject ? $states->getPropertiesAll() : [];
        $aliases = static::buildNodeAliases(array_keys($states));
        $defaultState = $behaviorConfig->getProperty(self::CONFIG_PROPERTY_DEFAULT_STATE);
        $defaultState = ($defaultState === null || $defaultState === '') ? (empty($states) ? null : (string) array_key_first($states)) : (string) $defaultState;
        
        $nodes = [];
        $edges = [];
        $actionTransitions = [];
        foreach ($states as $stateId => $stateUxon) {
            $stateId = (string) $stateId;
            $stateUxon = $stateUxon instanceof UxonObject ? $stateUxon : new UxonObject();
            $alias = $aliases[$stateId];
            $startFlag = $stateUxon->getProperty('start_state');
            $node = [
                'class' => '\\' . StateMachineStateNode::class,
                'alias' => $alias,
                'name' => $this->evaluateStaticFormula($stateUxon->getProperty('name')) ?? $stateId,
                'state_id' => $stateId,
                'state' => $stateUxon->toArray(),
                'is_start_state' => $startFlag === null ? ($stateId === $defaultState) : ($startFlag === true)
            ];
            if (null !== $description = $this->evaluateStaticFormula($stateUxon->getProperty('description'))) {
                $node['description'] = $description;
            }
            $prevDiagram = $previous['nodes'][$alias]['diagram'] ?? null;
            if (is_array($prevDiagram) && ! empty($prevDiagram)) {
                $node['diagram'] = $prevDiagram;
            }
            $nodes[] = $node;
            
            foreach (StateMachineStateNode::parseTransitions($stateUxon, $stateId) as $targetId => $transition) {
                $targetId = (string) $targetId;
                // Transitions to unknown states cannot be drawn
                if (! array_key_exists($targetId, $aliases)) {
                    continue;
                }
                $fromPort = StateMachineStateNode::getPortAliasForTransition($targetId);
                $edgeProps = [
                    'from_node_alias' => $alias,
                    'from_port_alias' => $fromPort,
                    'to_node_alias' => $aliases[$targetId],
                    'to_port_alias' => StateMachineStateNode::PORT_IN
                ];
                $key = static::getEdgeKey($alias, $fromPort, $aliases[$targetId], StateMachineStateNode::PORT_IN);
                if (static::isActionAlias($transition)) {
                    $actionTransitions[$key] = array_merge($edgeProps, ['action_alias' => $transition]);
                    // Keep the order of transitions - the action edge will be put here later
                    $edges[$key] = null;
                    continue;
                }
                $edge = array_merge(['class' => '\\' . GenericEdge::class], $edgeProps, ['line' => GraphEdgeInterface::LINE_DASHED, 'editable' => false]);
                if ($transition !== '') {
                    $edge['name'] = $transition;
                }
                $prevDiagram = $previous['edges'][$key]['diagram'] ?? null;
                if (is_array($prevDiagram) && ! empty($prevDiagram)) {
                    $edge['diagram'] = $prevDiagram;
                }
                $edges[$key] = $edge;
            }
        }
        foreach ($this->buildActionEdgeUxons($actionTransitions, $previous['edges']) as $key => $edge) {
            $edges[$key] = $edge;
        }
        
        return new UxonObject([
            'nodes' => $nodes,
            'edges' => array_values(array_filter($edges))
        ]);
    }
    
    /**
     * Returns the `states` of the behavior built from the state nodes - applying renamed actions to the transitions
     * 
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\Workflows\AbstractBehaviorGraph::buildConfigFromGraph()
     */
    protected function buildConfigFromGraph() : UxonObject
    {
        // Actions renamed in the action editor must be renamed in all transitions using them
        $renames = [];
        foreach ($this->getEdges() as $edge) {
            if ($edge instanceof ActionEdge && $edge->isEditable() && null !== $renamed = static::findRenamedActionAlias($edge->getAttributes()->toArray())) {
                $renames[mb_strtolower($edge->getActionAlias() ?? '')] = $renamed;
            }
        }
        
        $states = new UxonObject();
        foreach ($this->getNodes() as $node) {
            if (! $node instanceof StateMachineStateNode) {
                continue;
            }
            $state = $node->getStateUxon()->copy();
            $transitions = $state->getProperty('transitions');
            if (! empty($renames) && $transitions instanceof UxonObject && ! $transitions->isArray()) {
                foreach ($transitions->getPropertiesAll() as $targetId => $transition) {
                    if (is_string($transition) && null !== $renamed = ($renames[mb_strtolower($transition)] ?? null)) {
                        $transitions->setProperty($targetId, $renamed);
                    }
                }
                // getProperty() returns a detached UXON - put the changed transitions back into the state
                $state->setProperty('transitions', $transitions);
            }
            $states->setProperty($node->getStateId(), $state);
        }
        return new UxonObject([self::CONFIG_PROPERTY_STATES => $states->toArray()]);
    }
    
    /**
     * Returns TRUE if the transition value is a namespaced action alias like `my.App.ApproveDialog` and not just a name
     * 
     * @param string $transition
     * @return bool
     */
    public static function isActionAlias(string $transition) : bool
    {
        return preg_match('/^[A-Za-z0-9_\-]+(\.[A-Za-z0-9_\-]+){2,}$/', $transition) === 1;
    }
    
    /**
     * Returns graph-local node aliases for state ids: the state id itself if it is a valid alias or a generated one
     * 
     * @param string[] $stateIds
     * @return string[]
     */
    public static function buildNodeAliases(array $stateIds) : array
    {
        $aliases = [];
        foreach ($stateIds as $stateId) {
            $stateId = (string) $stateId;
            $aliases[$stateId] = AbstractNodeGraph::isValidNodeAlias($stateId) ? $stateId : AbstractNodeGraph::generateAlias($stateId, array_values($aliases));
        }
        return $aliases;
    }
    
    /**
     * The node editor shows the configuration of the state
     * 
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\Workflows\AbstractBehaviorGraph::getNodeEditorConfig()
     */
    protected function getNodeEditorConfig(GraphNodeInterface $node) : UxonObject
    {
        return $node instanceof StateMachineStateNode ? $node->getStateUxon() : new UxonObject();
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\Workflows\AbstractBehaviorGraph::getNodeEditorConfigPrototype()
     */
    protected function getNodeEditorConfigPrototype(GraphNodeInterface $node) : string
    {
        return '\\' . StateMachineState::class;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\Workflows\AbstractBehaviorGraph::applyNodeEditorConfig()
     */
    protected function applyNodeEditorConfig(UxonObject $nodeUxon, UxonObject $config) : UxonObject
    {
        return $nodeUxon->setProperty('state', $config);
    }
}
