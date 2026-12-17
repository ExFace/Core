<?php
namespace exface\Core\Facades\AbstractAjaxFacade\Elements;

use exface\Core\Factories\WidgetLinkFactory;
use exface\Core\Interfaces\Widgets\WidgetLinkCoordinateInterface;
use exface\Core\Exceptions\Widgets\WidgetCoordinateUnresolvableError;

use exface\Core\Interfaces\Actions\ActionInterface;
use exface\Core\Interfaces\Widgets\iShowSingleAttribute;
use exface\Core\CommonLogic\DataSheets\DataColumn;
use exface\Core\Widgets\Container;

/**
 *
 * @method \exface\Core\Widgets\Container getWidget()
 *        
 * @author Andrej Kabachnik
 *        
 */
trait JqueryContainerTrait {

    public function buildHtmlForChildren()
    {
        $output = '';
        foreach ($this->getWidget()->getChildren() as $subw) {
            $output .= $this->getFacade()->getElement($subw)->buildHtml() . "\n";
        }        
        return $output;
    }

    public function buildJsForChildren()
    {
        $output = '';
        foreach ($this->getWidget()->getChildren() as $subw) {
            $output .= $this->getFacade()->getElement($subw)->buildJs() . "\n";
        }
        return $output;
    }

    public function buildHtmlForWidgets()
    {
        $output = '';
        foreach ($this->getWidget()->getWidgets() as $subw) {
            $output .= $this->getFacade()->getElement($subw)->buildHtml() . "\n";
        }
        return $output;
    }

    public function buildJsForWidgets()
    {
        $output = '';
        foreach ($this->getWidget()->getWidgets() as $subw) {
            $output .= $this->getFacade()->getElement($subw)->buildJs() . "\n";
        }
        return $output;
    }

    /**
     *
     * {@inheritdoc}
     *
     * @see \exface\Core\Facades\AbstractAjaxFacade\Elements\AbstractJqueryElement::buildJsDataGetter()
     */
    public function buildJsDataGetter(ActionInterface $action = null)
    {
        /* @var $widget \exface\Core\Widgets\Container */
        $widget = $this->getWidget();
        $data_getters = array();
        // Collect JS data objects from all inputs in the container
        foreach ($widget->getInputWidgets() as $child) {
            if (! $child->implementsInterface('iSupportStagedWriting')) {
                $data_getters[] = $this->getFacade()->getElement($child)->buildJsDataGetter($action);
            } else {
                // TODO get data from non-input widgets, that support deferred CRUD operations staging their data in the GUI
            }
        }
        if (count($data_getters) > 0) {
            // Merge all the JS data objects, but remember to overwrite the head oId in the resulting object with the object id
            // of the container itself at the end! Otherwise the object id of the last widget in the container would win!
            return "$.extend(true, {},\n" . implode(",\n", $data_getters) . ",\n{oId: '" . $widget->getMetaObject()->getId() . "'}\n)";
        } else {
            return "{oId: '{$widget->getMetaObject()->getId()}', rows: []}";
        }
    }
    
