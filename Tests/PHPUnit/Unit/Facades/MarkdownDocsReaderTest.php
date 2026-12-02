<?php

namespace exface\Core\Tests\PHPUnit\Unit\Facades;

use exface\Core\CommonLogic\Workbench;
use exface\Core\Facades\DocsFacade\MarkdownDocsReader;
use FilesystemIterator;
use kabachello\FileRoute\Exceptions\PageNotFoundException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Verifies the documentation allowlist against files in an isolated vendor tree.
 */
class MarkdownDocsReaderTest extends TestCase
{
    private string $vendorPath;
    private MarkdownDocsReader $reader;

    /**
     * {@inheritDoc}
     * @see TestCase::setUp()
     */
    protected function setUp(): void
    {
        $this->vendorPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'exface-docs-' . bin2hex(random_bytes(8));
        mkdir($this->vendorPath);
        $this->reader = $this->createReader(['Docs/**/*.md', '.github/**/*.md']);
    }

    /**
     * @param string[] $allowedPaths
     */
    private function createReader(array $allowedPaths): MarkdownDocsReader
    {
        $workbench = new Workbench([
            'DEBUG.LIVE_CLASS_AUTOLOADER' => false,
            'SERVER.INSTALLATION_NAME' => 'docs-reader-test',
        ]);
        return new class($workbench, $this->vendorPath, $allowedPaths) extends MarkdownDocsReader {
            /** Supplies a fixture root instead of reading the host installation's vendor tree. */
            public function __construct(Workbench $workbench, private string $fixturePath, array $allowedPaths)
            {
                parent::__construct($workbench, $allowedPaths);
            }

            /**
             * {@inheritDoc}
             * @see MarkdownDocsReader::getVendorPath()
             */
            protected function getVendorPath(): string
            {
                return $this->fixturePath;
            }
        };
    }

    /**
     * {@inheritDoc}
     * @see TestCase::tearDown()
     */
    protected function tearDown(): void
    {
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->vendorPath, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            if ($file->isDir() && ! $file->isLink()) {
                rmdir($file->getPathname());
            } else {
                unlink($file->getPathname());
            }
        }
        rmdir($this->vendorPath);
    }

    /**
     * Accepts Markdown from both allowed directories, including nested pages and query strings.
     */
    #[DataProvider('allowedPaths')]
    public function testReadsAllowedMarkdown(string $path): void
    {
        $file = $this->createFile($path);
        $content = $this->reader->readFile($file . '?render=chapter', $path . '?render=chapter');

        self::assertSame('Example documentation', trim($content->getTitle()));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function allowedPaths(): array
    {
        return [
            'docs index' => ['example/app/Docs/index.md'],
            'nested github page' => ['example/app/.github/instructions/guide.md'],
        ];
    }

    /**
     * Rejects existing files whose request paths or resolved paths fail the allowlist.
     */
    #[DataProvider('deniedPaths')]
    public function testRejectsDisallowedFiles(string $filePath, string $urlPath): void
    {
        $file = $this->createFile($filePath);

        $this->expectException(PageNotFoundException::class);
        $this->reader->readFile($file, $urlPath);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function deniedPaths(): array
    {
        return [
            'non-Markdown in Docs' => ['example/app/Docs/example.txt', 'example/app/Docs/example.txt'],
            'package root Markdown' => ['example/app/README.md', 'example/app/README.md'],
            'unlisted nested Docs' => ['example/app/internal/Docs/notes.md', 'example/app/internal/Docs/notes.md'],
            'resolved folder not allowed' => ['example/app/internal/notes.md', 'example/app/Docs/notes.md'],
            'resolved extension not allowed' => ['example/app/.github/settings.yml', 'example/app/.github/settings.md'],
        ];
    }

    /**
     * Uses the supplied allowlist for both the requested and resolved paths.
     */
    public function testUsesSuppliedAllowedPaths(): void
    {
        $reader = $this->createReader(['Manual/*.md']);
        $path = 'example/app/Manual/guide.md';
        $file = $this->createFile($path);
        $otherFile = $this->createFile('example/app/Docs/guide.md');

        self::assertSame('Example documentation', trim($reader->readFile($file, $path)->getTitle()));

        $this->expectException(PageNotFoundException::class);
        $reader->readFile($otherFile, $path);
    }

    /**
     * Allows a nested Markdown page that matches a narrower mask, but not another page in the same folder.
     */
    public function testMatchesFileMaskWithinPackage(): void
    {
        $reader = $this->createReader(['Docs/*/guide-*.md']);
        $path = 'example/app/Docs/chapter/guide-install.md';
        $otherPath = 'example/app/Docs/chapter/notes.md';

        self::assertSame('Example documentation', trim($reader->readFile($this->createFile($path), $path)->getTitle()));

        $this->expectException(PageNotFoundException::class);
        $reader->readFile($this->createFile($otherPath), $otherPath);
    }

    /**
     * A recursive mask accepts pages at more than one directory level below Docs.
     */
    public function testRecursiveMaskMatchesDeeplyNestedPage(): void
    {
        $path = 'example/app/Docs/chapter/section/guide.md';
        $content = $this->reader->readFile($this->createFile($path), $path);

        self::assertSame('Example documentation', trim($content->getTitle()));
    }

    /**
     * A single star does not match a page in a subdirectory.
     */
    public function testSingleStarDoesNotCrossDirectorySeparator(): void
    {
        $reader = $this->createReader(['Docs/*.md']);
        $path = 'example/app/Docs/chapter/guide.md';

        $this->expectException(PageNotFoundException::class);
        $reader->readFile($this->createFile($path), $path);
    }

    /**
     * Creates a file containing harmless fixture text and returns its absolute path.
     */
    private function createFile(string $path): string
    {
        $file = $this->vendorPath . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $path);
        if (! is_dir(dirname($file))) {
            mkdir(dirname($file), 0777, true);
        }
        file_put_contents($file, "# Example documentation\n");
        return $file;
    }
}
