<?php
namespace exface\Core\Interfaces;

use exface\Core\CommonLogic\UxonObject;
use exface\Core\Interfaces\Facades\MarkdownPrinterInterface;
use exface\Core\Interfaces\Model\MetaObjectInterface;
use exface\Core\Interfaces\Model\UiPageInterface;

interface UxonSchemaInterface extends WorkbenchDependantInterface
{   
    /**
     * Returns the name of the schema: widget, action, datatype, etc. or `generic` for the generic UxonSchema.
     * 
     * If a custom schema class is used (e.g. a derivative of UxonSchema), this method will return the qualified
     * PHP class name. 
     * 
     * @return string
     */
    public static function getSchemaName() : string;

    /**
     * Creates the documentation printer for a prototype, delegating to its specialized schema when needed.
     *
     * @param string $prototypeClassOrFilepath PHP class or vendor-relative PHP file path.
     * @param int $headingLevel
     * @return MarkdownPrinterInterface
     */
    public function getPrototypeDocsPrinter(string $prototypeClassOrFilepath, int $headingLevel = 1) : MarkdownPrinterInterface;
    
    /**
     * 
     * @param UxonObject $uxon
     * @param array $path
     * @param string $search
     * @param string $rootPrototypeClass
     * @return string|NULL
     */
    public function getUxonType(UxonObject $uxon, array $path, string $rootPrototypeClass = null) : ?string;
    
    /**
     * Returns the prototype class for a given path.
     *
     * @param UxonObject $uxon
     * @param array $path
     * @param string|NULL $rootPrototypeClass
     * @return string
     */
    public function getPrototypeClass(UxonObject $uxon, array $path, string $rootPrototypeClass = null) : string;

    /**
     * Creates a mock object from a given UXON for validation purposes.
     * 
     * NOTE: This method does not handle any exceptions.
     * 
     * @param UxonObject           $uxon
     * @param string|null          $prototype
     * @param UiPageInterface|null $page
     * @param mixed|null           $parent
     * @return mixed
     */
    public function createValidationObject(
        UxonObject $uxon, 
        string $prototype = null,
        UiPageInterface $page = null,
        mixed $parent = null
    ) : mixed;
    
    /**
     * Returns the value of an inheritable property from the point of view of the end of the given path.
     *
     * This is usefull for common properties like `object_alias`, that get inherited from the parent
     * prototype automatically, but can be specified explicitly by the user.
     *
     * @param UxonObject $uxon
     * @param array $path
     * @param string $propertyName
     * @param string $rootValue
     * @param string|NULL $prototypeClass
     * @return mixed
     */
    public function getPropertyValueRecursive(UxonObject $uxon, array $path, string $propertyName, string $rootValue = '', string $prototypeClass = null);
    
    /**
     * Returns an array with names of all properties of a given prototype class.
     * 
     * @param string $prototypeClass
     * @param \exface\Core\CommonLogic\UxonObject $uxon
     * @param array $path
     * @return string[]
     */
    public function getProperties(string $prototypeClass, UxonObject $uxon, array $path) : array;
    
    /**
     * 
     * @param string $prototypeClass
     * @param \exface\Core\CommonLogic\UxonObject $uxon
     * @param array $path
     * @return string[]
     */
    public function getPropertiesTemplates(string $prototypeClass, UxonObject $uxon, array $path) : array;
    
    /**
     * 
     * @param string $annotation
     * @param mixed $value
     * @param string|NULL $prototypeClass
     * @return string[]
     */
    public function getPropertiesByAnnotation(string $annotation, $value, string $prototypeClass = null) : array;
    
    /**
     * Returns an array of UXON types valid for the given prototype class property.
     *
     * The result is an array, because a property may accept multiple types
     * (separated by a pipe (|) in the UXON annotations). The array elements
     * have the same order, as the types in the annotation.
     *
     * @param string $prototypeClass
     * @param string $property
     * @return string[]
     */
    public function getPropertyTypes(string $prototypeClass, string $property) : array;
    
    /**
     * Returns an array of valid values for properties with fixed values (or an empty array for non-enum properties).
     *
     * @param UxonObject $uxon
     * @param array $path
     * @param string $search
     * @return string[]
     */
    public function getValidValues(UxonObject $uxon, array $path, string $search = null, string $rootPrototypeClass = null, MetaObjectInterface $rootObject = null) : array;
    
    /**
     * Returns the meta object for the prototype at the end of the path.
     *
     * @param UxonObject $uxon
     * @param array $path
     * @param MetaObjectInterface $rootObject
     * @return MetaObjectInterface
     */
    public function getMetaObject(UxonObject $uxon, array $path, MetaObjectInterface $rootObject = null) : MetaObjectInterface;
    
    /**
     * Returns TRUE if this schema was instantiated as part of another one (it's parent schema)
     *
     * @return bool
     */
    public function hasParentSchema();
    
    /**
     * Returns the parent schema (if exists).
     *
     * @return UxonSchemaInterface
     */
    public function getParentSchema() : UxonSchemaInterface;
    
    /**
     * Returns an array with preset data for this schema.
     * 
     * Each element of the array must have the following structure:
     * [
     *  DESCRIPTION: ""
     *  MODIFIED_ON: ""
     *  NAME: "" // Required!!!
     *  PROTOTYPE: ""
     *  UID: "" // Required!
     *  UXON: "{}"
     *  WRAP_FLAG: "0"
     *  WRAP_PATH: ""
     * ]
     * 
     * @param UxonObject $uxon
     * @param array $path
     * @param string $rootPrototypeClass
     * @return array
     */
    public function getPresets(UxonObject $uxon, array $path, string $rootPrototypeClass = null) : array;
    
    /**
     * Returns the documentation of the prototype at the end of the path for the property overview of the UXON editor.
     * 
     * The result must have the following structure:
     * [
     *  alias: "" // Short name of the prototype
     *  prototype: "" // Prototype class
     *  prototype_schema: "" // Name of the schema (see getSchemaName())
     *  properties: [] // Rows with PROPERTY, TYPE, TEMPLATE, DEFAULT, TITLE, REQUIRED and DESCRIPTION
     *  title: ""
     *  description: "" // HTML
     * ]
     * 
     * Properties, that are not meant to be edited by designers, must not be included.
     * 
     * @param UxonObject $uxon
     * @param array $path
     * @param string $rootPrototypeClass
     * @return array
     */
    public function getPrototypeDetails(UxonObject $uxon, array $path, string $rootPrototypeClass = null) : array;
}