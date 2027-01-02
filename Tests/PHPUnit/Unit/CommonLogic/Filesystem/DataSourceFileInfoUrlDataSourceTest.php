<?php
namespace exface\Core\Tests\PHPUnit\Unit\CommonLogic\Filesystem;

use exface\Core\Behaviors\FileBehavior;
use exface\Core\CommonLogic\Filesystem\DataSourceFileInfo;
use exface\Core\CommonLogic\Filesystem\InMemoryFile;
use exface\Core\Exceptions\Behaviors\BehaviorConfigurationError;
use exface\Core\Interfaces\DataSheets\DataColumnInterface;
use exface\Core\Interfaces\DataSources\DataConnectionInterface;
use exface\Core\Interfaces\DataSources\DataSourceInterface;
use exface\Core\Interfaces\DataSources\FileDownloadConnectionInterface;
use exface\Core\Interfaces\DataTypes\DataTypeInterface;
use exface\Core\Interfaces\Model\MetaAttributeInterface;
use exface\Core\Interfaces\Model\MetaObjectInterface;
use PHPUnit\Framework\TestCase;

/**
 * Covers URL downloads from a data source independent of the file metadata source.
 */
class DataSourceFileInfoUrlDataSourceTest extends TestCase
{
    /**
     * The selected source supplies the download connection without reading the object's connection.
     */
    public function testDownloadsThroughTheSelectedDataSource() : void
    {
        $connection = $this->createMock(FileDownloadConnectionInterface::class);
        $connection->expects($this->once())->method('downloadFile')
            ->with('https://images.example.test/photo.png', 'photo.png', 'image/png', 5 * 1024 * 1024)
            ->willReturn(new InMemoryFile('image bytes', 'photo.png', 'image/png'));
        $source = $this->createMock(DataSourceInterface::class);
        $source->expects($this->once())->method('getConnection')->willReturn($connection);

        $this->assertSame('image bytes', $this->createFile($source)->getContent());
    }

    /**
     * A selected source without download support fails instead of falling back to the object.
     */
    public function testRejectsAnUnsupportedSelectedConnection() : void
    {
        $source = $this->createStub(DataSourceInterface::class);
        $source->method('getConnection')->willReturn($this->createStub(DataConnectionInterface::class));
        $this->expectException(BehaviorConfigurationError::class);
        $this->expectExceptionMessage('does not allow file downloads');

        $this->createFile($source)->getContent();
    }

    /**
     * A download source is not resolved when the contents are ordinary stored data.
     */
    public function testStoredContentsDoNotResolveTheDownloadSource() : void
    {
        $this->assertSame('https://images.example.test/photo.png', $this->createFile(null, false)->getContent());
    }

    /**
     * Builds file-reading collaborators without a Workbench, persisted model or database.
     * 
     * @param DataSourceInterface|null $source
     * @param bool $urlMode
     * @return DataSourceFileInfo
     */
    private function createFile(?DataSourceInterface $source, bool $urlMode = true) : DataSourceFileInfo
    {
        $attribute = $this->createStub(MetaAttributeInterface::class);
        $attribute->method('getDataType')->willReturn($this->createStub(DataTypeInterface::class));
        $behavior = $this->getMockBuilder(FileBehavior::class)->disableOriginalConstructor()
            ->onlyMethods(['getContentsAttribute', 'getContentsUrlDataSource', 'getObject'])->getMock();
        $behavior->method('getObject')->willReturn($this->createStub(MetaObjectInterface::class));
        $behavior->method('getContentsAttribute')->willReturn($attribute);
        $behavior->expects($urlMode ? $this->once() : $this->never())
            ->method('getContentsUrlDataSource')->willReturn($source);
        $setter = new \ReflectionMethod(FileBehavior::class, 'setContentsAreUrls');
        $setter->invoke($behavior, $urlMode);
        $column = $this->createStub(DataColumnInterface::class);
        $column->method('getValue')->willReturn('https://images.example.test/photo.png');
        $file = $this->getMockBuilder(DataSourceFileInfo::class)->disableOriginalConstructor()
            ->onlyMethods(['getFileBehavior', 'getFileDataColumn', 'getMetaObject', 'getFilename', 'getMimetype'])->getMock();
        $file->method('getFileBehavior')->willReturn($behavior);
        $file->method('getFileDataColumn')->with($attribute)->willReturn($column);
        $file->method('getFilename')->willReturn('photo.png');
        $file->method('getMimetype')->willReturn('image/png');
        $file->expects($this->never())->method('getMetaObject');
        return $file;
    }
}
