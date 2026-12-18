<?php
namespace exface\Core\CommonLogic\Workflows;

use exface\Core\CommonLogic\UxonObject;
use exface\Core\DataTypes\StringDataType;

/**
 * Makes a node or edge prototype accept any UXON property - even if it has no setter for it.
 * 
 * Generic nodes and edges are used to sketch new prototypes. Designers can draft the UXON model of the
 * future prototype right in the generic one. Properties without a setter are not interpreted: they are
 * only kept and exported with the prototype-specific configuration (`exportUxonConfig()`), so they
 * survive saving and loading the graph.
 * 
 * The class using this trait must extend `AbstractGraphNode` or `AbstractGraphEdge` and call
 * `exportCustomUxonProperties()` in its `exportUxonConfig()`.
 * 
 * @author Andrej Kabachnik
 *
 */
trait AcceptsAnyUxonPropertyTrait
{
    private ?UxonObject $customUxonProperties = null;
    
    /**
     * Imports properties, that have a setter, as usual and keeps all others as custom properties.
     * 
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\Workflows\AbstractGraphNode::importUxonObject()
     */
    public function importUxonObject(UxonObject $uxon, array $skip_property_names = array())
    {
        $skip_property_names = array_merge($skip_property_names, static::READ_ONLY_PROPERTIES);
        $unsupported = [];
        foreach ($uxon->getPropertiesAll() as $property => $value) {
            foreach ($skip_property_names as $skipName) {
                if (strcasecmp($property, $skipName) === 0) {
                    continue 2;
                }
            }
            
            if (! method_exists($this, 'set' . StringDataType::convertCaseUnderscoreToPascal($property))) {
                $this->customUxonProperties = $this->customUxonProperties ?? new UxonObject();
                $this->customUxonProperties->setProperty($property, $value);
                $unsupported[] = $property;
            }
        }
        
        // Let the regular import handle everything with a setter
        parent::importUxonObject($uxon, array_merge($skip_property_names, $unsupported));
    }
    
    /**
     * Returns the properties, that are not supported by the prototype, but were imported anyway.
     * 
     * @return UxonObject
     */
    public function getCustomUxonProperties() : UxonObject
    {
        return $this->customUxonProperties ?? new UxonObject();
    }
    
    /**
     * Adds the custom properties to the given configuration UXON without overwriting existing properties.
     * 
     * @param UxonObject $configUxon
     * @return UxonObject
     */
    protected function exportCustomUxonProperties(UxonObject $configUxon) : UxonObject
    {
        foreach ($this->getCustomUxonProperties()->getPropertiesAll() as $property => $value) {
            if (! $configUxon->hasProperty($property)) {
                $configUxon->setProperty($property, $value);
            }
        }
        return $configUxon;
    }
}
