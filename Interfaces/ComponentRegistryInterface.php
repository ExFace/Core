<?php
namespace exface\Core\Interfaces;

use exface\Core\Interfaces\DataSheets\DataSheetInterface;
use exface\Core\Interfaces\Facades\MarkdownPrinterInterface;

/**
 * Interface for the central component registry, which allows to work consistently with all component types.
 * 
 * @author Andrej Kabachnik
 */
interface ComponentRegistryInterface extends WorkbenchDependantInterface
{
    /**
     * Reloads installed component metadata after an app installation or removal.
     *
     * @return void
     */
    public function reload() : void;

    /**
     * @return string[]
     */
    public function getComponentKeys(?string $havingKey = null) : array;
    
    /**
     * @return string[]
     */
    public function getComponentNames() : array;

    /**
     * Returns all registered metadata for a component key, or null if it is unknown.
     *
     * @param string $component
     * @return array<string,mixed>|null
     */
    public function getComponentModel(string $component) : ?array;

    /**
     * @param string $componentKey
     * @param string $property
     * @return string|int|float|bool|array|null
     */
    public function getComponentProperty(string $componentKey, string $property);

    /**
     * Returns object aliases and descriptions of where the component's model is stored.
     *
     * These objects are the ones to read and write to work with this component type.
     *
     * @param string $component
     * @return array<string,string> Fully qualified object aliases mapped to usage descriptions.
     */
    public function getComponentObjects(string $component) : array;

    /**
     * @param string $component
     * @param string $selector
     * @return MarkdownPrinterInterface|null
     */
    public function getDocsForSelector(string $component, string $selector) : ?string;

    /**
     * @param string $searchTerm
     * @param string $component
     * @param int|null $limit
     * @param int|null $offset
     * @return DataSheetInterface
     */
    public function searchPrototypes(string $searchTerm, string $component, ?int $limit = null, int $offset = null) : DataSheetInterface;
}