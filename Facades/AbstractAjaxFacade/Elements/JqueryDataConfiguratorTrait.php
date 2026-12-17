<?php
namespace exface\Core\Facades\AbstractAjaxFacade\Elements;

use exface\Core\Interfaces\Actions\ActionInterface;

/**
 * 
 * @method \exface\Core\Widgets\DataConfigurator getWidget()
 * 
 * @author Andrej Kabachnik
 *
 */
trait JqueryDataConfiguratorTrait 
{
    protected function init()
    {
        $result = parent::init();
        
        $this->registerFiltersWithApplyOnChange();
        
        return $result;
    }
    
    /**
     * 
     * @param AbstractJqueryElement $elementToRefresh
     */
    public function registerFiltersWithApplyOnChange(AbstractJqueryElement $elementToRefresh = null, int $waitMs = 50)
    {
        $widget = $this->getWidget();
        foreach ($widget->getFilters() as $filter) {
            // For each filter with auto-apply trigger a refresh once the value of the filter changes.
            if ($filter->getApplyOnChange()) {
                $elementToRefresh = is_null($elementToRefresh) ? $this->getFacade()->getElement($widget->getWidgetConfigured()) : $elementToRefresh;
                $filter_element = $this->getFacade()->getElement($filter);
                // Wrap the refresh in setTimeout() to make sure multiple filter can get their values before
                // one of the actually triggers the refresh. This also solved a strange bug, where the refresh
                // did not start with the first value change, but only with the second one an onwards.
                $filter_element->addOnChangeScript("setTimeout(function(){ {$elementToRefresh->buildJsRefresh()} }, {$waitMs});");
            }
        }
        return;
    }

    /**
     * Returns the filters of a data object, and adds a hidden flag, indicating whether the filter is hidden or not. 
     * This only works for rendered filters, as it gets the current JS values of the filters.
     *
     * @return string 
     */
    public function buildJsFilterGetter() : string
    {
        $widget = $this->getWidget();
        $filters = [];
        $nestedGroups = [];

        foreach ($widget->getFilters() as $filter) {
            $filterElement = $this->getFacade()->getElement($filter);
            if ($filter->hasCustomConditionGroup() === true) {
                $nestedGroups[] = preg_replace(
                    '/\}\s*$/',
                    ', "hidden" : ' . $this->escapeBool($filter->isHidden() === true) . '}',
                    preg_replace('/,\s*\}\s*$/', '}', $filterElement->buildJsCustomConditionGroup())
                );
            } else {
                $filters[] = $filterElement->buildJsConditionGetter(
                    null,
                    $widget->getMetaObject(),
                    $filter->isHidden() === true
                );
            }
        }

        $filters = array_filter($filters);
        if (empty($filters) === false || empty($nestedGroups) === false) {
            return '{operator: "AND", ignore_empty_values: true, conditions: [' . implode(",\n", $filters) . '], nested_groups: [' . implode(",\n", $nestedGroups) . ']}';
        }

        return '';
    }
    
    /**
     * The data JS-object of a configurator widget contains filters, sorters, etc., that are
     * required to read the corresponding data.
     * 
     * NOTE: since data widgets are sometimes used within other widgets (i.e. InputComboTable)
     * without being really rendered, the data getter can be operate in two modes: rendered
     * and unrendered. While the former relies on the current value of rendered elements,
     * the latter will only include values defined in UXON. 
     * 
     * @param ActionInterface $action
     * @param boolean $unrendered
     * @return string
     */
    public function buildJsDataGetter(ActionInterface $action = null, bool $unrendered = false)
    {
        $widget = $this->getWidget();
        $filtersConditionGroupJs = $this->buildJsConditionGroupGetter($widget->getFilters(), $unrendered);

        // Now handle columns. When requesting data for a datatable, pass the columns to the server - e.g. for
        // export actions
        $columnsJs = '';
        if ($widget->getDataWidget() instanceof \exface\Core\Widgets\DataTable){
            $columns = $widget->getDataWidget()->getColumns();
            $columnsJs = ', columns: [';
            foreach ($columns as $column) {
                if ($column->getDataColumnName() === null) {
                    continue;
                }
                if ($column->getAttributeAlias() !== null) {
                    $columnJs = '{ attribute_alias: "' . $column->getAttributeAlias() . '" ';
                    if ($column->getDataColumnName() !== $column->getAttributeAlias()){
                        $columnJs .= ', name: "' . $column->getDataColumnName() . '" ';
                    }
                } elseif ($column->isCalculated() && ! $column->getCalculationExpression()->isEmpty()) {
                    $columnJs = '{ name: "' . $column->getDataColumnName() . '" ';
                    $columnJs .= ' , expression: "' . $column->getCalculationExpression() . '" ';
                } else {
                    continue;
                }

                $columnJs .= '}';
                $columnsJs .= $columnJs . ', ';
            }
            $columnsJs .= ']';
        }

        return "{oId: '" . $widget->getMetaObject()->getId() . "'" . ($filtersConditionGroupJs !== '' ? ", filters: " . $filtersConditionGroupJs : "") . $columnsJs ."}";
    }
    
