<?php
namespace exface\Core\Interfaces\Actions;

use exface\Core\Exceptions\Actions\ActionConfigurationError;
use exface\Core\Exceptions\Widgets\WidgetConfigurationError;
use exface\Core\Interfaces\WidgetInterface;

/**
 * Interface for actions, that replace all data matching the filters of their input data.
 * 
 * Rows of the input data are created or updated. Rows matching the filters, that are not part of
 * the input data, are deleted. Facades must therefore send the current filters of the widget along
 * with all rows - see `exface\Core\Actions\ReplaceData`.
 */
interface iReplaceData extends iModifyData
{
    /**
     * Throws a configuration error if the given widget cannot be used as the input of this action.
     * 
     * Replacing deletes every row matching the filters, that is not part of the input data. This is only safe
     * if the widget always shows all of these rows and passes all of its rows to the action. Facades should call 
     * this method when rendering a trigger button to give app designers early feedback. The action itself calls
     * it every time it is performed from a widget.
     * 
     * @param WidgetInterface $inputWidget
     * @param string|null $inputRowsMode value of `input_rows` of the trigger button
     * 
     * @throws WidgetConfigurationError if the widget or the `input_rows` mode of the button is not supported
     * @throws ActionConfigurationError if the action itself is not configured correctly
     * @return void
     */
    public function validateInputWidget(WidgetInterface $inputWidget, ?string $inputRowsMode = null) : void;
}
