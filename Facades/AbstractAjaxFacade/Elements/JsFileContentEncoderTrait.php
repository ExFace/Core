<?php
namespace exface\Core\Facades\AbstractAjaxFacade\Elements;

use exface\Core\Interfaces\DataTypes\DataTypeInterface;
use exface\Core\DataTypes\BinaryDataType;
use exface\Core\DataTypes\HexadecimalNumberDataType;

/**
 * Encodes browser file contents according to the receiving attribute's data type.
 */
trait JsFileContentEncoderTrait
{
    /**
     * Builds an expression encoding a binary string, using a data URL for non-binary data types.
     *
     * @param DataTypeInterface $contentDataType
     * @param string $fileContentJs
     * @param string $mimeTypeJs
     * @return string
     */
    protected function buildJsFileContentEncoder(DataTypeInterface $contentDataType, string $fileContentJs, string $mimeTypeJs) : string
    {
        switch (true) {
            case $contentDataType instanceof BinaryDataType && $contentDataType->getEncoding() === BinaryDataType::ENCODING_BASE64:
                return "btoa($fileContentJs)";
            case $contentDataType instanceof BinaryDataType && $contentDataType->getEncoding() === BinaryDataType::ENCODING_BINARY:
                return $fileContentJs;
            case $contentDataType instanceof BinaryDataType && $contentDataType->getEncoding() === BinaryDataType::ENCODING_HEX:
                $prefix0x = HexadecimalNumberDataType::HEX_PREFIX;
                return <<<JS
                
                    function (s){
                        var v,i, f = 0, a = [];
                        s += '';
                        f = s.length;
                        
                        for (i = 0; i<f; i++) {
                            a[i] = s.charCodeAt(i).toString(16).replace(/^([\da-f])$/,"0$1");
                        }
                        
                        return '{$prefix0x}' + a.join('');
                    }($fileContentJs)
JS;
        }
        return "'data:' + {$mimeTypeJs} + ';base64,' + btoa({$fileContentJs})";
    }
}