    /**
     * Returns a JS condition group object with the current values of the given filters or an empty string if there are no filters.
     * 
     * Filters based on related objects are placed in separate nested groups with `object_relation_path_to_outside`.
     * Pass a subset of the configurator's filters to get only some of them - e.g. only those, the user cannot change.
     * 
     * @see buildJsDataGetter() for the meaning of $unrendered
     * 
     * @param \exface\Core\Widgets\Filter[] $filters
     * @param bool $unrendered
     * @return string
     */
    public function buildJsConditionGroupGetter(array $filters, bool $unrendered = false) : string
    {
        $relatedGroupFilters = [];
        $directFilters = [];
        
        // See if any filters belong into a separate condition group because they are based on a related object.
        foreach ($filters as $filter) {
            $filterRelPath = $filter->getObjectRelationPathToParent();
            if ($filterRelPath !== null && ! $filterRelPath->isEmpty()) {
                $relatedGroupFilters[$filterRelPath->toString()][] = $filter;
            } else {
                $directFilters[] = $filter;
            }
        }

        // Prepare a reusable function to render condition and nested group JS for an array of filter widgets.
        // It is used for direct filters and for every group of filters on a related object below.
        $buildConditionsAndGroups = function(array $filters) use ($unrendered) {
            $conditions = [];
            $nestedGroups = [];
            // Turn direct filters into first-level conditions and nested groups (if they have a custom condition group)
            foreach ($filters as $filter) {
                $filterElement = $this->getFacade()->getElement($filter);
                $filter_value = null;
                if ($unrendered === true) {
                    if ($link = $filter->getValueWidgetLink()) {
                        $linked_element = $this->getFacade()->getElement($link->getTargetWidget());
                        $filter_value = $linked_element->buildJsValueGetter($link->getTargetCoordinate());
                    } else {
                        // RangeFilter needs special handling in unrendered mode:
                        // getValue() concatenates "from..to", resulting in ".." when both are empty,
                        // so if the from/to values are not set (and theres no widget link), we need to pass an empty string instead
                        if ($filter instanceof \exface\Core\Widgets\RangeFilter && $filter->hasValue() === false) {
                            $filter_value = '""';
                        } else {
                            $filter_value = '"' . $filter->getValue() . '"';
                        }
                    }
                }

                if ($filter->hasCustomConditionGroup() === true) {
                    $nestedGroups[] = $filterElement->buildJsCustomConditionGroup($filter_value);
                } else {
                    $conditions[] = $filterElement->buildJsConditionGetter($filter_value, $filter->getMetaObject());
                }
            }
            // Remove empty values
            $conditions = array_filter($conditions);
            return [$conditions, $nestedGroups];
        };
        
        // No use the function to build an array of JS for conditions and nested groups.
        // First - direct filters (those that are not based on a related object) as first-level conditions and nested groups.
        list($conditions, $nestedGroups) = $buildConditionsAndGroups($directFilters);
        // Then add nested groups for filters based on related objects.
        foreach ($relatedGroupFilters as $relPath => $relFilters) {
            list($relConditions, $relNestedGroups) = $buildConditionsAndGroups($relFilters);
            // All filters have the same metaobject, so we can use the first one as condition group base.
            $baseObject = $relFilters[0]->getMetaObject();
            $nestedGroups[] = '{operator: "AND", ignore_empty_values: true, object_alias: "' . $baseObject->getAliasWithNamespace() . '", object_relation_path_to_outside: "' . $relPath . '", conditions: [' . implode(",\n", $relConditions) . '], nested_groups: [' . implode(",\n", $relNestedGroups) . ']}';
        }
        
        // Put conditions and nested groups together in a single JS snippet.
        $conditionsJs = '[' . implode(",\n", $conditions) . ']';
        //$conditionsJs .= ".filter(function(oCond){return oCond.value !== null && oCond.value !== undefined && oCond.value !== '';})";
        if (empty($conditions) === false  || empty($nestedGroups) === false) {
            return '{operator: "AND", ignore_empty_values: true, conditions: ' . $conditionsJs . ', nested_groups: [' . implode(",\n", $nestedGroups) . ']}';
        }
        return '';
    }
    
    /**
     * 
     * @return string
     */
    protected function buildJsRefreshOnEnter()
    {
        // Use keyup() instead of keypress() because the latter did not work with jEasyUI combos.
        return <<<JS
        setTimeout(function(){
            $('#{$this->getId()}').find('input').keyup(function (ev) {
                var keycode = (ev.keyCode ? ev.keyCode : ev.which);
                if (keycode == '13') {
                    {$this->buildJsRefreshConfiguredWidget(false)};
                }
            })
        }, 10);

JS;
    }
    
