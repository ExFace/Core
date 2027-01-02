<?php
namespace exface\Core\Tests\PHPUnit\Unit\CommonLogic\Filesystem;

use exface\Core\Behaviors\FileBehavior;
use exface\Core\CommonLogic\Filesystem\DataSourceFileInfo;
use exface\Core\CommonLogic\Filesystem\InMemoryFile;
use exface\Core\Interfaces\DataSheets\DataColumnInterface;
use exface\Core\Interfaces\DataSources\DataSourceInterface;
use exface\Core\Interfaces\DataSources\FileDownloadConnectionInterface;
use exface\Core\Interfaces\Model\MetaAttributeInterface;
use exface\Core\Interfaces\Model\MetaObjectInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Covers connection selection in the file behavior without caller-owned download policy.
 */
class DataSourceFileInfoDownloadPolicyTest extends TestCase
{
    /**
     * Both source choices download through the connection selected by the behavior.
     * 
     * @param bool $customSource
     * @return void
     */
    #[DataProvider('downloadSources')]
    public function testDownloadsThroughTheBehaviorConnection(bool $customSource) : void
    {
        $connection = $this->createMock(FileDownloadConnectionInterface::class);
        $connection->expects($this->once())->method('downloadFile')
            ->with('https://images.example.test/photo', 'photo.png', 'image/png', 5 * 1024 * 1024)
            ->willReturn(new InMemoryFile('image bytes', 'photo.png', 'image/png'));
        $source = null;
        if ($customSource) {
            $source = $this->createStub(DataSourceInterface::class);
            $source->method('getConnection')->willReturn($connection);
        }
        $attribute = $this->createStub(MetaAttributeInterface::class);
        $behavior = $this->getMockBuilder(FileBehavior::class)->disableOriginalConstructor()
            ->onlyMethods(['getContentsAttribute', 'getContentsUrlDataSource', 'getObject'])->getMock();
        $behavior->method('getContentsAttribute')->willReturn($attribute);
        $behavior->method('getContentsUrlDataSource')->willReturn($source);
        (new \ReflectionMethod(FileBehavior::class, 'setContentsAreUrls'))->invoke($behavior, true);
        $column = $this->createStub(DataColumnInterface::class);
        $column->method('getValue')->willReturn('https://images.example.test/photo');
        $file = $this->getMockBuilder(DataSourceFileInfo::class)->disableOriginalConstructor()
            ->onlyMethods(['getFileBehavior', 'getFileDataColumn', 'getMetaObject', 'getFilename', 'getMimetype'])->getMock();
        $file->method('getFileBehavior')->willReturn($behavior);
        $file->method('getFileDataColumn')->with($attribute)->willReturn($column);
        $file->method('getFilename')->willReturn('photo.png');
        $file->method('getMimetype')->willReturn('image/png');
        $object = $this->createStub(MetaObjectInterface::class);
        $object->method('getDataConnection')->willReturn($connection);
        $behavior->expects($customSource ? $this->never() : $this->once())->method('getObject')->willReturn($object);
        $file->expects($this->never())->method('getMetaObject');

        $this->assertSame('image bytes', $file->getContent());
    }

    /**
     * Covers the default object connection and an explicit contents source.
     * 
     * @return array<string,array{bool}>
     */
    public static function downloadSources() : array
    {
        return ['object source' => [false], 'custom contents source' => [true]];
    }
}
