<?php
namespace exface\Core\DataTypes;

use exface\Core\CommonLogic\Debugger;
use exface\Core\Exceptions\DataTypes\DataTypeCastingError;
use exface\Core\Exceptions\RuntimeException;
use exface\Core\Exceptions\InvalidArgumentException;
use exface\Core\Exceptions\DataTypes\JsonSchemaValidationError;
use exface\Core\Interfaces\DataTypes\DataTypeInterface;
use exface\Core\Interfaces\DataTypes\EnumDataTypeInterface;
use JsonSchema\Validator;

class JsonDataType extends CodeDataType
{

    private $prettify = false;
    
    private $schema = null;

    /**
     * Returns true if the JSON should be formatted in human-readable form, false otherwise.
     * 
     * @return boolean
     */
    public function getPrettify()
    {
        return $this->prettify;
    }

    /**
     * Set to true to export JSON in a human readable form (line-breaks, intendations).
     * 
     * Non-prettified
     * 
     * ```
     * {"key1":"value1","key2":"value2"}
     * 
     * ```
     * 
     * Prettified
     * 
     * ```
     * {
     *     "key1": "value1",
     *     "key2": "value2"
     * }
     * 
     * ```
     * 
     * @uxon-property prettify
     * @uxon-type boolean
     * 
     * @param boolean $prettify
     * @return JsonDataType
     */
    public function setPrettify($prettify)
    {
        $this->prettify = BooleanDataType::cast($prettify);
        return $this;
    }

    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\DataTypes\StringDataType::cast()
     */
    public static function cast($stringOrArrayOrObject)
    {
        if (is_array($stringOrArrayOrObject) || $stringOrArrayOrObject instanceof \stdClass) {
            return $stringOrArrayOrObject;
        }
        
        $stringOrArrayOrObject = trim($stringOrArrayOrObject);
        
        if ($stringOrArrayOrObject === '') {
            return '{}';
        }
        
        if ($stringOrArrayOrObject === null) {
            return null;
        }
        
        return $stringOrArrayOrObject;
    }
    
    public static function isValueEmpty($string) : bool
    {
        return parent::isValueEmpty($string) === true || $string === '{}' || $string === '[]';
    }

    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\DataTypes\StringDataType::parse()
     */
    public function parse($stringOrArrayOrObject)
    {
        if ($stringOrArrayOrObject === '') {
            return '{}';
        }
        
        if ($stringOrArrayOrObject === null) {
            return null;
        }
        
        try {
            if (is_array($stringOrArrayOrObject) || $stringOrArrayOrObject instanceof \stdClass) {
                $instance = $stringOrArrayOrObject;
            } else {
                $instance = $this::decodeJson($stringOrArrayOrObject, false);
            }
        } catch (DataTypeCastingError $e) {
            throw $this->createValidationParseError($stringOrArrayOrObject, null, null, $e->getCode(), $e);
        } catch (\Throwable $e) {
            throw $this->createValidationParseError($stringOrArrayOrObject, 'Invalid value "' . $stringOrArrayOrObject . '" for data type ' . $this->getAliasWithNamespace() . '!', false,null, $e);
        }
        return $this::encodeJson($instance, $this->getPrettify());
    }
    
    /**
     * {@inheritDoc}
     * @see \exface\Core\DataTypes\StringDataType::getValidationDescription()
     */
    protected function getValidationDescription() : string
    {
        $translator = $this->getWorkbench()->getCoreApp()->getTranslator();
        $text = $translator->translate('DATATYPE.VALIDATION.MUST') . ' ' . $translator->translate('DATATYPE.VALIDATION.JSON') . '.';
        $parentDescription = parent::getValidationDescription();
        return $text . ($parentDescription !== '' ? ' ' . $parentDescription : '');
    }
    
    /**
     * Decodes a JSON string into a PHP array (default!) or \stdClass object.
     * 
     * WARNING: handling a complex JSON as an array may have side-effects:
     * empty objects `{}` will not be different from empty arrays `[]`, thus
     * transforming a string into an array and back may not work as expected!
     * 
     * @param string $anything
     * @param bool $toArray
     * @throws DataTypeCastingError
     * @return array|\stdClass|mixed
     */
    public static function decodeJson(string $anything, bool $toArray = true)
    {
        $arrayOrObj = json_decode($anything, ($toArray === true ? true : null));
        if ($arrayOrObj === null && $anything !== null) {
            throw new DataTypeCastingError('Cannot parse string "' . substr($anything, 0, 50) . '" as JSON: ' . json_last_error_msg() . ' in JSON decoder!');
        }
        return $arrayOrObj;
    }

