<?php
namespace exface\Core\Formulas;

use exface\Core\CommonLogic\Model\Formula;
use exface\Core\DataTypes\BooleanDataType;
use exface\Core\DataTypes\PhpFilePathDataType;
use exface\Core\DataTypes\StringDataType;
use exface\Core\Factories\DataTypeFactory;

/**
 * Returns TRUE if the given PHP class implements the given interface or extends the given class
 * 
 * The first argument is a PHP class: either as a qualified class name or as a path to its PHP file 
 * relative to the `vendor` folder - e.g. the prototype of a behavior. The second argument is the
 * qualified name of the interface or class to check for. Use slashes instead of backslashes in the
 * class names to avoid escaping them. Unknown classes and files produce `false`.
 * 
 * Examples:
 * 
 * - `=IsA(BEHAVIOR, 'exface/Core/Interfaces/Workflows/NodeGraphImplementationInterface')` => `true` for behaviors,
 * that can be shown as a graph (e.g. `exface/core/Behaviors/StateMachineBehavior.php`)
 * - `=IsA('exface/Core/Actions/ShowDialog', 'exface/Core/Actions/ShowWidget')` => `true`
 * 
 * @author Andrej Kabachnik
 */
class IsA extends Formula
{
    /**
     * 
     * @param string|NULL $classOrPath
     * @param string|NULL $interfaceOrClass
     * @return bool
     */
    public function run($classOrPath = null, $interfaceOrClass = null) : bool
    {
        if ($classOrPath === null || $classOrPath === '' || $interfaceOrClass === null || $interfaceOrClass === '') {
            return false;
        }
        $classOrPath = trim((string) $classOrPath);
        try {
            if (StringDataType::endsWith($classOrPath, '.php', false)) {
                $class = PhpFilePathDataType::findClassInVendorFile($this->getWorkbench(), $classOrPath);
            } else {
                $class = str_replace('/', '\\', $classOrPath);
            }
        } catch (\Throwable $e) {
            return false;
        }
        if ($class === null || $class === '') {
            return false;
        }
        $class = ltrim($class, '\\');
        if (! class_exists($class) && ! interface_exists($class)) {
            return false;
        }
        // Accept slashes as namespace separators too - backslashes need escaping in many places
        $interfaceOrClass = str_replace('/', '\\', trim((string) $interfaceOrClass));
        return is_a($class, ltrim($interfaceOrClass, '\\'), true);
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\Model\Formula::getDataType()
     */
    public function getDataType()
    {
        return DataTypeFactory::createFromPrototype($this->getWorkbench(), BooleanDataType::class);
    }
}