    /**
     * Returns an inline JS snippet which validates the input elements of the container.
     * Returns true if all elements are valid, returns false if at least one element is
     * invalid.
     *
     * @return string
     */
    public function buildJsValidator(?string $valJs = null) : string
    {        
        $output = '(function(){';
        foreach ($this->getWidgetsToValidate() as $child) {
            $validator = $this->getFacade()->getElement($child)->buildJsValidator();
            $output .= '
					if(!' . $validator . ') { return false; }';
        }
        $output .= '
					return true;
				})()';
        
        return $output;
    }
    
    /**
     *
     * {@inheritDoc}
     * @see AbstractJqueryElement::validateValueGetterCoordinate()
     */
    protected function validateValueGetterCoordinate(WidgetLinkCoordinateInterface $coord) : void
    {
        if ($coord->getRowCoordinate() !== null || $coord->hasAggregator()) {
            throw new WidgetCoordinateUnresolvableError($this->getWidget(), $coord, 'Row coordinates are not supported by this container!');
        }
    }

    /**
     * {@inheritDoc}
     * @see AbstractJqueryElement::buildJsValueGetter()
     */
    public function buildJsValueGetter(string|WidgetLinkCoordinateInterface|null $coord = null) : string
    {
        $coord = WidgetLinkFactory::createCoordinateFromAnything($coord);
        $this->validateValueGetterCoordinate($coord);
        $dataColumnName = $coord->getColumnCoordinate();
        if ($dataColumnName === null) {
            if ($this->getMetaObject()->hasUidAttribute()) {
                $dataColumnName = DataColumn::sanitizeColumnName($this->getMetaObject()->getUidAttributeAlias());
            } else {
                return parent::buildJsValueGetter($dataColumnName);
            }
        }
        // TODO Currently AbstractJqueryElement::buildJsDataGetter() uses attribute aliases as row object keys
        // preferably. This value getter here will fail to find such a column if the attribute alias is not
        // the same as the data column name (e.g. has an aggregator). Here is an ugly workaround, but we really
        // should force data getters to use data column names in their results!
        return <<<JS
function(oRow){
    var sKey = '{$dataColumnName}';
    var mVal = oRow[sKey];
    if (mVal !== undefined) {
        return mVal; 
    }
    sKey = (function(str) {
        const lastIdx = str.lastIndexOf("_");
        if (lastIdx === -1) return str;
        return (str.substring(0, lastIdx) + ":" + str.substring(lastIdx + 1));
    })(sKey);
    return oRow[sKey];
}({$this->buildJsDataGetter()}.rows[0] || {})
JS;
    }
    
    /**
     * Returns a JavaScript snippet which handles the situation where not all input elements are
     * valid.
     * The invalid elements are collected and an error message is displayed.
     *
     * @return string
     */
    public function buildJsValidationError()
    {
        $widget = $this->getWidget();
        
        $output = '
				var invalidElements = [];';
        foreach ($this->getWidgetsToValidate() as $child) {
            $validator = $this->getFacade()->getElement($child)->buildJsValidator();
            if (! $alias = $child->getCaption()) {
                $alias = method_exists($child, 'getAttributeAlias') ? $child->getAttributeAlias() : $child->getMetaObject()->getAliasWithNamespace();
            }
            $output .= '
				if(!' . $validator . ') { invalidElements.push("' . $alias . '"); }';
        }
        $output .= '
				' . $this->buildJsShowMessageError('"' . $this->translate('MESSAGE.FILL_REQUIRED_ATTRIBUTES') . ' " + invalidElements.join(", ")');
        
        return $output;
    }
    
    /**
     * Returns all children of the widget represented by this element, that need validation
     * 
     * @return \exface\Core\Interfaces\WidgetInterface[]
     */
    protected function getWidgetsToValidate()
    {
        return $this->getWidget()->getInputWidgets();
    }
    
    /**
     * Builds a JS snippet wrapped in an IIFE, that fills values of elements in the container with
     * data from the given JS data sheet. 
     * 
     * The input must be valid JS code representing or returning a JS data sheet.
     * 
     * For example, this code will extract data from a table and put it into a container:
     * $container->buildJsDataSetter($table->buildJsDataGetter())
     * 
     * @param string $jsData
     * @return string
     */
    public function buildJsDataSetter(string $jsData) : string
    {
        $setters = '';
        foreach ($this->getWidget()->getWidgets() as $child) {
            if (! ($child instanceof iShowSingleAttribute) || ! $child->isBoundToAttribute()) {
                continue;
            }
            $setters .= <<<JS
            
                if (row['{$child->getAttributeAlias()}']) {
                    {$this->getFacade()->getElement($child)->buildJsValueSetter('row["' . $child->getAttributeAlias() . '"]')};
                }
JS;
        }
        return <<<JS

        (function(data) {
            var row = data.rows[0];
            if (! row || row.length === 0) {
                return;
            }
            {$setters}
        })({$jsData})
JS;
    }
         
    /**
     * Destroying a container means destroying all children.
     * 
     * @see AbstractJqueryElement::buildJsDestroy()
     */
    public function buildJsDestroy() : string
    {
        $output = '';
        foreach ($this->getWidget()->getChildren() as $subw) {
            $output .= $this->getFacade()->getElement($subw)->buildJsDestroy() . "\n";
        }
        return $output;
    }
    
    /**
     * Resetting a container means resetting all children.
     * 
     * @see AbstractJqueryElement::buildJsDestroy()
     */
    public function buildJsResetter() : string
    {
        $output = '';
        foreach ($this->getWidget()->getChildren() as $subw) {
            $output .= $this->getFacade()->getElement($subw)->buildJsResetter() . ";\n";
        }
        return $output;
    }
    
    /**
     * Registers a jQuery custom event handler that refreshes the container contents if effected by an action.
     *
     * Returns JS code to register a listener on `document` for the custom jQuery event `actionperformed`. 
     * The listener will check if the widget configured is affected by the event (e.g. by the action effects) and 
     * trigger a refresh (= js code passed to theis method) on the widget.
     * 
     * The passed JS code will have access to the event parameters including action effects via `oEventParams`.
     * 
     * ## When is a container refreshed?
     * 
     * By default, a container is refreshed (= the passed code is called) if
     * - it is to be refreshed explicitly (e.g. the button has a `refresh_widget_ids` or `refresh_input` 
     * explicitly set to `true`)
     * - its main object is effected by an action directly AND
     *  - there are not unsaved changes in the container
     *  - or the action is handling changes (= direct hit by a change handler action)
     * - one of the related objects used within the container is effected directly AND the container has no
     * unsaved changes
     * 
     * **Exclusions:**
     * - By default, the script will not be executed if the container has changes and the action does not
     * handle those changes directly - i.e. there is no direct action effect with `handles_changes` set to `true`. 
     * In this case, a toast tells the user, that the data was not refreshed (only if the container is visible).
     * Changes marked with `keptOnRefresh: true` by their element do not count here, because they are not lost 
     * by a refresh - e.g. in a `DataSpreadSheet`, that sends them to a `ReadData` with a 
     * `join_data_sheet: "[#~task:prefill#]"`.
     *- The container is not refreshed if it is explicitly excluded via `refresh_input`
     * being set to `false` on the button.
     * - The event is ignored completely (no refresh, no toast) if `buildJsCheckIgnoreActionPerformed()`
     * returns `true` - e.g. for a dialog, that is currently being closed.
     * 
     * Thus, the behavior is slightly different from that of data widgets. Refreshing the entire container (e.g. Dialog) 
     * blocks user interaction, so we try to do it only when really necessary. In Dialog particularly, any action 
     * performed inside a nested dialog is considered to have an indirect effect on the object of the outer dialog. 
     * These effects do not lead to a refresh. Instead, the Dialog will only be refreshed if the action effects its 
     * object or objects used by inner widgets explicitly. Effects with a relation path are always ignored, even if
     * the relation is inherited and the effected object is the main object of the container.
     * 
     * ## Common examples
     * 
     * - SaveData button of a dialog will always refresh it because it is a direct effect, and it handles changes
     * - Lookup buttons will not refresh the dialog because they do not handle changes
     * - SaveData in a dialog opened from an outer dialog (e.g. editing a COMMENT on a REPORT) will only refresh
     * the outer dialog, if that includes a widget with a relation to the inner dialog object: e.g. COMMENT_ID:COUNT
     * in the header of the REPORT widget
     * - CallWidgetFunction buttons inside the container will not refresh it because they do not handle changes
     *
     * @param string $scriptJs
     * @return string
     */
    protected function buildJsRegisterOnActionPerformed(string $scriptJs, bool $doNotCallOnUnhandledChanges = true) : string
    {
        $relatedObjAliases = [];
        foreach ($this->getWidget()->getMetaObjectsEffectingThisWidget() as $obj) {
            $relatedObjAliases[] = $obj->getAliasWithNamespace();
        }
        $relatedObjAliasesJs = json_encode(array_values(array_unique($relatedObjAliases)));
        $actionperformed = AbstractJqueryElement::EVENT_NAME_ACTIONPERFORMED;
        $keptOnRefreshProp = AbstractJqueryElement::CHANGE_PROPERTY_KEPT_ON_REFRESH;
        return <<<JS
        
$( document ).off( "{$actionperformed}.{$this->getId()}" );
$( document ).on( "{$actionperformed}.{$this->getId()}", function( oEvent, oParams ) {
    var oEffect, oHit;
    var aChanges = [];
    var aRelatedObjectAliases = {$relatedObjAliasesJs};
    var sMainObjectAlias = '{$this->getMetaObject()->getAliasWithNamespace()}';
    var sWidgetId = {$this->escapeString($this->getWidget()->getId())};
    var bCheckChanges = {$this->escapeBool($doNotCallOnUnhandledChanges)};
    var fnRefresh = function(oEventParams, oEffectHit) {
        // console.log('refresh {$this->getCaption()} due to effect ', oEffectHit);
        {$scriptJs}
    };
    
    if (oParams.refresh_not_widgets.indexOf(sWidgetId) !== -1) {
        return;
    }
    
    if ({$this->buildJsCheckIgnoreActionPerformed()}) {
        return;
    }
    
    if (oParams.refresh_widgets.indexOf(sWidgetId) !== -1) {
        fnRefresh(oParams);
        return;
    }
  
    for (var i = 0; i < oParams.effects.length; i++) {
        oEffect = oParams.effects[i];
        // Ignore secondary effects (e.g. an effect on ORDER due to a action on ORDER_POSITION) - we only react to
        // original effect and only if it really hits our container.
        if (oEffect.relation_path_to_effected_object) {
            continue;
        }
        // Register a direct hit if the main object of the container is effected directly. This should force a
        // refresh because changes on this object are handled directly.
        if (oEffect.effected_object === sMainObjectAlias) {
            oHit = {
                effect: oEffect,
                direct: true,
                handles_changes: oEffect.handles_changes
            };
            break;
        }
        // Register an indirect hit on the container if one of the objects required for its inner widgets is effected 
        // directly. This should only trigger a refresh if there are no pending changes in order to prevent loss
        // of these changes
        if (aRelatedObjectAliases.indexOf(oEffect.effected_object) !== -1) {
            oHit = {
                effect: oEffect,
                direct: false,
                handles_changes: oEffect.handles_changes
            };
            break;
        }
    }
    
    if (oHit) {
        // DO NOT refresh if this widget has changes and the action does not handle changes of this object directly
        if (bCheckChanges && ! (oHit.direct === true && oHit.handles_changes === true)) {
            aChanges = {$this->buildJsChangesGetter(true)};
            // Ignore changes, that survive a refresh - e.g. a spreadsheet sending its unsaved rows as `prefill`
            // to a read action, that merges them into the refreshed data
            aChanges = aChanges.filter(function(oChange) { return oChange.{$keptOnRefreshProp} !== true; });
            if (aChanges.length > 0) {
                // Let the user know, why the data is outdated - but only if the container is actually on screen.
                // Not if the action handles changes itself (e.g. SaveData): the pending changes are stored now,
                // so the message would give a wrong reason. The effect hitting this container is a derived one
                // and does not carry `handles_changes` - so look at all effects of the action.
                if (! oParams.effects.some(function(oEff) { return oEff.handles_changes === true; }) && $('#{$this->getId()}').is(':visible')) {
                    {$this->buildJsShowMessageSuccess($this->escapeString($this->getWorkbench()->getCoreApp()->getTranslator()->translate('WIDGET.DIALOG.REFRESH_SKIPPED_UNSAVED_CHANGES')))}
                }
                return;
            }
        }

        fnRefresh(oParams, oHit);
    }
});

JS;
    }
    
    /**
     * Returns an inline JS condition, that makes the container ignore `actionperformed` events if `true`.
     * 
     * Override this method in facade elements, that can be in a state, where they must neither be
     * refreshed nor show any messages - e.g. a dialog, that is being closed. By default, no event is
     * ignored.
     * 
     * @return string
     */
    protected function buildJsCheckIgnoreActionPerformed() : string
    {
        return 'false';
    }
    
    /**
     * 
     * @param string $functionName
     * @param array $parameters
     * @return string
     */
    public function buildJsCallFunction(string $functionName = null, array $parameters = [], ?string $jsRequestData = null) : string
    {
        $widget = $this->getWidget();
        if ($widget instanceof Container && $widget->hasFunction($functionName, false)) {
            return parent::buildJsCallFunction($functionName, $parameters, $jsRequestData);
        }
        
        $js = '';
        foreach ($this->getWidget()->getWidgets() as $child) {
            if ($child->hasFunction($functionName)) {
                $js .= $this->getFacade()->getElement($child)->buildJsCallFunction($functionName, $parameters, $jsRequestData);
            }
        }
        
        return $js;
    }
    
    /**
     * 
     * @see AbstractJqueryElement::buildJsSetDisabled()
     */
    public function buildJsSetDisabled(bool $trueOrFalse) : string
    {
        $js = '';
        foreach ($this->getWidget()->getWidgets() as $w) {
            $el = $this->getFacade()->getElement($w);
            $js .= "\n" . $el->buildJsSetDisabled($trueOrFalse) . ';';
        }
        return $js;
    }
}