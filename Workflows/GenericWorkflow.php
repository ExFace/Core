<?php
namespace exface\Core\Workflows;

use exface\Core\CommonLogic\UxonObject;
use exface\Core\CommonLogic\Workflows\AbstractCoreWorkflow;
use exface\Core\CommonLogic\Workflows\NodeTemplateGroup;
use exface\Core\Interfaces\Workflows\WorkflowInterface;
use exface\Core\Workflows\Nodes\SketchEndNode;
use exface\Core\Workflows\Nodes\SketchGroupNode;
use exface\Core\Workflows\Nodes\SketchLoopNode;
use exface\Core\Workflows\Nodes\SketchNode;
use exface\Core\Workflows\Nodes\SketchStartNode;
use exface\Core\Workflows\Nodes\GroupNode;

/**
 * A workflow stored in the generic workflow storage of the core - editable in the NodeEditor.
 * 
 * In contrast to the `SketchGraph`, this prototype is specifically designed for workflows: edges
 * are directed and work packages will travel along them from node to node. The node library offers
 * a "Workflow" group with placeholders for typical steps (start, step, group, decision, end) and a
 * "Prototyping" group with the fully configurable sketch node, sketch group and sketch loop.
 * 
 * NOTE: generic workflows can be drawn and saved, but they cannot be run yet. Sketch nodes will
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
 *                     "class": "\\exface\\Core\\Workflows\\Nodes\\SketchNode",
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
class GenericWorkflow extends AbstractCoreWorkflow implements WorkflowInterface
{
    const COLOR_SKETCH = '#9e9e9e';
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\Workflows\AbstractNodeGraph::getNodeTemplateGroupsBuiltIn()
     */
    protected function getNodeTemplateGroupsBuiltIn() : array
    {
        $nodeClass = '\\' . SketchNode::class;
        $startClass = '\\' . SketchStartNode::class;
        $workflowGroup = new NodeTemplateGroup(new UxonObject([
            'group_name' => $this->translate('WORKFLOWS.LIBRARY.GROUP_WORKFLOW'),
            'nodes' => [
                [
                    'class' => $startClass,
                    'name' => 'Start with action',
                    'type_name' => 'StartWithAction',
                    'icon' => 'play',
                    'color' => '#4caf50',
                    'ports' => [
                        ['alias' => 'GenericTask', 'direction' => 'out', 'position' => 'right']
                    ]
                ],
                [
                    'class' => $startClass,
                    'name' => 'Scheduler',
                    'type_name' => 'StartWithScheduler',
                    'icon' => 'clock-o',
                    'color' => '#4caf50',
                    'ports' => [
                        ['alias' => 'ScheduledTask', 'direction' => 'out', 'position' => 'right']
                    ]
                ],
                [
                    'class' => $nodeClass,
                    'name' => 'Action',
                    'type_name' => 'CallAction',
                    'icon' => 'cog'
                ],
                [
                    'class' => '\\' . GroupNode::class,
                    'name' => 'Group',
                    'icon' => 'object-group',
                    'diagram' => ['width' => 320, 'height' => 180]
                ],
                [
                    'class' => $nodeClass,
                    'name' => 'If-Else',
                    'type_name' => 'IfElse',
                    'icon' => 'code-fork',
                    'color' => '#ff9800',
                    'ports' => [
                        ['alias' => 'in', 'direction' => 'in', 'position' => 'left'],
                        ['alias' => 'yes', 'name' => 'TRUE', 'direction' => 'out', 'position' => 'right'],
                        ['alias' => 'no', 'name' => 'FALSE', 'direction' => 'out', 'position' => 'bottom']
                    ]
                ],
                [
                    'class' => '\\' . SketchEndNode::class,
                    'name' => 'End with message',
                    'type_name' => 'EndWithMessage',
                    'icon' => 'stop',
                    'color' => '#f44336'
                ]
            ]
        ]));
        $sketchGroup = new NodeTemplateGroup(new UxonObject([
            'group_name' => $this->translate('WORKFLOWS.LIBRARY.GROUP_PROTOTYPING'),
            'nodes' => [
                [
                    'class' => $nodeClass,
                    'type_name' => 'SketchNode',
                    'name' => 'Sketch node',
                    'description' => 'Use this node as a placeholder for simple nodes to be developed in future. Replace type_name with the future node type, add any UXON properties you will need.',
                    'icon' => 'square-o',
                    'color' => self::COLOR_SKETCH
                ],
                [
                    'class' => '\\' . SketchGroupNode::class,
                    'type_name' => 'SketchGroup',
                    'name' => 'Sketch group',
                    'icon' => 'object-group',
                    'color' => self::COLOR_SKETCH,
                    'diagram' => ['width' => 320, 'height' => 180]
                ],
                [
                    'class' => '\\' . SketchLoopNode::class,
                    'type_name' => 'SketchLoop',
                    'name' => 'Sketch loop',
                    'icon' => 'repeat',
                    'color' => self::COLOR_SKETCH,
                    'gates' => [
                        ['alias' => 'in', 'direction' => 'in', 'position' => 'left'],
                        ['alias' => 'count', 'name' => 'Count', 'direction' => 'out', 'position' => 'right', 'collector' => 'count'],
                        ['alias' => 'failed', 'name' => 'Failed', 'direction' => 'out', 'position' => 'bottom', 'collector' => 'failures']
                    ],
                    'diagram' => ['width' => 560, 'height' => 240]
                ]
            ]
        ]));
        return [$workflowGroup, $sketchGroup];
    }
}