<?php
namespace exface\Core\Workflows\Ports;

use exface\Core\CommonLogic\Traits\ICanBeConvertedToUxonTrait;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\Exceptions\Workflows\NodeGraphValidationError;
use exface\Core\Interfaces\Workflows\GraphNodeInterface;
use exface\Core\Interfaces\Workflows\GraphPortInterface;

/**
 * A port of a simple node: a small dot on the border of the node, that edges can connect to.
 * 
 * Each port has an `alias`, that must be unique within its node. Edges reference ports by this alias.
 * The `direction` defines, if edges can lead to the port (`in`) or start from it (`out`). The
 * `position` controls, on which side of the node the port is placed.
 * 
 * If a node has multiple ports on the same side, their names are shown next to them. Hovering a port
 * shows its name, alias and description.
 * 
 * ## Ports vs. gates
 * 
 * Ports belong to simple nodes, that do not contain other nodes. They can only be connected from the outside.
 * Groups and loops use gates instead (see `GenericGate`): big bubbles with an icon, that connect the outside 
 * with the nodes inside the group. 
 * 
 * | | Port | Gate |
 * | - | ---- | ---- |
 * | Used by | simple nodes (`ports`) | groups and loops (`gates`) |
 * | Looks like | small dot | big bubble with an icon |
 * | Connectable from | outside only | outside and inside |
 * 
 * ## Example
 * 
 * ```json
 * {
 *     "alias": "approved",
 *     "name": "Approved",
 *     "description": "Continue here if the ticket was approved",
 *     "position": "right",
 *     "direction": "out"
 * }
 *  
 * ```
 * 
 * @author Andrej Kabachnik
 *
 */
class GenericPort implements GraphPortInterface
{
    use ICanBeConvertedToUxonTrait;
    
    private GraphNodeInterface $node;
    
    private ?string $alias = null;
    
    private ?string $name = null;
    
    private ?string $description = null;
    
    private ?string $position = null;
        
    private string $direction = self::DIRECTION_IN;
    
    /**
     * 
     * @param GraphNodeInterface $node
     * @param UxonObject $uxon
     */
    public function __construct(GraphNodeInterface $node, UxonObject $uxon)
    {
        $this->node = $node;
        $this->importUxonObject($uxon);
        if ($this->alias === null || $this->alias === '') {
            throw new NodeGraphValidationError($node->getGraph(), $node->getWorkbench()->getCoreApp()->getTranslator()->translate('WORKFLOWS.ERROR.PORT_WITHOUT_ALIAS', [
                '%node%' => $node->getName()
            ]));
        }
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphPortInterface::getNode()
     */
    public function getNode() : GraphNodeInterface
    {
        return $this->node;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphPortInterface::getAlias()
     */
    public function getAlias() : string
    {
        return $this->alias;
    }
    
    /**
     * Identifier of the port - unique within its node. Edges reference ports by this alias.
     * 
     * @uxon-property alias
     * @uxon-type string
     * @uxon-required true
     * 
     * @param string $value
     * @return GenericPort
     */
    protected function setAlias(string $value) : GenericPort
    {
        $this->alias = $value;
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphPortInterface::getName()
     */
    public function getName() : string
    {
        return $this->name ?? $this->alias;
    }
    
    /**
     * Human-readable name of the port shown next to it or as tooltip - defaults to the alias
     * 
     * @uxon-property name
     * @uxon-type string
     * 
     * @param string $value
     * @return GenericPort
     */
    protected function setName(string $value) : GenericPort
    {
        $this->name = $value;
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphPortInterface::getDescription()
     */
    public function getDescription() : ?string
    {
        return $this->description;
    }
    
    /**
     * Explains, what this port is used for
     * 
     * @uxon-property description
     * @uxon-type string
     * @uxon-translatable true
     * 
     * @param string $value
     * @return GenericPort
     */
    protected function setDescription(string $value) : GenericPort
    {
        $this->description = $value;
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphPortInterface::getPosition()
     */
    public function getPosition() : string
    {
        return $this->position ?? ($this->isIn() ? self::POSITION_LEFT : self::POSITION_RIGHT);
    }
    
    /**
     * Side of the node to place the port on - defaults to `left` for in-ports and `right` for out-ports
     * 
     * @uxon-property position
     * @uxon-type [left,right,top,bottom]
     * 
     * @param string $value
     * @return GenericPort
     */
    protected function setPosition(string $value) : GenericPort
    {
        $value = mb_strtolower($value);
        if (! in_array($value, [self::POSITION_LEFT, self::POSITION_RIGHT, self::POSITION_TOP, self::POSITION_BOTTOM], true)) {
            throw new NodeGraphValidationError($this->getNode()->getGraph(), 'Invalid position "' . $value . '" for port "' . ($this->alias ?? '') . '" of node "' . $this->getNode()->getName() . '": expecting left, right, top or bottom.');
        }
        $this->position = $value;
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphPortInterface::getDirection()
     */
    public function getDirection() : string
    {
        return $this->direction;
    }
    
    /**
     * Use `in` for ports, that edges can lead to, and `out` for ports, that edges can start from
     * 
     * @uxon-property direction
     * @uxon-type [in,out]
     * @uxon-default in
     * 
     * @param string $value
     * @return GenericPort
     */
    protected function setDirection(string $value) : GenericPort
    {
        $value = mb_strtolower($value);
        // Support the notation of the WorkflowDesigner PoC
        switch ($value) {
            case 'input': $value = self::DIRECTION_IN; break;
            case 'output': $value = self::DIRECTION_OUT; break;
        }
        if ($value !== self::DIRECTION_IN && $value !== self::DIRECTION_OUT) {
            throw new NodeGraphValidationError($this->getNode()->getGraph(), 'Invalid direction "' . $value . '" for port "' . ($this->alias ?? '') . '" of node "' . $this->getNode()->getName() . '": expecting in or out.');
        }
        $this->direction = $value;
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphPortInterface::isIn()
     */
    public function isIn() : bool
    {
        return $this->direction === self::DIRECTION_IN;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphPortInterface::isOut()
     */
    public function isOut() : bool
    {
        return $this->direction === self::DIRECTION_OUT;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\iCanBeConvertedToUxon::exportUxonObject()
     */
    public function exportUxonObject()
    {
        $uxon = new UxonObject([
            'alias' => $this->getAlias(),
            'direction' => $this->getDirection(),
            'position' => $this->getPosition()
        ]);
        if ($this->name !== null) {
            $uxon->setProperty('name', $this->name);
        }
        if ($this->description !== null) {
            $uxon->setProperty('description', $this->description);
        }
        return $uxon;
    }
}
