<?php
namespace exface\Core\Workflows;

use exface\Core\CommonLogic\UxonObject;
use exface\Core\CommonLogic\Workflows\NodeTemplateGroup;
use exface\Core\Interfaces\Workflows\WorkflowInterface;
use exface\Core\Workflows\Nodes\GenericGroupNode;
use exface\Core\Workflows\Nodes\GenericNode;
use exface\Core\Workflows\Nodes\GroupNode;

/**
 * A workflow stored in the generic workflow storage of the core - editable in the NodeEditor.
 * 
 * In contrast to the `GenericNodeGraph`, this prototype is specifically designed for workflows: edges
 * are directed and work packages will travel along them from node to node. The node library offers
 * a "Workflow" group with placeholders for typical steps (start, step, group, decision, end) and a
 * "Generic" group with the fully configurable generic node and generic group.
 * 
 * NOTE: generic workflows can be drawn and saved, but they cannot be run yet. Generic nodes will
 * remain usable as placeholders once runnable nodes are available.
 * 
 * Workflows are stored in `exface.Core.WORKFLOW` with their nodes and edges in `exface.Core.WORKFLOW_NODE`
 * and `exface.Core.WORKFLOW_EDGE`. If a workflow belongs to an app, it is exported with the model of
 * that app.
 * 
 * ## Node templates
 * 
 * Additional templates can be created from nodes in the editor directly. They are saved in 
 * `templates_for_nodes` of the workflow configuration:
 * 
 * ```json
 * {
 *     "templates_for_nodes": [
 *         {
 *             "group_name": "Ticket processing",
 *             "nodes": [
 *                 {
 *                     "class": "\\exface\\Core\\Workflows\\Nodes\\GenericNode",
 *                     "name": "Read tickets",
 *                     "icon": "ticket"
 *                 }
 *             ]
 *         }
 *     ]
 * }
 *  
 * ```
 * 
 * @author Andrej Kabachnik
 *
 */
class GenericWorkflow extends GenericNodeGraph implements WorkflowInterface
{
    const COLOR_GENERIC = '#9e9e9e';
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Workflows\GenericNodeGraph::getNodeTemplateGroupsBuiltIn()
     */
    protected function getNodeTemplateGroupsBuiltIn() : array
    {
        $nodeClass = '\\' . GenericNode::class;
        $workflowGroup = new NodeTemplateGroup(new UxonObject([
            'group_name' => $this->translate('WORKFLOWS.LIBRARY.GROUP_WORKFLOW'),
            'nodes' => [
                [
                    'class' => $nodeClass,
                    'name' => $this->translate('WORKFLOWS.LIBRARY.START'),
                    'type_name' => $this->translate('WORKFLOWS.LIBRARY.START'),
                    'icon' => 'play',
                    'color' => '#4caf50',
                    'ports' => [
                        ['alias' => 'out', 'direction' => 'out', 'position' => 'right']
                    ]
                ],
                [
                    'class' => $nodeClass,
                    'name' => $this->translate('WORKFLOWS.LIBRARY.STEP'),
                    'type_name' => $this->translate('WORKFLOWS.LIBRARY.STEP'),
                    'icon' => 'cog'
                ],
                [
                    'class' => '\\' . GroupNode::class,
                    'name' => $this->translate('WORKFLOWS.LIBRARY.GROUP_NODE'),
                    'icon' => 'object-group',
                    'diagram' => ['width' => 320, 'height' => 180]
                ],
                [
                    'class' => $nodeClass,
                    'name' => $this->translate('WORKFLOWS.LIBRARY.DECISION'),
                    'type_name' => $this->translate('WORKFLOWS.LIBRARY.DECISION'),
                    'icon' => 'code-fork',
                    'color' => '#ff9800',
                    'ports' => [
                        ['alias' => 'in', 'direction' => 'in', 'position' => 'left'],
                        ['alias' => 'yes', 'name' => $this->translate('WORKFLOWS.LIBRARY.DECISION_YES'), 'direction' => 'out', 'position' => 'right'],
                        ['alias' => 'no', 'name' => $this->translate('WORKFLOWS.LIBRARY.DECISION_NO'), 'direction' => 'out', 'position' => 'bottom']
                    ]
                ],
                [
                    'class' => $nodeClass,
                    'name' => $this->translate('WORKFLOWS.LIBRARY.END'),
                    'type_name' => $this->translate('WORKFLOWS.LIBRARY.END'),
                    'icon' => 'stop',
                    'color' => '#f44336',
                    'ports' => [
                        ['alias' => 'in', 'direction' => 'in', 'position' => 'left']
                    ]
                ]
            ]
        ]));
        $genericGroup = new NodeTemplateGroup(new UxonObject([
            'group_name' => $this->translate('WORKFLOWS.LIBRARY.GROUP_GENERIC'),
            'nodes' => [
                [
                    'class' => $nodeClass,
                    'name' => $this->translate('WORKFLOWS.LIBRARY.GENERIC_NODE'),
                    'icon' => 'square-o',
                    'color' => self::COLOR_GENERIC
                ],
                [
                    'class' => '\\' . GenericGroupNode::class,
                    'name' => $this->translate('WORKFLOWS.LIBRARY.GENERIC_GROUP_NODE'),
                    'icon' => 'object-group',
                    'color' => self::COLOR_GENERIC,
                    'diagram' => ['width' => 320, 'height' => 180]
                ]
            ]
        ]));
        return [$workflowGroup, $genericGroup];
    }
}
