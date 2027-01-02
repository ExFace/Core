<?php
namespace exface\Core\Tests\PHPUnit\Unit\Facades;

use exface\Core\CommonLogic\Model\MetaObject;
use exface\Core\CommonLogic\Model\Model;
use exface\Core\CommonLogic\Workbench;
use exface\Core\DataTypes\UrlDataType;
use exface\Core\Facades\AbstractAjaxFacade\Elements\SlickGalleryTrait;
use exface\Core\Interfaces\Model\Behaviors\FileBehaviorInterface;
use exface\Core\Widgets\DataColumn;
use exface\Core\Widgets\ImageGallery;
use exface\Core\Widgets\Parts\Uploader;
use PHPUnit\Framework\TestCase;

/**
 * Covers thumbnail URL selection without a persisted metamodel or file server.
 */
class SlickGalleryThumbnailUrlTest extends TestCase
{
    /**
     * Explicit thumbnails override both image URLs and generated thumbnails.
     */
    public function testExplicitThumbnailUrlTakesPrecedence() : void
    {
        foreach ([false, true] as $hasFileBehavior) {
            $element = $this->createElement($hasFileBehavior, true, true);

            self::assertSame(
                "'https://images.example.test/' + oRecord['THUMBNAIL_URL']",
                $element->buildThumbnailUrl('oRecord', '253', '190')
            );
        }
    }

    /**
     * URL-only objects must not request thumbnails from the file server.
     */
    public function testImageUrlIsUsedWithoutFileBehavior() : void
    {
        $element = $this->createElement(false, true, false);

        self::assertSame(
            "'https://images.example.test/' + oRecord['IMAGE_URL']",
            $element->buildThumbnailUrl('oRecord', '253', '190')
        );
    }

    /**
     * File-backed objects keep generated thumbnails even with an image URL.
     */
    public function testFileBehaviorKeepsGeneratedThumbnails() : void
    {
        $element = $this->createElement(true, true, false);

        self::assertSame(
            'fileThumbnail(oRecord, 253, 190)',
            $element->buildThumbnailUrl('oRecord', '253', '190')
        );
    }

    /**
     * Missing image URLs retain the existing file-server path and its validation.
     */
    public function testMissingImageUrlKeepsFileServerPath() : void
    {
        $element = $this->createElement(false, false, false);

        self::assertSame(
            'fileThumbnail(oRecord, 253, 190)',
            $element->buildThumbnailUrl('oRecord', '253', '190')
        );
    }

    /**
     * Uses a real behavior list; only widget configuration and file transport are doubles.
     */
    private function createElement(bool $hasFileBehavior, bool $hasImageUrl, bool $hasThumbnailUrl) : object
    {
        $object = new MetaObject(new Model(new Workbench()));
        if ($hasFileBehavior) {
            $behavior = $this->createStub(FileBehaviorInterface::class);
            $behavior->method('getObject')->willReturn($object);
            $behavior->method('isDisabled')->willReturn(true);
            $object->getBehaviors()->add($behavior);
        }
        $widget = $this->createStub(ImageGallery::class);
        $widget->method('getMetaObject')->willReturn($object);
        $widget->method('getImageUrlColumn')->willReturn($hasImageUrl ? $this->createUrlColumn('IMAGE_URL') : null);
        $widget->method('getThumbnailUrlColumn')->willReturn($hasThumbnailUrl ? $this->createUrlColumn('THUMBNAIL_URL') : null);

        return new class($widget) {
            use SlickGalleryTrait {
                buildJsUrlForThumbnail as public buildThumbnailUrl;
            }

            /**
             * Keeps facade registration outside this local generator fixture.
             */
            public function __construct(private ImageGallery $widget)
            {
            }

            /**
             * Returns the gallery configuration under test.
             */
            public function getWidget() : ImageGallery
            {
                return $this->widget;
            }

            /**
             * Marks file-server delegation without requiring its HTTP infrastructure.
             */
            protected function buildJsUrlForHttpFileFacade(string $oRowJs, string $widthJs = null, string $heightJs = null) : string
            {
                return "fileThumbnail({$oRowJs}, {$widthJs}, {$heightJs})";
            }

            /**
             * Uploads are outside the thumbnail generator.
             */
            protected function buildJsUploadSend(string $oParamsJs, string $onUploadCompleteJs, string $onUploadErrorJs, string $fnUploadProgressJs) : string
            {
                throw new \LogicException('Uploads are not used by this fixture.');
            }

            /**
             * Uploads are outside the thumbnail generator.
             */
            protected function getUploader() : Uploader
            {
                throw new \LogicException('Uploads are not used by this fixture.');
            }
        };
    }

    /**
     * Supplies a URL column with a base URL to exercise URL composition.
     */
    private function createUrlColumn(string $name) : DataColumn
    {
        $type = $this->createStub(UrlDataType::class);
        $type->method('getBaseUrl')->willReturn('https://images.example.test/');
        $column = $this->createStub(DataColumn::class);
        $column->method('getDataType')->willReturn($type);
        $column->method('getDataColumnName')->willReturn($name);
        return $column;
    }
}
