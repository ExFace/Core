<?php
namespace exface\Core\Widgets;

use exface\Core\CommonLogic\DataSheets\DataAggregation;
use exface\Core\CommonLogic\Model\RelationPath;
use exface\Core\Events\Widget\OnDataConfiguratorInitEvent;
use exface\Core\Interfaces\WidgetInterface;
use exface\Core\Interfaces\Widgets\iFilterData;
use exface\Core\Interfaces\Widgets\iHaveColumns;
use exface\Core\Interfaces\Widgets\iHaveFilters;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\Factories\WidgetFactory;
use exface\Core\CommonLogic\Constants\Icons;
use exface\Core\Interfaces\Model\MetaObjectInterface;
use exface\Core\Interfaces\Model\MetaRelationInterface;
use exface\Core\Interfaces\Model\MetaAttributeInterface;
use exface\Core\Exceptions\Model\MetaAttributeNotFoundError;
use exface\Core\Exceptions\Widgets\WidgetConfigurationError;
use exface\Core\Exceptions\Widgets\WidgetPropertyInvalidValueError;
use exface\Core\Exceptions\UnexpectedValueException;
use exface\Core\CommonLogic\Model\Condition;
use exface\Core\DataTypes\ComparatorDataType;
use exface\Core\DataTypes\WidgetVisibilityDataType;
use exface\Core\Interfaces\Exceptions\WidgetExceptionInterface;
use exface\Core\Interfaces\Widgets\iHaveSorters;
use exface\Core\Interfaces\Widgets\iSupportLazyLoading;

/**
 * The configurator for data widgets contains tabs for filters and sorters.
 * 
 * @see WidgetConfigurator
 * 
 * @method iHaveColumns getWidgetConfigured()
 * 
 * @author Andrej Kabachnik
 *        
 */
class DataConfigurator extends WidgetConfigurator implements iHaveFilters
{    
    private $tabFilters = null;
    
    private $tabSorters = null;

    protected function init() : void
    {
        parent::init();
        $this->initTabs();
        $this->getWorkbench()->eventManager()->dispatch(new OnDataConfiguratorInitEvent($this, $this->getMetaObject()));
    }

    /**
     * Initializes configurator tabs
     * 
     * This will mostly create empty tabs. Their contents will be added later either while parsing the widget config
     * (e.g. for filters) or when the tab is really accessed. 
     * 
     * It is important to initialize the tabs at the right point in time: right after the constructor, but before
     * the OnDataConfiguratorInitEvent, whose listeners might already access the tabs.
     * 
     * @return void
     */
    protected function initTabs() : void
    {
        $tab = $this->createTab();
        $tab->setCaption($this->translate('WIDGET.DATACONFIGURATOR.FILTER_TAB_CAPTION'), false);
        $tab->setIcon(Icons::FILTER);
        $this->tabFilters = $tab;
        $this->addTab($this->tabFilters);
        
        $tab = $this->createTab();
        $tab->setCaption($this->translate('WIDGET.DATACONFIGURATOR.SORTER_TAB_CAPTION'), false);
        $tab->setIcon(Icons::SORT);
        // TODO re-enable the tab once it has content
        $tab->setDisabled(true);
        $this->tabSorters = $tab;
        $this->addTab($this->tabSorters);
    }

    /**
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Widgets\iHaveFilters::getFilters()
     */
    public function getFilters() : array
    {
        return $this->getFilterTab()->getWidgets();
    }
    
    /**
     * Finds a filter by id and returns it or NULL if non was found
     * @param string $filter_widget_id
     * @return Filter
     */
    public function getFilter(string $filter_widget_id) : ?iFilterData
    {
        foreach ($this->getFilters() as $fltr) {
            if ($fltr->getId() == $filter_widget_id) {
                return $fltr;
            }
        }
        return null;
    }
    
    /**
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Widgets\iHaveFilters::getFiltersApplied()
     */
    public function getFiltersApplied() : array
    {
        $result = array();
        foreach ($this->getFilters() as $id => $fltr) {
            if (! is_null($fltr->getValue())) {
                $result[$id] = $fltr;
            }
        }
        return $result;
    }
    
