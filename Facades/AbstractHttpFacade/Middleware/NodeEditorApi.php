<?php
namespace exface\Core\Facades\AbstractHttpFacade\Middleware;

use exface\Core\CommonLogic\DataSheets\CrudCounter;
use exface\Core\CommonLogic\Security\Authorization\UiPageAuthorizationPoint;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\DataTypes\StringDataType;
use exface\Core\Exceptions\Facades\FacadeRequestParsingError;
use exface\Core\Exceptions\Security\AccessDeniedError;
use exface\Core\Exceptions\Workflows\NodeGraphRuntimeError;
use exface\Core\Facades\AbstractAjaxFacade\AbstractAjaxFacade;
use exface\Core\Factories\MetaObjectEffectFactory;
use exface\Core\Factories\UiPageFactory;
use exface\Core\Interfaces\Workflows\NodeGraphInterface;
use exface\Core\Widgets\NodeEditor;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Server-side API for the NodeEditor widget - shared by all facades based on the AbstractAjaxFacade.
 * 
 * Handles the in-facade routes `<facade_url>/nodegraph/<route>`. All requests are JSON objects with 
 * the following properties:
 * 
 * - `page` - selector of the page containing the editor widget (required)
 * - `widget` - id of the NodeEditor widget (required)
 * - `data` - the UXON model of the graph as used by the editor (required for most routes)
 * - `import` - UXON model of another graph to import (only for `workflow/import`)
 * - `selector` - selector of the graph to load (only for `workflow/load`)
 * - `node`, `edge` - UXON model of a node or edge to render
 * - `group_name` - name of the template group (only for `library/save`)
 * 
 * Routes:
 * 
 * - `workflow/load` - loads the graph with the given `selector` (or the fixed graph of the widget).
 * Without a selector an empty graph of the widget's prototype is returned.
 * - `workflow/save` - saves the graph in `data` and returns the canonical graph with new UIDs and
 *  system attributes. The response also contains `effects` - all objects changed while saving (including
 * changes made by behaviors) in the same format as action effects, so the front-end can refresh affected widgets.
 * - `workflow/import` - replaces the contents of the graph in `data` by the exported graph in `import` (e.g.
 * copied from another workflow or installation) and returns the result without saving it. The identity of
 * the graph is kept, nodes and edges become new records on the next save.
 * - `workflow/render` - returns the canonical model of the graph in `data` without saving it. Used for graphs,
 * that need to be rendered as a whole after every change (editor option `render_graph_on_change`) - e.g. because
 * their edges are derived from the configuration of their nodes.
 * - `node/render` - applies the `attributes` of the `node` (e.g. from an editor dialog) to its properties
 * without saving anything. Generates a unique alias for new nodes.
 * - `edge/render` - same for `edge`
 * - `library/load` - returns the node template groups for the graph in `data`
 * - `library/save` - adds the `node` as template to the group `group_name` of the graph in `data` and
 * returns the graph (without saving it) with `effects` like `workflow/save`
 * 
 * ## Security
 * 
 * The API has no own authorization logic, but requires a non-anonymous user, who has access to the
 * page and the editor widget. Saving is only possible if the editor is not disabled and only via POST.
 * Editors with a fixed `graph` only work with that graph. Since no actions are performed here, the
 * regular action authorization does not apply.
 * 
 * @author Andrej Kabachnik
 *
 */
class NodeEditorApi implements MiddlewareInterface
{
    const ROUTE_PREFIX = '/nodegraph/';
    
    const ROUTE_WORKFLOW_LOAD = 'workflow/load';
    const ROUTE_WORKFLOW_SAVE = 'workflow/save';
    const ROUTE_WORKFLOW_IMPORT = 'workflow/import';
    const ROUTE_WORKFLOW_RENDER = 'workflow/render';
    const ROUTE_WORKFLOW_EXPAND = 'workflow/expand';
    const ROUTE_NODE_RENDER = 'node/render';
    const ROUTE_EDGE_RENDER = 'edge/render';
    const ROUTE_LIBRARY_LOAD = 'library/load';
    const ROUTE_LIBRARY_SAVE = 'library/save';
    
    private AbstractAjaxFacade $facade;
    
    private array $responseHeaders = [];
    
