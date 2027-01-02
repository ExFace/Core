<?php
namespace exface\Core\CommonLogic\Model;

use exface\Core\CommonLogic\Traits\ImportUxonObjectTrait;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\Exceptions\UnexpectedValueException;
use exface\Core\Factories\MetaObjectFactory;
use exface\Core\Interfaces\Model\MetaObjectEffectInterface;
use exface\Core\Interfaces\Model\MetaObjectInterface;
use exface\Core\Interfaces\WorkbenchInterface;

/**
 * Describes a possible data change to an object without requiring an action.
 *
 * Use object effects to notify widgets about data changed by tools or other non-action operations.
 * The supplied object is used directly unless `effected_object` overrides it. Set `handles_changes`
 * to FALSE when the operation does not save pending widget edits; omit it to leave this unspecified.
 * An optional `name` labels the effect; export always includes it, using an empty string if unnamed.
 * Effects do not guarantee that data changed or was committed.
 * 
 * Effects can be exported as UXON. This is particularly helpful when passing them to UI facades as
 * JS objects.
 *
 * ```json
 * {
 *     "name": "Orders changed",
 *     "effected_object": "my.App.ORDER",
 *     "handles_changes": false
 * }
 * 
 * ```
 *
 * @author Andrej Kabachnik
 */
class MetaObjectEffect implements MetaObjectEffectInterface
{
    use ImportUxonObjectTrait;

    private ?string $name = null;
    private ?MetaObjectInterface $effectedObject = null;
    private ?string $effectedObjectAlias = null;
    private ?bool $handlesChanges = null;
    private WorkbenchInterface $workbench;

    /**
     * Creates an effect from an already available object without resolving its alias again.
     *
     * @param MetaObjectInterface $object
     * @param UxonObject|null $uxon
     */
    public function __construct(MetaObjectInterface $object, ?UxonObject $uxon = null)
    {
        $this->effectedObject = $object;
        $this->workbench = $object->getWorkbench();
        if ($uxon !== null) {
            $this->importUxonObject($uxon);
        }
    }

    /**
     * {@inheritDoc}
     * @see MetaObjectEffectInterface::getName()
     */
    public function getName() : string
    {
        return $this->name ?? '';
    }

    /**
     * Returns whether a name has been supplied, including an explicitly empty name.
     *
     * @return bool
     */
    protected function hasName() : bool
    {
        return $this->name !== null;
    }

    /**
     * Optional display name for lists of effects.
     *
     * @uxon-property name
     * @uxon-type string
     *
     * @param string $value
     * @return MetaObjectEffectInterface
     */
    protected function setName(string $value) : MetaObjectEffectInterface
    {
        $this->name = $value;
        return $this;
    }

    /**
     * {@inheritDoc}
     * @see MetaObjectEffectInterface::getEffectedObject()
     */
    public function getEffectedObject() : MetaObjectInterface
    {
        if ($this->effectedObject === null) {
            $object = $this->effectedObjectAlias !== null
                ? MetaObjectFactory::createFromString($this->getWorkbench(), $this->effectedObjectAlias)
                : $this->resolveEffectedObject();
            // Validate only once - the result is cached below
            $this->validateEffectedObject($object);
            $this->effectedObject = $object;
        }
        return $this->effectedObject;
    }

    /**
     * Hook for specialized effects to check a freshly resolved object before it is cached.
     *
     * @param MetaObjectInterface $object
     * @return void
     */
    protected function validateEffectedObject(MetaObjectInterface $object) : void
    {
    }

    /**
     * Resolves an object implied by a specialized effect rather than an explicit object selector.
     *
     * @return MetaObjectInterface
     * @throws UnexpectedValueException
     */
    protected function resolveEffectedObject() : MetaObjectInterface
    {
        throw new UnexpectedValueException('Cannot determine meta object for effect "' . $this->getName() . '".');
    }

    /**
     * Full alias or UID of the affected object; overrides the object supplied at creation.
     *
     * @uxon-property effected_object
     * @uxon-type metamodel:object
     *
     * @param string $selector
     * @return MetaObjectEffectInterface
     */
    protected function setEffectedObject(string $selector) : MetaObjectEffectInterface
    {
        $this->effectedObject = null;
        $this->effectedObjectAlias = $selector;
        return $this;
    }

    /**
     * Returns TRUE if an object selector was explicitly set via `effected_object`.
     *
     * @return bool
     */
    protected function hasEffectedObjectSelector() : bool
    {
        return $this->effectedObjectAlias !== null;
    }

    /**
     * Drops the cached object so it gets resolved again, but keeps an explicit object selector.
     *
     * @return void
     */
    protected function resetResolvedEffectedObject() : void
    {
        $this->effectedObject = null;
    }

    /**
     * TRUE means pending widget edits were saved; FALSE means they must not be treated as saved.
     *
     * Omit this property when change handling is unspecified.
     *
     * @uxon-property handles_changes
     * @uxon-type boolean
     *
     * @param bool $value
     * @return MetaObjectEffectInterface
     */
    protected function setHandlesChanges(bool $value) : MetaObjectEffectInterface
    {
        $this->handlesChanges = $value;
        return $this;
    }

    /**
     * Returns whether the operation handles pending widget edits, or NULL if unspecified.
     *
     * @return bool|null
     */
    public function willHandleChanges() : ?bool
    {
        return $this->handlesChanges;
    }

    /**
     * {@inheritDoc}
     * @see MetaObjectEffectInterface::exportUxonObject()
     *
     * Exports resolved state, not just imported configuration, so directly supplied objects are included.
     */
    public function exportUxonObject()
    {
        $uxon = new UxonObject(['name' => $this->getName()]);
        $this->exportObjectReference($uxon);
        if ($this->willHandleChanges() !== null) {
            $uxon->setProperty('handles_changes', $this->willHandleChanges());
        }
        return $uxon;
    }

    /**
     * Exports the target reference; specialized effects may preserve a relative reference instead.
     *
     * @param UxonObject $uxon
     * @return void
     */
    protected function exportObjectReference(UxonObject $uxon) : void
    {
        $uxon->setProperty('effected_object', $this->getEffectedObject()->getAliasWithNamespace());
    }

    /**
     * Returns the workbench used to resolve object selectors.
     *
     * @return WorkbenchInterface
     */
    public function getWorkbench() : WorkbenchInterface
    {
        return $this->workbench;
    }
}