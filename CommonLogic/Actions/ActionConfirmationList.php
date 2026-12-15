<?php
namespace exface\Core\CommonLogic\Actions;

use exface\Core\CommonLogic\EntityList;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\DataTypes\MessageTypeDataType;
use exface\Core\Factories\WidgetFactory;
use exface\Core\Interfaces\Actions\ActionConfirmationListInterface;
use exface\Core\Interfaces\Actions\ActionInterface;
use exface\Core\Interfaces\DataSheets\DataCheckInterface;
use exface\Core\Interfaces\WidgetInterface;
use exface\Core\Interfaces\Widgets\ConfirmationWidgetInterface;

/**
 *
 * @author Andrej Kabachnik
 *        
 * @method \exface\Core\Interfaces\Widgets\ConfirmationWidgetInterface get()
 * @method \exface\Core\Interfaces\Widgets\ConfirmationWidgetInterface getFirst()
 * @method \exface\Core\Interfaces\Actions\ActionConfirmationListInterface|\exface\Core\Interfaces\Widgets\ConfirmationWidgetInterface|DataCheckInterface[] getIterator()
 *        
 */
class ActionConfirmationList extends EntityList implements ActionConfirmationListInterface
{
    private $disableAll = false;

    private $disableForUnsavedChanges = true;

