<?php
namespace exface\Core\Templates\Placeholders;

use exface\Core\CommonLogic\TemplateRenderer\AbstractPlaceholderResolver;
use exface\Core\Interfaces\Facades\FacadeInterface;
use exface\Core\Interfaces\Tasks\TaskInterface;
use exface\Core\CommonLogic\TemplateRenderer\Traits\SanitizedPlaceholderTrait;

/**
 * Resolves placeholders parameters of tasks: `~task:param_name`.
 * 
 * @author Andrej Kabachnik
 */
class TaskParamsPlaceholders extends AbstractPlaceholderResolver
{    
    use SanitizedPlaceholderTrait;
    
    private TaskInterface $task;
    
    /**
     * 
     * @param FacadeInterface $task
     * @param string $prefix
     */
    public function __construct(TaskInterface $task, string $prefix = '~task:')
    {
        $this->setPrefix($prefix);
        $this->task = $task;
    }

    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\TemplateRenderers\PlaceholderResolverInterface::resolve()
     */
    public function resolve(array $placeholders) : array
    {     
        $vals = [];
        foreach ($this->filterPlaceholders($placeholders) as $placeholder) {
            $phStripped = $this->stripPrefix($placeholder);
            // The special placeholders (empty, prefill, data, input) are not task parameters, but the
            // task itself or its data sheets, which can only be accessed via exportUxonObject().
            // Regular parameters are read as-is: they can be scalars (e.g. CLI options) or arrays
            // (e.g. from the UXON property `parameters`). Arrays are converted to JSON only if
            // sanitizing as UXON is enabled - custom sanitizers receive the raw value.
            switch (true) {
                case $phStripped === '':
                    $val = $this->task->exportUxonObject()->toJson();
                    break;
                case $phStripped === 'prefill':
                    if ($this->task->hasPrefillData()) {
                        $val = $this->task->getPrefillData()->exportUxonObject()->toJson();
                    } else {
                        $val = null;
                    }
                    break;
                case $phStripped === 'data':
                case $phStripped === 'input':
                    if ($this->task->hasInputData()) {
                        $val = $this->task->getInputData()->exportUxonObject()->toJson();
                    } else {
                        $val = null;
                    }
                    break;
                default:
                    $val = $this->task->getParameter($phStripped);
            }
            $vals[$placeholder] = $val === null ? null : $this->sanitizeValue($val);
        }
        return $vals;
    }
}