<?php
namespace exface\Core\Tests\PHPUnit\Unit\Workflows;

use exface\Core\CommonLogic\Workbench;
use exface\Core\Workflows\GenericWorkflow;
use PHPUnit\Framework\TestCase;

/**
 * Covers the order and content of the built-in node library of generic workflows.
 * 
 * Needs no database: the workflow is created without storage.
 */
class GenericWorkflowLibraryTest extends TestCase
{
    /**
     * The library has a workflow group (start, step, group, decision, end) followed by a generic group
     * with the generic node and the generic group - both gray.
     * 
     * @return void
     */
    public function testBuiltInLibraryOrder() : void
    {
        $workbench = new Workbench([
            'SERVER.INSTALLATION_NAME' => 'GenericWorkflowLibraryTest',
            'DEBUG.LIVE_CLASS_AUTOLOADER' => false
        ]);
        $workflow = new class($workbench) extends GenericWorkflow {
            public function getBuiltIn() : array { return $this->getNodeTemplateGroupsBuiltIn(); }
            protected function translate(string $key, array $placeholders = []) : string { return $key; }
        };
        $groups = $workflow->getBuiltIn();
        $this->assertCount(2, $groups);
        
        $classes = function ($group) {
            return array_map(function ($node) { return ltrim($node['class'], '\\'); }, $group->exportUxonObject()->getProperty('nodes')->toArray());
        };
        $ns = 'exface\\Core\\Workflows\\Nodes\\';
        $this->assertSame(
            [$ns . 'GenericNode', $ns . 'GenericNode', $ns . 'GroupNode', $ns . 'GenericNode', $ns . 'GenericNode'], 
            $classes($groups[0])
        );
        $this->assertSame([$ns . 'GenericNode', $ns . 'GenericGroupNode'], $classes($groups[1]));
    }
}
