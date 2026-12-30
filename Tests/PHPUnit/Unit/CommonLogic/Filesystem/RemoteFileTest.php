<?php
namespace exface\Core\Tests\PHPUnit\Unit\CommonLogic\Filesystem;

use exface\Core\CommonLogic\Filesystem\InMemoryFile;
use exface\Core\CommonLogic\Filesystem\RemoteFile;
use exface\Core\Exceptions\FileNotWritableError;
use exface\Core\Exceptions\InvalidArgumentException;
use exface\Core\Exceptions\RuntimeException;
use exface\Core\Interfaces\DataSources\FileDownloadConnectionInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Covers lazy, cached and read-only remote files without real network requests.
 */
class RemoteFileTest extends TestCase
{
    /**
     * Reading a nonfinal line returns only that line, not the remainder of the file.
     */
    public function testReadsIndividualNonfinalLines() : void
    {
        $connection = $this->createMock(FileDownloadConnectionInterface::class);
        $connection->expects($this->once())->method('downloadFile')
            ->willReturn(new InMemoryFile("first\r\nsecond\nthird", 'file.txt', 'text/plain'));
        $file = new RemoteFile('https://files.example.test/file.txt', $connection);

        $this->assertSame('first', $file->readLine(1));
        $this->assertSame('second', $file->readLine(2));
        $this->assertSame('third', $file->readLine(3));
        $this->assertNull($file->readLine(4));
    }

    /**
     * Filename and path metadata do not trigger downloads or interpret query parameters.
     */
    public function testPathMetadataIsLazyAndIgnoresQueryParameters() : void
    {
        $connection = $this->createMock(FileDownloadConnectionInterface::class);
        $connection->expects($this->never())->method('downloadFile');
        $file = new RemoteFile('https://images.example.test/gallery/image-id?rule=.AUTO#preview', $connection);

        $this->assertSame('image-id', $file->getFilename());
        $this->assertSame('', $file->getExtension());
        $this->assertSame('https://images.example.test/gallery/image-id?rule=.AUTO', $file->getPathAbsolute());
        $this->assertSame('https://images.example.test/gallery/', $file->getFolderPath());
        $this->assertSame('gallery', $file->getFolderName());
        $this->assertSame($file, $file->getFileInfo());
        $this->assertSame($file, $file->openFile('rb'));
    }

    /**
     * MIME, binary size, hash, stream and repeated reads share a single download.
     */
    public function testDownloadsOnceForAllContentDependentOperations() : void
    {
        $bytes = "\x00\xfffirst\nsecond";
        $connection = $this->createMock(FileDownloadConnectionInterface::class);
        $connection->expects($this->once())->method('downloadFile')
            ->with('https://images.example.test/image-id', 'image-id', null, 2048)
            ->willReturn(new InMemoryFile($bytes, 'image-id', 'image/png'));
        $file = new RemoteFile('https://images.example.test/image-id', $connection, 2048);

        $this->assertSame('image/png', $file->getMimetype());
        $this->assertSame($bytes, $file->read());
        $this->assertSame(strlen($bytes), $file->getSize());
        $this->assertSame(md5($bytes), $file->getMd5());
        $this->assertTrue($file->exists());
        $this->assertTrue($file->isReadable());
        $this->assertSame('second', $file->readLine(2));
        $this->assertNull($file->readLine(3));
        $stream = $file->readStream();
        try {
            $this->assertSame($bytes, stream_get_contents($stream));
        } finally {
            fclose($stream);
        }
    }

    /**
     * Explicit MIME validation and a sanitized filename are passed to the transport.
     */
    public function testPassesExpectedTypeAndSanitizedFilename() : void
    {
        $connection = $this->createMock(FileDownloadConnectionInterface::class);
        $connection->expects($this->once())->method('downloadFile')
            ->with('https://images.example.test/', 'photo.png', 'image/png', 5242880)
            ->willReturn(new InMemoryFile('bytes', 'photo.png', 'image/png'));
        $file = new RemoteFile('https://images.example.test/', $connection, 5242880, 'image/png', '..\\photo.png');

        $this->assertSame('bytes', $file->read());
        $this->assertSame('photo', $file->getFilename(false));
        $this->assertSame('png', $file->getExtension());
    }

    /**
     * Availability failures are explicit and do not become successful cached downloads.
     */
    public function testPropagatesFailedDownloadAndAllowsExplicitRetry() : void
    {
        $connection = $this->createMock(FileDownloadConnectionInterface::class);
        $attempts = 0;
        $connection->expects($this->exactly(2))->method('downloadFile')
            ->willReturnCallback(function () use (&$attempts) {
                if ($attempts++ === 0) {
                    throw new RuntimeException('Download failed.');
                }
                return new InMemoryFile('bytes', 'remote-file', 'text/plain');
            });
        $file = new RemoteFile('https://files.example.test/', $connection);
        try {
            $file->exists();
            $this->fail('Availability must propagate the download failure.');
        } catch (RuntimeException $error) {
            $this->assertSame('Download failed.', $error->getMessage());
        }
        $this->assertSame('remote-file', $file->getFilename());
        $this->assertSame('bytes', $file->read());
    }

    /**
     * Every write entry point rejects the operation without downloading.
     *
     * @param string $operation
     */
    #[DataProvider('writeOperations')]
    public function testRejectsWrites(string $operation) : void
    {
        $connection = $this->createMock(FileDownloadConnectionInterface::class);
        $connection->expects($this->never())->method('downloadFile');
        $file = new RemoteFile('https://files.example.test/file', $connection);
        $this->expectException(FileNotWritableError::class);
        switch ($operation) {
            case 'write':
                $file->write('bytes');
                break;
            case 'writeStream':
                $file->writeStream(null);
                break;
            default:
                $file->openFile($operation);
        }
    }

    /**
     * Supplies all write entry points, including writable open modes.
     *
     * @return array<string,array{string}>
     */
    public static function writeOperations() : array
    {
        return ['write' => ['write'], 'stream' => ['writeStream'], 'overwrite' => ['w'], 'update' => ['r+']];
    }

    /**
     * Invalid URLs and nonpositive byte limits fail before using the connection.
     *
     * @param string $url
     * @param int $maxBytes
     */
    #[DataProvider('invalidFiles')]
    public function testRejectsInvalidFiles(string $url, int $maxBytes) : void
    {
        $connection = $this->createMock(FileDownloadConnectionInterface::class);
        $connection->expects($this->never())->method('downloadFile');
        $this->expectException(InvalidArgumentException::class);
        new RemoteFile($url, $connection, $maxBytes);
    }

    /**
     * Supplies invalid remote file inputs.
     *
     * @return array<string,array{string,int}>
     */
    public static function invalidFiles() : array
    {
        return [
            'relative URL' => ['file.png', 100],
            'local file' => ['file:///file.png', 100],
            'credentials' => ['https://user:password@files.example.test/file', 100],
            'zero limit' => ['https://files.example.test/file', 0],
        ];
    }
}
