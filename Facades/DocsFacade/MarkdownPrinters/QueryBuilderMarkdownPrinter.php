<?php
namespace exface\Core\Facades\DocsFacade\MarkdownPrinters;

use exface\Core\DataTypes\ComparatorDataType;
use exface\Core\Interfaces\DataSheets\DataSheetInterface;
use exface\Core\Uxon\QueryBuilderSchema;
use exface\Core\Uxon\UxonSchema;

/**
 * Documents query-builder syntax and groups data address properties by their target.
 *
 * Includes inherited annotations for objects and attributes, plus properties without a target.
 */
class QueryBuilderMarkdownPrinter extends UxonPrototypeMarkdownPrinter
{
    /**
     * {@inheritDoc}
     * @see UxonPrototypeMarkdownPrinter::getPropertyAnnotationObjectAlias()
     */
    protected function getPropertyAnnotationObjectAlias(): string
    {
        return 'exface.Core.UXON_QUERY_BUILDER_ANNOTATION';
    }

    /**
     * {@inheritDoc}
     * @see UxonPrototypeMarkdownPrinter::createPropertyDataSheet()
     */
    protected function createPropertyDataSheet(UxonSchema $schema): DataSheetInterface
    {
        $sheet = parent::createPropertyDataSheet($schema);
        $sheet->getColumns()->addFromExpression('TARGET');
        if ($schema instanceof QueryBuilderSchema && $schema->getLevel() !== null) {
            $targets = $sheet->getFilters()->addNestedOR();
            $targets->addConditionFromString('TARGET', $schema->getLevel(), ComparatorDataType::EQUALS);
            $targets->addConditionFromString('TARGET', '', ComparatorDataType::EQUALS, false);
        }
        return $sheet;
    }

    /**
     * {@inheritDoc}
     * @see UxonPrototypeMarkdownPrinter::buildMarkdownTableForProperties()
     */
    protected function buildMarkdownTableForProperties(?DataSheetInterface $propertyDataSheet, int $headingLevel): string
    {
        if ($propertyDataSheet === null) {
            return '';
        }

        $groups = [];
        foreach ($propertyDataSheet->getRows() as $row) {
            $target = ucfirst(strtolower($row['TARGET'] ?? ''));
            $heading = ($target === '' ? 'Shared' : $target) . ' data address properties';
            $groups[$heading] = ($groups[$heading] ?? '') . "\n" . $this->buildMarkdownTableRowForProperties(
                $row['PROPERTY'] ?? '',
                $row['TYPE'] ?? '',
                $row['TITLE'] ?? '',
                $row['DESCRIPTION'] ?? '',
                $headingLevel
            );
        }

        $markdown = '';
        foreach ($groups as $heading => $properties) {
            $markdown .= $this->buildMarkdownHeading($heading, $headingLevel - 1) . "\n" . $properties . "\n\n";
        }
        return $markdown;
    }
}
