<?php
namespace exface\Core\Tests\PHPUnit\Unit\CommonLogic\Queue;

use exface\Core\CommonLogic\Queue\CliTaskQueue;
use exface\Core\CommonLogic\Tasks\GenericTask;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\CommonLogic\Workbench;
use exface\Core\Exceptions\CliRuntimeException;
use exface\Core\Exceptions\Queues\QueueRuntimeError;
use exface\Core\Exceptions\Security\CommandAllowListConfigError;
use exface\Core\Facades\ConsoleFacade\CliCommandRunner;
use exface\Core\Interfaces\DataSheets\DataSheetInterface;
use exface\Core\Tests\PHPUnit\Support\RecordingCliCommandRunner;
use exface\Core\Widgets\Console;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * Checks the real queue execution loop against a recording subprocess boundary.
 */
class CliTaskQueueCommandAllowListTest extends TestCase
{
    /**
     * Replaces only the subprocess boundary in an isolated PHP process, never Workbench.
     */
    private function installRecordingRunner() : void
    {
        $this->assertFalse(class_exists(CliCommandRunner::class, false));
        $this->assertTrue(class_alias(RecordingCliCommandRunner::class, CliCommandRunner::class));
        RecordingCliCommandRunner::$commands = [];
    }

    /**
     * Proves the queue and widget agree and that the queue executes rebuilt, quoted options.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testQueueUsesSharedCheckAndExecutesRebuiltCommand() : void
    {
        $this->installRecordingRunner();
        $workbench = new Workbench(['SERVER.INSTALLATION_NAME' => 'command-allow-list-unit', 'DEBUG.LIVE_CLASS_AUTOLOADER' => false]);
        $queue = new CliTaskQueue($workbench, 'unit', 'AllowList', 'exface.Core');
        $rules = new UxonObject([[
            'command' => 'vendor/bin/action axenox.BDT:RunTest',
            'options' => ['suite' => 'text', 'tags' => 'text', 'feature' => 'path', 'profile' => 'token']
        ], 'git status']);
        $queue->setAllowedCommands($rules);
        $console = (new \ReflectionClass(Console::class))->newInstanceWithoutConstructor();
        $console->setAllowedCommands($rules);
        $commands = [
            ' vendor/bin/action axenox.BDT:RunTest --suite="" --tags="dataImporter" --feature="" ',
            'vendor/bin/action axenox.BDT:RunTest --feature="" --tags="@A&&@B" --suite="" --profile=default',
            ' git status '
        ];
        $expected = [];
        foreach ($commands as $command) {
            $this->assertTrue($console->isCommandAllowed($command));
            $expected[] = $console->normalizeCommand($command);
        }
        $task = new GenericTask($workbench);
        $task->setParameter('cmd', $commands);
        $method = new \ReflectionMethod(CliTaskQueue::class, 'performTask');
        $result = $method->invoke($queue, $task, $this->createStub(DataSheetInterface::class));

        $this->assertSame([
            'vendor/bin/action axenox.BDT:RunTest --suite="" --tags="dataImporter" --feature=""',
            'vendor/bin/action axenox.BDT:RunTest --feature="" --tags="@A&&@B" --suite="" --profile="default"',
            'git status'
        ], RecordingCliCommandRunner::$commands);
        $this->assertSame($expected, RecordingCliCommandRunner::$commands);
        $this->assertSame("recorded output" . PHP_EOL . "recorded output" . PHP_EOL . "recorded output", $result->getMessage());
        $result->getMessage();
        $this->assertCount(3, RecordingCliCommandRunner::$commands);
    }

    /**
     * Proves injection never reaches the subprocess even when its individual commands are allowed.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testQueueBlocksInjectionAndEmptyAllowList() : void
    {
        $this->installRecordingRunner();
        $workbench = new Workbench(['SERVER.INSTALLATION_NAME' => 'command-allow-list-unit', 'DEBUG.LIVE_CLASS_AUTOLOADER' => false]);
        $queue = new CliTaskQueue($workbench, 'unit', 'AllowList', 'exface.Core');
        $queue->setAllowedCommands(new UxonObject(['git status', 'whoami', [
            'command' => 'action axenox.BDT:RunTest',
            'options' => ['tags' => 'text', 'feature' => 'path']
        ]]));
        $method = new \ReflectionMethod(CliTaskQueue::class, 'performTask');
        foreach (['git status & whoami', 'git status; whoami', 'git status | whoami',
            'git status && whoami', 'whoami & git status', 'action axenox.BDT:RunTest --tags="$(whoami)"',
            'action axenox.BDT:RunTest --tags="`whoami`"', 'action axenox.BDT:RunTest --unknown=""',
            'action axenox.BDT:RunTest --tags="A" --tags="B"',
            'action axenox.BDT:RunTest --feature="..\\..\\"',
            'action axenox.BDT:RunTest --feature="folder\\"'] as $command) {
            $task = new GenericTask($workbench);
            $task->setParameter('cmd', $command);
            try {
                $method->invoke($queue, $task, $this->createStub(DataSheetInterface::class));
                $this->fail('Queue accepted denied command: ' . $command);
            } catch (CliRuntimeException $error) {
                $this->assertInstanceOf(QueueRuntimeError::class, $error->getPrevious());
            }
            $this->assertSame([], RecordingCliCommandRunner::$commands);
        }
        $queue->setAllowedCommands(new UxonObject([]));
        $task = new GenericTask($workbench);
        $task->setParameter('cmd', 'git status');
        $this->expectException(CliRuntimeException::class);
        $method->invoke($queue, $task, $this->createStub(DataSheetInterface::class));
    }

    /**
     * Ensures an invalid allow-list breaks only its own queue.
     *
     * Why: the queue broker instantiates all queues for unrelated actions such as CleanUp, so
     * configuration must not throw. Instead the queue denies every command and the task reports the
     * real configuration cause; nothing reaches the subprocess. A corrected list clears the error.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testQueueWithInvalidConfigurationFailsClosedAtExecution() : void
    {
        $this->installRecordingRunner();
        $workbench = new Workbench(['SERVER.INSTALLATION_NAME' => 'command-allow-list-unit', 'DEBUG.LIVE_CLASS_AUTOLOADER' => false]);
        $queue = new CliTaskQueue($workbench, 'unit', 'AllowList', 'exface.Core');
        $method = new \ReflectionMethod(CliTaskQueue::class, 'performTask');

        // Must not throw, even though one entry is not a valid regular expression.
        $queue->setAllowedCommands(new UxonObject(['git status', '/(unclosed/']));
        // The configured entries and the error stay visible before any task fails.
        $this->assertSame(['git status', '/(unclosed/'], $queue->getAllowedCommands());
        $this->assertInstanceOf(QueueRuntimeError::class, $queue->getAllowedCommandsError());

        $task = new GenericTask($workbench);
        $task->setParameter('cmd', 'git status');
        try {
            $method->invoke($queue, $task, $this->createStub(DataSheetInterface::class));
            $this->fail('Queue with an invalid allow-list executed a command.');
        } catch (CliRuntimeException $error) {
            $configError = $error->getPrevious();
            $this->assertInstanceOf(QueueRuntimeError::class, $configError);
            $this->assertSame($queue, $configError->getQueue());
            $this->assertInstanceOf(CommandAllowListConfigError::class, $configError->getPrevious());
            $this->assertStringContainsString('not a valid regular expression', $configError->getMessage());
        }
        $this->assertSame([], RecordingCliCommandRunner::$commands);

        // A corrected configuration clears the stored error again.
        $queue->setAllowedCommands(new UxonObject(['git status']));
        $this->assertNull($queue->getAllowedCommandsError());
        $task = new GenericTask($workbench);
        $task->setParameter('cmd', 'git status');
        $method->invoke($queue, $task, $this->createStub(DataSheetInterface::class))->getMessage();
        $this->assertSame(['git status'], RecordingCliCommandRunner::$commands);
    }

    /**
     * Ensures positional and wildcard input reaches execution only in its rebuilt form, with flags preserved.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testQueueExecutesRebuiltArgumentsAndWildcardOptions() : void
    {
        $this->installRecordingRunner();
        $workbench = new Workbench(['SERVER.INSTALLATION_NAME' => 'command-allow-list-unit', 'DEBUG.LIVE_CLASS_AUTOLOADER' => false]);
        $queue = new CliTaskQueue($workbench, 'unit', 'AllowList', 'exface.Core');
        $queue->setAllowedCommands(new UxonObject([[
            'command' => 'action',
            'arguments' => 'token',
            'options' => ['*' => 'text']
        ]]));
        $task = new GenericTask($workbench);
        $task->setParameter('cmd', 'action exface.Core:Foo --force --tags="@A&&@B"');
        $result = (new \ReflectionMethod(CliTaskQueue::class, 'performTask'))
            ->invoke($queue, $task, $this->createStub(DataSheetInterface::class));
        $result->getMessage();
        $this->assertSame(
            ['action "exface.Core:Foo" --force --tags="@A&&@B"'],
            RecordingCliCommandRunner::$commands
        );
    }

    /**
     * Keeps existing regex queue configurations (e.g. BDT's BEHAT_TASKS) working as full matches.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testQueueAcceptsLegacyRegexAsFullMatch() : void
    {
        $this->installRecordingRunner();
        $workbench = new Workbench(['SERVER.INSTALLATION_NAME' => 'command-allow-list-unit', 'DEBUG.LIVE_CLASS_AUTOLOADER' => false]);
        $queue = new CliTaskQueue($workbench, 'unit', 'AllowList', 'exface.Core');
        $queue->setAllowedCommands(new UxonObject(['#^vendor[/\\\\]bin[/\\\\]action axenox\\.BDT:Behat init$#iD']));
        $method = new \ReflectionMethod(CliTaskQueue::class, 'performTask');

        $task = new GenericTask($workbench);
        $task->setParameter('cmd', 'vendor/bin/action axenox.BDT:Behat init');
        $method->invoke($queue, $task, $this->createStub(DataSheetInterface::class))->getMessage();
        $this->assertSame(['vendor/bin/action axenox.BDT:Behat init'], RecordingCliCommandRunner::$commands);

        $task = new GenericTask($workbench);
        $task->setParameter('cmd', 'vendor/bin/action axenox.BDT:Behat init & whoami');
        $this->expectException(CliRuntimeException::class);
        $method->invoke($queue, $task, $this->createStub(DataSheetInterface::class));
    }

    /**
     * Queues never use privileged permissions, so a catch-all entry is a configuration error.
     *
     * Why: queues often run without an interactive user (e.g. from the scheduler). A catch-all would either be
     * useless or - if it worked - give scheduled tasks arbitrary shell access. The queue therefore rejects all
     * its commands, including the explicitly allowed ones, until the entry is replaced. Nothing is executed.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testQueueRejectsCatchAllEntries() : void
    {
        $this->installRecordingRunner();
        $workbench = new Workbench(['SERVER.INSTALLATION_NAME' => 'command-allow-list-unit', 'DEBUG.LIVE_CLASS_AUTOLOADER' => false]);
        $queue = new CliTaskQueue($workbench, 'unit', 'AllowList', 'exface.Core');
        $queue->setAllowedCommands(new UxonObject(['git status', '/.*/']));
        $this->assertInstanceOf(QueueRuntimeError::class, $queue->getAllowedCommandsError());
        $this->assertStringContainsString('allows ANY command', $queue->getAllowedCommandsError()->getMessage());

