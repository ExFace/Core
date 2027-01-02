<?php
namespace exface\Core\Tests\PHPUnit\Unit\Facades;

use exface\Core\Exceptions\Facades\HttpBadRequestError;
use exface\Core\Facades\AbstractHttpFacade\Middleware\RouteConfigLoader;
use exface\Core\Interfaces\DataSheets\DataSheetInterface;
use exface\Core\Interfaces\Facades\HttpFacadeInterface;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Verifies URL wildcards select the newest matching configured service release.
 */
class RouteConfigLoaderWildcardVersionTest extends TestCase
{
    /**
     * Keeps the selector separate from the operation path and resolves the best release.
     */
    #[DataProvider('provideSelectors')]
    public function testSelectsHighestMatchingVersion(string $selector, string $expectedVersion): void
    {
        require_once dirname(__DIR__, 4) . '/CommonLogic/Constants.php';

        $rows = [];
        foreach (['2.9', '3.1.1', '3.1.9', '3.2', '4.0'] as $version) {
            $rows[] = ['service' => 'example', 'version' => $version, 'config' => null];
        }
        $routes = $this->createStub(DataSheetInterface::class);
        $routes->method('getRows')->willReturn($rows);
        $loader = new RouteConfigLoader(
            $this->createStub(HttpFacadeInterface::class), $routes,
            'service', 'config', 'version', 'api/dataflow'
        );
        $request = new ServerRequest('GET', 'https://example.test/api/dataflow/example/' . $selector . '/tickets/details');
        $response = new Response(200);
        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->expects($this->once())->method('handle')->with($this->callback(
            static fn(ServerRequestInterface $actual): bool =>
                $actual->getAttribute(RouteConfigLoader::ROUTE_VERSION_ATTRIBUTE) === $selector
                && $actual->getAttribute(RouteConfigLoader::ROUTE_PATH_ATTRIBUTE) === '/tickets/details'
                && $actual->getAttribute('route')['version'] === $expectedVersion
        ))->willReturn($response);

        $this->assertSame($response, $loader->process($request, $handler));
    }

    /**
     * Covers major/minor ranges, all versions, and the unchanged exact-version behavior.
     *
     * @return array<string, array{string, string}>
     */
    public static function provideSelectors(): array
    {
        return [
            'major wildcard' => ['3.*', '3.2'],
            'minor wildcard' => ['3.1.*', '3.1.9'],
            'all versions' => ['*', '4.0'],
            'exact version' => ['3.1.1', '3.1.1'],
        ];
    }

    /**
     * Does not fall back to another major when no release matches the selector.
     */
    public function testRejectsWildcardWithoutMatchingVersion(): void
    {
        require_once dirname(__DIR__, 4) . '/CommonLogic/Constants.php';

        $routes = $this->createStub(DataSheetInterface::class);
        $routes->method('getRows')->willReturn([
            ['service' => 'example', 'version' => '2.9', 'config' => null],
            ['service' => 'example', 'version' => '4.0', 'config' => null],
        ]);
        $loader = new RouteConfigLoader(
            $this->createStub(HttpFacadeInterface::class), $routes,
            'service', 'config', 'version', 'api/dataflow'
        );
        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->expects($this->never())->method('handle');

        $this->expectException(HttpBadRequestError::class);
        $loader->process(new ServerRequest('GET', '/api/dataflow/example/3.*/tickets/details'), $handler);
    }
}
