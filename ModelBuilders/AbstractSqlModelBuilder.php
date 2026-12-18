<?php
namespace exface\Core\ModelBuilders;

use exface\Core\DataTypes\ComparatorDataType;
use exface\Core\Factories\MetaObjectFactory;
use exface\Core\Interfaces\Debug\LogBookInterface;
use exface\Core\Interfaces\Model\MetaObjectInterface;
use exface\Core\Interfaces\DataSources\SqlDataConnectorInterface;
use exface\Core\Interfaces\DataSources\ModelBuilderInterface;
use exface\Core\Factories\DataSheetFactory;
use exface\Core\Interfaces\AppInterface;
use exface\Core\Interfaces\DataSources\DataSourceInterface;
use exface\Core\CommonLogic\ModelBuilders\AbstractModelBuilder;
use exface\Core\Factories\DataTypeFactory;
use exface\Core\Interfaces\DataSheets\DataSheetInterface;
use exface\Core\Exceptions\InvalidArgumentException;
use exface\Core\Interfaces\DataSources\DataTransactionInterface;
use exface\Core\DataConnectors\AbstractSqlConnector;
use exface\Core\DataTypes\IntegerDataType;
use exface\Core\DataTypes\NumberDataType;
use exface\Core\DataTypes\TimestampDataType;
use exface\Core\DataTypes\DateDataType;
use exface\Core\DataTypes\StringDataType;
use exface\Core\DataTypes\TextDataType;
use exface\Core\DataTypes\BooleanDataType;
use exface\Core\DataTypes\HexadecimalNumberDataType;
use exface\Core\DataTypes\TimeDataType;
use exface\Core\Interfaces\DataTypes\DataTypeInterface;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\DataTypes\DateTimeDataType;
use exface\Core\DataTypes\BinaryDataType;

/**
 * This is the base for all SQL model builders in the core.
 * 
 * This model builder will generate meta objects (from tables and views), attributes
 * (from columns) and relations (from foreign keys).
 * 
 * In data-source-mode (no existing object specified), a new meta object will be created 
 * for each table or view, that matches the data address mask and is not yet used in a the
 * data address of another object. The data address mask may contain any valid SQL LIKE
 * expression (e.g. `my_prefix%` to match all tables beginning with "my_prefix"). If it
 * is empty, objects will be created for all tables in the database or scheme defined
 * in the data connection.
 * 
 * Similarly, new attributes will be created for every table column, that does not match
 * the data address of an existing attribute of the same object exactly. The column name
 * is then used as data address. This means, a column is never imported a second
 * time automatically. However, if the data address of the attribute is subsequently
 * changed manually (e.g. into an SQL statement instead of a simple column name), the
 * next import will create a new attribute for the table column.
 * 
 * Relations are automatically created from foreign key constraints. If no foreign key is
 * declared for a column, a relation can additionally be inferred using a regular expression
 * on its name. The regular expression mask must be defined in the custom data connection
 * property `relation_matcher` and must contain the following named character groups:
 * 
 * - `table` - the name of the target table, the foreign key points to,
 * - `key` - the key column in the target table,
 * - `alias` - the alias to be used for the relation in the metamodel.
 * 
 * A column is considered a relation if all three values are found. This works
 * well if foreign keys contain the target table and key in their name, which is quite typical: 
 * e.g. `product_id` for a foreign key, pointing to the `id` column of the `product` table - 
 * the corresponding matcher would be `/(?<alias>(?<table>.*))_(?<key>id)/i`. Concrete
 * SqlModelBuilder implementations for specific databases analyze their native constraint
 * metadata before applying this fallback.
 * 
 * A relation property `DELETE_WITH_RELATED_OBJECT` is set automatically if the foreign key
 * column is required (not nullable). The property `COPY_WITH_RELATED_OBJECT` is never set.
 * 
 * Comments on tables and columns are automatically imported as short descriptions of the
 * resulting model entities.
 * 
 * @author Andrej Kabachnik
 *
 */
abstract class AbstractSqlModelBuilder extends AbstractModelBuilder implements ModelBuilderInterface
{

