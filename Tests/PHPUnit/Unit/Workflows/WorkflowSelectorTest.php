<?php
namespace exface\Core\Tests\PHPUnit\Unit\Workflows;

use exface\Core\CommonLogic\Selectors\WorkflowSelector;
use exface\Core\CommonLogic\Workbench;
use PHPUnit\Framework\TestCase;

/**
 * Covers parsing of workflow selectors: aliases with namespace, versions and UIDs.
 */
class WorkflowSelectorTest extends TestCase
{
    /**
     * A namespaced alias with version is split into alias, app and version.
     * 
     * @return void
     */
    public function testAliasWithVersion() : void
    {
        $selector = new WorkflowSelector(new Workbench(), 'my.App.TicketFlow:1.2');
        $this->assertFalse($selector->isUid());
        $this->assertTrue($selector->isAlias());
        $this->assertSame('my.App.TicketFlow', $selector->getAliasWithNamespace());
        $this->assertSame('my.App', $selector->getAppAlias());
        $this->assertTrue($selector->hasNamespace());
        $this->assertTrue($selector->hasVersion());
        $this->assertSame('1.2', $selector->getVersion());
    }
    
    /**
     * Without a version, any version may be used (latest).
     * 
     * @return void
     */
    public function testAliasWithoutVersion() : void
    {
        $selector = new WorkflowSelector(new Workbench(), 'my.App.TicketFlow');
        $this->assertFalse($selector->hasVersion());
        $this->assertSame('*', $selector->getVersion());
        $this->assertSame('my.App.TicketFlow', $selector->getAliasWithNamespace());
    }
    
    /**
     * Dots in the version must not be mistaken for namespace delimiters.
     * 
     * @return void
     */
    public function testDottedVersionWithoutNamespace() : void
    {
        $selector = new WorkflowSelector(new Workbench(), 'TicketFlow:1.0.1');
        $this->assertFalse($selector->hasNamespace());
        $this->assertSame('TicketFlow', $selector->getAliasWithNamespace());
        $this->assertSame('1.0.1', $selector->getVersion());
    }
    
    /**
     * UIDs are no aliases and have no version.
     * 
     * @return void
     */
    public function testUid() : void
    {
        $selector = new WorkflowSelector(new Workbench(), '0x11f18b13a88ce7968b13025041000001');
        $this->assertTrue($selector->isUid());
        $this->assertFalse($selector->isAlias());
        $this->assertFalse($selector->hasVersion());
    }
}
