<?php
namespace exface\Core\DataTypes;

use exface\Core\Exceptions\FileNotFoundError;
use exface\Core\Exceptions\FileNotReadableError;
use exface\Core\Exceptions\FilePathNotAllowedError;
use exface\Core\Exceptions\RuntimeException;
use exface\Core\CommonLogic\Filesystem\LocalFileInfo;
use exface\Core\Interfaces\WorkbenchInterface;
use Symfony\Component\Filesystem\Path;
use exface\Core\Exceptions\DataTypes\DataTypeValidationError;

/**
 * Data type for file paths (file system agnostic).
 * 
 * @author Andrej Kabachnik
 *
 */
class FilePathDataType extends StringDataType
{
    private $basePath = null;
    
    private $extension = null;
    
    private static $cachedPaths = [];
    
    private static $canonicalizeBuffer = [];
    
    private static $canonicalizeBufferSize = 0;
    
    /**
     *
     * @return string|NULL
     */
    public function getBasePath() : ?string
    {
        return $this->basePath;
    }
    
    /**
     * Adds a base to every path.
     *
     * Use this if your data only includes a relative path. You can prefix
     * it then with an absolute or relative base. This will not change the value,
     * but will tell widgets and other components to use this base automatically.
     *
     * @uxon-property base_path
     * @uxon-type string
     *
     * @param string $value
     * @return FilePathDataType
     */
    public function setBasePath(string $value) : FilePathDataType
    {
        $this->basePath = $value;
        return $this;
    }
    
    /**
     *
     * @return string|NULL
     */
    public function getExtension() : ?string
    {
        return $this->extension;
    }
    
