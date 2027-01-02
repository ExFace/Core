<?php
namespace exface\Core\CommonLogic\Actions;

use exface\Core\Interfaces\Actions\ActionInterface;
use exface\Core\Interfaces\Actions\ActionEffectInterface;
use exface\Core\Interfaces\Model\MetaObjectInterface;
use exface\Core\Interfaces\Model\MetaRelationPathInterface;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\CommonLogic\Model\MetaObjectEffect;
use exface\Core\Factories\RelationPathFactory;
use exface\Core\Interfaces\WorkbenchInterface;
use exface\Core\Exceptions\Actions\ActionConfigurationError;

/**
 * An action can have one or more effects, each indicating that it modifies a meta object.
 * 
 * Action effects allow the workbench to better understand, what actions do. In particular,
 * they indicate, what data might have changed after an action was performed. 
 * 
 * **NOTE:** an effect on a specific object, does not guarantee, that it will be changed every
 * time the action is performed - it only means, the action **can** modify that object.
 * 
 * Whether the modification takes place or not depends on the logic of the action, the input
 * data, behaviors of other effect object etc. - in many cases, we can't even really know
 * what exactly happens because actions may trigger logic in external systems, DB-triggers, 
 * etc. 
 * 
 * This is why action effects are part of the action model and can be manually added manually 
 * to tell the workbench, that the action is likely to effect an object even if that is 
 * not obvious.
 *
 * Set `effected_object` to an object alias, or `relation_path_to_effected_object` to a relation from
 * the action's object. The optional `name` defaults to the triggering widget caption or action name.
 * Set `handles_changes` only when the action explicitly handles (or does not handle) pending edits.
 *
 * ```json
 * {
 *     "name": "Orders changed",
 *     "effected_object": "my.App.ORDER",
 *     "relation_path_to_effected_object": "ORDER",
 *     "handles_changes": false
 * }
 *
 * ```
 *
 * This example lists all supported properties. A relation path resolves the target relative to the
 * action's object and is preserved when exporting. A relation path marks the effect as derived - it is
 * only a consequence of an action on a related object. Use it alone if the effected object is the end of
 * the path. Use it together with `effected_object` if the effected object inherits from the end of the
 * path: e.g. the relation points to a base object, but widgets on a child object are to be notified.
 * Without a relation path the effect counts as a direct hit on `effected_object`.
 * 
 * @author andrej.kabachnik
 *
 */
class ActionEffect extends MetaObjectEffect implements ActionEffectInterface
{
    private $action = null;
    
    private $effectedObjectRelationPath = null;

