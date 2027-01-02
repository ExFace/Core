<?php
namespace exface\Core\Interfaces\Workflows;

use exface\Core\Interfaces\iCanBeConvertedToUxon;

/**
 * Common interface for implications - things a node causes, that are worth showing next to it in a node graph
 * 
 * Implications are not independent nodes: they are produced by the configuration of their node, cannot be
 * connected by edges and are always moved and deleted together with their node. Examples are notifications
 * sent by a state of a state machine or data locked in that state.
 * 
 * The NodeEditor draws implications as small circles with an icon attached to their node. Their position
 * relative to the node is presentation data of the node: it is stored in the `diagram` of the node under
 * `implications` (keyed by implication alias).
 * 
 * @author Andrej Kabachnik
 *
 */
interface GraphImplicationInterface extends iCanBeConvertedToUxon
{
    /**
     * Returns the node, that produces this implication
     * 
     * @return GraphNodeInterface
     */
    public function getNode() : GraphNodeInterface;
    
    /**
     * Returns the alias of the implication - unique within its node
     * 
     * @return string
     */
    public function getAlias() : string;
    
    /**
     * Returns the human-readable name of the implication (shown in the tooltip)
     * 
     * @return string
     */
    public function getName() : string;
    
    /**
     * Returns details about the implication (shown in the tooltip) or NULL if there are none
     * 
     * @return string|NULL
     */
    public function getDescription() : ?string;
    
    /**
     * @return string|NULL
     */
    public function getIcon() : ?string;
    
    /**
     * @return string|NULL
     */
    public function getIconSet() : ?string;
    
    /**
     * Returns the color of the icon or NULL to use the default (muted) color
     * 
     * @return string|NULL
     */
    public function getColor() : ?string;
}