    /**
     * 
     * @param AbstractAjaxFacade $facade
     * @param array $responseHeaders
     */
    public function __construct(AbstractAjaxFacade $facade, array $responseHeaders = [])
    {
        $this->facade = $facade;
        $this->responseHeaders = $responseHeaders;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \Psr\Http\Server\MiddlewareInterface::process()
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $route = static::findRoute($request->getUri()->getPath(), $this->facade->buildUrlToFacade(true));
        if ($route === null) {
            return $handler->handle($request);
        }
        
        $workbench = $this->facade->getWorkbench();
        if ($workbench->getSecurity()->getAuthenticatedToken()->isAnonymous()) {
            throw new AccessDeniedError('The NodeEditor API requires an authenticated user!');
        }
        // Routes changing anything must not be callable via GET
        if (in_array($route, [self::ROUTE_WORKFLOW_SAVE, self::ROUTE_LIBRARY_SAVE], true) && strcasecmp($request->getMethod(), 'POST') !== 0) {
            throw (new FacadeRequestParsingError('NodeEditor API route "' . $route . '" requires a POST request!'))->setStatusCode(405);
        }
        
        $params = $this->parseParams($request);
        $widget = $this->getWidget($params);
        
        switch ($route) {
            case self::ROUTE_WORKFLOW_LOAD:
                $selector = $this->getStringParam($params, 'selector');
                $result = $widget->loadNodeGraph($selector)->exportUxonObject();
                break;
            case self::ROUTE_WORKFLOW_SAVE:
                $this->checkWritable($widget);
                $graph = $this->getGraphFromParams($widget, $params, true);
                $result = $this->trackEffects(function() use ($graph) {
                    return $graph->save()->exportUxonObject();
                });
                break;
            case self::ROUTE_WORKFLOW_IMPORT:
                $this->checkWritable($widget);
                $graph = $this->getGraphFromParams($widget, $params);
                $result = $graph->replaceContents($this->getUxonParam($params, 'import'))->exportUxonObject();
                break;
            case self::ROUTE_WORKFLOW_RENDER:
                $result = $this->getGraphFromParams($widget, $params, true)->exportUxonObject();
                break;
            case self::ROUTE_NODE_RENDER:
                $graph = $this->getGraphFromParams($widget, $params);
                $result = $graph->renderNode($this->getUxonParam($params, 'node'))->exportUxonObject();
                break;
            case self::ROUTE_EDGE_RENDER:
                $graph = $this->getGraphFromParams($widget, $params);
                $result = $graph->renderEdge($this->getUxonParam($params, 'edge'))->exportUxonObject();
                break;
            case self::ROUTE_LIBRARY_LOAD:
                $graph = $this->getGraphFromParams($widget, $params);
                $groups = [];
                foreach ($graph->getNodeTemplateGroups() as $group) {
                    $groupUxon = $group->exportUxonObject();
                    $groupUxon->setProperty('user_defined', $group->isUserDefined());
                    $groups[] = $groupUxon->toArray();
                }
                $result = new UxonObject(['groups' => $groups]);
                break;
            case self::ROUTE_LIBRARY_SAVE:
                $this->checkWritable($widget);
                $graph = $this->getGraphFromParams($widget, $params, true);
                $node = $graph->renderNode($this->getUxonParam($params, 'node'));
                $groupName = $this->getStringParam($params, 'group_name');
                if ($groupName === null) {
                    $groupName = $workbench->getCoreApp()->getTranslator()->translate('WORKFLOWS.LIBRARY.GROUP_USER_DEFAULT');
                }
                $result = $this->trackEffects(function() use ($graph, $node, $groupName) {
                    return $graph->addNodeTemplate($node, $groupName)->exportUxonObject();
                });
                break;
            case self::ROUTE_WORKFLOW_EXPAND:
                throw new NodeGraphRuntimeError(null, 'Expanding nested graphs is not supported yet!');
            default:
                throw new FacadeRequestParsingError('Unknown NodeEditor API route "' . $route . '"!');
        }
        
        $headers = $this->responseHeaders;
        $headers['Content-Type'] = 'application/json';
        return new Response(200, $headers, $this->facade->encodeData($result->toArray()));
    }
    
    /**
     * Runs the callback remembering all objects changed in the meantime and adds them as `effects` to the result
     * 
     * Effects use the same format as those of actions (`effected_object`, `handles_changes`), so the front-end
     * can refresh affected widgets just like after an action. This includes objects changed indirectly - e.g.
     * by behaviors triggered when saving the graph. The editor handles changes of the graph itself, so effects are
     * not marked as `handles_changes` to let other widgets decide for themselves.
     * 
     * If the callback fails, the exception is thrown as is and no effects are returned.
     * 
     * @param callable $saveCallback
     * @return UxonObject
     */
    protected function trackEffects(callable $saveCallback) : UxonObject
    {
        $counter = new CrudCounter($this->facade->getWorkbench());
        $counter->start([], true, [CrudCounter::COUNT_READS], true);
        try {
            $result = $saveCallback();
        } finally {
            $counter->stop();
        }
        
        $effects = [];
        foreach ($counter->getChangedObjects() as $object) {
            $effects[] = MetaObjectEffectFactory::createForEffectedObject($object, null, false)->exportUxonObject()->toArray();
        }
        $result->setProperty('effects', new UxonObject($effects));
        return $result;
    }
    
