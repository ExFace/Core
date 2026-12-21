<?php
namespace exface\Core\Interfaces\Workflows;

use exface\Core\CommonLogic\UxonObject;
use exface\Core\Interfaces\iCanBeConvertedToUxon;
use exface\Core\Interfaces\WorkbenchDependantInterface;

/**
 * Common interface for nodes of node graphs and workflows
 * 
 * Nodes are identified by their graph-local alias - similarly to widget ids within a page. The alias
 * is used by edges and group nodes to reference other nodes. It is unique within the graph and does
 * not depend on the storage (UIDs, etc.).
 * 
 * Besides its regular UXON properties, the UXON model of a node contains:
 * 
 * - `class` - the PHP class of the node prototype
 * - `attributes` - the data of the storage record behind the node. This is also the prefill/input
 * data for the editor dialog of the node.
 * - `diagram` - presentation information like position and size. Positions of implications relative to the
 * node are stored here too: `{"implications": {"<implication_alias>": {"x": 200, "y": 0}}}`
 * - `implications` - read-only list of implications for the NodeEditor unless the prototype makes them 
 * configurable (e.g. the `SketchNode`)
 * 
 * @author Andrej Kabachnik
 *
 */
interface GraphNodeInterface extends WorkbenchDependantInterface, iCanBeConvertedToUxon
{
    /**
     * @return NodeGraphInterface
     */
    public function getGraph() : NodeGraphInterface;
    
    /**
     * Returns the graph-local alias of the node or NULL if it was not generated yet
     * 
     * @return string|NULL
     */
    public function getAlias() : ?string;
    
    /**
     * @param string $alias
     * @return GraphNodeInterface
     */
    public function setAlias(string $alias) : GraphNodeInterface;
    
    /**
     * @return string
     */
    public function getName() : string;
    
    /**
     * @return string|NULL
     */
    public function getDescription() : ?string;
    
    /**
     * Returns a human-readable name of the type of this node - e.g. `Sketch node`
     * 
     * @return string
     */
    public function getTypeName() : string;
    
    /**
     * @return string|NULL
     */
    public function getIcon() : ?string;
    
    /**
     * @return string|NULL
     */
    public function getIconSet() : ?string;
    
    /**
     * @return string|NULL
     */
    public function getColor() : ?string;
    
    /**
     * @return GraphPortInterface[]
     */
    public function getPorts() : array;
    
    /**
     * @param string $alias
     * @throws \exface\Core\Exceptions\Workflows\NodeGraphValidationError
     * @return GraphPortInterface
     */
    public function getPort(string $alias) : GraphPortInterface;
    
    /**
     * @param string $alias
     * @return bool
     */
    public function hasPort(string $alias) : bool;
    
    /**
     * Returns the implications of this node: things it causes, that are shown next to it - e.g. notifications
     * 
     * @return GraphImplicationInterface[]
     */
    public function getImplications() : array;
    
    /**
     * Returns the alias of the group node, that contains this node, or NULL if it is not part of a group
     * 
     * @return string|NULL
     */
    public function getGroupParentAlias() : ?string;
    
    /**
     * @param string|NULL $alias
     * @return GraphNodeInterface
     */
    public function setGroupParentAlias(?string $alias) : GraphNodeInterface;
    
    /**
     * Returns TRUE if this node can contain other nodes
     * 
     * @return bool
     */
    public function isGroup() : bool;
    
    /**
     * Returns the data of the storage record behind the node (incl. system attributes)
     * 
     * @return UxonObject
     */
    public function getAttributes() : UxonObject;
    
    /**
     * @param UxonObject $data
     * @return GraphNodeInterface
     */
    public function setAttributes(UxonObject $data) : GraphNodeInterface;
    
    /**
     * Returns presentation information for the diagram: position, size, etc.
     * 
     * @return UxonObject
     */
    public function getDiagram() : UxonObject;
    
    /**
     * Returns the UXON configuration of the node without the properties, that are common to all nodes
     * 
     * These are the properties, that are specific to the node prototype - e.g. `icon`, `color` and
     * `ports` for a sketch node. Common properties like `alias`, `name`, `description`, `class`,
     * `group_parent_alias`, `attributes` and `diagram` are not included.
     * 
     * @return UxonObject
     */
    public function exportUxonConfig() : UxonObject;
}
