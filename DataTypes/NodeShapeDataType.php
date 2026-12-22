<?php
namespace exface\Core\DataTypes;

use exface\Core\CommonLogic\DataTypes\EnumStaticDataTypeTrait;
use exface\Core\Interfaces\DataTypes\EnumDataTypeInterface;

/**
 * Enumeration of shapes, that nodes of workflows and other node graphs can have in the NodeEditor.
 * 
 * - `rounded` - a rectangle with rounded corners: the default for regular nodes
 * - `rect` - a rectangle with (almost) sharp corners: used for things, that are not steps of a process - e.g. states
 * - `start` - pointed to the right like an arrow: used for nodes, that start a workflow
 * - `end` - pointed to the left: used for nodes, that end a workflow
 * 
 * This is the shared list of shapes for node prototypes and the editor. New shapes must be
 * drawn by the NodeEditor too (see `nodeOutlinePath()` in `exfNodeEditor.js`).
 * 
 * @method NodeShapeDataType ROUNDED(\exface\Core\CommonLogic\Workbench $workbench)
 * @method NodeShapeDataType RECT(\exface\Core\CommonLogic\Workbench $workbench)
 * @method NodeShapeDataType START(\exface\Core\CommonLogic\Workbench $workbench)
 * @method NodeShapeDataType END(\exface\Core\CommonLogic\Workbench $workbench)
 * 
 * @author Andrej Kabachnik
 *
 */
class NodeShapeDataType extends StringDataType implements EnumDataTypeInterface
{
    use EnumStaticDataTypeTrait;
    
    /**
     * Rectangle with rounded corners - the default for regular nodes
     */
    const ROUNDED = 'rounded';
    
    /**
     * Rectangle with (almost) sharp corners - for nodes, that are not steps of a process (e.g. states)
     */
    const RECT = 'rect';
    
    /**
     * Pointed to the right like an arrow - for nodes, that start a workflow
     */
    const START = 'start';
    
    /**
     * Pointed to the left - for nodes, that end a workflow
     */
    const END = 'end';
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataTypes\EnumDataTypeInterface::getLabels()
     */
    public function getLabels()
    {
        return [
            self::ROUNDED => 'Rounded',
            self::RECT => 'Rectangle',
            self::START => 'Start',
            self::END => 'End'
        ];
    }
}
