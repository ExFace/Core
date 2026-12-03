<?php
namespace exface\Core\Exceptions\DataSources;

use exface\Core\Interfaces\DataSources\DataConnectionInterface;
use exface\Core\Interfaces\DataSources\DataQueryInterface;
use exface\Core\Interfaces\Exceptions\DataConnectorExceptionInterface;
use exface\Core\Interfaces\Model\MetaObjectInterface;
use exface\Core\Interfaces\Model\MessageInterface;
use exface\Core\Interfaces\WorkbenchInterface;

/**
 * Exception thrown if a query fails due to a constraint violation within the data source.
 *
 * This exception will generate a user-friendly error message if some additional information is provided
 * to the constructor:
 * 
 * - $obj - the object, whose data storage caused the error
 * - $attributeValues - array with attribute aliases as keys and the respective erroneous values
 * 
 * @author Andrej Kabachnik
 *        
 */
class DataQueryConstraintError extends DataQueryFailedError implements DataConnectorExceptionInterface
{
    private DataConnectionInterface $connection;
    private ?MetaObjectInterface $obj;
    private ?array $keyValues;

    public function __construct(DataQueryInterface $query, DataConnectionInterface $connection, $message, $alias = null, $previous = null, ?MetaObjectInterface $obj = null, ?array $attributeValues = null)
    {
        $this->connection = $connection;
        $this->obj = $obj;
        $this->keyValues = $attributeValues;

        if ($obj && null !== $customMessage = $this->generateMessage($obj)) {
            $message = $customMessage;
            $this->setUseExceptionMessageAsTitle(true);
            $this->setLogLevel($this->getDefaultLogLevel());
        }

        parent::__construct($query, $message, $alias ?? $this->getDefaultAlias(), $previous);
    }

    /**
     * {@inheritDoc}
     * @see DataConnectorExceptionInterface::getConnector()
     */
    public function getConnector() : DataConnectionInterface
    {
        return $this->connection;
    }

    /**
     * {@inheritDoc}
     */
    public function getMessageModel(WorkbenchInterface $workbench) : MessageInterface
    {
        $previous = $this->getPrevious();
        if ($previous instanceof PostgreSqlError && null !== $message = $previous->getTriggerMessageModel($workbench)) {
            return $message;
        }
        return parent::getMessageModel($workbench);
    }

    /**
     * {@inheritDoc}
     */
    public function getAlias()
    {
        $previous = $this->getPrevious();
        if ($previous instanceof PostgreSqlError
            && null !== $message = $previous->getTriggerMessageModel($this->connection->getWorkbench())) {
            return $message->getCode();
        }
        return parent::getAlias();
    }

    /**
     *
     * {@inheritDoc}
     * @see \exface\Core\Exceptions\RuntimeException::getDefaultAlias()
     */
    public function getDefaultAlias()
    {
        return '8557PH7';
    }

    /**
     * @return MetaObjectInterface|null
     */
    public function getMetaObject() : ?MetaObjectInterface
    {
        return $this->obj;
    }

    /**
     * Replace the main object of this error and regenerate its message relative to the new object
     * 
     * @param MetaObjectInterface $object
     * @return $this
     */
    public function replaceMetaObject(MetaObjectInterface $object) : DataQueryConstraintError
    {
        $this->obj = $object;
        $this->message = $this->generateMessage($object) ?? $this->message;
        return $this;
    }

    /**
     * @return array|null
     */
    public function getAttributeValues() : ?array
    {
        return $this->keyValues;
    }

    protected function generateMessage(MetaObjectInterface $obj) : ?string
    {
        $translator = $obj->getWorkbench()
            ->getCoreApp()
            ->getTranslator();

        $attrAliases = array_keys($this->getAttributeValues());
        $attrNames = [];

        foreach ($attrAliases as $alias) {
            try {
                $attrNames[] = $obj->getAttribute($alias)->getName();
            } catch (\Throwable $e) {
                // ignorieren
            }
        }

        if (empty($attrNames)) {
            return $translator->translate(
                'DATASHEET.ERROR.CONSTRAINT_VIOLATION',
                [
                    '%object_name%' => '"' . $obj->getName() . '"'
                ]
            );
        }

        if (count($attrNames) === 1) {
            return $translator->translate(
                'DATASHEET.ERROR.CONSTRAINT_VIOLATION_WITH_ATTR',
                [
                    '%object_name%' => '"' . $obj->getName() . '"',
                    '%attr_name%'   => '"' . $attrNames[0] . '"'
                ]
            );
        }

        $last = array_pop($attrNames);

        return $translator->translate(
            'DATASHEET.ERROR.CONSTRAINT_VIOLATION_WITH_ATTRS',
            [
                '%object_name%' => '"' . $obj->getName() . '"',
                '%attr_list%'   => '"' . implode('", "', $attrNames) . '"',
                '%attr_last%'   => '"' . $last . '"'
            ]
        );
    }
}