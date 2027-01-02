<?php
namespace exface\Core\Facades\AbstractAjaxFacade\Elements;

use exface\Core\Widgets\Image;
use exface\Core\Facades\AbstractAjaxFacade\Interfaces\JsValueDecoratingInterface;

/**
 *
 * @method Image getWidget()
 *        
 * @author Andrej Kabachnik
 *        
 */
trait HtmlImageTrait
{
    use JqueryAlignmentTrait;
    
    /**
     * Returns the <img> HTML tag with the given source.
     * 
     * @param string $src
     * @return string
     */
    protected function buildHtmlImage($src)
    {
        $style = '';
        if (! $this->getWidget()->getWidth()->isUndefined()) {
            $style .= 'width:' . $this->getWidth() . '; ';
        }
        if (! $this->getWidget()->getHeight()->isUndefined()) {
            $style .= 'height: ' . $this->getHeight() . '; ';
        }
        
        switch ($this->getWidget()->getAlign()) {
            case EXF_ALIGN_CENTER:
                $style .= 'margin-left: auto; margin-right: auto; display: block;';
                break;
            case EXF_ALIGN_RIGHT:
                $style .= 'float: right';
        }
        
        $output = '<img src="' . $src . '" class="' . $this->buildCssElementClass() . '" style="' . $style . '" id="' . $this->getId() . '" alt="" title=' . $this->escapeString($this->getWidget()->getHint(), true, true) . '/>';
        return $output;
    }
    
    /**
     * {@inheritdoc}
     *
     * Serialize the HTML template before inserting the runtime source so multiline
     * hints and other HTML attributes remain valid JavaScript strings.
     *
     * @see JsValueDecoratingInterface::buildJsValueDecorator
     */
    public function buildJsValueDecorator($value_js)
    {
        $templateJs = $this->escapeString($this->buildHtmlImage('exfph-src'), true, false);
        if ($base = $this->getWidget()->getBaseUrl()) {
            $baseJs = $this->escapeString($base, true, false);
            $value_js = "({$value_js} ? {$baseJs} : '') + {$value_js}";
        }
        
        if ($this->getWidget()->getUseProxy()) {
            $proxyUrlJs = $this->escapeString($this->getWidget()->buildProxyUrl('xxurixx'), true, false);
            return <<<JS
function() {
    var url = encodeURI({$value_js});
    var proxyUrl = {$proxyUrlJs};
    proxyUrl = proxyUrl.replace("xxurixx", url);
    return {$templateJs}.replace('exfph-src', function() { return proxyUrl; });
}()

JS;
        }
        return <<<JS
{$templateJs}.replace('exfph-src', function() { return {$value_js}; })
JS;
    }
    
    /**
     * 
     * @param string $value_js
     * @return string
     */
    protected function buildJsImgSrcSetter(string $value_js) : string
    {
        if ($base = $this->getWidget()->getBaseUrl()) {
            $value_js = "({$value_js} ? '{$base}' : '') + {$value_js}";
        }
        return "$('#{$this->getId()}').attr('src', {$value_js})";
    }
    
    protected function buildJsImgSrcGetter() : string
    {
        return "$('#{$this->getId()}').attr('src')";
    }
}