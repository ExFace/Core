<?php
namespace exface\Core\Tests\PHPUnit\Unit\CommonLogic\DataSheets;

use exface\Core\CommonLogic\DataSheets\DataSheetJoinRules;
use exface\Core\CommonLogic\DataSheets\DataSheetMapper;
use exface\Core\CommonLogic\DataSheets\Mappings\DataJoinMapping;
use exface\Core\CommonLogic\Model\Model;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\CommonLogic\Workbench;
use exface\Core\DataConnectors\TransparentConnector;
use exface\Core\Events\DataSheet\OnBeforeReadDataEvent;
use exface\Core\Exceptions\DataSheets\DataMappingConfigurationError;
use exface\Core\Factories\ConditionGroupFactory;
use exface\Core\Factories\DataConnectionFactory;
use exface\Core\Factories\DataSheetFactory;
use exface\Core\Factories\MetaObjectFactory;
use exface\Core\Factories\TaskFactory;
use exface\Core\Interfaces\DataSheets\DataSheetInterface;
use exface\Core\Interfaces\Model\MetaObjectInterface;
use exface\Core\QueryBuilders\DummyQueryBuilder;
use exface\Core\Templates\Placeholders\TaskParamsPlaceholders;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Covers unsaved user input in data sheets: the flag itself, merging it in joins and protecting it in mappers.
 * 
 * Uses temporary objects in a real workbench without a persisted model. Every data source read is counted,
 * because user input must never be read again.
 * 
 * @author Miriam Seitz
 */
class DataSheetUserInputTest extends TestCase
{
    private Workbench $workbench;
    private MetaObjectInterface $object;
    private int $reads = 0;

    /**
     * {@inheritDoc}
     * @see TestCase::setUp()
     */
    protected function setUp() : void
    {
        $this->workbench = new Workbench(['SERVER.INSTALLATION_NAME' => 'user-input-test']);
        (new ReflectionProperty(Workbench::class, 'mm'))->setValue($this->workbench, new Model($this->workbench));
        $this->object = $this->createObject('user_input_rows', ['ID', 'A', 'B', 'NAME', 'EXTRA']);
        $this->object->setUidAttributeAlias('ID');
        $this->workbench->eventManager()->addListener(OnBeforeReadDataEvent::getEventName(), function (OnBeforeReadDataEvent $event) {
            $this->reads++;
            $event->preventRead(true);
        });
    }

    /**
     * {@inheritDoc}
     * @see TestCase::tearDown()
     */
    protected function tearDown() : void
    {
        MetaObjectFactory::clearCache(null, true, true);
    }

    /**
     * Creates a temporary object with string attributes.
     * 
     * @param string $name
     * @param string[] $aliases
     * @return MetaObjectInterface
     */
    private function createObject(string $name, array $aliases) : MetaObjectInterface
    {
        $connection = DataConnectionFactory::createFromPrototype($this->workbench, TransparentConnector::class);
        $object = MetaObjectFactory::createTemporary($this->workbench, $name, '', DummyQueryBuilder::class, $connection);
        foreach ($aliases as $alias) {
            MetaObjectFactory::addAttributeTemporary($object, $alias, $alias, $alias);
        }
        return $object;
    }

    /**
     * Creates a sheet whose structure exists even when there are no rows.
     *
     * @param string[] $columns
     * @param array[] $rows
     * @return DataSheetInterface
     */
    private function sheet(array $columns, array $rows = []) : DataSheetInterface
    {
        $sheet = DataSheetFactory::createFromObject($this->object);
        foreach ($columns as $alias) {
            $sheet->getColumns()->addFromExpression($alias);
        }
        return $sheet->addRows($rows);
    }

    /**
     * The flag is part of the sheet UXON, so it survives copy() and extract() too.
     */
    public function testUserInputSurvivesUxonCopyAndExtract() : void
    {
        $plain = $this->sheet(['ID', 'NAME'], [['ID' => '1', 'NAME' => 'x'], ['ID' => '2', 'NAME' => 'y']]);
        $this->assertFalse($plain->exportUxonObject()->hasProperty('user_input'));

        $input = $plain->copy()->setUserInput(true);
        $this->assertTrue($input->exportUxonObject()->getProperty('user_input'));
        $this->assertTrue(DataSheetFactory::createFromUxon($this->workbench, $input->exportUxonObject())->hasUserInput());
        $this->assertTrue($input->copy()->hasUserInput());
        $filter = ConditionGroupFactory::createAND($this->object)->addConditionFromString('NAME', 'y', '==');
        $extracted = $input->extract($filter);
        $this->assertSame(['2'], $extracted->getColumnValues('ID'));
        $this->assertTrue($extracted->hasUserInput());
        $this->assertFalse($plain->hasUserInput());
    }

