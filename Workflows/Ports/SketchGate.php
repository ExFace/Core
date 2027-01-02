<?php
namespace exface\Core\Workflows\Ports;

use exface\Core\Interfaces\Workflows\GraphGateInterface;

/**
 * A gate of a sketch group or loop: a big bubble on the border, that connects the outside with the nodes inside.
 * 
 * Gates are configured like ports - with `alias`, `name`, `description`, `direction` and `position` - 
 * but they can be connected from both sides of the border:
 * 
 * - An **in-gate** (`direction` = `in`) receives edges from the outside and hands them to the nodes 
 * inside: draw edges from it to the first nodes inside the group.
 * - An **out-gate** (`direction` = `out`) collects edges from the nodes inside and continues the workflow
 * outside: draw edges from the last nodes inside the group to it.
 * 
 * Gates are drawn as big bubbles with an `icon` inside, so they are easy to tell apart from regular ports.
 * If no icon is set, the group decides: e.g. loops use icons depending on the purpose of the gate. 
 * Otherwise the first letter of the name is shown.
 * 
 * ## Ports vs. gates
 * 
 * | | Port | Gate |
 * | - | ---- | ---- |
 * | Used by | simple nodes (`ports`) | groups and loops (`gates`) |
 * | Looks like | small dot | big bubble with an icon |
 * | Connectable from | outside only | outside and inside |
 * 
 * Consequences of using gates:
 * 
 * - A group without gates is just a frame: edges connect directly to the nodes inside it.
 * - A group with gates is a boundary: edges from the outside go to its gates, and the gates are connected
 * with the nodes inside. This makes the inputs and outputs of the group explicit - e.g. the start and the 
 * results of a loop.
 * - Edges inside the group may only connect gates with nodes of this group (including nested ones).
 * 
 * ## Example
 * 
 * ```json
 * {
 *     "alias": "count",
 *     "name": "Count",
 *     "description": "Number of processed tickets",
 *     "direction": "out",
 *     "position": "right",
 *     "icon": "hashtag"
 * }
 *  
 * ```
 * 
 * @author Andrej Kabachnik
 *
 */
class SketchGate extends SketchPort implements GraphGateInterface
{
    private ?string $icon = null;
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphGateInterface::getIcon()
     */
    public function getIcon() : ?string
    {
        return $this->icon;
    }
    
    /**
     * Icon to show inside the gate - e.g. `play` or SVG markup starting with `<svg`
     * 
     * Accepts the same icons as nodes. If not set, the group decides: e.g. loops use icons depending
     * on the purpose of the gate (start, collector type, failure), other groups show the first letter
     * of the name.
     * 
     * @uxon-property icon
     * @uxon-type icon
     * 
     * @param string|NULL $value
     * @return SketchGate
     */
    protected function setIcon(?string $value) : SketchGate
    {
        $this->icon = ($value === '' ? null : $value);
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Workflows\Ports\GenericPort::exportUxonObject()
     */
    public function exportUxonObject()
    {
        $uxon = parent::exportUxonObject();
        if ($this->icon !== null) {
            $uxon->setProperty('icon', $this->icon);
        }
        return $uxon;
    }
}