    /**
     * Registers a jQuery custom event handler that refreshes the configured widget if effected by an action.
     * 
     * Returns JS code to register a listener on `document` for the custom jQuery event 
     * `actionperformed`. The listener will see if the widget configured is affected
     * by the event (e.g. by the action effects) and triggers a refresh on the widget.
     * 
     * By default the script does nothing if there is no DOM element matchnig the id of
     * the configured element. This check can be disabled by setting $onlyIfDomExists to false.
     * 
     * @param string $scriptJs
     * @param bool $onlyIfDomExists
     * @return string
     */
    protected function buildJsRegisterOnActionPerformed(string $scriptJs, bool $onlyIfDomExists = true) : string
    {
        $dataWidget = $this->getWidget()->getDataWidget();
        if ($dataWidget->hasAutorefreshData() === false) {
            return '';
        }
        $dataEl = $this->getFacade()->getElement($dataWidget);
        $onlyIfDomExistsJs = $onlyIfDomExists ? 'true' : 'false';
        $effectedAliases = [];
        foreach ($dataWidget->getMetaObjectsEffectingThisWidget() as $object) {
            if ($object->getAliasWithNamespace() !== null) {
                $effectedAliases[] = $object->getAliasWithNamespace();
            }
        }
        $effectedAliasesJs = json_encode(array_values(array_unique($effectedAliases)));
        $actionperformed = AbstractJqueryElement::EVENT_NAME_ACTIONPERFORMED;
        // Elements, that handle only the rows processed by an action, provide their own JS. Like other optional
        // capabilities of facade elements (e.g. addOnErrorScript()), this is detected via method_exists().
        $commitChangesJs = method_exists($dataEl, 'buildJsCommitChangesHandledByAction') 
            ? $dataEl->buildJsCommitChangesHandledByAction() 
            : $dataEl->buildJsDataSetter($dataEl->buildJsDataGetter());

        return <<<JS

$( document ).off( "{$actionperformed}.{$this->getId()}" );
$( document ).on( "{$actionperformed}.{$this->getId()}", function( oEvent, oParams ) {
    var oEffect = {};
    var bOnlyIfDomExists = {$onlyIfDomExistsJs};
    var aUsedObjectAliases = {$effectedAliasesJs};
    var sConfiguredWidgetId = "{$this->getWidget()->getDataWidget()->getId()}";
    var oDirectEffect, oIndirectEffect;
    var fnRefresh = function() {
        {$scriptJs}
    };

    // Avoid errors if widget was removed already
    if (bOnlyIfDomExists && $('#{$dataEl->getId()}').length === 0) {
        return;
    }

    if (oParams.refresh_not_widgets.indexOf(sConfiguredWidgetId) !== -1) {
        return;
    }

    if (oParams.refresh_widgets.indexOf(sConfiguredWidgetId) !== -1) {
        fnRefresh();
        return;
    }

    for (var i = 0; i < oParams.effects.length; i++) {
        oEffect = oParams.effects[i];
        if (oEffect.effected_object === '{$dataWidget->getMetaObject()->getAliasWithNamespace()}') {
            if (oDirectEffect === undefined || (oDirectEffect.handles_changes === false && oEffect.handles_changes === true)) {
                oDirectEffect = oEffect;
                if (oEffect.handles_changes === true) {
                    break;
                } else {
                    continue;
                }
            }
        }
        if (oIndirectEffect === undefined && aUsedObjectAliases.indexOf(oEffect.effected_object) !== -1) {
            oIndirectEffect = oEffect;
        }
    }
    // refresh immediately if directly affected or delayed if it is an indirect effect
    if (oDirectEffect !== undefined) {
        // If a directly affecting action saves our changes, reset them before refreshing. If the data element
        // can tell, that the action handled only some rows (e.g. spreadsheets with input_rows: selected), the
        // changes of all other rows are kept.
        // See Docs/Roadmap/Lazy_refresh_with_user_data/index.md
        if (oDirectEffect.handles_changes === true) {
            {$commitChangesJs}
        }
        fnRefresh();
    } else if (oIndirectEffect !== undefined) {
        setTimeout(fnRefresh, 100);
    }
});

JS;
    }
    
    /**
     * 
     * @param bool $keepPagination
     * @return string
     */
    protected function buildJsRefreshConfiguredWidget(bool $keepPagination) : string
    {
        return $this->getFacade()->getElement($this->getWidget()->getWidgetConfigured())->buildJsRefresh($keepPagination);
    }
                
    /**
     * In a configurator, all filters must be validated before it's data can be used.
     * 
     * @see JqueryContainerTrait::getWidgetsToValidate()
     */
    protected function getWidgetsToValidate()
    {
        return $this->getWidget()->getFilters();
    }
    
    /**
     *
     * {@inheritdoc}
     * @see JqueryContainerTrait::buildJsResetter()
     */
    public function buildJsResetter() : string
    {
        return parent::buildJsResetter() . ';' 
            . $this->getFacade()->getElement($this->getWidget()->getDataWidget())->buildJsRefresh();
    }
}