    /**
     * Matched user values win - even NULL - while server keys and unmatched server rows stay.
     */
    public function testMergeRulesLetUserInputWinExceptKeys() : void
    {
        $server = $this->sheet(['ID', 'A', 'B', 'NAME', 'EXTRA'], [
            ['ID' => '1', 'A' => '1053', 'B' => 'x', 'NAME' => 'server', 'EXTRA' => 'kept'],
            ['ID' => '2', 'A' => '1051', 'B' => 'x', 'NAME' => 'new row', 'EXTRA' => 'kept']
        ]);
        $user = $this->sheet(['A', 'B', 'NAME'], [
            ['A' => 1053, 'B' => 'x', 'NAME' => null],
            ['A' => '9999', 'B' => 'x', 'NAME' => 'orphan']
        ])->setUserInput(true);
        $rules = fn (string $type) => DataSheetJoinRules::createForMerge()->addKeyPair('A', 'A')->addKeyPair('B', 'B')->setJoinType($type);

        $left = $server->copy()->join($user, $rules('left'));
        $this->assertSame(['1', '2'], $left->getColumnValues('ID'));
        $this->assertSame(['1053', '1051'], $left->getColumnValues('A'));
        $this->assertSame([null, 'new row'], $left->getColumnValues('NAME'));
        $this->assertSame(['kept', 'kept'], $left->getColumnValues('EXTRA'));
        $this->assertTrue($left->hasUserInput());

        $right = $server->copy()->join($user, $rules('right'));
        $this->assertSame(['1053', '9999'], $right->getColumnValues('A'));
        $this->assertSame([null, 'orphan'], $right->getColumnValues('NAME'));

        $this->assertFalse($server->copy()->join($server->copy(), $rules('left'))->hasUserInput());
    }

    /**
     * Mappers carry the flag over, never read an empty user input sheet and never refresh user input.
     */
    public function testMapperCarriesUserInputAndNeverRereadsIt() : void
    {
        $mapper = new DataSheetMapper($this->workbench);
        $mapper->setFromMetaObject($this->object)->setToMetaObject($this->object);
        $mapper->importUxonObject(new UxonObject([
            'inherit_columns' => false,
            'refresh_data_after_mapping' => true,
            'column_to_column_mappings' => [['from' => 'ID', 'to' => 'ID'], ['from' => 'NAME', 'to' => 'NAME']]
        ]));

        $result = $mapper->map($this->sheet(['ID', 'NAME'], [['ID' => '1', 'NAME' => 'edited']])->setUserInput(true));
        $this->assertSame(['edited'], $result->getColumnValues('NAME'));
        $this->assertTrue($result->hasUserInput());

        $empty = $mapper->map($this->sheet(['ID', 'NAME'])->setUserInput(true));
        $this->assertTrue($empty->isEmpty());
        $this->assertTrue($empty->hasUserInput());
        $this->assertSame(0, $this->reads);
    }

    /**
     * A user input join with a same-object mapper only needs the payload columns - the keys are added.
     */
    public function testUserInputJoinAddsMissingKeyMappings() : void
    {
        $prefill = $this->sheet(['ID', 'A', 'B', 'NAME', 'EXTRA'], [
            ['ID' => null, 'A' => 'a1', 'B' => 'b1', 'NAME' => 'edited', 'EXTRA' => 'stale']
        ])->setUserInput(true);
        $join = new DataJoinMapping($this->createSameObjectMapper(), new UxonObject([
            'join' => 'left',
            'join_on_columns' => [['left' => 'A', 'right' => 'A'], ['left' => 'B', 'right' => 'B']],
            'join_data_sheet' => $prefill->exportUxonObject()->toJson(),
            'join_data_sheet_mapper' => [
                'from_object_alias' => $this->object->getAliasWithNamespace(),
                'to_object_alias' => $this->object->getAliasWithNamespace(),
                'inherit_columns' => false,
                'column_to_column_mappings' => [['from' => 'NAME', 'to' => 'NAME']]
            ]
        ]));
        $server = $this->sheet(['ID', 'A', 'B', 'NAME', 'EXTRA'], [
            ['ID' => '7', 'A' => 'a1', 'B' => 'b1', 'NAME' => 'server', 'EXTRA' => 'fresh'],
            ['ID' => '8', 'A' => 'a2', 'B' => 'b1', 'NAME' => 'other', 'EXTRA' => 'fresh']
        ]);

        $result = $join->map($server, $server);
        $this->assertSame(['7', '8'], $result->getColumnValues('ID'));
        $this->assertSame(['edited', 'other'], $result->getColumnValues('NAME'));
        $this->assertSame(['fresh', 'fresh'], $result->getColumnValues('EXTRA'));
        $this->assertTrue($result->hasUserInput());
        $this->assertSame(0, $this->reads);
    }

