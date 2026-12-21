<?php
namespace exface\Core\Tests\PHPUnit\Unit\Facades;

use exface\Core\CommonLogic\Model\Model;
use exface\Core\CommonLogic\Model\MetaObject;
use exface\Core\CommonLogic\Selectors\FacadeSelector;
use exface\Core\CommonLogic\Workbench;
use exface\Core\Exceptions\Facades\HttpBadRequestError;
use exface\Core\Facades\AbstractHttpFacade\NotFoundHandler;
use exface\Core\Facades\DocsFacade;
use exface\Core\Facades\DocsFacade\MarkdownDocsReader;
use exface\Core\Facades\DocsFacade\Middleware\UxonPrototypePrinterMiddleware;
use exface\Core\Factories\DataSheetFactory;
use exface\Core\Interfaces\DataSheets\DataSheetInterface;
use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Covers prototype search routing and result formatting without a persisted metamodel.
 */
class UxonPrototypePrinterMiddlewareTest extends TestCase
{
    private Workbench $workbench;
    private UxonPrototypePrinterMiddleware $middleware;

    /**
     * {@inheritDoc}
     * @see TestCase::setUp()
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->workbench = new Workbench([
            'SERVER.INSTALLATION_NAME' => 'prototype-docs-test',
            'DEBUG.LIVE_CLASS_AUTOLOADER' => false
        ]);
        $facade = new DocsFacade(new FacadeSelector($this->workbench, DocsFacade::class));
        $this->middleware = new UxonPrototypePrinterMiddleware(
            $facade,
            'https://example.test',
            'exface/core/Docs/UXON/UXON_prototypes.md',
            new MarkdownDocsReader($this->workbench, ['Docs/**/*.md'])
        );
    }

    /**
     * The static search form and unrelated pages are left to the file router.
     */
    public function testPassesThroughRequestsWithoutPrototypeParameters(): void
    {
        foreach ([
            'exface/core/Docs/UXON/UXON_prototypes.md',
            'exface/core/Docs/UXON/UXON_prototypes.md?other=value',
            'exface/core/Docs/index.md?component=action&search_query=ReadData'
        ] as $path) {
            $response = $this->middleware->process(
                new ServerRequest('GET', 'https://example.test/api/docs/' . $path),
                new NotFoundHandler()
            );
            self::assertSame(404, $response->getStatusCode());
        }
    }

    /**
     * Existing facade URLs, file selectors and class selectors still reach the prototype printer.
     */
    public function testRecognizesExistingSelectorLinks(): void
    {
        $method = new ReflectionMethod($this->middleware, 'isRequestToPrinterFile');
        foreach ([
            DocsFacade::buildUrlToDocsForUxonPrototype('\\exface\\Core\\Actions\\ReadData'),
            DocsFacade::buildUrlToDocsForUxonPrototype('exface/core/Actions/ReadData.php'),
            DocsFacade::buildUrlToDocsForUxonPrototype('\\exface\\Core\\Actions\\ReadData') . '&component=action&search_query=Read'
        ] as $path) {
            self::assertTrue($method->invoke(
                $this->middleware,
                new ServerRequest('GET', 'https://example.test/' . $path)
            ));
        }
    }

    /**
     * Missing, blank and array-valued search parameters produce explicit request errors.
     */
    public function testRejectsInvalidSearchParameters(): void
    {
        foreach ([
            'component=action',
            'search_query=Read',
            'component=&search_query=Read',
            'component=action&search_query=%20',
            'component[]=action&search_query=Read',
            'component=action&search_query[]=Read'
        ] as $query) {
            $request = new ServerRequest('GET', 'https://example.test/api/docs/exface/core/Docs/UXON/UXON_prototypes.md?' . $query);
            try {
                $this->middleware->process($request, new NotFoundHandler());
                self::fail('Expected HttpBadRequestError for ' . $query);
            } catch (HttpBadRequestError $error) {
                self::assertSame(400, $error->getStatusCode());
                self::assertSame($request, $error->getRequest());
            }
        }
    }

    /**
     * Search results hide internal columns and link encoded selectors to the existing docs route.
     */
    public function testRendersClickableSearchResults(): void
    {
        $sheet = $this->createResultSheet();
        $selector = 'example/app/Actions/Read+Data.php';
        $sheet->addRows([[
            'Name' => 'Read | <data>',
            'Selector' => $selector,
            'Internal' => 'hidden-value'
        ]], false, false);

        $markdown = (new ReflectionMethod($this->middleware, 'buildMarkdownSearchResults'))->invoke($this->middleware, $sheet);

        self::assertStringContainsString('| Name | Selector |', $markdown);
        self::assertStringContainsString('Read \| \<data\>', $markdown);
        self::assertStringContainsString('](UXON_prototypes.md?selector=' . urlencode($selector) . ')', $markdown);
        self::assertStringNotContainsString('Internal', $markdown);
        self::assertStringNotContainsString('hidden-value', $markdown);
    }

    /**
     * Empty searches display a clear message instead of an empty table.
     */
    public function testRendersEmptySearchResults(): void
    {
        $markdown = (new ReflectionMethod($this->middleware, 'buildMarkdownSearchResults'))->invoke(
            $this->middleware,
            $this->createResultSheet()
        );
        self::assertSame("No prototypes found.\n", $markdown);
    }

    /**
     * Creates an in-memory result sheet with static columns and no database dependencies.
     *
     * @return DataSheetInterface
     */
    private function createResultSheet(): DataSheetInterface
    {
        $sheet = DataSheetFactory::createFromObject(new MetaObject(new Model($this->workbench)));
        $sheet->getColumns()->addFromExpression("'name'", 'Name');
        $sheet->getColumns()->addFromExpression("'selector'", 'Selector');
        $sheet->getColumns()->addFromExpression("'internal'", 'Internal', true);
        return $sheet;
    }
}
