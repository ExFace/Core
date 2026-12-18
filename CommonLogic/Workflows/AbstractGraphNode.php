<?php
namespace exface\Core\CommonLogic\Workflows;

use exface\Core\CommonLogic\Traits\ICanBeConvertedToUxonTrait;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\Exceptions\Workflows\NodeGraphValidationError;
use exface\Core\Interfaces\Workflows\GraphNodeInterface;
use exface\Core\Interfaces\Workflows\GraphPortInterface;
use exface\Core\Interfaces\Workflows\NodeGraphInterface;
use exface\Core\Uxon\NodeGraphSchema;

/**
 * Base class for node prototypes with the properties common to all nodes
 * 
 * Common UXON properties of all nodes are `alias`, `name`, `description`, `group_parent_alias`,
 * `attributes` and `diagram`. Everything else is prototype-specific configuration and is
 * exported via `exportUxonConfig()`.
 * 
 * @author Andrej Kabachnik
 *
 */
abstract class AbstractGraphNode implements GraphNodeInterface
{
    use ICanBeConvertedToUxonTrait {
        importUxonObject as importUxonObjectViaTrait;
    }
    
    /**
     * UXON properties common to all nodes - everything else is the prototype-specific configuration
     */
    const COMMON_PROPERTIES = ['class', 'alias', 'name', 'description', 'group_parent_alias', 'attributes', 'diagram'];
    
    /**
     * Read-only properties exported for the NodeEditor - they are ignored when importing UXON
     */
    const READ_ONLY_PROPERTIES = ['class', 'is_group', 'type_caption', 'pinned', 'pinned_port_alias', 'icon_only', 'group_kind', 'required_members'];
    
    /**
     * Pinned nodes are placed by the editor on the inner left or right edge of their group
     */
    const PINNED_LEFT = 'left';
    const PINNED_RIGHT = 'right';
    
    /**
     * Group kinds, that the editor draws differently from regular groups
     */
    const GROUP_KIND_LOOP = 'loop';
    
    private NodeGraphInterface $graph;
    
    private ?string $alias = null;
    
    private ?string $name = null;
    
    private ?string $description = null;
    
    private ?string $groupParentAlias = null;
    
    private ?UxonObject $attributes = null;
    
    private ?UxonObject $diagram = null;
    
