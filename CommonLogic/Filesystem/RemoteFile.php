<?php
namespace exface\Core\CommonLogic\Filesystem;

use exface\Core\DataTypes\FilePathDataType;
use exface\Core\DataTypes\StringDataType;
use exface\Core\Exceptions\FileNotReadableError;
use exface\Core\Exceptions\FileNotWritableError;
use exface\Core\Exceptions\InvalidArgumentException;
use exface\Core\Interfaces\DataSources\FileDownloadConnectionInterface;
use exface\Core\Interfaces\Filesystem\FileInfoInterface;
use exface\Core\Interfaces\Filesystem\FileInterface;
use GuzzleHttp\Psr7\Uri;

/**
 * A read-only remote file downloaded lazily and retained in memory for this instance.
 *
 * Path and filename information does not require a request. Reading contents, MIME type,
 * size, hash or availability downloads the file once through the supplied connection.
 * Download errors propagate; availability checks do not hide transport or validation failures.
 * Unknown timestamps and remote folder information are returned as NULL.
 *
 * The connection enforces URL policy and size limits and detects MIME type from the bytes.
 * An optional expected MIME type adds validation, rather than relying on the URL extension.
 * No permanent local file is created and query parameters are never treated as filenames.
 *
 * ```php
 * $file = new RemoteFile($url, $connection, 5 * 1024 * 1024);
 * $mimeType = $file->getMimetype();
 * $contents = $file->read(); // Reuses the same download.
 * ```
 *
 * @author GitHub Copilot
 */
class RemoteFile implements FileInterface, FileInfoInterface
{
    private Uri $uri;
    private FileDownloadConnectionInterface $connection;
    private int $maxBytes;
    private ?string $expectedMimeType;
    private string $filename;
    private ?FileInterface $downloadedFile = null;

    /**
     * Creates a remote file without downloading it.
     *
     * @param string $url Absolute HTTP(S) URL without embedded credentials.
     * @param FileDownloadConnectionInterface $connection Connection responsible for downloading.
     * @param int $maxBytes Maximum downloaded size in bytes.
     * @param string|null $expectedMimeType Optional expected MIME type.
     * @param string|null $filename Optional filename; otherwise derived from the URL path.
     */
    public function __construct(
        string $url,
        FileDownloadConnectionInterface $connection,
        int $maxBytes = 5242880,
        ?string $expectedMimeType = null,
        ?string $filename = null
    ) {
        $uri = new Uri($url);
        if (! in_array($uri->getScheme(), ['http', 'https'], true)
            || $uri->getHost() === '' || $uri->getUserInfo() !== '') {
            throw new InvalidArgumentException('Remote files require an absolute HTTP(S) URL without credentials.');
        }
        if ($maxBytes < 1) {
            throw new InvalidArgumentException('Remote file download limit must be positive.');
        }
        $this->uri = $uri->withFragment('');
        $this->connection = $connection;
        $this->maxBytes = $maxBytes;
        $this->expectedMimeType = $expectedMimeType;
        $name = $filename ?? rawurldecode(basename($uri->getPath()));
        $name = FilePathDataType::sanitizeFilename(
            FilePathDataType::findFileName(FilePathDataType::normalize($name, '/'), true)
        );
        $this->filename = $name !== '' ? $name : 'remote-file';
    }

    /**
     * Downloads and caches the file only after a successful download.
     *
     * @return FileInterface
     */
    private function getDownloadedFile() : FileInterface
    {
        if ($this->downloadedFile === null) {
            $this->downloadedFile = $this->connection->downloadFile(
                (string) $this->uri,
                $this->filename,
                $this->expectedMimeType,
                $this->maxBytes
            );
        }
        return $this->downloadedFile;
    }

    /**
     * {@inheritDoc}
     * @see \Stringable::__toString()
     */
    public function __toString() : string
    {
        return $this->getPath();
    }

    /**
     * {@inheritDoc}
     * @see FileInterface::read()
     */
    public function read() : string
    {
        return $this->getDownloadedFile()->read();
    }

    /**
     * {@inheritDoc}
     * @see FileInterface::readStream()
     */
    public function readStream()
    {
        return $this->getDownloadedFile()->readStream();
    }

    /**
     * {@inheritDoc}
     * @see FileInterface::readLine()
     */
    public function readLine(int $lineNo) : ?string
    {
        if ($lineNo < 1) {
            throw new InvalidArgumentException('Remote file line numbers must be positive.');
        }
        return StringDataType::splitLines($this->read(), $lineNo + 1)[$lineNo - 1] ?? null;
    }

    /**
     * {@inheritDoc}
     * @see FileInterface::write()
     */
    public function write($stringOrBinary) : FileInterface
    {
        throw new FileNotWritableError('Remote files are read-only.');
    }

    /**
     * {@inheritDoc}
     * @see FileInterface::writeStream()
     */
    public function writeStream($resource) : FileInterface
    {
        throw new FileNotWritableError('Remote files are read-only.');
    }

    /**
     * {@inheritDoc}
     * @see FileInterface::getFileInfo()
     */
    public function getFileInfo() : FileInfoInterface
    {
        return $this;
    }