    /**
     * Defines filters to be used in this data widget: each being a Filter widget.
     *
     * The simples filter only needs to contain an attribute_alias. ExFace will generate a suitable widget
     * automatically. However, the filter can easily be customized by adding any properties applicable to
     * the respective widget type. You can also override the widget type.
     *
     * Relations and aggregations are fully supported by filters
     *
     * Note, that InputComboTable widgets will be automatically generated for related objects if the corresponding
     * filter is defined by the attribute, representing the relation: e.g. for a table of ORDER_POSITIONS,
     * adding the filter ORDER (relation to the order) will give you a InputComboTable, while the filter ORDER__NUMBER
     * will yield a numeric input field, because it filter over a number, even thoug a related one.
     *
     * Advanced users can also instantiate a Filter widget manually (widget_type = Filter) gaining control
     * over comparators, etc. The widget displayed can then be defined in the widget-property of the Filter.
     *
     * A good way to start is to copy the columns array and rename it to filters. This will give you filters
     * for all columns.
     *
     * Example:
     * 
     * ```
     *  {
     *      "object_alias": "ORDER_POSITION"
     *      "filters": [
     *          {"attribute_alias": "ORDER"},
     *          {"attribute_alias": "ORDER__DATE", "widget_type": "RangeFilter"},
     *          {"attribute_alias": "ORDER__CUSTOMER__CLASS"},
     *          {"attribute_alias": "ORDER__ORDER_POSITION__VALUE:SUM", "caption": "Order total"},
     *          {"attribute_group_alias": "ORDER__~DEFAULT_DISPLAY"}
     *      ]
     *  }
     * 
     * ```
     *  
     * @uxon-property filters
     * @uxon-type exface\Core\Widgets\Filter[]
     * @uxon-template [{"attribute_alias": ""}]
     * 
     * @see \exface\Core\Interfaces\Widgets\iHaveFilters::setFilters()
     */
    public function setFilters(UxonObject $uxon_objects) : iHaveFilters
    {
        self::addAttributeGroupSnippet($uxon_objects, $this);
        
        try {
            foreach ($uxon_objects->getPropertiesAll() as $uxon) {
                $filter = $this->createFilterForAttributeAlias($uxon->getProperty('attribute_alias'), $uxon);
                $this->addFilter($filter);
            }
        } catch (\Throwable $e) {
            if ($uxon_objects->hasProperty('operator')) {
                throw new WidgetConfigurationError($this, 'Invalid configuration for `filters` in ' . $this->getDataWidget()->getWidgetType() . '. It seems like a condition group was used, but the filters of a widget expect filter widgets and not conditions for data!', null, $e);
            }
            if (! $e instanceof WidgetExceptionInterface) {
                throw new WidgetConfigurationError($this, 'Invalid configuration for `filters` in ' . $this->getDataWidget()->getWidgetType() . '. ' . $e->getMessage(), null, $e);
            }
            throw $e;
        }
        return $this;
    }


    /**
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Widgets\iHaveFilters::()
     */
    public function createFilter(UxonObject $uxon = null) : iFilterData
    {
        return WidgetFactory::createFromUxonInParent($this->getFilterTab(), $uxon, 'Filter');
    }

    /**
     * Creates a `Filter` widget from the given attribute alias an/or a UXON description of a `Filter` or `Input`
     * widget.
     *
     * NOTE: the filter is NOT added to the filters-tab automatically!!!
     *
     * @param string|null     $attribute_alias
     * @param UxonObject|null $uxon_object
     * @return Filter
     */
    public function createFilterForAttributeAlias(string $attribute_alias = null, UxonObject $uxon_object = null) : Filter
    {
        if ($uxon_object !== null) {
            // Legacy filters (before November 2019) allowed to mix filter properties and input 
            // widget properties within the filter and there was no nested input_widget in UXON.
            // At that time, there was only the default `Filter`.
            $mergedWidget = false;
            // If we have a widget type, that is not a filter, it must be a legacy filter widget
            if ($wType = $uxon_object->getProperty('widget_type')) {
                if (is_a(WidgetFactory::getWidgetClassFromType($wType), '\\' . Filter::class, true) === false) {
                    $mergedWidget = true;
                }
            } elseif ($uxon_object->hasProperty('id') === true) {
                // If there is an id, it is very probable, that it's a legacy filter. It is important
                // to give that id to the input widget and not the filter as live references are
                // typically intended to point to the input.
                $mergedWidget = true;
            }
            
            // If a merged widget is detected, we need to extract attributes, that the Filter had 
            // at that time from the UXON and treat everything else as input widget properties
            if ($mergedWidget === true) {
                $inputUxon = $uxon_object->copy();
                $uxon_object = new UxonObject();
                // Set properties of the filter explicitly while passing everything else to it's input widget.
                if ($inputUxon->hasProperty('comparator')) {
                    $comparator = $inputUxon->getProperty('comparator');
                    $uxon_object->setProperty('comparator', $comparator);
                    $inputUxon->unsetProperty('comparator');
                }
                if ($inputUxon->hasProperty('apply_on_change')) {
                    $uxon_object->setProperty('apply_on_change', $inputUxon->getProperty('apply_on_change'));
                    $inputUxon->unsetProperty('apply_on_change');
                }
                if ($inputUxon->hasProperty('apply_to_aggregates')) {
                    $uxon_object->setProperty('apply_to_aggregates', $inputUxon->getProperty('apply_to_aggregates'));
                    $inputUxon->unsetProperty('apply_to_aggregates');
                }
                if ($inputUxon->hasProperty('condition_group')) {
                    $uxon_object->setProperty('condition_group', $inputUxon->getProperty('condition_group'));
                    $inputUxon->unsetProperty('condition_group');
                }
                
                // A filter is only required, if a user explicitly marked it as required in the filter's UXON
                if ($inputUxon->hasProperty('required')) {
                    $uxon_object->setProperty('required', $inputUxon->getProperty('required'));
                    $inputUxon->unsetProperty('required');
                } 
                // Similarly, a filter is only disabled, if a user explicitly marked it as required in the filter's UXON
                if ($inputUxon->hasProperty('disabled')) {
                    $uxon_object->setProperty('disabled', $inputUxon->getProperty('disabled'));
                    $inputUxon->unsetProperty('disabled');
                }
                
                $uxon_object->setProperty('input_widget', $inputUxon);
            }
        }
        
        if ($uxon_object === null) {
            $uxon_object = new UxonObject();
        }
        
        if ($attribute_alias !== null) {
            $uxon_object->setProperty('attribute_alias', $attribute_alias);
        }
        
        return WidgetFactory::createFromUxonInParent($this->getFilterTab(), $uxon_object, 'Filter');
    }
    
