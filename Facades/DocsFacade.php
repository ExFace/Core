<?php
namespace exface\Core\Facades;

use exface\Core\CommonLogic\Model\MetaObject;
use exface\Core\DataTypes\FilePathDataType;
use exface\Core\DataTypes\MimeTypeDataType;
use exface\Core\Exceptions\InvalidArgumentException;
use exface\Core\Facades\DocsFacade\Middleware\ComponentPrinterMiddleware;
use exface\Core\Facades\DocsFacade\Middleware\MetaObjectPrinterMiddleware;
use exface\Core\Facades\DocsFacade\Middleware\UxonPrototypePrinterMiddleware;
use exface\Core\Facades\DocsFacade\RawMarkdownTemplate;
use exface\Core\Interfaces\Facades\HttpMiddlewareBusInterface;
use exface\Core\Interfaces\Selectors\MetaObjectSelectorInterface;
use kabachello\FileRoute\Interfaces\FileReaderInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use kabachello\FileRoute\FileRouteMiddleware;
use Psr\Http\Message\UriInterface;
use kabachello\FileRoute\Templates\PlaceholderFileTemplate;
use exface\Core\Facades\AbstractHttpFacade\NotFoundHandler;
use exface\Core\DataTypes\StringDataType;
use exface\Core\CommonLogic\Filemanager;
use exface\Core\Facades\DocsFacade\MarkdownDocsReader;
use exface\Core\Facades\DocsFacade\Middleware\AppUrlRewriterMiddleware;
use exface\Core\Facades\AbstractHttpFacade\HttpRequestHandler;
use exface\Core\Facades\AbstractHttpFacade\AbstractHttpFacade;
use DOMDocument;
use DOMXPath;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;

/**
 * Renders Markdown from the Docs and .github directories of installed packages.
 *
 * Both the requested and resolved file paths must match the facade's package-relative
 * allowlist. Only Markdown files are served; the documentation index is generated.
 * 
 * Usage:
 * 
 * - api/docs - render a list of links to all available app docs
 * - api/docs/exface/Core/Docs/index.md - render the index page for the Core app docs
 * - api/docs/exface/Core/Docs/index.md?render=print - render a printable version of the core docs with all subpages
 * 
 * @author Andrej Kabachnik
 *
 */
class DocsFacade extends AbstractHttpFacade
{
    const URL_PARAM_RENDER = 'render';
    const URL_PARAM_RENDER_PRINT = 'print';
    const URL_PARAM_RENDER_CHAPTER = 'chapter';
    const URL_PARAM_RENDER_LOGO_PATH = 'logoPath';

    const URL_PARAM_FILE_NAME = 'fileName';

    const URL_PARAM_HEADER_TITLE = 'headerTitle';
    const URL_PARAM_MARGIN_RIGHT = 'marginRight';
    const URL_PARAM_MARGIN_LEFT = 'marginLeft';
    
    private $logoPath = null;

    private $headerTitle = null;

    private $marginRight = null;
    
    private $marginLeft = null;
    
    private $processedLinks = [];
    private $processedLinksKey = 0;
    private $docsPath = null;
    
