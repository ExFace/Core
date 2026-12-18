<?php
namespace exface\Core\Tests\PHPUnit\Unit\Facades;

use exface\Core\Facades\AbstractHttpFacade\Middleware\NodeEditorApi;
use PHPUnit\Framework\TestCase;

/**
 * Covers the route detection of the NodeEditor API middleware.
 */
class NodeEditorApiRouteTest extends TestCase
{
    /**
     * API routes directly follow the facade URL - also in installations in subfolders.
     * 
     * @return void
     */
    public function testRouteFollowsFacadeUrl() : void
    {
        $this->assertSame('workflow/load', NodeEditorApi::findRoute('/api/jeasyui/nodegraph/workflow/load', 'api/jeasyui'));
        $this->assertSame('node/render', NodeEditorApi::findRoute('/my/installation/api/jeasyui/nodegraph/Node/Render/', 'api/jeasyui'));
    }
    
    /**
     * Paths, that merely contain `nodegraph` somewhere else, are no API routes.
     * 
     * @return void
     */
    public function testOtherPathsAreIgnored() : void
    {
        $this->assertNull(NodeEditorApi::findRoute('/api/jeasyui/my.app.page/nodegraph/workflow/load', 'api/jeasyui'));
        $this->assertNull(NodeEditorApi::findRoute('/nodegraph/workflow/load', 'api/jeasyui'));
        $this->assertNull(NodeEditorApi::findRoute('/api/jeasyui/nodegraph/', 'api/jeasyui'));
        $this->assertNull(NodeEditorApi::findRoute('/api/ui5/nodegraph/workflow/load', 'api/jeasyui'));
    }
}