        $task = new GenericTask($workbench);
        $task->setParameter('cmd', 'git status');
        try {
            (new \ReflectionMethod(CliTaskQueue::class, 'performTask'))->invoke($queue, $task, $this->createStub(DataSheetInterface::class));
            $this->fail('Queue with a catch-all entry executed a command.');
        } catch (CliRuntimeException $error) {
            $this->assertInstanceOf(QueueRuntimeError::class, $error->getPrevious());
        }
        $this->assertSame([], RecordingCliCommandRunner::$commands);
    }

    /**
     * Queues do not run command chains - not even of allowed commands - and have no allow_chaining option.
     *
     * Why: several commands are passed as a list in the task's cmd parameter instead. Chains would only add
     * shell syntax without a user who could be privileged to use it.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testQueueRejectsCommandChains() : void
    {
        $this->installRecordingRunner();
        $this->assertFalse(method_exists(CliTaskQueue::class, 'setAllowChaining'));
        $workbench = new Workbench(['SERVER.INSTALLATION_NAME' => 'command-allow-list-unit', 'DEBUG.LIVE_CLASS_AUTOLOADER' => false]);
        $queue = new CliTaskQueue($workbench, 'unit', 'AllowList', 'exface.Core');
        $queue->setAllowedCommands(new UxonObject(['git status', 'git pull']));
        $method = new \ReflectionMethod(CliTaskQueue::class, 'performTask');

        // A list of commands runs one after another.
        $task = new GenericTask($workbench);
        $task->setParameter('cmd', new UxonObject(['git status', 'git pull']));
        $method->invoke($queue, $task, $this->createStub(DataSheetInterface::class))->getMessage();
        $this->assertSame(['git status', 'git pull'], RecordingCliCommandRunner::$commands);

        // The same commands as a chain are rejected.
        RecordingCliCommandRunner::$commands = [];
        $task = new GenericTask($workbench);
        $task->setParameter('cmd', 'git status && git pull');
        try {
            $method->invoke($queue, $task, $this->createStub(DataSheetInterface::class));
            $this->fail('Queue executed a command chain.');
        } catch (CliRuntimeException $error) {
            $this->assertInstanceOf(QueueRuntimeError::class, $error->getPrevious());
        }
        $this->assertSame([], RecordingCliCommandRunner::$commands);
    }
}