    /**
     *
     * {@inheritDoc}
     * @see \exface\Core\Facades\AbstractHttpFacade\AbstractHttpFacade::createResponse()
     */
    protected function createResponse(ServerRequestInterface $request) : ResponseInterface
    {
        $baseUrl = $this->getBaseUrl($request);
        $reader = $this->getFileReader();
        $handler = $this->getDocsHandler($baseUrl, $reader);
        $matcher = $this->getUrlMatcher();
        
        switch (true) {
            // If a printout is requested, include all child pages as chapters
            // TODO move the whole printing logic to a middleware
            case ($request->getQueryParams()[self::URL_PARAM_RENDER] === self::URL_PARAM_RENDER_PRINT):
                $templatePath = Filemanager::pathJoin([$this->getApp()->getDirectoryAbsolutePath(), 'Facades/DocsFacade/templatePDF.html']);
                $template = new PlaceholderFileTemplate($templatePath, $baseUrl . '/' . $this->buildUrlToFacade(true));
                $handler->add(new FileRouteMiddleware($matcher, $this->getWorkbench()->filemanager()->getPathToVendorFolder(), $reader, $template));       
                $response = $handler->handle($request);
                // Skip print rendering so a missing or disallowed page keeps its empty 404 response instead of becoming a 200.
                // The browser may show its own error page; no print dialog opens.
                if ($response->getStatusCode() !== 200) {
                    break;
                }
                $this->logoPath = $request->getQueryParams()[self::URL_PARAM_RENDER_LOGO_PATH];
                $this->headerTitle = $request->getQueryParams()[self::URL_PARAM_HEADER_TITLE];
                $this->marginRight = $request->getQueryParams()[self::URL_PARAM_MARGIN_RIGHT];
                $this->marginLeft = $request->getQueryParams()[self::URL_PARAM_MARGIN_LEFT];
                $htmlString = $response->getBody()->__toString();

                // Set the title and file name for the PDF
                $fileName = $request->getQueryParams()[self::URL_PARAM_FILE_NAME] ?? "Download";
                $htmlString = preg_replace(
                    '/<title>(.*?)<\/title>/i', 
                    '<title>' . $fileName . '</title>', 
                    $htmlString
                );

                $htmlString = $this->printCombinedPages($htmlString, $request->getUri()->__toString());

                $response = new Response(200, [], $htmlString);
                $response = $response->withHeader('Content-Type', 'text/html');
                break;
                
            // If the page is to be rendered as a chapter, use a different template
            // TODO move the whole printing logic to a middleware
            case ($request->getQueryParams()[self::URL_PARAM_RENDER] === self::URL_PARAM_RENDER_CHAPTER):
                $templatePath = Filemanager::pathJoin([$this->getApp()->getDirectoryAbsolutePath(), 'Facades/DocsFacade/templatePDF.html']);
                $template = new PlaceholderFileTemplate($templatePath, $baseUrl . '/' . $this->buildUrlToFacade(true));
                $template->setBreadcrumbsRootName('Documentation');
                $handler->add(new FileRouteMiddleware($matcher, $this->getWorkbench()->filemanager()->getPathToVendorFolder(), $reader, $template));
                $response = $handler->handle($request);
                break;
            // By defualt, render the regular interactive template
            default:
                $templatePath = Filemanager::pathJoin([$this->getApp()->getDirectoryAbsolutePath(), 'Facades/DocsFacade/template.html']);
                $template = new PlaceholderFileTemplate($templatePath, $baseUrl . '/' . $this->buildUrlToFacade(true));
                $template->setBreadcrumbsRootName('Documentation');
                $handler->add(new FileRouteMiddleware($matcher, $this->getWorkbench()->filemanager()->getPathToVendorFolder(), $reader, $template));
                $response = $handler->handle($request);
                break;
        }
        
        foreach ($this->buildHeadersCommon() as $header => $val) {
            $response = $response->withHeader($header, $val);
        }
        return $response;
    }

