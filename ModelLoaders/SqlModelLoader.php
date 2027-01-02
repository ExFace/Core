<?php
namespace exface\Core\ModelLoaders;

use exface\Core\DataTypes\PhpFilePathDataType;
use exface\Core\DataTypes\StringDataType;
use exface\Core\DataTypes\DateTimeDataType;
use exface\Core\Events\Model\OnBeforeDataTypeLoadedEvent;
use exface\Core\Events\Model\OnBeforeMetaObjectBehaviorLoadedEvent;
use exface\Core\Events\Model\OnBeforeSnippetLoadedEvent;
use exface\Core\Exceptions\DataSources\DataQueryFailedError;
use exface\Core\Exceptions\DataSources\DataSourceHasNoConnectionError;
use exface\Core\Exceptions\DataTypes\DataTypeCastingError;
use exface\Core\Exceptions\Uxon\UxonSnippetNotFoundError;
use exface\Core\Factories\AttributeGroupFactory;
use exface\Core\Factories\UxonSnippetFactory;
use exface\Core\Interfaces\DataSources\ModelLoaderInterface;
use exface\Core\Interfaces\Model\MetaObjectInterface;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\Factories\DataSorterFactory;
use exface\Core\Interfaces\DataSources\DataConnectionInterface;
use exface\Core\Interfaces\DataSources\DataSourceInterface;
use exface\Core\Factories\BehaviorFactory;
use exface\Core\Exceptions\RangeException;
use exface\Core\Exceptions\Model\MetaObjectNotFoundError;
use exface\Core\Exceptions\Model\MetaModelLoadingFailedError;
use exface\Core\Interfaces\Model\MetaObjectActionListInterface;
use exface\Core\CommonLogic\Model\AppActionList;
use exface\Core\Factories\ActionFactory;
use exface\Core\Interfaces\AppInterface;
use exface\Core\Interfaces\Mutations\MutationPointInterface;
use exface\Core\Interfaces\Mutations\MutationTargetInterface;
use exface\Core\Interfaces\Selectors\UxonSnippetSelectorInterface;
use exface\Core\Interfaces\Uxon\UxonSnippetInterface;
use exface\Core\Interfaces\WidgetInterface;
use exface\Core\CommonLogic\Model\MetaObject;
use exface\Core\CommonLogic\Model\Attribute;
use exface\Core\CommonLogic\Model\Relation;
use exface\Core\Interfaces\ActionListInterface;
use exface\Core\Exceptions\DataTypes\DataTypeNotFoundError;
use exface\Core\Interfaces\DataTypes\DataTypeInterface;
use exface\Core\Factories\DataTypeFactory;
use exface\Core\Exceptions\RuntimeException;
use exface\Core\CommonLogic\Selectors\AppSelector;
use exface\Core\Interfaces\Selectors\DataTypeSelectorInterface;
use exface\Core\Interfaces\Selectors\ModelLoaderSelectorInterface;
use exface\Core\Interfaces\Selectors\AliasSelectorInterface;
use exface\Core\Interfaces\Model\ModelInterface;
use exface\Core\Exceptions\Model\MetaObjectHasNoUidAttributeError;
use exface\Core\Exceptions\Model\MetaRelationBrokenError;
use exface\Core\Interfaces\UserInterface;
use exface\Core\Exceptions\UserNotFoundError;
use exface\Core\Exceptions\UserNotUniqueError;
use exface\Core\DataTypes\RelationCardinalityDataType;
use exface\Core\Interfaces\Selectors\DataSourceSelectorInterface;
use exface\Core\Interfaces\Selectors\DataConnectionSelectorInterface;
use exface\Core\Factories\DataSourceFactory;
use exface\Core\Factories\DataConnectionFactory;
use exface\Core\CommonLogic\Selectors\DataConnectorSelector;
use exface\Core\Exceptions\DataSources\DataConnectionNotFoundError;
use exface\Core\CommonLogic\AppInstallers\AppInstallerContainer;
use exface\Core\CommonLogic\AppInstallers\MySqlDatabaseInstaller;
use exface\Core\Exceptions\DataSources\DataSourceNotFoundError;
use exface\Core\Interfaces\Selectors\UiPageSelectorInterface;
use exface\Core\Interfaces\Model\UiPageInterface;
use exface\Core\Factories\UiPageFactory;
use exface\Core\Exceptions\UiPage\UiPageNotFoundError;
use exface\Core\Factories\SelectorFactory;
use exface\Core\Interfaces\Selectors\UserSelectorInterface;
use exface\Core\Factories\UserFactory;
use exface\Core\Interfaces\Model\CompoundAttributeInterface;
use exface\Core\CommonLogic\Model\CompoundAttribute;
use exface\Core\Interfaces\Model\UiPageTreeNodeInterface;
use exface\Core\CommonLogic\Model\UiPageTree;
use exface\Core\Interfaces\Security\AuthorizationPointInterface;
use exface\Core\DataTypes\PolicyEffectDataType;
use exface\Core\Interfaces\UserImpersonationInterface;
use exface\Core\DataTypes\BooleanDataType;
use exface\Core\DataTypes\PolicyCombiningAlgorithmDataType;
use exface\Core\DataTypes\PolicyTargetDataType;
use exface\Core\CommonLogic\Selectors\UserRoleSelector;
use exface\Core\CommonLogic\Selectors\UserSelector;
use exface\Core\Factories\UiPageTreeFactory;
use exface\Core\Factories\AuthorizationPointFactory;
use exface\Core\CommonLogic\Selectors\AuthorizationPointSelector;
use exface\Core\DataTypes\EncryptedDataType;
use exface\Core\DataTypes\UxonDataType;
use exface\Core\Exceptions\Security\AccessDeniedError;
use exface\Core\Interfaces\DataSources\SqlDataConnectorInterface;
use exface\Core\Events\Model\OnMetaObjectLoadedEvent;
use exface\Core\Events\Model\OnMetaObjectActionLoadedEvent;
use exface\Core\Events\Model\OnUiMenuItemLoadedEvent;
use exface\Core\Events\Model\OnUiPageLoadedEvent;
use exface\Core\Events\Model\OnBeforeMetaObjectActionLoadedEvent;
use exface\Core\Interfaces\Model\MetaAttributeInterface;
use exface\Core\Interfaces\Model\MessageInterface;
use exface\Core\Events\Model\OnMessageLoadedEvent;
use exface\Core\Exceptions\AppNotFoundError;
use exface\Core\CommonLogic\Selectors\DataSourceSelector;
use exface\Core\Interfaces\Selectors\CommunicationChannelSelectorInterface;
use exface\Core\Interfaces\Communication\CommunicationChannelInterface;
use exface\Core\Factories\CommunicationFactory;
use exface\Core\Exceptions\Communication\CommunicationChannelNotFoundError;
use exface\Core\Interfaces\Selectors\AppSelectorInterface;
use exface\Core\Factories\AppFactory;
use exface\Core\Exceptions\InvalidArgumentException;
use exface\Core\CommonLogic\Selectors\CommunicationTemplateSelector;
use exface\Core\Exceptions\Communication\CommunicationTemplateNotFoundError;
use exface\Core\Interfaces\Selectors\CommunicationTemplateSelectorInterface;
use exface\Core\Exceptions\Security\AuthorizationRuntimeError;
use exface\Core\Interfaces\Log\LoggerInterface;
use exface\Core\DataTypes\HexadecimalNumberDataType;
use exface\Core\DataTypes\MetamodelAliasDataType;
use exface\Core\DataTypes\MessageCodeDataType;
use Throwable;

/**
 * Loads metamodel entities from SQL databases supporting the MySQL dialect.
 *
 * For historical reasons, this generic SQL model loader is actually MySQL
 * oriented. Use database specific loaders if possible!
 *
 * @author Andrej Kabachnik
 *
 */
class SqlModelLoader implements ModelLoaderInterface
{
    const ATTRIBUTE_TYPE_COMPOUND = 'C';

    private $data_connection = null;

    private $data_types_by_uid = [];

    private $data_type_uids = [];

    private $connections_loaded = [];

    private $selector = null;

    private $installer = null;

    private $pages_loaded = [];

    private $nodes_loaded = [];

    private $menu_trees_loaded = [];

    private $messages_loaded = [];

    private $auth_policies_loaded = null;

    private $apps_loaded = null;

    private $mutations_loaded = null;

    private $compatibilityMode = [
        'no_attribute_groups' => false
    ];


    /**
     *
     * @param ModelLoaderSelectorInterface $selector
     */
    public function __construct(ModelLoaderSelectorInterface $selector)
    {
        $this->selector = $selector;
    }

    /**
     *
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSources\ModelLoaderInterface::getSelector()
     */
    public function getSelector() : ModelLoaderSelectorInterface
    {
        return $this->selector;
    }

    /**
     *
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSources\ModelLoaderInterface::loadObjectById($object_id)
     */
    public function loadObjectById(ModelInterface $model, $object_id)
    {
        $obj = new MetaObject($model);
        $obj->setId($object_id);
        return $this->loadObject($obj);
    }

    /**
     *
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSources\ModelLoaderInterface::loadObjectByAlias($app, $object_alias)
     */
    public function loadObjectByAlias(AppInterface $app, $object_alias)
    {
        $obj = new MetaObject($app->getWorkbench()->model());
        $obj->setAlias($object_alias);
        $obj->setNamespace($app->getAliasWithNamespace());
        return $this->loadObject($obj);
    }

    /**
     * Builds a sql statement selecting a "1" as `$sqlAs` if a dataset exists in the database matching the `sqlFrom` and `sqlWhere` options.
     *
     * @param string $sqlFrom
     * @param string $sqlWhere
     * @param string $sqlAs
     * @return string
     */
    protected function buildSqlExists(string $sqlFrom, string $sqlWhere, string $sqlAs) : string
    {
        return "(CASE WHEN EXISTS (SELECT * FROM {$sqlFrom} WHERE {$sqlWhere} ) THEN 1 ELSE 0 END) AS {$sqlAs}";
    }

