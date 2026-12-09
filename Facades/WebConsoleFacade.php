<?php
namespace exface\Core\Facades;

use exface\Core\DataTypes\StringDataType;
use exface\Core\Facades\ConsoleFacade\CliCommandRunner;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7;
use exface\Core\Facades\AbstractHttpFacade\IteratorStream;
use exface\Core\Facades\AbstractHttpFacade\AbstractHttpFacade;
use exface\Core\Factories\UiPageFactory;
use Psr\Http\Message\RequestInterface;
use exface\Core\Widgets\Console;
use exface\Core\Exceptions\RuntimeException;
use exface\Core\Factories\FacadeFactory;
use exface\Core\DataTypes\FilePathDataType;
use exface\Core\CommonLogic\Security\Authorization\UiPageAuthorizationPoint;
use exface\Core\CommonLogic\Security\PrivilegedConsoleMode;

/**
 * This is the Facade for Console Widgets
 * It streams the cmd outputs to the Console while the commands are executed
 * 
 * ## Privileged mode protocol (for facade developers)
 * 
 * Facades rendering a `Console` widget offer privileged mode if `Console::isPrivilegedModeAvailable()` is TRUE.
 * They switch it with a POST request to this facade with the parameters `page`, `widget` (like for commands)
 * and `privileged_mode`:
 * 
 * - `status` - returns the current state, e.g. after the page was loaded
 * - `on` - switches the mode on (or restarts its timeout)
 * - `off` - switches the mode off
 * 
 * The response is JSON: `{"available": true, "active": true, "seconds_left": 899}` plus `"error": "..."` with
 * HTTP 403 (mode not available for the user), 400 (unknown operation) or 405 (not a POST request). The client
 * only displays the state: everything is decided here and in `Console`. When `seconds_left` reaches 0, the
 * client should ask for the `status` again. See `EuiConsole` in the JEasyUI facade for an example.
 * 
 * @author Ralf Mulansky
 *
 */
class WebConsoleFacade extends AbstractHttpFacade
{
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Facades\AbstractHttpFacade\AbstractHttpFacade::createResponse()
     */
    protected function createResponse(ServerRequestInterface $request) : ResponseInterface
    {
        try {
            $response = $this->performCommand($request);
        } catch (\Throwable $e) {
            $response = $this->createResponseFromError($e, $request);
        }  
        
        // Don't stop the workbench here!!! The response might include a generator, that
        // will still need the workbench. The workbench will be stopped automatically
        // before it' destroyed!
        
        return $response;
    }
    
