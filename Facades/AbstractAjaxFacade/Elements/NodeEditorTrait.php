<?php
namespace exface\Core\Facades\AbstractAjaxFacade\Elements;

use exface\Core\Facades\AbstractAjaxFacade\AbstractAjaxFacade;
use exface\Core\Interfaces\Actions\ActionInterface;
use exface\Core\Widgets\Button;
use exface\Core\Widgets\NodeEditor;

/**
 * Common logic for facade elements rendering a NodeEditor widget via the JS library `exfNodeEditor`.
 * 
 * The JS library does all the drawing and editing. This trait connects it with the facade:
 * 
 * - API calls are sent to the `NodeEditorApi` middleware of the facade via jQuery AJAX
 * - the edit buttons of the widget (from the graph prototype) are rendered as regular facade buttons and
 * triggered by the editor when a node, edge or the graph itself is to be edited. Their dialogs send data
 * back via `SendToWidget` action, which calls the data setter of this element.
 * - the data getter provides the input data for these buttons: the `attributes` of the element being edited.
 * 
 * Facades must require the following config options: `LIBS.NODEEDITOR.X6.JS`, `LIBS.NODEEDITOR.DAGRE.JS`,
 * `LIBS.NODEEDITOR.JS` and `LIBS.NODEEDITOR.CSS`.
 * 
 * Facade elements using this trait must call `buildJsNodeEditorInit()` in their `buildJs()` and include
 * `buildHtmlHeadTagsForNodeEditor()` in their head tags. The host `<div>` must have the id of the element.
 * 
 * @method NodeEditor getWidget()
 * 
 * @author Andrej Kabachnik
 *
 */
trait NodeEditorTrait
{
    /**
     * Returns the head tags required for the editor: X6, Dagre and the exfNodeEditor library
     * 
     * @return string[]
     */
    protected function buildHtmlHeadTagsForNodeEditor() : array
    {
        $facade = $this->getFacade();
        return [
            '<link rel="stylesheet" href="' . $facade->buildUrlToSource('LIBS.NODEEDITOR.CSS') . '" />',
            '<script src="' . $facade->buildUrlToSource('LIBS.NODEEDITOR.X6.JS') . '"></script>',
            '<script src="' . $facade->buildUrlToSource('LIBS.NODEEDITOR.DAGRE.JS') . '"></script>',
            '<script src="' . $facade->buildUrlToSource('LIBS.NODEEDITOR.JS') . '"></script>'
        ];
    }
    
    /**
     * Returns an inline JS expression returning the JS editor instance or `undefined` if not initialized yet
     * 
     * @return string
     */
    protected function buildJsNodeEditorVar() : string
    {
        return "$('#{$this->getId()}').data('exfNodeEditor')";
    }
    
