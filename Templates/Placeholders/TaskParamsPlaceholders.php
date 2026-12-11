<?php
namespace exface\Core\Templates\Placeholders;

use exface\Core\CommonLogic\TemplateRenderer\AbstractPlaceholderResolver;
use exface\Core\Facades\AbstractAjaxFacade\AbstractAjaxFacade;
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
            // TODO check if we can access JSON data directly without this case-when. 
            // Detect if a parameters is a JSON string or an array? What is it acutally?
            switch (true) {
                case $phStripped === '':
                    $val = $this->task->exportUxonObject()->toJson();
                    break;
                case $phStripped === AbstractAjaxFacade::REQUEST_PARAM_PREFILL_DATA:
                    if ($this->task->hasPrefillData()) {
                        $val = $this->task->getPrefillData()->exportUxonObject()->toJson();
                    } else {
                        $val = null;
                    }
                    break;
                case $phStripped === AbstractAjaxFacade::REQUEST_PARAM_INPUT_DATA:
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
            $vals[$placeholder] = $this->sanitizeValue($val);
        }
        return $vals;
    }
}