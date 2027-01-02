<?php

namespace exface\Core\Tests\PHPUnit\Unit\Widgets;

use exface\Core\CommonLogic\Model\Attribute;
use exface\Core\CommonLogic\Model\Expression;
use exface\Core\CommonLogic\Model\MetaObject;
use exface\Core\CommonLogic\Model\Model;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\CommonLogic\Workbench;
use exface\Core\Interfaces\Model\MetaAttributeInterface;
use exface\Core\Interfaces\Model\MetaObjectInterface;
use exface\Core\Interfaces\Model\MetaRelationInterface;
use exface\Core\Widgets\DataColumn;
use exface\Core\Widgets\DataConfigurator;
use exface\Core\Widgets\DataTable;
use exface\Core\Widgets\Filter;
use exface\Core\Widgets\Input;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * Covers advanced-search options with ambiguous captions and equivalent label aliases.
 */
class DataConfiguratorFilterableAttributesTest extends TestCase
{
    /**
     * Distinct attributes retain identical captions without alias or numeric suffixes.
     */
    public function testDuplicateCaptionsKeepAllAttributes() : void
    {
        $object = new MetaObject(new Model(new Workbench()));
        foreach (['CREATOR', 'CREATED_BY', 'OTHER'] as $alias) {
            $object->addAttribute(new Attribute($object, 'Created by', $alias));
        }

        $configurator = $this->createConfigurator($object, [
            'CREATOR' => 'Created by',
            'CREATED_BY' => 'Created by',
            'OTHER' => 'Created by (CREATOR)'
        ]);

        self::assertSame([
            'CREATOR' => 'Created by',
            'CREATED_BY' => 'Created by',
            'OTHER' => 'Created by (CREATOR)'
        ], $configurator->getFilterableAttributes());
    }

    /**
     * LABEL and its original share a UID; the first column alias must remain usable by header filters.
     */
    public function testEquivalentLabelAliasesKeepFirstColumnAlias() : void
    {
        $object = new MetaObject(new Model(new Workbench()));
        $name = new Attribute($object, 'Name', 'FULL_NAME');
        $label = $name->copy();
        $label->setAlias('LABEL');
        $object->addAttribute($name);
        $object->addAttribute($label);

        foreach ([['LABEL', 'FULL_NAME'], ['FULL_NAME', 'LABEL']] as $aliases) {
            $configurator = $this->createConfigurator($object, array_fill_keys($aliases, 'Name'));
            self::assertSame([$aliases[0] => 'Name'], $configurator->getFilterableAttributes());
        }
    }

    /**
     * Relations and aggregations are part of identity, while equivalent aggregate label aliases still merge.
     */
    public function testDifferentRelationPathsAndAggregationsRemainSeparate() : void
    {
        $object = new MetaObject(new Model(new Workbench()));
        $name = new Attribute($object, 'Name', 'FULL_NAME');
        foreach (['CREATOR', 'APPROVER'] as $path) {
            foreach (['FULL_NAME', 'LABEL'] as $alias) {
                $attribute = $name->copy();
                $attribute->setAlias($alias);
                $relation = $this->createStub(MetaRelationInterface::class);
                $relation->method('getAliasWithModifier')->willReturn($path);
                $attribute->getRelationPath()->appendRelation($relation);
                $object->getAttributes()->add($attribute);
            }
        }
        $configurator = $this->createConfigurator($object, [
            'CREATOR__LABEL' => 'Created by',
            'CREATOR__FULL_NAME' => 'Created by',
            'APPROVER__FULL_NAME' => 'Approved by',
            'CREATOR__FULL_NAME:COUNT' => 'Count',
            'CREATOR__LABEL:COUNT' => 'Count'
        ]);

        self::assertSame([
            'APPROVER__FULL_NAME' => 'Approved by',
            'CREATOR__FULL_NAME:COUNT' => 'Count',
            'CREATOR__LABEL' => 'Created by'
        ], $configurator->getFilterableAttributes());
    }