    /**
     * Returns the NodeEditor API route from a URL path or NULL if the path is not an API route
     * 
     * The route must directly follow the URL of the facade: e.g. `workflow/load` for 
     * `/api/jeasyui/nodegraph/workflow/load` if the facade URL is `api/jeasyui`.
     * 
     * @param string $path
     * @param string $facadeUrl
     * @return string|NULL
     */
    public static function findRoute(string $path, string $facadeUrl) : ?string
    {
        $prefix = '/' . trim($facadeUrl, '/') . self::ROUTE_PREFIX;
        $pos = mb_stripos($path, $prefix);
        if ($pos === false) {
            return null;
        }
        $route = trim(mb_substr($path, $pos + mb_strlen($prefix)), '/');
        return $route === '' ? null : mb_strtolower($route);
    }
    
    /**
     * Makes sure, the editor is allowed to change things
     * 
     * @param NodeEditor $widget
     * @throws AccessDeniedError
     * @return void
     */
    protected function checkWritable(NodeEditor $widget) : void
    {
        if ($widget->isReadOnly()) {
            throw new AccessDeniedError($this->facade->getWorkbench()->getCoreApp()->getTranslator()->translate('WORKFLOWS.ERROR.READ_ONLY'));
        }
        return;
    }
    
    /**
     * Returns the request parameters from a JSON body, a form body or the URL
     * 
     * @param ServerRequestInterface $request
     * @return array
     */
    protected function parseParams(ServerRequestInterface $request) : array
    {
        $params = $request->getQueryParams();
        $parsed = $request->getParsedBody();
        if (is_array($parsed) && ! empty($parsed)) {
            $params = array_merge($params, $parsed);
        } else {
            $body = $request->getBody()->__toString();
            if ($body !== '') {
                $json = json_decode($body, true);
                if (! is_array($json)) {
                    throw new FacadeRequestParsingError('Cannot parse NodeEditor API request: invalid JSON body!');
                }
                $params = array_merge($params, $json);
            }
        }
        return $params;
    }
    
    /**
     * Finds the NodeEditor widget for the request and makes sure, the current user has access to it
     * 
     * @param array $params
     * @throws FacadeRequestParsingError
     * @return NodeEditor
     */
    protected function getWidget(array $params) : NodeEditor
    {
        $pageSelector = $this->getStringParam($params, 'page');
        $widgetId = $this->getStringParam($params, 'widget');
        if ($pageSelector === null || $widgetId === null) {
            throw new FacadeRequestParsingError('Cannot handle NodeEditor API request: missing page or widget!');
        }
        $workbench = $this->facade->getWorkbench();
        $page = UiPageFactory::createFromModel($workbench, $pageSelector);
        $widget = $page->getWidget($widgetId);
        // Make sure the current user is allowed to interact with the editor widget. Since we are not performing
        // actions here, we cannot rely on the regular action authorization.
        $workbench->getSecurity()->getAuthorizationPoint(UiPageAuthorizationPoint::class)->authorizeWidget($widget);
        if (! $widget instanceof NodeEditor) {
            throw new FacadeRequestParsingError('Cannot handle NodeEditor API request: widget "' . $widgetId . '" is not a NodeEditor!');
        }
        return $widget;
    }
    
    /**
     * Instantiates the graph from the `data` parameter or an empty graph if no data was sent
     * 
     * @param NodeEditor $widget
     * @param array $params
     * @param bool $required
     * @throws FacadeRequestParsingError
     * @return NodeGraphInterface
     */
    protected function getGraphFromParams(NodeEditor $widget, array $params, bool $required = false) : NodeGraphInterface
    {
        $data = $params['data'] ?? null;
        if ($data === null || $data === '' || $data === []) {
            if ($required) {
                throw new FacadeRequestParsingError('Cannot handle NodeEditor API request: missing graph data!');
            }
            return $widget->createNodeGraphEmpty();
        }
        return $widget->createNodeGraphFromUxon($this->getUxonParam($params, 'data'));
    }
    
    /**
     * Returns a scalar request parameter as string or NULL if it is empty
     * 
     * @param array $params
     * @param string $name
     * @throws FacadeRequestParsingError
     * @return string|NULL
     */
    protected function getStringParam(array $params, string $name) : ?string
    {
        $value = $params[$name] ?? null;
        if ($value === null || $value === '') {
            return null;
        }
        if (! is_scalar($value)) {
            throw new FacadeRequestParsingError('Cannot handle NodeEditor API request: invalid value for "' . $name . '"!');
        }
        return (string) $value;
    }
    
    /**
     * 
     * @param array $params
     * @param string $name
     * @throws FacadeRequestParsingError
     * @return UxonObject
     */
    protected function getUxonParam(array $params, string $name) : UxonObject
    {
        $value = $params[$name] ?? null;
        if (is_string($value) && StringDataType::startsWith(ltrim($value), '{')) {
            $value = json_decode($value, true);
        }
        if (! is_array($value)) {
            throw new FacadeRequestParsingError('Cannot handle NodeEditor API request: missing or invalid "' . $name . '"!');
        }
        return new UxonObject($value);
    }
}
