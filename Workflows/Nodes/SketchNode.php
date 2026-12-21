<?php
namespace exface\Core\Workflows\Nodes;

use exface\Core\CommonLogic\UxonObject;
use exface\Core\CommonLogic\Workflows\AbstractGraphNode;
use exface\Core\CommonLogic\Workflows\AcceptsAnyUxonPropertyTrait;
use exface\Core\DataTypes\NodeShapeDataType;
use exface\Core\Exceptions\Workflows\NodeGraphValidationError;
use exface\Core\Interfaces\Workflows\GraphPortInterface;
use exface\Core\Workflows\Ports\SketchPort;

/**
 * A freely configurable node for sketching only - with any name, icon, color, type and ports.
 * 
 * Sketch nodes do not perform any logic. Use them to sketch node graphs and workflows - e.g. as
 * placeholders for nodes, that will be implemented later. When a real node prototype is implemented,
 * it should look like the sketch node used as its placeholder.
 * 
 * Configure the look of the node via `icon`, `color`, `shape` and `type_name`. Use `type_name` to "fake"
 * the type of a node, that does not exist yet. Use `ports` to define, where edges can connect to the node. 
 * If no ports are defined, the node gets one in-port `in` on the left and one out-port `out` on the right. 
 * Ports are small dots on the border, that can only be connected from the outside - see `SketchPort`. 
 * Groups and loops use gates instead - see `SketchGate`.
 * 
 * Sketch nodes accept any other UXON property too, even if it has no effect. This allows to draft
 * the UXON model of a future node prototype right in the placeholder: unknown properties are kept
 * and saved, but not interpreted.
 * 
 * ## Examples
 * 
 * ### Approval step with two outcomes
 * 
 * ```json
 * {
 *     "name": "Review",
 *     "description": "A human reviews the ticket",
 *     "type_name": "Approval",
 *     "icon": "user-check",
 *     "color": "#8873a8",
 *     "ports": [
 *         {"alias": "in", "direction": "in", "position": "left"},
 *         {"alias": "approved", "name": "Approved", "direction": "out", "position": "right"},
 *         {"alias": "rejected", "name": "Rejected", "direction": "out", "position": "bottom"}
 *     ]
 * }
 *  
 * ```
 * 
 * @author Andrej Kabachnik
 *
 */
class SketchNode extends AbstractGraphNode
{
    use AcceptsAnyUxonPropertyTrait;
    
    private ?string $typeName = null;
    
    private ?string $icon = null;
    
    private ?string $iconSet = null;
    
    private ?string $color = null;
    
    private ?string $shape = null;
    
    private ?UxonObject $portsUxon = null;
    
    private ?array $ports = null;
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphNodeInterface::getTypeName()
     */
    public function getTypeName() : string
    {
        return $this->typeName ?? $this->getTypeNameDefault();
    }
    
    /**
     * Returns the type name used if none is configured explicitly
     * 
     * @return string
     */
    protected function getTypeNameDefault() : string
    {
        return 'Sketch node';
    }
    