    /**
     * 
     * @param mixed $json
     * @param bool $prettify
     * @return string
     */
    public static function encodeJson($anything, bool $prettify = false): ?string
    {
        if ($anything === null) {
            return null;
        }
        $options = 0;
        if ($prettify === true) {
            $options = JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE;
        }
        $result = json_encode($anything, $options);
        if ($result === false && $anything !== false) {
            $trunc = Debugger::printVariable($anything, false, 0);
            $trunc = StringDataType::truncate($trunc ?? '', 60, false, true, true, true);
            throw new DataTypeCastingError('Cannot encode ' . gettype($anything) . ' "' . $trunc . '" as JSON: ' . json_last_error_msg() . ' in JSON encoder!', null, null, $anything);
        }
        return $result;
    }
    
    /**
     *
     * @return string
     */
    public function getSchema() : ?string
    {
        return $this->schema;
    }
    
    /**
     * 
     * @uxon-property schema
     * @uxon-type string
     * 
     * @param string $value
     * @return JsonDataType
     */
    public function setSchema(string $value) : JsonDataType
    {
        $this->schema = $value;
        return $this;
    }
    
    /**
     * 
     * @param array $json
     * @param string $path
     * @throws RuntimeException
     * @return mixed
     */
    public static function filterXPath($json, string $path)
    {
        switch (true) {
            case is_array($json):
                $array = $json;
                break;
            case $json instanceof \stdClass:
                $array = (array) $json;
                break;
            case $json === null:
            case $json === '':
                return $json;
            case is_string($json):
                $array = json_decode($json, true);
                break;
            default:
                throw new InvalidArgumentException('Cannot apply XPath filter to JSON: not a valid JSON!');
        }
        
        return ArrayDataType::filterXPath($array, $path);
    }
    
    /**
     * Returns a pretty printed string for the given JSON, array or stdClass object.
     *
     * By default, uses PHP's native JSON decoder and encoder for speed. This is
     * suitable for human-readable previews, but may round large numbers, normalize
     * numeric notation and string escapes, or collapse duplicate object keys.
     * Numbers outside PHP's floating-point range cannot be re-encoded in this mode.
     *
     * Pass $lossless = true for JSON strings whose original tokens must be retained.
     * This changes whitespace outside strings only, preserving numeric precision,
     * duplicate keys, string escapes and member order. Validation still uses PHP's
     * JSON decoder and its default depth limit. Arrays and objects always use the
     * native encoder; lossless mode cannot restore information already lost in PHP.
     *
     * Lossless formatting scans the string in PHP and is substantially slower:
     * a local PHP 8.2 benchmark measured roughly 5-6 times the native mode's runtime
     * (about 1.1 ms versus 0.2 ms for 10 KB; 108 ms versus 21 ms for 1 MB).
     * Actual timings depend on the input and runtime. Prefer the default for display.
     *
     * ```php
     * JsonDataType::prettify($json);       // Fast, human-readable preview.
     * JsonDataType::prettify($json, true); // Preserve every original JSON token.
     * ```
     * 
     * @param string|array|object $json
     * @param bool $lossless Preserve original tokens in JSON string input; defaults to false.
     * @throws DataTypeCastingError If JSON is invalid or native encoding cannot represent its values.
     * @return string
     */
    public static function prettify($json, bool $lossless = false) : string
    {
        if (!is_string($json)) {
            return self::encodeJson($json, true) ?? 'null';
        }
        $decoded = json_decode($json);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new DataTypeCastingError('Cannot prettify invalid JSON: ' . json_last_error_msg());
        }
        if (!$lossless) {
            return self::encodeJson($decoded, true) ?? 'null';
        }

