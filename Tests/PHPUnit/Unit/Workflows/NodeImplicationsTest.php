<?php
namespace exface\Core\Tests\PHPUnit\Unit\Workflows;

use exface\Core\CommonLogic\Model\App;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\CommonLogic\Workbench;
use exface\Core\Exceptions\Workflows\NodeGraphValidationError;
use exface\Core\Workflows\Nodes\GroupNode;
use exface\Core\Workflows\Nodes\SketchNode;
use exface\Core\Workflows\SketchGraph;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Implications of nodes: configurable in sketch nodes, exported for the NodeEditor and positioned by alias.
 */
class NodeImplicationsTest extends TestCase
{
    /**
     * Implications without alias get a stable one from their name, so their position in the diagram can be 
     * stored by alias. The configuration survives a roundtrip through the editor model.
     * 
     * @return void
     */
    public function testSketchNodeGeneratesAliasesAndKeepsThem() : void
    {
        $graph = $this->createGraph();
        $node = new SketchNode($graph, new UxonObject([
            'alias' => 'close',
            'implications' => [
                ['name' => 'Notify customer', 'icon' => 'envelope', 'description' => 'Email to the reporter'],
                ['name' => 'Notify customer'],
                ['alias' => 'lock', 'icon' => 'lock']
            ]
        ]));
        
        $aliases = array_map(function($impl) { return $impl->getAlias(); }, $node->getImplications());
        $this->assertSame(['notify_customer', 'notify_customer_2', 'lock'], $aliases);
        $this->assertSame('lock', $node->getImplications()[2]->getName(), 'The name defaults to the alias');
        
        $exported = $node->exportUxonObject();
        $this->assertSame($exported->getProperty('implications')->toArray(), $node->exportUxonConfig()->getProperty('implications')->toArray());
        
        $copy = new SketchNode($graph, $exported);
        $this->assertEquals($node->exportUxonConfig()->toArray(), $copy->exportUxonConfig()->toArray());
        $this->assertSame('Email to the reporter', $copy->getImplications()[0]->getDescription());
    }
    
    /**
     * Two implications with the same alias would share their position in the diagram.
     * 
     * @return void
     */
    public function testDuplicateImplicationAliasIsRejected() : void
    {
        $node = new SketchNode($this->createGraph(), new UxonObject([
            'alias' => 'close',
            'implications' => [
                ['alias' => 'mail'],
                ['alias' => 'MAIL']
            ]
        ]));
        
        $this->expectException(NodeGraphValidationError::class);
        $node->getImplications();
    }
    
    /**
     * The editor sends implications of every node back to the server. Prototypes without configurable 
     * implications must ignore them instead of failing on an unknown UXON property.
     * 
     * @return void
     */
    public function testNodesWithoutConfigurableImplicationsIgnoreThem() : void
    {
        $node = new GroupNode($this->createGraph(), new UxonObject([
            'alias' => 'g',
            'implications' => [['alias' => 'mail']]
        ]));
        
        $this->assertSame([], $node->getImplications());
        $this->assertFalse($node->exportUxonObject()->hasProperty('implications'));
    }
    
    /**
     * Creates a graph without storage
     * 
     * @return SketchGraph
     */
    private function createGraph() : SketchGraph
    {
        $workbench = new Workbench([
            'SERVER.INSTALLATION_NAME' => 'NodeImplicationsTest',
            'DEBUG.LIVE_CLASS_AUTOLOADER' => false
        ]);
        // Validation errors are translated: use a fixed locale, that does not need a started workbench
        $app = $workbench->getCoreApp();
        (new ReflectionProperty(App::class, 'translator'))->setValue($app, $app->getTranslator('en_US'));
        return new SketchGraph($workbench);
    }
}