    /**
     * 
     * @param ActionInterface $action
     * @param UxonObject $uxon
     */
    public function __construct(ActionInterface $action, UxonObject $uxon)
    {
        $this->action = $action;
        $this->importUxonObject($uxon);
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Actions\ActionEffectInterface::getName()
     */
    public function getName() : string
    {
        if (!$this->hasName()) {
            $name = null;
            if ($this->getAction()->isDefinedInWidget()) {
                $name = $this->getAction()->getWidgetDefinedIn()->getCaption();
            }
            if ($name === null) {
                $name = $this->getAction()->getName();
            }
            if ($name !== null) {
                $this->setName($name);
            }
        }
        return parent::getName();
    }
    
    /**
     * The name of the effect (name of the action by default).
     * 
     * This name will be used whenever action effects are listed - e.g. in offline action
     * queues, etc.
     * 
     * @uxon-property name
     * @uxon-type string
     * 
     * @param string $value
     * @return ActionEffectInterface
     */
    protected function setName(string $value) : ActionEffectInterface
    {
        parent::setName($value);
        return $this;
    }

    /**
     * 
     * {@inheritDoc}
     * @see MetaObjectEffect::resolveEffectedObject()
     */
    protected function resolveEffectedObject() : MetaObjectInterface
    {
        if ($this->effectedObjectRelationPath !== null) {
            return $this->getRelationPathToEffectedObject()->getEndObject();
        }
        throw new ActionConfigurationError($this->getAction(), 'Cannot determin meta object for action effect "' . $this->getName() . '": either specify `effected_object` or `relation_path_to_effected_object` in the configuration of the effect!');
    }
    
    /**
     * Full alias of the object effected by the action (with namespace)
     * 
     * If the action's object reaches the effected object via an inherited relation, set this property
     * together with `relation_path_to_effected_object`: the relation path ends at the parent object, while
     * `effected_object` is the inheriting object that widgets are showing.
     * 
     * @uxon-property effected_object
     * @uxon-type metamodel:object
     * 
     * @param string $selector
     * @return ActionEffectInterface
     */
    protected function setEffectedObject(string $selector) : ActionEffectInterface
    {
        parent::setEffectedObject($selector);
        return $this;
    }

    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Actions\ActionEffectInterface::getAction()
     */
    public function getAction() : ActionInterface
    {
        return $this->action;
    }

    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Actions\ActionEffectInterface::getRelationPathToEffectedObject()
     */
    public function getRelationPathToEffectedObject() : ?MetaRelationPathInterface
    {
        return $this->effectedObjectRelationPath === null ? null : RelationPathFactory::createFromString($this->getAction()->getMetaObject(), $this->effectedObjectRelationPath);
    }
    
    /**
     * Relation path from the actions object to the effected object
     * 
     * A relation path marks the effect as derived (secondary). If the effected object inherits from the
     * end of the path, also set `effected_object`.
     * 
     * @uxon-property relation_path_to_effected_object
     * @uxon-type metamodel:relation
     * 
     * @param string $value
     * @return ActionEffectInterface
     */
    protected function setRelationPathToEffectedObject(string $value) : ActionEffectInterface
    {
        $this->resetResolvedEffectedObject();
        $this->effectedObjectRelationPath = $value;
        return $this;
    }

    /**
     * {@inheritDoc}
     * @see MetaObjectEffect::validateEffectedObject()
     *
     * If both `effected_object` and a relation path are set, the effected object must be the end
     * of the path or inherit from it. This runs once, when the object is resolved first.
     */
    protected function validateEffectedObject(MetaObjectInterface $object) : void
    {
        if ($this->effectedObjectRelationPath === null || ! $this->hasEffectedObjectSelector()) {
            return;
        }
        $endObject = $this->getRelationPathToEffectedObject()->getEndObject();
        if (! $object->is($endObject)) {
            throw new ActionConfigurationError($this->getAction(), 'Invalid action effect "' . $this->getName() . '": `effected_object` "' . $object->getAliasWithNamespace() . '" must be the object at the end of `relation_path_to_effected_object` ("' . $endObject->getAliasWithNamespace() . '") or inherit from it!');
        }
    }
    
    /**
     * {@inheritDoc}
     * @see MetaObjectEffect::exportObjectReference()
     */
    protected function exportObjectReference(UxonObject $uxon) : void
    {
        if ($this->effectedObjectRelationPath !== null) {
            $uxon->setProperty('relation_path_to_effected_object', $this->effectedObjectRelationPath);
            if ($this->hasEffectedObjectSelector()) {
                parent::exportObjectReference($uxon);
            }
        } else {
            parent::exportObjectReference($uxon);
        }
    }

    /**
     * Set to TRUE to make widgets assume, that this action will save their changes or to FALSE to explicitly ignore this action
     *
     * @uxon-property handles_changes
     * @uxon-type boolean
     *
     * @param bool $trueOrFalse
     * @return ActionEffectInterface
     */
    protected function setHandlesChanges(bool $trueOrFalse) : ActionEffectInterface
    {
        parent::setHandlesChanges($trueOrFalse);
        return $this;
    }

    /**
     * 
     * @return WorkbenchInterface
     */
    public function getWorkbench() : WorkbenchInterface
    {
        return $this->getAction()->getWorkbench();
    }
}