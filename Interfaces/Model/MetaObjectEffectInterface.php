<?php
namespace exface\Core\Interfaces\Model;

use exface\Core\Interfaces\iCanBeConvertedToUxon;

/**
 * Describes a possible data change to a meta object, independently of what caused it.
 *
 * Consumers can export the effect to UXON for widget refresh notifications. An effect is not proof
 * that a transaction committed, and it does not imply that pending widget edits have been saved.
 *
 * @author GitHub Copilot
 */
interface MetaObjectEffectInterface extends iCanBeConvertedToUxon
{
    /**
     * Returns the object whose data may have changed.
     *
     * @return MetaObjectInterface
     */
    public function getEffectedObject() : MetaObjectInterface;

    /**
     * Returns the optional display name, or an empty string.
     *
     * @return string
     */
    public function getName() : string;
}
