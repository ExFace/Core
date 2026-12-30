<?php
namespace exface\Core\Interfaces\DataSources;

use exface\Core\Interfaces\Filesystem\FileInterface;

/**
 * Data connections that can download files from URLs within their own address space.
 */
interface FileDownloadConnectionInterface extends DataConnectionInterface
{
    /**
     * Downloads a file, detects its MIME type and enforces the size limit.
     *
     * @param string $url Absolute or relative to the connection's base address.
     * @param string $filename
     * @param string|null $mimeType Expected MIME type, or NULL to detect it from the downloaded bytes.
     * @param int $maxBytes
     * @return FileInterface
     */
    public function downloadFile(string $url, string $filename, ?string $mimeType, int $maxBytes) : FileInterface;
}
