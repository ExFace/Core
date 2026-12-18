<?php
namespace exface\Core\Interfaces\Workflows;

use exface\Core\CommonLogic\UxonObject;
use exface\Core\Interfaces\iCanBeConvertedToUxon;

/**
 * A group of node templates shown together in the node library of the NodeEditor
 * 
 * @author Andrej Kabachnik
 *
 */
interface NodeTemplateGroupInterface extends iCanBeConvertedToUxon
{
    /**
     * @return string
     */
    public function getGroupName() : string;
    
    /**
     * Returns the node templates of this group - each being a full or partial node UXON incl. `class`
     * 
     * @return UxonObject[]
     */
    public function getNodes() : array;
    
    /**
     * Returns TRUE if the templates in this group were created by users (and can be changed by them)
     * 
     * @return bool
     */
    public function isUserDefined() : bool;
}
