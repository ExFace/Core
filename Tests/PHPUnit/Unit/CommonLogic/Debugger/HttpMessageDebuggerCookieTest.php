<?php
namespace exface\Core\Tests\PHPUnit\Unit\CommonLogic\Debugger;

use exface\Core\CommonLogic\Debugger\HttpMessageDebugger;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;

/**
 * Covers cookie redaction at the shared HTTP diagnostic formatting boundaries.
 */
class HttpMessageDebuggerCookieTest extends TestCase
{
    /**
     * Requests and responses redact complete cookie values regardless of header case or multiplicity.
     *
     * @return void
     */
    public function testCookieHeadersAreFullyMasked() : void
    {
        $debugger = new HttpMessageDebugger();
        $method = new \ReflectionMethod(HttpMessageDebugger::class, 'buildMarkdownMessageHeaders');
        $messages = [
            new Request('GET', 'https://example.test', [
                'cOoKiE' => 'session=example-session; preference=example-preference',
                'Accept' => 'text/html'
            ]),
            new Response(200, [
                'sEt-CoOkIe' => [
                    'session=example-session; Secure; HttpOnly; SameSite=Lax',
                    'preference=example-preference; Secure'
                ],
                'Content-Type' => 'text/html'
            ])
        ];

        foreach ($messages as $message) {
            $markdown = $method->invoke($debugger, $message);
            self::assertStringContainsString('| *** |', $markdown);
            self::assertStringNotContainsString('example-session', $markdown);
            self::assertStringNotContainsString('example-preference', $markdown);
            self::assertStringNotContainsString('se***', $markdown);
            self::assertStringContainsString('text/html', $markdown);
        }
    }

    /**
     * Optional server diagnostics redact CGI cookie parameters as well as PSR-7 headers.
     *
     * @return void
     */
    public function testCookieServerParametersAreMasked() : void
    {
        $request = new ServerRequest('GET', 'https://example.test', [], null, '1.1', [
            'HTTP_COOKIE' => 'session=example-session',
            'REDIRECT_HTTP_COOKIE' => 'session=redirected-session',
            'REQUEST_METHOD' => 'GET'
        ]);
        $method = new \ReflectionMethod(HttpMessageDebugger::class, 'buildMarkdownServerParams');
        $markdown = $method->invoke(new HttpMessageDebugger(), $request);

        self::assertStringContainsString('| HTTP_COOKIE | *** |', $markdown);
        self::assertStringContainsString('| REDIRECT_HTTP_COOKIE | *** |', $markdown);
        self::assertStringContainsString('| REQUEST_METHOD | GET |', $markdown);
        self::assertStringNotContainsString('example-session', $markdown);
        self::assertStringNotContainsString('redirected-session', $markdown);
    }
}