    /**
     * 
     * @param NodeGraphInterface $graph
     * @param UxonObject|NULL $uxon
     */
    public function __construct(NodeGraphInterface $graph, ?UxonObject $uxon = null)
    {
        $this->graph = $graph;
        if ($uxon !== null) {
            $this->importUxonObject($uxon);
        }
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\iCanBeConvertedToUxon::getUxonSchemaClass()
     */
    public static function getUxonSchemaClass() : ?string
    {
        return NodeGraphSchema::class;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\Traits\ICanBeConvertedToUxonTrait::importUxonObject()
     */
    public function importUxonObject(UxonObject $uxon, array $skip_property_names = array())
    {
        // The class is handled by the factory, other read-only properties are only there for the editor
        $skip_property_names = array_merge($skip_property_names, static::READ_ONLY_PROPERTIES);
        $this->importUxonObjectViaTrait($uxon, $skip_property_names);
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\WorkbenchDependantInterface::getWorkbench()
     */
    public function getWorkbench()
    {
        return $this->graph->getWorkbench();
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphNodeInterface::getGraph()
     */
    public function getGraph() : NodeGraphInterface
    {
        return $this->graph;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphNodeInterface::getAlias()
     */
    public function getAlias() : ?string
    {
        return $this->alias;
    }
    
    /**
     * Identifier of the node within the graph - generated from the name automatically if not set.
     * 
     * Edges and group members reference nodes by their alias. It must be unique within the graph.
     * 
     * @uxon-property alias
     * @uxon-type string
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphNodeInterface::setAlias()
     */
    public function setAlias(?string $alias) : GraphNodeInterface
    {
        $this->alias = ($alias === '' ? null : $alias);
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphNodeInterface::getName()
     */
    public function getName() : string
    {
        return $this->name ?? $this->getTypeName();
    }
    
    /**
     * Name of the node shown in the diagram - defaults to the type of the node
     * 
     * @uxon-property name
     * @uxon-type string
     * 
     * @param string|NULL $value
     * @return GraphNodeInterface
     */
    public function setName(?string $value) : GraphNodeInterface
    {
        $this->name = ($value === '' ? null : $value);
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphNodeInterface::getDescription()
     */
    public function getDescription() : ?string
    {
        return $this->description;
    }
    
    /**
     * Explains, what the node does - shown inside the node and in the sidebar of the editor
     * 
     * @uxon-property description
     * @uxon-type string
     * @uxon-translatable true
     * 
     * @param string|NULL $value
     * @return GraphNodeInterface
     */
    public function setDescription(?string $value) : GraphNodeInterface
    {
        $this->description = ($value === '' ? null : $value);
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphNodeInterface::getGroupParentAlias()
     */
    public function getGroupParentAlias() : ?string
    {
        return $this->groupParentAlias;
    }
    
    /**
     * Alias of the group node, that contains this node
     * 
     * @uxon-property group_parent_alias
     * @uxon-type string
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphNodeInterface::setGroupParentAlias()
     */
    public function setGroupParentAlias(?string $alias) : GraphNodeInterface
    {
        $this->groupParentAlias = ($alias === '' ? null : $alias);
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphNodeInterface::getAttributes()
     */
    public function getAttributes() : UxonObject
    {
        return $this->attributes ?? new UxonObject();
    }
    
    /**
     * Data of the storage record behind the node - managed by the graph prototype and the NodeEditor
     * 
     * @uxon-property attributes
     * @uxon-type object
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphNodeInterface::setAttributes()
     */
    public function setAttributes(?UxonObject $data) : GraphNodeInterface
    {
        $this->attributes = $data;
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphNodeInterface::getDiagram()
     */
    public function getDiagram() : UxonObject
    {
        return $this->diagram ?? new UxonObject();
    }
    
    /**
     * Position, size and other presentation properties of the node - managed by the NodeEditor
     * 
     * @uxon-property diagram
     * @uxon-type object
     * 
     * @param UxonObject $value
     * @return GraphNodeInterface
     */
    public function setDiagram(?UxonObject $value) : GraphNodeInterface
    {
        $this->diagram = $value;
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphNodeInterface::hasPort()
     */
    public function hasPort(string $alias) : bool
    {
        foreach ($this->getPorts() as $port) {
            if ($port->getAlias() === $alias) {
                return true;
            }
        }
        return false;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphNodeInterface::getPort()
     */
    public function getPort(string $alias) : GraphPortInterface
    {
        foreach ($this->getPorts() as $port) {
            if ($port->getAlias() === $alias) {
                return $port;
            }
        }
        throw new NodeGraphValidationError($this->getGraph(), $this->getWorkbench()->getCoreApp()->getTranslator()->translate('WORKFLOWS.ERROR.PORT_NOT_FOUND', [
            '%node%' => $this->getName(),
            '%port%' => $alias
        ]));
    }
    
    /**
     * Returns the inner side of its group, that the node is pinned to - or NULL for regular nodes.
     * 
     * Pinned nodes are built-in parts of their group: the editor places them automatically on the
     * left or right edge of the group, connects them to a port of the group and does not let users
     * move or delete them. The loop uses them for the start of every iteration (left) and for
     * the collectors of its results (right).
     * 
     * @return string|NULL
     */
    public function getPinnedSide() : ?string
    {
        return null;
    }
    
    /**
     * Returns the alias of the port of the parent group, that a pinned node is connected to
     * 
     * @return string|NULL
     */
    public function getPinnedPortAlias() : ?string
    {
        return null;
    }
    
    /**
     * Returns TRUE if the editor should draw the node as a bare icon - without name and type
     * 
     * This is meant for pinned nodes, that are fully defined by their group - e.g. the start of a loop.
     * 
     * @return bool
     */
    public function isIconOnly() : bool
    {
        return false;
    }
    
    /**
     * Returns the kind of a group, if the editor should draw it in a special way - e.g. `loop`
     * 
     * @return string|NULL
     */
    public function getGroupKind() : ?string
    {
        return null;
    }
    
    /**
     * Returns templates (UXON) of the pinned nodes, that this group needs in order to be complete
     * 
     * The editor creates the missing ones inside the group when the group is added or changed and
     * removes pinned nodes, that are not required anymore.
     * 
     * @return UxonObject[]
     */
    public function getRequiredMembers() : array
    {
        return [];
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\iCanBeConvertedToUxon::exportUxonObject()
     */
    public function exportUxonObject()
    {
        $uxon = new UxonObject([
            'class' => '\\' . get_class($this),
            'alias' => $this->getAlias(),
            'name' => $this->getName()
        ]);
        if ($this->description !== null) {
            $uxon->setProperty('description', $this->description);
        }
        $uxon->setProperty('group_parent_alias', $this->getGroupParentAlias());
        if ($this->isGroup()) {
            $uxon->setProperty('is_group', true);
        }
        $uxon->setProperty('type_caption', $this->getTypeName());
        if (null !== $pinned = $this->getPinnedSide()) {
            $uxon->setProperty('pinned', $pinned);
            $uxon->setProperty('pinned_port_alias', $this->getPinnedPortAlias());
            if ($this->isIconOnly()) {
                $uxon->setProperty('icon_only', true);
            }
        }
        if (null !== $groupKind = $this->getGroupKind()) {
            $uxon->setProperty('group_kind', $groupKind);
        }
        $members = $this->getRequiredMembers();
        if (! empty($members)) {
            $uxon->setProperty('required_members', array_map(function (UxonObject $member) {
                return $member->toArray();
            }, $members));
        }
        // Nodes with fixed ports do not store them, but the editor needs them
        $ports = $this->getPorts();
        if (! empty($ports) && ! $uxon->hasProperty('ports') && ! $this->exportUxonConfig()->hasProperty('ports')) {
            $uxon->setProperty('ports', array_map(function (GraphPortInterface $port) {
                return $port->exportUxonObject()->toArray();
            }, $ports));
        }
        // Nodes with a fixed look do not store it, but the editor needs it
        foreach (['icon' => $this->getIcon(), 'icon_set' => $this->getIconSet(), 'color' => $this->getColor()] as $prop => $val) {
            if ($val !== null && ! $uxon->hasProperty($prop) && ! $this->exportUxonConfig()->hasProperty($prop)) {
                $uxon->setProperty($prop, $val);
            }
        }
        foreach ($this->exportUxonConfig()->getPropertiesAll() as $prop => $val) {
            $uxon->setProperty($prop, $val);
        }
        // Omit empty objects as they would be exported as empty JSON arrays
        if (! $this->getAttributes()->isEmpty()) {
            $uxon->setProperty('attributes', $this->getAttributes());
        }
        if (! $this->getDiagram()->isEmpty()) {
            $uxon->setProperty('diagram', $this->getDiagram());
        }
        return $uxon;
    }
}
