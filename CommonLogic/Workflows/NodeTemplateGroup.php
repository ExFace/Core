<?php
namespace exface\Core\CommonLogic\Workflows;

use exface\Core\CommonLogic\Traits\ICanBeConvertedToUxonTrait;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\Interfaces\Workflows\NodeTemplateGroupInterface;

/**
 * A group of node templates shown together in the node library of the NodeEditor.
 * 
 * Each template is a full or partial node configuration including the `class` of the node prototype.
 * When a template is dropped onto the canvas, a new node is created from this configuration. The
 * template should set node properties in a way, that the node is recognizable even without any further
 * configuration. Use `diagram` with `width` and `height` (in pixels) to define the initial size of the node: 
 * the editor draws a frame of that size while the template is dragged over the canvas and creates the node 
 * with it when dropped. Templates without a size get the default node size.
 * 
 * ## Example
 * 
 * ```json
 * {
 *     "group_name": "Approvals",
 *     "nodes": [
 *         {
 *             "class": "\\exface\\Core\\Workflows\\Nodes\\GenericNode",
 *             "name": "Review",
 *             "icon": "user-check",
 *             "ports": [
 *                 {"alias": "in", "direction": "in"},
 *                 {"alias": "approved", "direction": "out"},
 *                 {"alias": "rejected", "direction": "out", "position": "bottom"}
 *             ]
 *         },
 *         {
 *             "class": "\\exface\\Core\\Workflows\\Nodes\\GroupNode",
 *             "name": "Review phase",
 *             "diagram": {"width": 400, "height": 240}
 *         }
 *     ]
 * }
 *  
 * ```
 * 
 * @author Andrej Kabachnik
 *
 */
class NodeTemplateGroup implements NodeTemplateGroupInterface
{
    use ICanBeConvertedToUxonTrait;
    
    private string $groupName = '';
    
    private array $nodes = [];
    
    private bool $userDefined = false;
    
    /**
     * 
     * @param UxonObject $uxon
     * @param bool $userDefined
     */
    public function __construct(UxonObject $uxon, bool $userDefined = false)
    {
        $this->userDefined = $userDefined;
        $this->importUxonObject($uxon);
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\NodeTemplateGroupInterface::getGroupName()
     */
    public function getGroupName() : string
    {
        return $this->groupName;
    }
    
    /**
     * Name of the group shown in the node library
     * 
     * @uxon-property group_name
     * @uxon-type string
     * @uxon-required true
     * @uxon-translatable true
     * 
     * @param string $value
     * @return NodeTemplateGroup
     */
    protected function setGroupName(string $value) : NodeTemplateGroup
    {
        $this->groupName = $value;
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\NodeTemplateGroupInterface::getNodes()
     */
    public function getNodes() : array
    {
        return $this->nodes;
    }
    
    /**
     * Node configurations to use as templates - each with the `class` of the node prototype
     * 
     * @uxon-property nodes
     * @uxon-type object[]
     * @uxon-template [{"class": "\\exface\\Core\\Workflows\\Nodes\\GenericNode", "name": ""}]
     * 
     * @param UxonObject $arrayOfNodes
     * @return NodeTemplateGroup
     */
    protected function setNodes(UxonObject $arrayOfNodes) : NodeTemplateGroup
    {
        $this->nodes = [];
        foreach ($arrayOfNodes->getPropertiesAll() as $nodeUxon) {
            if ($nodeUxon instanceof UxonObject) {
                $this->nodes[] = $nodeUxon;
            }
        }
        return $this;
    }
    
    /**
     * Adds a node template to this group
     * 
     * @param UxonObject $nodeUxon
     * @return NodeTemplateGroup
     */
    public function addNode(UxonObject $nodeUxon) : NodeTemplateGroup
    {
        $this->nodes[] = $nodeUxon;
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\NodeTemplateGroupInterface::isUserDefined()
     */
    public function isUserDefined() : bool
    {
        return $this->userDefined;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\iCanBeConvertedToUxon::exportUxonObject()
     */
    public function exportUxonObject()
    {
        $nodes = [];
        foreach ($this->nodes as $nodeUxon) {
            $nodes[] = $nodeUxon->toArray();
        }
        return new UxonObject([
            'group_name' => $this->getGroupName(),
            'nodes' => $nodes
        ]);
    }
}