    /***
     * Perform commands from request
     * 
     * @param RequestInterface $request
     * @throws RuntimeException
     * @return ResponseInterface
     */
    protected function performCommand(RequestInterface $request) : ResponseInterface
    {
        $cmd = $request->getParsedBody()['cmd'] ?? $request->getQueryParams()['cmd'];
        // Privileged mode requests (see below) have no command
        $cmd = trim($cmd ?? '');
        $widget = $this->getWidgetFromRequest($request);
        
        // Make sure the the current user is allowed to interact with the console widget
        // This is important to ensure AJAX requests of a console are not intercepted and 
        // modified by other users!
        // Note, that merely access permissions to the web console facade itself would not
        // be enough as there could be multiple different consoles with different access
        // rights in the menu, etc.
        $this->getWorkbench()->getSecurity()->getAuthorizationPoint(UiPageAuthorizationPoint::class)->authorizeWidget($widget);
        
        // Switching privileged mode on/off is a separate request type of the same console. It changes
        // permissions, so it is only accepted in the POST body - a GET request could be triggered from
        // another website by a mere link or image.
        $privilegedModeOperation = $request->getParsedBody()['privileged_mode'] ?? null;
        if ($privilegedModeOperation !== null) {
            return $this->performPrivilegedModeRequest($widget, (string) $privilegedModeOperation);
        }
        if (($request->getQueryParams()['privileged_mode'] ?? null) !== null) {
            return $this->buildPrivilegedModeResponse(405, false, $widget->getPrivilegedMode(), $this->translate('WIDGET.CONSOLE.PRIVILEGED_MODE.ERROR_POST_ONLY'));
        }
        
        // Current directory
        $cwd = $request->getParsedBody()['cwd'] ?? $request->getQueryParams()['cwd'];
        $workingDirectory = $this->normalizePath($cwd ?? '');
        if ($workingDirectory === null) {
            throw new RuntimeException('Working directory must stay within the installation root! Use relative paths without an absolute path or escaping parent segments.');
        }
        // Keep the browser's directory relative while executing the exact canonical path checked below.
        $root = rtrim(realpath($this->getRootDirectory()), '/\\');
        $cwd = substr($workingDirectory, strlen($root) + 1);
        if (is_dir($workingDirectory) === false){
            $headers = [
                'X-CWD' => $cwd
            ];
            $body = 'Working directory is not a directory!';
            return new Response(200, $headers, $body);
        }
        // Check if command allowed - as a whole and, for chains, part by part
        $segments = $widget->normalizeCommandSegments($cmd);
        if ($segments === null) {
            $headers = [
                'X-CWD' => $cwd
            ];
            return new Response(200, $headers, $this->buildCommandNotAllowedMessage($widget, $cmd));
        }
        if (! chdir($workingDirectory)) {
            throw new RuntimeException('Cannot change to the validated working directory!');
        }
        // Execute exactly the checked command. Every executable gets native path separators.
        $isChain = count($segments) > 1;
        $cmd = '';
        foreach ($segments as $segment) {
            $cmd .= ($segment['operator'] !== null ? ' ' . $segment['operator'] . ' ' : '') . $this->normalizeExecutablePath($segment['command']);
        }
        $command = $isChain ? $cmd : $this->getCommand($cmd);
           
        // Process command
        switch (true) {
            // A chain always runs in the shell - never as a single CLI action or a cd.
            case $isChain:
                $stream = new IteratorStream(CliCommandRunner::runCliCommand($cmd, $this->buildEnvironmentVars($widget), $widget->getCommandTimeout()));
                break;
            case ($command == 'cd' && StringDataType::substringAfter($cmd, ' ') != false):
                $newDir = StringDataType::substringAfter($cmd, ' ');
                // Relative targets incl. ".." are checked against the installation by normalizePath() below
                if (FilePathDataType::isAbsolute($newDir)) {
                    throw new RuntimeException('Absolute Path syntax ' . $newDir .'  not allowed! Use relative paths!');
                }
                //chdir($newDir);
                $stream = Psr7\Utils::streamFor('');
                if ($newDir) {
                    $path = $cwd ? $cwd . DIRECTORY_SEPARATOR . $newDir : $newDir;
                    $path = str_replace('/', DIRECTORY_SEPARATOR, $path);
                    $path = $this->normalizePath($path);
                    if ($path !== null) {
                        if (is_dir($path)) {
                            $cwd = substr($path, strlen($root) + 1);
                        }
                    }
                }
                break;
            case $command === 'test': 
                $generator = function ($bytes) {
                    for ($i = 0; $i < $bytes; $i++) {
                        sleep(1);
                        yield '.'.$i.'.';
                    }
                };
                $stream = new IteratorStream($generator(10));
                break;
            case $this->isCliAction($command, $cwd) === true:
                /* @var $console \exface\Core\Facades\ConsoleFacade */
                $console = FacadeFactory::createFromString(ConsoleFacade::class, $this->getWorkbench());
                $stream = new IteratorStream($console->getOutputGenerator($cmd));
                break;
            default:
                $envVars = $this->buildEnvironmentVars($widget);
                
                
                $generator = CliCommandRunner::runCliCommand($cmd, $envVars, $widget->getCommandTimeout());
                $stream = new IteratorStream($generator);
        }
        
        try {
            $this->setupStreaming();
        } catch (\Throwable $e) {
            $this->getWorkbench()->getLogger()->logException($e);
        }
        
        $headers = [
            'X-CWD' => $cwd,
            'Content-Type' => 'text/plain-stream'
        ];
        
        $response = new Response(200, $headers, $stream);
        
        return $response;
    }

    /**
     * @param Console $widget
     * @return array
     */
    protected function buildEnvironmentVars(Console $widget) : array
    {
        $envVars = [];
        if (! empty($inheritVars = $widget->getEnvironmentVarsInherit())) {
            foreach (getenv() as $var => $val) {
                if (in_array($var, $inheritVars)) {
                    $envVars[$var] = $val;
                }
            }
        }
        $envVars = array_merge($envVars, $widget->getEnvironmentVars());
        return $envVars;
    }
    
