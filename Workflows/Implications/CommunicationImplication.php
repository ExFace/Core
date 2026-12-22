<?php
namespace exface\Core\Workflows\Implications;

use exface\Core\CommonLogic\UxonObject;
use exface\Core\Interfaces\Workflows\GraphNodeInterface;

/**
 * Shows a message (e.g. an email or an in-app notification), that a node sends - e.g. when a state is reached.
 * 
 * The tooltip shows the template, the channel and all recipients of the message. The message itself is
 * configured in the node - edit the node to change it.
 * 
 * This implication is created by node prototypes from the message configuration (see `fromMessageUxon()`) - 
 * it is not configurable via UXON directly.
 * 
 * @author Andrej Kabachnik
 *
 */
class CommunicationImplication extends GenericImplication
{
    const ICON_DEFAULT = 'envelope';
    
    /**
     * Creates an implication describing the given message UXON (see `AbstractMessage`)
     * 
     * @param GraphNodeInterface $node
     * @param string $alias
     * @param UxonObject $messageUxon
     * @return CommunicationImplication
     */
    public static function fromMessageUxon(GraphNodeInterface $node, string $alias, UxonObject $messageUxon) : CommunicationImplication
    {
        $translator = $node->getWorkbench()->getCoreApp()->getTranslator();
        $template = $messageUxon->getProperty('template');
        $channel = $messageUxon->getProperty('channel');
        $lines = [];
        if (is_string($template) && $template !== '') {
            $lines[] = $translator->translate('WORKFLOWS.IMPLICATION.TEMPLATE') . ': ' . $template;
        }
        if (is_string($channel) && $channel !== '') {
            $lines[] = $translator->translate('WORKFLOWS.IMPLICATION.CHANNEL') . ': ' . $channel;
        }
        $recipients = [];
        foreach (['recipients', 'recipient_roles', 'recipient_users'] as $prop) {
            $value = $messageUxon->getProperty($prop);
            switch (true) {
                case $value instanceof UxonObject:
                    foreach ($value->toArray() as $recipient) {
                        if (is_scalar($recipient)) {
                            $recipients[] = (string) $recipient;
                        }
                    }
                    break;
                case is_string($value) && $value !== '':
                    $recipients[] = $value;
                    break;
            }
        }
        if (! empty($recipients)) {
            $lines[] = $translator->translate('WORKFLOWS.IMPLICATION.RECIPIENTS') . ': ' . implode(', ', $recipients);
        }
        $uxon = new UxonObject([
            'alias' => $alias,
            'name' => $translator->translate('WORKFLOWS.IMPLICATION.NOTIFICATION'),
            'icon' => self::ICON_DEFAULT
        ]);
        if (! empty($lines)) {
            $uxon->setProperty('description', implode("\n", $lines));
        }
        return new self($node, $uxon);
    }
}
