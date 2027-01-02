<?php
namespace exface\Core\Interfaces;

use exface\Core\CommonLogic\UxonObject;

/**
 * Interface for classes, that can be represented as UXON objects.
 * 
 * Every entity, that should be configurable via UXON must implement this interface!
 * 
 * @author Andrej Kabachnik
 *
 */
interface iCanBeConvertedToUxon extends UxonPrototypeInterface
{

    /**
     * Returns the UXON representation of the business object.
     * If the UXON is imported back via import_uxon_object(), it should
     * result in the same business object.
     *
     * @return UxonObject
     */
    public function exportUxonObject();

    /**
     * Sets properties of this business object according to the UXON description.
     *
     * @return void
     */
    public function importUxonObject(UxonObject $uxon);
}