    /**
     * Extension the path must have.
     * 
     * @uxon-property extension
     * @uxon-type string
     * 
     * @param string $value
     * @return FilePathDataType
     */
    public function setExtension(string $value) : FilePathDataType
    {
        $this->extension = $value;
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\DataTypes\StringDataType::parse()
     */
    public function parse($value)
    {
        $value = parent::parse($value);  
        
        if ($ext = $this->getExtension()) {
            // A path without an extension never matches the required one (findExtension() returns NULL then)
            if (strcasecmp($ext, static::findExtension($value) ?? '') !== 0) {
                throw new DataTypeValidationError($this, 'Invalid value "' . $value . '" for file path: extension "' . static::findExtension($value) . '" does not match required extension "' . $ext . '"!', null, null, $value);
            }
        }
        
        return $value;
    }
    
    /**
     * Transforms "C:\wamp\www\exface\exface\vendor\exface\Core\CommonLogic\..\..\..\.." to "C:/wamp/www/exface/exface"
     *
     * @param string $path
     * @return string
     */
    public static function normalize($path, $directory_separator = '/') : string
    {
        $path = self::canonicalize($path);
        if ($directory_separator !== '/') {
            $path = str_replace('/', $directory_separator, $path);
        }
        return $path;
    }
    
    /**
     * Returns TRUE if the given string is an absolute path and FALSE otherwise
     *
     * @param string|null $path
     * @return boolean
     */
    public static function isAbsolute($path) : bool
    {
        if (is_null($path) || $path == '') {
            return false;
        }
        
        // Ported from webmozart/path-util: unlike Symfony's Path::isAbsolute() this is OS-agnostic
        // Strip scheme
        if (false !== ($pos = strpos($path, '://'))) {
            $path = substr($path, $pos + 3);
        }
        
        // UNIX root "/" or "\" (Windows style)
        if ('/' === $path[0] || '\\' === $path[0]) {
            return true;
        }
        
        // Windows root
        if (strlen($path) > 1 && ctype_alpha($path[0]) && ':' === $path[1]) {
            // Special case: "C:"
            if (2 === strlen($path)) {
                return true;
            }
            
            // Normal case: "C:/ or "C:\"
            if ('/' === $path[2] || '\\' === $path[2]) {
                return true;
            }
        }
        
        return false;
    }
    
    /**
     * Returns TRUE if the given string is a relative path and FALSE otherwise
     *
     * @param string|null $path
     * @return boolean
     */
    public static function isRelative($path) : bool
    {
        return self::isAbsolute($path) === false;
    }
    
    /**
     * Returns TRUE if a relative path cannot point outside the folder it is resolved against - without touching
     * the file system.
     *
     * Rejected: absolute paths (`/x`, `\x`, `C:\x`, UNC), drive-relative paths (`C:x`), a leading `~` (expanded
     * to the home folder by shells and by normalize()) and NUL bytes. Parent segments (`..`) are rejected
     * completely by default. With `$allowParentSegments`, they are allowed as long as they never climb above the
     * base, so `sub/../other` and `sub/..` are fine, while `..` and `sub/../../x` are not.
     *
     * WHY: CLI values and console working directories must stay inside the installation, but are not always
     * existing files that makeSecure() could resolve. This keeps the string rules in one place.
     *
     * @param string $path
     * @param bool $allowParentSegments
     * @return bool
     */
    public static function isContainedRelative(string $path, bool $allowParentSegments = false) : bool
    {
        if ($path === '') {
            return true;
        }
        if (static::isAbsolute($path) || strpos($path, "\0") !== false || $path[0] === '~') {
            return false;
        }
        // Drive-relative paths (C:file) select another location than the base on Windows
        if (strlen($path) > 1 && ctype_alpha($path[0]) && $path[1] === ':') {
            return false;
        }
        $depth = 0;
        foreach (explode('/', str_replace('\\', '/', $path)) as $segment) {
            if ($segment === '..') {
                if (! $allowParentSegments || --$depth < 0) {
                    return false;
                }
            } elseif ($segment !== '' && $segment !== '.') {
                $depth++;
            }
        }
        return true;
    }

    /**
     * Returns TRUE if the canonical path is the base folder itself or lies below it.
     *
     * Separators are compared uniformly and case-insensitively on Windows. A sibling with the same prefix
     * (`/base-other` for `/base`) is not inside. Both paths should be canonical (e.g. from realpath()), so
     * symlinks and `..` segments are already resolved.
     *
     * WHY: shared by makeSecure() and other containment checks (e.g. the working directory of web consoles),
     * so every caller compares paths the same way.
     *
     * @param string $canonicalPath
     * @param string $canonicalBase
     * @return bool
     */
    public static function isInsideBase(string $canonicalPath, string $canonicalBase) : bool
    {
        $path = static::prepareSecurePathComparison($canonicalPath);
        $base = rtrim(static::prepareSecurePathComparison($canonicalBase), '/');
        return $path === $base || strpos($path, $base . '/') === 0;
    }

    /**
     * Joins all paths given in the array and returns the resulting path
     *
     * @param array $paths
     * @return string
     */
    public static function join(array $paths) : string
    {
        // Ported from webmozart/path-util: unlike Symfony's Path::join() this is OS-agnostic
        $finalPath = null;
        $wasScheme = false;
        
        foreach ($paths as $path) {
            $path = (string) $path;
            
            if ('' === $path) {
                continue;
            }
            
            if (null === $finalPath) {
                // For first part we keep slashes, like '/top', 'C:\' or 'phar://'
                $finalPath = $path;
                $wasScheme = (strpos($path, '://') !== false);
                continue;
            }
            
            // Only add slash if previous part didn't end with '/' or '\'
            if (! in_array(substr($finalPath, -1), ['/', '\\'])) {
                $finalPath .= '/';
            }
            
            // If first part included a scheme like 'phar://' we allow current part to start with '/', otherwise trim
            $finalPath .= $wasScheme ? $path : ltrim($path, '/');
            $wasScheme = false;
        }
        
        if (null === $finalPath) {
            return '';
        }
        
        return self::canonicalize($finalPath);
    }
    
    /**
     * 
     * @param string $pathRelativeOrAbsolute
     * @param string $basePath
     * @param string $directorySeparator
     * @return string
     */
    public static function makeAbsolute(string $pathRelativeOrAbsolute, string $basePath, string $directorySeparator = DIRECTORY_SEPARATOR) : string
    {
        if (! static::isAbsolute($pathRelativeOrAbsolute)) {
            $path = static::join([
                $basePath,
                $pathRelativeOrAbsolute
            ]);
        } else {
            $path = $pathRelativeOrAbsolute;
        }
        
        return static::normalize($path, $directorySeparator);
    }

    /**
     * Resolves a file for an immediate read while preventing escapes from explicitly allowed directories.
     *
     * Canonical target and base paths are compared to block traversal, mixed separators, sibling-prefix
     * collisions, and symlinks that resolve outside an allowed base. The caller-supplied path is retained
     * in exception messages so canonical installation paths are available only in debug details.
     *
     * @param string $path
     * @param WorkbenchInterface $workbench
     * @param string[] $allowedBasePaths
     * @return string
     * @throws FileNotFoundError
     * @throws FileNotReadableError
     * @throws FilePathNotAllowedError
     */
    public static function makeSecure(string $path, WorkbenchInterface $workbench, array $allowedBasePaths) : string
    {
        if ($path === '' || strpos($path, "\0") !== false || strpos($path, '://') !== false) {
            throw new FilePathNotAllowedError('Access to file "' . $path . '" is not allowed.');
        }

        $pathForFilesystem = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path);
        if (! static::isAbsolute($pathForFilesystem)) {
            $pathForFilesystem = rtrim($workbench->getInstallationPath(), '/\\')
                . DIRECTORY_SEPARATOR
                . $pathForFilesystem;
        }
        if (static::hasDotSegmentInMissingRemainder($pathForFilesystem)) {
            throw new FilePathNotAllowedError('Access to file "' . $path . '" is not allowed.');
        }

        $canonicalPath = @realpath($pathForFilesystem);
        $pathExists = $canonicalPath !== false;
        $pathForContainment = $pathExists
            ? $canonicalPath
            : static::resolveMissingPathForContainment($pathForFilesystem);
        if ($pathForContainment === null) {
            throw new FilePathNotAllowedError('Access to file "' . $path . '" is not allowed.');
        }

        $canonicalFileInfo = $pathExists ? new LocalFileInfo($canonicalPath) : null;
        $isAllowed = false;
        foreach ($allowedBasePaths as $allowedBasePath) {
            if (! is_string($allowedBasePath) || $allowedBasePath === '') {
                continue;
            }
            $baseForFilesystem = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $allowedBasePath);
            if (! static::isAbsolute($baseForFilesystem)) {
                $baseForFilesystem = static::makeAbsolute($baseForFilesystem, $workbench->getInstallationPath());
            }
            $canonicalBasePath = @realpath($baseForFilesystem);
            if ($canonicalBasePath === false) {
                continue;
            }
            if (static::isInsideBase($pathForContainment, $canonicalBasePath)) {
                $isAllowed = true;
                break;
            }
        }

