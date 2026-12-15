<?php
namespace exface\Core\Tests\PHPUnit\Unit;

use exface\Core\CommonLogic\AppInstallers\MySqlDatabaseInstaller;
use exface\Core\CommonLogic\AppInstallers\SqlMigration;
use exface\Core\Exceptions\Installers\InstallerRuntimeError;
use exface\Core\Interfaces\AppInterface;
use exface\Core\Interfaces\DataSources\SqlDataConnectorInterface;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class SqlMigrationFilesTest extends TestCase
{
    public function testExplicitUpReappliesCurrentFileWithExistingLogId(): void
    {
        $current = new SqlMigration('MySQL/Migrations/current.sql', 'new up', 'new down');
        $stored = $this->storedMigration('MySQL/Old/current.sql', '42');
        $installer = $this->installer([$current], [$stored]);
        $installer->expects($this->once())->method('migrateUp')->with($this->callback(function (SqlMigration $migration): bool {
            return $migration->getId() === '42' && $migration->getUpScript() === 'new up' && ! $migration->isFromDb();
        }))->willReturnArgument(0);
        $installer->expects($this->never())->method('migrateDown');

        $output = implode('', iterator_to_array($installer->installFiles(['current.sql'], [])));
        $this->assertStringContainsString('UP migration MySQL/Migrations/current.sql', $output);
    }

    public function testDownUsesStoredScriptForDeletedFileAndRunsBeforeUp(): void
    {
        $new = new SqlMigration('MySQL/Migrations/new.sql', 'new up', '');
        $removed = $this->storedMigration('MySQL/Migrations/removed.sql', '43');
        $installer = $this->installer([$new], [$removed]);
        $calls = [];
        $installer->expects($this->once())->method('migrateDown')->with($removed)->willReturnCallback(
            function (SqlMigration $migration) use (&$calls): SqlMigration {
                $calls[] = 'DOWN';
                return $migration;
            }
        );
        $installer->expects($this->once())->method('migrateUp')->with($new)->willReturnCallback(
            function (SqlMigration $migration) use (&$calls): SqlMigration {
                $calls[] = 'UP';
                return $migration;
            }
        );

        iterator_to_array($installer->installFiles(['new.sql'], ['removed.sql']));
        $this->assertSame(['DOWN', 'UP'], $calls);
    }

    public function testUnknownFileFailsBeforeAnyMigrationRuns(): void
    {
        $installer = $this->installer([new SqlMigration('MySQL/known.sql', 'up', '')], []);
        $installer->expects($this->never())->method('migrateUp');
        $installer->expects($this->never())->method('migrateDown');
        $this->expectException(InstallerRuntimeError::class);
        $this->expectExceptionMessage('missing.sql');

        iterator_to_array($installer->installFiles(['known.sql', 'missing.sql'], []));
    }

    public function testAmbiguousFileNameIsRejected(): void
    {
        $installer = $this->installer([
            new SqlMigration('MySQL/One/same.sql', 'one', ''),
            new SqlMigration('MySQL/Two/same.sql', 'two', '')
        ], []);
        $installer->expects($this->never())->method('migrateUp');
        $this->expectException(InstallerRuntimeError::class);
        $this->expectExceptionMessage('found 2');

        iterator_to_array($installer->installFiles(['same.sql'], []));
    }

    public function testRequestedOrderIsPreservedAndDuplicatesRunOnce(): void
    {
        $first = new SqlMigration('MySQL/first.sql', 'first', '');
        $second = new SqlMigration('MySQL/second.sql', 'second', '');
        $installer = $this->installer([$first, $second], []);
        $calls = [];
        $installer->expects($this->exactly(2))->method('migrateUp')->willReturnCallback(
            function (SqlMigration $migration) use (&$calls): SqlMigration {
                $calls[] = $migration->getMigrationName();
                return $migration;
            }
        );

        iterator_to_array($installer->installFiles(['second.sql', 'first.sql', 'second.sql'], []));
        $this->assertSame(['MySQL/second.sql', 'MySQL/first.sql'], $calls);
    }

    public function testNormalInstallStillSkipsAppliedMigrations(): void
    {
        $current = new SqlMigration('MySQL/current.sql', 'up', 'down');
        $stored = $this->storedMigration('MySQL/current.sql', '42');
        $installer = $this->installer([$current], [$stored]);
        $installer->expects($this->never())->method('migrateUp');
        $installer->expects($this->never())->method('migrateDown');

        $iterator = (new ReflectionMethod(MySqlDatabaseInstaller::class, 'installMigrations'))->invoke($installer, 'unused');
        $this->assertSame('SQL migrations: not needed' . PHP_EOL, implode('', iterator_to_array($iterator)));
    }

    public function testFailureIsLoggedAndStopsRemainingMigrations(): void
    {
        $first = new SqlMigration('MySQL/first.sql', 'up', '');
        $second = new SqlMigration('MySQL/second.sql', 'up', '');
        $installer = $this->installer([$first, $second], []);
        $error = new \RuntimeException('SQL failed');
        $installer->expects($this->once())->method('migrateUp')->with($first)->willThrowException($error);
        $installer->expects($this->once())->method('migrateFail')->with($first, $this->anything(), true, $error)->willReturn($first);
        $this->expectException(InstallerRuntimeError::class);
        $this->expectExceptionMessage('SQL failed');

        iterator_to_array($installer->installFiles(['first.sql', 'second.sql'], []));
    }

    public function testNormalInstallStillRevertsRemovedAndAppliesNewMigrations(): void
    {
        $new = new SqlMigration('MySQL/new.sql', 'up', 'down');
        $removed = $this->storedMigration('MySQL/removed.sql', '42');
        $installer = $this->installer([$new], [$removed]);
        $installer->expects($this->once())->method('migrateDown')->with($removed)->willReturnArgument(0);
        $installer->expects($this->once())->method('migrateUp')->with($new)->willReturnArgument(0);

        $iterator = (new ReflectionMethod(MySqlDatabaseInstaller::class, 'installMigrations'))->invoke($installer, 'unused', '  ');
        $this->assertSame(
            '  SQL migrations:' . PHP_EOL . '    DOWN migration MySQL/removed.sql'
            . PHP_EOL . '    UP migration MySQL/new.sql' . PHP_EOL,
            implode('', iterator_to_array($iterator))
        );
    }

    public function testUnknownDownFilePreventsValidUpFromRunning(): void
    {
        $installer = $this->installer([new SqlMigration('MySQL/new.sql', 'up', '')], []);
        $installer->expects($this->never())->method('migrateUp');
        $installer->expects($this->never())->method('migrateDown');
        $this->expectException(InstallerRuntimeError::class);
        $this->expectExceptionMessage('missing.sql');

        iterator_to_array($installer->installFiles(['new.sql'], ['missing.sql']));
    }

    public function testDownFailureUsesSharedFailureHandling(): void
    {
        $removed = $this->storedMigration('MySQL/removed.sql', '42');
        $installer = $this->installer([], [$removed]);
        $error = new \RuntimeException('DOWN failed');
        $installer->expects($this->once())->method('migrateDown')->with($removed)->willThrowException($error);
        $installer->expects($this->once())->method('migrateFail')->with($removed, $this->anything(), false, $error)->willReturn($removed);
        $this->expectException(InstallerRuntimeError::class);
        $this->expectExceptionMessage('DOWN failed');

        iterator_to_array($installer->installFiles([], ['removed.sql']));
    }

    private function installer(array $appMigrations, array $dbMigrations): MySqlDatabaseInstaller
    {
        $app = $this->createMock(AppInterface::class);
        $app->method('getDirectoryAbsolutePath')->willReturn('unused');
        $app->method('getAliasWithNamespace')->willReturn('test.App');
        $installer = $this->getMockBuilder(MySqlDatabaseInstaller::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getApp', 'isDisabled', 'getDataConnection', 'getMigrationsFromApp', 'getMigrationsFromDb', 'migrateUp', 'migrateDown', 'migrateFail'])
            ->getMock();
        $installer->method('getApp')->willReturn($app);
        $installer->method('isDisabled')->willReturn(false);
        $installer->method('getDataConnection')->willReturn($this->createMock(SqlDataConnectorInterface::class));
        $installer->method('getMigrationsFromApp')->willReturn($appMigrations);
        $installer->method('getMigrationsFromDb')->willReturn($dbMigrations);
        return $installer;
    }

    private function storedMigration(string $name, string $id): SqlMigration
    {
        return SqlMigration::constructFromDb([
            'id' => $id,
            'migration_name' => $name,
            'up_script' => 'stored up',
            'down_script' => 'stored down',
            'up_datetime' => '2026-01-01 00:00:00',
            'down_datetime' => null,
            'failed_flag' => 0,
            'skip_flag' => 0
        ]);
    }
}
