<?php
namespace exface\Core\Workflows;

use exface\Core\CommonLogic\UxonObject;
use exface\Core\CommonLogic\Workflows\AbstractCoreWorkflow;
use exface\Core\CommonLogic\Workflows\NodeTemplateGroup;
use exface\Core\Interfaces\Workflows\NodeGraphInterface;
use exface\Core\Workflows\Nodes\GroupNode;
use exface\Core\Workflows\Nodes\SketchNode;

/**
 * A freely definable node graph for prototyping - not necessarily a workflow.
 * 
 * Use sketch graphs for quick visualizations: e.g. to sketch a configurable flow of anything for a
 * client or to design node types for a new workflow prototype. Nodes can be any sketch nodes or groups,
 * edges can connect any out-port to any in-port.
 * 
 * The graph is stored in the generic workflow storage of the core and edited in the NodeEditor - see
 * `AbstractCoreWorkflow` for details. If the graph belongs to an app, it is exported with the model of that app.
 * 
 * ## Node templates
 * 
 * This prototype has only a few built-in templates (sketch node and group) in the library group
 * "Prototyping". Additional templates can be created from nodes in the editor directly. They are saved 
 * in `templates_for_nodes` of the graph configuration:
 * 
 * ```json
 * {
 *     "templates_for_nodes": [
 *         {
 *             "group_name": "Approvals",
 *             "nodes": [
 *                 {
 *                     "class": "\\exface\\Core\\Workflows\\Nodes\\SketchNode",
 *                     "name": "Review",
 *                     "icon": "user-check"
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
class SketchGraph extends AbstractCoreWorkflow
{
    /**
     * Complete list of nodes of the graph including those inside group nodes
     * 
     * @uxon-property nodes
     * @uxon-type \exface\Core\Workflows\Nodes\SketchNode[]
     * @uxon-template [{"class": "\\exface\\Core\\Workflows\\Nodes\\SketchNode", "name": ""}]
     * 
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\Workflows\AbstractNodeGraph::setNodes()
     */
    public function setNodes(?UxonObject $arrayOfNodes) : NodeGraphInterface
    {
        return parent::setNodes($arrayOfNodes);
    }
    
    /**
     * Complete list of edges of the graph
     * 
     * @uxon-property edges
     * @uxon-type \exface\Core\Workflows\Edges\SketchEdge[]
     * @uxon-template [{"from_node_alias": "", "from_port_alias": "out", "to_node_alias": "", "to_port_alias": "in"}]
     * 
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\Workflows\AbstractNodeGraph::setEdges()
     */
    public function setEdges(?UxonObject $arrayOfEdges) : NodeGraphInterface
    {
        return parent::setEdges($arrayOfEdges);
    }
    
    /**
     * Custom node templates created by users, organized in groups
     * 
     * Templates are full or partial node configurations including the `class` of the node prototype.
     * They are shown in the node library of the editor in addition to the templates of the prototype.
     * 
     * @uxon-property templates_for_nodes
     * @uxon-type \exface\Core\CommonLogic\Workflows\NodeTemplateGroup[]
     * @uxon-template [{"group_name": "", "nodes": [{"class": "\\exface\\Core\\Workflows\\Nodes\\SketchNode", "name": ""}]}]
     * 
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\Workflows\AbstractNodeGraph::setTemplatesForNodes()
     */
    public function setTemplatesForNodes(?UxonObject $arrayOfGroups) : NodeGraphInterface
    {
        return parent::setTemplatesForNodes($arrayOfGroups);
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\Workflows\AbstractNodeGraph::getNodeTemplateGroupsBuiltIn()
     */
    protected function getNodeTemplateGroupsBuiltIn() : array
    {
        return [
            new NodeTemplateGroup(new UxonObject([
                'group_name' => $this->translate('WORKFLOWS.LIBRARY.GROUP_PROTOTYPING'),
                'nodes' => [
                    [
                        'class' => '\\' . SketchNode::class,
                        'name' => 'Sketch node',
                        'icon' => 'square-o'
                    ],
                    [
                        'class' => '\\' . GroupNode::class,
                        'name' => 'Group',
                        'icon' => 'object-group',
                        'diagram' => ['width' => 320, 'height' => 180]
                    ]
                ]
            ]))
        ];
    }
}