    private $data_connector = null;
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\ModelBuilders\AbstractModelBuilder::generateAttributesForObject()
     */
    public function generateAttributesForObject(MetaObjectInterface $meta_object, string $addressPattern = '') : DataSheetInterface
    {
        $this->setModelLanguage($meta_object->getApp()->getLanguageDefault());
        
        $transaction = $meta_object->getWorkbench()->data()->startTransaction();
        
        $newAttributes = $this->generateAttributes($meta_object, $transaction);
        $this->generateRelations($meta_object, $newAttributes, $transaction);
        
        $transaction->commit();
        
        return $newAttributes;
    }
    
    /**
     * Returns an attribute data sheet with attributes created from data addresses currently not in the model.
     * 
     * @param MetaObjectInterface $meta_object
     * @return DataSheetInterface
     */
    protected function generateAttributes(MetaObjectInterface $meta_object, DataTransactionInterface $transaction = null) : DataSheetInterface
    {
        $logbook = $this->getLogbook();
        $result_data_sheet = DataSheetFactory::createFromObjectIdOrAlias($meta_object->getWorkbench(), 'exface.Core.ATTRIBUTE');
        
        $imported_rows = $this->getAttributeDataFromTableColumns($meta_object, $meta_object->getDataAddress());
        foreach ($imported_rows as $row) {
            if (empty($meta_object->findAttributesByDataAddress($row['DATA_ADDRESS']))) {
                if ($meta_object->isWritable(true) === false) {
                    $row['WRITABLEFLAG'] = false;
                    $row['EDITABLEFLAG'] = false;
                    $row['COPYABLEFLAG'] = false;
                }
                $result_data_sheet->addRow($row);
            }
        }
        
        if (! $result_data_sheet->isEmpty()) {
            $result_data_sheet->dataCreate(false, $transaction);
        }
        
        if ($this->willUpdateAttributes()) {
            $this->getLogbook()
                ->addSection('Updating existing attributes')
                ->addIndent(+1);
            $this->updateAttributesForObject($meta_object, $transaction, $logbook);
            $this->getLogbook()->addIndent(-1);
        }
        
        $result_data_sheet->setCounterForRowsInDataSource(count($imported_rows));
        
        return $result_data_sheet;
    }
    
    /**
     * Returns an array of data rows - each being an array with attribute aliases for keys.
     * 
     * @param MetaObjectInterface $meta_object
     * @param string $table_name
     * 
     * @return array[]
     */
    protected abstract function getAttributeDataFromTableColumns(MetaObjectInterface $meta_object, string $table_name) : array;
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\ModelBuilders\AbstractModelBuilder::generateObjectsForDataSource()
     */
    public function generateObjectsForDataSource(AppInterface $app, DataSourceInterface $source, string $data_address_mask = null) : DataSheetInterface
    {
        $this->setModelLanguage($app->getLanguageDefault());
        $logbook = $this->getLogbook();
        
        $existing_objects = DataSheetFactory::createFromObjectIdOrAlias($app->getWorkbench(), 'exface.Core.OBJECT');
        $existing_objects->getColumns()->addMultiple([
            'ALIAS',
            'DATA_ADDRESS'
        ]);
        $existing_objects->getFilters()->addConditionFromString('APP', $app->getUid(), EXF_COMPARATOR_EQUALS);
        $existing_objects->dataRead();
        
        $newObjectsSheet = DataSheetFactory::createFromObjectIdOrAlias($app->getWorkbench(), 'exface.Core.OBJECT');
        
        $transaction = $app->getWorkbench()->data()->startTransaction();
        
        $imported_rows = $this->getObjectData($app, $source, $data_address_mask)->getRows();
        foreach ($imported_rows as $row) {
            if ($existing_objects->getColumns()->getByExpression('DATA_ADDRESS')->findRowByValue($row['DATA_ADDRESS']) === false) {
                $newObjectsSheet->addRow($row);
            }
        }
        
        if (! $newObjectsSheet->isEmpty()) {
            $logbook->addSection('Creating objects');
            $logbook->addLine('Found ' . $newObjectsSheet->countRows() . ' new objects');
            $logbook->addIndent(+1);
            $newObjects = [];
            $newObjectsSheet->dataCreate(false, $transaction);
            // Generate attributes for each object
            foreach ($newObjectsSheet->getRows() as $row) {
                $object = MetaObjectFactory::createFromAliasAndNamespace($app->getWorkbench(), $row['ALIAS'], $app->getAliasWithNamespace());
                $logbook->addLine($object->getAliasWithNamespace());
                $logbook->addIndent(+1);
                $attributes = $this->generateAttributes($object, $transaction);
                $logbook->addIndent(-1);
                $newObjects[] = [$object, $attributes];
            }
            $logbook->addIndent(-1);
            // After all attributes are there, generate relations. It must be done after all new objects have
            // attributes as relations need attribute UIDs on both sides!
            $logbook->addSection('Creating relations');
            $logbook->addIndent(+1);
            foreach($newObjects as $data) {
                list($object, $attributes) = $data;
                $this->generateRelations($object, $attributes, $transaction);
            }
            $logbook->addIndent(-1);
        }
        
        if ($this->willUpdateAttributes()) {
            $logbook->addSection('Updating existing attributes');
            $logbook->addIndent(+1);
            foreach ($imported_rows as $row) {
                foreach ($existing_objects->getColumns()->getByExpression('DATA_ADDRESS')->findRowsByValue($row['DATA_ADDRESS']) as $i) {
                    $existingObjRow = $existing_objects->getRow($i);
                    $object = MetaObjectFactory::createFromAliasAndNamespace($app->getWorkbench(), $existingObjRow['ALIAS'], $app->getAliasWithNamespace());
                    $this->updateAttributesForObject($object, $transaction, $logbook);
                }
            }
            $logbook->addIndent(-1);
        }
        
        $transaction->commit();
        
        $newObjectsSheet->setCounterForRowsInDataSource(count($imported_rows));
        
        return $newObjectsSheet;
    }
    