        $formatted = '';
        $depth = 0;
        $inString = false;
        $escaped = false;
        $previous = '';
        $length = strlen($json);
        for ($i = 0; $i < $length; $i++) {
            $char = $json[$i];
            if ($inString) {
                $formatted .= $char;
                if ($escaped) {
                    $escaped = false;
                } elseif ($char === '\\') {
                    $escaped = true;
                } elseif ($char === '"') {
                    $inString = false;
                }
                continue;
            }
            if (str_contains(" \t\r\n", $char)) {
                continue;
            }
            switch ($char) {
                case '"':
                    $inString = true;
                    $formatted .= $char;
                    break;
                case '{':
                case '[':
                    $formatted .= $char;
                    $depth++;
                    $i += strspn($json, " \t\r\n", $i + 1);
                    if ($json[$i + 1] !== '}' && $json[$i + 1] !== ']') {
                        $formatted .= "\n" . str_repeat('    ', $depth);
                    }
                    break;
                case '}':
                case ']':
                    $depth--;
                    if ($previous !== '{' && $previous !== '[') {
                        $formatted .= "\n" . str_repeat('    ', $depth);
                    }
                    $formatted .= $char;
                    break;
                case ',':
                    $formatted .= ",\n" . str_repeat('    ', $depth);
                    break;
                case ':':
                    $formatted .= ': ';
                    break;
                default:
                    $formatted .= $char;
            }
            $previous = $char;
        }
        return $formatted;
    }

    /**
     * Validate json against a specified json schema.
     *
     * @param string|array|object  $json
     * @param string|array|\StdClass $schemaJson
     * @return bool
     */
    public static function validateJsonSchema(mixed $json, mixed $schemaJson) : bool
    {
        $validator = (new Validator());
        $json = is_string($json) ? json_decode($json) : $json;
        $schemaJson = is_string($schemaJson) ? json_decode($schemaJson) : $schemaJson;
        $validator->validate($json, $schemaJson);

        $errors = $validator->getErrors();
        if (count($errors) > 0) {
            throw new JsonSchemaValidationError(
                $errors,
                'JSON does not match schema: found ' . count($errors) . ' errors',
                null,
                null,
                $json);
        }
        
        return $validator->isValid();
    }

    /**
     * Convert a given metamodel data type to a JSON schema type
     * 
     * @link https://cswr.github.io/JsonSchema/spec/basic_types/
     *
     * @param DataTypeInterface $dataType
     * @return array|string[]
     */
    public static function convertDataTypeToJsonSchemaType(DataTypeInterface $dataType) : array
    {
        switch (true) {
            case $dataType instanceof IntegerDataType:
                return ['type' => 'integer'];
            case ($dataType instanceof NumberDataType) && $dataType->getBase() === 10:
                return ['type' => 'number'];
            case $dataType instanceof BooleanDataType:
                return ['type' => 'boolean'];
            case $dataType instanceof ArrayDataType:
                return ['type' => 'array'];
            case $dataType instanceof EnumDataTypeInterface:
                return ['type' => 'string', 'enum' => $dataType->getValues()];
            case $dataType instanceof TimeDataType:
                return ['type' => 'string', 'format' => 'time'];
            case $dataType instanceof DateTimeDataType:
                return ['type' => 'string', 'format' => 'datetime'];
            case $dataType instanceof DateDataType:
                return ['type' => 'string', 'format' => 'date'];
            case $dataType instanceof BinaryDataType:
                if ($dataType->getEncoding() == 'base64') {
                    return ['type' => 'string', 'format' => 'byte'];
                } else {
                    return ['type' => 'string', 'format' => 'binary'];
                }
            case $dataType instanceof StringDataType:
            case $dataType instanceof SemanticVersionDataType:
                return ['type' => 'string'];
            case $dataType instanceof HexadecimalNumberDataType:
                return ['type' => 'string'];
            default:
                throw new InvalidArgumentException('Datatype: ' . $dataType->getAlias() . ' not recognized.');
        }
    }

    /**
     * Sanitize a string for JsonPath by replacing all reserved characters `[$@.\[\]*,?]` with the character you
     * provided.
     * 
     * @param string $string
     * @param string $replacement
     * @return string
     */
    public static function sanitizeForJsonPath(string $string, string $replacement = '_') : string
    {
        return preg_replace('/[\\\\\/$@.\[\]*,?]/', $replacement, $string);
    }

    /**
     * Escapes a value to be used in a JSON object or array - optionally surrounding it with quotes if needed
     * 
     * @param $val
     * @param bool $enquote
     * @return string
     */
    public static function escapeJsonValue($val, bool $enquote = false) : string
    {
        $enc = json_encode($val, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($enquote === false && mb_substr($enc, 0, 1) === '"' && mb_substr($enc, -1) === '"') {
            $enc = substr($enc, 1, -1);
        }
        return $enc;
    }

    /**
     * {@inheritDoc}
     * @see CodeDataType::getLanguage()
     */
    public function getLanguage(): ?string
    {
        return parent::getLanguage() ?? 'json';
    }
}