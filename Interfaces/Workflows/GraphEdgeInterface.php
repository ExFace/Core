<?php
namespace exface\Core\Interfaces\Workflows;

use exface\Core\CommonLogic\UxonObject;
use exface\Core\Interfaces\iCanBeConvertedToUxon;
use exface\Core\Interfaces\WorkbenchDependantInterface;

/**
 * Common interface for edges connecting ports of nodes in node graphs and workflows
 * 
 * Edges reference their nodes and ports via graph-local aliases. In workflows, edges are directed:
 * work packages travel from the from-port to the to-port.
 * 
 * Besides its regular UXON properties, the UXON model of an edge contains:
 * 
 * - `class` - the PHP class of the edge prototype
 * - `attributes` - the data of the storage record behind the edge. This is also the prefill/input
 * data for the editor dialog of the edge.
 * - `diagram` - presentation information like waypoints
 * - `editable` - read-only flag for the editor: only exported if the edge cannot be edited (`false`)
 * 
 * @author Andrej Kabachnik
 *
 */
interface GraphEdgeInterface extends WorkbenchDependantInterface, iCanBeConvertedToUxon
{
    const LINE_SOLID = 'solid';
    const LINE_DASHED = 'dashed';
    const LINE_DOTTED = 'dotted';
    
    /**
     * @return NodeGraphInterface
     */
    public function getGraph() : NodeGraphInterface;
    
    /**
     * @return string|NULL
     */
    public function getName() : ?string;
    
    /**
     * @return string|NULL
     */
    public function getDescription() : ?string;
    
    /**
     * @return string
     */
    public function getFromNodeAlias() : string;
    
    /**
     * @param string $alias
     * @return GraphEdgeInterface
     */
    public function setFromNodeAlias(string $alias) : GraphEdgeInterface;
    
    /**
     * @return string
     */
    public function getFromPortAlias() : string;
    
    /**
     * @return string
     */
    public function getToNodeAlias() : string;
    
    /**
     * @param string $alias
     * @return GraphEdgeInterface
     */
    public function setToNodeAlias(string $alias) : GraphEdgeInterface;
    
    /**
     * @return string
     */
    public function getToPortAlias() : string;
    
    /**
     * Returns the line style: solid, dashed or dotted
     * 
     * @return string
     */
    public function getLine() : string;
    
    /**
     * @return string|NULL
     */
    public function getColor() : ?string;
    
    /**
     * Returns the icon shown in the middle of the edge or NULL for no icon
     * 
     * @return string|NULL
     */
    public function getIcon() : ?string;
    
    /**
     * @return string|NULL
     */
    public function getIconSet() : ?string;
    
    /**
     * Returns FALSE if the edge cannot be edited in the NodeEditor (e.g. because there is nothing to edit)
     * 
     * @return bool
     */
    public function isEditable() : bool;
    
    /**
     * Returns the data of the storage record behind the edge (incl. system attributes)
     * 
     * @return UxonObject
     */
    public function getAttributes() : UxonObject;
    
    /**
     * @param UxonObject $data
     * @return GraphEdgeInterface
     */
    public function setAttributes(UxonObject $data) : GraphEdgeInterface;
    
    /**
     * Returns presentation information for the diagram: waypoints, label position, etc.
     * 
     * @return UxonObject
     */
    public function getDiagram() : UxonObject;
    
    /**
     * Returns the UXON configuration of the edge without the properties, that are common to all edges
     * 
     * Common properties are `class`, `name`, `description`, `from_node_alias`, `from_port_alias`,
     * `to_node_alias`, `to_port_alias`, `attributes` and `diagram`.
     * 
     * @return UxonObject
     */
    public function exportUxonConfig() : UxonObject;
}