    /**
     * Regular filters without columns use attribute names rather than custom filter captions.
     */
    public function testFiltersWithoutColumnsUseAttributeNames() : void
    {
        $object = new MetaObject(new Model(new Workbench()));
        $filters = [];
        foreach (['FIRST' => 'Custom caption', 'SECOND' => null] as $alias => $caption) {
            $attribute = new Attribute($object, 'Attribute name', $alias);
            $object->addAttribute($attribute);
            $filter = $this->createStub(Filter::class);
            $filter->method('getAttribute')->willReturn($attribute);
            $filter->method('getAttributeAlias')->willReturn($alias);
            $filter->method('getCaption')->willReturn($caption);
            $filter->method('getInputWidget')->willReturn($this->createStub(Input::class));
            $filter->method('getMetaObject')->willReturn($object);
            $filters[] = $filter;
        }

        $configurator = $this->createConfigurator($object, [], $filters);
        self::assertSame([
            'FIRST' => 'Attribute name',
            'SECOND' => 'Attribute name'
        ], $configurator->getFilterableAttributes());
    }

    /**
     * A regular filter without a column is described by the hint of its input widget. Filters, whose input
     * widget has no hint, fall back to the hint of their attribute in the metamodel.
     */
    public function testRegularFilterHintsComeFromTheirInputWidget() : void
    {
        $object = new MetaObject(new Model(new Workbench()));
        $filters = [];
        $inputHints = ['STATUS' => 'Current processing status of the report', 'TITLE' => null];
        foreach ($inputHints as $alias => $inputHint) {
            $attribute = new Attribute($object, 'Attribute ' . $alias, $alias);
            $attribute->setShortDescription('Metamodel hint of ' . $alias);
            $object->addAttribute($attribute);
            $input = $this->createStub(Input::class);
            $input->method('getHint')->willReturn($inputHint);
            $filter = $this->createStub(Filter::class);
            $filter->method('getAttribute')->willReturn($attribute);
            $filter->method('getAttributeAlias')->willReturn($alias);
            $filter->method('getInputWidget')->willReturn($input);
            $filter->method('getMetaObject')->willReturn($object);
            $filters[] = $filter;
        }

        $configurator = $this->createConfigurator($object, [], $filters);

        self::assertSame([
            'STATUS' => 'Current processing status of the report',
            'TITLE' => 'Metamodel hint of TITLE'
        ], $configurator->getFilterableAttributeHints());
    }

    /**
     * A related filter without a column includes the object name unless the relation name matches the attribute name.
     */
    public function testRelatedFiltersUseObjectNamesWhenNeeded() : void
    {
        $model = new Model(new Workbench());
        $object = new MetaObject($model);
        $relatedObject = new MetaObject($model);
        $relatedObject->setName('User');
        $filters = [];
        foreach (['NAME' => 'Name', 'USER' => 'User'] as $alias => $name) {
            $attribute = new Attribute($relatedObject, $name, $alias);
            $relation = $this->createStub(MetaRelationInterface::class);
            $relation->method('getAliasWithModifier')->willReturn('CREATOR');
            $relation->method('getName')->willReturn('User');
            $attribute->getRelationPath()->appendRelation($relation);
            $object->getAttributes()->add($attribute);
            $filter = $this->createStub(Filter::class);
            $filter->method('getAttribute')->willReturn($attribute);
            $filter->method('getAttributeAlias')->willReturn('CREATOR__' . $alias);
            $filter->method('getInputWidget')->willReturn($this->createStub(Input::class));
            $filter->method('getMetaObject')->willReturn($object);
            $filters[] = $filter;
        }

        $configurator = $this->createConfigurator($object, [], $filters);
        self::assertSame([
            'CREATOR__NAME' => 'Name (User)',
            'CREATOR__USER' => 'User'
        ], $configurator->getFilterableAttributes());
    }