    /**
     * Returns the JS code to create the editor and to load the graph from the server.
     * 
     * Includes the JS of the hidden edit buttons.
     * 
     * @return string
     */
    protected function buildJsNodeEditorInit() : string
    {
        $widget = $this->getWidget();
        $idJs = json_encode($this->getId());
        $apiUrlJs = json_encode(rtrim($this->getFacade()->buildUrlToFacade(), '/') . '/nodegraph/');
        $pageJs = json_encode($widget->getPage()->getAliasWithNamespace() ?? $widget->getPage()->getUid());
        $widgetIdJs = json_encode($widget->getId());
        $actionPerformedJs = json_encode(AbstractJqueryElement::EVENT_NAME_ACTIONPERFORMED);
        $readOnlyJs = $widget->isReadOnly() ? 'true' : 'false';
        $translationsJs = json_encode($this->getNodeEditorTranslations(), JSON_UNESCAPED_UNICODE | JSON_FORCE_OBJECT);
        
        // Hidden edit buttons: their JS is rendered here and their click functions are called from onEdit
        $buttonsJs = '';
        $onEditCasesJs = '';
        $canEdit = [];
        foreach ([NodeEditor::EDIT_NODE, NodeEditor::EDIT_EDGE, NodeEditor::EDIT_GRAPH] as $kind) {
            $btn = $widget->isReadOnly() ? null : $widget->getEditButton($kind);
            $canEdit[$kind] = $btn !== null;
            if ($btn === null) {
                continue;
            }
            $btnEl = $this->getFacade()->getElement($btn);
            $buttonsJs .= $btnEl->buildJs();
            $kindJs = json_encode($kind);
            $onEditCasesJs .= "case {$kindJs}: {$btnEl->buildJsClickFunctionName()}(); return true;\n";
        }
        $canEditJs = json_encode($canEdit);
        $initialValueJs = json_encode($this->getNodeEditorInitialSelector());
        $facade = $this->getFacade();
        $semanticColorsJs = json_encode(($facade instanceof AbstractAjaxFacade) ? $facade->getSemanticColors() : [], JSON_FORCE_OBJECT);
        
        return <<<JS

{$buttonsJs}

(function(){
    var domHost = document.getElementById({$idJs});
    var oOld = $(domHost).data('exfNodeEditor');
    if (! domHost) {
        return;
    }
    if (typeof exfNodeEditor === 'undefined') {
        console.error('NodeEditor library not loaded!');
        return;
    }
    if (oOld) {
        oOld.destroy();
    }
    var oEditor = exfNodeEditor.create(domHost, {
        readOnly: {$readOnlyJs},
        translations: {$translationsJs},
        canEdit: {$canEditJs},
        semanticColors: {$semanticColorsJs},
        api: function(sRoute, oPayload) {
            return new Promise(function(fnResolve, fnReject) {
                $.ajax({
                    url: {$apiUrlJs} + sRoute,
                    method: 'POST',
                    contentType: 'application/json',
                    dataType: 'json',
                    data: JSON.stringify(Object.assign({page: {$pageJs}, widget: {$widgetIdJs}}, oPayload || {})),
                    success: function(oResponse) { fnResolve(oResponse); },
                    error: function(jqXHR) { fnReject(jqXHR); }
                });
            });
        },
        onEdit: function(sKind, oItem, oEditor) {
            switch (sKind) {
                {$onEditCasesJs}
            }
            return false;
        },
        onError: function(oErr) {
            if (oErr && oErr.status !== undefined && oErr.responseText !== undefined) {
                {$this->buildJsShowErrorAjax('oErr')}
            } else {
                {$this->buildJsShowMessageError('(oErr && oErr.message ? oErr.message : String(oErr))')}
            }
        },
        onBusy: function(bBusy) {
            if (bBusy) {
                {$this->buildJsBusyIconShow()}
            } else {
                {$this->buildJsBusyIconHide()}
            }
        },
        onChange: function(oEditor) {
            {$this->buildJsNodeEditorOnChange()}
        },
        onEffects: function(aEffects) {
            $(document).trigger({$actionPerformedJs}, [{
                trigger_widget_id: {$widgetIdJs},
                page_alias: {$pageJs},
                effects: aEffects,
                refresh_widgets: [],
                refresh_not_widgets: [],
                reset_widgets: []
            }]);
        },
        confirm: {$this->buildJsNodeEditorConfirm()}
    });
    $(domHost).data('exfNodeEditor', oEditor);
    oEditor.load({$initialValueJs}).catch(function(e){ 
        console.warn('Failed to load node graph', e); 
    });
})();

JS;
    }
    
    /**
     * Shows a spinner overlay on the editor instead of the global busy icon of the facade.
     * 
     * The global busy icon of most facades is a single shared instance, which gets closed by whatever
     * else finishes loading at the same time (e.g. the dialog containing the editor). That is why the
     * editor has its own spinner, which is styled via the CSS classes `exf-ne-busy` and `exf-ne-busy-spinner`
     * in `exfNodeEditor.css`. Facades can restyle it or override this method.
     * 
     * Calls are counted: the spinner is removed when `buildJsBusyIconHide()` was called as often as 
     * `buildJsBusyIconShow()`.
     * 
     * {@inheritDoc}
     * @see \exface\Core\Facades\AbstractAjaxFacade\Elements\AbstractJqueryElement::buildJsBusyIconShow()
     */
    public function buildJsBusyIconShow()
    {
        return <<<JS

(function(domHost){
    if (! domHost) {
        return;
    }
    var iCount = (domHost.exfBusyCount || 0) + 1;
    domHost.exfBusyCount = iCount;
    if (iCount > 1) {
        return;
    }
    var domParent = domHost.querySelector('.exf-nodeeditor') || domHost;
    if (window.getComputedStyle(domParent).position === 'static') {
        domParent.style.position = 'relative';
    }
    var domBusy = document.createElement('div');
    domBusy.className = 'exf-ne-busy';
    domBusy.innerHTML = '<div class="exf-ne-busy-spinner"></div>';
    domParent.appendChild(domBusy);
    domHost.exfBusyEl = domBusy;
})(document.getElementById('{$this->getId()}'));

JS;
    }
    
    /**
     * Removes the spinner overlay created by `buildJsBusyIconShow()`
     * 
     * {@inheritDoc}
     * @see \exface\Core\Facades\AbstractAjaxFacade\Elements\AbstractJqueryElement::buildJsBusyIconHide()
     */
    public function buildJsBusyIconHide()
    {
        return <<<JS

(function(domHost){
    if (! domHost || ! domHost.exfBusyCount) {
        return;
    }
    domHost.exfBusyCount--;
    if (domHost.exfBusyCount > 0) {
        return;
    }
    if (domHost.exfBusyEl && domHost.exfBusyEl.parentNode) {
        domHost.exfBusyEl.parentNode.removeChild(domHost.exfBusyEl);
    }
    domHost.exfBusyEl = null;
})(document.getElementById('{$this->getId()}'));

JS;
    }
    