    protected function updateAttributesForObject(MetaObjectInterface $object, DataTransactionInterface $transaction = null, LogBookInterface $logbook = null) : DataSheetInterface
    {
        $logbook = $logbook ?? $this->getLogbook();
        $attrRowsFromSource = $this->getAttributeDataFromTableColumns($object, $object->getDataAddress());
        if ($this->willUpdateDataTypeConfigs()) {
            $oldAttrsSheet = DataSheetFactory::createFromObjectIdOrAlias($object->getWorkbench(), 'exface.Core.ATTRIBUTE');
            $oldAttrsSheet->getColumns()->addFromSystemAttributes();
            $oldAttrsSheet->getFilters()->addConditionFromString('OBJECT', $object->getId(), ComparatorDataType::EQUALS);
            $updateAttrsSheet = $oldAttrsSheet->copy();
            $oldAttrsSheet->getColumns()->addMultiple([
                'ALIAS',
                'DATA_ADDRESS',
                'CUSTOM_DATA_TYPE'
            ]);
            $oldAttrsSheet->dataRead();
            foreach ($attrRowsFromSource as $freshRow) {
                $attrAddress = $freshRow['DATA_ADDRESS'];
                $oldRowIdxs = $oldAttrsSheet->findRowsByValues(['DATA_ADDRESS' => $attrAddress]);
                foreach ($oldRowIdxs as $oldRowIdx) {
                    $oldDataTypeJson = null;
                	$oldDataTypeUxon = null;
                    $oldRow = $oldAttrsSheet->getRow($oldRowIdx);
                    $newDataTypeJson = $freshRow['CUSTOM_DATA_TYPE'];
                    if ($newDataTypeJson) {
                        $newDataTypeUxon = UxonObject::fromJson($newDataTypeJson);
                    } else {
                        continue;
                    }
                    $oldDataTypeJson = $oldRow['CUSTOM_DATA_TYPE'];
                    if ($oldDataTypeJson) {
                        $oldDataTypeUxon = UxonObject::fromJson($oldDataTypeJson);
                    }
                    if ($newDataTypeUxon && !$newDataTypeUxon->isEmpty()) {
                        $updateDataTypeUxon = $oldDataTypeUxon ?? new UxonObject();
                        $foundChanges = false;
                        foreach ($this->getUpdateAttributeDataTypeProperties() as $propName) {
                            if ($newDataTypeUxon->hasProperty($propName)) {
                                $oldValue = $updateDataTypeUxon->getProperty($propName);
                                $newValue = $newDataTypeUxon->getProperty($propName);
                                if ($oldValue !== $newValue) {
                                    if ($foundChanges === false) {
                                        $logbook->addLine($object->getAliasWithNamespace());
                                        $logbook->addIndent(+1);
                                    }
                                    $updateDataTypeUxon->setProperty($propName, $newValue);
                                    $logbook->addLine('Updated ' . $oldRow['ALIAS'] . ': ' . $propName . ' `' . $oldValue . '` => `' . $newValue . '`');
                                    $foundChanges = true;
                                }
                            }
                        }
                        if ($foundChanges) {
                            $logbook->addIndent(-1);
                            $updatedRow = $oldRow;
                            unset($updatedRow['DATA_ADDRESS']);
                            unset($updatedRow['ALIAS']);
                            $updatedRow['CUSTOM_DATA_TYPE'] = $updateDataTypeUxon->toJson();
                            $updateAttrsSheet->addRow($updatedRow);
                        }
                    }
                }
            }
            if (! $updateAttrsSheet->isEmpty()) {
                $updateAttrsSheet->dataUpdate(false, $transaction);
            }
        }
        return $updateAttrsSheet;
    }
    
