<?php
namespace exface\Core\Tests\PHPUnit\Unit\CommonLogic\AppInstallers;

use exface\Core\CommonLogic\AppInstallers\AppDocsInstaller;
use exface\Core\CommonLogic\Model\App;
use exface\Core\CommonLogic\Selectors\AppSelector;
use exface\Core\CommonLogic\Workbench;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Exercises default docs registration and rendering without a persisted metamodel.
 */
class AppDocsInstallerTest extends TestCase
{
    private string $directory;
    private string $appPath;
    private Workbench $workbench;
    private Filesystem $filesystem;

    /**
     * {@inheritDoc}
     * @see \PHPUnit\Framework\TestCase::setUp()
     */
    protected function setUp() : void
    {
        parent::setUp();
        $this->filesystem = new Filesystem();
        $this->directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'exface-docs-' . bin2hex(random_bytes(8));
        $this->appPath = $this->directory . DIRECTORY_SEPARATOR . 'vendor'
            . DIRECTORY_SEPARATOR . 'test' . DIRECTORY_SEPARATOR . 'example';
        $this->filesystem->mkdir($this->appPath);
        $this->workbench = new Workbench([
            'SERVER.INSTALLATION_NAME' => 'docs-installer-unit-test',
            'DEBUG.LIVE_CLASS_AUTOLOADER' => false
        ]);
        $path = new \ReflectionProperty(Workbench::class, 'installation_path');
        $path->setValue($this->workbench, $this->directory);
    }

    /**
     * {@inheritDoc}
     * @see \PHPUnit\Framework\TestCase::tearDown()
     */
    protected function tearDown() : void
    {
        $this->filesystem->remove($this->directory);
        parent::tearDown();
    }

    /**
     * Every app gets docs support without a custom app class.
     *
     * @return void
     */
    public function testBaseAppRegistersDocsInstaller() : void
    {
        $app = new App(new AppSelector($this->workbench, 'test.Example'));
        self::assertCount(1, array_filter($app->getInstaller()->getInstallers(), static function ($installer) {
            return $installer instanceof AppDocsInstaller;
        }));
    }

    /**
     * A missing Docs folder produces no output and is not created.
     *
     * @return void
     */
    public function testBackupWithoutDocsIsANoOp() : void
    {
        self::assertSame([], iterator_to_array($this->installer()->backup($this->appPath)));
        self::assertDirectoryDoesNotExist($this->appPath . DIRECTORY_SEPARATOR . 'Docs');
    }

    /**
     * Rendering still discovers nested Markdown and tolerates a legacy second installer.
     *
     * @return void
     */
    public function testRepeatedBackupReplacesGeneratedContentWithoutDuplication() : void
    {
        $docs = $this->appPath . DIRECTORY_SEPARATOR . 'Docs';
        $index = $docs . DIRECTORY_SEPARATOR . 'index.md';
        $chapter = $docs . DIRECTORY_SEPARATOR . 'Chapter' . DIRECTORY_SEPARATOR . 'index.md';
        $topic = $docs . DIRECTORY_SEPARATOR . 'Chapter' . DIRECTORY_SEPARATOR . 'Topic.md';
        $this->filesystem->dumpFile($index, "# Example\n\n<!-- BEGIN SubPageList:depth=2 -->\nstale\n<!-- END SubPageList -->\n");
        $this->filesystem->dumpFile($chapter, "# Chapter\n\n<!-- BEGIN SubPageList -->\nstale\n<!-- END SubPageList -->\n");
        $this->filesystem->dumpFile($topic, "# Topic\n");
        $this->filesystem->dumpFile($docs . DIRECTORY_SEPARATOR . 'notes.txt', 'Leave unchanged');

        $output = implode('', iterator_to_array($this->installer()->backup($this->appPath)));
        self::assertStringContainsString('rendered 3 files.', $output);
        $renderedIndex = file_get_contents($index);
        $renderedChapter = file_get_contents($chapter);
        self::assertStringContainsString('[Chapter]', $renderedIndex);
        self::assertStringContainsString('[Topic]', $renderedChapter);
        self::assertStringNotContainsString('stale', $renderedIndex);
        self::assertStringNotContainsString('stale', $renderedChapter);

        iterator_to_array($this->installer()->backup($this->appPath));
        self::assertSame($renderedIndex, file_get_contents($index));
        self::assertSame($renderedChapter, file_get_contents($chapter));
        self::assertSame('Leave unchanged', file_get_contents($docs . DIRECTORY_SEPARATOR . 'notes.txt'));
    }

    /**
     * @return AppDocsInstaller
     */
    private function installer() : AppDocsInstaller
    {
        return new AppDocsInstaller(new AppSelector($this->workbench, 'test.Example'));
    }
}