    /**
     * Hints come from the column or relation filter that made an attribute searchable and fall back to the
     * metamodel for formula attributes. They are kept even if they only repeat the caption.
     */
    public function testHintsComeFromTheirSources() : void
    {
        $object = new MetaObject(new Model(new Workbench()));
        foreach (['CREATOR' => 'Created by', 'NUMBER' => 'Number', 'AMOUNT' => 'Amount', 'VAT' => 'VAT'] as $alias => $name) {
            $object->addAttribute(new Attribute($object, $name, $alias));
        }
        $object->getAttribute('VAT')->setShortDescription('Value added tax in percent');
        $object->getAttribute('AMOUNT')->setFilterable(true);
        $object->getAttribute('VAT')->setFilterable(true);
        $approverLabel = new Attribute($object, 'Approver name', 'LABEL');
        $approverRelation = $this->createStub(MetaRelationInterface::class);
        $approverRelation->method('getAliasWithModifier')->willReturn('APPROVER');
        $approverLabel->getRelationPath()->appendRelation($approverRelation);
        $object->getAttributes()->add($approverLabel);

        // Relation filter: searchable over the label of the related object, described by its input widget
        $rightObject = $this->createStub(MetaObjectInterface::class);
        $rightObject->method('hasLabelAttribute')->willReturn(true);
        $rightObject->method('getLabelAttributeAlias')->willReturn('LABEL');
        $relation = $this->createStub(MetaRelationInterface::class);
        $relation->method('getRightObject')->willReturn($rightObject);
        $relationAttribute = $this->createStub(MetaAttributeInterface::class);
        $relationAttribute->method('isRelation')->willReturn(true);
        $relationAttribute->method('getRelation')->willReturn($relation);
        $relationAttribute->method('getAliasWithRelationPath')->willReturn('APPROVER');
        $input = $this->createStub(Input::class);
        $input->method('getHint')->willReturn('Person who approved the report');
        $filter = $this->createStub(Filter::class);
        $filter->method('getAttribute')->willReturn($relationAttribute);
        $filter->method('getAttributeAlias')->willReturn('APPROVER');
        $filter->method('getCaption')->willReturn('Approved by');
        $filter->method('getInputWidget')->willReturn($input);
        $filter->method('getMetaObject')->willReturn($object);

        // Calculated column: its formula attributes are described by the metamodel
        $formula = $this->createStub(Expression::class);
        $formula->method('isFormula')->willReturn(true);
        $formula->method('getRequiredAttributes')->willReturn(['AMOUNT', 'VAT']);
        $calculated = $this->createStub(DataColumn::class);
        $calculated->method('isCalculated')->willReturn(true);
        $calculated->method('getCalculationExpression')->willReturn($formula);

        $configurator = $this->createConfigurator($object, [
            'CREATOR' => 'Created by',
            'NUMBER' => 'Number'
        ], [$filter], [
            'CREATOR' => 'User who created the report',
            'NUMBER' => 'Number'
        ], [$calculated]);

        self::assertSame([
            'AMOUNT' => 'Amount',
            'APPROVER__LABEL' => 'Person who approved the report',
            'CREATOR' => 'User who created the report',
            'NUMBER' => 'Number',
            'VAT' => 'Value added tax in percent'
        ], $configurator->getFilterableAttributeHints());
    }