    /**
     * Keys are only added for same-object mappers - a cross-object mapper must still map them explicitly.
     */
    public function testCrossObjectMapperStillRequiresKeyMappings() : void
    {
        $other = $this->createObject('user_input_other', ['A', 'NAME']);
        $join = new DataJoinMapping($this->createSameObjectMapper(), new UxonObject([
            'join_on_columns' => [['left' => 'A', 'right' => 'A']],
            'join_data_sheet' => [
                'object_alias' => $other->getAliasWithNamespace(),
                'columns' => [['attribute_alias' => 'A'], ['attribute_alias' => 'NAME']],
                'rows' => [['A' => 'a1', 'NAME' => 'edited']],
                'user_input' => true
            ],
            'join_data_sheet_mapper' => [
                'from_object_alias' => $other->getAliasWithNamespace(),
                'to_object_alias' => $this->object->getAliasWithNamespace(),
                'inherit_columns' => false,
                'read_missing_from_data' => false,
                'column_to_column_mappings' => [['from' => 'NAME', 'to' => 'NAME']]
            ]
        ]));
        $server = $this->sheet(['ID', 'A', 'NAME'], [['ID' => '7', 'A' => 'a1', 'NAME' => 'server']]);

        $this->expectException(DataMappingConfigurationError::class);
        $this->expectExceptionMessage('Missing JOIN key');
        $join->map($server, $server);
    }

    /**
     * A placeholder without data (e.g. on the first load) skips the join.
     */
    public function testEmptyPlaceholderSkipsJoin() : void
    {
        $join = new DataJoinMapping($this->createSameObjectMapper(), new UxonObject([
            'join_on_columns' => [['left' => 'A', 'right' => 'A']],
            'join_data_sheet' => ''
        ]));
        $server = $this->sheet(['ID', 'A', 'NAME'], [['ID' => '7', 'A' => 'a1', 'NAME' => 'server']]);

        $result = $join->map($server, $server);
        $this->assertSame($server, $result);
        $this->assertSame(['server'], $result->getColumnValues('NAME'));
        $this->assertFalse($result->hasUserInput());
    }

    /**
     * Prefill placeholders render as escaped data sheet JSON incl. the user input flag or as NULL without data.
     */
    public function testPrefillPlaceholderIsEscapedSheetJson() : void
    {
        $prefill = $this->sheet(['A', 'NAME'], [['A' => 'a1', 'NAME' => "quote \" and\nnewline"]])->setUserInput(true);
        $task = TaskFactory::createFromDataSheet($this->sheet(['A']));
        $resolver = (new TaskParamsPlaceholders($task))->setSanitizeAsUxon(true);
        $this->assertSame(['~task:prefill' => null], $resolver->resolve(['~task:prefill']));

        $task->setPrefillData($prefill);
        $rendered = $resolver->resolve(['~task:prefill'])['~task:prefill'];
        // The value must be safe inside a JSON string, so decode the string first and the sheet JSON afterwards
        $uxon = json_decode(json_decode('"' . $rendered . '"'), true);
        $this->assertTrue($uxon['user_input']);
        $this->assertSame([['A' => 'a1', 'NAME' => "quote \" and\nnewline"]], $uxon['rows']);
    }

    /**
     * Returns a mapper, that can host DataJoinMappings of the test object.
     * 
     * @return DataSheetMapper
     */
    private function createSameObjectMapper() : DataSheetMapper
    {
        $mapper = new DataSheetMapper($this->workbench);
        $mapper->setFromMetaObject($this->object)->setToMetaObject($this->object);
        return $mapper;
    }
}
