<?php
namespace exface\Core\CommonLogic\Debugger;

use exface\Core\Interfaces\iCanGenerateDebugWidgets;
use exface\Core\Widgets\DebugMessage;
use exface\Core\Factories\WidgetFactory;
use Psr\Http\Message\MessageInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use exface\Core\DataTypes\HtmlDataType;
use exface\Core\DataTypes\JsonDataType;
use Psr\Http\Message\ServerRequestInterface;
use exface\Core\DataTypes\ByteSizeDataType;

/**
 * Helps extract useful debug information from PSR-7 requests and responses - in particular for debug widgets.
 *
 * Cookie headers and cookie server parameters are fully masked before inclusion in debug output.
 * 
 * @author Andrej Kabachnik
 *
 */
class HttpMessageDebugger implements iCanGenerateDebugWidgets
{
    const MAX_BODY_PRINT_SIZE = 400*1024; // 400 kb in bytes
    const MAX_PARAM_PRINT_SIZE = 10*1024; // 10 kb in bytes 
    
    private ?RequestInterface $request = null;
    private ?string $requestTabCaption = null;
    
    private ?ResponseInterface $response = null;
    private ?string $responseTabCaption = null;

    /**
     *
     * @param RequestInterface|null $psr7Request
     * @param ResponseInterface|null $psr7Response
     * @param string|null $requestTabCaption
     * @param string|null $responseTabCaption
     */
    public function __construct(?RequestInterface $psr7Request = null, ?ResponseInterface $psr7Response = null, string $requestTabCaption = null, string $responseTabCaption = null)
    {
        $this->request = $psr7Request;
        $this->response = $psr7Response;
        $this->requestTabCaption = $requestTabCaption;
        $this->responseTabCaption = $responseTabCaption;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\iCanGenerateDebugWidgets::createDebugWidget()
     */
    public function createDebugWidget(DebugMessage $debug_widget)
    {
        $page = $debug_widget->getPage();
        
        // Request
        if ($this->request !== null) {
            $request_tab = $debug_widget->createTab();
            $request_tab->setCaption($this->requestTabCaption ?? 'HTTP-Request');
            try {
                $url = $this->request->getUri()->__toString();
            } catch (\Throwable $e) {
                $url = 'Unavailable: ' . $e->getMessage() . ' in ' . $e->getFile() . ' on line ' . $e->getLine();
            }
            $request_widget = WidgetFactory::create($page, 'Markdown', $request_tab);

            $serverParams = '';
            if (($this->request instanceof ServerRequestInterface) && $debug_widget->getWorkbench()->getConfig()->getOption('DEBUG.SHOW_REQUEST_SERVER_PARAMS') === true) {
                $serverParams = <<<MD

## Server parameters
{$this->buildMarkdownServerParams($this->request)}
MD;
            }

            $urlParams = '';
            if ($query = $this->request->getUri()->getQuery()) {
                $urlParams = <<<MD
            
```
?{$this->prettifyUrlParams($query)}
```
MD;
            }
            $request_widget->setValue(<<<MD
## Request URL
            
[{$url}]({$url}){$urlParams}

## Request headers

{$this->buildMarkdownRequestHeaders($this->request)}{$serverParams}

## Request body

{$this->buildMarkdownMessageBody($this->request)}

MD
            );
            $request_widget->setWidth('100%');
            $request_tab->addWidget($request_widget);
            $debug_widget->addTab($request_tab);
        }

        // Response
        if ($this->response !== null) {
            $response_tab = $debug_widget->createTab();
            $response_tab->setCaption($this->responseTabCaption ?? 'HTTP-Response');
            
            $response_widget = WidgetFactory::create($page, 'Markdown', $response_tab);
            $response_widget->setValue(<<<MD
## Response headers
    
{$this->buildMarkdownResponseHeaders($this->response)}

## Response body

{$this->buildMarkdownMessageBody($this->response)}

MD
            );
            $response_widget->setWidth('100%');
            $response_tab->addWidget($response_widget);
            $debug_widget->addTab($response_tab);
        }
        
        return $debug_widget;
    }
    
    /**
     * Generates a HTML-representation of the request-headers.
     *
     * @return string
     */
    protected function buildMarkdownRequestHeaders(RequestInterface $request) : string
    {
        return <<<MD
```
HTTP/{$request->getProtocolVersion()} {$request->getMethod()} {$request->getRequestTarget()}
```

{$this->buildMarkdownMessageHeaders($request)}

MD;
    }
    
    /**
     * Generates an HTML-representation of the request or response headers.
     *
     * @return string
     */
    protected function buildMarkdownMessageHeaders(MessageInterface $message = null) : string
    {
        if (! is_null($message)) {
            try {
                $messageHeaders  = "| HTTP header | Value |" . PHP_EOL;
                $messageHeaders .= "| ----------- | ----- |" . PHP_EOL;
                foreach ($message->getHeaders() as $header => $values) {
                    foreach ($values as $value) {
                        // Mask sensitive data: keys, secrets, etc.
                        if ($this->isSensitiveData($header, $value)) {
                            switch (true) {
                                // Hide the entire cookie value, including all session identifiers.
                                case stripos($header, 'cookie') !== false:
                                    $value = '***';
                                    break;
                                // Keep the authentication type and two secret characters to identify known credentials.
                                case strcasecmp($header, 'Authorization') === 0:
                                    list($type, $key) = explode(' ', $value ?? '');
                                    $value = ($type !== $value ? $type . ' ' : '') . ($key ? mb_substr($key, 0, 2) . '***' : '');
                                    break;
                                // Other sensitive headers keep only two characters to identify a known secret.
                                default:
                                    $value = mb_substr($value, 0, 2) . '***';
                                    break;
                            }
                        }
                        $value = $this->escapeMardownTableCellContents($value ?? '');
                        $messageHeaders .= "| $header | $value |" . PHP_EOL;
                    }
                }
            } catch (\Throwable $e) {
                $messageHeaders = 'Error reading message headers: ' . $e->getMessage() . ' in ' . $e->getFile() . ' on line ' . $e->getLine();
            }
        } else {
            $messageHeaders = 'No HTTP message.';
        }
        
        return $messageHeaders;
    }
    
    /**
     * 
     * @param string $text
     * @return string
     */
    protected function escapeMardownTableCellContents(string $text) : string
    {
        return str_replace('|', '\|', $text);
    }
    
    /**
     * 
     * @param ServerRequestInterface $message
     * @return string
     */
    protected function buildMarkdownServerParams(ServerRequestInterface $message) : string
    {
        try {
            $mdTable  = "| Server parameter | Value |" . PHP_EOL;
            $mdTable .= "| ----------- | ----- |" . PHP_EOL;
            foreach ($message->getServerParams() as $param => $value) {
                if ($this->isSensitiveData($param, $value)) {
                    $value = '***';
                }
                if (is_array($value) || is_object($value)) {
                    $value = JsonDataType::encodeJson($value);
                }
                $value = $this->escapeMardownTableCellContents($value ?? '');
                $mdTable .= "| $param | $value |" . PHP_EOL;
            }
        } catch (\Throwable $e) {
            $mdTable = 'Error reading server params: ' . $e->getMessage() . ' in ' . $e->getFile() . ' on line ' . $e->getLine();
        }
        
        return $mdTable;
    }
    
    /**
     * Generates a HTML-representation of the response-headers.
     *
     * @return string
     */
    protected function buildMarkdownResponseHeaders(ResponseInterface $response) : string
    {
        $responseHeaders = 'HTTP/' . $response->getProtocolVersion() . ' ' . $response->getStatusCode() . ' ' . $response->getReasonPhrase() . PHP_EOL . PHP_EOL;
        $responseHeaders .= $this->buildMarkdownMessageHeaders($response);
        
        return $responseHeaders;
    }
    
    /**
     * Generates a HTML-representation of the request or response body.
     *
     * @param MessageInterface $message
     * @return string
     */
    protected function buildMarkdownMessageBody(MessageInterface $message = null) : string
    {
        if ($message === null) {
            return 'Message empty.';
        }
        try {
            $bodySize = $message->getBody()->getSize();
            if ($bodySize === null || $bodySize === 0) {
                return 'Message body is empty.';
            } 
            $contentType = mb_strtolower($message->getHeader('Content-Type')[0]);
            
            $messageBody = ByteSizeDataType::formatWithScale($bodySize) . ' of type `' . $contentType . '`.' . PHP_EOL . PHP_EOL;
            switch (true) {
                case stripos($contentType, 'application/x-www-form-urlencoded') !== false:
                    if (! $message->getBody()->isReadable() && $message instanceof ServerRequestInterface) {
                        $bodyString = http_build_query($message->getParsedBody());
                    } else {
                        $bodyString = $message->getBody()->__toString();
                    }
                    $messageBody .= <<<MD
                            
```
{$this->prettifyUrlParams($bodyString)}
```
MD;
                    break;
                case stripos($contentType, 'json') !== false:
                    $json = $message->getBody()->__toString();
                    if ($bodySize > self::MAX_BODY_PRINT_SIZE) {
                        $jsonArray = JsonDataType::decodeJson($json, true);
                        array_walk_recursive($jsonArray, function($val, $key){
                            if (is_string($val) && mb_strlen($val) > self::MAX_PARAM_PRINT_SIZE) {
                                return $this->prettifyTruncateValue($val);
                            }
                        });
                        $prettified = JsonDataType::prettify($jsonArray);
                        if (mb_strlen($prettified) > self::MAX_BODY_PRINT_SIZE) {
                            $prettified = $this->prettifyTruncateValue($prettified, self::MAX_BODY_PRINT_SIZE);
                        }
                    } else {
                        $prettified = JsonDataType::prettify($json);
                    }
                    $messageBody .= <<<MD
                            
```json
{$prettified}
```
MD;
                    break;
                case stripos($contentType, 'xml') !== false:
                    if ($bodySize > self::MAX_BODY_PRINT_SIZE) {
                        $prettified = $this->prettifyTruncateValue($message->getBody()->__toString(), self::MAX_BODY_PRINT_SIZE);
                    } else {
                        $domxml = new \DOMDocument();
                        $domxml->preserveWhiteSpace = false;
                        $domxml->formatOutput = true;
                        $domxml->loadXML($message->getBody());
                        $prettified = $domxml->saveXML();
                    }
                    $messageBody .= <<<MD
                            
```xml
{$prettified}
```
MD;
                    break;
                case stripos($contentType, 'html') !== false:
                    if ($bodySize > self::MAX_BODY_PRINT_SIZE) {
                        $prettified = $this->prettifyTruncateValue($message->getBody()->__toString(), self::MAX_BODY_PRINT_SIZE);
                    } else {
                        $prettified = HtmlDataType::prettify($message->getBody()->__toString());
                    }
                    $messageBody .= <<<MD
                            
```html
{$prettified}
```
MD;
                    break;
                default:
                    if (! $message->getBody()->isReadable()) {
                        return 'Message body is no readable or detached!';
                    }
                    $messageBody .= <<<MD
                            
```
{$this->prettifyTruncateValue($message->getBody()->__toString(), self::MAX_BODY_PRINT_SIZE)}
```
MD;
                    break;
            }
            
        } catch (\Throwable $e) {
            $message = $e->getMessage();
            if (stripos($message, 'stack trace') !== false) {
                $message = "Error reading message body!\n" . $message;
            } else {
                $message .= 'Error reading message body: ' . $message . ' in ' . $e->getFile() . ' on line ' . $e->getLine();
            }
            $messageBody .= <<<MD
            
```
{$message}
```
MD;
        }
        
        return $messageBody;
    }
    
    /**
     * 
     * @param string $urlencoded
     * @return string
     */
    protected function prettifyUrlParams(string $urlencoded) : string
    {
        $params = explode('&', $urlencoded);
        $prettified = '';
        foreach ($params as $param) {
            if (is_string($param)) {
                if (mb_strlen($param) > self::MAX_PARAM_PRINT_SIZE) {
                    $param = $this->prettifyTruncateValue($param);  
                }
            }
            $prettified .= ($prettified ? "\n&" : '') . urldecode($param);
        }
        return $prettified;
    }
    
    /**
     * 
     * @param string $value
     * @return string
     */
    protected function prettifyTruncateValue(string $value, int $length = 100) : string
    {
        if (mb_strlen($value) <= $length) {
            return $value;
        }
        return mb_substr($value, 0, $length) . '... (truncated value of ' . ByteSizeDataType::formatWithScale(mb_strlen($value)) . ')';
    }
    
    /**
     * 
     * @param string $headerName
     * @param mixed|null $value
     * @return bool
     */
    protected function isSensitiveData(string $headerName, $value) : bool
    {
        switch (true) {
            // Do not mask the special WWW-Authenticate header - if it is there, it will say, what went wrong
            // see https://developer.mozilla.org/en-US/docs/Web/HTTP/Reference/Headers/WWW-Authenticate
            case $headerName === 'WWW-Authenticate': 
                return false;
            case stripos($headerName, 'auth') !== false:
            case stripos($headerName, 'key') !== false:
            case stripos($headerName, 'secret') !== false:
            case stripos($headerName, 'cookie') !== false:
                // Only non-empty values are actually sensitive - keep empty values as is for debugging!
                return empty($value) ? false : true;
            case is_string($value) && stripos($value, '-----BEGIN CERTIFICATE-----') === 0:
                return true;
        }
        return false;
    }
}