    /**
     * 
     * @param AppInterface $app
     * @param DataSourceInterface $source
     * @param string $data_address_mask
     * @return DataSheetInterface
     */
    protected function getObjectData(AppInterface $app, DataSourceInterface $source, string $data_address_mask = null) : DataSheetInterface
    {
        $sheet = DataSheetFactory::createFromObjectIdOrAlias($app->getWorkbench(), 'exface.Core.OBJECT');
        $ds_uid = $source->getId();
        $app_uid = $app->getUid();
        foreach ($this->findObjectTables($data_address_mask) as $row) {
            $row = array_merge([
                'DATA_SOURCE' => $ds_uid,
                'APP' => $app_uid
            ], $row);
            $sheet->addRow($row);
        }
        return $sheet;
    }
    
    /**
     * 
     * @param SqlDataConnectorInterface $connection
     * @param string $data_address_mask
     * @return array
     */
    abstract protected function findObjectTables(string $data_address_mask = null) : array;
    
    /**
     * Returns the meta data type, that fit's the given db type best.
     *
     * @param MetaObjectInterface $object
     * @param string $source_data_type
     * @param mixed $length
     * @param mixed $scale
     * 
     * @return DataTypeInterface
     */
    protected function guessDataType(MetaObjectInterface $object, string $sql_data_type, $length = null, $scale = null) : DataTypeInterface
    {
        $workbench = $object->getWorkbench();
        $sqlType = strtoupper($sql_data_type);
        switch (true) {
            case $sqlType === 'BIT':
            case $sqlType === 'BOOLEAN':
                $data_type = DataTypeFactory::createFromString($workbench, BooleanDataType::class);
                break;
            case $sqlType === 'INT':
            case $sqlType === 'INTEGER':
            case $sqlType === 'BIGINT':
            case $sqlType === 'MEDIUMINT':
            case $sqlType === 'SMALLINT':
            case $sqlType === 'TINYINT':
                if ($length === 1) {
                    $data_type = DataTypeFactory::createFromString($workbench, BooleanDataType::class);
                } else {
                    $data_type = DataTypeFactory::createFromString($workbench, IntegerDataType::class);
                }
                break;
            case $sqlType === 'NUMBER':
            case $sqlType === 'NUMERIC':
            case $sqlType === 'DECIMAL':
            case $sqlType === 'DEC':
            case $sqlType === 'FLOAT':
            case $sqlType === 'REAL':
            case $sqlType === 'DOUBLE':
                if (is_numeric($scale) === true && $scale == 0) {
                    $data_type = DataTypeFactory::createFromString($workbench, IntegerDataType::class);
                } else {
                    $data_type = DataTypeFactory::createFromString($workbench, NumberDataType::class);
                    if ($scale !== null) {
                        $data_type->setPrecisionMax($scale);
                    }
                }
                break;
            case $sqlType === 'TIME':
                $data_type = DataTypeFactory::createFromString($workbench, TimeDataType::class);
                break;
            case $sqlType === 'TIMESTAMP':
                $data_type = DataTypeFactory::createFromString($workbench, TimestampDataType::class);
                break;
            case $sqlType === 'DATETIME':
                $data_type = DataTypeFactory::createFromString($workbench, DateTimeDataType::class);
                break;
            case $sqlType === 'DATE':
                $data_type = DataTypeFactory::createFromString($workbench, DateDataType::class);
                break;
            case stripos($sqlType, 'TEXT') !== false:
                $data_type = DataTypeFactory::createFromString($workbench, TextDataType::class);
                if ($length !== null && $length > 0) {
                    $data_type->setLengthMax($length);
                }
                break;
            case stripos($sqlType, 'BINARY') !== false:
                $data_type = DataTypeFactory::createFromString($workbench, HexadecimalNumberDataType::class);
                break;
            case stripos($sqlType, 'BLOB') !== false:
                $data_type = DataTypeFactory::createFromString($workbench, BinaryDataType::class);
                break;
            case stripos($sqlType, 'CHAR') !== false:
                $data_type = DataTypeFactory::createFromString($workbench, StringDataType::class);
                if ($length !== null && $length > 0) {
                    $data_type->setLengthMax($length);
                }
                break;
            default:
                $data_type = DataTypeFactory::createFromString($workbench, StringDataType::class);
        }
        return $data_type;
    }
    