    /**
     * Loads metamodel data into the given object
     *
     * @param MetaObjectInterface $object
     * @return MetaObjectInterface
     */
    public function loadObject(MetaObjectInterface $object) : MetaObjectInterface
    {
        $exface = $object->getWorkbench();
        $load_behaviors = false;
        
        try {
            $objectUid = HexadecimalNumberDataType::cast($object->getId());
            if ($objectUid !== null) {
                $q_where = 'o.oid = ' . $this->buildSqlEscapedUid($objectUid);
            } else {
                $namespace = MetamodelAliasDataType::cast($object->getNamespace(), true);
                $alias = MetamodelAliasDataType::cast($object->getAlias());
                $q_where = "a.app_alias = '{$namespace}' AND o.object_alias = '{$alias}'";
            }
        } catch (DataTypeCastingError $e) {
            throw new MetaObjectNotFoundError('Meta object "' . ($objectUid ?? $object->getAliasWithNamespace()) . '" not found. ' . $e->getMessage(), null, $e);
        }
        
        $existsBehavior = $this->buildSqlExists('exf_object_behaviors ob', 'ob.object_oid = o.oid', 'has_behaviors');
        if ($this->compatibilityMode['no_attribute_groups'] !== true) {
            $existsAttributeGroup = ', ' . $this->buildSqlExists('exf_attribute_group oag', 'oag.object_oid = o.oid', 'has_attribute_groups');
        }
        $sql = <<<SQL
                /* Load object */
				SELECT
                    o.*,
                    {$this->buildSqlUuidSelector('o.oid')} as oid,
					{$this->buildSqlUuidSelector('o.app_oid')} as app_oid,
					{$this->buildSqlUuidSelector('o.data_source_oid')} as data_source_oid,
					{$this->buildSqlUuidSelector('o.parent_object_oid')} as parent_object_oid,
					a.app_alias,
					{$this->buildSqlUuidSelector('ds.base_object_oid')} as base_object_oid,
					{$existsBehavior}
                    {$existsAttributeGroup}
				FROM exf_object o 
					LEFT JOIN exf_app a ON o.app_oid = a.oid 
					LEFT JOIN exf_data_source ds ON o.data_source_oid = ds.oid
				WHERE {$q_where}
SQL;
        try {
            $query = $this->getDataConnection()->runSql($sql);
        } catch (Throwable $e) {
            // If compatibility mode available, retry
            if ($this->useCompatibilityMode($e) === true) {
                return $this->loadObject($object);
            } else {
                throw $e;
            }
        }
        $res = $query->getResultArray();
        $query->freeResult();
        if ($res) {
            $row = $res[0];

            if ($row['app_alias'] === null) {
                throw new AppNotFoundError('Corrupted meta object "' . $row['app_alias'] . '" - app "' . $row['app_oid'] . '" not found!');
            }

            $object->setId($row['oid']);
            $object->setAlias($row['object_alias']);
            $object->setDataSourceId($row['data_source_oid']);
            $object->setNamespace($row['app_alias']);

            $object->setName($row['object_name']);

            $object->setLoadAttributeGroupsFromModel($row['has_attribute_groups'] == 1 ? true : false);
            if ($row['has_behaviors']) {
                $load_behaviors = true;
            }

            // Take care of inheritance: first the data source base object, than the
            // explicit parent if specified. Also avoid reccurrance with self-inheritance.
            // If an explicit parent is specified, load it first
            $parent = null;
            if ($row['parent_object_oid'] && $row['parent_object_oid'] !== $object->getId()) {
                $parent = $this->getModel()->getObject($row['parent_object_oid']);
            }

            // See if the data source has a base object. If so, double-check 
            // - that it was not already inherited by the parent object (should not inherit twice as this would register all behaviors twice too!) 
            // - that base inheritance is not turned off for this particular object 
            // In any case DO NOT register inherited behaviors just yet - wait until object properties
            // and attributes are overridden.
            $baseObject = null;
            if ($row['base_object_oid'] && $row['base_object_oid'] !== $object->getId() && ! ($parent && $parent->isExtendedFrom($row['base_object_oid'])) && ($row['inherit_data_source_base_object'] ?? 1)) {
                $baseObject = $this->getModel()->getObject($row['base_object_oid']);
                $object->extendFromObject($baseObject, false);
            }
            // Now that we handled the base object, we can extend from the explicit parent.
            // Still double check if it's the same object in case the user accidently specified
            // the same object as base and parent in the metamodel.
            if ($parent !== null && $parent !== $baseObject) {
                $object->extendFromObject($parent, false);
            }

            // Once we have extended from all parents, any calls to `$object->getAttribute()` will start
            // populating the caches inside the object, so from here to the end of the attribute initialization
            // no calls to `getAttribute()` should be made!!!

            // Overwrite inherited properties
            if (is_null($object->getDataAddress()) || $object->getDataAddress() === '' || (! is_null($row['data_address']) && ! $row['data_address'] == '')) {
                $object->setDataAddress($row['data_address']);
            }
            if (! is_null($row['readable_flag'])){
                $object->setReadable($row['readable_flag']);
            }
            if (! is_null($row['writable_flag'])){
                $object->setWritable($row['writable_flag']);
            }
            if (! $object->getShortDescription()) {
                $object->setShortDescription($row['short_description']);
            }
            if ($data_address_properties = UxonObject::fromJson($row['data_address_properties'])) {
                if (! $data_address_properties->isEmpty()) {
                    $object->setDataAddressProperties($data_address_properties);
                }
            }
            if ($default_editor_uxon = $row['default_editor_uxon']) {
                if ($default_editor_uxon !== null && $default_editor_uxon !== '' && $default_editor_uxon !== '{}') {
                    $object->setDefaultEditorUxon($default_editor_uxon);
                }
            }
        } else {
            if ($objectUid !== null) {
                throw new MetaObjectNotFoundError('Meta object with UID "' . $objectUid . '" not found!');
            } else {
                throw new MetaObjectNotFoundError('Meta object with alias "' . $object->getAliasWithNamespace() . '" not found!');
            }
        }

        $objectUid = $objectUid ?? HexadecimalNumberDataType::cast($object->getId());

        // select all attributes for this object
        $query = $this->getDataConnection()->runSql('
                /* Load attributes */
				SELECT
					a.*,
					' . $this->buildSqlUuidSelector('a.oid') . ' as oid,
					' . $this->buildSqlUuidSelector('a.object_oid') . ' as object_oid,
					' . $this->buildSqlUuidSelector('a.data_type_oid') . ' as data_type_oid,
					' . $this->buildSqlUuidSelector('a.related_object_oid') . ' as related_object_oid,
					' . $this->buildSqlUuidSelector('a.related_object_special_key_attribute_oid') . ' as related_object_special_key_attribute_oid,
					o.object_alias as rev_relation_alias
				FROM exf_attribute a LEFT JOIN exf_object o ON a.object_oid = o.oid
				WHERE a.object_oid = ' . $this->buildSqlEscapedUid($objectUid) . ' OR a.related_object_oid = ' . $this->buildSqlEscapedUid($objectUid));
        $res = $query->getResultArray();
        $query->freeResult();
        if ($res) {
            $relation_attrs = [];
            // use a for here instead of foreach because we want to extend the array from within the loop on some occasions
            $l = count($res);
            for ($i = 0; $i < $l; $i ++) {
                $row = $res[$i];
                // Only create attributes, that really belong to this object. Inherited attributes are already there.
                if ($row['object_oid'] == $object->getId()) {
                    // save the label attribute alias in object head
                    if ($row['object_label_flag']) {
                        $object->setLabelAttributeAlias($row['attribute_alias']);
                        // always add a LABEL attribute if it is not already called LABEL (widgets always need to show the LABEL!)
                        // IDEA why does the reference from the object then go to the original attribute instead of the extra
                        // created one?
                        if ($row['attribute_alias'] != MetaAttributeInterface::OBJECT_LABEL_ALIAS) {
                            $label_attribute = $row;
                            $label_attribute['attribute_alias'] = MetaAttributeInterface::OBJECT_LABEL_ALIAS;
                            $label_attribute['attribute_hidden_flag'] = '1';
                            $label_attribute['attribute_required_flag'] = '0';
                            $label_attribute['attribute_editable_flag'] = '0';
                            $label_attribute['attribute_writable_flag'] = '0';
                            // The special label attribute should not be marked as label because it then would be returned by get_label..(),
                            // which instead should return the original attribute
                            $label_attribute['object_label_flag'] = 0;
                            // If label and UID are one attribute, make sure the special LABEL attribute will not be treated as a second UID!
                            $label_attribute['object_uid_flag'] = '0';
                            // Auto-generated LABELs cannot be part of the default display
                            unset($label_attribute['default_display_order']);
                            // Auto-generated LABELs cannot be realtions
                            unset($label_attribute['related_object_oid']);
                            $res[] = $label_attribute;
                            $l ++;
                        }
                    }

                    // check if an attribute is marked as unique id for this object
                    if ($row['object_uid_flag']) {
                        $object->setUidAttributeAlias($row['attribute_alias']);
                    }

                    // check if the attribute is part of the default sorting
                    if ($row['default_sorter_order']) {
                        $sorter = DataSorterFactory::createEmpty($exface);
                        $sorter->setAttributeAlias($row['attribute_alias']);
                        $sorter->setDirection($row['default_sorter_dir']);
                        $object->getDefaultSorters()->add($sorter, $row['default_sorter_order']);
                    }

                    // populate attributes
                    $attr = $this->createAttributeFromDbRow($object, $row);

                    if ($row['object_uid_flag']) {
                        $attr->setSystem(true);
                    }

                    // Add the attribute to the object giving the alias as key explicitly, because automatic key generation will
                    // fail here in an infinite loop, because it uses get_relation_path(), etc.
                    // TODO Check if get_alias_with_relation_path() really will cause loops inevitably. If not, remove the explicit key
                    // here.
                    $object->addAttribute($attr);
                } else {
                    $attr = null;
                }

                // If the attribute is a relation, save it for later processing. We can't create relations here right away because we need to
                // instantiate all attributes first - otherwise we may not be able to find left keys of reverse relations!
                if (null !== ($row['related_object_oid'] ?? null)) {
                    $relation_attrs[] = [
                        'attr' => $attr,
                        'row' => $row
                    ];
                }
            }

            // Now the object has all its attributes - own and inherited ones. From now on it is safe to call
            // `$object->getAttribute()` and thus populate the internal alias caches.

            // Now populate the relations of the object 
            $parentObjIds = $object->getParentObjectsIds();
            foreach ($relation_attrs as $data) {
                $attr = $data['attr'];
                $row = $data['row'];

                // If we have a reverse (1-n) relation if the attribute belongs to another object and that
                // object is not being extended from. Otherwise it's a normal n-1 relation.
                $thisObjId = $object->getId();
                $attrObjId = $row['object_oid'];
                $attrBelongsToOtherObj = ($thisObjId !== $attrObjId && false === in_array($attrObjId, $parentObjIds));
                $attrIsSelfRelation = ($attrObjId === $row['related_object_oid']);

                // IDEA What if we also create relations between parent and inheriting objects. The 
                // inheriting object should probably get a direct relation to the parent. Would that 
                // be usefull for objects sharing attributes but using different data_addresses?
                switch (true) {
                    // Create reverse-relations for attributes belonging to other objects.
                    // NOTE: that a self-relation is a reverse-relation and a regular relation at the
                    // same time, so we add it here as a reverse relation and will add it as 
                    // a regular relation later on too!
                    case $attrBelongsToOtherObj === true || $attrIsSelfRelation === true:
                        if ($leftKeyId = $row['related_object_special_key_attribute_oid']) {
                            $leftKeyAttr = $object->getAttributes()->getByAttributeId($leftKeyId);
                        } else {
                            try {
                                $leftKeyAttr = $object->getUidAttribute();
                            } catch (MetaObjectHasNoUidAttributeError $e) {
                                if ($objectUid === $row['object_oid']) {
                                    throw new MetaRelationBrokenError($object, 'Self-relation "' . $row['attribute_alias'] . '" of object ' . $object->__toString() . ' broken: object has no UID attribute!');
                                }
                                try {
                                    $rightObject = $this->getModel()->getObjectById($row['object_oid']);
                                    $error = 'Broken relation "' . $row['attribute_alias'] . '" from ' . $rightObject->getAliasWithNamespace() . ' to ' . $object->getAliasWithNamespace() . ': ' . $e->getMessage();
                                } catch (\Throwable $ee) {
                                    throw new MetaModelLoadingFailedError('No relations to default key attribute of object ' . $object->getAliasWithNamespace() . ' possible: ' . $e->getMessage(), '70U52B4', $e);
                                }
                                throw new MetaRelationBrokenError($rightObject, $error, '70U52B4', $e);
                            }
                        }

                        if ($row['rev_relation_alias'] === '' || $row['rev_relation_alias'] === null) {
                            throw new MetaModelLoadingFailedError('Cannot create reverse relation for object ' . $object->__toString() . '. Relation with alias "' . $row['attribute_alias'] . '" (UID "' . $row['uid'] . '") from object with UID "' . $row['object_oid'] . '" not found: either the object is not there or its relation attribute is missing. Please repair the model!', '70UJ2GV');
                        }

                        $cardinality = RelationCardinalityDataType::fromValue($this->getWorkbench(), RelationCardinalityDataType::findCardinalityOfReverseRelation($row['relation_cardinality']));

                        $rel = new Relation(
                            $exface,
                            $cardinality,
                            $row['oid'], // relation id
                            $row['rev_relation_alias'], // relation alias
                            $row['attribute_alias'] ?? '', // relation modifier: the alias of the right key attribute
                            $object, // left object
                            $leftKeyAttr, // left key in the main object
                            $row['object_oid'], // right object UID
                            $row['oid'] // right object key attribute id
                        );

                        if ($row['delete_with_related_object'] == 1) {
                            $rel->setRightObjectToBeDeletedWithLeftObject(true);
                        }
                        if ($row['copy_with_related_object'] == 1) {
                            $rel->setRightObjectToBeCopiedWithLeftObject(true);
                        }

                        // Add the relation
                        $object->addRelation($rel);

                        // Check if the attribute is a self-relation. If so, do not break here, but
                        // continue adding a forward relation for it.
                        if ($attrIsSelfRelation === false) {
                            break;
                        }
                    case $attr !== null && $attrBelongsToOtherObj === false:
                        // At this point, we know, it is a direct relation. This can only happen if the object has a corresponding direct
                        // attribute. This is why the elseif($attr) is there.

                        // Relation cardinality in the DB is empty if it's a regular n-to-1 relation!
                        $cardinality = $row['relation_cardinality'] ? RelationCardinalityDataType::fromValue($exface, $row['relation_cardinality']) : RelationCardinalityDataType::N_TO_ONE($exface);

                        $rel = new Relation(
                            $exface,
                            $cardinality,
                            $attr->getId(), // relation id
                            $attr->getAlias(), // relation alias
                            '', // alias modifier allways empty for direct regular relations
                            $object, //  left object
                            $attr, // left key attribute
                            $row['related_object_oid'], // right object UID
                            $row['related_object_special_key_attribute_oid'] // related object key attribute (UID will be used if not set)
                        );

                        if ($row['delete_with_related_object'] == 1) {
                            $rel->setLeftObjectToBeDeletedWithRightObject(true);
                        }
                        if ($row['copy_with_related_object'] == 1) {
                            $rel->setLeftObjectToBeCopiedWithRightObject(true);
                        }

                        // Add the relation
                        $object->addRelation($rel);

                        break;
                }
            }
        }
        
        // Register inherited behaviors here since all modifications are complete now
        foreach ($object->getBehaviors() as $behavior) {
            $behavior->register();
        }
        
        // Load own behaviors if needed
        if ($load_behaviors) {
            $query = $this->getDataConnection()->runSql("
                /* Load behaviors */
				SELECT *, 
                    {$this->buildSqlUuidSelector('oid')} AS oid,
                    {$this->buildSqlUuidSelector('behavior_app_oid')} AS behavior_app_oid
                FROM exf_object_behaviors 
                WHERE object_oid = {$this->buildSqlEscapedUid($objectUid)}");
            $res = $query->getResultArray();
            $query->freeResult();
            if ($res) {
                foreach ($res as $row) {
                    $configUxon = UxonObject::fromJson($row['config_uxon'] ? $row['config_uxon'] : '{}');
                    $configUxon->setProperty('name', $row['name']);
                    if (intval($row['disabled_flag']) === 1) {
                        $configUxon->setProperty('disabled', true);
                    }
                    if ($row['priority'] !== null) {
                        $configUxon->setProperty('priority', $row['priority']);
                    }

                    $this->getWorkbench()->eventManager()->dispatch(
                        new OnBeforeMetaObjectBehaviorLoadedEvent(
                            $row['behavior'],
                            $row['oid'],
                            $row['behavior_app_oid'],
                            $object,
                            $configUxon
                        )
                    );

                    $behavior = BehaviorFactory::createFromUxon($object, $row['behavior'], $configUxon, $row['behavior_app_oid']);
                    $object->getBehaviors()->add($behavior, $row['oid']);
                }
            }
        }

        $this->getWorkbench()->eventManager()->dispatch(new OnMetaObjectLoadedEvent($object));

        return $object;
    }

    /**
     *
     * @param MetaObjectInterface $object
     * @param array $row
     * @return \exface\Core\CommonLogic\Model\CompoundAttribute|\exface\Core\CommonLogic\Model\Attribute
     */
    protected function createAttributeFromDbRow(MetaObjectInterface $object, array $row)
    {
        if (self::ATTRIBUTE_TYPE_COMPOUND === ($row['attribute_type'] ?? null)) {
            $attr = new CompoundAttribute($object, $row['attribute_name'], $row['attribute_alias']);
        } else {
            $attr = new Attribute($object, $row['attribute_name'], $row['attribute_alias']);
        }
        $attr->setId($row['oid']);
        if (null !== $val = ($row['data'] ?? null)){
            $attr->setDataAddress($val);
        }
        $attr->setDataAddressProperties(UxonObject::fromJson($row['data_properties'] ?? null));
        $attr->setRelationFlag(null !== ($row['related_object_oid'] ?? null));
        $attr->setDataType($row['data_type_oid']);
        $attr->setType($row['attribute_type']);

        if ($val = ($row['attribute_formatter'] ?? null)) {
            $attr->setCalculation($val);
        }

        $val = $row['default_editor_uxon'] ?? null;
        if ($val && $val !== '{}'){
            $attr->setDefaultEditorUxon($val);
        }
        $val = $row['default_display_uxon'] ?? null;
        if ($val && $val !== '{}'){
            $attr->setDefaultDisplayUxon($val);
        }
        $val = $row['custom_data_type_uxon'] ?? null;
        if ($val && $val !== '{}') {
            $attr->setCustomDataTypeUxon($val);
        }

        // Control flags
        if (null !== $val = ($row['attribute_readable_flag'] ?? null)){
            $attr->setReadable($val);
        }
        if (null !== $val = ($row['attribute_writable_flag'] ?? null)){
            $attr->setWritable($val);
        }
        if (null !== $val = ($row['attribute_required_flag'] ?? null)){
            $attr->setRequired($val);
        }
        if (null !== $val = ($row['attribute_editable_flag'] ?? null)){
            $attr->setEditable($val);
        }
        if (null !== $val = ($row['attribute_copyable_flag'] ?? ($row['attribute_editable_flag'] ?? null))){
            $attr->setCopyable($val);
        }
        if (null !== $val = ($row['attribute_hidden_flag'] ?? null)){
            $attr->setHidden($val);
        }
        if (null !== $val = ($row['attribute_sortable_flag'] ?? null)){
            $attr->setSortable($val);
        }
        if (null !== $val = ($row['attribute_filterable_flag'] ?? null)){
            $attr->setFilterable($val);
        }
        if (null !== $val = ($row['attribute_aggregatable_flag'] ?? null)){
            $attr->setAggregatable($val);
        }

        // Defaults
        $attr->setDefaultDisplayOrder($row['default_display_order'] ?? null);

        $val = $row['default_value'] ?? null;
        if ($val !== null && $val !== '') {
            $attr->setDefaultValue($val);
        }
        $val = $row['fixed_value'] ?? null;
        if ($val !== null && $val !== '') {
            $attr->setFixedValue($val);
        }
        if (null !== $val = ($row['attribute_formula'] ?? null)){
            $attr->setFormula($val);
        }
        $val = $row['default_sorter_dir'] ?? null;
        if ($val !== null && $val !== ''){
            $attr->setDefaultSorterDir($val);
        }
        if (null !== $val = ($row['default_aggregate_function'] ?? null)){
            $attr->setDefaultAggregateFunction($val);
        }
        if (null !== $val = ($row['value_list_delimiter'] ?? null)){
            $attr->setValueListDelimiter($val);
        }
        $val = $row['icon'] ?? null;
        if ($val !== null && $val !== '') {
            $attr->setIcon($val);
        }
        $val = $row['icon_set'] ?? null;
        if ($val !== null && $val !== '') {
            $attr->setIconSet($val);
        }
        $val = $row['abbreviation'] ?? null;
        if ($val !== null && $val !== '') {
            $attr->setAbbreviation($val);
        }

        // Descriptions
        $attr->setShortDescription($row['attribute_short_description']);

        return $attr;
    }

    /**
     * Builds an sql CASE WHEN-THEN-ELSE statement.
     *
     * @param string $sqlWhen
     * @param string $sqlThen
     * @param string $sqlElse
     * @return string
     */
    protected function buildSqlCaseWhenThenElse(string $sqlWhen, string $sqlThen, string $sqlElse) : string
    {
        return "(CASE WHEN {$sqlWhen} THEN {$sqlThen} ELSE {$sqlElse} END)";
    }

    /**
     *
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSources\ModelLoaderInterface::loadDataSource()
     */
    public function loadDataSource(DataSourceSelectorInterface $selector, DataConnectionSelectorInterface $connectionSelector = null) : DataSourceInterface
    {
        $exface = $selector->getWorkbench();

        if ($connectionSelector !== null) {
            // Join data source and connection on alias or UID depending on the type of connection selector
            // Note, that the alias needs to be wrapped in quotes and the UID does not!
            if (false === $connectionSelector->isUid()) {
                $joinConnectionOn = 'dc.alias = "' . MetamodelAliasDataType::cast($connectionSelector->toString(), true) . '"';
            } else {
                $joinConnectionOn = 'dc.oid = ' . $this->buildSqlEscapedUid(HexadecimalNumberDataType::cast($connectionSelector->toString()));
            }
        } else {
            $joinConnectionOn = "{$this->buildSqlCaseWhenThenElse('ds.custom_connection_oid IS NOT NULL', 'ds.custom_connection_oid', 'ds.default_connection_oid')} = dc.oid";
        }

        // If there is a user logged in, fetch his specific connctor config (credentials)
        $authToken = $exface->getSecurity()->getAuthenticatedToken();
        if ($authToken->isAnonymous() === false && $user_name = $authToken->getUsername()) {
            $joinUserCredentials = " LEFT JOIN (exf_data_connection_credentials dcc LEFT JOIN exf_user_credentials uc ON dcc.oid = uc.data_connection_credentials_oid INNER JOIN exf_user u ON uc.user_oid = u.oid AND u.username = '{$this->buildSqlEscapedString($user_name)}') ON dcc.data_connection_oid = dc.oid";
            $selectUserCredentials = ', dcc.data_connector_config AS user_connector_config';
        }

        if ($selector->isUid() === true) {
            $selectorFilter = "ds.oid = " . $this->buildSqlEscapedUid(HexadecimalNumberDataType::cast($selector->toString()));
            $joinDataSourceApp = '';
        } else {
            // Now we know, it's an alias
            // Check if it has a namespace. In older versions data sources did not have namespaced aliases, so
            // this if basically takes care of backwards compatibility. Currently this should not be possible!
            $alias = MetamodelAliasDataType::cast($selector->toString(), true);
            if (strpos($selector->toString(), AliasSelectorInterface::ALIAS_NAMESPACE_DELIMITER) === false) {
                $joinDataSourceApp = '';
                $selectorFilter = "ds.alias = '{$alias}'";
            } else {
                $joinDataSourceApp = 'INNER JOIN exf_app dsa ON ds.app_oid = dsa.oid';
                $selectorFilter = "ds.alias = '{$selector::stripNamespace($alias)}' AND dsa.app_alias = '{$selector->getAppAlias()}'";
            }
        }
        $sql = "
            /* Load data source */
			SELECT
				ds.name as data_source_name,
				ds.alias as data_source_alias,
				ds.custom_query_builder,
				ds.default_query_builder,
				ds.readable_flag AS data_source_readable,
				ds.writable_flag AS data_source_writable,
				dc.*,
                {$this->buildSqlUuidSelector('dc.oid')} AS data_connection_oid,
				dc.alias AS data_connection_alias,
				dc.name AS data_connection_name,
                dca.app_alias AS data_connection_app_alias
                {$selectUserCredentials}
			FROM exf_data_source ds 
                {$joinDataSourceApp}
                LEFT JOIN exf_data_connection dc ON {$joinConnectionOn}
                {$joinUserCredentials}
                LEFT JOIN exf_app dca ON dc.app_oid = dca.oid
			WHERE {$selectorFilter}";

        $query = $this->getDataConnection()->runSql($sql);
        $ds = $query->getResultArray();
        $query->freeResult();
        
        if (count($ds) > 1) {
            throw new RangeException('Multiple user credentials found for data source "' . $ds[0]['data_connection_alias'] . '" and user "' . $user_name . '"!', '6T4R8UM');
        } elseif (count($ds) != 1) {
            throw new DataSourceNotFoundError('Cannot find data source "' . $selector->toString() . '" in metamodel!', '6T4R97R');
        }
        $ds = $ds[0];

        $data_source = DataSourceFactory::createEmpty($selector);
        $data_source->setName($ds['data_source_name']);

        if (! is_null($ds['data_source_readable'])){
            $data_source->setReadable($ds['data_source_readable']);
        }
        if (! is_null($ds['data_source_writable'])){
            $data_source->setWritable($ds['data_source_writable'] && ! $ds['read_only_flag']);
        }

        // The query builder
        if (strtolower($data_source->getId()) === DataSourceSelector::METAMODEL_SOURCE_UID) {
            $data_source->setQueryBuilderAlias($this->getWorkbench()->getConfig()->getOption('METAMODEL.QUERY_BUILDER'));
        } else {
            $data_source->setQueryBuilderAlias($ds['custom_query_builder'] ? $ds['custom_query_builder'] : $ds['default_query_builder']);
        }

        if (! $ds['data_connection_alias']) {
            throw new DataSourceHasNoConnectionError($data_source, 'No data connection found for data source "' . $ds['data_source_name'] . '" (' . $ds['data_source_alias'] . ')');
        }

        // Give the data source a connection
        // First see, if the connection had been already loaded previously
        foreach ($this->connections_loaded as $conn) {
            if ($ds['data_connection_oid'] !== null && strcasecmp($conn->getId(), $ds['data_connection_oid']) === 0) {
                $data_source->setConnection($conn);
                return $data_source;
            }
        }

        // If not cached, instantiate the connection and put it into the cache
        $connection = $this->createDataConnectionFromDbRow($ds);
        $data_source->setConnection($connection);
        $this->connections_loaded[] = $connection;

        return $data_source;
    }

    /**
     *
     * @param array $row
     * @throws DataConnectionNotFoundError
     * @return DataConnectionInterface
     */
    protected function createDataConnectionFromDbRow(array $row) : DataConnectionInterface
    {
        try {
            $connectorSelector = new DataConnectorSelector($this->getWorkbench(), $row['data_connector']);
        } catch (\Throwable $e) {
            throw new DataConnectionNotFoundError('Invalid or missing connector prototype in data connection "' . $row['data_connection_name'] . '" (' . $row['data_connection_alias'] . ')!');
        }
        // Merge config from the connection and the user credentials
        $datatype = DataTypeFactory::createFromString($this->getWorkbench(), 'exface.Core.Encrypted');
        $configData = $row['data_connector_config'];
        if ($datatype->isValueEncrypted($configData)) {
            $configData = EncryptedDataType::decrypt(EncryptedDataType::getSecret($this->getWorkbench()), $configData, $datatype->getEncryptionPrefix());
        }
        $config = UxonObject::fromJson($configData);
        if ($row['user_connector_config'] !== null && $row['user_connector_config'] !== '' ) {
            $value = $row['user_connector_config'];
            try {
                if ($datatype->isValueEncrypted($value)) {
                    $value = EncryptedDataType::decrypt(EncryptedDataType::getSecret($this->getWorkbench()), $value, $datatype->getEncryptionPrefix());
                }
                UxonDataType::cast($value);
                $config = $config->extend(UxonObject::fromJson($value));
            } catch(\Throwable $e) {
                $this->getWorkbench()->getLogger()->logException($e);
            }
        }
        if (! empty($row['time_zone'])) {
            $config->setProperty('time_zone', $row['time_zone']);
        }
        // Instantiate the connection
        $connection = DataConnectionFactory::create(
            $connectorSelector,
            $config,
            $row['data_connection_oid'],
            $row['data_connection_alias'],
            $row['data_connection_app_alias'],
            $row['data_connection_name'],
            $row['read_only_flag']
        );
        return $connection;
    }

    /**
     *
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSources\ModelLoaderInterface::loadDataConnection()
     */
    public function loadDataConnection(DataConnectionSelectorInterface $selector) : DataConnectionInterface
    {
        foreach ($this->connections_loaded as $conn) {
            if ($conn->isExactly($selector)) {
                return $conn;
            }
        }

        $exface = $selector->getWorkbench();

        if ($selector->isUid()) {
            $filter = 'dc.oid = ' . $this->buildSqlEscapedUid(HexadecimalNumberDataType::cast($selector->toString()));
        } else {
            if ($selector->hasNamespace()) {
                $appAlias = MetamodelAliasDataType::cast($selector->getAppAlias(), true);
                $alias = MetamodelAliasDataType::cast(substr($selector->toString(), (strlen($appAlias)+1)));
                $filter = "dc.alias = '{$alias}' AND a.app_alias = '{$appAlias}'";
            } else {
                $filter = "dc.alias = '{$this->buildSqlEscapedString(MetamodelAliasDataType::cast($selector->toString()))}'";
            }
        }

        // If there is a user logged in, fetch his specific connctor config (credentials)
        $authToken = $exface->getSecurity()->getAuthenticatedToken();
        if ($authToken->isAnonymous() === false && $user_name = $authToken->getUsername()) {
            $join_user_credentials = " LEFT JOIN (exf_data_connection_credentials dcc LEFT JOIN exf_user_credentials uc ON dcc.oid = uc.data_connection_credentials_oid INNER JOIN exf_user u ON uc.user_oid = u.oid AND u.username = '{$this->buildSqlEscapedString($user_name)}') ON dcc.data_connection_oid = dc.oid";
            $select_user_credentials = ', dcc.data_connector_config AS user_connector_config';
        }

        // The following IF is needed to install SQL update 8 introducing new columns in the
        // data source table. If the updated had not yet been installed, these columns are
        // not selected.
        $sql = '
            /* Load connection */
			SELECT
				dc.*,
                ' . $this->buildSqlUuidSelector('dc.oid') . ' AS data_connection_oid,
				dc.alias AS data_connection_alias,
				dc.name AS data_connection_name,
                a.app_alias AS data_connection_app_alias' . $select_user_credentials . '
			FROM exf_data_connection dc
                ' . $join_user_credentials . '
                LEFT JOIN exf_app a ON dc.app_oid = a.oid
			WHERE ' . $filter;
        $query = $this->getDataConnection()->runSql($sql);
        $ds = $query->getResultArray();
        $query->freeResult();
        
        if (count($ds) > 1) {
            throw new RangeException('Multiple user credentials found for data connection "' . $selector . '" and user "' . $user_name . '"!', '6T4R8UM');
        } elseif (count($ds) != 1) {
            throw new RangeException('Cannot find data connection "' . $selector . '"!', '6T4R97R');
        }
        $ds = $ds[0];

        $conn = $this->createDataConnectionFromDbRow($ds);

        $this->connections_loaded[] = $conn;
        return $conn;
    }

    /**
     * Ensures that binary UID fields are selected as 0xNNNNN to be compatible with the internal binary notation in ExFace
     *
     * @param string $field_name
     * @return string
     */
    protected function buildSqlUuidSelector($field_name)
    {
        return 'CONCAT(\'0x\', LOWER(HEX(' . $field_name . ')))';
    }

    /**
     *
     * {@inheritdoc}
     * @see \exface\Core\Interfaces\DataSources\ModelLoaderInterface::getDataConnection()
     */
    public function getDataConnection()
    {
        return $this->data_connection;
    }

    /**
     *
     * {@inheritdoc}
     * @see \exface\Core\Interfaces\DataSources\ModelLoaderInterface::setDataConnection()
     */
    public function setDataConnection(DataConnectionInterface $connection)
    {
        if (! ($connection instanceof SqlDataConnectorInterface)) {
            throw new \RuntimeException('Incompatible connector "' . $connection->getPrototypeClassName() . '" used for the model loader "' . get_class($this) . '": expecting a connector implementing SqlDataConnectorInterface.');
        }
        $this->data_connection = $connection;
        return $this;
    }

    /**
     *
     * {@inheritdoc}
     * @see \exface\Core\Interfaces\DataSources\ModelLoaderInterface::loadObjectActions()
     */
    public function loadObjectActions(MetaObjectActionListInterface $empty_list)
    {
        $object_id_array = $empty_list->getMetaObject()->getParentObjectsIds();
        array_walk($object_id_array, ['\\' . HexadecimalNumberDataType::class, 'cast']);
        $object_id_list = implode(',', $object_id_array);
        $object_id_list = HexadecimalNumberDataType::cast($empty_list->getMetaObject()->getId()) . ($object_id_list ? ',' . $object_id_list : '');
        $sql_where = 'oa.object_oid IN (' . $object_id_list . ')';
        return $this->loadActionsFromModel($empty_list, $sql_where);
    }

    /**
     *
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSources\ModelLoaderInterface::loadAppActions()
     */
    public function loadAppActions(AppActionList $empty_list)
    {
        $sql_where = 'a.app_alias = "' . MetamodelAliasDataType::cast($empty_list->getApp()->getAliasWithNamespace(), true) . '"';
        return $this->loadActionsFromModel($empty_list, $sql_where);
    }

    /**
     *
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSources\ModelLoaderInterface::loadAction()
     */
    public function loadAction(AppInterface $app, $actionAlias, WidgetInterface $trigger_widget = null)
    {
        $appAlias = MetamodelAliasDataType::cast($app->getAliasWithNamespace(), true);
        $actionAlias = MetamodelAliasDataType::cast($actionAlias);
        $sqlWhere = "a.app_alias = '{$appAlias}' AND oa.alias = '{$actionAlias}'";
        $actions = $this->loadActionsFromModel(new AppActionList($app->getWorkbench(), $app), $sqlWhere, $trigger_widget);
        return $actions->getFirst();
    }

    /**
     *
     * @param ActionListInterface $action_list
     * @param string $sql_where
     * @return \exface\Core\CommonLogic\Model\ActionList
     */
    protected function loadActionsFromModel(ActionListInterface $action_list, $sql_where, WidgetInterface $trigger_widget = null)
    {
        $basket_aliases = ($action_list instanceof MetaObjectActionListInterface) ? $action_list->getObjectBasketActionAliases() : array();

        $query = $this->getDataConnection()->runSql('
                /* Load action */
				SELECT
					' . $this->buildSqlUuidSelector('oa.oid') . ' AS oid,
					' . $this->buildSqlUuidSelector('oa.object_oid') . ' AS object_oid,
					oa.action, 
					oa.alias, 
					oa.name, 
					oa.short_description, 
					oa.config_uxon, 
					oa.use_in_object_basket_flag, 
					a.app_alias
				FROM exf_object_action oa LEFT JOIN exf_app a ON a.oid = oa.action_app_oid
				WHERE ' . $sql_where);
        $res = $query->getResultArray();
        $query->freeResult();
        if ($res) {            
            foreach ($res as $row) {
                $action_uxon = UxonObject::fromAnything($row['config_uxon'] ?? '{}');
                $app = $action_list->getWorkbench()->getApp($row['app_alias']);
                $object = $action_list instanceof MetaObjectActionListInterface ? $action_list->getMetaObject() : $action_list->getWorkbench()->model()->getObjectById($row['object_oid']);

                if (! $action_uxon->hasProperty('name')) {
                    $action_uxon->setProperty('name', $row['name']);
                }
                if (! $action_uxon->hasProperty('hint') && $row['short_description'] !== null) {
                    $action_uxon->setProperty('hint', $row['short_description']);
                }

                $this->getWorkbench()->eventManager()->dispatch(new OnBeforeMetaObjectActionLoadedEvent($row['action'], $row['alias'], $app, $object, $action_uxon, $trigger_widget, $row['oid']));

                $a = ActionFactory::createFromModel($row['action'], $row['alias'], $app, $object, $action_uxon, $trigger_widget);

                $this->getWorkbench()->eventManager()->dispatch(new OnMetaObjectActionLoadedEvent($object, $a));

                $action_list->add($a);

                if ($row['use_in_object_basket_flag']) {
                    $basket_aliases[] = $a->getAliasWithNamespace();
                }
            }
        }

        if ($action_list instanceof MetaObjectActionListInterface) {
            $action_list->setObjectBasketActionAliases($basket_aliases);
        }

        return $action_list;
    }

    /**
     *
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSources\ModelLoaderInterface::getInstaller()
     */
    public function getInstaller()
    {
        if ($this->installer === null) {
            $coreAppSelector = new AppSelector($this->getDataConnection()->getWorkbench(), 'exface.Core');
            $installer = new AppInstallerContainer($coreAppSelector);

            // Init the SQL installer
            $modelConnection = $this->getDataConnection();
            $dbInstaller = new MySqlDatabaseInstaller($coreAppSelector);
            $dbInstaller
                ->setFoldersWithFunctions(['Functions'])
                ->setFoldersWithMigrations(['InitDB','Migrations'])
                ->setFoldersWithStaticSql(['Views'])
                ->setDataConnection($modelConnection);

            $installer->addInstaller($dbInstaller);
            $this->installer = $installer;
        }
        return $this->installer;
    }

    /**
     *
     *
     * @param MetaObjectInterface $object
     */
    public function loadAttribute(MetaObjectInterface $object, $attribute_alias)
    {
        return $object->getAttribute($attribute_alias);
    }

    /**
     *
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSources\ModelLoaderInterface::loadAttributeComponents()
     */
    public function loadAttributeComponents(CompoundAttributeInterface $attribute) : CompoundAttributeInterface
    {
        $attrId = HexadecimalNumberDataType::cast($attribute->getId());
        $query = $this->getDataConnection()->runSql("
            /* Load compound attribute */
            SELECT
                ac.*,
                {$this->buildSqlUuidSelector('ac.attribute_oid')} as attribute_oid,
                {$this->buildSqlUuidSelector('ac.compound_attribute_oid')} as compound_attribute_oid
            FROM exf_attribute_compound ac
            WHERE ac.compound_attribute_oid = {$this->buildSqlEscapedUid($attrId)}
            ORDER BY ac.sequence_index ASC
        ");
        $obj = $attribute->getObject();
        $relPath = $attribute->getRelationPath();
        foreach ($query->getResultArray() as $row) {
            $compAttr = $obj->getAttributes()->getByAttributeId($row['attribute_oid']);
            if (! $relPath->isEmpty()) {
                $compAttr = $compAttr->rebase($relPath);
            }
            $attribute->addComponentAttribute(
                $compAttr,
                $row['value_prefix'] ?? '',
                $row['value_suffix'] ?? ''
            );
        }
        $query->freeResult();
        return $attribute;
    }

    /**
     *
     *
     * @param MetaObjectInterface $object
     */
    public function loadRelation(MetaObjectInterface $object, $relation_alias)
    {
        return $object->getRelation($relation_alias);
    }

    /**
     *
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSources\ModelLoaderInterface::loadDataType()
     */
    public function loadDataType(DataTypeSelectorInterface $selector) : DataTypeInterface
    {
        $cache = $this->getDataTypeCache($selector);
        if (empty($cache) === true){
            $this->cacheDataType($selector);
            $cache = $this->getDataTypeCache($selector);
        }

        if (empty($cache)) {
            throw new DataTypeNotFoundError('No data type "' . $selector . '" found!');
        }

        if ($cache instanceof DataTypeInterface) {
            return $cache->copy();
        } elseif (! empty($cache)) {
            $uxon = UxonObject::fromJson($cache['config_uxon']);
            $uxon->setProperty('name', $cache['name']);
            if ($val = $cache['default_editor_uxon']) {
                $uxon->setProperty('default_editor_widget', UxonObject::fromJson($val));
            }
            if ($val = $cache['default_display_uxon']) {
                $uxon->setProperty('default_display_widget', UxonObject::fromJson($val));
            }
            if ($val = $cache['short_description']) {
                $uxon->setProperty('short_description', $val);
            }
            if ($val = $cache['validation_error_code']) {
                $uxon->setProperty('validation_error_code', $val);
            }
            if ($val = $cache['validation_error_text']) {
                $uxon->setProperty('validation_error_text', $val);
            }

            $this->getWorkbench()->eventManager()->dispatch(
                new OnBeforeDataTypeLoadedEvent(
                    $this->getWorkbench(),
                    $cache['prototype'],
                    $cache['data_type_alias'],
                    $cache['oid'],
                    $cache['app_alias'],
                    $uxon,
                )
            );
            
            $data_type = DataTypeFactory::createFromModel($cache['prototype'], $cache['data_type_alias'], $this->getWorkbench()->getApp($cache['app_alias']), $uxon);
            $this->data_types_by_uid[$cache['oid']] = $data_type;
            return $data_type;
        } else {
            throw new RuntimeException('Invalid cache state in the SqlModelLoader: unexpected "' . gettype($cache) . '" found in data type cache!');
        }
    }

    /**
     *
     * @param DataTypeSelectorInterface $selector
     * @return mixed
     */
    protected function getDataTypeCache(DataTypeSelectorInterface $selector)
    {
        if ($selector->isUid()){
            return $this->data_types_by_uid[$selector->toString()];
        } else {
            return $this->data_types_by_uid[$this->data_type_uids[$selector->toString()]];
        }
    }

    /**
     *
     * @param DataTypeSelectorInterface $selector
     * @return \exface\Core\ModelLoaders\SqlModelLoader
     */
    protected function cacheDataType(DataTypeSelectorInterface $selector)
    {
        if ($selector->isUid()){
            $where = 'dt.app_oid = (SELECT fd.app_oid FROM exf_data_type fd WHERE fd.oid = ' . $this->buildSqlEscapedUid(HexadecimalNumberDataType::cast($selector->toString())) . ')';
        } else {
            $where = "dt.app_oid = (SELECT fa.oid FROM exf_app fa WHERE fa.app_alias = '" . MetamodelAliasDataType::cast($selector->getAppAlias(), true) . "')";
        }
        $query = $this->getDataConnection()->runSql('
                /* Load data types */
				SELECT
					dt.*,
					' . $this->buildSqlUuidSelector('dt.oid') . ' as oid,
                    a.app_alias,
                    ve.code as validation_error_code,
                    ve.title as validation_error_text
				FROM exf_data_type dt LEFT JOIN exf_message ve ON dt.validation_error_oid = ve.oid LEFT JOIN exf_app a ON a.oid = dt.app_oid
				WHERE ' . $where);
        foreach ($query->getResultArray() as $row) {
            $this->data_types_by_uid[$row['oid']] = $row;
            $this->data_type_uids[$this->addNamespace($row['app_alias'], $row['data_type_alias'])] = $row['oid'];
        }
        $query->freeResult();
        return $this;
    }

    /**
     *
     * @param string $app_alias
     * @param string $instance_alias
     * @return string
     */
    protected function addNamespace(string $app_alias, string $instance_alias) : string
    {
        return $app_alias . AliasSelectorInterface::ALIAS_NAMESPACE_DELIMITER . $instance_alias;
    }

    /**
     *
     * @return ModelInterface
     */
    protected function getModel() : ModelInterface
    {
        return $this->getWorkbench()->model();
    }

    /**
     *
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\WorkbenchDependantInterface::getWorkbench()
     */
    public function getWorkbench()
    {
        return $this->selector->getWorkbench();
    }

    /**
     * Builds sql statement selecting and combining the values of given `sqlColumn` matching the `sqlFrom` and `sqlWhere` into one
     * into one, comma seperated, string.
     *
     * @param string $sqlColumn
     * @param string $sqlFrom
     * @param string $sqlWhere
     * @return string
     */
    protected function buildSqlGroupConcat(string $sqlColumn, string $sqlFrom, string $sqlWhere, string $delimiter = ',') : string
    {
        return <<<SQL
        
        SELECT GROUP_CONCAT({$sqlColumn}, '{$delimiter}')
        FROM {$sqlFrom}
        WHERE {$sqlWhere}
SQL;
    }

    /**
     *
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSources\ModelLoaderInterface::loadUserData()
     */
    public function loadUserData($userOrSelector) : UserInterface
    {
        if ($userOrSelector instanceof UserSelectorInterface) {
            if ($userOrSelector->isUsername()) {
                $user = UserFactory::createFromUsername($this->getWorkbench(), $userOrSelector->__toString(), false);
                return $this->loadUserData($user);
            } else {
                $user = null;
                $sqlWhere = "u.oid = {$this->buildSqlEscapedUid(HexadecimalNumberDataType::cast($userOrSelector->toString()))}";
            }
        } else {
            $user = $userOrSelector;
            if ($user->isAnonymous()) {
                $sqlWhere = "u.oid = " . $this->buildSqlEscapedUid(UserSelector::ANONYMOUS_USER_OID);
            } else {
                $sqlWhere = "UPPER(u.username) = '" . $this->buildSqlEscapedString(mb_strtoupper($user->getUsername())) . "'";
            }
        }
        $groupConcat = $this->buildSqlGroupConcat($this->buildSqlUuidSelector('uru.user_role_oid'), 'exf_user_role_users uru', 'uru.user_oid = u.oid');

        $sql = <<<SQL
/* Load user */
SELECT
    u.*,
    {$this->buildSqlUuidSelector('u.oid')} AS oid,
    (
        {$groupConcat}
    ) as role_oids
FROM
    exf_user u
WHERE
    {$sqlWhere}
SQL;

        $query = $this->getDataConnection()->runSql($sql);
        $rows = $query->getResultArray();
        $query->freeResult();

        switch (count($rows)) {
            case 0:
                throw new UserNotFoundError('No user "' . $user->getUsername() . '" exists in the metamodel.');
            case 1:
                $row = $rows[0];
                break;
            default:
                throw new UserNotUniqueError('More than one user exist in the metamodel for username "' . $user->getUsername() . '".');
        }

        if ($user === null) {
            $user = UserFactory::createFromUsername($this->getWorkbench(), $row['username'], false);
        }

        // Make sure, the username is exactly as it is saved in the DB - even if the user typed it in different
        // case when logging in!
        $user->setUsername($row['username']);

        // Set other user properties
        $user->setUid($row['oid']);
        $user->setLocale($row['locale']);
        $user->setFirstName($row['first_name']);
        $user->setLastName($row['last_name']);
        $user->setEmail($row['email']);
        $user->setDisabled(BooleanDataType::cast($row['disabled_flag']) ?? false);
        if ($row['password'] !== null) {
            $user->setPassword($row['password']);
        }
        if ($row['disabled_communication_flag'] !== null) {
            $user->setDisabledCommunication($row['disabled_communication_flag']);
        }
        if ($row['role_oids']) {
            foreach (explode(',', rtrim($row['role_oids'], ",")) as $roleUid) {
                if ($roleUid !== '') {
                    $user->addRoleSelector($roleUid);
                }
            }
        }

        return $user;
    }

    /**
     *
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSources\ModelLoaderInterface::loadAuthorizationPoints()
     */
    public function loadAuthorizationPoints() : array
    {
        $sql = <<<SQL
/* Load auth. points */
SELECT 
    apt.*, 
    {$this->buildSqlUuidSelector('apt.oid')} AS oid,
    {$this->buildSqlUuidSelector('apt.app_oid')} AS app_oid
FROM 
    exf_auth_point apt
SQL;

        $query = $this->getDataConnection()->runSql($sql);
        $result = $query->getResultArray();
        $query->freeResult();
        $array = [];
        foreach ($result as $row) {
            $authPoint = AuthorizationPointFactory::createFromSelector(new AuthorizationPointSelector($this->getWorkbench(), ltrim($row['class'], "\\")));
            $effect = trim($row['default_effect_local'] ?? '');
            $effect = $effect === '' ? trim($row['default_effect_in_app'] ?? '') : $effect;
            $algorithm = trim($row['combining_algorithm_local'] ?? '');
            $algorithm = $algorithm === '' ? trim($row['combining_algorithm_in_app'] ?? '') : $algorithm;
            $authPoint
                ->setName($row['name'])
                ->setUid($row['oid'])
                ->setDisabled(BooleanDataType::cast($row['disabled_flag']))
                ->setDefaultPolicyEffect(PolicyEffectDataType::fromValue($authPoint->getWorkbench(), $effect))
                ->setPolicyCombiningAlgorithm(PolicyCombiningAlgorithmDataType::fromValue($authPoint->getWorkbench(), $algorithm));
            $array[] = $authPoint;
        }
        return $array;
    }

    /**
     *
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSources\ModelLoaderInterface::loadAuthorizationPolicies()
     */
    public function loadAuthorizationPolicies(AuthorizationPointInterface $authPoint, UserImpersonationInterface $userOrToken) : AuthorizationPointInterface
    {
        // When called for the first time, load all policies for the given user to a cache-array indexed by 
        // UIDs of the authorization point. All subsequent calls for specific authorization points will then
        // use this array instead of querying the DB every time. This should be faster as most authorization
        // points will be required for every request anyway, so we simply save DB queries here.
        $username = $userOrToken->getUsername();
        if (null === $this->auth_policies_loaded || null === ($this->auth_policies_loaded[$username] ?? null)) {
            if ($userOrToken->isAnonymous()) {
                // Load all policies of the anonymous user
                // + all policies without a user group
                $anonymouseUserOid = UserSelector::ANONYMOUS_USER_OID;
                $userFilter = <<<SQL
                
        apol.target_user_role_oid IN (
            SELECT
                turu.user_role_oid
            FROM
                exf_user_role_users turu
            WHERE
                turu.user_oid = {$this->buildSqlEscapedUid($anonymouseUserOid)}
        )
        OR
SQL;
            } else {
                // Load all policies of this user's group
                // + all policies of the built-in group exface.Core.AUTHENTICATED
                // + all policies without a user group
                $authenticatedGroupOid = UserRoleSelector::AUTHENTICATED_USER_ROLE_UID;
                $userFilter = <<<SQL
            
        apol.target_user_role_oid IN (
            SELECT
                turu.user_role_oid
            FROM
                exf_user_role_users turu
                INNER JOIN exf_user u ON turu.user_oid = u.oid
            WHERE
                u.username = '{$this->buildSqlEscapedString($userOrToken->getUsername())}'
        )
        OR apol.target_user_role_oid = {$this->buildSqlEscapedUid($authenticatedGroupOid)}
        OR
SQL;
            }

            $sql = <<<SQL
/* Load policies */
SELECT
    apol.*,
    {$this->buildSqlUuidSelector('apol.auth_point_oid')} AS auth_point_oid,
    {$this->buildSqlUuidSelector('apol.target_page_group_oid')} AS target_page_group_oid,
    {$this->buildSqlUuidSelector('apol.target_user_role_oid')} AS target_user_role_oid,
    {$this->buildSqlUuidSelector('apol.target_object_oid')} AS target_object_oid,
    {$this->buildSqlUuidSelector('apol.target_object_action_oid')} AS target_object_action_oid,
    {$this->buildSqlUuidSelector('apol.target_app_oid')} AS target_app_oid,
    baction.alias AS target_object_action_alias,
    capp.app_alias AS target_object_action_app
FROM
    exf_auth_policy apol
LEFT JOIN exf_object_action baction ON apol.target_object_action_oid = baction.oid
LEFT JOIN exf_app capp ON baction.action_app_oid = capp.oid
WHERE
    apol.disabled_flag = 0
    AND (
        {$userFilter}
        apol.target_user_role_oid IS NULL
    )
SQL;
            $query = $this->getDataConnection()->runSql($sql);
            $rows = $query->getResultArray();
            $query->freeResult();
            $this->auth_policies_loaded[$username] = [];
            foreach ($rows as $row) {
                $this->auth_policies_loaded[$username][$row['auth_point_oid']][] = $row;
            }
        }

        foreach (($this->auth_policies_loaded[$username][$authPoint->getUid()] ?? []) as $row) {
            //make sure to not throw exception outside of the try catch as it would skip adding and evaluating any further policies!
            try {
                $action = null;
                if ($row['target_object_action_oid'] !== null && $row['target_action_class_path'] !== null && $row['target_action_class_path'] !== '') {
                    throw new RuntimeException('Invalid authorization policy configuration for "' . $row['name'] . '": policies cannot have object action and action prototype values at the same time!');
                }
                if ($row['target_action_class_path'] !== null && $row['target_action_class_path'] !== '') {
                    $action = $row['target_action_class_path'];
                } else if ($row['target_object_action_oid'] !== null) {
                    $action = $row['target_object_action_app'] . AliasSelectorInterface::ALIAS_NAMESPACE_DELIMITER . $row['target_object_action_alias'];
                }
                $authPoint->addPolicy(
                    [
                        PolicyTargetDataType::USER_ROLE => $row['target_user_role_oid'],
                        PolicyTargetDataType::PAGE_GROUP => $row['target_page_group_oid'],
                        PolicyTargetDataType::META_OBJECT => $row['target_object_oid'],
                        PolicyTargetDataType::ACTION => $action,
                        PolicyTargetDataType::APP => $row['target_app_oid'],
                        PolicyTargetDataType::FACADE => $row['target_facade_class_path'] ? $row['target_facade_class_path'] : null,
                    ],
                    PolicyEffectDataType::fromValue($this->getWorkbench(), $row['effect']),
                    $row['name'],
                    UxonObject::fromAnything($row['condition_uxon'] ?? [])
                );
            } catch (\Throwable $e) {
                $this->getWorkbench()->getLogger()->logException(new AuthorizationRuntimeError('Cannot load authorization policy "' . $row['name'] . '": ' . $e->getMessage(), null, $e), LoggerInterface::ALERT);
            }
        }

        return $authPoint;
    }

    /**
     *
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSources\ModelLoaderInterface::loadPage()
     */
    public function loadPage(UiPageSelectorInterface $selector, bool $ignoreReplacements = false) : UiPageInterface
    {
        if ($selector->isAlias()) {
            foreach ($this->pages_loaded as $uiPage) {
                if ($uiPage->getAliasWithNamespace() === $selector->toString()) {
                    return $uiPage;
                }
            }
            $where = "p.alias = '" . $this->buildSqlEscapedString($selector->toString()) . "'";
            $err = 'alias "' . $selector->toString() . '"';
        } elseif ($selector->isUid()) {
            if ($uiPage = $this->pages_loaded[$selector->toString()]) {
                return $uiPage;
            }
            $where = "p.oid = " . $this->buildSqlEscapedUid(HexadecimalNumberDataType::cast($selector->toString()));
            $err = 'UID "' . $selector->toString() . '"';
        } else {
            throw new UiPageNotFoundError('Unsupported page selector ' . $selector->toString() . '!');
        }

        $groupConcat = $this->buildSqlGroupConcat($this->buildSqlUuidSelector('pgp.page_group_oid'), 'exf_page_group_pages pgp', 'pgp.page_oid = p.oid');
        $query = $this->getDataConnection()->runSql("
/* Load page */
            SELECT 
                p.*,
                {$this->buildSqlUuidSelector('p.oid')} as oid,
                {$this->buildSqlUuidSelector('p.app_oid')} as app_oid,
                {$this->buildSqlUuidSelector('p.parent_oid')} as parent_oid,
                {$this->buildSqlUuidSelector('p.default_menu_parent_oid')} as default_menu_parent_oid,
                {$this->buildSqlUuidSelector('p.page_template_oid')} as page_template_oid,
                {$this->buildSqlUuidSelector('p.created_by_user_oid')} as created_by_user_oid,
                {$this->buildSqlUuidSelector('p.modified_by_user_oid')} as modified_by_user_oid,
                pt.facade_filepath, 
                pt.facade_uxon,
                (
                    {$groupConcat}
                ) as group_oids,
                (SELECT {$this->buildSqlUuidSelector('pwa.oid')} FROM exf_pwa pwa WHERE pwa.start_page_oid = p.oid AND pwa.active_flag = 1) AS pwa_oid
            FROM exf_page p 
                LEFT JOIN exf_page_template pt ON p.page_template_oid = pt.oid
            WHERE " . $where

        );
        $row = $query->getResultArray()[0];
        $query->freeResult();
        if (empty($row) === true) {
            throw new UiPageNotFoundError('UI Page with ' . $err . ' not found!');
        }

        $uiPage = UiPageFactory::createBlank($this->getWorkbench(), $row['alias']);
        $uiPage->setUid($row['oid']);
        if ($row['app_oid']) {
            $uiPage->setApp(SelectorFactory::createAppSelector($this->getWorkbench(), $row['app_oid']));
        }

        $uiPage->setName($row['name']);
        $uiPage->setDescription($row['description'] ?? '');
        $uiPage->setIntro($row['intro'] ?? '');
        if (null !== $val = $row['icon']) {
            $uiPage->setIcon($val);
        }
        if (null !== $val = $row['icon_set']) {
            $uiPage->setIconSet($val);
        }

        $uiPage->setMenuIndex(intval($row['menu_index']));
        $uiPage->setMenuVisible($row['menu_visible'] ? true : false);
        $uiPage->setMenuHome($row['menu_home'] ? true : false);
        $uiPage->setPublished($row['published'] ? true : false);

        if ($row['parent_oid']) {
            $uiPage->setParentPageSelector($row['parent_oid']);
        }

        $uiPage->setUpdateable($row['auto_update_with_app'] ? true : false);
        $uiPage->setReplacesPageSelector($row['replace_page_oid']);
        $uiPage->setContents($row['content'] ?? new UxonObject());

        // Model timestamps use the SQL connection timezone; UI pages use the PHP/workbench timezone.
        // otherwise with every conversion, the timezone would be incorrectly applied. adding/substracting the difference
        // A NULL connection timezone means both are already the same and cast() leaves the value unchanged.
        $uiPage->setCreatedOn(DateTimeDataType::cast($row['created_on'], false, $this->getDataConnection()->getTimeZone()));
        $uiPage->setCreatedByUserSelector($row['created_by_user_oid']);
        $uiPage->setModifiedOn(DateTimeDataType::cast($row['modified_on'], false, $this->getDataConnection()->getTimeZone()));
        $uiPage->setModifiedByUserSelector($row['modified_by_user_oid']);

        $uiPage->setFacadeSelector($row['facade_filepath']);
        if ($row['facade_uxon']) {
            $uiPage->setFacadeConfig(new UxonObject(json_decode($row['facade_uxon'], true)));
        }

        if ($row['default_menu_parent_oid'] !== null) {
            $uiPage->setParentPageSelectorDefault($row['default_menu_parent_oid']);
        }
        if ($row['default_menu_index'] !== null) {
            $uiPage->setMenuIndexDefault($row['default_menu_index']);
        }

        if ($row['group_oids']) {
            foreach (explode(',', $row['group_oids']) as $groupUid) {
                if ($groupUid !== '') {
                    $uiPage->addGroupSelector($groupUid);
                }
            }
        }

        if ($row['pwa_oid'] !== null) {
            $uiPage->setPWASelector($row['pwa_oid']);
        }

        $this->pages_loaded[$uiPage->getUid()] = $uiPage;

        $this->getWorkbench()->eventManager()->dispatch(new OnUiMenuItemLoadedEvent($uiPage));
        $this->getWorkbench()->eventManager()->dispatch(new OnUiPageLoadedEvent($uiPage));

        return $uiPage;
    }

    /**
     *
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSources\ModelLoaderInterface::loadPageTree()
     */
    public function loadPageTree(UiPageTree $tree) : array
    {
        if (empty($tree->getStartRootNodes())) {
            $rows = $this->loadPageTreeLevel();
            $nodes = [];
            foreach ($rows as $row) {
                try {
                    $rootNode = $this->loadPageTreeCreateNodeFromDbRow($row);
                    if(!$rootNode->isVisible()) {
                        continue;
                    }
                    
                    $nodes[] = $rootNode;
                    $this->nodes_loaded[$rootNode->getUid] = $rootNode;
                } catch (AccessDeniedError $e) {
                    //$this->getWorkbench()->getLogger()->logException($e, LoggerInterface::DEBUG);
                }
            }

            $tree->setStartRootNodes($nodes);
        }
        if ($tree->hasExpandPathToPage()) {
            return $this->loadPageTreeParentNodes($tree);
        } else {
            $treeRootNodes = $tree->getStartRootNodes();
            $nodes = [];
            foreach ($treeRootNodes as $rootNode) {
                $nodes[] = $this->loadPageTreeNodeSubNodes($rootNode, $tree->getExpandDepth());
            }
            return $nodes;
        }
    }

    /**
     *
     * @param array $row
     * @param UiPageTreeNodeInterface $parentNode
     * @return UiPageTreeNodeInterface
     */
    protected function loadPageTreeCreateNodeFromDbRow(array $row, UiPageTreeNodeInterface $parentNode = null) : UiPageTreeNodeInterface
    {
        $node = UiPageTreeFactory::createNode(
            $this->getWorkbench(),
            $row['alias'],
            $row['name'],
            $row['oid'],
            ($row['published'] ? true : false),
            $parentNode,
            $row['description'],
            $row['intro'],
            $row['icon'],
            $row['icon_set'],
            $row['group_oids'] ? explode(',', $row['group_oids']) : null,
            $row['app_oid']
        );

        // Keep tree-node timestamps consistent with fully loaded UI pages.
        $node->setCreatedOn(DateTimeDataType::cast($row['created_on'], false, $this->getDataConnection()->getTimeZone()));
        $node->setCreatedByUserSelector($row['created_by_user_oid']);
        $node->setModifiedOn(DateTimeDataType::cast($row['modified_on'], false, $this->getDataConnection()->getTimeZone()));
        $node->setModifiedByUserSelector($row['modified_by_user_oid']);
        $node->setMenuVisible($row['menu_visible']);

        $this->getWorkbench()->eventManager()->dispatch(new OnUiMenuItemLoadedEvent($node));

        return $node;
    }

    /**
     * Returns the root nodes for the given tree to a page set in `setExpandPathToPage` in the given tree
     *
     * @param UiPageTree $tree
     * @return array
     */
    protected function loadPageTreeParentNodes(UiPageTree $tree) : array
    {
        $treeRootNodes = $tree->getStartRootNodes();
        $orphanNodes = [];
        $loadedtree = $this->menu_trees_loaded[$tree->getExpandPathToPage()->getUid()];
        if ($loadedtree !== null && $loadedtree->isLoaded() === true && $loadedtree->getStartRootNodes() === $treeRootNodes) {
            return $loadedtree->getRootNodes();
        }
        $nodeId = $tree->getExpandPathToPage()->getUid();
        $oldNode = null;
        while ($nodeId !== null) {
            $parentNode = null;
            $parentNodeId = null;
            if ($this->nodes_loaded[$nodeId] !== null && $this->nodes_loaded[$nodeId]->getChildNodesLoaded() === true && $this->nodes_loaded[$nodeId]->hasParent() === true) {
                // if node is already loaded with its childs and also has a parentNode, no need to load it again
                $parentNode = $this->nodes_loaded[$nodeId];
                $parentNodeId = $parentNode->getParentNode()->getUid();
            } else {
                // load node and its childs
                $rows = $this->loadPageTreeLevel($nodeId);
                foreach ($rows as $row) {
                    if ($row['oid'] === $nodeId) {
                        if ($this->nodes_loaded[$row['oid']] !== null) {
                            // if node already was loaded before, take that
                            $parentNode = $this->nodes_loaded[$row['oid']];
                        } else {
                            try {
                                $parentNode = $this->loadPageTreeCreateNodeFromDbRow($row);
                                if($parentNode->isVisible()) {
                                    $this->nodes_loaded[$parentNode->getUid()] = $parentNode;
                                } else {
                                    $parentNode = null;
                                }
                            } catch (AccessDeniedError $e) {
                                // $this->getWorkbench()->getLogger()->logException($e, \exface\Core\Interfaces\Log\LoggerInterface::ERROR);
                                $parentNode = null;
                            }
                        }
                        $parentNodeId = $row['parent_oid'];
                        break;
                        // when parent node was created no need to search in the rest of the rows
                    }
                }
            }
            if ($parentNode === null || $parentNode->getChildNodesLoaded() === false) {
                foreach ($rows as $row) {
                    $rowId = $row['oid'] ?? null;
                    if ($rowId !== null && $rowId !== $nodeId) {
                        if ($this->nodes_loaded[$rowId] !== null && $this->nodes_loaded[$rowId]->getChildNodesLoaded() === true) {
                            // if the child node was already loaded before and also it's child, take that node
                            $childNode = $this->nodes_loaded[$rowId];
                            if ($parentNode !== null) {
                                $childNode->setParentNode($parentNode);
                            }
                        } else {
                            try {
                                $childNode = $this->loadPageTreeCreateNodeFromDbRow($row, $parentNode);
                                if(!$childNode->isVisible()) {
                                    continue;
                                }
                            } catch (AccessDeniedError $e) {
                                //$this->getWorkbench()->getLogger()->logException($e, LoggerInterface::DEBUG);
                                continue;
                            }
                        }
                        $this->nodes_loaded[$childNode->getUid()] = $childNode;
                        if ($parentNode !== null) {
                            $parentNode->addChildNode($childNode);
                            $parentNode->setChildNodesLoaded(true);
                        } else {
                            $orphanNodes[] = $childNode;
                        }
                    }
                }
                $this->nodes_loaded[($parentNode !== null ? $parentNode->getUid() : $parentNodeId)] = $parentNode;
            }

            switch (true) {
                // If the parent node (the one just loaded) is instantiated and it is one of the tree roots, replace 
                // the node in the tree roots with this one - because it has children loaded
                case $parentNode !== null && $tree->nodeInRootNodes($parentNode):
                    $nodeId = null;
                    for ($i = 0; $i < count($treeRootNodes); $i++) {
                        if ($treeRootNodes[$i]->getUid() === $parentNode->getUid()) {
                            $treeRootNodes[$i] = $parentNode;
                            break;
                        }
                    }
                    break;
                // If the current parent is not instantiated, but the previous one is
                // ... not sure, what exactly this does
                case $parentNode === null && $oldNode !== null:
                    $treeRootNodes[] = $oldNode;
                    $nodeId = null;
                    break;
                // Otherwise proceed with the next level
                default:
                    $nodeId = $parentNodeId;
                    $oldNode = $parentNode;
            }
        }

        // While we traverse up the tree, there may be nodes, that are accessible, but
        // their parents are not. They will be shown on the root level of the tree
        foreach ($orphanNodes as $orphan) {
            foreach ($treeRootNodes as $node) {
                if ($orphan->getUid() === $node->getUid()) {
                    continue 2;
                }
            }
            $treeRootNodes[] = $orphan;
        }

        $this->menu_trees_loaded[$tree->getExpandPathToPage()->getUid()] = $tree;
        return $treeRootNodes;
    }

    /**
     * Loads all subnodes for the given node till depth is reached. If depth is null, loads every subnode for given node.
     *
     * @param UiPageTreeNodeInterface $node
     * @param UiPageTreeNodeInterface[] $childNodes
     * @return UiPageTreeNodeInterface
     */
    protected function loadPageTreeNodeSubNodes(UiPageTreeNodeInterface $node, ?int $depth) : UiPageTreeNodeInterface
    {
        // no subnodes need to be loaded if depth is not null or greater than 0
        if (! ($depth === null || $depth > 0)) {
            return $node;
        }
        $childNodes = null;
        if ($this->nodes_loaded[$node->getUid()] !== null && $this->nodes_loaded[$node->getUid()]->getChildNodesLoaded() === true) {
            $childNodes = $this->nodes_loaded[$node->getUid()]->getChildnodes();
            $node->resetChildNodes();
            foreach ($childNodes as $childNode) {
                //load child nodes for child node if child node level is not wanted depth yet
                if ($depth === null || $depth - 1 > 0) {
                    $childNode = $this->loadPageTreeNodeSubNodes($childNode, $depth != null ? ($depth - 1) : NULL);
                }
                $childNode->setParentNode($node);
                $node->addChildNode($childNode);
            }
            $node->setChildNodesLoaded(true);
            $this->nodes_loaded[$node->getUid()] = $node;
            return $node;
        } else {
            // load data for 1 level of sub nodes if next sub level of the current node is wanted depth
            if (! ($depth === null || $depth - 1 >= 0)) {
                $rows = $this->loadPageTreeLevel($node->getUid());
            } else {
                // else load data for 2 sublevels right away
                $rows = $this->loadPageTreeLevel($node->getUid(), true);
            }
            $childIds = [];
            foreach ($rows as $row) {
                //build first level child nodes
                if ($row['parent_oid'] === $node->getUid()  && !in_array($row['oid'], $childIds)) {
                    if ($this->nodes_loaded[$row['oid']] !== null) {
                        $childNode = $this->nodes_loaded[$row['oid']];
                        $childIds[] = $childNode->getUid();
                        $node->addChildNode($childNode);
                    } else {
                        try {
                            $childNode = $this->loadPageTreeCreateNodeFromDbRow($row, $node);
                            if(!$childNode->isVisible()) {
                                continue;
                            }
                            $childIds[] = $childNode->getUid();
                            $node->addChildNode($childNode);
                            $this->nodes_loaded[$childNode->getUid()] = $childNode;
                        } catch (AccessDeniedError $e) {
                            //$this->getWorkbench()->getLogger()->logException($e, LoggerInterface::DEBUG);
                        }
                    }
                }
            }
            $node->setChildNodesLoaded(true);
            $childNodes = $node->getChildNodes();
        }

        // return node if wanted depth is level of child nodes
        if (! ($depth === null || $depth - 1 > 0)) {
            return $node;
        }

        $node->resetChildNodes();
        //build second level of child nodes
        foreach ($childNodes as $childNode) {
            foreach ($rows as $row) {
                if ($childNode->getUid() === $row['parent_oid']) {
                    if ($this->nodes_loaded[$row['oid']] !== null) {
                        $childChildNode = $this->nodes_loaded[$row['oid']];
                    } else {
                        try {
                            $childChildNode = $this->loadPageTreeCreateNodeFromDbRow($row, $childNode);
                            if(!$childChildNode->isVisible()) {
                                continue;
                            }
                        } catch (AccessDeniedError $e) {
                            //$this->getWorkbench()->getLogger()->logException($e, LoggerInterface::DEBUG);
                            continue;
                        }
                    }
                    //load sub levels for child child nodes if needed
                    if ($depth === null || $depth - 2 > 0) {
                        $childChildNode = $this->loadPageTreeNodeSubNodes($childChildNode, $depth != null ? ($depth - 2) : NULL);
                    }
                    $this->nodes_loaded[$childChildNode->getUid()] = $childChildNode;
                    $childNode->addChildNode($childChildNode);
                }
            }
            $childNode->setChildNodesLoaded(true);
            $this->nodes_loaded[$childNode->getUid()] = $childNode;
            $node->addChildNode($childNode);
        }
        $node->setChildNodesLoaded(true);
        return $node;
    }

    /**
     * Returns data for node with given `id` and all childs of that node, if `loadTwoLevels` is true returns data for two child levels for given `id` instead.
     *
     * @param string $sqlWhere
     * @return array
     */
    protected function loadPageTreeLevel(string $id = null, bool $loadTwoLevels = false) : array
    {
        $sqlWhere = '';
        if ($id === null) {
            $sqlWhere = "
            WHERE parent_oid IS NULL AND menu_visible = 1";
        } else {
            $id = HexadecimalNumberDataType::cast($id);
            $sqlWhere = "
            WHERE (oid = {$this->buildSqlEscapedUid($id)} OR parent_oid = {$this->buildSqlEscapedUid($id)}) AND menu_visible = 1";
        }
        $sqlOrder = "
            ORDER BY parent_oid ASC, menu_index ASC, name ASC";
        $groupConcat = $this->buildSqlGroupConcat($this->buildSqlUuidSelector('pgp.page_group_oid'), 'exf_page_group_pages pgp', 'pgp.page_oid = p.oid');
        $sql = "
            /* Load page tree */
            SELECT
                {$this->buildSqlUuidSelector('p.oid')} as oid,
                {$this->buildSqlUuidSelector('p.parent_oid')} as parent_oid,
                {$this->buildSqlUuidSelector('p.app_oid')} as app_oid,
                p.name,
                p.alias,
                p.description,
                p.intro,
                p.icon,
                p.icon_set,
                p.published,
                p.menu_index,
                p.menu_visible,
                p.created_on,
                {$this->buildSqlUuidSelector('p.created_by_user_oid')} as created_by_user_oid,
                p.modified_on,
                {$this->buildSqlUuidSelector('p.modified_by_user_oid')} as modified_by_user_oid,
                (
                    {$groupConcat}
                ) as group_oids
            FROM exf_page p";

        if ($loadTwoLevels === true) {
            $sqlUnionInnerWhere = '';
            if ($id === null) {
                $sqlUnionInnerWhere = $sqlWhere;
            } else {
                $sqlUnionInnerWhere = "
                WHERE parent_oid = {$this->buildSqlEscapedUid($id)} AND menu_visible = 1";
            }
            $sqlUnionWhere = "
               WHERE p.parent_oid IN (SELECT
	           oid
	           FROM exf_page {$sqlUnionInnerWhere}) AND menu_visible = 1";
            $sql .= "            
            {$sqlWhere}
            UNION ALL
                {$sql}
                {$sqlUnionWhere}";

        } else {
            $sql .= $sqlWhere;
        }

        $sql = "/*load UiPageTree Data*/" . $sql . $sqlOrder;
        $query = $this->getDataConnection()->runSql($sql);
        $rows = $query->getResultArray();
        $query->freeResult();
        return $rows;
    }

    /**
     *
     * @param string $string
     * @return string
     */
    protected function buildSqlEscapedString(string $string) : string
    {
        $string = strip_tags($string);
        if (function_exists('mb_ereg_replace')) {
            return mb_ereg_replace('[\x00\x0A\x0D\x1A\x22\x27\x5C]', '\\\0', $string);
        } else {
            return preg_replace('~[\x00\x0A\x0D\x1A\x22\x27\x5C]~u', '\\\$0', $string);
        }
    }

    /**
     * Turns our internal UID notation like 0x9854ad79a6754384 into a valid SQL piece
     * 
     * @param string $uid
     * @return string
     */
    protected function buildSqlEscapedUid(string $uid) : string
    {
        return $uid;
    }

    /**
     *
     * @param string $tableOrPredicateAlias
     * @return string
     */
    protected function escapeAlias(string $tableOrPredicateAlias) : string
    {
        return $tableOrPredicateAlias;
    }

    /**
     *
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSources\ModelLoaderInterface::loadMessageData()
     */
    public function loadMessageData(MessageInterface $message, bool $overwrite = false) : MessageInterface
    {
        $messageCode = MessageCodeDataType::cast($message->getCode());

        if (! array_key_exists($messageCode, $this->messages_loaded)) {
            $sql = <<<SQL
/* Load message */
SELECT 
        *,
        {$this->buildSqlUuidSelector('app_oid')} AS {$this->escapeAlias('app_oid')}
    FROM exf_message
    WHERE code = '{$messageCode}'
SQL;
            $query = $this->getDataConnection()->runSql($sql);
            $row = $query->getResultArray()[0];
            $query->freeResult();
            $this->messages_loaded[$messageCode] = $row;
        } else {
            $row = $this->messages_loaded[$messageCode];
        }

        if (empty($row)) {
            return $message;
        }
        
        $uxon = new UxonObject([
            'title' => $row['title']
        ]);
        if ($val = $row['hint']) {
            $uxon->setProperty('hint', $val);
        }
        if ($val = $row['description']) {
            $uxon->setProperty('description', $val);
        }
        if ($val = $row['docs_path']) {
            $uxon->setProperty('docs_path', $val);
        }
        
        $message->setAppSelector($row['app_oid']);
        $message->importUxonObject($uxon, [], $overwrite);

        $this->getWorkbench()->eventManager()->dispatch(new OnMessageLoadedEvent($message));
        return $message;
    }

    /**
     *
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSources\ModelLoaderInterface::loadApp()
     */
    public function loadApp($appOrSelector) : AppInterface
    {
        if ($this->apps_loaded === null) {
            $freshLoad = true;
            $sql = <<<SQL
/* Load app */
SELECT {$this->buildSqlUuidSelector('oid')} AS {$this->escapeAlias('UID')}, 
       app_alias AS {$this->escapeAlias('ALIAS')}, 
       app_name AS {$this->escapeAlias('NAME')}, 
       default_language_code AS {$this->escapeAlias('DEFAULT_LANGUAGE_CODE')}
    FROM exf_app;
SQL;
            $query = $this->getDataConnection()->runSql($sql);
            $this->apps_loaded = $query->getResultArray();
            $query->freeResult();
        } else {
            $freshLoad = false;
        }

        if ($appOrSelector instanceof AppSelectorInterface) {
            $selector = $appOrSelector;
            $app = null;
        } elseif ($appOrSelector instanceof AppInterface) {
            $selector = $appOrSelector->getSelector();
            $app = $appOrSelector;
        } else {
            throw new InvalidArgumentException('Invalid argument for ' . get_class($this) . '::getApp(): "' . get_class($appOrSelector) . '"! Expecting AppInterface or AppSelectorInterface');
        }

        $selectorStr = $selector->toString();
        $selectorIsUid = $selector->isUid();
        $rows = array_filter($this->apps_loaded, function($row) use ($selectorIsUid, $selectorStr) {
            if ($selectorIsUid) {
                return strcasecmp($row['UID'], $selectorStr) === 0;
            } else {
                return strcasecmp($row['ALIAS'], $selectorStr) === 0;
            }
        });
        if (empty($rows)) {
            // If the app is not found, refresh the cache in case it was just installed
            // (after the cache was read)
            if ($freshLoad === false) {
                $this->apps_loaded = null;
                return $this->loadApp($appOrSelector);
            }
            throw new AppNotFoundError('App "' . $selectorStr . '" not found in meta model!');
        }
        $row = reset($rows);

        if ($app === null) {
            $app = AppFactory::createFromAlias($row['ALIAS'], $this->getWorkbench());
        }

        $app->importUxonObject(UxonObject::fromArray($row, CASE_LOWER));

        return $app;
    }

    /**
     *
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSources\ModelLoaderInterface::loadCommunicationChannel()
     */
    public function loadCommunicationChannel(CommunicationChannelSelectorInterface $selector) : CommunicationChannelInterface
    {
        if ($selector->isAlias()) {
            if ($selector->hasNamespace()) {
                $appAlias = MetamodelAliasDataType::cast($selector->getAppAlias(), true);
                $alias = MetamodelAliasDataType::cast($selector::stripNamespace($selector->toString()));
                $selectorWhere = "cc.alias = '{$alias}' AND a.app_alias = '{$appAlias}'";
            } else {
                $alias = MetamodelAliasDataType::cast($selector->toString());
                $selectorWhere = "cc.alias = '{$alias}' AND cc.app_oid IS NULL";
            }
        } else {
            throw new CommunicationChannelNotFoundError('Cannot load communication channel "' . $selector->toString() . '" from model: this is not a valid alias!');
        }

        $sql = <<<SQL
/* Load communication channel */
SELECT 
    {$this->buildSqlUuidSelector('cc.oid')} AS {$this->escapeAlias('UID')},
    cc.name AS {$this->escapeAlias('NAME')},
    cc.alias AS {$this->escapeAlias('ALIAS')},
    a.app_alias AS {$this->escapeAlias('APP_ALIAS')},
    cc.message_default_uxon AS {$this->escapeAlias('MESSAGE_DEFAULT_UXON')},
    cc.message_prototype AS {$this->escapeAlias('MESSAGE_PROTOTYPE')},
    {$this->buildSqlUuidSelector('cc.data_connection_default_oid')} AS {$this->escapeAlias('DATA_CONNECTION_DEFAULT')},
    cdc.value AS {$this->escapeAlias('DATA_CONNECTION_CUSTOMIZED')},
    cc.mute_flag_default AS {$this->escapeAlias('MUTE_FLAG_DEFAULT')},
    cm.value AS {$this->escapeAlias('MUTE_FLAG_CUSTOMIZED')}
FROM
    exf_communication_channel cc
    LEFT JOIN exf_app a ON cc.app_oid = a.oid
    LEFT JOIN exf_customizing cdc ON cdc.table_name = 'exf_communication_channel' AND cdc.column_name = 'data_connection_oid' AND cdc.row_oid = cc.oid
    LEFT JOIN exf_customizing cm ON cm.table_name = 'exf_communication_channel' AND cm.column_name = 'mute_flag' AND cm.row_oid = cc.oid
WHERE {$selectorWhere}
SQL;

        $query = $this->getDataConnection()->runSql($sql);
        $rows = $query->getResultArray();
        $query->freeResult();
        $row = $rows[0] ?? null;

        if (count($rows) > 1) {
            throw new CommunicationChannelNotFoundError('Multiple communication channels found in model matching "' . $selector->toString() . '"!');
        }
        if (! is_array($row)) {
            throw new CommunicationChannelNotFoundError('No communication channel found in model matching "' . $selector->toString() . '"!');
        }

        $channel = CommunicationFactory::createChannelEmpty($selector);
        $channel->setName($row['NAME']);
        $channel->setMuted(BooleanDataType::cast($row['MUTE_FLAG_CUSTOMIZED'] ?? $row['MUTE_FLAG_DEFAULT']));
        $channel->setMessagePrototype($row['MESSAGE_PROTOTYPE']);
        if (null !== $val = $row['MESSAGE_DEFAULT_UXON']) {
            $channel->setMessageDefaults(UxonObject::fromJson($val));
        }
        if (null !== $val = ($row['DATA_CONNECTION_CUSTOMIZED'] ?? $row['DATA_CONNECTION_DEFAULT'])) {
            $channel->setConnection($val);
        }

        return $channel;
    }

    /**
     *
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSources\ModelLoaderInterface::loadCommunicationTemplates()
     */
    public function loadCommunicationTemplates(array $selectors) : array
    {
        if (empty($selectors)) {
            return [];
        }
        $ors = [];
        $selectorStrings = [];
        foreach ($selectors as $selector) {
            if (! ($selector instanceof CommunicationTemplateSelectorInterface)) {
                throw new CommunicationTemplateNotFoundError('Cannot load communication template "' . $selector . '" - it is not a valid template selector!');
            }
            $selectorStrings[$selector->toString()] = $selector;
            if ($selector->isAlias()) {
                if ($selector->hasNamespace()) {
                    $appAlias = MetamodelAliasDataType::cast($selector->getAppAlias(), true);
                    $alias = MetamodelAliasDataType::cast($selector::stripNamespace($selector->toString()));
                    $ors[] = "(ct.alias = '{$alias}' AND a.app_alias = '{$appAlias}')";
                } else {
                    $alias = MetamodelAliasDataType::cast($selector->toString());
                    $ors[] = "(ct.alias = '{$alias}' AND ct.app_oid IS NULL)";
                }
            } else {
                throw new CommunicationTemplateNotFoundError('Cannot load communication template "' . $selector->toString() . '" from model: this is not a valid alias!');
            }
        }
        $selectorWhere = implode(' OR ', $ors);

        $sql = <<<SQL
/* Load communication templates */
SELECT
    {$this->buildSqlUuidSelector('ct.oid')} AS {$this->escapeAlias('UID')},
    ct.name AS {$this->escapeAlias('NAME')},
    ct.alias AS {$this->escapeAlias('ALIAS')},
    a.app_alias AS {$this->escapeAlias('APP_ALIAS')},
    ct.message_uxon AS {$this->escapeAlias('MESSAGE_UXON')},
    CONCAT(cca.app_alias, '.', cc.alias) AS {$this->escapeAlias('CHANNEL_ALIAS')}
FROM
    exf_communication_template ct
    INNER JOIN exf_communication_channel cc ON cc.oid = ct.communication_channel_oid 
    LEFT JOIN exf_app a ON ct.app_oid = a.oid
    LEFT JOIN exf_app cca ON cca.oid = cc.app_oid
WHERE {$selectorWhere}
SQL;

        $query = $this->getDataConnection()->runSql($sql);
        $rows = $query->getResultArray();
        $query->freeResult();

        $tpls = [];
        foreach ($rows as $row) {
            $alias = ($row['APP_ALIAS'] ? $row['APP_ALIAS'] . AliasSelectorInterface::ALIAS_NAMESPACE_DELIMITER : '') . $row['ALIAS'];
            unset($selectorStrings[$row['UID']]);
            unset($selectorStrings[$alias]);
            $msgUxon = UxonObject::fromJson($row['MESSAGE_UXON']);
            $msgUxon->setProperty('channel', ltrim($row['CHANNEL_ALIAS'], "."));
            $tpls[] = CommunicationFactory::createTemplateFromUxon(new CommunicationTemplateSelector($this->getWorkbench(), $alias), new UxonObject([
                'uid' => $row['UID'],
                'name' => $row['NAME'],
                'message' => $msgUxon
            ]));
        }
        foreach ($selectorStrings as $sel) {
            throw new CommunicationTemplateNotFoundError('Cannot find communication template "' . $sel->toString() . '" in model!');
        }

        return $tpls;
    }

    /**
     *
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSources\ModelLoaderInterface::clearCache()
     */
    public function clearCache() : ModelLoaderInterface
    {
        $this->data_types_by_uid = [];
        $this->data_type_uids = [];
        $this->connections_loaded = [];
        $this->pages_loaded = [];
        $this->nodes_loaded = [];
        $this->menu_trees_loaded = [];
        $this->messages_loaded = [];
        $this->auth_policies_loaded = null;
        $this->apps_loaded = null;
        return $this;
    }

    /**
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSources\ModelLoaderInterface::loadAttributeGroups()
     */
    public function loadAttributeGroups(MetaObjectInterface $object) : MetaObjectInterface
    {
        if ($this->compatibilityMode['no_attribute_groups'] === true) {
            return $object;
        }

        $sql = <<<SQL
SELECT 
    ag.*,
    app.app_alias,
    {$this->buildSqlUuidSelector('ag.oid')} AS oid,
    {$this->buildSqlUuidSelector('ag.app_oid')} AS app_oid,
    (
        {$this->buildSqlGroupConcat($this->buildSqlUuidSelector('attribute_oid'), 'exf_attribute_group_attributes aga', 'aga.attribute_group_oid = ag.oid')}
    ) AS attribute_ids
FROM exf_attribute_group ag
    INNER JOIN exf_app app ON app.oid = ag.app_oid
WHERE ag.object_oid = {$this->buildSqlEscapedUid(HexadecimalNumberDataType::cast($object->getId()))}
SQL;

        try {
            $query = $this->getDataConnection()->runSql($sql);
            $rows = $query->getResultArray();
            $query->freeResult();
        } catch (Throwable $e) {
            // If compatibility mode available, retry
            if ($this->useCompatibilityMode($e) === true) {
                return $this->loadAttributeGroups($object);
            } else {
                throw $e;
            }
        }

        foreach ($rows as $row) {
            $group = AttributeGroupFactory::createForObject($object, $row['app_alias'] . AliasSelectorInterface::ALIAS_NAMESPACE_DELIMITER . $row['alias']);
            if ($row['attribute_ids'] !== null) {
                $uidList = explode(',', $row['attribute_ids']);
                // For some reason, the list of attributes UIDs has double commas ("0x123,,0x5454,"), which 
                // leads to empty array elements. This is why we need to array_filter below.
                $uidList = array_filter($uidList);
                foreach ($uidList as $attributeUid) {
                    $group->add($object->getAttributes()->getByAttributeId($attributeUid));
                }
            }
            $object->addAttributeGroup($group);
        }

        return $object;
    }

    /**
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\DataSources\ModelLoaderInterface::loadSnippet()
     */
    public function loadSnippet(UxonSnippetSelectorInterface $selector) : UxonSnippetInterface
    {
        if ($selector->isUid()) {
            $sqlWhere = "us.oid = {$this->buildSqlEscapedUid(HexadecimalNumberDataType::cast($selector->toString()))}";
        } else {
            $appAlias = MetamodelAliasDataType::cast($selector->getAppAlias(), true);
            $alias = MetamodelAliasDataType::cast(StringDataType::substringAfter($selector->toString(), $appAlias . AliasSelectorInterface::ALIAS_NAMESPACE_DELIMITER));
            $sqlWhere = "us.alias = '{$alias}'";
            $sqlWhere .= " AND app.app_alias = '{$appAlias}'";
        }
        $sql = <<<SQL
SELECT 
    us.*,
    app.app_alias,
    {$this->buildSqlUuidSelector('us.oid')} AS oid,
    {$this->buildSqlUuidSelector('us.app_oid')} AS app_oid
FROM exf_uxon_snippet us
    INNER JOIN exf_app app ON app.oid = us.app_oid
WHERE {$sqlWhere}
SQL;

        try {
            $query = $this->getDataConnection()->runSql($sql);
            $rows = $query->getResultArray();
            $query->freeResult();
        } catch (Throwable $e) {
            throw new MetaModelLoadingFailedError('Failed to load Uxon snippet "' . $selector->toString() . '" from model!', null, $e);
        }

        foreach ($rows as $row) {
            $uxon = UxonObject::fromJson($row['uxon']);
            $uxon->setProperty('name', $row['name']);

            $this->getWorkbench()->eventManager()->dispatch(
                new OnBeforeSnippetLoadedEvent(
                    $this->getWorkbench(),
                    $row['prototype'],
                    $row['oid'],
                    $row['alias'],
                    $row['app_alias'],
                    $uxon
                )
            );
            
            $snippet = UxonSnippetFactory::createFromPrototype($this->getWorkbench(), $row['prototype'], $row['alias'], $row['app_alias'], $uxon);
        }

        if ($snippet === null) {
            throw new UxonSnippetNotFoundError('UXON snippet "' . $selector->toString() . '" not found in model!');
        }

        return $snippet;
    }

    /**
     * Setup model loader compatibility mode if applicable fo given error - returns true if compatibility mode is set up or false if not applicable
     *
     * @param \Throwable $exception
     * @return bool
     */
    protected function useCompatibilityMode(Throwable $exception) : bool
    {
        $useCompatibility = false;
        switch (true) {
            case $this->compatibilityMode['no_attribute_groups'] !== true && mb_stripos($exception->getMessage(), 'exf_attribute_group'):
                $this->compatibilityMode['no_attribute_groups'] = true;
                $useCompatibility = true;
                break;
        }
        if ($useCompatibility === true) {
            $this->getWorkbench()->getLogger()->logException($exception);
        }
        return $useCompatibility;
    }

    /**
     * {@inheritDoc}
     * @see ModelLoaderInterface::loadMutations()
     */
    public function loadMutations(MutationPointInterface $mutationPoint, MutationTargetInterface $target) : array
    {
        if (null === $this->mutations_loaded) {
            $sql = <<<SQL
SELECT 
    m.*,
    mt.mutation_prototype_file,
    ms.enabled_flag AS enabled_flag_of_set
FROM exf_mutation m
    INNER JOIN exf_mutation_type mt ON mt.oid = m.mutation_type_oid
    INNER JOIN exf_mutation_set ms ON ms.oid = m.mutation_set_oid
-- WHERE JSON_VALUE(m.targets_json, '$."{$target->getTargetKey()}"') = '{$target->getTargetValue()}'
SQL;
            try {
                $query = $this->getDataConnection()->runSql($sql);
                $rows = $query->getResultArray();
                $query->freeResult();
            } catch (DataQueryFailedError $e) {
                $this->getWorkbench()->getLogger()->logException($e);
                return [];
            }
            $this->mutations_loaded = [];
            foreach ($rows as $row) {
                // Remove whitespaces from the keys because different SQL engines will handle them
                // differently: MySQL will add a whitespace after `:` and MS SQL will not.
                $cacheKey = str_replace(' ', '', $row['targets_json']);
                $this->mutations_loaded[$cacheKey][] = $row;
            }
        }
        $mutations = [];
        $cacheKey = '{"' . $target->getTargetKey() . '":"' . $target->getTargetValue() . '"}';
        foreach ($this->mutations_loaded[$cacheKey] ?? [] as $row) {
            $uxon = UxonObject::fromJson($row['config_uxon']);
            $uxon->setProperty('name', $row['name']);
            $file = $row['mutation_prototype_file'];
            $class = PhpFilePathDataType::findClassInFile($this->getWorkbench()->filemanager()->getPathToVendorFolder() . DIRECTORY_SEPARATOR . $file);
            /** @var \exface\Core\CommonLogic\Mutations\AbstractMutation $mutation */
            $mutation = new $class($this->getWorkbench(), $uxon);
            if (intval($row['enabled_flag']) === 0 || intval($row['enabled_flag_of_set']) === 0) {
                $mutation->setDisabled(true);
            }
            $mutations[] = $mutation;
        }
        return $mutations;
    }
}