    /**
     * Sortable attributes are keyed by alias, so different attributes with the same caption are all kept.
     * Their hints are the column hints with the metamodel as fallback.
     */
    public function testSortableAttributesKeepDuplicateCaptionsAndUseColumnHints() : void
    {
        $object = new MetaObject(new Model(new Workbench()));
        $columns = [];
        $hints = ['CREATOR' => 'User who created the report', 'CREATED_BY' => 'Created by', 'NUMBER' => null];
        foreach (['CREATOR' => 'Created by', 'CREATED_BY' => 'Created by', 'NUMBER' => 'Number'] as $alias => $caption) {
            $attribute = new Attribute($object, $caption, $alias);
            $object->addAttribute($attribute);
            $column = $this->createStub(DataColumn::class);
            $column->method('getAttributeAlias')->willReturn($alias);
            $column->method('getCaption')->willReturn($caption);
            $column->method('getHint')->willReturn($hints[$alias]);
            $column->method('isSortable')->willReturn(true);
            $column->method('isBoundToAttribute')->willReturn(true);
            $column->method('getAttribute')->willReturn($attribute);
            $columns[] = $column;
        }
        $table = $this->createStub(DataTable::class);
        $table->method('getColumns')->willReturn($columns);
        $table->method('getMetaObject')->willReturn($object);
        $configurator = $this->getMockBuilder(DataConfigurator::class)->disableOriginalConstructor()
            ->onlyMethods(['getDataWidget', 'getMetaObject'])->getMock();
        $configurator->expects(self::atLeastOnce())->method('getDataWidget')->willReturn($table);
        $configurator->expects(self::atLeastOnce())->method('getMetaObject')->willReturn($object);

        self::assertSame([
            'CREATOR' => 'Created by',
            'CREATED_BY' => 'Created by',
            'NUMBER' => 'Number'
        ], $configurator->getSortableAttributes());
        self::assertSame([
            'CREATOR' => 'User who created the report',
            'CREATED_BY' => 'Created by',
            'NUMBER' => 'Number'
        ], $configurator->getSortableAttributeHints());
    }

