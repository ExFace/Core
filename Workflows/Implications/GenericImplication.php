<?php
namespace exface\Core\Workflows\Implications;

use exface\Core\CommonLogic\Traits\ICanBeConvertedToUxonTrait;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\Exceptions\Workflows\NodeGraphValidationError;
use exface\Core\Interfaces\Workflows\GraphImplicationInterface;
use exface\Core\Interfaces\Workflows\GraphNodeInterface;

/**
 * A simple implication of a node: a small circle with an icon next to the node, that explains something the node causes.
 * 
 * Use this implication in node prototypes, that do not need special implication logic. Implications are created
 * by the code of the node prototype from its configuration - they are not meant to be configured via UXON. 
 * For fully configurable implications use the `SketchImplication`.
 * 
 * Each implication has an `alias`, that must be unique within its node. The `name` and `description` are shown
 * in the tooltip, the `icon` inside the circle.
 * 
 * @author Andrej Kabachnik
 *
 */
class GenericImplication implements GraphImplicationInterface
{
    use ICanBeConvertedToUxonTrait;
    
    private GraphNodeInterface $node;
    
    private ?string $alias = null;
    
    private ?string $name = null;
    
    private ?string $description = null;
    
    private ?string $icon = null;
    
    private ?string $iconSet = null;
    
    private ?string $color = null;
    
    /**
     * 
     * @param GraphNodeInterface $node
     * @param UxonObject $uxon
     */
    public function __construct(GraphNodeInterface $node, UxonObject $uxon)
    {
        $this->node = $node;
        $this->importUxonObject($uxon);
        if ($this->alias === null || $this->alias === '') {
            throw new NodeGraphValidationError($node->getGraph(), $node->getWorkbench()->getCoreApp()->getTranslator()->translate('WORKFLOWS.ERROR.IMPLICATION_WITHOUT_ALIAS', [
                '%node%' => $node->getName()
            ]));
        }
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphImplicationInterface::getNode()
     */
    public function getNode() : GraphNodeInterface
    {
        return $this->node;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphImplicationInterface::getAlias()
     */
    public function getAlias() : string
    {
        return $this->alias;
    }
    
    /**
     * Sets the identifier of the implication - unique within its node
     * 
     * @param string $value
     * @return GenericImplication
     */
    protected function setAlias(string $value) : GenericImplication
    {
        $this->alias = $value;
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphImplicationInterface::getName()
     */
    public function getName() : string
    {
        return $this->name ?? $this->alias;
    }
    
    /**
     * Sets the human-readable name shown in the tooltip - defaults to the alias
     * 
     * @param string $value
     * @return GenericImplication
     */
    protected function setName(string $value) : GenericImplication
    {
        $this->name = ($value === '' ? null : $value);
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphImplicationInterface::getDescription()
     */
    public function getDescription() : ?string
    {
        return $this->description;
    }
    
    /**
     * Sets the details shown in the tooltip
     * 
     * @param string $value
     * @return GenericImplication
     */
    protected function setDescription(string $value) : GenericImplication
    {
        $this->description = ($value === '' ? null : $value);
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphImplicationInterface::getIcon()
     */
    public function getIcon() : ?string
    {
        return $this->icon;
    }
    
    /**
     * Sets the icon shown inside the circle
     * 
     * @param string $value
     * @return GenericImplication
     */
    protected function setIcon(string $value) : GenericImplication
    {
        $this->icon = ($value === '' ? null : $value);
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphImplicationInterface::getIconSet()
     */
    public function getIconSet() : ?string
    {
        return $this->iconSet;
    }
    
    /**
     * Sets the icon set of the `icon` if it is not from the default icon set
     * 
     * @param string $value
     * @return GenericImplication
     */
    protected function setIconSet(string $value) : GenericImplication
    {
        $this->iconSet = ($value === '' ? null : $value);
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphImplicationInterface::getColor()
     */
    public function getColor() : ?string
    {
        return $this->color;
    }
    
    /**
     * Sets the color of the icon
     * 
     * @param string $value
     * @return GenericImplication
     */
    protected function setColor(string $value) : GenericImplication
    {
        $this->color = ($value === '' ? null : $value);
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\iCanBeConvertedToUxon::exportUxonObject()
     */
    public function exportUxonObject()
    {
        $uxon = new UxonObject([
            'alias' => $this->getAlias()
        ]);
        foreach (['name' => $this->name, 'description' => $this->description, 'icon' => $this->icon, 'icon_set' => $this->iconSet, 'color' => $this->color] as $prop => $value) {
            if ($value !== null) {
                $uxon->setProperty($prop, $value);
            }
        }
        return $uxon;
    }
}
