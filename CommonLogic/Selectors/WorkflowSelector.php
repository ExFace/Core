<?php
namespace exface\Core\CommonLogic\Selectors;

use exface\Core\CommonLogic\Selectors\Traits\AliasSelectorTrait;
use exface\Core\CommonLogic\Selectors\Traits\UidSelectorTrait;
use exface\Core\DataTypes\StringDataType;
use exface\Core\Exceptions\Selectors\SelectorInvalidError;
use exface\Core\Interfaces\Selectors\AliasSelectorInterface;
use exface\Core\Interfaces\Selectors\VersionedSelectorInterface;
use exface\Core\Interfaces\Selectors\WorkflowSelectorInterface;

/**
 * Generic implementation of the WorkflowSelectorInterface.
 * 
 * Examples:
 * 
 * - `0x11f18b13a88ce7968b13025041000001` - UID
 * - `my.App.MyWorkflow` - latest version of the workflow
 * - `my.App.MyWorkflow:1.0` - exact version
 * - `my.App.MyWorkflow:^1.0` - version constraint
 * 
 * @see WorkflowSelectorInterface
 * 
 * @author Andrej Kabachnik
 *
 */
class WorkflowSelector extends AbstractSelector implements WorkflowSelectorInterface
{
    use AliasSelectorTrait;
    use UidSelectorTrait;
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Selectors\AliasSelectorInterface::isAlias()
     */
    public function isAlias()
    {
        return $this->isUid() === false;
    }
    
    /**
     * Splits the alias without the version into its namespace parts
     * 
     * {@inheritDoc}
     * @see AliasSelectorTrait::splitAlias()
     */
    protected function splitAlias(string $string) : array
    {
        $alias = $this->stripVersionFrom($string);
        if ($alias === '' || mb_substr($alias, 0, 1) === '.' || mb_substr($alias, -1) === '.') {
            throw new SelectorInvalidError('"' . $string . '" is not a valid workflow selector!');
        }
        return explode(AliasSelectorInterface::ALIAS_NAMESPACE_DELIMITER, $alias);
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Selectors\WorkflowSelectorInterface::getAliasWithNamespace()
     */
    public function getAliasWithNamespace() : string
    {
        return $this->stripVersionFrom($this->toString());
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Selectors\AliasSelectorWithOptionalNamespaceInterface::hasNamespace()
     */
    public function hasNamespace() : bool
    {
        return substr_count($this->getAliasWithNamespace(), AliasSelectorInterface::ALIAS_NAMESPACE_DELIMITER) >= 2;
    }
    
    /**
     * Returns the version constraint or `*` if the selector does not include a version
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Selectors\VersionedSelectorInterface::getVersion()
     */
    public function getVersion() : string
    {
        if ($this->isUid()) {
            return '*';
        }
        $version = StringDataType::substringAfter($this->toString(), VersionedSelectorInterface::VERSION_SEPARATOR, '');
        return $version === '' ? '*' : $version;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Selectors\VersionedSelectorInterface::hasVersion()
     */
    public function hasVersion() : bool
    {
        return $this->getVersion() !== '*';
    }
    
    /**
     * 
     * @param string $selector
     * @return string
     */
    protected function stripVersionFrom(string $selector) : string
    {
        return StringDataType::substringBefore($selector, VersionedSelectorInterface::VERSION_SEPARATOR, $selector);
    }
    
    /**
     *
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Selectors\SelectorInterface::getComponentType()
     */
    public function getComponentType() : string
    {
        return 'workflow';
    }
}