    /**
     * Name of the node type shown in the sidebar of the editor - e.g. `Approval`.
     * 
     * Use this property to fake the type of a node, that is not implemented yet.
     * 
     * @uxon-property type_name
     * @uxon-type string
     * @uxon-default Sketch node
     * 
     * @param string $value
     * @return SketchNode
     */
    public function setTypeName(?string $value) : SketchNode
    {
        $this->typeName = $value;
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphNodeInterface::getIcon()
     */
    public function getIcon() : ?string
    {
        return $this->icon;
    }
    
    /**
     * Icon to show in the node
     * 
     * @uxon-property icon
     * @uxon-type icon
     * 
     * @param string $value
     * @return SketchNode
     */
    public function setIcon(?string $value) : SketchNode
    {
        $this->icon = $value;
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphNodeInterface::getIconSet()
     */
    public function getIconSet() : ?string
    {
        return $this->iconSet;
    }
    
    /**
     * Icon set of the `icon` if it is not from the default icon set
     * 
     * Use `svg` if the `icon` is SVG markup, that should take the color of the node, or `svg_colored` to
     * keep the colors of the SVG. SVG markup in `icon` is also detected without an icon set (monochrome).
     * 
     * @uxon-property icon_set
     * @uxon-type string
     * 
     * @param string $value
     * @return SketchNode
     */
    public function setIconSet(?string $value) : SketchNode
    {
        $this->iconSet = $value;
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphNodeInterface::getColor()
     */
    public function getColor() : ?string
    {
        return $this->color;
    }
    
    /**
     * Color of the node - e.g. `#8873a8`
     * 
     * @uxon-property color
     * @uxon-type color
     * 
     * @param string $value
     * @return SketchNode
     */
    public function setColor(?string $value) : SketchNode
    {
        $this->color = $value;
        return $this;
    }
    
    /**
     * Returns the outline of the node in the diagram: `rounded` (default), `start` or `end`
     * 
     * @return string
     */
    public function getShape() : string
    {
        return $this->shape ?? $this->getShapeDefault();
    }
    
    /**
     * Returns the shape used if none is configured explicitly
     * 
     * @return string
     */
    protected function getShapeDefault() : string
    {
        return NodeShapeDataType::ROUNDED;
    }
    
    /**
     * Outline of the node in the diagram - e.g. to make start and end nodes easy to recognize
     * 
     * - `rounded` (default) - a rectangle with rounded corners
     * - `start` - pointed to the right like an arrow: use it for nodes, that start a workflow
     * - `end` - pointed to the left: use it for nodes, that end a workflow
     * 
     * The ports on the pointed side should be single ones - they are placed at the tip.
     * 
     * See `NodeShapeDataType` for the list of available shapes.
     * 
     * @uxon-property shape
     * @uxon-type [rounded,start,end]
     * @uxon-default rounded
     * 
     * @param string|NULL $value
     * @return SketchNode
     */
    public function setShape(?string $value) : SketchNode
    {
        $value = ($value === null || $value === '') ? null : NodeShapeDataType::cast($value);
        // The default is not stored - the editor sends it back along with everything else
        $this->shape = ($value === $this->getShapeDefault() ? null : $value);
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphNodeInterface::getPorts()
     */
    public function getPorts() : array
    {
        if ($this->ports === null) {
            $portsUxon = $this->portsUxon ?? $this->getPortsDefaultUxon();
            $ports = [];
            foreach ($portsUxon->getPropertiesAll() as $portUxon) {
                $port = $this->createPort($portUxon);
                if (array_key_exists($port->getAlias(), $ports)) {
                    throw new NodeGraphValidationError($this->getGraph(), $this->getWorkbench()->getCoreApp()->getTranslator()->translate('WORKFLOWS.ERROR.DUPLICATE_PORT_ALIAS', [
                        '%node%' => $this->getName(),
                        '%port%' => $port->getAlias()
                    ]));
                }
                $ports[$port->getAlias()] = $port;
            }
            $this->ports = $ports;
        }
        return array_values($this->ports);
    }
    
    /**
     * Creates a port from its UXON: simple nodes use ports, groups use gates
     * 
     * @param UxonObject $uxon
     * @return GraphPortInterface
     */
    protected function createPort(UxonObject $uxon) : GraphPortInterface
    {
        return new SketchPort($this, $uxon);
    }
    
    /**
     * Returns the name of the UXON property, that holds the ports of this node: `ports` or `gates`
     * 
     * @return string
     */
    protected function getPortsUxonPropertyName() : string
    {
        return 'ports';
    }
    
    /**
     * Sets the UXON of the ports or gates of this node
     * 
     * @param UxonObject|NULL $uxon
     * @return SketchNode
     */
    protected function setPortsUxon(?UxonObject $uxon) : SketchNode
    {
        $this->portsUxon = $uxon;
        $this->ports = null;
        return $this;
    }
    
    /**
     * Returns the UXON of the ports used if none are configured explicitly
     * 
     * @return UxonObject
     */
    protected function getPortsDefaultUxon() : UxonObject
    {
        return new UxonObject([
            ['alias' => 'in', 'direction' => GraphPortInterface::DIRECTION_IN, 'position' => GraphPortInterface::POSITION_LEFT],
            ['alias' => 'out', 'direction' => GraphPortInterface::DIRECTION_OUT, 'position' => GraphPortInterface::POSITION_RIGHT]
        ]);
    }
    
    /**
     * Ports, that edges can connect to. Defaults to an in-port `in` on the left and an out-port `out` on the right.
     * 
     * Each port needs an `alias`, that is unique within this node. Use `direction` to define, if edges
     * lead to the port (`in`) or start from it (`out`), and `position` to place it on a side of the node.
     * 
     * Ports are small dots, that can only be connected from the outside. Groups and loops have `gates` 
     * instead.
     * 
     * @uxon-property ports
     * @uxon-type \exface\Core\Workflows\Ports\SketchPort[]
     * @uxon-template [{"alias": "in", "direction": "in", "position": "left"}, {"alias": "out", "direction": "out", "position": "right"}]
     * 
     * @param UxonObject $arrayOfPorts
     * @return SketchNode
     */
    public function setPorts(?UxonObject $arrayOfPorts) : SketchNode
    {
        return $this->setPortsUxon($arrayOfPorts);
    }
    
    /**
     * Sketch nodes are no groups - use the GroupNode or SketchGroupNode for groups
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphNodeInterface::isGroup()
     */
    public function isGroup() : bool
    {
        return false;
    }
    
    /**
     * Adds the shape for the editor if it differs from the regular rounded one - even if it is only a default
     * 
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\Workflows\AbstractGraphNode::exportUxonObject()
     */
    public function exportUxonObject()
    {
        $uxon = parent::exportUxonObject();
        if (! $uxon->hasProperty('shape') && $this->getShape() !== NodeShapeDataType::ROUNDED) {
            $uxon->setProperty('shape', $this->getShape());
        }
        return $uxon;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphNodeInterface::exportUxonConfig()
     */
    public function exportUxonConfig() : UxonObject
    {
        $uxon = new UxonObject();
        if ($this->typeName !== null) {
            $uxon->setProperty('type_name', $this->typeName);
        }
        if ($this->icon !== null) {
            $uxon->setProperty('icon', $this->icon);
        }
        if ($this->iconSet !== null) {
            $uxon->setProperty('icon_set', $this->iconSet);
        }
        if ($this->color !== null) {
            $uxon->setProperty('color', $this->color);
        }
        if ($this->shape !== null) {
            $uxon->setProperty('shape', $this->shape);
        }
        $ports = [];
        foreach ($this->getPorts() as $port) {
            $ports[] = $port->exportUxonObject()->toArray();
        }
        $uxon->setProperty($this->getPortsUxonPropertyName(), $ports);
        return $this->exportCustomUxonProperties($uxon);
    }
}