    private $disableForAction = false;
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Actions\ActionDataCheckListInterface::getAction()
     */
    public function getAction() : ActionInterface
    {
        return $this->getParent();
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Actions\ActionDataCheckListInterface::disableAll()
     */
    public function disableAll(bool $trueOrFalse): ActionConfirmationListInterface
    {
        $this->disableAll = $trueOrFalse;
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Actions\ActionDataCheckListInterface::disableConfirmationsForUnsavedChanges()
     */
    public function disableConfirmationsForUnsavedChanges(bool $trueOrFalse): ActionConfirmationListInterface
    {
        $this->disableForUnsavedChanges = $trueOrFalse;
        foreach ($this->getConfirmationsForUnsavedChanges() as $conf) {
            $conf->setDisabled($trueOrFalse);
        }
        return $this;
    }
    
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Actions\ActionDataCheckListInterface::disableConfirmationsForAction()
     */
    public function disableConfirmationsForAction(bool $trueOrFalse): ActionConfirmationListInterface
    {
        $this->disableForAction = $trueOrFalse;
        foreach ($this->getConfirmationsForAction() as $conf) {
            $conf->setDisabled($trueOrFalse);
        }
        return $this;
    }

    /**
     * 
     * @return bool
     */
    public function isDisabled() : bool
    {
        return $this->disableAll;
    }

    /**
     * 
     * @return bool
     */
    public function isDisabledForUnsavedChanges() : bool
    {
        return $this->disableForUnsavedChanges;
    }

    /**
     * 
     * @return bool
     */
    public function isDisabledForAction() : bool
    {
        return $this->disableForAction;
    }

    /**
     * Make the action ask for confirmation when its button is pressed
     * 
     * @uxon-property confirmation_for_action
     * @uxon-type \exface\Core\Widgets\ConfirmationMessage|boolean|string
     * @uxon-template {"widget_type": "ConfirmationMessage", "text": ""}
     * 
     * @see \exface\Core\Interfaces\Actions\ActionConfirmationListInterface::addFromUxon()
     */
    public function addFromUxon(UxonObject $uxon) : ActionConfirmationListInterface
    {
        $this->add($this->createConfirmation($uxon));
        return $this;
    }

    /**
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Actions\ActionDataCheckListInterface::getConfirmationsForAction()
     */
    public function getConfirmationsForAction() : self
    {
        return $this->filter(function(ConfirmationWidgetInterface $widget){
            return $widget->getDisabledIfNoChanges() === false;
        });
    }

    /**
     * Returns the confirmations to show if the action is performed with unsaved changes
     * 
     * The returned list is a filtered view: it shares the confirmation widgets with this list, but
     * reading it never changes their configuration (in particular, it does not disable them).
     * 
     * If the action enabled the unsaved changes warning (e.g. `GoBack` does so by default), but
     * no such confirmation was configured explicitly, the default warning is created lazily on
     * the first read. It is registered in this list, so every further read returns the same
     * widget instead of creating another one. The default is added at the END of this list, so it
     * comes after confirmations for the action itself. This does not matter for facades: they ask
     * for the unsaved changes confirmations and the action confirmations separately. Custom
     * confirmations configured later via `confirmation_for_unsaved_changes` are prepended to the
     * list, so they stay in front of the default.
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Actions\ActionDataCheckListInterface::getConfirmationsForUnsavedChanges()
     */
    public function getConfirmationsForUnsavedChanges() : self
    {
        $list = new static($this->getWorkbench(), $this->getParent());
        foreach ($this as $confirmation) {
            if ($this->isForUnsavedChanges($confirmation)) {
                // append() instead of add() or filter(): add() would disable the shared widgets
                // because the new list starts with its own default flags
                $list->append($confirmation);
            }
        }
        // Create the default warning only if
        // - there is no confirmation for unsaved changes yet - otherwise we would add a duplicate
        //   every time this method is called
        // - the warning was not turned off - e.g. by `confirmation_for_unsaved_changes: false`
        if ($list->isEmpty() && ! $this->isDisabledForUnsavedChanges()) {
            $conf = $this->createConfirmationForUnsavedChanges();
            // Register the default in this list to make later reads return the same widget. It
            // goes to the end of the list: its position only matters relative to other unsaved
            // changes confirmations and there are none at this point.
            $this->add($conf);
            $list->append($conf);
        }
        return $list;
    }

    /**
     * 
     * @param \exface\Core\CommonLogic\UxonObject|null $uxon
     * @return WidgetInterface
     */
    public function createConfirmationForUnsavedChanges(UxonObject $uxon = null) : ConfirmationWidgetInterface
    {
        $translator = $this->getWorkbench()->getCoreApp()->getTranslator();
        if ($uxon === null || ! $uxon->hasProperty('widget_type')) {
            $default = new UxonObject([
                'widget_type' => 'ConfirmationMessage',
                'caption' => $translator->translate('MESSAGE.DISCARD_CHANGES.TITLE'),
                'text' => $translator->translate('MESSAGE.DISCARD_CHANGES.TEXT'),
                'type' => MessageTypeDataType::QUESTION,
                'disabled_if_no_changes' => true,
                'button_continue' => [
                    'caption' => $translator->translate('MESSAGE.DISCARD_CHANGES.CONTINUE')
                ],
                'button_cancel' => [
                    'caption' => $translator->translate('MESSAGE.DISCARD_CHANGES.CANCEL')
                ]
            ]);   
            if ($uxon !== null) {
                $uxon = $default->extend($uxon);
            } else {
                $uxon = $default;
            }
        }
        return $this->createConfirmation($uxon);
    }

    /**
     * 
     * @param \exface\Core\CommonLogic\UxonObject $uxon
     * @return WidgetInterface
     */
    public function createConfirmation(UxonObject $uxon) : ConfirmationWidgetInterface
    {
        $confirmation = WidgetFactory::createFromUxonInParent($this->getAction()->getWidgetDefinedIn(), $uxon, 'ConfirmationMessage');
        $confirmation->setAction($this->getAction());
        return $confirmation;
    }

    /**
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Actions\ActionDataCheckListInterface::isPossible()
     */
    public function isPossible() : bool
    {
        return $this->getAction()->isDefinedInWidget();
    }

    /**
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\EntityList::add()
     */
    public function add($entity, $key = null) 
    {
        parent::add($entity, $key);
        if ($this->isDisabled()) {
            $entity->setDisabled(true);
        }
        if ($this->isDisabledForAction() && ! $this->isForUnsavedChanges($entity)) {
            $entity->setDisabled(true);
        }
        if ($this->isDisabledForUnsavedChanges() && $this->isForUnsavedChanges($entity)) {
            $entity->setDisabled(true);
        }
        return $this;
    }

    protected function isForUnsavedChanges(ConfirmationWidgetInterface $confirmation) : bool
    {
        return $confirmation->getDisabledIfNoChanges() === true;
    }
}