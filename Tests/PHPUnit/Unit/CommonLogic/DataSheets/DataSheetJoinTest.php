<?php
namespace exface\Core\Tests\PHPUnit\Unit\CommonLogic\DataSheets;

use exface\Core\CommonLogic\DataSheets\DataSheetJoinRules;
use exface\Core\CommonLogic\DataSheets\DataSheetMapper;
use exface\Core\CommonLogic\DataSheets\DataSheetSubsheet;
use exface\Core\CommonLogic\DataSheets\PivotSheet;
use exface\Core\CommonLogic\DataSheets\Mappings\DataFilterToColumnMapping;
use exface\Core\CommonLogic\DataSheets\Mappings\DataJoinMapping;
use exface\Core\CommonLogic\Model\Model;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\CommonLogic\Workbench;
use exface\Core\DataConnectors\TransparentConnector;
use exface\Core\DataTypes\NumberDataType;
use exface\Core\Exceptions\DataSheets\DataMappingFailedError;
use exface\Core\Exceptions\DataSheets\DataSheetJoinError;
use exface\Core\Exceptions\DataSheets\DataSheetMergeError;
use exface\Core\Exceptions\DataSheets\DataMappingConfigurationError;
use exface\Core\Factories\DataConnectionFactory;
use exface\Core\Factories\DataTypeFactory;
use exface\Core\Factories\ConditionGroupFactory;
use exface\Core\Factories\DataSheetFactory;
use exface\Core\Factories\MetaObjectFactory;
use exface\Core\Interfaces\DataSheets\DataSheetInterface;
use exface\Core\Interfaces\Log\LoggerInterface;
use exface\Core\Interfaces\Model\MetaObjectInterface;
use exface\Core\QueryBuilders\DummyQueryBuilder;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Exercises joins and filter broadcasting with real in-memory sheets and no persisted model.
 */
class DataSheetJoinTest extends TestCase
{
    private Workbench $workbench;
    private MetaObjectInterface $object;

