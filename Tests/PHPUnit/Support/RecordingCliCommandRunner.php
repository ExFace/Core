<?php
namespace exface\Core\Tests\PHPUnit\Support;

/**
 * Records the queue's subprocess boundary so unit tests never launch real commands.
 */
class RecordingCliCommandRunner
{
    public static array $commands = [];

    /**
     * Captures exactly what would be executed, including the queue's rebuilt quotes.
     *
     * @param string $cmd
     * @param array $envVars
     * @param float $timeout
     * @param string|null $cwd
     * @param bool $silent
     * @param int[] $ignoredExitCodes
     * @return \Generator
     */
    public static function runCliCommand(
        string $cmd,
        array $envVars = [],
        float $timeout = 60,
        ?string $cwd = null,
        bool $silent = true,
        array $ignoredExitCodes = []
    ) : \Generator {
        self::$commands[] = $cmd;
        yield 'recorded output';
    }
}
