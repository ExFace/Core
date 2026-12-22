<?php
namespace exface\Core\Workflows\Implications;

use exface\Core\CommonLogic\UxonObject;
use exface\Core\Interfaces\Workflows\GraphNodeInterface;

/**
 * Shows, that data is locked by a node - e.g. it cannot be edited or deleted in a certain state.
 * 
 * The tooltip lists all restrictions: disabled editing, disabled deleting and read-only attributes.
 * 
 * This implication is created by node prototypes from their configuration (see `fromRestrictions()`) - it
 * is not configurable via UXON directly.
 * 
 * @author Andrej Kabachnik
 *
 */
class LockImplication extends GenericImplication
{
    const ALIAS_DEFAULT = 'lock';
    
    const ICON_DEFAULT = 'lock';
    
    /**
     * Creates a lock implication for the given restrictions or returns NULL if there are none
     * 
     * @param GraphNodeInterface $node
     * @param bool $editingDisabled
     * @param bool $deletingDisabled
     * @param string[] $readOnlyAttributeAliases
     * @return LockImplication|NULL
     */
    public static function fromRestrictions(GraphNodeInterface $node, bool $editingDisabled, bool $deletingDisabled, array $readOnlyAttributeAliases = []) : ?LockImplication
    {
        $translator = $node->getWorkbench()->getCoreApp()->getTranslator();
        $lines = [];
        if ($editingDisabled) {
            $lines[] = $translator->translate('WORKFLOWS.IMPLICATION.LOCK_EDITING');
        }
        if ($deletingDisabled) {
            $lines[] = $translator->translate('WORKFLOWS.IMPLICATION.LOCK_DELETING');
        }
        if (! empty($readOnlyAttributeAliases)) {
            $lines[] = $translator->translate('WORKFLOWS.IMPLICATION.LOCK_ATTRIBUTES', [
                '%attributes%' => implode(', ', $readOnlyAttributeAliases)
            ]);
        }
        if (empty($lines)) {
            return null;
        }
        return new self($node, new UxonObject([
            'alias' => self::ALIAS_DEFAULT,
            'name' => $translator->translate('WORKFLOWS.IMPLICATION.LOCK'),
            'description' => implode("\n", $lines),
            'icon' => self::ICON_DEFAULT
        ]));
    }
}