    /**
     * {@inheritDoc}
     * @see TestCase::setUp()
     */
    protected function setUp() : void
    {
        $this->workbench = new Workbench(['SERVER.INSTALLATION_NAME' => 'join-test']);
        $property = new ReflectionProperty(Workbench::class, 'mm');
        $property->setAccessible(true);
        $property->setValue($this->workbench, new Model($this->workbench));
        $connection = DataConnectionFactory::createFromPrototype($this->workbench, TransparentConnector::class);
        $this->object = MetaObjectFactory::createTemporary($this->workbench, 'join_rows', '', DummyQueryBuilder::class, $connection);
        foreach (['ID', 'A', 'B', 'NAME', 'EXTRA'] as $alias) {
            MetaObjectFactory::addAttributeTemporary($this->object, $alias, $alias, $alias);
        }
        $this->object->setUidAttributeAlias('ID');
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
     * Replaces the logger of the test workbench by a mock to check logged exceptions.
     *
     * @param \PHPUnit\Framework\MockObject\Rule\InvocationOrder $expectedCalls
     * @return \PHPUnit\Framework\MockObject\Builder\InvocationMocker
     */
    private function mockLogger(\PHPUnit\Framework\MockObject\Rule\InvocationOrder $expectedCalls)
    {
        $logger = $this->createMock(LoggerInterface::class);
        $expectation = $logger->expects($expectedCalls)->method('logException');
        (new ReflectionProperty(Workbench::class, 'logger'))->setValue($this->workbench, $logger);
        return $expectation;
    }

    /**
     * Multiple key pairs are conjunctive and each match produces a row for every join type.
     *
     * @return void
     */
    public function testJoinTypesAndMultiplicity() : void
    {
        $left = $this->sheet(['ID', 'A', 'B', 'NAME'], [
            ['ID' => '1', 'A' => 'x', 'B' => 'y', 'NAME' => 'original'],
            ['ID' => '2', 'A' => 'x', 'B' => 'other', 'NAME' => 'unmatched']
        ]);
        $right = $this->sheet(['A', 'B', 'NAME', 'EXTRA'], [
            ['A' => 'x', 'B' => 'y', 'NAME' => 'replacement', 'EXTRA' => 'first'],
            ['A' => 'x', 'B' => 'y', 'NAME' => 'replacement', 'EXTRA' => 'second'],
            ['A' => 'new', 'B' => 'y', 'NAME' => 'template', 'EXTRA' => 'third']
        ]);
        foreach (['left', 'right', 'inner'] as $type) {
            $rules = (new DataSheetJoinRules())->addKeyPair('A', 'A')->addKeyPair('B', 'B')->setJoinType($type)->setOverwriteLeftValues(false);
            $result = $left->copy()->join($right, $rules);
            $this->assertSame($type === 'inner' ? 2 : 3, $result->countRows());
            $this->assertSame('original', $result->getCellValue('NAME', 0));
            $this->assertSame('original', $result->getCellValue('NAME', 1));
            $this->assertSame('1', $result->getCellValue('ID', 1));
            $this->assertSame('second', $result->getCellValue('EXTRA', 1));
            if ($type === 'right') {
                $this->assertNull($result->getCellValue('ID', 2));
                $this->assertSame('template', $result->getCellValue('NAME', 2));
            }
        }
        $this->assertSame(2, $left->countRows());
        $this->assertSame(3, $right->countRows());
    }

    /**
     * Original nulls, empty strings, zero and false are not replaced by joined defaults.
     *
     * @return void
     */
    public function testOriginalEmptyValuesWin() : void
    {
        foreach (['left', 'right', 'inner'] as $type) {
            foreach ([null, '', 0, false] as $value) {
                $left = $this->sheet(['A', 'NAME'], [['A' => 'x', 'NAME' => $value]]);
                $right = $this->sheet(['A', 'NAME'], [['A' => 'x', 'NAME' => 'default']]);
                $result = $left->join($right, (new DataSheetJoinRules('A', 'A'))->setJoinType($type)->setOverwriteLeftValues(false));
                $this->assertSame($value, $result->getCellValue('NAME', 0));
            }
        }
    }

    /**
     * Null keys do not match, including on an inner join.
     *
     * @return void
     */
    public function testNullKeysNeverMatch() : void
    {
        $left = $this->sheet(['A'], [['A' => null]]);
        $right = $this->sheet(['A'], [['A' => null]]);
        $this->assertSame(0, $left->copy()->join($right, (new DataSheetJoinRules('A', 'A'))->setJoinType('inner')->setMatchNullKeys(false))->countRows());
        $this->assertSame(1, $left->join($right, (new DataSheetJoinRules('A', 'A'))->setMatchNullKeys(false))->countRows());
    }

    /**
     * Merging rows without UIDs must not multiply them - e.g. calculated values for new rows before creating them.
     *
     * @return void
     */
    public function testMergeRowsWithoutUidsByPosition() : void
    {
        // Matching by position is unambiguous, so nothing is logged
        $this->mockLogger($this->never());
        $input = $this->sheet(['ID', 'A', 'NAME'], [
            ['ID' => '', 'A' => '1', 'NAME' => ''],
            ['ID' => '', 'A' => '2', 'NAME' => ''],
            ['ID' => '5', 'A' => '3', 'NAME' => '']
        ]);
        $calculated = $this->sheet(['ID', 'NAME'], [
            ['ID' => '', 'NAME' => 'one'],
            ['ID' => '', 'NAME' => 'two'],
            ['ID' => '5', 'NAME' => 'three']
        ]);
        $input->merge($calculated);
        $this->assertSame(['one', 'two', 'three'], $input->getColumns()->get('NAME')->getValues(false));
        $this->assertSame(['1', '2', '3'], $input->getColumns()->get('A')->getValues(false));
    }

    /**
     * Rows without UIDs, that cannot be matched by position, are still joined by UID like before - this
     * does not throw an error, but logs a warning because the rows may be duplicated.
     *
     * @return void
     */
    public function testMergeAmbiguousRowsWithoutUidsDoesNotThrow() : void
    {
        $this->mockLogger($this->once())->with(
            $this->callback(static fn (\Throwable $e) : bool => $e instanceof DataSheetMergeError && str_contains($e->getMessage(), 'cannot be matched unambiguously')),
            LoggerInterface::WARNING
        );
        $input = $this->sheet(['ID', 'NAME'], [['ID' => '', 'NAME' => ''], ['ID' => '', 'NAME' => '']]);
        $calculated = $this->sheet(['ID', 'NAME'], [['ID' => '', 'NAME' => 'one']]);
        $input->merge($calculated);
        $this->assertGreaterThan(0, $input->countRows());
        $this->assertContains('one', $input->getColumns()->get('NAME')->getValues(false));
    }

    /**
     * iPrefillWidgetTrait merges input data into prefill data and keeps working if that is ambiguous:
     * the merge does not throw errors for rows without UIDs.
     *
     * @return void
     */
    public function testMergeAsUsedByPrefillWidgetTrait() : void
    {
        // Rows with UIDs are matched by UID regardless of their order, existing values are kept. No warning here.
        $this->mockLogger($this->never());
        $prefill = $this->sheet(['ID', 'A'], [['ID' => '1', 'A' => 'a1'], ['ID' => '2', 'A' => 'a2']]);
        $fresh = $this->sheet(['ID', 'NAME'], [['ID' => '2', 'NAME' => 'n2'], ['ID' => '1', 'NAME' => 'n1']]);
        $prefill->merge($fresh, false);
        // The rows may be reordered, but every value stays with its UID
        $byUid = array_column($prefill->getRows(), 'A', 'ID');
        $byUidName = array_column($prefill->getRows(), 'NAME', 'ID');
        ksort($byUid);
        ksort($byUidName);
        $this->assertSame(['1' => 'a1', '2' => 'a2'], $byUid);
        $this->assertSame(['1' => 'n1', '2' => 'n2'], $byUidName);
        
        // A single new row without UID is matched with a single new row
        $newRow = $this->sheet(['ID', 'A'], [['ID' => '', 'A' => 'x']]);
        $newRow->merge($this->sheet(['ID', 'NAME'], [['ID' => '', 'NAME' => 'y']]));
        $this->assertSame(['y'], $newRow->getColumns()->get('NAME')->getValues(false));
        $this->assertSame(1, $newRow->countRows());
        
        // Multiple new rows, that cannot be matched, do not throw an error, but a warning is logged
        $this->mockLogger($this->once());
        $input = $this->sheet(['ID', 'A'], [['ID' => '', 'A' => '1'], ['ID' => '', 'A' => '2']]);
        $merged = $this->sheet(['ID', 'A'], [['ID' => '', 'A' => 'p']])->merge($input);
        $this->assertGreaterThan(0, $merged->countRows());
    }

    /**
     * CreateData with `ignore_related_objects_in_input_data` merges the created rows back into the full input data.
     *
     * @return void
     */
    public function testMergeAsUsedByCreateData() : void
    {
        $input = $this->sheet(['ID', 'A', 'NAME'], [
            ['ID' => '', 'A' => '1', 'NAME' => 'first'],
            ['ID' => '', 'A' => '2', 'NAME' => 'second']
        ]);
        $created = $input->copy();
        // The data source assigns UIDs to the clean sheet (dataCreate())...
        $created->getUidColumn()->setValues(['10', '20']);
        // ... CreateData copies them to the input data and merges both sheets
        $input->getUidColumn()->setValues(['10', '20']);
        $input->merge($created);
        $this->assertSame(['10', '20'], $input->getUidColumn()->getValues(false));
        $this->assertSame(['first', 'second'], $input->getColumns()->get('NAME')->getValues(false));
        $this->assertSame(2, $input->countRows());
    }

    /**
     * CallActionBehavior writes values of the action result into the event data without adding new columns.
     *
     * @return void
     */
    public function testMergeAsUsedByCallActionBehavior() : void
    {
        $event = $this->sheet(['ID', 'A'], [['ID' => '', 'A' => 'a'], ['ID' => '', 'A' => 'b']]);
        // The action result has the same rows in the same order, but already contains UIDs and more columns
        $result = $this->sheet(['ID', 'A', 'NAME'], [['ID' => '', 'A' => 'a2', 'NAME' => 'n1'], ['ID' => '', 'A' => 'b2', 'NAME' => 'n2']]);
        $event->merge($result, true, false);
        $this->assertSame(['a2', 'b2'], $event->getColumns()->get('A')->getValues(false));
        $this->assertNull($event->getColumns()->get('NAME'));
        $this->assertSame(2, $event->countRows());
        
        // Rows with UIDs are matched by UID even if the action returned them in a different order
        $event = $this->sheet(['ID', 'A'], [['ID' => '1', 'A' => 'a'], ['ID' => '2', 'A' => 'b']]);
        $result = $this->sheet(['ID', 'A'], [['ID' => '2', 'A' => 'b2'], ['ID' => '1', 'A' => 'a2']]);
        $event->merge($result, true, false);
        $this->assertSame(['a2', 'b2'], $event->getColumns()->get('A')->getValues(false));
    }

    /**
     * Empty sheets preserve normal join retention and unmatched right keys are copied to left keys.
     *
     * @return void
     */
    public function testEmptySidesAndDifferentKeyNames() : void
    {
        $empty = $this->sheet(['A', 'ID']);
        $right = $this->sheet(['B'], [['B' => 'new']]);
        $rules = (new DataSheetJoinRules('A', 'B'))->setJoinType('right')->setFillMissingCells(true);
        $result = $empty->copy()->join($right, $rules);
        $this->assertSame('new', $result->getCellValue('A', 0));
        $this->assertNull($result->getCellValue('ID', 0));
        $this->assertSame(0, $empty->join($this->sheet(['B']), $rules)->countRows());
        $this->assertSame(0, $right->join($empty, (new DataSheetJoinRules('B', 'A'))->setJoinType('right'))->countRows());
    }

    /**
     * Composite keys cannot collide through delimiter-containing values.
     *
     * @return void
     */
    public function testCompositeKeyEncoding() : void
    {
        $left = $this->sheet(['A', 'B'], [['A' => 'a|b', 'B' => 'c']]);
        $right = $this->sheet(['A', 'B'], [['A' => 'a', 'B' => 'b|c']]);
        $rules = (new DataSheetJoinRules())->addKeyPair('A', 'A')->addKeyPair('B', 'B')->setJoinType('inner');
        $this->assertSame(0, $left->join($right, $rules)->countRows());
    }

    /**
     * Copying unmatched keys uses the original right tuple even if key names cross.
     *
     * @return void
     */
    public function testUnmatchedCrossedKeyNames() : void
    {
        $left = $this->sheet(['A', 'B']);
        $right = $this->sheet(['A', 'B'], [['A' => 'one', 'B' => 'two']]);
        $rules = (new DataSheetJoinRules())->addKeyPair('A', 'B')->addKeyPair('B', 'A')->setJoinType('right');
        $result = $left->join($right, $rules);
        $this->assertSame(['A' => 'two', 'B' => 'one'], $result->getRow(0));
        $this->assertSame(['A' => 'one', 'B' => 'two'], $right->getRow(0));
    }

    /**
     * The left key type normalizes compatible scalar representations on both sides.
     *
     * @return void
     */
    public function testNumericKeyNormalization() : void
    {
        $left = $this->sheet(['A'], [['A' => 1]]);
        $left->getColumns()->get('A')->setDataType(DataTypeFactory::createFromPrototype($this->workbench, NumberDataType::class));
        $right = $this->sheet(['B'], [['B' => '1.00']]);
        $this->assertSame(1, $left->join($right, (new DataSheetJoinRules('A', 'B'))->setJoinType('inner')->setNormalizeKeys(true))->countRows());
    }

    /**
     * Joining user-modified data must not mark it safe to reread as fresh source data.
     *
     * @return void
     */
    public function testPreservesModifiedInputState() : void
    {
        $left = $this->sheet(['A'], [['A' => 'one']])->setFresh(false);
        $right = $this->sheet(['A'], [['A' => 'one']])->setFresh(true);
        $this->assertFalse($left->join($right, new DataSheetJoinRules('A', 'A'))->isFresh());
        $this->assertFalse($left->isFresh());
        $this->assertTrue($right->isFresh());
    }

    /**
     * Even empty sheets must declare their key columns.
     *
     * @return void
     */
    public function testMissingKeyIsAnError() : void
    {
        $this->expectException(DataSheetJoinError::class);
        $this->sheet(['A'])->join($this->sheet(['B']), new DataSheetJoinRules('A', 'A'));
    }

    /**
     * The old constructor remains usable by the new rules consumer.
     *
     * @return void
     */
    public function testRulesPreserveLegacyKeys() : void
    {
        $rules = new DataSheetJoinRules('A', 'B');
        $this->assertSame([['left' => 'A', 'right' => 'B']], $rules->getKeyPairs());
        $this->assertSame('left', $rules->getJoinType());
        $this->expectException(\exface\Core\Exceptions\InvalidArgumentException::class);
        $rules->addKeyPair('ID', 'ID');
    }

    /**
     * Both public methods mutate their left input and honor identical rules.
     *
     * @return void
     */
    public function testJoinLeftAndJoinUseTheSameRules() : void
    {
        $strictRules = (new DataSheetJoinRules('A', 'B'))
            ->setOverwriteLeftValues(false)
            ->setNormalizeKeys(true)
            ->setCaseSensitive(true)
            ->setMatchNullKeys(false);
        foreach ([new DataSheetJoinRules('A', 'B'), $strictRules] as $rules) {
            $left = $this->sheet(['A', 'NAME'], [
                ['A' => 'KEY', 'NAME' => 'original'],
                ['A' => null, 'NAME' => 'null-key'],
                ['A' => 'same', 'NAME' => null]
            ]);
            $right = $this->sheet(['B', 'NAME', 'EXTRA'], [
                ['B' => 'key', 'NAME' => 'replacement', 'EXTRA' => 'first'],
                ['B' => '', 'NAME' => 'empty-key', 'EXTRA' => 'second'],
                ['B' => 'same', 'NAME' => 'default', 'EXTRA' => 'third'],
                ['B' => 'same', 'NAME' => 'duplicate', 'EXTRA' => 'fourth']
            ]);
            $result = $left->copy();
            $this->assertSame($result, $result->join($right, $rules));
            $this->assertSame($left, $left->joinLeft($right, null, null, '', $rules));
            $this->assertSame($result->getRows(), $left->getRows());
            $this->assertSame(4, $left->countRows());
            $this->assertSame($rules->getOverwriteLeftValues() ? 'replacement' : 'original', $left->getCellValue('NAME', 0));
            $this->assertSame($rules->getMatchNullKeys() ? 'empty-key' : 'null-key', $left->getCellValue('NAME', 1));
            $this->assertSame($rules->getOverwriteLeftValues() ? 'default' : null, $left->getCellValue('NAME', 2));
        }
    }

    /**
     * All retention modes update only the left sheet and preserve its source bookkeeping.
     *
     * @return void
     */
    public function testJoinMutatesOnlyLeftAndPreservesSourceState() : void
    {
        foreach (['left', 'right', 'inner'] as $type) {
            $left = $this->sheet(['A', 'NAME'], [
                ['A' => 'same', 'NAME' => 'original'],
                ['A' => 'missing', 'NAME' => 'unmatched']
            ])->setFresh(true)->setCounterForRowsInDataSource(50);
            $left->getColumns()->get('NAME')->setFresh(false);
            $stamp = $left->getFreshStamp();
            $right = $this->sheet(['B', 'EXTRA'], [
                ['B' => 'same', 'EXTRA' => 'first'],
                ['B' => 'same', 'EXTRA' => 'second'],
                ['B' => 'new', 'EXTRA' => 'third']
            ])->setFresh(true)->setCounterForRowsInDataSource(80);
            $rightBefore = $right->exportUxonObject()->toArray();
            $rightStamp = $right->getFreshStamp();
            $rules = (new DataSheetJoinRules('A', 'B'))->setJoinType($type);

            $this->assertSame($left, $left->join($right, $rules));
            $this->assertSame($type === 'inner' ? 2 : 3, $left->countRows());
            $this->assertSame('second', $left->getCellValue('EXTRA', 1));
            $this->assertSame(50, $left->countRowsInDataSource());
            $this->assertSame($stamp, $left->getFreshStamp());
            $this->assertFalse($left->getColumns()->get('NAME')->isFresh());
            $this->assertTrue($left->getColumns()->get('EXTRA')->isFresh());
            $this->assertSame($rightBefore, $right->exportUxonObject()->toArray());
            $this->assertSame($rightStamp, $right->getFreshStamp());
            $this->assertSame(80, $right->countRowsInDataSource());
            $this->assertTrue($right->isFresh());
        }
    }

    /**
     * Subclasses of DataSheet inherit join() and work as left and right side.
     *
     * @return void
     */
    public function testSubsheetAndPivotSheetInheritJoin() : void
    {
        $parent = $this->sheet(['ID']);
        $subsheet = new DataSheetSubsheet($this->object, $parent, 'A', 'ID');
        $subsheet->getColumns()->addFromExpression('A');
        $subsheet->getColumns()->addFromExpression('NAME');
        $subsheet->addRows([['A' => 'k1', 'NAME' => 'original'], ['A' => 'k2', 'NAME' => 'unmatched']]);
        $right = $this->sheet(['B', 'EXTRA'], [['B' => 'k1', 'EXTRA' => 'joined']]);

        $result = $subsheet->join($right, (new DataSheetJoinRules('A', 'B'))->setFillMissingCells(true));
        $this->assertSame($subsheet, $result);
        $this->assertInstanceOf(DataSheetSubsheet::class, $result);
        $this->assertSame(2, $subsheet->countRows());
        $this->assertSame('joined', $subsheet->getCellValue('EXTRA', 0));
        $this->assertNull($subsheet->getCellValue('EXTRA', 1));
        $this->assertSame($parent, $subsheet->getParentSheet());

        $pivot = new PivotSheet($this->object);
        $pivot->getColumns()->addFromExpression('A');
        $pivot->getColumns()->addFromExpression('NAME');
        $pivot->addRows([['A' => 'k1', 'NAME' => 'original']]);
        $this->assertSame($pivot, $pivot->join($right, new DataSheetJoinRules('A', 'B')));
        $this->assertSame('joined', $pivot->getCellValue('EXTRA', 0));
        $this->assertSame('original', $pivot->getCellValue('NAME', 0));

        $plain = $this->sheet(['B', 'NAME'], [['B' => 'k1', 'NAME' => 'plain']]);
        $plain->join($this->sheet(['A', 'EXTRA'], [['A' => 'k1', 'EXTRA' => 'from-pivot']]), new DataSheetJoinRules('B', 'A'));
        $this->assertSame('from-pivot', $plain->getCellValue('EXTRA', 0));
    }

    /**
     * Copying before a join isolates both the original rows and column definitions.
     *
     * @return void
     */
    public function testExplicitCopyKeepsOriginalSheetUnchanged() : void
    {
        $left = $this->sheet(['A'], [['A' => 'one']])->setFresh(true);
        $original = $left->exportUxonObject()->toArray();
        $right = $this->sheet(['B', 'EXTRA'], [['B' => 'one', 'EXTRA' => 'joined']]);

        $result = $left->copy()->join($right, new DataSheetJoinRules('A', 'B'));

        $this->assertNotSame($left, $result);
        $this->assertSame('joined', $result->getCellValue('EXTRA', 0));
        $this->assertSame($original, $left->exportUxonObject()->toArray());
        $this->assertNull($left->getColumns()->get('EXTRA'));
        $this->assertTrue($left->isFresh());
    }

    /**
     * Right-only rows supply fresh values even when no left row matches.
     *
     * @return void
     */
    public function testRightOnlyJoinedColumnsAreFresh() : void
    {
        $left = $this->sheet(['A'])->setFresh(true);
        $right = $this->sheet(['B', 'EXTRA'], [['B' => 'one', 'EXTRA' => 'joined']])->setFresh(true);
        $rules = (new DataSheetJoinRules('A', 'B'))->setJoinType('right');

        $this->assertSame($left, $left->join($right, $rules));
        $this->assertSame('joined', $left->getCellValue('EXTRA', 0));
        $this->assertTrue($left->getColumns()->get('EXTRA')->isFresh());
        $this->assertTrue($left->isFresh());
    }

    /**
     * No-key legacy joins remain positional and update this sheet.
     *
     * @return void
     */
    public function testLegacyRowIndexJoin() : void
    {
        $left = $this->sheet(['NAME'], [['NAME' => 'one'], ['NAME' => 'two']]);
        $right = $this->sheet(['NAME'], [['NAME' => 'right-one'], ['NAME' => 'right-two']]);
        $this->assertSame($left, $left->joinLeft($right));
        $this->assertSame(['right-one', 'right-two'], $left->getColumnValues('NAME'));
    }

    /**
     * Unsupported positional retention uses its own error, not the incomplete-key message.
     *
     * @return void
     */
    public function testRowIndexJoinReportsRetentionConstraint() : void
    {
        foreach (['right', 'inner'] as $type) {
            $left = $this->sheet(['NAME'], [['NAME' => 'left']]);
            $right = $this->sheet(['NAME'], [['NAME' => 'right']]);
            try {
                $left->join($right, (new DataSheetJoinRules())->setJoinType($type));
                $this->fail('A row-index join cannot use ' . $type . ' retention.');
            } catch (DataSheetJoinError $error) {
                $this->assertSame('89375QL', $error->getAlias());
                $this->assertStringContainsString('left retention without a relation path', $error->getMessage());
                $this->assertSame(['left'], $left->getColumnValues('NAME'));
            }
        }
    }

    /**
     * JoinLeft must not silently ignore a conflicting row-retention setting.
     *
     * @return void
     */
    public function testJoinLeftRejectsRightRetention() : void
    {
        $this->expectException(DataSheetJoinError::class);
        $this->sheet(['A'])->joinLeft($this->sheet(['B']), null, null, '', (new DataSheetJoinRules('A', 'B'))->setJoinType('right'));
    }

    /**
     * Aggregators are rejected when no aggregate-like operation would use them.
     *
     * @return void
     */
    public function testUnusedAggregatorsAreRejected() : void
    {
        $rules = new DataSheetJoinRules('A', 'B', null, ['B' => new \exface\Core\CommonLogic\Model\Aggregator($this->workbench, 'COUNT')]);
        $this->expectException(DataSheetJoinError::class);
        $this->sheet(['A'])->join($this->sheet(['B']), $rules);
    }

    /**
     * Legacy aggregated keys still collect right rows before the shared engine matches them.
     *
     * @return void
     */
    public function testLegacyAggregateLikeJoin() : void
    {
        $left = $this->sheet([]);
        $key = $left->getColumns()->addFromExpression('A:LIST_DISTINCT');
        $left->addRow([$key->getName() => 'one,two']);
        $right = $this->sheet(['A', 'NAME'], [
            ['A' => 'one', 'NAME' => 'first'],
            ['A' => 'two', 'NAME' => 'second']
        ]);
        $rules = new DataSheetJoinRules($key->getName(), 'A', null, [
            'NAME' => new \exface\Core\CommonLogic\Model\Aggregator($this->workbench, 'LIST_DISTINCT(,)')
        ]);
        $copy = $left->copy()->join($right, $rules);
        $left->joinLeft($right, null, null, '', $rules);
        $this->assertSame($copy->getRows(), $left->getRows());
        $this->assertSame('first,second', $left->getColumns()->getByExpression('NAME:LIST_DISTINCT(,)')->getValue(0));
        $this->assertSame(2, $right->countRows());
    }

    /**
     * Key expressions resolve to actual column names for matching and right-only key projection.
     *
     * @return void
     */
    public function testJoinKeysAcceptExpressionsAndCustomColumnNames() : void
    {
        foreach (['left', 'right'] as $type) {
            $left = $this->sheet([]);
            $left->getColumns()->addFromExpression('A', 'LEFT_KEY');
            $left->addRow(['LEFT_KEY' => 'one']);
            $right = $this->sheet(['NAME']);
            $right->getColumns()->addFromExpression('B', 'RIGHT_KEY');
            $right->addRows([
                ['RIGHT_KEY' => 'one', 'NAME' => 'matched'],
                ['RIGHT_KEY' => 'two', 'NAME' => 'right-only']
            ]);
            $rules = (new DataSheetJoinRules('A', 'B'))->setJoinType($type);
            $result = $left->copy()->join($right, $rules);
            $this->assertSame('matched', $result->getCellValue('NAME', 0));
            if ($type === 'left') {
                $this->assertSame($result->getRows(), $left->joinLeft($right, 'A', 'B', '', $rules)->getRows());
            } else {
                $this->assertSame('two', $result->getCellValue('LEFT_KEY', 1));
            }
        }
    }

    /**
     * Aggregated key expressions work even when their column names are sanitized.
     *
     * @return void
     */
    public function testAggregateLikeJoinAcceptsKeyExpressions() : void
    {
        $left = $this->sheet([]);
        $key = $left->getColumns()->addFromExpression('A:LIST_DISTINCT');
        $left->addRow([$key->getName() => 'one,two']);
        $right = $this->sheet(['A', 'NAME'], [
            ['A' => 'one', 'NAME' => 'first'],
            ['A' => 'two', 'NAME' => 'second']
        ]);
        $rules = new DataSheetJoinRules('A:LIST_DISTINCT', 'A', null, [
            'NAME' => new \exface\Core\CommonLogic\Model\Aggregator($this->workbench, 'LIST_DISTINCT(,)')
        ]);
        foreach (['join', 'joinLeft'] as $method) {
            $result = $method === 'join'
                ? $left->copy()->join($right, $rules)
                : $left->copy()->joinLeft($right, null, null, '', $rules);
            $this->assertSame('first,second', $result->getColumns()->getByExpression('NAME:LIST_DISTINCT(,)')->getValue(0));
        }
        $this->assertSame(2, $right->countRows());
    }

    /**
     * Same-object validation uses a dedicated join message even for empty sheets.
     *
     * @return void
     */
    public function testSameObjectRequirementUsesJoinMessage() : void
    {
        $connection = DataConnectionFactory::createFromPrototype($this->workbench, TransparentConnector::class);
        $otherObject = MetaObjectFactory::createTemporary($this->workbench, 'other_join_rows', '', DummyQueryBuilder::class, $connection);
        $right = DataSheetFactory::createFromObject($otherObject);
        try {
            $this->sheet([])->join($right, (new DataSheetJoinRules())->setRequireSameObject(true));
            $this->fail('A join requiring the same object must reject different objects.');
        } catch (DataSheetJoinError $error) {
            $this->assertSame('89375QJ', $error->getAlias());
        }
    }

    /**
     * Same-object validation does not enable key requirements or missing-cell filling.
     *
     * @return void
     */
    public function testSameObjectRequirementAllowsSparsePositionalJoin() : void
    {
        $left = $this->sheet(['NAME'], [['NAME' => 'first'], ['NAME' => 'second']]);
        $right = $this->sheet(['EXTRA'], [['EXTRA' => 'joined']]);
        $left->join($right, (new DataSheetJoinRules())->setRequireSameObject(true));
        $this->assertSame('joined', $left->getCellValue('EXTRA', 0));
        $this->assertArrayNotHasKey('EXTRA', $left->getRow(1));
    }

    /**
     * In-place joins must not mark unrelated stale columns fresh as a side effect of row assembly.
     *
     * @return void
     */
    public function testLegacyJoinPreservesUntouchedColumnFreshness() : void
    {
        $left = $this->sheet(['A', 'NAME'], [['A' => 'x', 'NAME' => 'original']]);
        $left->getColumns()->get('NAME')->setFresh(false);
        $right = $this->sheet(['B'], [['B' => 'x']]);
        $left->joinLeft($right, 'A', 'B');
        $this->assertFalse($left->getColumns()->get('NAME')->isFresh());
        $this->assertTrue($left->getColumns()->get('B')->isFresh());
    }

    /**
     * Cross-object relation joins share the engine and null right columns only for unmatched rows.
     *
     * @return void
     */
    public function testRelationRulesAreHonoredByBothEntryPoints() : void
    {
        $connection = DataConnectionFactory::createFromPrototype($this->workbench, TransparentConnector::class);
        $related = MetaObjectFactory::createTemporary($this->workbench, 'related_rows', '', DummyQueryBuilder::class, $connection);
        MetaObjectFactory::addAttributeTemporary($related, 'ID', 'ID', 'ID');
        MetaObjectFactory::addAttributeTemporary($related, 'NAME', 'Name', 'NAME');
        $related->setUidAttributeAlias('ID');
        $key = $this->object->getAttribute('A');
        $key->setRelationFlag(true);
        $this->object->addRelation(new \exface\Core\CommonLogic\Model\Relation(
            $this->workbench,
            \exface\Core\DataTypes\RelationCardinalityDataType::N_TO_ONE($this->workbench),
            $key->getId(),
            'A',
            '',
            $this->object,
            $key,
            $related->getId()
        ));
        $left = $this->sheet(['A', 'A__NAME'], [
            ['A' => 'one', 'A__NAME' => 'old'],
            ['A' => 'missing', 'A__NAME' => 'stale']
        ]);
        $right = DataSheetFactory::createFromObject($related);
        $right->getColumns()->addFromExpression('ID');
        $right->getColumns()->addFromExpression('NAME');
        $right->addRow(['ID' => 'one', 'NAME' => 'related']);
        $rules = new DataSheetJoinRules('A', 'ID', \exface\Core\Factories\RelationPathFactory::createFromString($this->object, 'A'));
        $copy = $left->copy()->join($right, $rules);
        $left->joinLeft($right, null, null, '', $rules);
        $this->assertSame($copy->getRows(), $left->getRows());
        $this->assertSame('related', $left->getCellValue('A__NAME', 0));
        $this->assertNull($left->getCellValue('A__NAME', 1));
        $this->assertSame('NAME', $right->getColumns()->get('NAME')->getExpressionObj()->toString());
    }

    /**
     * Individual flags configure the same comparison and overwrite logic for both APIs.
     *
     * @return void
     */
    public function testSmallRuleVariations() : void
    {
        $left = $this->sheet(['A', 'NAME'], [['A' => 'Key', 'NAME' => 'original']]);
        $right = $this->sheet(['B', 'NAME'], [['B' => 'key', 'NAME' => 'replacement']]);
        $rules = (new DataSheetJoinRules('A', 'B'))->setCaseSensitive(true);
        $this->assertSame('original', $left->join($right, $rules)->getCellValue('NAME', 0));
        $rules->setCaseSensitive(false)->setOverwriteLeftValues(false);
        $this->assertSame('original', $left->join($right, $rules)->getCellValue('NAME', 0));
        $rules->setOverwriteLeftValues(true);
        $this->assertSame('replacement', $left->join($right, $rules)->getCellValue('NAME', 0));
    }

    /**
     * Same-object check, key-pair requirement and null-filling can be toggled independently.
     *
     * @return void
     */
    public function testIndependentStructureFlags() : void
    {
        $strict = (new DataSheetJoinRules('A', 'B'))
            ->setRequireSameObject(true)
            ->setRequireKeyPair(true)
            ->setFillMissingCells(true);
        $this->assertTrue($strict->getRequireSameObject());
        $this->assertTrue($strict->getRequireKeyPair());
        $this->assertTrue($strict->getFillMissingCells());
        $legacy = new DataSheetJoinRules('A', 'B');
        $this->assertFalse($legacy->getRequireSameObject());
        $this->assertFalse($legacy->getRequireKeyPair());
        $this->assertFalse($legacy->getFillMissingCells());

        $left = $this->sheet(['A'], [['A' => 'k1'], ['A' => 'k2']]);
        $right = $this->sheet(['B', 'EXTRA'], [['B' => 'k1', 'EXTRA' => 'x']]);
        $filled = $left->copy()->join($right, (new DataSheetJoinRules('A', 'B'))->setFillMissingCells(true));
        $this->assertArrayHasKey('EXTRA', $filled->getRows()[1]);
        $this->assertNull($filled->getCellValue('EXTRA', 1));

        $this->expectException(DataSheetJoinError::class);
        $left->copy()->join($right, (new DataSheetJoinRules())->setRequireKeyPair(true));
    }

    /**
     * An aggregate-like requirement in any part of a composite key must be rejected explicitly.
     *
     * @return void
     */
    public function testRejectsAggregationInSecondCompositeKey() : void
    {
        $left = $this->sheet(['A']);
        $aggregate = $left->getColumns()->addFromExpression('B:LIST_DISTINCT');
        $rules = (new DataSheetJoinRules())->addKeyPair('A', 'A')->addKeyPair($aggregate->getName(), 'B');
        $this->expectException(DataSheetJoinError::class);
        $this->expectExceptionMessage('exactly one key pair');
        $left->join($this->sheet(['A', 'B']), $rules);
    }

    /**
     * Mixing composite and setter keys must not silently change which tuple the engine uses.
     *
     * @return void
     */
    public function testCompositeKeysRejectLegacySetterOverrides() : void
    {
        $rules = (new DataSheetJoinRules())->addKeyPair('A', 'B');
        $this->expectException(\exface\Core\Exceptions\InvalidArgumentException::class);
        $rules->setLeftKeyColumnName('ID');
    }

    /**
     * One report value fills every destination row without changing its row count.
     *
     * @return void
     */
    public function testSingleReportDoesNotNeedDuplication() : void
    {
        $rows = [];
        for ($i = 1; $i <= 7; $i++) {
            $rows[] = ['A' => (string) $i];
        }
        $result = $this->mapFilter($this->sheet(['A'], $rows), [], 'report');
        $this->assertSame(7, $result->countRows());
        $this->assertSame(array_column($rows, 'A'), $result->getColumnValues('A'));
        $this->assertSame(array_fill(0, 7, 'report'), $result->getColumnValues('B'));
    }

    /**
     * Removed row-duplication configuration must fail rather than being silently ignored.
     *
     * @return void
     */
    public function testFilterMappingRejectsRowDuplicationOption() : void
    {
        $this->expectException(\exface\Core\Exceptions\UxonMapError::class);
        $this->expectExceptionMessage('duplicate_rows');
        $this->mapFilter($this->sheet(['A'], [['A' => 'x']]), ['duplicate_rows' => true], 'one,two');
    }

    /**
     * Executes a real filter mapping against a destination sheet.
     *
     * @param DataSheetInterface $to
     * @param array $options
     * @param string $values
     * @return DataSheetInterface
     */
    private function mapFilter(DataSheetInterface $to, array $options = [], string $values = 'one') : DataSheetInterface
    {
        $from = $this->sheet(['A'], [['A' => 'source']]);
        $from->getFilters()->addConditionFromString('A', $values, strpos($values, ',') === false ? '==' : '[');
        $mapper = new DataSheetMapper($this->workbench);
        $mapper->setFromMetaObject($this->object)->setToMetaObject($this->object);
        $mapping = new DataFilterToColumnMapping($mapper, new UxonObject($options + [
            'from' => 'A', 'to' => 'B', 'from_comparator' => strpos($values, ',') === false ? '==' : '['
        ]));
        return $mapping->map($from, $to);
    }

    /**
     * Single values broadcast while empty destinations still gain rows.
     *
     * @return void
     */
    public function testFilterBroadcastAndLegacyCreation() : void
    {
        $to = $this->sheet(['A'], [['A' => 'x'], ['A' => 'y']]);
        $this->assertSame(['one', 'one'], $this->mapFilter($to)->getColumns()->getByExpression('B')->getValues());
        $this->assertSame(1, $this->mapFilter($this->sheet(['A']))->countRows());
    }

    /**
     * Multiple values are assigned by position or concatenated and broadcast to all rows.
     *
     * @return void
     */
    public function testFilterPositionalMappingAndConcatenation() : void
    {
        $to = $this->sheet(['A'], [['A' => 'x'], ['A' => 'y']]);
        $this->assertSame(['one', 'two'], $this->mapFilter($to->copy(), [], 'one,two')->getColumns()->getByExpression('B')->getValues());
        $joined = $this->mapFilter($to, ['to_single_row_separator' => ';'], 'one,two');
        $this->assertSame(['one;two', 'one;two'], $joined->getColumns()->getByExpression('B')->getValues());
    }

    /**
     * Ambiguous row counts are reported instead of silently truncating values.
     *
     * @return void
     */
    public function testFilterCountMismatchIsAnError() : void
    {
        $this->expectException(DataMappingFailedError::class);
        $this->mapFilter($this->sheet(['A'], [['A' => 'x']]), [], 'one,two');
    }

    /**
     * Count mismatches identify the filter and destination without suggesting accidental row multiplication.
     *
     * @return void
     */
    public function testFilterCountMismatchExplainsSupportedValueCounts() : void
    {
        try {
            $this->mapFilter($this->sheet(['A'], [['A' => 'x'], ['A' => 'y'], ['A' => 'z']]), [], 'one,two,three,four');
            $this->fail('Four filter values cannot be assigned positionally to three rows.');
        } catch (DataMappingFailedError $error) {
            $message = $error->getMessage();
            $this->assertStringContainsString('4 distinct values from filter "A" to column "B"', $message);
            $this->assertStringContainsString('destination has 3 rows', $message);
            $this->assertStringContainsString('Supply one value to fill all destination rows', $message);
            $this->assertStringContainsString('one value per destination row for positional mapping', $message);
            $this->assertStringNotContainsString('mandatory UI filters', $message);
            $this->assertStringNotContainsString('duplicate_rows', $message);
        }
    }

    /**
     * Default comparators support exact, contains and IN filters without adding source columns.
     *
     * @return void
     */
    public function testFilterDefaultComparatorsAndNamedDestination() : void
    {
        foreach (['=', '==', '['] as $comparator) {
            $from = $this->sheet(['A'], [['A' => 'source']]);
            $from->getFilters()->addConditionFromString('A', 'one', $comparator);
            $to = $this->sheet(['A'], [['A' => 'x'], ['A' => 'y']]);
            $to->getColumns()->addFromExpression('B', 'named_destination');
            $mapper = new DataSheetMapper($this->workbench);
            $mapper->setFromMetaObject($this->object)->setToMetaObject($this->object);
            $mapping = new DataFilterToColumnMapping($mapper, new UxonObject(['from' => 'A', 'to' => 'B']));
            $this->assertSame([], $mapping->getRequiredExpressions($from));
            $result = $mapping->map($from, $to);
            $this->assertSame(['one', 'one'], $result->getColumnValues('named_destination'));
            $this->assertNull($result->getColumns()->get('B'));
        }
    }

    /**
     * Nested left keys produced on a different destination object are not source requirements.
     *
     * @return void
     */
    public function testNestedJoinUsesMappedDestinationKeys() : void
    {
        $connection = DataConnectionFactory::createFromPrototype($this->workbench, TransparentConnector::class);
        $sourceObject = MetaObjectFactory::createTemporary($this->workbench, 'join_source', '', DummyQueryBuilder::class, $connection);
        MetaObjectFactory::addAttributeTemporary($sourceObject, 'SOURCE_ID', 'Source ID', 'SOURCE_ID');
        MetaObjectFactory::addAttributeTemporary($sourceObject, 'REPORT_FILTER', 'Report filter', 'REPORT_FILTER');
        $source = DataSheetFactory::createFromObject($sourceObject);
        $source->getColumns()->addFromExpression('SOURCE_ID');
        $source->addRow(['SOURCE_ID' => 'event-type']);
        $source->getFilters()->addConditionFromString('REPORT_FILTER', '219', '==');
        $mapper = new DataSheetMapper($this->workbench);
        $mapper->setFromMetaObject($sourceObject)->setToMetaObject($this->object);
        $mapper->importUxonObject(new UxonObject([
            'inherit_columns' => false,
            'column_to_column_mappings' => [['from' => 'SOURCE_ID', 'to' => 'A']],
            'filter_to_column_mappings' => [['from' => 'REPORT_FILTER', 'to' => 'B']],
            'joins' => [[
                'join' => 'inner',
                'join_on_columns' => [['left' => 'B', 'right' => 'B']],
                'join_on_filters' => [['left' => 'B', 'right' => 'B']],
                'join_data_sheet' => [
                    'object_alias' => $this->object->getAliasWithNamespace(),
                    'columns' => [['attribute_alias' => 'B'], ['attribute_alias' => 'EXTRA']],
                    'rows' => [['B' => '219', 'EXTRA' => 'location-1'], ['B' => '219', 'EXTRA' => 'location-2']]
                ],
                'join_data_sheet_mapper' => [
                    'from_object_alias' => $this->object->getAliasWithNamespace(),
                    'to_object_alias' => $this->object->getAliasWithNamespace(),
                    'inherit_columns' => false,
                    'read_missing_from_data' => false,
                    'column_to_column_mappings' => [['from' => 'B', 'to' => 'B'], ['from' => 'EXTRA', 'to' => 'EXTRA']]
                ]
            ]]
        ]));
        $join = $mapper->getMappings()[2];
        $this->assertSame([], $join->getRequiredExpressions($source));
        $this->assertSame([], $mapper->getMappings()[1]->getRequiredExpressions($source));
        $result = $mapper->map($source, false);
        $this->assertSame(2, $result->countRows());
        $this->assertSame(['219', '219'], $result->getColumns()->getByExpression('B')->getValues());
        $this->assertSame(['location-1', 'location-2'], $result->getColumns()->getByExpression('EXTRA')->getValues());
        $this->assertSame(['event-type', 'event-type'], $result->getColumns()->getByExpression('A')->getValues());
    }

    /**
     * Same-object joins do not reread keys produced by earlier column/filter mappings either.
     *
     * @return void
     */
    public function testSameObjectProducedKeysAreNotSourceRequirements() : void
    {
        $mapper = new DataSheetMapper($this->workbench);
        $mapper->setFromMetaObject($this->object)->setToMetaObject($this->object);
        $mapper->importUxonObject(new UxonObject([
            'inherit_columns' => false,
            'column_to_column_mappings' => [['from' => 'ID', 'to' => 'A']],
            'filter_to_column_mappings' => [['from' => 'NAME', 'to' => 'B']],
            'joins' => [[
                'join_on_columns' => [
                    ['left' => 'A', 'right' => 'A'],
                    ['left' => 'B', 'right' => 'B'],
                    ['left' => 'EXTRA', 'right' => 'EXTRA']
                ]
            ]]
        ]));
        $required = $mapper->getMappings()[2]->getRequiredExpressions($this->sheet(['ID']));
        $this->assertSame(['EXTRA'], array_map(static function ($expression) {
            return $expression->toString();
        }, $required));
    }

    /**
     * Source OR groups stay grouped when transferred restrictions constrain mapped or unmapped reads.
     *
     * @return void
     */
    public function testTransferredRestrictionsAreAndedWithSourceOrFilters() : void
    {
        $rows = [
            ['A' => 'first', 'B' => '219', 'NAME' => 'open'],
            ['A' => 'second', 'B' => '219', 'NAME' => 'planned'],
            ['A' => 'other-report', 'B' => '220', 'NAME' => 'open'],
            ['A' => 'closed', 'B' => '219', 'NAME' => 'closed']
        ];
        $reads = 0;
        $this->workbench->eventManager()->addListener(\exface\Core\Events\DataSheet\OnBeforeReadDataEvent::getEventName(), function ($event) use ($rows, &$reads) {
            $reads++;
            $source = $event->getDataSheet();
            $filters = $source->getFilters();
            $this->assertSame(EXF_LOGICAL_AND, $filters->getOperator());
            $this->assertCount(1, $filters->getNestedGroups());
            $this->assertSame(EXF_LOGICAL_OR, $filters->getNestedGroups()[0]->getOperator());
            $all = $this->sheet(['A', 'B', 'NAME'], $rows);
            $source->addRows($all->extract($filters)->getRows(), false, false);
            $event->preventRead(true);
        });
        foreach ([false, true] as $withMapper) {
            $mapper = new DataSheetMapper($this->workbench);
            $mapper->setFromMetaObject($this->object)->setToMetaObject($this->object);
            $config = [
                'join' => 'right',
                'join_on_columns' => [['left' => 'A', 'right' => 'A']],
                'join_on_filters' => [['left' => 'B', 'right' => 'B']],
                'join_data_sheet' => [
                    'object_alias' => $this->object->getAliasWithNamespace(),
                    'columns' => [['attribute_alias' => 'A'], ['attribute_alias' => 'B'], ['attribute_alias' => 'NAME']],
                    'filters' => [
                        'operator' => 'OR',
                        'conditions' => [
                            ['expression' => 'NAME', 'comparator' => '==', 'value' => 'open'],
                            ['expression' => 'NAME', 'comparator' => '==', 'value' => 'planned']
                        ]
                    ]
                ]
            ];
            if ($withMapper) {
                $config['join_data_sheet_mapper'] = [
                    'from_object_alias' => $this->object->getAliasWithNamespace(),
                    'to_object_alias' => $this->object->getAliasWithNamespace(),
                    'inherit_columns' => false,
                    'column_to_column_mappings' => [
                        ['from' => 'A', 'to' => 'A'], ['from' => 'B', 'to' => 'B'], ['from' => 'NAME', 'to' => 'NAME']
                    ]
                ];
            }
            $join = new DataJoinMapping($mapper, new UxonObject($config));
            $left = $this->sheet(['A']);
            $left->getFilters()->addConditionFromString('B', '219', '==');
            $result = $join->map($left, $left);
            $this->assertSame(['first', 'second'], $result->getColumnValues('A'));
            $this->assertSame(['219', '219'], $result->getColumnValues('B'));
        }
        $this->assertSame(2, $reads);
    }

    /**
     * `join_on_columns` of a DataJoinMapping applies its default rules: original values win (even null), keys
     * are compared case-sensitively and null keys never match - see the rules set in `DataJoinMapping::map()`.
     *
     * @return void
     */
    public function testJoinMappingAppliesDefaultRules() : void
    {
        foreach (['left', 'right'] as $type) {
            $mapper = new DataSheetMapper($this->workbench);
            $mapper->setFromMetaObject($this->object)->setToMetaObject($this->object);
            $join = new DataJoinMapping($mapper, new UxonObject([
                'join' => $type,
                'join_on_columns' => [['left' => 'A', 'right' => 'A'], ['left' => 'B', 'right' => 'B']],
                'join_data_sheet' => [
                    'object_alias' => $this->object->getAliasWithNamespace(),
                    'columns' => [['attribute_alias' => 'A'], ['attribute_alias' => 'B'], ['attribute_alias' => 'NAME'], ['attribute_alias' => 'EXTRA']],
                    'rows' => [
                        ['A' => 'x', 'B' => 'y', 'NAME' => 'replacement', 'EXTRA' => 'matched'],
                        ['A' => 'key', 'B' => 'y', 'NAME' => 'other-case', 'EXTRA' => 'case'],
                        ['A' => null, 'B' => 'y', 'NAME' => 'null-key', 'EXTRA' => 'null'],
                        ['A' => 'new', 'B' => 'y', 'NAME' => 'template', 'EXTRA' => 'right-only']
                    ]
                ],
                'join_data_sheet_mapper' => [
                    'from_object_alias' => $this->object->getAliasWithNamespace(),
                    'to_object_alias' => $this->object->getAliasWithNamespace(),
                    'inherit_columns' => false,
                    'read_missing_from_data' => false,
                    'column_to_column_mappings' => [
                        ['from' => 'A', 'to' => 'A'],
                        ['from' => 'B', 'to' => 'B'],
                        ['from' => 'NAME', 'to' => 'NAME'],
                        ['from' => 'EXTRA', 'to' => 'EXTRA']
                    ]
                ]
            ]));
            $left = $this->sheet(['A', 'B', 'NAME'], [
                ['A' => 'x', 'B' => 'y', 'NAME' => null],
                ['A' => 'Key', 'B' => 'y', 'NAME' => 'case-sensitive'],
                ['A' => null, 'B' => 'y', 'NAME' => 'null-key']
            ]);

            $result = $join->map($left, $left);

            $this->assertSame($type === 'right' ? 4 : 3, $result->countRows());
            // Original values win on a match - also null
            $this->assertNull($result->getCellValue('NAME', 0));
            $this->assertSame('matched', $result->getCellValue('EXTRA', 0));
            // Different case and null keys do not match
            if ($type === 'left') {
                // A left join keeps the unmatched left rows
                $this->assertSame('case-sensitive', $result->getCellValue('NAME', 1));
                $this->assertNull($result->getCellValue('EXTRA', 1));
                $this->assertSame('null-key', $result->getCellValue('NAME', 2));
                $this->assertNull($result->getCellValue('EXTRA', 2));
            } else {
                // A right join keeps all right rows in their order and drops the unmatched left rows
                $this->assertSame(['x', 'key', null, 'new'], $result->getColumnValues('A'));
                $this->assertSame(['matched', 'case', 'null', 'right-only'], $result->getColumnValues('EXTRA'));
                $this->assertSame([null, 'other-case', 'null-key', 'template'], $result->getColumnValues('NAME'));
            }
        }
    }

    /**
     * Populated mapped sources are restricted before filter broadcasting, without rereading empty results.
     *
     * @return void
     */
    public function testPopulatedMappedSourcesApplyTransferredRestrictions() : void
    {
        $this->workbench->eventManager()->addListener(\exface\Core\Events\DataSheet\OnBeforeReadDataEvent::getEventName(), function () {
            $this->fail('Supplied rows contain all required data and must not be reread.');
        });
        foreach ([true, false] as $readMissingData) {
            $mapper = new DataSheetMapper($this->workbench);
            $mapper->setFromMetaObject($this->object)->setToMetaObject($this->object);
            $join = new DataJoinMapping($mapper, new UxonObject([
                'join' => 'right',
                'join_on_columns' => [['left' => 'A', 'right' => 'A']],
                'join_on_filters' => [['left' => 'B', 'right' => 'B']],
                'join_data_sheet' => [
                    'object_alias' => $this->object->getAliasWithNamespace(),
                    'columns' => [['attribute_alias' => 'A'], ['attribute_alias' => 'B'], ['attribute_alias' => 'NAME']],
                    'rows' => [
                        ['A' => 'first-report', 'B' => '219', 'NAME' => 'allowed'],
                        ['A' => 'other-report', 'B' => '220', 'NAME' => 'allowed'],
                        ['A' => 'excluded', 'B' => '219', 'NAME' => 'excluded']
                    ],
                    'filters' => ['operator' => 'AND', 'conditions' => [
                        ['expression' => 'NAME', 'comparator' => '==', 'value' => 'allowed']
                    ]]
                ],
                'join_data_sheet_mapper' => [
                    'from_object_alias' => $this->object->getAliasWithNamespace(),
                    'to_object_alias' => $this->object->getAliasWithNamespace(),
                    'inherit_columns' => false,
                    'read_missing_from_data' => $readMissingData,
                    'column_to_column_mappings' => [['from' => 'A', 'to' => 'A']],
                    'filter_to_column_mappings' => [['from' => 'B', 'to' => 'B']]
                ]
            ]));
            foreach (['219' => 'first-report', '220' => 'other-report', '999' => null] as $report => $expected) {
                $left = $this->sheet(['A']);
                $left->getFilters()->addConditionFromString('B', (string) $report, '==');
                $result = $join->map($left, $left);
                $this->assertSame($expected === null ? [] : [$expected], $result->getColumnValues('A'));
                $this->assertSame($expected === null ? [] : [(string) $report], $result->getColumnValues('B'));
            }
        }
    }

    /**
     * Empty fallback values never trigger an unrestricted source query.
     *
     * @return void
     */
    public function testEmptyFilterSourceSkipsReading() : void
    {
        $mapper = new DataSheetMapper($this->workbench);
        $mapper->setFromMetaObject($this->object)->setToMetaObject($this->object);
        $join = new DataJoinMapping($mapper, new UxonObject([
            'join' => 'right',
            'join_on_columns' => [['left' => 'A', 'right' => 'A']],
            'join_on_filters' => [['left' => 'B', 'right' => 'B']],
            'join_data_sheet' => [
                'object_alias' => $this->object->getAliasWithNamespace(),
                'columns' => [['attribute_alias' => 'A'], ['attribute_alias' => 'EXTRA', 'hidden' => true]]
            ]
        ]));
        $left = $this->sheet(['A', 'B']);
        $result = $join->map($left, $left);
        $this->assertSame(0, $result->countRows());
        $this->assertTrue($result->getColumns()->getByExpression('EXTRA')->getHidden());
    }

    /**
     * Intersecting contradictory AND restrictions yields an empty source, not a broad read.
     *
     * @return void
     */
    public function testConjunctiveFilterIntersection() : void
    {
        $mapper = new DataSheetMapper($this->workbench);
        $mapper->setFromMetaObject($this->object)->setToMetaObject($this->object);
        $join = new DataJoinMapping($mapper, new UxonObject([
            'join' => 'right',
            'join_on_columns' => [['left' => 'A', 'right' => 'A']],
            'join_on_filters' => [['left' => 'B', 'right' => 'B']],
            'join_data_sheet' => ['object_alias' => $this->object->getAliasWithNamespace()]
        ]));
        $left = $this->sheet(['A']);
        $left->getFilters()->addConditionFromString('B', 'one', '==');
        $left->getFilters()->addConditionFromString('B', 'two', '==');
        $this->assertSame(0, $join->map($left, $left)->countRows());
    }

    /**
     * Relevant OR conditions must not be flattened into an unrelated source restriction.
     *
     * @return void
     */
    public function testRejectsRelevantOrFilters() : void
    {
        $mapper = new DataSheetMapper($this->workbench);
        $mapper->setFromMetaObject($this->object)->setToMetaObject($this->object);
        $join = new DataJoinMapping($mapper, new UxonObject([
            'join_on_columns' => [['left' => 'A', 'right' => 'A']],
            'join_on_filters' => [['left' => 'B', 'right' => 'B']]
        ]));
        $left = $this->sheet(['A']);
        $left->setFilters(ConditionGroupFactory::createForObject($this->object, 'OR'));
        $left->getFilters()->addConditionFromString('B', 'one', '==');
        $left->getFilters()->addConditionFromString('A', 'other', '==');
        $this->expectException(DataMappingConfigurationError::class);
        $join->getLeftRequiredExpressions($left);
    }

    /**
     * Missing restrictions and missing fallback columns must not broaden the source read.
     *
     * @return void
     */
    public function testMissingFilterInputIsAnError() : void
    {
        $mapper = new DataSheetMapper($this->workbench);
        $mapper->setFromMetaObject($this->object)->setToMetaObject($this->object);
        $join = new DataJoinMapping($mapper, new UxonObject([
            'join_on_columns' => [['left' => 'A', 'right' => 'A']],
            'join_on_filters' => [['left' => 'B', 'right' => 'B']],
            'join_data_sheet' => ['object_alias' => $this->object->getAliasWithNamespace()]
        ]));
        $left = $this->sheet(['A']);
        $this->expectException(DataMappingConfigurationError::class);
        $this->expectExceptionMessage('no equality/IN restriction or fallback column');
        $join->map($left, $left);
    }

    /**
     * OR groups concerning other attributes do not prevent an explicit safe restriction.
     *
     * @return void
     */
    public function testUnrelatedOrGroupAndUnmappedSource() : void
    {
        $mapper = new DataSheetMapper($this->workbench);
        $mapper->setFromMetaObject($this->object)->setToMetaObject($this->object);
        $join = new DataJoinMapping($mapper, new UxonObject([
            'join_on_columns' => [['left' => 'A', 'right' => 'A']],
            'join_on_filters' => [['left' => 'B', 'right' => 'B']],
            'join_data_sheet' => [
                'object_alias' => $this->object->getAliasWithNamespace(),
                'columns' => [['attribute_alias' => 'A'], ['attribute_alias' => 'B']]
            ]
        ]));
        $left = $this->sheet(['A'], [['A' => 'one']]);
        $left->getFilters()->addConditionFromString('B', 'report', '==');
        $or = ConditionGroupFactory::createForObject($this->object, 'OR');
        $or->addConditionFromString('NAME', 'first', '==');
        $or->addConditionFromString('NAME', 'second', '==');
        $left->getFilters()->addNestedGroup($or);
        $this->workbench->eventManager()->addListener(\exface\Core\Events\DataSheet\OnBeforeReadDataEvent::getEventName(), function ($event) {
            $source = $event->getDataSheet();
            $conditions = $source->getFilters()->getConditions();
            $this->assertCount(1, $conditions);
            $this->assertSame('B', $conditions[0]->getExpression()->toString());
            $this->assertSame('report', $conditions[0]->getValue());
            $source->addRow(['A' => 'one', 'B' => 'report']);
            $event->preventRead(true);
        });
        $original = $left->exportUxonObject()->toArray();
        $result = $join->map($left, $left);
        $this->assertNotSame($left, $result);
        $this->assertSame($original, $left->exportUxonObject()->toArray());
        $this->assertSame('report', $result->getCellValue('B', 0));
    }
}