    /**
     * Returns the JS to run after every change in the editor. Empty by default.
     * 
     * @return string
     */
    protected function buildJsNodeEditorOnChange() : string
    {
        return '';
    }
    
    /**
     * Returns a JS function `function(sText) : boolean|Promise<boolean>` to ask the user for confirmation
     * 
     * Returns `null` by default, which makes the editor use the browser's `confirm()`.
     * 
     * @return string
     */
    protected function buildJsNodeEditorConfirm() : string
    {
        return 'null';
    }
    
    /**
     * Returns the selector of the graph to load initially: the (prefilled) value of the widget or the fixed graph
     * 
     * @return string|NULL
     */
    protected function getNodeEditorInitialSelector() : ?string
    {
        $widget = $this->getWidget();
        $value = null;
        if ($widget->hasValue()) {
            $expr = $widget->getValueExpression();
            if ($expr !== null && ! $expr->isReference()) {
                $value = $widget->getValueWithDefaults();
            }
        }
        if ($value === null || $value === '') {
            $value = $widget->getGraph();
        }
        return ($value === '' ? null : $value);
    }
    
    /**
     * Returns all UI translations for the JS editor (keys without the `WIDGET.NODEEDITOR.` prefix)
     * 
     * @return string[]
     */
    protected function getNodeEditorTranslations() : array
    {
        $prefix = 'WIDGET.NODEEDITOR.';
        $result = [];
        $translator = $this->getWorkbench()->getCoreApp()->getTranslator();
        foreach ($translator->getDictionary() as $key => $text) {
            if (strpos($key, $prefix) === 0) {
                $result[substr($key, strlen($prefix))] = $text;
            }
        }
        return $result;
    }
    
    /**
     * Returns the edit kind (`node`, `edge`, `graph`) if the given action belongs to one of the edit buttons
     * 
     * @param ActionInterface|NULL $action
     * @return string|NULL
     */
    protected function getNodeEditorEditKind(?ActionInterface $action) : ?string
    {
        if ($action === null) {
            return null;
        }
        foreach ($this->getWidget()->getEditButtons() as $kind => $btn) {
            /* @var $btn Button */
            if ($btn->hasAction() && $btn->getAction() === $action) {
                return $kind;
            }
        }
        return null;
    }
    
    /**
     * The value of the editor is the selector of the graph (e.g. the UID of a workflow)
     * 
     * {@inheritDoc}
     * @see \exface\Core\Facades\AbstractAjaxFacade\Elements\AbstractJqueryElement::buildJsValueGetter()
     */
    public function buildJsValueGetter($coord = null) : string
    {
        return "(function(oEditor){ return oEditor ? oEditor.getSelector() : null; })({$this->buildJsNodeEditorVar()})";
    }
    
    /**
     * Loads another graph unless it is the same as the current one - to avoid losing unsaved changes
     * 
     * {@inheritDoc}
     * @see \exface\Core\Facades\AbstractAjaxFacade\Elements\AbstractJqueryElement::buildJsValueSetter()
     */
    public function buildJsValueSetter($value)
    {
        return "(function(oEditor, sVal){ if (oEditor && (sVal || null) !== oEditor.getSelector()) { oEditor.load(sVal || null); } })({$this->buildJsNodeEditorVar()}, {$value})";
    }
    
    /**
     * For the edit buttons: the `attributes` of the element being edited. Otherwise: the selector of the graph.
     * 
     * {@inheritDoc}
     * @see \exface\Core\Facades\AbstractAjaxFacade\Elements\AbstractJqueryElement::buildJsDataGetter()
     */
    public function buildJsDataGetter(ActionInterface $action = null)
    {
        $kind = $this->getNodeEditorEditKind($action);
        if ($kind === null) {
            return parent::buildJsDataGetter($action);
        }
        $objIdJs = json_encode($action->getMetaObject()->getId());
        $kindJs = json_encode($kind);
        return "(function(oEditor){ return {oId: {$objIdJs}, rows: oEditor ? oEditor.getEditorRows({$kindJs}) : []}; })({$this->buildJsNodeEditorVar()})";
    }
    
    /**
     * Passes data from an editor dialog (via `SendToWidget`) to the element being edited
     * 
     * {@inheritDoc}
     * @see \exface\Core\Facades\AbstractAjaxFacade\Elements\AbstractJqueryElement::buildJsDataSetter()
     */
    public function buildJsDataSetter(string $jsData) : string
    {
        return "(function(oEditor, oData){ if (oEditor) { oEditor.applyEditorData(oData).catch(function(){}); } })({$this->buildJsNodeEditorVar()}, {$jsData})";
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Facades\AbstractAjaxFacade\Elements\AbstractJqueryElement::buildJsDestroy()
     */
    public function buildJsDestroy() : string
    {
        return "(function(oEditor){ if (oEditor) { oEditor.destroy(); $('#{$this->getId()}').removeData('exfNodeEditor'); } })({$this->buildJsNodeEditorVar()})";
    }
}