    /**
     * Returns a UXON configuration object for the given meta data type and the correspoinding
     * data type in the data source.
     *
     * @param DataTypeInterface $type
     * @param string $source_data_type
     */
    protected function getDataTypeConfig(DataTypeInterface $type, string $source_data_type, $length = null, $scale = null) : UxonObject
    {
        return $type->exportUxonObject();
    }

    /**
     * Prettifies the column name to be used as the attribute's label
     *
     * @param string $column_name            
     * @return string
     */
    public function generateLabel($column_name, $description = null)
    {
        if ($description !== null && $description !== '' && strlen($description) < 50) {
            $column_name = $description;
        } else {
            $column_name = trim($column_name);
            $column_name = str_replace('_', ' ', $column_name);
            $column_name = mb_strtolower($column_name);
            $column_name = ucfirst($column_name);
            $lang = mb_strtolower($this->getModelLanguage());
            if ($lang === 'de') {
                $column_name = str_replace(['Ae', 'Oe', 'Ue', 'ae', 'oe', 'ue'], ['Ä', 'Ö', 'Ü', 'ä', 'ö', 'ü'], $column_name);
            }
        }
        return $column_name;
    }

    /**
     * Extracts the DB schema from a qualified table alias (e.g.
     * SCHEMA.TABLE_NAME). Returns an empty string if no schema is found.
     *
     * @param string $table_alias            
     * @return string
     */
    protected static function getSchemaFromAlias($table_alias)
    {
        $parts = explode('.', $table_alias);
        if (count($parts) > 1) {
            return $parts[0];
        } else {
            return '';
        }
    }

    /**
     * Extracts the table name from a qualified table alias (e.g.
     * SCHEMA.TABLE_NAME). Returns the unchanged alias if no schema is found.
     *
     * @param string $table_alias            
     * @return string
     */
    protected static function getTableNameFromAlias($table_alias)
    {
        $parts = explode('.', $table_alias);
        if (count($parts) > 1) {
            return $parts[1];
        } else {
            return $parts[0];
        }
    }

    /**
     * Quotes a string for use as an SQL literal in metadata queries.
     *
     * @param string $value
     * @return string
     */
    protected static function quoteSqlLiteral(string $value) : string
    {
        return "'" . str_replace("'", "''", $value) . "'";
    }
    
