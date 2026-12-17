<?php
namespace exface\Core\Tests\PHPUnit\Unit\Templates;

use exface\Core\CommonLogic\Tasks\CliTask;
use exface\Core\CommonLogic\Tasks\GenericTask;
use exface\Core\CommonLogic\Workbench;
use exface\Core\Templates\Placeholders\TaskParamsPlaceholders;
use PHPUnit\Framework\TestCase;

/**
 * Tests resolving of `~task:` placeholders for different task types
 */
class TaskParamsPlaceholdersTest extends TestCase
{
    /**
     * Unknown parameters of CLI tasks resolve to null instead of triggering PHP warnings.
     */
    public function testUnknownCliParameterResolvesToNull() : void
    {
        $workbench = new Workbench(['SERVER.INSTALLATION_NAME' => 'task-params-placeholders-test']);
        $task = new CliTask($workbench, 'test', [], ['known' => 'yes']);
        $resolver = new TaskParamsPlaceholders($task);

        $vals = $resolver->resolve(['~task:known', '~task:unknown']);

        $this->assertSame('yes', $vals['~task:known']);
        $this->assertNull($vals['~task:unknown']);
    }

    /**
     * Array parameters are converted to JSON strings only when sanitizing as UXON.
     */
    public function testArrayParameterIsEncodedWhenSanitizingAsUxon() : void
    {
        $workbench = new Workbench(['SERVER.INSTALLATION_NAME' => 'task-params-placeholders-test']);
        $task = new GenericTask($workbench);
        $task->setParameter('list', ['a' => 1]);
        $resolver = (new TaskParamsPlaceholders($task))->setSanitizeAsUxon(true);

        $vals = $resolver->resolve(['~task:list']);

        $this->assertSame('{"a":1}', $vals['~task:list']);
    }
}
