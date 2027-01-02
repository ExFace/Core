<?php
namespace exface\Core\Workflows\Edges;

use exface\Core\CommonLogic\UxonObject;

/**
 * An edge, that represents an action - e.g. the action triggered by a button to move an object to another state.
 * 
 * The edge shows the icon and the name of its action. If the action is part of the metamodel (an object
 * action), double-clicking the edge opens the regular editor of that action. Changes made there are
 * saved together with the graph.
 * 
 * Action edges are created by graph prototypes from the configuration of other model components - e.g. from
 * transitions of a `StateMachineBehavior`. Their `attributes` contain the data of the action model 
 * (`exface.Core.OBJECT_ACTION`). Actions without a model (e.g. `exface.Core.UpdateData`) are shown,
 * but cannot be edited.
 * 
 * @author Andrej Kabachnik
 *
 */
class ActionEdge extends GenericEdge
{
    const ICON_DEFAULT = 'bolt';
    
    private ?string $actionAlias = null;
    
    /**
     * Returns the namespaced alias of the action - e.g. `my.App.ApproveDialog`
     * 
     * @return string|NULL
     */
    public function getActionAlias() : ?string
    {
        return $this->actionAlias;
    }
    
    /**
     * Namespaced alias of the action - e.g. `my.App.ApproveDialog`
     * 
     * @uxon-property action_alias
     * @uxon-type metamodel:action
     * @uxon-required true
     * 
     * @param string $value
     * @return ActionEdge
     */
    public function setActionAlias(string $value) : ActionEdge
    {
        $this->actionAlias = $value;
        return $this;
    }
    
    /**
     * Returns the UID of the action model or NULL if the action is not part of the metamodel
     * 
     * @return string|NULL
     */
    public function getActionUid() : ?string
    {
        $uid = $this->getAttributes()->getProperty('UID');
        return ($uid === null || $uid === '') ? null : $uid;
    }
    
    /**
     * Only actions from the metamodel can be edited
     * 
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\Workflows\AbstractGraphEdge::isEditable()
     */
    public function isEditable() : bool
    {
        return parent::isEditable() && $this->getActionUid() !== null;
    }
    
    /**
     * Action edges always have an icon - the icon of the action or a default one
     * 
     * {@inheritDoc}
     * @see \exface\Core\Workflows\Edges\GenericEdge::getIcon()
     */
    public function getIcon() : ?string
    {
        return parent::getIcon() ?? self::ICON_DEFAULT;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Workflows\Edges\GenericEdge::exportUxonConfig()
     */
    public function exportUxonConfig() : UxonObject
    {
        $uxon = parent::exportUxonConfig();
        $uxon->setProperty('action_alias', $this->actionAlias);
        if (! $uxon->hasProperty('icon')) {
            $uxon->setProperty('icon', $this->getIcon());
        }
        return $uxon;
    }
}
