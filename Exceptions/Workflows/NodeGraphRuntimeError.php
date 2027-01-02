<?php
namespace exface\Core\Exceptions\Workflows;

use exface\Core\CommonLogic\UxonObject;
use exface\Core\Exceptions\RuntimeException;
use exface\Core\Factories\WidgetFactory;
use exface\Core\Interfaces\Workflows\NodeGraphInterface;
use exface\Core\Widgets\DebugMessage;

/**
 * Exception thrown if a node graph or workflow fails to load, render or save
 * 
 * The debug widget of this exception includes a tab with the UXON model of the graph.
 *
 * @author Andrej Kabachnik
 *        
 */
class NodeGraphRuntimeError extends RuntimeException
{
    private ?NodeGraphInterface $graph = null;
    
    private ?UxonObject $graphUxon = null;
    
    /**
     * 
     * @param NodeGraphInterface|NULL $graph
     * @param string $message
     * @param string|NULL $alias
     * @param \Throwable|NULL $previous
     */
    public function __construct(?NodeGraphInterface $graph, $message, $alias = null, $previous = null)
    {
        parent::__construct($message, $alias, $previous);
        $this->graph = $graph;
        // Export the graph right away as it might change after the exception was thrown
        if ($graph !== null) {
            try {
                $this->graphUxon = $graph->exportUxonObject();
            } catch (\Throwable $e) {
                $this->graphUxon = null;
            }
        }
    }
    
    /**
     * 
     * @return NodeGraphInterface|NULL
     */
    public function getNodeGraph() : ?NodeGraphInterface
    {
        return $this->graph;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\iCanGenerateDebugWidgets::createDebugWidget()
     */
    public function createDebugWidget(DebugMessage $debug_widget)
    {
        $debug_widget = parent::createDebugWidget($debug_widget);
        if ($this->graphUxon !== null && $debug_widget->findChildById('node_graph_tab') === false) {
            $tab = $debug_widget->createTab();
            $tab->setId('node_graph_tab');
            $tab->setCaption('Node graph');
            $tab->addWidget(WidgetFactory::createFromUxonInParent($tab, new UxonObject([
                'widget_type' => 'InputUxon',
                'disabled' => true,
                'width' => '100%',
                'height' => '100%',
                'value' => $this->graphUxon->toJson()
            ])));
            $debug_widget->addTab($tab);
        }
        return $debug_widget;
    }
}
