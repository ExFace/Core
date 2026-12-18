<?php
namespace exface\Core\CommonLogic\Workflows;

use exface\Core\CommonLogic\UxonObject;
use exface\Core\Interfaces\Workflows\GraphPortInterface;
use exface\Core\Workflows\Ports\GenericPort;

/**
 * Base class for collectors: nodes, that aggregate the results of all iterations of a loop into one value.
 * 
 * Every out-port of a loop has exactly one collector. Collectors are pinned to the right edge of the
 * loop: the editor places them there automatically and connects them to the out-port of the loop
 * given by `output_port_alias`. Nodes inside the loop connect to the single in-port of the collector.
 * 
 * Each collector prototype defines its own way of aggregating and its own configuration. All
 * of them can define what to return if the loop did not run at all via `value_if_empty`.
 * 
 * @author Andrej Kabachnik
 *
 */
abstract class AbstractCollectorNode extends AbstractGraphNode
{
    private ?string $outputPortAlias = null;
    
    private $valueIfEmpty = null;
    
    private bool $valueIfEmptyIsSet = false;
    
    /**
     * Returns the value to return for zero iterations if none is configured explicitly
     * 
     * @return mixed
     */
    abstract protected function getValueIfEmptyDefault();
    
    /**
     * Color of the loop: collectors look like part of it
     */
    const COLOR = '#ff9800';
    
    /**
     * The ports of collectors are fixed - the editor sends them back, but they are not imported
     */
    const READ_ONLY_PROPERTIES = [...AbstractGraphNode::READ_ONLY_PROPERTIES, 'ports', 'icon', 'icon_set', 'color'];
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphNodeInterface::getIconSet()
     */
    public function getIconSet() : ?string
    {
        return null;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphNodeInterface::getColor()
     */
    public function getColor() : ?string
    {
        return self::COLOR;
    }
    
    /**
     * Collectors are no groups
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphNodeInterface::isGroup()
     */
    public function isGroup() : bool
    {
        return false;
    }
    
    /**
     * Collectors have a single in-port: the out-port of the loop is connected to them automatically
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphNodeInterface::getPorts()
     */
    public function getPorts() : array
    {
        return [
            new GenericPort($this, new UxonObject([
                'alias' => 'in',
                'direction' => GraphPortInterface::DIRECTION_IN,
                'position' => GraphPortInterface::POSITION_LEFT
            ]))
        ];
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\Workflows\AbstractGraphNode::getPinnedSide()
     */
    public function getPinnedSide() : ?string
    {
        return self::PINNED_RIGHT;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\Workflows\AbstractGraphNode::getPinnedPortAlias()
     */
    public function getPinnedPortAlias() : ?string
    {
        return $this->outputPortAlias;
    }
    
    /**
     * Alias of the out-port of the loop, that receives the result of this collector
     * 
     * @uxon-property output_port_alias
     * @uxon-type string
     * @uxon-required true
     * 
     * @param string $value
     * @return AbstractCollectorNode
     */
    public function setOutputPortAlias(?string $value) : AbstractCollectorNode
    {
        $this->outputPortAlias = ($value === '' ? null : $value);
        return $this;
    }
    
    /**
     * Returns the value, that the collector returns if the loop did not run any iteration
     * 
     * @return mixed
     */
    public function getValueIfEmpty()
    {
        return $this->valueIfEmptyIsSet ? $this->valueIfEmpty : $this->getValueIfEmptyDefault();
    }
    
    /**
     * Value to return if the loop did not run any iteration - e.g. because there was no input data
     * 
     * @uxon-property value_if_empty
     * @uxon-type string|number|boolean|object|array
     * 
     * @param mixed $value
     * @return AbstractCollectorNode
     */
    public function setValueIfEmpty($value) : AbstractCollectorNode
    {
        $this->valueIfEmpty = $value instanceof UxonObject ? $value->toArray() : $value;
        $this->valueIfEmptyIsSet = true;
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphNodeInterface::exportUxonConfig()
     */
    public function exportUxonConfig() : UxonObject
    {
        $uxon = new UxonObject();
        if ($this->outputPortAlias !== null) {
            $uxon->setProperty('output_port_alias', $this->outputPortAlias);
        }
        if ($this->valueIfEmptyIsSet) {
            $uxon->setProperty('value_if_empty', $this->valueIfEmpty);
        }
        return $uxon;
    }
}
