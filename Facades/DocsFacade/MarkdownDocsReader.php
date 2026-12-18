<?php
namespace exface\Core\Facades\DocsFacade;

use GuzzleHttp\Psr7\Query;
use kabachello\FileRoute\Interfaces\ContentInterface;
use kabachello\FileRoute\FileReaders\MarkdownReader;
use kabachello\FileRoute\Exceptions\PageNotFoundException;
use exface\Core\Interfaces\WorkbenchInterface;
use exface\Core\Factories\DataSheetFactory;
use exface\Core\Interfaces\Selectors\AliasSelectorInterface;
use exface\Core\DataTypes\FilePathDataType;
use exface\Core\DataTypes\SortingDirectionsDataType;
use exface\Core\DataTypes\StringDataType;
use exface\Core\Exceptions\FileNotFoundError;
use exface\Core\Exceptions\FileNotReadableError;
use exface\Core\Exceptions\FilePathNotAllowedError;
use Symfony\Component\Finder\Glob;

/**
 * Reads Markdown exposed by installed packages and renders the generated docs index and search.
 */
class MarkdownDocsReader extends MarkdownReader 
{    
    private WorkbenchInterface $workbench;

    private array $allowedPaths;
    
    /**
     * @param WorkbenchInterface $workbench
     * @param string[] $allowedPaths Package-relative file masks.
     */
    public function __construct(WorkbenchInterface $workbench, array $allowedPaths)
    {
        $this->workbench = $workbench;
        $this->allowedPaths = $allowedPaths;
    }
    
    /**
     * Reads only Markdown matching the file masks of the allowlist.
     *
     * Generated index and search markdown remains in memory because its cache path is not a URL-selected source.
     *
     * {@inheritDoc}
     * @see \kabachello\FileRoute\FileReaders\MarkdownReader::readFile()
     *
     * @param string $filePath
     * @param string $urlPath
     * @return ContentInterface
     */
    public function readFile(string $filePath, string $urlPath): ContentInterface
    {
        $generatedMarkdown = null;
        if (strpos($urlPath, '?') !== false) {
            $query = StringDataType::substringAfter($urlPath, '?');
            $urlPath = StringDataType::substringBefore($urlPath, '?');
            $filePath = StringDataType::substringBefore($filePath, '?');
        }
        
        $isIndex = in_array($urlPath, ['', '/', 'index.md'], true);
        if (! $isIndex && ! $this->isAllowedDocsPath(str_replace('\\', '/', $urlPath))) {
            throw new PageNotFoundException('Page "' . $urlPath . '" not found!');
        }

        if ($isIndex) {
            $index = $this->buildMarkdownIndex();
            $indexPath = $this->workbench->filemanager()->getPathToCacheFolder() . DIRECTORY_SEPARATOR . 'index.md';
            file_put_contents($indexPath, $index);
            $filePath = $indexPath;
            $generatedMarkdown = $index;
        } 
        
        if (isset($query) && substr($query, 0, 1) === 'q') {
            $search = $this->buildSearchResult($query);
            $searchPath = $this->workbench->filemanager()->getPathToCacheFolder() . DIRECTORY_SEPARATOR . 'search.md';
            file_put_contents($searchPath, $search);
            $filePath = $searchPath;
            $generatedMarkdown = $search;
        }
        
        try {
            if ($generatedMarkdown === null) {
                // MarkdownContent also opens the file in its parent constructor, so pass it only the checked path.
                $filePath = $this->resolveDocsFilePath($filePath);
                $markdown = file_get_contents($filePath);
                if ($markdown === false) {
                    throw new FileNotReadableError('Cannot read the documentation file.');
                }
            } else {
                $markdown = $generatedMarkdown;
            }
        } catch (FileNotFoundError | FileNotReadableError | FilePathNotAllowedError $e) {
            throw new PageNotFoundException('Page "' . $urlPath . '" not found!', 0, $e);
        }
        // Render markdown through the central MarkdownContent so the DocsFacade uses the same
        // parser configuration (incl. the `enable_newlines` default) as the rest of the workbench.
        $fileFolder = pathinfo($filePath, PATHINFO_DIRNAME);
        $urlFolder = pathinfo($urlPath, PATHINFO_DIRNAME);
        if ($urlFolder === '.') {
            $urlFolder = '';
        }
        $folder = $this->readFolder($fileFolder, $urlFolder);
        return new MarkdownContent($filePath, $urlPath, $folder, $markdown);
    }

