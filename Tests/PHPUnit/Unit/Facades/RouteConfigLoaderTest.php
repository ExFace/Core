<?php
namespace exface\Core\Tests\PHPUnit\Unit\Facades;

use exface\Core\Exceptions\Facades\FacadeRoutingError;
use exface\Core\Facades\AbstractHttpFacade\Middleware\RouteConfigLoader;
use PHPUnit\Framework\TestCase;

/**
 * Tests service URL parsing independently of persisted route configuration.
 */
class RouteConfigLoaderTest extends TestCase
{
    /**
     * Parsing preserves the complete operation path with and without a URL version.
     */
    public function testPreservesCompleteRoutePaths(): void
    {
        require_once dirname(__DIR__, 4) . '/CommonLogic/Constants.php';

        $cases = [
            ['/api/dataflow/example/1.0/tickets', '1.0', '/tickets'],
            ['/api/dataflow/example/1.0/tickets/list', '1.0', '/tickets/list'],
            ['/installation/api/dataflow/example/1.0/tickets/reports/daily', '1.0', '/tickets/reports/daily'],
            ['/api/dataflow/example/tickets', null, '/tickets'],
            ['/api/dataflow/example/tickets/list', null, '/tickets/list'],
            ['/api/dataflow/example/tickets/reports/daily', null, '/tickets/reports/daily'],
            ['/api/dataflow/example/1.0/tickets/list/', '1.0', '/tickets/list/'],
            ['/api/dataflow/example/1.0/', '1.0', '/']
        ];

        foreach ($cases as [$url, $version, $route]) {
            $this->assertSame([
                RouteConfigLoader::ROUTE_NAME_ATTRIBUTE => 'example',
                RouteConfigLoader::ROUTE_VERSION_ATTRIBUTE => $version,
                RouteConfigLoader::ROUTE_PATH_ATTRIBUTE => $route
            ], RouteConfigLoader::extractUrlComponents($url, 'api/dataflow'), $url);
        }
    }

    /**
     * An incomplete service URL still reports a routing error.
     */
    public function testRejectsIncompleteServiceUrl(): void
    {
        $this->expectException(FacadeRoutingError::class);

        RouteConfigLoader::extractUrlComponents('/api/dataflow/example', 'api/dataflow');
    }
}