    /**
     * Render the given docs path as markdown
     * 
     * Supported path types:
     * 
     * - api/docs/exface/Core/Docs/index.md
     * - api/docs/exface/Core/Docs/UXON/UXON_prototypes.md?selector=
     * - exface/core/Docs/index.md
     * - https://.../api/docs/exface/Core/Docs/index.md
     *
     * 
     * @param string $path
     * @return string
     */
    public function getDocsMarkdown(string $path) : string
    {
        // Normalize path - remove `api/docs/` it this prefix is included
        $facadeRoute = $this->getUrlRouteDefault() . '/';
        if (stripos($path, $facadeRoute) !== false) {
            $path = StringDataType::substringAfter($path, $facadeRoute, $path);
        }
        
        // Prepare a fake HTTP request - e.g. https://.../.../api/docs/exface/Core/Docs/index.md
        // We need the request URL to be the same as in the case of regular navigation in the docs browser.
        // BUT we need raw markdown here, not HTML!
        $baseUrl = $this->buildUrlToFacade(false);
        $request = new ServerRequest('GET', $baseUrl . '/' . $path, [
            'Accept' => MimeTypeDataType::MARKDOWN,
        ]);
        
        // Set up the template request handler
        $template = new RawMarkdownTemplate($baseUrl);
        $reader = $this->getFileReader();
        $matcher = $this->getUrlMatcher();
        
        // Init the PSR-7 middleware bus
        $requestHandler = $this->getDocsHandler($baseUrl, $reader);
        $requestHandler->add(new FileRouteMiddleware($matcher, $this->getWorkbench()->filemanager()->getPathToVendorFolder(), $reader, $template));
        
        $response = $requestHandler->handle($request);
        $markdown = $response->getBody()->__toString();
        
        return $markdown ?? '';
    }
    
    protected function getUrlMatcher() : callable
    {
        // Add router middleware
        return function(UriInterface $uri) {
            $path = $uri->getPath();
            $url = StringDataType::substringAfter($path, '/' . $this->buildUrlToFacade(true), '');
            $url = ltrim($url, "/");
            $url = urldecode($url);
            if ($q = $uri->getQuery()) {
                $url .= '?' . $q;
            }
            return $url;
        };
    }
    
    protected function getBaseUrl(ServerRequestInterface $request): string
    {
        $requestUri = $request->getUri();
        $baseUrl = StringDataType::substringBefore($requestUri->getPath(), '/' . $this->buildUrlToFacade(true), '');
        $baseUrl = $requestUri->getScheme() . '://' . $requestUri->getAuthority() . $baseUrl;
        // Set $this->docsPath only once to get the docs path when opening the first index file
        if ($this->docsPath === null) {
            $this->docsPath = $requestUri->getScheme() . '://' . $requestUri->getAuthority() . dirname($requestUri->getPath());
        }

        $baseRewriteRules = $this->getWorkbench()->getConfig()->getOption('FACADES.DOCSFACADE.BASE_URL_REWRITE');
        if (! $baseRewriteRules->isEmpty()) {
            foreach ($baseRewriteRules->getPropertiesAll() as $pattern => $replace) {
                $baseUrl = preg_replace($pattern, $replace, $baseUrl);
                $this->docsPath = preg_replace($pattern, $replace, $this->docsPath);
            }
        }
        return $baseUrl;
    }
    
    /**
     * Creates the reader with the package-relative file masks this facade exposes.
     *
     * A single `*` stays within one path segment. A `**` segment followed by a slash
     * matches zero or more directory levels, so the masks below also allow direct children.
     * 
     * @return FileReaderInterface
     */
    protected function getFileReader() : FileReaderInterface
    {
        // TODO #FileAuthoriationPoint instead of hardcoding possible paths here, register them in FileAuthoriationPoint
        return new MarkdownDocsReader($this->getWorkbench(), ['Docs/**/*.md', '.github/**/*.md']);
    }

