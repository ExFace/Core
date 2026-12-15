<?php
namespace exface\Core\Factories;

use exface\Core\CommonLogic\Model\MetaObjectEffect;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\Interfaces\Model\MetaObjectEffectInterface;
use exface\Core\Interfaces\Model\MetaObjectInterface;

/**
 * Creates object effects independently of actions.
 *
 * @author GitHub Copilot
 */
abstract class MetaObjectEffectFactory extends AbstractStaticFactory
{
    /**
     * Creates an effect without loading the supplied object again.
     *
     * @param MetaObjectInterface $object
     * @param string|null $effectName
     * @param bool|null $willHandleChanges
     * @return MetaObjectEffectInterface
     */
    public static function createForEffectedObject(
        MetaObjectInterface $object,
        ?string $effectName = null,
        ?bool $willHandleChanges = null
    ) : MetaObjectEffectInterface {
        $uxon = new UxonObject();
        if ($effectName !== null) {
            $uxon->setProperty('name', $effectName);
        }
        if ($willHandleChanges !== null) {
            $uxon->setProperty('handles_changes', $willHandleChanges);
        }
        return new MetaObjectEffect($object, $uxon);
    }
}
