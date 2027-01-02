<?php
namespace exface\Core\Interfaces\Workflows;

/**
 * A gate is a port on the border of a group, that can be connected from both sides of the border
 * 
 * Edges outside the group connect to a gate like to a regular port. The members of the group can connect
 * to it too - with the opposite role:
 * 
 * - An in-gate receives edges from the outside and starts edges to the members inside the group.
 * - An out-gate receives edges from the members inside the group and starts edges to the outside.
 * 
 * Edges reference gates by their alias - just like regular ports. 
 * 
 * @author Andrej Kabachnik
 *
 */
interface GraphGateInterface extends GraphPortInterface
{
    /**
     * Returns the icon configured for the gate or NULL to use the default of its node
     * 
     * @return string|NULL
     */
    public function getIcon() : ?string;
}