    /**
     * Erstellt eine Relation, wenn die Datenadresse mit _OID endet und der Wert davor exakt der Adresse
     * eine Metaobjekts aus derselben datenquelle entspricht.
     *
     * @param MetaObjectInterface $object
     * @param array $row
     * @return array
     */
    protected function generateRelations(MetaObjectInterface $object, DataSheetInterface $attributeSheet, DataTransactionInterface $transaction = null) : DataSheetInterface
    {
        if (! $attributeSheet->getMetaObject()->is('exface.Core.ATTRIBUTE')) {
            throw new InvalidArgumentException('Invalid data sheet passed to relation finder: expected "exface.Core.ATTRIBUTE", received "' . $attributeSheet->getMetaObject()->getAliasWithNamespace() . '"!');
        }
        
        $foreignKeysByColumn = [];
        foreach ($this->findForeignKeyRelations($object->getDataAddress(), $object->getDataConnection()) as $foreignKey) {
            $foreignKeysByColumn[mb_strtolower($foreignKey['column'])] = $foreignKey;
        }

        $found_relations = false;
        // Collect aliases already in use to avoid collisions of relation aliases - e.g. if multiple foreign
        // keys point to the same table
        $usedAliases = [];
        foreach ($object->getAttributes() as $existingAttr) {
            $usedAliases[] = mb_strtolower($existingAttr->getAlias());
        }
        foreach ($attributeSheet->getRows() as $row) {
            $usedAliases[] = mb_strtolower($row['ALIAS'] ?? '');
        }
        foreach ($attributeSheet->getRows() as $row) {
            $address = $row['DATA_ADDRESS'];
            $relation = $foreignKeysByColumn[mb_strtolower($address)] ?? [];
            if (! empty($relation)) {
                unset($relation['column']);
                $matchedRelation = $this->findRelation($object->getDataAddress(), $address, $object->getDataConnection());
                $relation['alias'] = $matchedRelation['alias'] ?? static::getTableNameFromAlias($relation['table']);
                // If multiple foreign keys point to the same table, their table-based aliases would collide.
                // Keep the column-based alias in this case.
                if (in_array(mb_strtolower($relation['alias']), $usedAliases, true)) {
                    $relation['alias'] = $row['ALIAS'];
                }
                $usedAliases[] = mb_strtolower($relation['alias']);
            } else {
                $relation = $this->findRelation($object->getDataAddress(), $address, $object->getDataConnection());
            }
            if (! empty($relation)) {
                $relatedTable = $relation['table'];
                $ds = DataSheetFactory::createFromObjectIdOrAlias($object->getWorkbench(), 'exface.Core.OBJECT');
                $ds->getColumns()->addFromUidAttribute();
                $ds->getColumns()->addFromExpression('NAME');
                $ds->getFilters()->addConditionFromString('DATA_ADDRESS', $relatedTable, EXF_COMPARATOR_EQUALS);
                $ds->getFilters()->addConditionFromString('DATA_SOURCE', $object->getDataSource()->getId(), EXF_COMPARATOR_EQUALS);
                $ds->dataRead();
                if ($ds->countRows() === 1) {
                    $row['RELATED_OBJ'] = $ds->getUidColumn()->getValues()[0];
                    $row['ALIAS'] = $relation['alias'];
                    // If the attribute's name was autogenerated from it's data address, replace it with the label of
                    // the related object. This is much better in most cases.
                    if ($row['NAME'] === $this->generateLabel($address)) {
                        $row['NAME'] = $ds->getColumns()->get('NAME')->getCellValue(0);
                    }
                    // If the foreign key is a required column, it's row must be deleted together with the
                    // row, the foreign key points to (otherwise we will get an orphan or a constraint violation)
                    if ($row['REQUIREDFLAG']) {
                        $row['DELETE_WITH_RELATED_OBJECT'] = 1;
                    }
                    $attributeSheet->addRow($row, true);
                    $found_relations = true;
                }
            }
        }
        
        if ($found_relations === true) {
            $attributeSheet->dataUpdate(false, $transaction);    
        }
        
        return $attributeSheet;
    }

    /**
     * Returns foreign keys declared for the given table.
     *
     * Each returned row must contain `column`, `table`, and `key`. Concrete SQL
     * model builders override this method using their database's metadata catalog.
     *
     * @param string $table
     * @param SqlDataConnectorInterface $connector
     * @return array[]
     */
    protected function findForeignKeyRelations(string $table, SqlDataConnectorInterface $connector) : array
    {
        return [];
    }
    
    /**
     * Checks, if the given table column is a foreign key: returns an empty array (if not) or the following structure:
     * 
     * [
     *  'table' => the name of the target table, the foreign key points to,
     *  'key' => the key column in the target table,
     *  'alias' => the alias to be used for the relation in the metamodel,
     * ]
     *  
     * By default this method will simply apply the regular expression from the
     * data connection property `relation_matcher` to the table name. Using named
     * groups in this regex, you can fill the above array. This works well if
     * foreign keys contain the target table and key in their name, which is
     * quite typical: e.g. `product_id` for a foreign key, pointing to the `id`
     * column of the `product` table.
     * 
    * Foreign key constraints are analyzed separately before this fallback is called.
     * 
     * @param string $table
     * @param string $column
     * @param SqlDataConnectorInterface $connector
     * @return string[]
     */
    protected function findRelation(string $table, string $column, SqlDataConnectorInterface $connector) : array
    {
        if (! ($connector instanceof AbstractSqlConnector)) {
            return [];
        }
        
        $pattern = $connector->getRelationMatcher();
        
        if (! $pattern) {
            return [];
        }
        
        $matches = [];
        if (preg_match_all($pattern, $column, $matches)) {
            return [
                'table' => $matches['table'][0],
                'key' => $matches['key'][0],
                'alias' => $matches['alias'][0],
            ];
        }
        return [];
    }
}