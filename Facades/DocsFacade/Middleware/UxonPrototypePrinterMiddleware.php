<?php
namespace exface\Core\Facades\DocsFacade\Middleware;

use exface\Core\DataTypes\MarkdownDataType;
use exface\Core\DataTypes\StringDataType;
use exface\Core\DataTypes\UrlDataType;
use exface\Core\Exceptions\Facades\HttpBadRequestError;
use exface\Core\Facades\DocsFacade\MarkdownPrinters\UxonPrototypeMarkdownPrinter;
use exface\Core\Interfaces\DataSheets\DataSheetInterface;
use exface\Core\Interfaces\Selectors\FileSelectorInterface;
use kabachello\FileRoute\Interfaces\FileReaderInterface;
use Psr\Http\Message\ServerRequestInterface;
use exface\Core\Interfaces\Facades\HttpFacadeInterface;

/**
 * Searches installed UXON prototypes or renders documentation for a selected prototype.
 * 
 * @author Andrej Kabachnik
 *
 */
class UxonPrototypePrinterMiddleware extends AbstractMarkdownPrinterMiddleware
{
    private string $prototypeSelectorUrlParam;
    
    public function __construct(HttpFacadeInterface $facade, string $baseUrl, string $fileUrl, FileReaderInterface $reader, string $prototypeSelectorUrlParam = 'selector')
    {
        parent::__construct($facade, $baseUrl, $fileUrl, $reader);
        $this->prototypeSelectorUrlParam = $prototypeSelectorUrlParam;
    }
    
    /**
     * Leaves the search form to the file router until a search or selector is supplied.
     *
     * {@inheritDoc}
     * @see AbstractMarkdownPrinterMiddleware::isRequestToPrinterFile()
     */
    protected function isRequestToPrinterFile(ServerRequestInterface $request): bool
    {
        if (! parent::isRequestToPrinterFile($request)) {
            return false;
        }
        $params = UrlDataType::findUrlParams($request->getUri());
        return array_key_exists($this->prototypeSelectorUrlParam, $params)
            || array_key_exists('component', $params)
            || array_key_exists('search_query', $params);
    }

    /**
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Facades\MarkdownPrinterMiddlewareInterface::getMarkdown()
     */
    public function getMarkdown(ServerRequestInterface $request) : string
    {
        $params = UrlDataType::findUrlParams($request->getUri());
        if (! array_key_exists($this->prototypeSelectorUrlParam, $params)) {
            foreach (['component', 'search_query'] as $name) {
                if (! is_string($params[$name] ?? null) || trim($params[$name]) === '') {
                    throw new HttpBadRequestError($request, 'Expected a non-empty "' . $name . '" URL parameter for prototype search');
                }
            }
            $component = trim(mb_strtolower($params['component']));
            $query = trim($params['search_query']);
            $resultSheet = $this->getWorkbench()->getComponentRegistry()->searchPrototypes($query, $component, 50);
            return "# UXON prototype search\n\n"
                . 'Search results for ' . MarkdownDataType::escapeCodeInline($query)
                . ' in component ' . MarkdownDataType::escapeCodeInline($component) . ".\n\n"
                . $this->buildMarkdownSearchResults($resultSheet);
        }

        $selector = urldecode($params[$this->prototypeSelectorUrlParam]);
        // Make sure a class selector always starts with a backslash.
        if (! str_starts_with($selector, '\\') && stripos($selector, '\\') !== false && ! StringDataType::endsWith($selector, '.' . FileSelectorInterface::PHP_FILE_EXTENSION, false)) {
            $selector = '\\' . $selector;
        }
        $printer = new UxonPrototypeMarkdownPrinter($this->getWorkbench(), $selector);
        return $printer->getMarkdown();
    }

    /**
     * Shows visible search columns with selector links to the unchanged prototype printer.
     *
     * @param DataSheetInterface $resultSheet
     * @return string
     */
    protected function buildMarkdownSearchResults(DataSheetInterface $resultSheet): string
    {
        if ($resultSheet->isEmpty()) {
            return "No prototypes found.\n";
        }

        $headings = [];
        foreach ($resultSheet->getColumns() as $column) {
            if (! $column->getHidden()) {
                $headings[$column->getName()] = $column->isAttribute()
                    ? $column->getAttribute()->getName()
                    : $column->getName();
            }
        }
        $markdown = MarkdownDataType::buildMarkdownTableFromArray([], array_values($headings));
        foreach ($resultSheet->getRows() as $row) {
            $cells = [];
            foreach ($headings as $name => $heading) {
                $value = (string) ($row[$name] ?? '');
                $label = MarkdownDataType::escapeString(str_replace(["\r", "\n"], ' ', $value));
                $cells[] = $name === 'Selector'
                    ? MarkdownDataType::buildMarkdownLink(
                        $label,
                        basename($this->getFileUrl()) . '?' . urlencode($this->prototypeSelectorUrlParam) . '=' . urlencode($value)
                    )
                    : $label;
            }
            $markdown .= '| ' . implode(' | ', $cells) . " |\n";
        }
        return $markdown . "\nShowing up to 50 results. Refine the search for more specific results.\n";
    }
}