    /**
     * Adds a widget as a filter.
     * Any widget, that can be used to input a value, can be used for filtering. It will automatically be wrapped in a
     * filter widget. The second parameter (if set to TRUE) will make the filter automatically get used in quick search
     * queries.
     *
     * @param AbstractWidget $filter_widget
     * @see \exface\Core\Interfaces\Widgets\iHaveFilters::addFilter()
     */
    public function addFilter(WidgetInterface $filter_widget) : iHaveFilters
    {
        if ($filter_widget instanceof Filter) {
            $filter = $filter_widget;
        } else {
            $filter = WidgetFactory::create($this->getPage(), 'Filter', $this->getFilterTab());
            $filter->setInputWidget($filter_widget);
        }
        
        $this->setLazyLoadingForFilter($filter);
        
        $this->getFilterTab()->addWidget($filter);
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Widgets\iHaveFilters::addFilter()
     */
    public function hasFilters() : bool
    {
        return $this->getFilterTab()->hasWidgets();
    }
    
    /**
     * Returns the configurator tab with filters.
     * 
     * @return Tab
     */
    public function getFilterTab()
    {
        return $this->tabFilters;
    }
    
    /**
     * Returns the configurator tab with sorting controls
     * 
     * @return Tab
     */
    public function getSorterTab()
    {
        if ($this->tabSorters->isEmpty()){
            // TODO init sorter tab
        }
        return $this->tabSorters;
    }
    
    /**
     * 
     * @return Filter[]
     */
    public function getQuickSearchFilters() : array
    {
        $filters = [];
        foreach ($this->getFilters() as $filter){
            if ($filter->getIncludeInQuickSearch() === true) {
                $filters[] = $filter;
            }
        }
        return $filters;
    }
    
    /**
     * Returns an array of filters, that filter over the given attribute.
     * 
     * It will mostly contain only one filter, but if there are different filters with different 
     * comparators (like from+to for numeric or data values), there will be multiple filters in 
     * the list. 
     *
     * @param MetaAttributeInterface $attribute
     * @return Filter[]
     */
    public function findFiltersByAttribute(MetaAttributeInterface $attribute)
    {
        $result = array();
        foreach ($this->getFilters() as $filter_widget) {
            if ($filter_widget->getAttributeAlias() == $attribute->getAliasWithRelationPath()) {
                $result[] = $filter_widget;
            } 
        }
        return $result;
    }
    
    /**
     * Returns the filters, that filter over the same attribute as the given alias - regardless of their comparators.
     * 
     * Attributes are compared by their identity in the metamodel and not by their alias strings: `LABEL` and 
     * the actual label attribute are the same. The relation path is part of the identity - `ORDER` and
     * `ORDER__UID` are different filters because they get different input widgets. Aggregators are part of the 
     * identity too - `VALUE` and `VALUE:SUM` are different filters.
     * 
     * Filters without an attribute and filters with a custom `condition_group` are never found: they filter by 
     * their own conditions and not by their attribute.
     * 
     * NOTE: this only reads the configured attribute of the filters and does not create their input widgets.
     * 
     * @param string $attributeAlias
     * @return Filter[]
     */
    protected function findFiltersOverSameAttribute(string $attributeAlias) : array
    {
        $identity = $this->getAttributeIdentity($attributeAlias);
        if ($identity === null) {
            return [];
        }
        $result = [];
        foreach ($this->getFilters() as $filter) {
            if (! $filter instanceof Filter || $filter->hasCustomConditionGroup()) {
                continue;
            }
            $filterAlias = $filter->getAttributeAlias();
            if ($filterAlias !== null && $this->getAttributeIdentity($filterAlias) === $identity) {
                $result[] = $filter;
            }
        }
        return $result;
    }
    
    /**
     * Resolves a list of filter definitions to single filter definitions, that can be passed to `addFilterUnlessExists()`
     * 
     * This expands `attribute_group_alias` into one definition per attribute of the group - the same way
     * the `filters` of a data widget are handled. The given UXON is not modified.
     * 
     * NOTE: this is meant for configurators, that own their filters - i.e. `DataConfigurator` and
     * `DataTableConfigurator`. The configurators of charts delegate to the configurator of their data widget, 
     * the configurators of maps do not support it - see `MapConfigurator`.
     * 
     * @param UxonObject $filtersUxon
     * @return UxonObject[]
     */
    public function resolveFilterDefinitions(UxonObject $filtersUxon) : array
    {
        // Work on a copy because the resolved UXON is specific for this configurator's object
        $copy = $filtersUxon->copy();
        self::addAttributeGroupSnippet($copy, $this);
        return array_values($copy->getPropertiesAll());
    }
    
    /**
     * Adds a filter from UXON unless there already is a filter over the same attribute.
     * 
     * Filters, that already exist, always win: if there is a filter over the same attribute (see
     * `findFiltersOverSameAttribute()`), nothing is added and NULL is returned - regardless of the
     * comparators of both filters. Whoever defined the existing filter decided explicitly, how this
     * attribute is to be filtered here. Adding another filter with a different comparator would be confusing.
     * Filters without an attribute or with a custom `condition_group` filter by their own conditions, so they 
     * are always added.
     * 
     * The decision is made before the filter widget is created, so duplicates cost nothing and no widget ids
     * are used up. The definition is still validated completely - including the comparator - even if the filter
     * is skipped. This makes sure, mistakes are reported on every table.
     * 
     * NOTE: this is meant for configurators, that own their filters - i.e. `DataConfigurator` and
     * `DataTableConfigurator`. The configurators of charts delegate to the configurator of their data widget, 
     * the configurators of maps do not support it - see `MapConfigurator`.
     * 
     * NOTE: if the configurator belongs to a data widget, call `getFilters()` of that widget before to make
     * sure the filters required by the data address of its object are added first.
     * 
     * @param UxonObject $filterUxon definition of a single filter - see `resolveFilterDefinitions()` for `attribute_group_alias`
     * 
     * @throws WidgetConfigurationError if the definition is invalid: e.g. an empty filter
     * @throws WidgetPropertyInvalidValueError if the comparator is invalid
     * @throws MetaAttributeNotFoundError if the attribute does not exist
     * 
     * @return Filter|null the added filter or NULL if it was skipped because it already exists
     */
    public function addFilterUnlessExists(UxonObject $filterUxon) : ?Filter
    {
        $alias = $this->getAttributeAliasOfFilterUxon($filterUxon);
        $hasConditionGroup = $filterUxon->hasProperty('condition_group');
        if ($alias === null && ! $hasConditionGroup && ! $filterUxon->hasProperty('input_widget')) {
            throw new WidgetConfigurationError($this, 'Invalid filter definition: a filter needs at least one of `attribute_alias`, `attribute_group_alias`, `condition_group` or `input_widget`!');
        }
        
        // Resolve the attribute right away: filters are lazy and would not complain about an invalid alias
        // until they are rendered - far away from the code, that tried to add them.
        if ($alias !== null) {
            $this->getMetaObject()->getAttribute($alias);
        }
        
        // Validate the comparator for the same reason
        $comparator = $filterUxon->getProperty('comparator');
        if ($comparator) {
            try {
                Condition::sanitizeComparator($comparator);
            } catch (UnexpectedValueException $e) {
                throw new WidgetPropertyInvalidValueError($this, 'Invalid comparator "' . $comparator . '" used for filter' . ($alias !== null ? ' over `' . $alias . '`' : '') . '!', '6W1SD52', $e);
            }
        }
        
        if ($alias !== null && ! $hasConditionGroup && ! empty($this->findFiltersOverSameAttribute($alias))) {
            return null;
        }
        
        // Copy the UXON as creating the filter modifies it
        $filter = $this->createFilterForAttributeAlias(null, $filterUxon->copy());
        $this->addFilter($filter);
        return $filter;
    }
    
    /**
     * Returns the attribute alias of a filter definition - even if it is defined in its `input_widget`
     * or NULL if there is none.
     * 
     * @param UxonObject $filterUxon
     * @return string|null
     */
    protected function getAttributeAliasOfFilterUxon(UxonObject $filterUxon) : ?string
    {
        $alias = $filterUxon->getProperty('attribute_alias');
        if ($alias === null && ($inputUxon = $filterUxon->getProperty('input_widget')) instanceof UxonObject) {
            $alias = $inputUxon->getProperty('attribute_alias');
        }
        return $alias === null || $alias === '' ? null : $alias;
    }
    
    /**
     * Returns a string, that is the same for all aliases pointing to the same attribute via the same
     * relation path and with the same aggregator - or NULL if the alias cannot be resolved.
     * 
     * This is used wherever aliases need to be compared by what they refer to and not by their text: to find
     * filters over the same attribute and to remove duplicate options of the sorting and advanced search tabs.
     *
     * @param string $attributeAlias
     * @return string|null
     */
    protected function getAttributeIdentity(string $attributeAlias) : ?string
    {
        try {
            $attribute = $this->getMetaObject()->getAttribute($attributeAlias);
        } catch (MetaAttributeNotFoundError $e) {
            return null;
        }
        $aggregator = strtoupper(substr($attributeAlias, strlen(DataAggregation::stripAggregator($attributeAlias))));
        $path = $attribute->getRelationPath();
        
        return $path->toString() . '|' . $attribute->getId() . '|' . $aggregator;
    }
    
    /**
     * TODO Make the method return an array like find_filters_by_attribute() does
     *
     * @param MetaRelationInterface $relation
     * @return Filter
     */
    public function findFilterByRelation(MetaRelationInterface $relation)
    {
        foreach ($this->getFilters() as $filter_widget) {
            if ($filter_widget->isBoundToAttribute() === true && $filter_widget->getAttribute()->is($relation->getLeftKeyAttribute())) {
                $found = $filter_widget;
                break;
            } else {
                $found = null;
            }
        }
        if ($found) {
            return $found;
        } else {
            return false;
        }
    }
    
    /**
     * Returns the first filter based on the given object or it's attributes
     *
     * @param MetaObjectInterface $object
     * @return \exface\Core\Widgets\Filter|boolean
     */
    public function findFiltersByObject(MetaObjectInterface $object)
    {
        $result = array();
        foreach ($this->getFilters() as $filter_widget) {
            if ($filter_widget->isBoundToAttribute() === false) {
                continue;
            }
            try {
                $filter_attr = $this->getMetaObject()->getAttribute($filter_widget->getAttributeAlias());
            } catch (MetaAttributeNotFoundError $e) {
                throw new WidgetConfigurationError($filter_widget, 'Filter attribute "' . $filter_widget->getAttributeAlias() . '" not found for object "' . $this->getMetaObject()->getName() . '" (' . $this->getMetaObject()->getAliasWithNamespace() . ')!', null, $e);
            }
            $filter_object = $filter_attr->getObject();
            if ($object->is($filter_object)) {
                $result[] = $filter_widget;
            } elseif ($filter_widget->getAttribute()->isRelation() && $object->is($filter_widget->getAttribute()->getRelation()->getRightObject())) {
                $result[] = $filter_widget;
            }
        }
        return $result;
    }
    
    /**
     * Adds a new filter over the given relation if it does not exist yet and returns it.
     * 
     * NOTE: by default this method will create a simple `Input` widget (or `InputHidden` for hidden relation 
     * attributes) and not use the default editor configuration To revert to using the default editor of the 
     * attribute for the filter, set the second parameter to TRUE.
     * 
     * Using the default editor like in regular filter had repeatedly caused issues because people would simply 
     * forget, that the filter does not really exist and would start counting ot it or suspect a bug when not
     * founding the filter when attempting to customize it. For AJAX-autosuggests, the AJAX requests also failed 
     * because the filter only exists when the configurator is prefilled (and not on a read-request for a possible 
     * autosuggest or so). Also adding "normal" filters automatically does not draw the user's attention, while 
     * adding a (mostly uncomfortable) simple input will usually require additional customizing leading to a 
     * properly added filter.
     *
     * @param MetaRelationInterface $relation
     * @param bool $useDefaultEditorOfAttribute
     * @return \exface\Core\Widgets\AbstractWidget
     */
    public function addFilterFromRelation(MetaRelationInterface $relation, bool $useDefaultEditorOfAttribute = false) : Filter
    {
        $filter_widget = $this->findFilterByRelation($relation);
        // Create a new hidden filter if there is no such filter already
        if (! $filter_widget) {
            $page = $this->getPage();
            $filter_attr = $relation->getLeftKeyAttribute();
            if ($useDefaultEditorOfAttribute === true) {
                $filter_uxon = $filter_attr->getDefaultEditorUxon();
                $filter_uxon->setProperty('attribute_alias', $filter_attr->getAliasWithRelationPath());
                if ($filter_attr->isHidden() === true && $filter_uxon->hasProperty('visibility') === false) {
                    $filter_uxon->setProperty('visibility', WidgetVisibilityDataType::HIDDEN);
                }
            } else {
                $filter_uxon = new UxonObject([
                    'attribute_alias' => $filter_attr->getAliasWithRelationPath(),
                    'widget_type' => 'Filter',
                    'comparator' => ComparatorDataType::EQUALS,
                    'input_widget' => [
                        'widget_type' => $filter_attr->isHidden() ? 'InputHidden' : 'Input'
                    ]
                ]);
            }
            $filter_widget = WidgetFactory::createFromUxon($page, $filter_uxon, $this->getFilterTab());
            $this->addFilter($filter_widget);
        }
        return $filter_widget;
    }
    
    protected function setLazyLoadingForFilter(Filter $filter_widget)
    {
        // Disable filters on Relations if lazy loading is disabled
        $dataWidget = $this->getWidgetConfigured();
        if (($dataWidget instanceof iSupportLazyLoading) 
            && ! $dataWidget->getLazyLoading() 
            && $filter_widget->isBoundToAttribute() 
            && $filter_widget->getAttribute()->isRelation() 
            && $filter_widget->getInputWidget()->is('InputComboTable')
        ) {
            $filter_widget->setDisabled(true);
        }
        return $filter_widget;
    }
    
    public function setLazyLoading(bool $value)
    {
        foreach ($this->getFilters() as $filter) {
            $this->setLazyLoadingForFilter($filter);
        }
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Widgets\Container::getWidgets()
     */
    public function getWidgets(callable $filter_callback = null)
    {
        if (is_null($this->tabFilters)){
            $this->getFilterTab();
        }
        if (is_null($this->tabSorters)){
            $this->getSorterTab();
        }
        return parent::getWidgets($filter_callback);
    }
    
    /**
     * Returns the data widget, that this configurator is bound to.
     * 
     * This is similar to getWidgetConfigured(), but the latter may also return other widget types
     * (e.g. those using data like charts or diagrams), whild getDataWidget() allways returns the
     * data widget itself.
     * 
     * @return iHaveColumns
     */
    public function getDataWidget() : iHaveColumns
    {
        return $this->getWidgetConfigured();
    }

    /**
     * Gets the caption for a sorter.
     *
     * The caption is determined in the following way:
     * 1. If a column of given columns has the same attribute alias as the sorter, take the caption from that column
     * 2. If it is a related attribute, the attribute name and the related object name (if not the same) is taken: "Name (ObjectName)"
     * 3. Else take the attribute name.
     *
     * @param string $attributeAlias
     * @param DataColumn[] $columns
     * @return string
     */
    protected function getAttributeMenuTitle(string $attributeAlias, array $columns) : string
    {
        $alias = $attributeAlias;
        $attribute = $this->getMetaObject()->getAttribute($attributeAlias);

        // Take the caption from the column if it exists
        $column = current(array_filter($columns, fn($c) => $c->getAttributeAlias() === $alias));
        $caption = $column ? $column->getCaption() : null;
        if ($caption) {
            return $caption;
        }

        // If it is a related attribute: e.g.
        // - TYPE__NAME, tell the user, which object it belongs to - `Name (Type)`
        // - PRODUCT__PRODUCT_GROUP__NAME - `Name (Product group)`
        // - PRODUCT__PRODUCT_GROUP__LABEL - here the LABEL is already "Product group", so we skip the parentheses and
        // just yield `Product group`
        $attrName = $attribute->getName();

        if ($attribute->isRelated()) {
            $objName = $attribute->getRelationPath()->getRelationLast()->getName();

            return ($objName !== $attrName)
                ? $attrName . ' (' . $attribute->getObject()->getName() . ')'
                : $attrName;
        }

        return $attrName;
    }

    /**
     * Returns sortable attribute aliases mapped to their captions, sorted by caption.
     *
     * Captions may occur more than once for different attributes, so consumers must use the alias
     * as key and never the caption. Before 1.44 this method returned `caption => alias`.
     *
     * Use `getSortableAttributeHints()` to get the hints of these attributes.
     *
     * @return array<string, string>
     */
    public function getSortableAttributes() : array
    {
        return array_map(fn(array $option) => $option['caption'], $this->getSortableAttributeOptions());
    }

    /**
     * Returns the hints for the sortable attributes of `getSortableAttributes()`: `alias => hint`.
     *
     * The hints are the same as in the columns: taken from the column showing the attribute or
     * from the metamodel. These are the plain hints without debug information. Aliases without any
     * hint are omitted.
     *
     * @return array<string, string>
     */
    public function getSortableAttributeHints() : array
    {
        return $this->getHintsForOptions($this->getSortableAttributeOptions());
    }

    /**
     * Collects sortable attributes with their caption and the column or attribute they come from.
     *
     * This is the single source for `getSortableAttributes()` and `getSortableAttributeHints()`.
     *
     * @return array<string, array{caption: string, source: DataColumn|MetaAttributeInterface}>
     */
    protected function getSortableAttributeOptions() : array
    {
        $attributesByAlias = [];
        $table = $this->getDataWidget();
        $tableObj = $table->getMetaObject();
        $cols = $table->getColumns();
        $sorters = ($table instanceof iHaveSorters) ? $table->getSorters() : [];
        // Sorters of the data widget come first - they are sortable even if there is no column for them
        foreach ($sorters as $sorter) {
            $attrAlias = $sorter->getProperty('attribute_alias');
            $column = current(array_filter($cols, fn($c) => $c->getAttributeAlias() === $attrAlias));
            $attributesByAlias[$attrAlias] = [
                'caption' => $this->getAttributeMenuTitle($attrAlias, $cols),
                'source' => $column ?: $tableObj->getAttribute($attrAlias)
            ];
        }
        // Also add all optional columns from the configurator - if they are sortable, of course.
        $cols = $this->getColumnsIncludingOptional();
        foreach ($cols as $col) {
            switch (true) {
                // Calculated columns can be sorted over the attributes required by their formula
                case $col->isCalculated():
                    $expr = $col->getCalculationExpression();
                    if ($expr->isFormula()) {
                        foreach ($expr->getRequiredAttributes() as $attrAlias) {
                            $attr = $tableObj->getAttribute($attrAlias);
                            $sortableAlias = $attr->getAliasWithRelationPath();
                            if (! $attr->isSortable() || $attr->isHidden() || array_key_exists($sortableAlias, $attributesByAlias)) {
                                continue;
                            }
                            $attributesByAlias[$sortableAlias] = ['caption' => $attr->getName(), 'source' => $attr];
                        }
                    }
                    break;
                // Columns explicitly marked as not sortable are skipped
                case !$col->isSortable():
                    continue 2;
                // Attribute columns are sorted over their attribute alias including the aggregator (e.g. `:COUNT`),
                // so aggregated columns over the same attribute remain separate options. If multiple columns
                // show the same attribute alias, the first one wins - the same as in the advanced search.
                case $col->isBoundToAttribute():
                    $sortableAlias = $col->getAttributeAlias();
                    // Only catches the exact same alias text. Without it, a later column would overwrite the
                    // option of the first one. Different aliases for the same attribute (e.g. `X__LABEL` and
                    // `X__NAME`) are removed afterwards by `removeOptionsForSameAttribute()`.
                    if (array_key_exists($sortableAlias, $attributesByAlias)) {
                        continue 2;
                    }
                    $attributesByAlias[$sortableAlias] = [
                        'caption' => $col->getCaption() ?? $col->getAttribute()->getName(),
                        'source' => $col
                    ];
                    break;
            }
        }
        // The checks above only compare alias texts. Different aliases may still point to the same attribute
        // (e.g. `LABEL` and the original label attribute) - remove those duplicates, keeping the first option.
        $attributesByAlias = $this->removeOptionsForSameAttribute($attributesByAlias);
        uasort($attributesByAlias, fn(array $a, array $b) => strcmp($a['caption'], $b['caption']));
        return $attributesByAlias;
    }

    /**
     * Removes options, that point to the same attribute as a previous option - e.g. `LABEL` and the original
     * label attribute or the same attribute via different aliases.
     *
     * This is needed in addition to the `array_key_exists()` checks when collecting the options: those only
     * compare alias texts, so `ORDER__CREATOR__LABEL` (from a column) and `ORDER__CREATOR__FULL_NAME` (from a
     * relation filter turned into a filter over the label) would both be kept although they are the same
     * attribute. Users would see the same caption twice and might pick the wrong option. Here aliases are
     * compared by their identity (see `getAttributeIdentity()`) instead.
     *
     * The first option wins, so options of columns, which are added first, are kept. Aliases with different
     * relation paths or aggregators are different options. Aliases, that cannot be resolved, are kept as-is.
     *
     * @param array<string, array{caption: string, source: mixed}> $options
     * @return array<string, array{caption: string, source: mixed}>
     */
    protected function removeOptionsForSameAttribute(array $options) : array
    {
        $seen = [];
        foreach ($options as $alias => $option) {
            $identity = $this->getAttributeIdentity($alias);
            if ($identity === null) {
                continue;
            }
            if (isset($seen[$identity])) {
                unset($options[$alias]);
            } else {
                $seen[$identity] = true;
            }
        }
        return $options;
    }

    /**
     * Returns searchable attribute aliases mapped to their captions, sorted by caption.
     *
     * Captions may occur more than once for different attributes, so consumers must use the alias
     * as key and never the caption. Before 1.44 this method returned `caption => alias`.
     *
     * Use `getFilterableAttributeHints()` to get the hints of these attributes.
     *
     * @param string[] $excludeAttributeAliases
     * @return array<string, string>
     */
    public function getFilterableAttributes(array $excludeAttributeAliases = []) : array
    {
        return array_map(
            fn(array $option) => $option['caption'],
            $this->getFilterableAttributeOptions($excludeAttributeAliases)
        );
    }

    /**
     * Returns the hints for the searchable attributes of `getFilterableAttributes()`: `alias => hint`.
     *
     * The hint is taken from the column or filter, that made the attribute searchable. Attributes
     * required by formulas of calculated columns use the hint from the metamodel. These are the plain
     * hints without debug information.
     *
     * @param string[] $excludeAttributeAliases
     * @return array<string, string>
     */
    public function getFilterableAttributeHints(array $excludeAttributeAliases = []) : array
    {
        return $this->getHintsForOptions($this->getFilterableAttributeOptions($excludeAttributeAliases));
    }

    /**
     * Resolves the hints for options of `getFilterableAttributeOptions()` or `getSortableAttributeOptions()`.
     *
     * Every tab of the configurator thus shows the same hint for the same attribute.
     *
     * @param array<string, array{caption: string, source: DataColumn|Filter|MetaAttributeInterface}> $options
     * @return array<string, string>
     */
    protected function getHintsForOptions(array $options) : array
    {
        $hints = [];
        foreach ($options as $alias => $option) {
            $source = $option['source'];
            switch (true) {
                // Attributes without a column (e.g. required by formulas) have no widget of their own
                case $source instanceof MetaAttributeInterface:
                    $hint = $source->getHint();
                    break;
                // Filters describe their attribute via their input widget
                case $source instanceof Filter:
                    $hint = $source->getInputWidget()->getHint(false);
                    break;
                // Columns have a custom hint or one generated from their attribute
                default:
                    $hint = $source->getHint(false);
                    break;
            }
            // Fall back to the metamodel if the widget does not describe the attribute
            if (($hint === null || trim($hint) === '') && $this->getMetaObject()->hasAttribute($alias)) {
                $hint = $this->getMetaObject()->getAttribute($alias)->getHint();
            }
            $hint = trim($hint ?? '');
            if ($hint !== '') {
                $hints[$alias] = $hint;
            }
        }
        return $hints;
    }

    /**
     * Returns the hints for the columns of the data widget and its optional columns: `column widget id => hint`.
     *
     * The keys are the widget ids of the columns, because they are unique. Data column names are not: they
     * are derived from the attribute alias, so multiple columns showing the same attribute would share the
     * same key and overwrite each others hints. Calculated columns may even have no data column name at all.
     * These are the plain hints without debug information. Columns without any hint are omitted.
     *
     * @return array<string, string>
     */
    public function getColumnHints() : array
    {
        $hints = [];
        foreach ($this->getColumnsIncludingOptional() as $col) {
            $hint = trim($col->getHint(false) ?? '');
            if ($hint !== '') {
                $hints[$col->getId()] = $hint;
            }
        }
        return $hints;
    }

    /**
     * Returns the columns of the data widget followed by the optional columns of the configurator.
     *
     * Optional columns are not part of the data widget when rendering, but users can enable them in the
     * columns tab, sort and filter over them and see their hints. Everything in the configurator, that
     * deals with columns, must use this list to see the same columns.
     *
     * Only `DataTableConfigurator` has optional columns. For all other configurators (e.g. of charts or maps)
     * this returns just the columns of the data widget.
     *
     * @return DataColumn[]
     */
    public function getColumnsIncludingOptional() : array
    {
        $cols = $this->getDataWidget()->getColumns();
        if (($this instanceof DataTableConfigurator) && $this->hasOptionalColumns()) {
            $cols = array_merge($cols, $this->getOptionalColumns());
        }
        return $cols;
    }

    /**
     * Collects searchable attributes with their caption and the widget or attribute they come from.
     *
     * This is the single source for `getFilterableAttributes()` and `getFilterableAttributeHints()`, so
     * captions and hints always refer to the same options.
     *
     * @param string[] $excludeAttributeAliases
     * @return array<string, array{caption: string, source: DataColumn|Filter|MetaAttributeInterface}>
     */
    protected function getFilterableAttributeOptions(array $excludeAttributeAliases = []) : array
    {
        $attributesByAlias = [];
        $table = $this->getDataWidget();
        $tableObj = $table->getMetaObject();

        // Allow filtering over all columns - directly visible or optional column selectable on-demand
        $cols = $this->getColumnsIncludingOptional();
        foreach ($cols as $col) {
            $columnAlias = $col->getAttributeAlias();
            switch (true) {
                // Only catches the exact same alias text, so a later column does not overwrite the first one.
                // Different aliases for the same attribute are removed by `removeOptionsForSameAttribute()` below.
                case $columnAlias !== null && array_key_exists($columnAlias, $attributesByAlias):
                    continue 2;
                case ($col->isHidden() && ! ($col->isBoundToAttribute() && $col->getAttribute()->isUidForObject())):
                    continue 2;
                case $col->isCalculated():
                    $expr = $col->getCalculationExpression();
                    if ($expr->isFormula()) {
                        foreach ($expr->getRequiredAttributes() as $attrAlias) {
                            $attr = $tableObj->getAttribute($attrAlias);
                            $searchableAlias = $attr->getAliasWithRelationPath();
                            if (! $attr->isFilterable() || $attr->isHidden() || array_key_exists($searchableAlias, $attributesByAlias)) {
                                continue;
                            }
                            $attributesByAlias[$searchableAlias] = ['caption' => $attr->getName(), 'source' => $attr];
                        }
                    }
                    break;
                case ! $col->isFilterable():
                case ! $col->isBoundToAttribute():
                case ($col->isHidden() && !$col->getAttribute()->isUidForObject()):
                    continue 2;
                default:
                    $attributesByAlias[$columnAlias] = ['caption' => $this->getAttributeMenuTitle($columnAlias, $cols), 'source' => $col];
            }
        }

        // Also add all regular filters to the advanced search filters
        foreach ($this->getFilters() as $filter) {
            $filterAttr = $filter->getAttribute();
            // If the filter has no attribute, skip it
            if ($filterAttr === null) {
                continue;
            }
            $filterAttrAlias = $filter->getAttributeAlias();
            // Prevent duplicates
            switch (true) {
                // Exclude explicitly excluded attributes
                case in_array($filter->getAttributeAlias(), $excludeAttributeAliases, true):
                // If this alias is already in the list
                case $filterAttrAlias !== null && array_key_exists($filterAttrAlias, $attributesByAlias):
                // Skip hidden filters in general
                case $filter->isHidden() || $filter->getInputWidget() instanceof InputHidden:
                // Also skip filters, that are based on other objects (e.g. for subsheets)
                // It is hard to say, what the user would expect when setting them as they are not even always visible
                // as columns.
                case $filter->getMetaObject() !== $this->getMetaObject():
                    continue 2;
                case $filterAttr->isRelation() && ! DataAggregation::hasAggregation($filterAttrAlias):
                    $filterRightObj = $filterAttr->getRelation()->getRightObject();
                    if ($filterRightObj->hasLabelAttribute()) {
                        $searchableAlias = RelationPath::join($filterAttr->getAliasWithRelationPath(), $filterRightObj->getLabelAttributeAlias());
                        if (! array_key_exists($searchableAlias, $attributesByAlias)) {
                            $attributesByAlias[$searchableAlias] = [
                                'caption' => $filter->getCaption() ?? $this->getAttributeMenuTitle($filterAttrAlias, $cols),
                                'source' => $filter
                            ];
                        }
                    } else {
                        // If we do not have a LABEL - what should we filter over? The UID?
                        // Skip this case for now
                        continue 2;
                    }
                    break;
                // Regular filters can be added as-is
                default:
                    $attributesByAlias[$filterAttrAlias] = ['caption' => $this->getAttributeMenuTitle($filterAttrAlias, $cols), 'source' => $filter];
                    break;
            }
        }
        // The checks above only compare alias texts. A column showing `X__LABEL` and a relation filter turned into
        // `X__FULL_NAME` have different aliases, but are the same attribute - remove those duplicates, keeping the
        // first (column) option, so header filters and the advanced search use the same alias.
        $attributesByAlias = $this->removeOptionsForSameAttribute($attributesByAlias);

        uasort($attributesByAlias, fn(array $a, array $b) => strcmp($a['caption'], $b['caption']));
        return $attributesByAlias;
    }
}