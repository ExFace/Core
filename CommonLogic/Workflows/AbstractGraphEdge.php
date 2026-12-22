<?php
namespace exface\Core\CommonLogic\Workflows;

use exface\Core\CommonLogic\Traits\ICanBeConvertedToUxonTrait;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\Interfaces\Workflows\GraphEdgeInterface;
use exface\Core\Interfaces\Workflows\NodeGraphInterface;
use exface\Core\Uxon\NodeGraphSchema;

/**
 * Base class for edge prototypes with the properties common to all edges
 * 
 * Common UXON properties of all edges are `name`, `description`, `from_node_alias`, `from_port_alias`,
 * `to_node_alias`, `to_port_alias`, `attributes` and `diagram`. Everything else is prototype-specific
 * configuration and is exported via `exportUxonConfig()`.
 * 
 * @author Andrej Kabachnik
 *
 */
abstract class AbstractGraphEdge implements GraphEdgeInterface
{
    use ICanBeConvertedToUxonTrait {
        importUxonObject as importUxonObjectViaTrait;
    }
    
    /**
     * UXON properties common to all edges - everything else is the prototype-specific configuration
     */
    const COMMON_PROPERTIES = ['class', 'name', 'description', 'from_node_alias', 'from_port_alias', 'to_node_alias', 'to_port_alias', 'attributes', 'diagram'];
    
    /**
     * Read-only properties - they are ignored when importing UXON. The `editable` flag is also ignored unless
     * the prototype has a `setEditable()` method - see `importUxonObject()`.
     */
    const READ_ONLY_PROPERTIES = ['class'];
    
    private NodeGraphInterface $graph;
    
    private ?string $name = null;
    
    private ?string $description = null;
    
    private ?string $fromNodeAlias = null;
    
    private ?string $fromPortAlias = null;
    
    private ?string $toNodeAlias = null;
    
    private ?string $toPortAlias = null;
    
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
        // The class is handled by the factory
        $skip_property_names = array_merge($skip_property_names, self::READ_ONLY_PROPERTIES);
        // The editor sends the `editable` flag of every edge back, but only some prototypes can be told whether
        // they are editable. For all others, it is derived from their configuration.
        if (! method_exists($this, 'setEditable')) {
            $skip_property_names[] = 'editable';
        }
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
     * @see \exface\Core\Interfaces\Workflows\GraphEdgeInterface::getGraph()
     */
    public function getGraph() : NodeGraphInterface
    {
        return $this->graph;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphEdgeInterface::getName()
     */
    public function getName() : ?string
    {
        return $this->name;
    }
    
    /**
     * Label of the edge shown in the diagram
     * 
     * @uxon-property name
     * @uxon-type string
     * 
     * @param string|NULL $value
     * @return GraphEdgeInterface
     */
    public function setName(?string $value) : GraphEdgeInterface
    {
        $this->name = ($value === '' ? null : $value);
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphEdgeInterface::getDescription()
     */
    public function getDescription() : ?string
    {
        return $this->description;
    }
    
    /**
     * Explains, what this connection means - shown in the sidebar of the editor
     * 
     * @uxon-property description
     * @uxon-type string
     * @uxon-translatable true
     * 
     * @param string|NULL $value
     * @return GraphEdgeInterface
     */
    public function setDescription(?string $value) : GraphEdgeInterface
    {
        $this->description = ($value === '' ? null : $value);
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphEdgeInterface::getFromNodeAlias()
     */
    public function getFromNodeAlias() : string
    {
        return $this->fromNodeAlias ?? '';
    }
    
    /**
     * Alias of the node, the edge starts from
     * 
     * @uxon-property from_node_alias
     * @uxon-type string
     * @uxon-required true
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphEdgeInterface::setFromNodeAlias()
     */
    public function setFromNodeAlias(string $alias) : GraphEdgeInterface
    {
        $this->fromNodeAlias = $alias;
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphEdgeInterface::getFromPortAlias()
     */
    public function getFromPortAlias() : string
    {
        return $this->fromPortAlias ?? '';
    }
    
    /**
     * Alias of the out-port of the from-node
     * 
     * @uxon-property from_port_alias
     * @uxon-type string
     * @uxon-required true
     * 
     * @param string $alias
     * @return GraphEdgeInterface
     */
    public function setFromPortAlias(string $alias) : GraphEdgeInterface
    {
        $this->fromPortAlias = $alias;
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphEdgeInterface::getToNodeAlias()
     */
    public function getToNodeAlias() : string
    {
        return $this->toNodeAlias ?? '';
    }
    
    /**
     * Alias of the node, the edge leads to
     * 
     * @uxon-property to_node_alias
     * @uxon-type string
     * @uxon-required true
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphEdgeInterface::setToNodeAlias()
     */
    public function setToNodeAlias(string $alias) : GraphEdgeInterface
    {
        $this->toNodeAlias = $alias;
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphEdgeInterface::getToPortAlias()
     */
    public function getToPortAlias() : string
    {
        return $this->toPortAlias ?? '';
    }
    
    /**
     * Alias of the in-port of the to-node
     * 
     * @uxon-property to_port_alias
     * @uxon-type string
     * @uxon-required true
     * 
     * @param string $alias
     * @return GraphEdgeInterface
     */
    public function setToPortAlias(string $alias) : GraphEdgeInterface
    {
        $this->toPortAlias = $alias;
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphEdgeInterface::getAttributes()
     */
    public function getAttributes() : UxonObject
    {
        return $this->attributes ?? new UxonObject();
    }
    
    /**
     * Data of the storage record behind the edge - managed by the graph prototype and the NodeEditor
     * 
     * @uxon-property attributes
     * @uxon-type object
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphEdgeInterface::setAttributes()
     */
    public function setAttributes(?UxonObject $data) : GraphEdgeInterface
    {
        $this->attributes = $data;
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphEdgeInterface::getDiagram()
     */
    public function getDiagram() : UxonObject
    {
        return $this->diagram ?? new UxonObject();
    }
    
    /**
     * Waypoints and other presentation properties of the edge - managed by the NodeEditor
     * 
     * @uxon-property diagram
     * @uxon-type object
     * 
     * @param UxonObject $value
     * @return GraphEdgeInterface
     */
    public function setDiagram(?UxonObject $value) : GraphEdgeInterface
    {
        $this->diagram = $value;
        return $this;
    }
    
    /**
     * Edges are editable by default - prototypes override this if there is nothing to edit
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphEdgeInterface::isEditable()
     */
    public function isEditable() : bool
    {
        return true;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\iCanBeConvertedToUxon::exportUxonObject()
     */
    public function exportUxonObject()
    {
        $uxon = new UxonObject([
            'class' => '\\' . get_class($this)
        ]);
        if ($this->name !== null) {
            $uxon->setProperty('name', $this->name);
        }
        if ($this->description !== null) {
            $uxon->setProperty('description', $this->description);
        }
        $uxon->setProperty('from_node_alias', $this->getFromNodeAlias());
        $uxon->setProperty('from_port_alias', $this->getFromPortAlias());
        $uxon->setProperty('to_node_alias', $this->getToNodeAlias());
        $uxon->setProperty('to_port_alias', $this->getToPortAlias());
        foreach ($this->exportUxonConfig()->getPropertiesAll() as $prop => $val) {
            $uxon->setProperty($prop, $val);
        }
        if (! $this->isEditable()) {
            $uxon->setProperty('editable', false);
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
