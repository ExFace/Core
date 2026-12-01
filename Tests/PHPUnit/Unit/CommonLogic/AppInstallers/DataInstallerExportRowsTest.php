<?php

namespace exface\Core\Tests\PHPUnit\Unit\CommonLogic\AppInstallers;

use ArrayIterator;
use exface\Core\CommonLogic\AppInstallers\DataInstaller;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\DataTypes\BooleanDataType;
use exface\Core\DataTypes\JsonDataType;
use exface\Core\DataTypes\NumberDataType;
use exface\Core\DataTypes\SemanticVersionDataType;
use exface\Core\DataTypes\StringDataType;
use exface\Core\Interfaces\DataSheets\DataColumnInterface;
use exface\Core\Interfaces\DataSheets\DataColumnListInterface;
use exface\Core\Interfaces\DataSheets\DataSheetInterface;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Verifies model row serialization without a database or Workbench.
 */
class DataInstallerExportRowsTest extends TestCase
{
    /**
     * Numeric-looking text must survive, while declared numbers and flags remain JSON numbers.
     *
     * @return void
     */
    public function testExportPreservesVersionAndTextSpellings(): void
    {
        $columns = [];
        foreach ([
            'VERSION' => SemanticVersionDataType::class,
            'CODE' => StringDataType::class,
            'AMOUNT' => NumberDataType::class,
            'ENABLED' => BooleanDataType::class,
            'CONFIG' => JsonDataType::class,
        ] as $name => $type) {
            $column = $this->createStub(DataColumnInterface::class);
            $column->method('getName')->willReturn($name);
            $column->method('getDataType')->willReturn((new ReflectionClass($type))->newInstanceWithoutConstructor());
            $columns[] = $column;
        }
        $columnList = $this->createStub(DataColumnListInterface::class);
        $columnList->method('getIterator')->willReturn(new ArrayIterator($columns));
        $sheet = $this->createStub(DataSheetInterface::class);
        $sheet->method('getColumns')->willReturn($columnList);
        $sheet->method('getRowsDecrypted')->willReturn([
            ['VERSION' => '2.0', 'CODE' => '00123', 'AMOUNT' => '15.25', 'ENABLED' => '1', 'CONFIG' => '{"code":"00123","count":2}'],
            ['VERSION' => '2.10', 'CODE' => '2e3', 'AMOUNT' => '9007199254740993', 'ENABLED' => '0', 'CONFIG' => null],
            ['VERSION' => 2.0, 'AMOUNT' => '', 'ENABLED' => false, 'CONFIG' => null],
            ['VERSION' => 2, 'AMOUNT' => null, 'CONFIG' => null],
            ['VERSION' => null, 'CONFIG' => null],
        ]);

        $installerClass = new ReflectionClass(DataInstaller::class);
        $rows = $installerClass->getMethod('exportModelRowsPrettified')->invoke(
            $installerClass->newInstanceWithoutConstructor(),
            $sheet
        );
        $json = UxonObject::fromArray(['rows' => $rows])->toJson(true, numericsAsNumbers: false);

        self::assertSame([
            ['VERSION' => '2.0', 'CODE' => '00123', 'AMOUNT' => 15.25, 'ENABLED' => 1, 'CONFIG' => ['code' => '00123', 'count' => 2]],
            ['VERSION' => '2.10', 'CODE' => '2e3', 'AMOUNT' => 9007199254740993, 'ENABLED' => 0, 'CONFIG' => null],
            ['VERSION' => '2.0', 'AMOUNT' => '', 'ENABLED' => false, 'CONFIG' => null],
            ['VERSION' => '2', 'AMOUNT' => null, 'CONFIG' => null],
            ['VERSION' => null, 'CONFIG' => null],
        ], UxonObject::fromJson($json)->toArray()['rows']);
    }
}