    /**
     * Sortable options follow the same rules as the advanced search: one option per attribute alias and
     * the first column wins, while aggregators are part of the alias and keep aggregated columns separate.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testSortableAttributesKeepFirstColumnAndAggregators() : void
    {
        $object = new MetaObject(new Model(new Workbench()));
        $object->addAttribute(new Attribute($object, 'Editor', 'EDITOR'));
        $relation = $this->createStub(MetaRelationInterface::class);
        $relation->method('getAliasWithModifier')->willReturn('DOC');
        $docId = new Attribute($object, 'Doc ID', 'ID');
        $docId->getRelationPath()->appendRelation($relation);
        $object->getAttributes()->add($docId);

        $columns = [];
        $definitions = [
            ['EDITOR', 'Created by'],
            ['EDITOR', 'Created by number 2'],
            ['DOC__ID:LIST', 'Doc IDs'],
            ['DOC__ID:COUNT', 'Doc ID count']
        ];
        foreach ($definitions as [$alias, $caption]) {
            $column = $this->createStub(DataColumn::class);
            $column->method('getAttributeAlias')->willReturn($alias);
            $column->method('getCaption')->willReturn($caption);
            $column->method('isSortable')->willReturn(true);
            $column->method('isBoundToAttribute')->willReturn(true);
            $columns[] = $column;
        }
        $table = $this->createStub(DataTable::class);
        $table->method('getColumns')->willReturn($columns);
        $table->method('getMetaObject')->willReturn($object);
        $configurator = $this->getMockBuilder(DataConfigurator::class)->disableOriginalConstructor()
            ->onlyMethods(['getDataWidget', 'getMetaObject'])->getMock();
        $configurator->method('getDataWidget')->willReturn($table);
        $configurator->method('getMetaObject')->willReturn($object);

        self::assertSame([
            'EDITOR' => 'Created by',
            'DOC__ID:COUNT' => 'Doc ID count',
            'DOC__ID:LIST' => 'Doc IDs'
        ], $configurator->getSortableAttributes());
    }

    /**
     * A sorter without a matching column makes its attribute sortable and is described by the metamodel.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testSorterWithoutColumnUsesAttributeHint() : void
    {
        $object = new MetaObject(new Model(new Workbench()));
        $attribute = new Attribute($object, 'Created on', 'CREATED_ON');
        $attribute->setShortDescription('Date and time when the record was created');
        $object->addAttribute($attribute);

        $table = $this->createStub(DataTable::class);
        $table->method('getColumns')->willReturn([]);
        $table->method('getMetaObject')->willReturn($object);
        $table->method('getSorters')->willReturn([new UxonObject(['attribute_alias' => 'CREATED_ON'])]);
        $configurator = $this->getMockBuilder(DataConfigurator::class)->disableOriginalConstructor()
            ->onlyMethods(['getDataWidget', 'getMetaObject'])->getMock();
        $configurator->method('getDataWidget')->willReturn($table);
        $configurator->method('getMetaObject')->willReturn($object);

        self::assertSame(['CREATED_ON' => 'Created on'], $configurator->getSortableAttributes());
        self::assertSame(['CREATED_ON' => 'Date and time when the record was created'], $configurator->getSortableAttributeHints());
    }

    /**
     * Column hints are keyed by widget id, so columns showing the same attribute (same data column name)
     * keep their own hint. Columns without a hint are omitted.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testColumnHintsAreKeyedByWidgetId() : void
    {
        $columns = [];
        $definitions = [
            ['col_first', 'CREATOR', 'Created by', 'User who created the report'],
            ['col_second', 'CREATOR', 'Created by', 'Current editor of the report'],
            ['col_third', 'NUMBER', 'Number', null]
        ];
        foreach ($definitions as [$id, $name, $caption, $hint]) {
            $column = $this->createStub(DataColumn::class);
            $column->method('getId')->willReturn($id);
            $column->method('getDataColumnName')->willReturn($name);
            $column->method('getCaption')->willReturn($caption);
            $column->method('getHint')->willReturn($hint);
            $columns[] = $column;
        }
        $table = $this->createStub(DataTable::class);
        $table->method('getColumns')->willReturn($columns);
        $configurator = $this->getMockBuilder(DataConfigurator::class)->disableOriginalConstructor()
            ->onlyMethods(['getDataWidget'])->getMock();
        $configurator->method('getDataWidget')->willReturn($table);

        self::assertSame([
            'col_first' => 'User who created the report',
            'col_second' => 'Current editor of the report'
        ], $configurator->getColumnHints());
    }

    /**
     * Supplies column metadata without initializing a page, database or persisted metamodel.
     *
     * @param MetaObject $object
     * @param array<string, string> $captionsByAlias
     * @param Filter[] $filters
     * @param array<string, string> $hintsByAlias
     * @param DataColumn[] $extraColumns
     * @return DataConfigurator
     */
    private function createConfigurator(MetaObject $object, array $captionsByAlias, array $filters = [], array $hintsByAlias = [], array $extraColumns = []) : DataConfigurator
    {
        $columns = [];
        foreach ($captionsByAlias as $alias => $caption) {
            $column = $this->createStub(DataColumn::class);
            $column->method('getAttributeAlias')->willReturn($alias);
            $column->method('getCaption')->willReturn($caption);
            $column->method('getHint')->willReturn($hintsByAlias[$alias] ?? null);
            $column->method('isFilterable')->willReturn(true);
            $column->method('isBoundToAttribute')->willReturn(true);
            $columns[] = $column;
        }
        $columns = array_merge($columns, $extraColumns);
        $table = $this->createStub(DataTable::class);
        $table->method('getColumns')->willReturn($columns);
        $table->method('getMetaObject')->willReturn($object);
        $configurator = $this->getMockBuilder(DataConfigurator::class)->disableOriginalConstructor()
            ->onlyMethods(['getDataWidget', 'getMetaObject', 'getFilters'])->getMock();
        $configurator->expects(self::atLeastOnce())->method('getDataWidget')->willReturn($table);
        $configurator->expects(self::atLeastOnce())->method('getMetaObject')->willReturn($object);
        $configurator->expects(self::once())->method('getFilters')->willReturn($filters);
        return $configurator;
    }
}