        if (! $isAllowed) {
            throw new FilePathNotAllowedError(
                'Access to file "' . $path . '" is not allowed.',
                null,
                null,
                $canonicalFileInfo
            );
        }
        if (! $pathExists) {
            throw new FileNotFoundError('File "' . $path . '" not found!');
        }
        if (! is_file($canonicalPath)) {
            throw new FilePathNotAllowedError(
                'Access to file "' . $path . '" is not allowed.',
                null,
                null,
                $canonicalFileInfo
            );
        }
        if (! is_readable($canonicalPath)) {
            throw new FileNotReadableError(
                'Cannot read file "' . $path . '"!',
                null,
                null,
                $canonicalFileInfo
            );
        }

        return $canonicalPath;
    }

    /**
     * Detects dot segments that follow a missing prefix before realpath can erase that unsafe distinction.
     *
     * Windows may resolve `missing\..\file` even though the missing component was never traversable. Rejecting such
     * suffixes before canonicalization keeps missing-path containment deterministic across operating systems.
     *
     * @param string $path
     * @return bool
     */
    private static function hasDotSegmentInMissingRemainder(string $path) : bool
    {
        preg_match_all('/(?:^|[\/\\\\])(?:\.|\.\.)(?=[\/\\\\]|$)/', $path, $matches, PREG_OFFSET_CAPTURE);
        foreach ($matches[0] as [$match, $offset]) {
            $prefix = rtrim(substr($path, 0, $offset), '/\\');
            if ($prefix !== '' && ! file_exists($prefix)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Reconstructs a missing target from its canonical deepest existing ancestor before access is classified.
     *
     * This prevents file-existence probing outside allowed bases while preserving symlink resolution on every
     * existing ancestor. Dot segments in the missing suffix are rejected because they cannot be canonicalized safely.
     *
     * @param string $path
     * @return string|null
     */
    private static function resolveMissingPathForContainment(string $path) : ?string
    {
        $ancestor = $path;
        $remainingSegments = [];
        while (! file_exists($ancestor)) {
            $parent = dirname($ancestor);
            if ($parent === $ancestor) {
                return null;
            }
            $segment = basename($ancestor);
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return null;
            }
            array_unshift($remainingSegments, $segment);
            $ancestor = $parent;
        }

        $canonicalAncestor = @realpath($ancestor);
        if ($canonicalAncestor === false) {
            return null;
        }
        return rtrim($canonicalAncestor, '/\\')
            . DIRECTORY_SEPARATOR
            . implode(DIRECTORY_SEPARATOR, $remainingSegments);
    }

    /**
     * Normalizes canonical paths for an OS-correct containment comparison that cannot be bypassed by separators.
     *
     * @param string $path
     * @return string
     */
    private static function prepareSecurePathComparison(string $path) : string
    {
        $path = str_replace('\\', '/', $path);
        return PHP_OS_FAMILY === 'Windows' ? mb_strtolower($path) : $path;
    }

    /**
     * Returns the longest common base path for all given paths or NULL if there is no common base.
     * 
     * The directory separator 
     *
     * @param array $paths
     * @param string $directory_separator
     * @return string|NULL
     */
    public static function findCommonBase(array $paths, $directory_separator = '/') : ?string
    {
        $base = self::getLongestCommonBasePath($paths);
        if ($base !== null && $directory_separator !== '/') {
            $base = str_replace('/', $directory_separator, $base);
        }
        return $base;
    }
    
    /**
     * Ported from webmozart/path-util: unlike Symfony's Path::getLongestCommonBasePath() this is OS-agnostic
     * 
     * @param string[] $paths
     * @return string|NULL
     */
    private static function getLongestCommonBasePath(array $paths) : ?string
    {
        list($bpRoot, $basePath) = self::splitRoot(self::canonicalize(reset($paths)));
        
        for (next($paths); null !== key($paths) && '' !== $basePath; next($paths)) {
            list($root, $path) = self::splitRoot(self::canonicalize(current($paths)));
            
            // If we deal with different roots (e.g. C:/ vs. D:/), it's time to quit
            if ($root !== $bpRoot) {
                return null;
            }
            
            // Make the base path shorter until it fits into path
            while (true) {
                if ('.' === $basePath) {
                    // No more base paths
                    $basePath = '';
                    continue 2;
                }
                
                // Prevent false positives for common prefixes
                if (0 === strpos($path . '/', $basePath . '/')) {
                    continue 2;
                }
                
                $basePath = dirname($basePath);
            }
        }
        
        return $bpRoot . $basePath;
    }
    
    /**
     * Ported from webmozart/path-util: unlike Symfony's Path::canonicalize() this is OS-agnostic
     * (always converts backslashes and recognizes Windows drive letters)
     * 
     * @param string $path
     * @return string
     */
    private static function canonicalize(string $path) : string
    {
        if ('' === $path) {
            return '';
        }
        
        if (isset(self::$canonicalizeBuffer[$path])) {
            return self::$canonicalizeBuffer[$path];
        }
        
        // Replace "~" with user's home directory.
        if ('~' === $path[0]) {
            $path = self::getHomeDirectory() . substr($path, 1);
        }
        
        $path = str_replace('\\', '/', $path);
        
        list($root, $pathWithoutRoot) = self::splitRoot($path);
        
        $parts = explode('/', $pathWithoutRoot);
        $canonicalParts = [];
        
        // Collapse "." and "..", if possible
        foreach ($parts as $part) {
            if ('.' === $part || '' === $part) {
                continue;
            }
            
            // Collapse ".." with the previous part, if one exists
            // Don't collapse ".." if the previous part is also ".."
            if ('..' === $part && count($canonicalParts) > 0 && '..' !== $canonicalParts[count($canonicalParts) - 1]) {
                array_pop($canonicalParts);
                continue;
            }
            
            // Only add ".." prefixes for relative paths
            if ('..' !== $part || '' === $root) {
                $canonicalParts[] = $part;
            }
        }
        
        // Add the root directory again
        self::$canonicalizeBuffer[$path] = $canonicalPath = $root . implode('/', $canonicalParts);
        ++self::$canonicalizeBufferSize;
        
        // Clean up regularly to prevent memory leaks
        if (self::$canonicalizeBufferSize > 1250) {
            self::$canonicalizeBuffer = array_slice(self::$canonicalizeBuffer, -1000, null, true);
            self::$canonicalizeBufferSize = 1000;
        }
        
        return $canonicalPath;
    }
    
    /**
     * Splits a canonical path into its root (incl. scheme) and the remainder - ported from webmozart/path-util
     * 
     * @param string $path
     * @return string[]
     */
    private static function splitRoot(string $path) : array
    {
        if ('' === $path) {
            return ['', ''];
        }
        
        // Remember scheme as part of the root, if any
        if (false !== ($pos = strpos($path, '://'))) {
            $root = substr($path, 0, $pos + 3);
            $path = substr($path, $pos + 3);
        } else {
            $root = '';
        }
        
        $length = strlen($path);
        
        // Remove and remember root directory
        if ($length > 0 && '/' === $path[0]) {
            $root .= '/';
            $path = $length > 1 ? substr($path, 1) : '';
        } elseif ($length > 1 && ctype_alpha($path[0]) && ':' === $path[1]) {
            if (2 === $length) {
                // Windows special case: "C:"
                $root .= $path . '/';
                $path = '';
            } elseif ('/' === $path[2]) {
                // Windows normal case: "C:/"..
                $root .= substr($path, 0, 3);
                $path = $length > 3 ? substr($path, 3) : '';
            }
        }
        
        return [$root, $path];
    }
    
    /**
     * Ported from webmozart/path-util
     * 
     * @throws RuntimeException
     * @return string
     */
    private static function getHomeDirectory() : string
    {
        // For UNIX support
        if (getenv('HOME')) {
            return self::canonicalize(getenv('HOME'));
        }
        
        // For >= Windows8 support
        if (getenv('HOMEDRIVE') && getenv('HOMEPATH')) {
            return self::canonicalize(getenv('HOMEDRIVE') . getenv('HOMEPATH'));
        }
        
        throw new RuntimeException("Your environment or operation system isn't supported");
    }
    
    /**
     * Returns the file extension from the given path: e.g. my/folder/file.txt => .txt
     * 
     * @param string $path
     * @return string|NULL
     */
    public static function findExtension(string $path) : ?string
    {
        $ext = Path::getExtension($path);
        if ($ext === '') {
            $ext = null;
        }
        return $ext;
    }
    
    /**
     * Returns the file name from the given path: e.g. my/folder/file.txt => file
     * 
     * Set $includeExtension to true to get file.txt in the above example.
     * 
     * @param string $path
     * @param bool $includeExtension
     * @return string
     */
    public static function findFileName(string $path, bool $includeExtension = false) : string
    {
        if ($includeExtension === false) {
            return pathinfo($path, PATHINFO_FILENAME);
        } else {
            return pathinfo($path, PATHINFO_BASENAME);
        }
    }
    
    /**
     * Returns the folder path from the given path: e.g. my/folder/file.txt => my/folder
     * 
     * @param string $path
     * @return string
     */
    public static function findFolderPath(string $path) : string
    {
        return pathinfo($path, PATHINFO_DIRNAME); 
    }
    
    /**
     * Returns the folder name from the given path: e.g. my/folder/file.txt => folder
     *
     * @param string $path
     * @return string
     */
    public static function findFolder(string $path) : string
    {
        return pathinfo(pathinfo($path, PATHINFO_DIRNAME), PATHINFO_FILENAME);
    }
    
    /**
     * Removes not allowed characters in a filename
     * https://stackoverflow.com/questions/2021624/string-sanitizer-for-filename
     * 
     * @param string $filename
     * @return string
     */
    public static function sanitizeFilename(string $filename) {
        // sanitize filename
        $filename = preg_replace(
            '~
        [<>:"/\\\|?*]|           # file system reserved https://en.wikipedia.org/wiki/Filename#Reserved_characters_and_words
        [\x00-\x1F]|             # control characters http://msdn.microsoft.com/en-us/library/windows/desktop/aa365247%28v=vs.85%29.aspx
        [\x7F\xA0\xAD]|          # non-printing characters DEL, NO-BREAK SPACE, SOFT HYPHEN
        [#\[\]@!$&\'()+,;=]|     # URI reserved https://www.rfc-editor.org/rfc/rfc3986#section-2.2
        [{}^\~`]                 # URL unsafe characters https://www.ietf.org/rfc/rfc1738.txt
        ~x',
            '-', $filename);
        // avoids ".", ".." or ".hiddenFiles"
        $filename = ltrim($filename, '.-');
        // maximize filename length to 255 bytes http://serverfault.com/a/9548/44086
        $ext = pathinfo($filename, PATHINFO_EXTENSION);
        $filename = mb_strcut(pathinfo($filename, PATHINFO_FILENAME), 0, 255 - ($ext ? strlen($ext) + 1 : 0), mb_detect_encoding($filename)) . ($ext ? '.' . $ext : '');
        return $filename;
    }
    
    /**
     * Returns TRUE if $path matches the $pattern with wildcards
     * 
     * Technically this methods works the same as the built-in PHP `fnmatch()`, but
     * it also works on non-POSIX systems, whereas `fnmatch()` does not.
     * 
     * Wildcards:
     * 
     * - `?` - Question mark will match any single character. For example, pattern `file?.txt` 
     * will match `file1.txt` and `fileA.txt`, but will not match `file10.txt`.
     * - `*` - Asterisk will match zero or more characters. For example, pattern `foo*.xml` will 
     * match `foo.xml` and `foobar.xml`.
     * `[ ]` - Square brackets are used to create ranges of ASCII codepoints or sets of characters. 
     * For example, pattern `index.php[45]` will match `index.php4` and `index.php5`, but will not 
     * match `index.phpt`. Well known ranges are [0-9], [a-z], and [A-Z]. Multiple sets and ranges 
     * can be used at the same time, for example [0-9a-zABC].
     * `!` - Exclamation mark is used to negate characters within square brackets. For example, 
     * `[!A-Z]*.html` will match `demo.html`, but will not match `Demo.html`.
     * `\` - Backslash is used to escape special characters. For example, `Name\?` will match `Name?`, but will not match `Names`.
     * 
     * Examples:
     * 
     * - `matchesPattern('folder/*.*', 'folder/asdf.jpg')` => true 
     * 
     * @param string $path
     * @param string $pattern
     * @param int $fnmatchFlags
     * @return bool
     */
    public static function matchesPattern(string $path, string $pattern, bool $caseSensitive = false) : bool
    {
        if (strcasecmp($path, $pattern) === 0) {
            return true;
        }
        if ($caseSensitive === false) {
            $flags = 16 /*FNM_CASEFOLD*/;
        }
        // fnmatch() includes more special characters than `*` and `?`. These are
        // escaped with backslashes here
        // @see https://www.php.net/manual/en/function.fnmatch.php
        $pattern = str_replace(['[', ']', '!'], ['\\[', '\\]', '\\!'], $pattern);
        if (! function_exists('fnmatch')) {
            return static::fnmatchPolyfill($pattern, $path, $flags);
        }
        return fnmatch($pattern, $path, $flags);
    }
    
    /**
     * Polyfill for PHP fnmatch() in case it is not available
     * 
     * @link https://www.php.net/fnmatch
     * 
     * @param string $pattern
     * @param string $string
     * @param int $flags
     * @return boolean
     */
    protected static function fnmatchPolyfill($pattern, $string, $flags = 0) {
        if (!function_exists('fnmatch')) {
            define('FNM_PATHNAME', 1);
            define('FNM_NOESCAPE', 2);
            define('FNM_PERIOD', 4);
            define('FNM_CASEFOLD', 16);
        }
        
        $modifiers = null;
        $transforms = array(
            '\*'    => '.*',
            '\?'    => '.',
            '\[\!'    => '[^',
            '\['    => '[',
            '\]'    => ']',
            '\.'    => '\.',
            '\\'    => '\\\\'
        );
        
        // Forward slash in string must be in pattern:
        if ($flags & FNM_PATHNAME) {
            $transforms['\*'] = '[^/]*';
        }
        
        // Back slash should not be escaped:
        if ($flags & FNM_NOESCAPE) {
            unset($transforms['\\']);
        }
        
        // Perform case insensitive match:
        if ($flags & FNM_CASEFOLD) {
            $modifiers .= 'i';
        }
        
        // Period at start must be the same as pattern:
        if ($flags & FNM_PERIOD) {
            if (strpos($string, '.') === 0 && strpos($pattern, '.') !== 0) return false;
        }
        
        $pattern = '#^'
            . strtr(preg_quote($pattern, '#'), $transforms)
            . '$#'
                . $modifiers;
                
                return (boolean)preg_match($pattern, $string);
    }
    
    /**
     * Return TRUE if the given path contains wildcads and FALSE otherwise
     * 
     * @param string $pathWithWildcards
     * @return bool
     */
    public static function isPattern(string $pathWithWildcards) : bool
    {
        return strpos($pathWithWildcards, '*') !== false || strpos($pathWithWildcards, '?') !== false;
    }

    /**
     * Find the correct case-sensitive path for a given input.
     *
     * @param string $path         Input path (may have wrong case in parts).
     * @param string $base         Base directory to resolve from.
     * @param string $dirSeparator Directory separator (default DIRECTORY_SEPARATOR).
     *
     * @return string|null         Correctly cased path, or null if not found.
     */
    public static function findPathCaseInsensitive(
        string $path,
        string $base,
        string $dirSeparator = DIRECTORY_SEPARATOR,
        bool $trustFilesystem = true
    ): string 
    {
        // Normalize separators
        $base = rtrim(str_replace(['/', '\\'], $dirSeparator, $base), $dirSeparator);
        $path = str_replace(['/', '\\'], $dirSeparator, $path);
        $cacheKey = mb_strtolower($base . $dirSeparator . $path);
        
        // Check cache. The cache uses absolute paths as keys and contains 
        if (null !== $cache = (static::$cachedPaths[$cacheKey] ?? null)) {
            $cacheRel = StringDataType::substringAfter($cache, $base . $dirSeparator, null);
            if (! $cacheRel) {
                throw new FileNotFoundError('Cannot find case-insensitive path for "' . $path . '". Found "' . $cache . '" but, it does not seem to match the requested base dir "' . $base . $dirSeparator . '"');
            }
            return $cacheRel;
        }
        
        if ($trustFilesystem === true && file_exists($base . $dirSeparator . $path)) {
            static::$cachedPaths[$cacheKey] = $path;
            return $path;
        }
        
        // Break path into parts
        $parts = array_filter(explode($dirSeparator, $path), 'strlen');

        $current = $base;
        $cacheBase = mb_strtolower($current . $dirSeparator);
        foreach ($parts as $part) {
            $cacheKey = $cacheBase . mb_strtolower($part);

            if (null !== $cache = (static::$cachedPaths[$cacheKey] ?? null)) {
                // Use cached value
                $current = $cache;
                continue;
            }

            if (! is_dir($current) && ! is_file($current)) {
                throw new FileNotFoundError(
                    'Cannot find case insensitive path "' . $path . '" in "' . $base .
                    '": the latter does not exist!'
                );
            }

            $entries = @scandir($current);
            if ($entries === false) {
                throw new FileNotFoundError(
                    'Cannot find case insensitive path "' . $path . '" in "' . $base .
                    '": cannot read "' . $current . '"'
                );
            }

            $found = null;
            foreach ($entries as $entry) {
                if (mb_substr($entry, 0, 1) === '.') {
                    continue;
                }
                static::$cachedPaths[$cacheBase . mb_strtolower($entry)] = $current . $dirSeparator . $entry;
                if (strcasecmp($entry, $part) === 0) {
                    $found = $entry;
                    break;
                }
            }

            if ($found === null) {
                throw new FileNotFoundError(
                    'Cannot find case insensitive path "' . $path . '" in "' . $base .
                    '": cannot find "' . $part . '" in "' . $current . '"'
                );
            }

            $current .= $dirSeparator . $found;
            $cacheBase .= mb_strtolower($found) . $dirSeparator;
            static::$cachedPaths[$cacheKey] = $current;
        }
        
        static::$cachedPaths[mb_strtolower($base . $dirSeparator . $path)] = $current;
        $currentRel = StringDataType::substringAfter($current, $base . $dirSeparator, $current);
        if (! $currentRel) {
            throw new FileNotFoundError('Cannot find case-insensitive path for "' . $path . '". Found "' . $current . '" but, it does not seem to match the requested base dir "' . $base . $dirSeparator . '"');
        }
        return $currentRel;
    }
}