    /**
     * Configurates the Server to be able to stream the output
     * 
     * @return WebConsoleFacade
     */
    protected function setupStreaming() : WebConsoleFacade
    {
        // Silence PHP notices if buffer empty
        @ob_end_clean();
        
        if (ini_get("zlib.output_compression") == 1) {
            ini_set('zlib.output_compression', 'Off');
            
            // throw new FacadeLogicError('Cannot stream output from WebConsole facade, because "zlib.output_compression" is turned on in PHP ini!', '75IRH3L');
        }
        
        set_time_limit(0);
        @ob_implicit_flush(true);
        @ob_end_flush();
        
        return $this;
    }    
      
    /**
     * Returns the part of $cmd preceding the first ' ' or the complete command if it is a complex command
     * 
     * @param string $cmd
     * @return string
     */
    protected function getCommand(string $cmd) : string
    {
        if ($this->isComplexCommand($cmd)) {
            return $cmd;
        }
        if (StringDataType::substringBefore($cmd, ' ') == false){
            return $cmd;
        } else {
            return StringDataType::substringBefore($cmd, ' ');
        }
    }
    
    /**
     * Detects shell command chains without mistaking quoted option data for operators.
     * 
     * @param string $cmd
     * @return bool
     */
    protected function isComplexCommand(string $cmd) : bool
    {
        $cmd = preg_replace('/"[^"]*"|\'[^\']*\'/', '', $cmd);
        if (strpos($cmd, ' && ') !== false || strpos($cmd, ' | ') !== false) {
            return true;
        }
        return false;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Facades\AbstractHttpFacade\AbstractHttpFacade::getUrlRouteDefault()
     */
    public function getUrlRouteDefault() : string
    {
        return 'api/webconsole';
    }
    
    /**
     * 
     * @param RequestInterface $request
     * @return Console
     */
    protected function getWidgetFromRequest(ServerRequestInterface $request) : Console
    {
        $pageSelector = $request->getParsedBody()['page'] ?? $request->getQueryParams()['page'];
        $page = UiPageFactory::createFromModel($this->getWorkbench(), $pageSelector);
        $widgetId = $request->getParsedBody()['widget'] ?? $request->getQueryParams()['widget'];
        return $page->getWidget($widgetId);
    }
    
    /**
     * Replaces "/" with the native separator in the executable of a single command only.
     *
     * WHY ONLY THE EXECUTABLE: cmd.exe cannot start "vendor/bin/action", but option values (paths, tag
     * expressions) must keep their meaning.
     *
     * @param string $singleCommand
     * @return string
     */
    protected function normalizeExecutablePath(string $singleCommand) : string
    {
        $executable = StringDataType::substringBefore($singleCommand, ' ', $singleCommand);
        $native = str_replace('/', DIRECTORY_SEPARATOR, $executable);
        return $native . substr($singleCommand, strlen($executable));
    }

    /**
     * Tells a denied user which commands this console accepts instead of a bare "not allowed".
     *
     * If the command would be allowed in privileged mode, the user is told to switch it on instead.
     *
     * @param Console $widget
     * @param string|null $command
     * @return string
     */
    protected function buildCommandNotAllowedMessage(Console $widget, ?string $command = null) : string
    {
        if ($command !== null && $widget->isCommandAllowedInPrivilegedMode($command)) {
            return $this->translate('WIDGET.CONSOLE.PRIVILEGED_MODE.COMMAND_NEEDS_MODE') . PHP_EOL;
        }
        $allowed = $widget->describeAllowedCommands();
        if (empty($allowed)) {
            return 'Command not allowed! This console does not accept any typed commands.' . PHP_EOL;
        }
        return 'Command not allowed! This console accepts:' . PHP_EOL . '- ' . implode(PHP_EOL . '- ', $allowed) . PHP_EOL;
    }
    
    /**
     * Switches privileged mode of a console on or off or returns its state - as JSON.
     * 
     * Operations (parameter `privileged_mode` in the POST body):
     * 
     * - `status` - the current state
     * - `on` - switches the mode on (or restarts its timeout if it is already active)
     * - `off` - switches the mode off
     * 
     * WHY HERE: the mode belongs to a console widget, and this facade already finds the console and checks
     * the user's access to it for every command. Whether the user may switch the mode on at all is checked
     * by the console (policy, security level, privileged permissions) - the button in the facade is only a
     * convenience.
     * 
     * @param Console $widget
     * @param string $operation
     * @return ResponseInterface
     */
    protected function performPrivilegedModeRequest(Console $widget, string $operation) : ResponseInterface
    {
        $mode = $widget->getPrivilegedMode();
        $available = $widget->isPrivilegedModeAvailable();
        
        switch ($operation) {
            case 'status':
                break;
            case 'on':
                if (! $available) {
                    return $this->buildPrivilegedModeResponse(403, false, $mode, $this->translate('WIDGET.CONSOLE.PRIVILEGED_MODE.ERROR_NOT_AVAILABLE'));
                }
                $mode->activate();
                break;
            case 'off':
                $mode->deactivate();
                break;
            default:
                return $this->buildPrivilegedModeResponse(400, $available, $mode, $this->translate('WIDGET.CONSOLE.PRIVILEGED_MODE.ERROR_INVALID_OPERATION', ['%operation%' => $operation]));
        }
        
        return $this->buildPrivilegedModeResponse(200, $available, $mode);
    }
    
    /**
     * Translates a message of the Core app - for messages shown in the console.
     *
     * @param string $messageId
     * @param array $placeholders
     * @return string
     */
    protected function translate(string $messageId, array $placeholders = []) : string
    {
        return $this->getWorkbench()->getCoreApp()->getTranslator()->translate($messageId, $placeholders);
    }
    
    /**
     * Builds the JSON response for privileged mode requests.
     * 
     * @param int $status
     * @param bool $available
     * @param PrivilegedConsoleMode $mode
     * @param string|null $error
     * @return ResponseInterface
     */
    protected function buildPrivilegedModeResponse(int $status, bool $available, PrivilegedConsoleMode $mode, ?string $error = null) : ResponseInterface
    {
        $secondsLeft = $available ? $mode->getSecondsLeft() : 0;
        $body = [
            'available' => $available,
            'active' => $secondsLeft > 0,
            'seconds_left' => $secondsLeft
        ];
        if ($error !== null) {
            $body['error'] = $error;
        }
        return new Response($status, ['Content-Type' => 'application/json'], json_encode($body));
    }
    
    /***
     * 
     * @return string
     */
    protected function getRootDirectory() : string
    {
        return $this->getWorkbench()->filemanager()->getPathToBaseFolder();
    }
    
    protected function isCliAction(string $command, string $workingDir) : bool
    {
        return (strcasecmp($command, 'action') === 0 && strcasecmp(FilePathDataType::normalize($workingDir, '/'), 'vendor/bin') === 0) 
        || (stripos($command, 'vendor/bin/action') !== false || stripos($command, 'vendor\bin\action') !== false);
    }
    
    /**
     * Keeps request directories and cd targets inside the installation, including resolved links.
     *
     * Both entry points need the same boundary check before they can affect command execution.
     *
     * @param string $path
     * @return string|null Absolute canonical path if it exists, absolute candidate otherwise;
     *     null means the path would leave the installation.
     */
    protected function normalizePath(string $path) : ?string
    {
        // String check first: absolute, drive-relative and escaping relative paths never reach the file system
        if (! FilePathDataType::isContainedRelative($path, true)) {
            return null;
        }
        $normalized = FilePathDataType::normalize($path, DIRECTORY_SEPARATOR);
        $root = realpath($this->getRootDirectory());
        if ($root === false) {
            throw new RuntimeException('Installation root is not a directory!');
        }
        $resolved = realpath($root . DIRECTORY_SEPARATOR . $normalized);
        // Existing paths are resolved, so links pointing outside the installation are detected too
        if ($resolved !== false && ! FilePathDataType::isInsideBase($resolved, $root)) {
            return null;
        }
        // Execute the resolved path, not a symlink spelling that could select another directory later.
        return $resolved !== false ? $resolved : $root . DIRECTORY_SEPARATOR . $normalized;
    }
}