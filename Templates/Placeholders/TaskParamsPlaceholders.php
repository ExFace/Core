<?php
namespace exface\Core\Templates\Placeholders;

use exface\Core\CommonLogic\TemplateRenderer\AbstractPlaceholderResolver;
use exface\Core\DataTypes\StringDataType;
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
    
    const DEFAULT_PREFIX = '~task:';
    
    private TaskInterface $task;
    
    /**
     * 
     * @param FacadeInterface $task
     * @param string $prefix
     */
    public function __construct(TaskInterface $task, string $prefix = self::DEFAULT_PREFIX)
    {
        $this->setPrefix($prefix);
        $this->task = $task;
    }
    
    /**
     * Returns the task parameter name if the given string consists of exactly one task placeholder
     * 
     * Placeholders are found the same way, the template renderers do it - see `StringDataType::findPlaceholders()`.
     * Leading and trailing whitespace is ignored. 
     * 
     * Examples with the default prefix:
     * 
     * - `[#~task:prefill#]` -> `prefill`
     * - ` [#~task:data#] ` -> `data`
     * - `[#~config:foo#]`, `text [#~task:data#]`, `[#~task:a#][#~task:b#]` -> NULL
     * 
     * @param string|null $value
     * @param string $prefix
     * @return string|null
     */
    public static function findTaskParamInPlaceholder(?string $value, string $prefix = self::DEFAULT_PREFIX) : ?string
    {
        $value = trim($value ?? '');
        $placeholders = StringDataType::findPlaceholders($value);
        if (count($placeholders) !== 1) {
            return null;
        }
        $placeholder = $placeholders[0];
        if ($value !== '[#' . $placeholder . '#]' || ! StringDataType::startsWith($placeholder, $prefix)) {
            return null;
        }
        return substr($placeholder, strlen($prefix));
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
            $vals[$placeholder] = $val === null ? null : $this->sanitizeValue($val);
        }
        return $vals;
    }
}