    /**
     * Checks the resolved file as well as the URL, so links cannot redirect to non-documentation files.
     *
     * @param string $filePath
     * @return string
     */
    private function resolveDocsFilePath(string $filePath) : string
    {
        $vendorPath = realpath($this->getVendorPath());
        if ($vendorPath === false) {
            throw new FilePathNotAllowedError('Documentation root could not be resolved.');
        }

        $resolvedPath = FilePathDataType::makeSecure($filePath, $this->workbench, [$vendorPath]);
        $prefix = rtrim($vendorPath, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        $prefixLength = strlen($prefix);
        $hasVendorPrefix = PHP_OS_FAMILY === 'Windows'
            ? strncasecmp($resolvedPath, $prefix, $prefixLength) === 0
            : str_starts_with($resolvedPath, $prefix);
        $relativePath = str_replace(DIRECTORY_SEPARATOR, '/', substr($resolvedPath, $prefixLength));
        if (! $hasVendorPrefix || ! $this->isAllowedDocsPath($relativePath)) {
            throw new FilePathNotAllowedError('Access to the documentation file is not allowed.');
        }

        return $resolvedPath;
    }

    /**
     * Matches package-relative documentation under vendor, including nested pages.
     *
     * @param string $path
     * @return bool
     */
    private function isAllowedDocsPath(string $path) : bool
    {
        if (str_contains($path, "\0") || preg_match('~(?:^|/)\.{1,2}(?:/|$)~', $path)) {
            return false;
        }

        $isWindows = PHP_OS_FAMILY === 'Windows';
        if (preg_match('~\A[^/]+/[^/]+/(.+\.md)\z~' . ($isWindows ? 'i' : ''), $path, $matches) !== 1) {
            return false;
        }

        foreach ($this->allowedPaths as $mask) {
            if (preg_match(Glob::toRegex($mask, false) . ($isWindows ? 'iD' : 'D'), $matches[1]) === 1) {
                return true;
            }
        }
        return false;
    }

    /**
     * Returns the vendor directory containing installed packages.
     *
     * @return string
     */
    protected function getVendorPath() : string
    {
        return $this->workbench->filemanager()->getPathToVendorFolder();
    }
    
    protected function buildMarkdownIndex()
    {
        $md = "# Installed apps \n";
        
        $ds = DataSheetFactory::createFromObjectIdOrAlias($this->workbench, 'exface.Core.APP');
        $ds->getColumns()->addFromExpression('ALIAS');
        $ds->getColumns()->addFromExpression('NAME');
        $ds->getSorters()->addFromString('NAME', SortingDirectionsDataType::ASC);
        
        $ds->dataRead();
        
        foreach ($ds->getRows() as $row) {
            $appDocIndex = str_replace(AliasSelectorInterface::ALIAS_NAMESPACE_DELIMITER, '/', $row['ALIAS']) . '/Docs/index.md';
            $md .= " - [{$row['NAME']}]({$appDocIndex}) \n";
        }
        
        return $md;
    }
    
    protected function buildSearchResult($query)
    {
        $params = Query::parse($query);
        $q = urldecode($params['q']);
        $md = "# Search for \"{$this->escapeString($q)}\" \n";
        
        $ds = DataSheetFactory::createFromObjectIdOrAlias($this->workbench, 'exface.Core.DOCS');
        $ds->getColumns()->addFromExpression('PATHNAME_RELATIVE');
        $ds->getColumns()->addFromExpression('PATHNAME_ABSOLUTE');
        $ds->getColumns()->addFromExpression('NAME');
        $ds->getFilters()->addConditionFromString('CONTENTS', $q);
        
        $ds->dataRead();
        
        foreach ($ds->getRows() as $row) {
            $content = $this->readFile($row['PATHNAME_ABSOLUTE'], $row['PATHNAME_RELATIVE']);
            $path = $row['PATHNAME_RELATIVE'] ?? '';
            $md .= <<<MD
 - [{$this->escapeString($content->getTitle() ?? '')}]({$this->escapeString($path)})
    ({$this->escapeString($path)})

MD;
        }
        
        return $md;
    }
    
    /**
     * 
     * @param string $val
     * @return string
     */
    protected function escapeString(string $val) : string
    {
        return htmlspecialchars($val, ENT_QUOTES);
    }
}