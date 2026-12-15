<?php

namespace exface\Core\Tests\PHPUnit\Unit\Widgets;

use exface\Core\Exceptions\Widgets\WidgetConfigurationError;
use exface\Core\Widgets\ImageGallery;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Verifies parsing of the configurable thumbnail aspect ratio.
 */
class ImageGalleryThumbnailAspectRatioTest extends TestCase
{
    /**
     * Normalizes whitespace in valid designer input.
     */
    public function testAcceptsWidthAndHeightSeparatedByAsterisk() : void
    {
        $gallery = (new ReflectionClass(ImageGallery::class))->newInstanceWithoutConstructor();
        $gallery->setThumbnailAspectRatio(' 16 * 9 ');
        self::assertSame('16*9', $gallery->getThumbnailAspectRatio());
    }

    /**
     * Rejects a zero denominator before thumbnail sizing.
     */
    public function testRejectsZeroHeight() : void
    {
        $gallery = (new ReflectionClass(ImageGallery::class))->newInstanceWithoutConstructor();
        $this->expectException(WidgetConfigurationError::class);
        $gallery->setThumbnailAspectRatio('16*0');
    }
}