    protected function getDocsHandler(string $baseUrl, FileReaderInterface $reader) : HttpMiddlewareBusInterface
    {
        $handler = new HttpRequestHandler(new NotFoundHandler());

        // Add URL rewriter: it will take care of URLs after the content had been generated by the router
        $handler->add(new AppUrlRewriterMiddleware($this));
        $handler->add(new UxonPrototypePrinterMiddleware($this, $baseUrl, 'exface/core/Docs/UXON/UXON_prototypes.md', $reader, 'selector'));
        $handler->add(new MetaObjectPrinterMiddleware($this, $baseUrl, 'exface/core/Docs/creating_metamodels/Available_metaobjects.md', $reader, 'selector'));
        $handler->add(new ComponentPrinterMiddleware($this, $baseUrl, 'exface/core/Docs/Metamodel/Model_components.md', $reader));
        
        return $handler;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Facades\AbstractHttpFacade\AbstractHttpFacade::buildHeadersCommon()
     */
    protected function buildHeadersCommon() : array
    {
        $facadeHeaders = array_filter($this->getConfig()->getOption('FACADES.DOCSFACADE.HEADERS.COMMON')->toArray());
        $commonHeaders = parent::buildHeadersCommon();
        return array_merge($commonHeaders, $facadeHeaders);
    }
    
    /**
     *
     * {@inheritDoc}
     * @see \exface\Core\Facades\AbstractHttpFacade\AbstractHttpFacade::getUrlRouteDefault()
     */
    public function getUrlRouteDefault(): string
    {
        return 'api/docs';
    }
    
    public static function buildUrlToDocsForUxonPrototype(string|object $prototypeSelector) : string
    {
        if (is_string($prototypeSelector)) {
            $selectorString = $prototypeSelector;
        } else {
            $selectorString = '\\' . ltrim(get_class($prototypeSelector), '\\');
        }
        return 'api/docs/exface/Core/Docs/UXON/UXON_prototypes.md?selector=' . urlencode($selectorString);
    }

    public static function buildUrlToDocsForMetaObject(string|object $aliasOrUid) : string
    {
        switch (true) {
            case is_string($aliasOrUid):
                $selectorString = $aliasOrUid;
                break;
            case $aliasOrUid instanceof MetaObject:
                $selectorString = $aliasOrUid->getAliasWithNamespace();
                break;
            case $aliasOrUid instanceof MetaObjectSelectorInterface:
                $selectorString = $aliasOrUid->__toString();
                break;
            default: 
                throw new InvalidArgumentException('Cannot generate docs URL for meta object: expecting object/selector instance or alias, got "' . gettype($aliasOrUid) . '"');
        }
        return 'api/docs/exface/Core/Docs/creating_metamodels/Available_metaobjects.md?selector=' . urlencode($selectorString);
    }

    /**
     * Builds a documentation URL for a registered component type and selector.
     *
     * @param string $component
     * @param string $selector
     * @return string
     */
    public static function buildUrlToDocsForComponent(string $component, string $selector) : string
    {
        return 'api/docs/exface/Core/Docs/Components.md?component=' . urlencode($component)
            . '&selector=' . urlencode($selector);
    }

    /**
     * @param string $pathRelativeToVendor
     * @return string
     */
    public static function buildUrlToFile(string $pathRelativeToVendor) : string
    {
        return 'api/docs/' . FilePathDataType::normalize($pathRelativeToVendor, '/');
    }

    /**
     * 
     * @param string $htmlString
     * @param string $requestUri
     * @param string $logoPath
     * @return string
     */
    protected function printCombinedPages(string $htmlString, string $requestUri) : string
    {
        // Find all links in first document page
        $linksArray = $this->findLinksInHtml($htmlString);
        // Create temp file for saving entire html content for PDF
        $tempFilePath = tempnam(sys_get_temp_dir(), 'combined_content_');
        
        $this->printLinkedPages($tempFilePath, $linksArray);
        $htmlString = $this->addIdToFirstHeading($requestUri, $htmlString);
        $htmlString = $this->replaceHrefChapters($htmlString);
        $htmlString = $this->replaceHrefImages($htmlString);
        $htmlString = $this->applyNoprint($htmlString);

        // Attach css and print function to end of html to style the printed document and to open print window when accessing the HTML
        $printString = 
        '<style>
            @media print {
            
                header {
                    position: fixed;
                    top: 0;
                    left: 0;
                    right: 0;
                    height: 2cm;
                    text-align: left;
                    font-size: 24px;
                    font-weight: normal;
                    margin: 0;
                    padding: 0;
                    display: flex;
                    justify-content: space-between;
                    align-items: center;
                    z-index: 1000;
                }

                header img {
                    position: fixed;
                    height: 0.5cm;
                    top: 0;
                    right: 0;
                    padding: 0;
                }

                header a {
                    position: fixed;   
                    top: 0;            
                    left: 0;           
                    padding: 0;
                    font-size: 16px;
                    z-index: 9999;     
                }

            @page {';

                // Only set custom right and left margins to control the distance between right and left page borders and content of the page 
                // if a $rightMargin and $leftMargin has been given via query params
                if ($this->marginRight !== null) {
                    $printString .= 
                        'margin-right: ' . $this->marginRight . 'cm;';
                }

                if ($this->marginLeft !== null) {
                    $printString .= 
                        'margin-left: ' . $this->marginLeft . 'cm;';
                }

                /* Add page counter to footer */
                $printString .=
                '@bottom-center {
                    content: counter(page);
                    font-size: 0.8em;
                    color: #666;
                }
                /* Add project name to header */
                @top-center {
                    content: "' . $this->headerTitle . '";
                    font-size: 0.8em;
                    color: #666;
                }
            }
        </style>
            
        <header>
            <!-- Add an up-arrow to every page to be able to jump back to page 1 of the document -->
            <a href="#' . $this->getAnchor($requestUri) . '">↑</a>';

            // Only add a logo if a $logoPath has been given via query param
            if ($this->logoPath !== null) {
                $printString .= 
                    '<img src="' . $this->logoPath .  '" alt="Logo">';
            }

    $printString .= 
        '</header>
                    
        <script type="text/javascript">
            window.onload = function() {
                window.print();
            };
        </script>';


        file_put_contents($tempFilePath, $printString, FILE_APPEND | LOCK_EX);
        
        $combinedBodyContent = file_get_contents($tempFilePath);
        // Clean up the temporary file
        unlink($tempFilePath);
        
        // Parse the body content of all links at the end of the body html tag of the first html document page
        $bodyCloseTagPosition = stripos($htmlString, '</body>');
        $htmlString = substr_replace($htmlString, $combinedBodyContent, $bodyCloseTagPosition, 0);
        return $htmlString;
    }
    
    /**
     * Recursivlely add the entire html of all document links to a tempFile
     * @param string $tempFilePath
     * @param array $linksArray
     */
    protected function printLinkedPages(string $tempFilePath, array $linksArray) 
    {
        $htmlString = '';
        $linksArrayRecursive = [];
        foreach ($linksArray as $link) {
            // Only process links that are markdown files, are part of the same app documentation and have not been processed before
            if (str_ends_with($link, '.md') && str_starts_with($link, $this->docsPath) && !in_array($link, $this->processedLinks)) {
                $this->processedLinks[$this->processedLinksKey] = $link;
                $this->processedLinksKey = $this->processedLinksKey +1;

                $linkRequest = new ServerRequest('GET', $link);
                // Adds queryParam to jump to the right switch case inside of the createResponse function
                $linkRequest = $linkRequest->withQueryParams([self::URL_PARAM_RENDER => self::URL_PARAM_RENDER_CHAPTER]);
                $linkResponse = $this->createResponse($linkRequest);
                // Adds a page break before start of each markdown file to separate the chapters
                $pageBreak = '<div style="page-break-before: always;">';
                $htmlString = $pageBreak . $linkResponse->getBody()->__toString();
                $htmlString = $this->applyNoprint($htmlString);
                $linksArrayRecursive = $this->findLinksInHTML($htmlString);
                
                $htmlString = $this->replaceHrefChapters($htmlString);
                $htmlString = $this->addIdToFirstHeading($link, $htmlString);
                $htmlString = $this->replaceHrefImages($htmlString);
                $htmlString = $this->addIdToImages($htmlString); 
            } else {
                $htmlString = PHP_EOL . '<!-- SKIPPED link ' . $link . ' because it seems external -->';
            }

            if ($htmlString) {
                // Write the body content to the temporary file
                file_put_contents($tempFilePath, $htmlString, FILE_APPEND | LOCK_EX);
            }

            if (! empty($linksArrayRecursive)) {
                $this->printLinkedPages($tempFilePath, $linksArrayRecursive);
            }
        }
    }
    
    /**
     * Returns bodyContent as string from a html string
     * @param string $html
     * @return string
     */
    protected function getBodyContent(string $html) : string 
    {
        $bodyContent = '';
        if (preg_match('/<body[^>]*>(.*?)<\/body>/is', $html, $matches)) {
            $bodyContent = $matches[1];
        }
        return $bodyContent;
    }
    
    /**
     * Replaces the links to PDF external websites with links that jump to a PDF internal section
     * From < a href="http://.../Section1.md">Section 1</a >
     * To < a href="#391e16dd556a3f7593801553b2f09bef">Section 1</a >
     * @param string $htmlString
     * @return string
     */
    protected function replaceHrefChapters(string $htmlString): string 
    {
        /**
         * Define the pattern to capture the entire URL (including the domain and path) inside the href attribute
         * The regex pattern makes sure that a user can add additional attributes like style in their html url definition.
         * E.g.: <a href="http://localhost/path/to/Section1.md" style="text-decoration:none; color:#000;">Section 1</a></li>
         */
        $pattern = '/<a\s+[^>]*href="([^"]*\/[^\/]+\.md)(?:\?' . self::URL_PARAM_RENDER . '=' . self::URL_PARAM_RENDER_PRINT . ')?".*?>(.*?)<\/a>/';
        $matches = [];
        preg_match_all($pattern, $htmlString, $matches);

        if (empty($matches[1])) {
            return $htmlString;
        }

        // Define the replacement pattern e.g. <a href="#391e16dd556a3f7593801553b2f09bef">Section 1</a>
        $from = [];
        $to = [];
        foreach ($matches[1] as $i => $url) {
            $from[] = '<a href="' . $url . '"';
            $to[] = '<a href="#' . $this->getAnchor($url) . '"';
        }
        
        return str_replace($from, $to, $htmlString);
    }

    /**
     * Replaces the browser links to images with links that jump to PDF internal images
     * From < a href="http://.../Image1.jpg">Image 1</a >
     * To < a href="#391e16dd556a3f7593801553b2f09bef">Image 1</a >
     * @param string $htmlString
     * @return string
     */
    protected function replaceHrefImages(string $htmlString): string 
    {
        /**
         * Define the pattern to capture the entire URL (including the domain and path) inside the href attribute
         * The regex pattern makes sure that a user can add additional attributes like style in their html url definition.
         * E.g.: <a href="http://localhost/path/to/Image1.jpg" style="text-decoration:none; color:#000;">Image 1</a></li>
         */
        $pattern = '/<a[^>]+href="([^"]+\.(?:png|jpe?g|gif|bmp|webp|svg|md)(?:#[^"]*)(?:\?' . self::URL_PARAM_RENDER . '=' . self::URL_PARAM_RENDER_PRINT . ')?)"[^>]*>(.*?)<\/a>/i';

        $matches = [];
        preg_match_all($pattern, $htmlString, $matches);

        if (empty($matches[1])) {
            return $htmlString;
        }

        // Define the replacement pattern e.g. <a href="#391e16dd556a3f7593801553b2f09bef">Section 1</a>
        $from = [];
        $to = [];
        foreach ($matches[1] as $i => $url) {
            $from[] = '<a href="' . $url . '"';
            //if there is already an Id of the image use it
            if (preg_match('/#(.+)$/', $url, $m)) {
                $to[] = '<a href="#' . $m[1] . '"';
            } 
            else {
                $to[] = '<a href="#' . $this->getAnchor($url) . '"';
            }
        }
        
        return str_replace($from, $to, $htmlString);
    }

    protected function getAnchor(string $url) : string
    {
        return md5($url);
    }
    
    /**
     * Adds the path/url of the markdown file as an id to the first heading of the markdown to be able to reference it with an href element.
     * Sometimes Html-to-PDF converters add a <title> html tag to a document with <h1>-<h6> html tags inside. These headings will be ignored.
     * 
     * @param string $link
     * @param string $htmlString
     * @return string
     */
    protected function addIdToFirstHeading(string $link, string $htmlString): string 
    {   
        $doc = new DOMDocument();
        // Suppress errors due to invalid HTML structure
        libxml_use_internal_errors(true);
        $doc->loadHTML($htmlString);
        libxml_clear_errors();

        // Use XPath to find all headings (h1-h6) outside of <title> tags
        $xpath = new DOMXPath($doc);
        $headers = $xpath->query('//*[self::h1 or self::h2 or self::h3 or self::h4 or self::h5 or self::h6][not(ancestor::title)]');

        if ($headers->length > 0) {
            $firstHeader = $headers->item(0);
            // Add the id attribute to the first heading element
            $firstHeader->setAttribute('id', $this->getAnchor($link));
        }

        return $doc->saveHTML();
    }

    /**
     * Adds the path/url of the image as an id to be able to reference it with an href element.
     * 
     * @param string $htmlString
     * @return string
     */
    protected function addIdToImages(string $htmlString): string 
    {
        $doc = new DOMDocument();
        // Suppress errors due to invalid HTML structure
        libxml_use_internal_errors(true);
        $doc->loadHTML($htmlString);
        libxml_clear_errors();

        // Use XPath to find all <a> tags that link to image files
        $xpath = new DOMXPath($doc);
        $imageLinks = $xpath->query('//a[contains(@href, ".jpg") or contains(@href, ".jpeg") or contains(@href, ".png") or contains(@href, ".gif") or contains(@href, ".bmp") or contains(@href, ".webp") or contains(@href, ".svg")]');

        // Loop through all matching <a> tags and add an id attribute
        foreach ($imageLinks as $linkElement) {
            // Add the id attribute to the <a> tag's href value
            $href = $linkElement->getAttribute('href');
            $linkElement->setAttribute('id', $this->getAnchor($href));
        }

        // Use XPath to find all <img> tags
        $imageElements = $xpath->query('//img[contains(@src, ".jpg") or contains(@src, ".jpeg") or contains(@src, ".png") or contains(@src, ".gif") or contains(@src, ".bmp") or contains(@src, ".webp") or contains(@src, ".svg")]');

        // Loop through all matching <img> tags and add an id attribute
        foreach ($imageElements as $imgElement) {
            // Add the id attribute to the <img> tag's src value
            $src = $imgElement->getAttribute('src');
            $imgElement->setAttribute('id', $this->getAnchor($src));
        }

        // Return the modified HTML string
        return $doc->saveHTML();
    }

    /**
     * Returns all links inside of a html string as an array
     * @param string $html
     * @return array
     */
    protected function findLinksInHtml(string $html) : array 
    {
        $dom = new DOMDocument();
        // Suppress errors due to malformed HTML
        libxml_use_internal_errors(true);
        $dom->loadHTML($html);
        libxml_clear_errors();
        
        $links = $dom->getElementsByTagName('a');
        $extractedLinks = [];
        
        foreach ($links as $link) {
            $href = $link->getAttribute('href');
            if ($href) {
                // Normalize links to make sure /Chapter1/index.md and /Chapter1/Subfolder/../index.md
                // are not included multiple times due to the `..` iun the URL
                $href = FilePathDataType::normalize($href);
                $extractedLinks[] = $href;
            }
        } 
        return $extractedLinks;
    }

    /**
     * comments out the section defined in between 
     * <!-- noprint:start --> and
     * <!-- noprint:end -->
     * 
     * @param string $html
     * @return array|string|null
     */
    protected function applyNoprint(string $html) : string
    {
        $pattern = '/<!--\s*noprint:start\s*-->(.*?)<!--\s*noprint:end\s*-->/si';
        $replacement = '<!--$section-->';
        return preg_replace($pattern, $replacement, $html);
    }
}