    /**
     * {@inheritDoc}
     * @see FileInfoInterface::openFile()
     */
    public function openFile(string $mode = null) : FileInterface
    {
        if ($mode !== null && ! in_array($mode, ['r', 'rb', 'rt'], true)) {
            throw new FileNotWritableError('Remote files can only be opened for reading.');
        }
        return $this;
    }

    /**
     * {@inheritDoc}
     * @see FileInfoInterface::getPath()
     */
    public function getPath() : string
    {
        return (string) $this->uri;
    }

    /**
     * {@inheritDoc}
     * @see FileInfoInterface::getPathAbsolute()
     */
    public function getPathAbsolute() : string
    {
        return $this->getPath();
    }

    /**
     * {@inheritDoc}
     * @see FileInfoInterface::getPathRelative()
     */
    public function getPathRelative() : ?string
    {
        return null;
    }

    /**
     * {@inheritDoc}
     * @see FileInfoInterface::getBasePath()
     */
    public function getBasePath() : ?string
    {
        return null;
    }

    /**
     * {@inheritDoc}
     * @see FileInfoInterface::isPathAbsolute()
     */
    public function isPathAbsolute() : bool
    {
        return true;
    }

    /**
     * {@inheritDoc}
     * @see FileInfoInterface::getFilename()
     */
    public function getFilename(bool $withExtension = true) : string
    {
        return $withExtension ? $this->filename : pathinfo($this->filename, PATHINFO_FILENAME);
    }

    /**
     * {@inheritDoc}
     * @see FileInfoInterface::getExtension()
     */
    public function getExtension() : string
    {
        return pathinfo($this->filename, PATHINFO_EXTENSION);
    }

    /**
     * {@inheritDoc}
     * @see FileInfoInterface::getSize()
     */
    public function getSize() : ?int
    {
        return strlen($this->read());
    }

    /**
     * {@inheritDoc}
     * @see FileInfoInterface::getMimetype()
     */
    public function getMimetype() : ?string
    {
        $mimeType = $this->getDownloadedFile()->getFileInfo()->getMimetype();
        if ($mimeType === null || $mimeType === '') {
            throw new FileNotReadableError('The remote file download did not provide a detected MIME type.');
        }
        return $mimeType;
    }

    /**
     * {@inheritDoc}
     * @see FileInfoInterface::getMd5()
     */
    public function getMd5() : ?string
    {
        return md5($this->read());
    }

    /**
     * {@inheritDoc}
     * @see FileInfoInterface::exists()
     */
    public function exists() : bool
    {
        $this->getDownloadedFile();
        return true;
    }

    /**
     * {@inheritDoc}
     * @see FileInfoInterface::isReadable()
     */
    public function isReadable() : bool
    {
        return $this->exists();
    }

    /**
     * {@inheritDoc}
     * @see FileInfoInterface::isWritable()
     */
    public function isWritable() : bool
    {
        return false;
    }

    /**
     * {@inheritDoc}
     * @see FileInfoInterface::isFile()
     */
    public function isFile() : bool
    {
        return true;
    }

    /**
     * {@inheritDoc}
     * @see FileInfoInterface::isDir()
     */
    public function isDir() : bool
    {
        return false;
    }

    /**
     * {@inheritDoc}
     * @see FileInfoInterface::isLink()
     */
    public function isLink() : bool
    {
        return false;
    }

    /**
     * {@inheritDoc}
     * @see FileInfoInterface::getType()
     */
    public function getType() : string
    {
        return FileInfoInterface::FILE;
    }

    /**
     * {@inheritDoc}
     * @see FileInfoInterface::getLinkTarget()
     */
    public function getLinkTarget() : ?string
    {
        return null;
    }

    /**
     * {@inheritDoc}
     * @see FileInfoInterface::getDirectorySeparator()
     */
    public function getDirectorySeparator() : string
    {
        return '/';
    }

    /**
     * {@inheritDoc}
     * @see FileInfoInterface::getFolderPath()
     */
    public function getFolderPath() : ?string
    {
        $path = $this->uri->getPath();
        $folder = substr($path, 0, (int) strrpos($path, '/') + 1);
        return (string) $this->uri->withPath($folder)->withQuery('');
    }

    /**
     * {@inheritDoc}
     * @see FileInfoInterface::getFolderName()
     */
    public function getFolderName() : ?string
    {
        return rawurldecode(basename(dirname($this->uri->getPath())));
    }

    /**
     * {@inheritDoc}
     * @see FileInfoInterface::getFolderInfo()
     */
    public function getFolderInfo() : ?FileInfoInterface
    {
        return null;
    }

    /**
     * {@inheritDoc}
     * @see FileInfoInterface::getMTime()
     */
    public function getMTime() : ?int
    {
        return null;
    }

    /**
     * {@inheritDoc}
     * @see FileInfoInterface::getCTime()
     */
    public function getCTime() : ?int
    {
        return null;
    }

    /**
     * {@inheritDoc}
     * @see FileInfoInterface::getModifiedOn()
     */
    public function getModifiedOn() : ?\DateTimeInterface
    {
        return null;
    }

    /**
     * {@inheritDoc}
     * @see FileInfoInterface::getCreatedOn()
     */
    public function getCreatedOn() : ?\DateTimeInterface
    {
        return null;
    }
}
