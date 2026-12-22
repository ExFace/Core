<?php
namespace exface\Core\CommonLogic\Workflows;

use exface\Core\CommonLogic\UxonObject;
use exface\Core\Interfaces\Model\BehaviorInterface;

/**
 * Common logic for behaviors, that can be shown and edited as node graphs - see `NodeGraphImplementationInterface`.
 * 
 * Adds the UXON property `_diagram`, where the NodeEditor saves positions of nodes and routes of edges in the 
 * behavior configuration. The behavior itself does not use it.
 * 
 * @author Andrej Kabachnik
 *
 */
trait NodeGraphBehaviorTrait
{
    private ?UxonObject $nodeGraphDiagram = null;
    
    /**
     * Positions of nodes and routes of edges in the graph of this behavior - managed by the NodeEditor.
     * 
     * Open the behavior in the graph editor to change these properties. Editing them manually has no
     * effect on the logic of the behavior - only on the visualization.
     * 
     * @uxon-property _diagram
     * @uxon-type object
     * 
     * @param UxonObject $value
     * @return BehaviorInterface
     */
    public function setDiagram(UxonObject $value) : BehaviorInterface
    {
        $this->nodeGraphDiagram = $value;
        return $this;
    }
    
    /**
     * Returns the diagram information saved by the NodeEditor or NULL if there is none
     * 
     * @return UxonObject|NULL
     */
    public function getDiagramUxon() : ?UxonObject
    {
        return $this->nodeGraphDiagram;
    }
    
    /**
     * Returns the UID of this behavior in the metamodel or NULL if it is not part of the model of its object
     * 
     * Behaviors do not know their UID, but the behavior list of their object does.
     * 
     * @return string|NULL
     */
    protected function findModelUid() : ?string
    {
        foreach ($this->getObject()->getBehaviors()->getAll() as $uid => $behavior) {
            if ($behavior === $this && is_string($uid)) {
                return $uid;
            }
        }
        return null;
    }
}
