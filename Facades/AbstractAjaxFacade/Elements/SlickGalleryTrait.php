<?php
namespace exface\Core\Facades\AbstractAjaxFacade\Elements;

use exface\Core\Factories\WidgetLinkFactory;
use exface\Core\Interfaces\Widgets\WidgetLinkCoordinateInterface;
use exface\Core\Exceptions\Widgets\WidgetCoordinateUnresolvableError;

use exface\Core\CommonLogic\UxonObject;
use exface\Core\Widgets\ButtonGroup;
use exface\Core\Interfaces\Actions\iReadData;
use exface\Core\Interfaces\Actions\ActionInterface;
use exface\Core\Factories\ActionFactory;
use exface\Core\Actions\SaveData;
use exface\Core\DataTypes\UrlDataType;
use exface\Core\Widgets\Button;
use exface\Core\Exceptions\Facades\FacadeRuntimeError;
use exface\Core\CommonLogic\DataSheets\DataColumn;
use exface\Core\Facades\AbstractAjaxFacade\Formatters\JsDateFormatter;
use exface\Core\Factories\DataTypeFactory;
use exface\Core\DataTypes\DateTimeDataType;
use exface\Core\Exceptions\Widgets\WidgetConfigurationError;
use exface\Core\CommonLogic\Constants\Icons;
use exface\Core\Actions\DownloadFile;
use exface\Core\Widgets\DataButton;
use exface\Core\Interfaces\Model\Behaviors\FileBehaviorInterface;

/**
 * Helps implement ImageCarousel widgets with jQuery and the slick.
 * 
 * See
 * 
 * - EuiImageCarousel (jEasyUI facade) for an example.
 * - https://kenwheeler.github.io/slick for more configuration options.
 * - https://github.com/mreq/slick-lightbox for lightbox zoom options.
 * 
 * To use this trait, you will need the following JS dependency:
 * 
 * ```
 * "npm-asset/slick-carousel": "^1.8",
 * "npm-asset/slick-lightbox" : "~0.2.12"
 * 
 * ```
 * 
 * If your facade is based on the `AbstractAjaxFacade`, add these configuration options
 * to the facade config file. Make sure, each config option points to an existing
 * inlcude file!
 * 
 * ```
 *  "LIBS.SLICK.SLICK_JS": "npm-asset/slick-carousel/slick/slick.min.js",
 *	"LIBS.SLICK.SLICK_CSS": "npm-asset/slick-carousel/slick/slick.css",
 *	"LIBS.SLICK.THEME_CSS": "npm-asset/slick-carousel/slick/slick-theme.css",
 *	"LIBS.SLICK.LIGHTBOX_JS": "npm-asset/slick-lightbox/dist/slick-lightbox.min.js",
 *	"LIBS.SLICK.LIGHTBOX_CSS": "npm-asset/slick-lightbox/dist/slick-lightbox.css",
 *	
 * ```
 * 
 * For the horizontal slider to work automatically with images of different
 * diemnsions, add the following code to the facade's CSS. This makes sure,
 * the image height allways fits the height of the element.
 * 
 * ```
.slick-carousel.horizontal .slick-list {padding: 10px; box-sizing: border-box;}
.slick-carousel.horizontal .slick-list, 
.slick-carousel.horizontal .slick-track, 
.slick-carousel.horizontal .slick-slide, 
.slick-carousel.horizontal .slick-slide img {height: 100%}
.slick-carousel.horizontal .slick-slide {margin-left: 10px; box-sizing: border-box;}
.slick-carousel.horizontal .slick-prev.slick-arrow {left: 5px; z-index: 1;}
.slick-carousel.horizontal .slick-next.slick-arrow {right: 5px; z-index: 1;}
.slick-carousel.horizontal .slick-arrow:before {color: #404040}
.slick-carousel .slick-slide {overflow: hidden;}
.slick-lightbox .slick-prev.slick-arrow {z-index: 1}
.imagecarousel-file {height: 100%; width: 150px; position: relative; background-color: #f5f5f5; cursor: pointer;}
.imagecarousel-file > i {position: absolute; top: 50%; left: 50%; transform: translate(-50%, -50%); font-size: 200%}
.imagecarousel-overlay {position: absolute; top: 0; width: 100%; height: 100%}

 * ```
 * 
 * @link https://kenwheeler.github.io/slick/
 * @link https://github.com/exface/core/blob/1.x-dev/Docs/developer_docs/Facades/Common_JS_libraries/SlickGallery.md
 * 
 * @author Andrej Kabachnik
 * 
 * @method \exface\Core\Widgets\Imagegallery getWidget()
 *        
 */
trait SlickGalleryTrait
{
    use JsDataValueTrait;

    use JsUploaderTrait;
    
    private $btnZoom = null;
    
    private $btnBrowse = null;
    
    private $btnDownload = null;

    /**
     * Builds JavaScript that returns a callback for removing the selected slide via the toolbar button.
     */
    protected function buildJsToRemoveSelectedSlide() : string
    {
        $button = $this->getWidget()->getButtonToRemoveSlide();
        if ($button === null || $button->isHidden() || $button->isDisabled()) {
            return 'return null;';
        }

        return $this->buildJsGetRemoveButtonPress($this->getFacade()->getElement($button)->getId());
    }

    /**
     * Builds JavaScript that returns a press callback if the rendered button is enabled.
     */
    protected function buildJsGetRemoveButtonPress(string $buttonId) : string
    {
        $idJs = $this->escapeString($buttonId, true, false);
        return <<<JS
            const domButton = document.getElementById({$idJs});
            return domButton && !domButton.matches(':disabled, .l-btn-disabled, [aria-disabled="true"]')
                ? () => domButton.click()
                : null;
JS;
    }
    
    /**
     * Send one instant-upload row through the facade's action transport.
     * Run exactly one completion snippet, and call the progress handler with XHR upload events when available.
     *
     * @param string $oParamsJs
     * @param string $onUploadCompleteJs
     * @param string $onUploadErrorJs
     * @param string $fnUploadProgressJs
     * @return string
     */
    protected abstract function buildJsUploadSend(string $oParamsJs, string $onUploadCompleteJs, string $onUploadErrorJs, string $fnUploadProgressJs) : string;
    
    /**
     * Returns the HTML code of the carousel.
     * 
     * @return string
     */
    protected function buildHtmlCarousel() : string
    {
        return <<<HTML

<div id="{$this->getIdOfSlick()}" class="slick-carousel horizontal" style="height: 100%" title={$this->escapeString($this->getHintForSlick(), true, true)}>
    <!-- Slides will be placed here programmatically -->
</div>
	
HTML;
    }
    
    protected function getIdOfSlick() : string
    {
        return $this->getId();
    }
    
    /**
     * Initializes the carousel and binds zoom without taking over configured double-click actions.
     */
    protected function buildJsSlickInit() : string
    {
        if ($this->getWidget()->isZoomable()) {
            $lightboxCaption = '';
            if ($this->getWidget()->hasImageTitleColumn()) {
                $lightboxCaption = <<<JS
            caption: function(element, info){ 
                var sTitle = $(element).closest('.imagecarousel-item').prop('title');
                return $('<p></p>').html(exfTools.string.nl2br(sTitle)).prop('outerHTML'); 
            },
JS;
            }
            
            $zoomOnClickJs = $this->getWidget()->isZoomOnClick() ? 'true' : 'false';
            $doubleClickJs = '';
            if (!$this->getWidget()->isZoomOnClick() && !$this->getWidget()->getButtonsBoundToMouseAction(EXF_MOUSE_ACTION_DOUBLE_CLICK)) {
                $doubleClickJs = <<<JS
    .on('dblclick.exfGalleryZoom', '.imagecarousel-item', function() {
        $(this).find('img[src-download]').first().trigger('click.slickLightbox');
    })
JS;
            }
            $translator = $this->getWorkbench()->getCoreApp()->getTranslator();
            // Slick expects HTML inside a JavaScript string, even in facades that default to HTML escaping.
            $prevJs = $this->escapeString('<button type="button" class="slick-prev exf-gallery-lightbox-arrow" aria-label="'
                . htmlspecialchars($translator->translate('WIDGET.IMAGEGALLERY.BUTTON_PREVIOUS_IMAGE'), ENT_QUOTES, 'UTF-8') . '"></button>', true, false);
            $nextJs = $this->escapeString('<button type="button" class="slick-next exf-gallery-lightbox-arrow" aria-label="'
                . htmlspecialchars($translator->translate('WIDGET.IMAGEGALLERY.BUTTON_NEXT_IMAGE'), ENT_QUOTES, 'UTF-8') . '"></button>', true, false);
            
            // Initialize the Slick LightBox plugin. This adds another Slick gallery, that
            // shows in a full-page overlay and allows to loop through all zoomable images
            // of the original gallery.
            // By default, this only works for `img` tags matching the `itemSelector`.
            // To make it work with PDFs and potentially other things with iFrame preview,
            // we use an on-show script, that hides the fake <img> tags and creates an
            // iFrame instead.
            $lightboxInit = <<<JS

    $("#{$this->getIdOfSlick()}")
    .slickLightbox({
        src: 'src-download',
        itemSelector: '.imagecarousel-item img[src-download]',
        shouldOpen: function(oLightbox, jqItem, oEvent){
            return {$zoomOnClickJs} || oEvent.namespace === 'slickLightbox';
        },
        slick: {
            arrows: true,
            prevArrow: {$prevJs},
            nextArrow: {$nextJs}
        },
        {$lightboxCaption}
    })
    {$doubleClickJs}
    .on({
        'show.slickLightbox': function(p1, p2){ 
            var jqSlickBig = $($("#{$this->getIdOfSlick()}")[0].slickLightbox.slick[0]);
            jqSlickBig.find('.slick-lightbox-slick-img').each(function(i, img) {
                var jqImg = $(img);
                var sSrc = jqImg.attr('src');
                var iHeightCaption = 0;
                if (sSrc.startsWith('iframe:')) {
                    jqImg.attr('src', '');
                    iHeightCaption = jqImg.siblings('.slick-lightbox-slick-caption').height();
                    sSrc = sSrc.substring(7);
                    jqImg.hide();
                    $('<iframe src="' + sSrc + '" style="width: 90vw; height: calc(90vh - ' + iHeightCaption + 'px)"></iframe>').insertAfter(jqImg);
                } 
            });          
        }
    });

JS;
        } else {
            $lightboxInit = '';
        }
        
        $thumbnailRatioCss = str_replace('*', ' / ', $this->getWidget()->getThumbnailAspectRatio());
        return <<<JS

    $("#{$this->getIdOfSlick()}").css({
        '--exf-gallery-thumbnail-height': '{$this->getSlickThumbHeight()}px',
        '--exf-gallery-thumbnail-ratio': '{$thumbnailRatioCss}'
    }).slick({
        infinite: false,
        rows: 0,
        {$this->buildJsSlickOrientationOptions()}
        {$this->buildJsSlickOptions()}
    });
    {$lightboxInit}
    
    $(document).on('click', '#{$this->getIdOfSlick()} .imagecarousel-item', function(e) {
        var jqEl = $(e.target);
        $('#{$this->getIdOfSlick()} .imagecarousel-item').removeClass('selected');
        jqEl.closest('.imagecarousel-item').addClass('selected');
        {$this->getOnChangeScript()}
    });

    $("#{$this->getIdOfSlick()}").append({$this->escapeString($this->buildHtmlNoDataOverlay(), true, false)});

    $("#{$this->getIdOfSlick()}").find('.slick-track').height({$this->getSlickThumbHeight()});

JS;
    }
    
    /**
     * Returns the options for slick initialization (ending with a comma!).
     * 
     * This method is intended to be overridden in facades, so they can add
     * their own options like buttons, styling, etc.
     * 
     * @return string
     */
    protected function buildJsSlickOptions() : string
    {
        return "";
    }
        
    protected function buildJsSlickOrientationOptions() : string
    {
        $verticalOptions = $this->getWidget()->isVertical() === true ? 'vertical: true,' : '';
        return <<<JS
        
        variableWidth: true,
        {$verticalOptions}
JS;
    }

    /**
     * Returns an array of <head> tags required for this trait to work
     * 
     * @return string[]
     */
    protected function buildHtmlHeadTagsSlick()
    {
        $includes = [];
        $facade = $this->getFacade();
        $includes[] = '<script type="text/javascript" src="' . $facade->buildUrlToSource('LIBS.SLICK.SLICK_JS') . '"></script>';
        $includes[] = '<link rel="stylesheet" type="text/css" href="' . $facade->buildUrlToSource('LIBS.SLICK.SLICK_CSS') . '">';
        $includes[] = '<link rel="stylesheet" type="text/css" href="' . $facade->buildUrlToSource('LIBS.SLICK.THEME_CSS') . '">';
        $includes[] = '<link rel="stylesheet" type="text/css" href="' . $facade->buildUrlToVendorFile('exface/core/Facades/AbstractAjaxFacade/js/slick-gallery-upload.css') . '">';
        
        if ($this->getWidget()->isZoomable()) {
            $includes[] = '<script type="text/javascript" src="' . $facade->buildUrlToSource('LIBS.SLICK.LIGHTBOX_JS') . '"></script>';
            $includes[] = '<link rel="stylesheet" type="text/css" href="' . $facade->buildUrlToSource('LIBS.SLICK.LIGHTBOX_CSS') . '">';
        }
        
        return $includes;
    }
    
    /**
     * 
     * @param ButtonGroup $btnGrp
     * @param int $index
     */
    protected function addCarouselFeatureButtons(ButtonGroup $btnGrp, int $index = 0) : void
    {        
        $widget = $this->getWidget();
        $translator = $widget->getWorkbench()->getCoreApp()->getTranslator();
        
        if ($widget->isUploadEnabled()) {
            $this->btnBrowse = $btnGrp->addButton($btnGrp->createButton(new UxonObject([
                'widget_type' => 'DataButton',
                'icon' => Icons::FOLDER_OPEN_O,
                'caption' => $translator->translate('WIDGET.IMAGEGALLERY.BUTTON_BROWSE'),
                'hide_caption' => true,
                'align' => 'right',
                'action' => [
                    'alias' => 'exface.Core.CustomFacadeScript',
                    'script' => <<<JS
                        $('#{$this->getIdOfSlick()}-uploader').click();
JS
                ]
            ])), $index);
            
            $removeButton = $widget->getButtonToRemoveSlide();
            if ($removeButton !== null && ! in_array($removeButton, $btnGrp->getButtons(), true)) {
                if (! $removeButton->hasAction()) {
                    $removeButton->setAction(new UxonObject([
                        'alias' => 'exface.Core.CustomFacadeScript',
                        'script' => <<<JS
                        var jqCarousel = $('#{$this->getIdOfSlick()}');
                        var jqActiveSlide = jqCarousel.find('.imagecarousel-item.selected');
                        var iSlideIdx = jqActiveSlide.index();
                        var oData = jqCarousel.data({$this->getJqDataProperty()});
                        if (jqActiveSlide.length !== 0 && oData.rows !== undefined && iSlideIdx > -1) {
                            jqCarousel.slick('slickRemove', iSlideIdx);
                            oData.rows.splice(iSlideIdx, 1);
                            if (oData.rows.length === 0) {
                                {$this->buildJsShowNoDataOverlay()};
                            }
                            jqCarousel.data({$this->getJqDataProperty()}, oData);
                        }
JS
                    ]));
                }
                $btnGrp->addButton($removeButton, $index);
            }
        }
        
        if ($widget->isDownloadEnabled()) {
            $filenameJs = $widget->hasFilenameColumn() ? "oRow['{$widget->getFilenameColumn()->getDataColumnName()}']" : "''";
            $this->btnDownload = $btnGrp->addButton($btnGrp->createButton(new UxonObject([
                'widget_type' => 'DataButton',
                'icon' => Icons::DOWNLOAD,
                'caption' => $translator->translate('WIDGET.IMAGEGALLERY.BUTTON_DOWNLOAD'),
                'hide_caption' => true,
                'align' => 'right',
                'action' => [
                    'alias' => 'exface.Core.CustomFacadeScript',
                    'script' => <<<JS
                        var aRows = {$this->buildJsDataGetter(ActionFactory::createFromString($this->getWorkbench(), DownloadFile::class, $widget))}.rows || [];
                        aRows.forEach(function(oRow) {
                            var sUrl = {$this->buildJsUrlForImage('oRow')};
                            var a;

                            if (! sUrl) {
                                {$this->buildJsShowMessageError($this->escapeString($this->translate('WIDGET.IMAGEGALLERY.CANNOT_DOWNLOAD_WITHOUT_URL')))}
                            }

                            a = $("<a>").attr("href", sUrl).attr("download", {$filenameJs}).appendTo("body");
                            a[0].click();
                            a.remove();
                        });
                        
JS
                ]
            ])), $index);
        }
        
        if ($widget->isZoomable()) {
            $this->btnZoom = $btnGrp->addButton($btnGrp->createButton(new UxonObject([
                'widget_type' => 'DataButton',
                'icon' => Icons::SEARCH_PLUS,
                'caption' => $translator->translate('WIDGET.IMAGEGALLERY.BUTTON_ZOOM'),
                'hide_caption' => true,
                'align' => 'right',
                'action' => [
                    'alias' => 'exface.Core.CustomFacadeScript',
                    'script' => <<<JS
                        var jqCarousel = $('#{$this->getIdOfSlick()}');
                        var jqActiveSlide = jqCarousel.find('.imagecarousel-item.selected');
                        var jqImage = (jqActiveSlide.length ? jqActiveSlide : jqCarousel.find('.imagecarousel-item'))
                            .find('img[src-download]').first();
                        jqImage.trigger('click.slickLightbox');
JS
                ]
            ])), $index);
        }
        
        return;
    }
    
    /**
     * 
     * @return Button|NULL
     */
    protected function getZoomButton() : ?Button
    {
        return $this->btnZoom;
    }
    
    /**
     * {@inheritDoc}
     * @see AbstractJqueryElement::validateValueGetterCoordinate()
     */
    protected function validateValueGetterCoordinate(WidgetLinkCoordinateInterface $coord) : void
    {
        $this->validateDataValueGetterCoordinate($coord);
    }

    /**
     * {@inheritDoc}
     * @see AbstractJqueryElement::buildJsValueGetter()
     */
    public function buildJsValueGetter(string|WidgetLinkCoordinateInterface|null $coord = null) : string
    {
        $coord = WidgetLinkFactory::createCoordinateFromAnything($coord);
        $this->validateValueGetterCoordinate($coord);
        $col = $coord->findColumn($this->getWidget());
        if ($col === null) {
            throw new WidgetCoordinateUnresolvableError($this->getWidget(), $coord, 'Cannot get gallery value: column "' . $coord->getColumnCoordinate() . '" not found!');
        }
        $rowsJs = "(($('#{$this->getIdOfSlick()}').data({$this->getJqDataProperty()}) || {}).rows || [])";
        $row = $coord->getRowCoordinate();
        if ($coord->isTargetingRowNumber()) {
            if (! $coord->hasAggregator()) {
                $nameJs = json_encode($col->getDataColumnName(), JSON_THROW_ON_ERROR);
                return "(function(rows){ return rows[{$row}] === undefined ? '' : (rows[{$row}][{$nameJs}] ?? ''); })({$rowsJs})";
            }
            $rowsJs = "(function(rows){ return rows[{$row}] === undefined ? [] : [rows[{$row}]]; })({$rowsJs})";
        } elseif ($coord->isTargetingLoadedRows() !== true) {
            $rowsJs = <<<JS
(function(rows){
    var selected = [];
    $('#{$this->getIdOfSlick()}').find('.imagecarousel-item.selected').each(function(){
        selected.push(rows[$(this).index()]);
    });
    return selected;
})({$rowsJs})
JS;
        }
        return $this->buildJsAggregateColumnValues($rowsJs, $col, $coord);
    }
    
    /**
     * 
     * @see AbstractJqueryElement::buildJsDataGetter()
     */
    public function buildJsDataGetter(ActionInterface $action = null)
    {
        $widget = $this->getWidget();
        $dataObj = $this->getMetaObjectForDataGetter($action);
        // Determine the columns we need in the actions data
        $colNamesList = implode(',', $widget->getActionDataColumnNames());
        
        if ($action !== null && $action->isDefinedInWidget() && $action->getWidgetDefinedIn() instanceof DataButton) {
            $customMode = $action->getWidgetDefinedIn()->getInputRows();
        } else {
            $customMode = null;
        }
        
        switch (true) {
            case $customMode === DataButton::INPUT_ROWS_ALL:
            case $action === null:
                return "($('#{$this->getIdOfSlick()}').data({$this->getJqDataProperty()}) || {oId: '{$widget->getMetaObject()->getId()}', rows: []})";
                break;
                
            // If the button requires none of the rows explicitly
            case $customMode === DataButton::INPUT_ROWS_NONE:
                return '{}';
                
            // If we are reading, than we need the special data from the configurator
            // widget: filters, sorters, etc.
            case $action instanceof iReadData:
                return $this->getFacade()->getElement($widget->getConfiguratorWidget())->buildJsDataGetter($action);
            
            // Use a subsheet for non-instant uploads
            case $customMode === DataButton::INPUT_ROWS_ALL_AS_SUBSHEET:    
            case $widget->isUploadEnabled() && $widget->getUploader()->isInstantUpload() === false
            && $action->implementsInterface('iModifyData')
            && ! $dataObj->is($widget->getMetaObject())
            && $action->getInputMapper($widget->getMetaObject()) === null:
                // If the action is based on the same object as the widget's parent, use the widget's
                // logic to find the relation to the parent. Otherwise try to find a relation to the
                // action's object and throw an error if this fails.
                if ($widget->hasParent() && $dataObj->is($widget->getParent()->getMetaObject()) && $relPath = $widget->getObjectRelationPathFromParent()) {
                    $relAlias = $relPath->toString();
                } elseif ($relPath = $dataObj->findRelationPath($widget->getMetaObject())) {
                    $relAlias = $relPath->toString();
                }
                
                if ($relAlias === null || $relAlias === '') {
                    throw new WidgetConfigurationError($widget, 'Cannot use data from widget "' . $widget->getId() . '" with action on object "' . $dataObj->getAliasWithNamespace() . '": no relation can be found from widget object to action object', '7CYA39T');
                }
                
                // IMPORTANT: make sure to add the current filters to the subsheet, because otherwise data, that was
                // not loaded due to filters will be lost when saving! Saving the subsheet will do dataReplaceByFilters()
                // and if the filters are not passed here, ALL data related to the current head object UID will be
                // replaced by whatever is currently shown.
                return <<<JS
(function(){
    var oData = ($('#{$this->getIdOfSlick()}').data({$this->getJqDataProperty()}) || {});
    var oConfiguratorData = {$this->getFacade()->getElement($widget->getConfiguratorWidget())->buildJsDataGetter()};
    // Remove any keys, that are not in the columns of the widget
    oData.rows = (oData.rows || []).map(({ $colNamesList }) => ({ $colNamesList }));
    oData.filters = oConfiguratorData.filters;
    
    {$this->buildJsFileNameNormalizer("oData")}

    {$this->buildJsFileNameDuplicateRenamer("oData")}
    
    return {
        oId: '{$dataObj->getId()}',
        rows: [
            {
                '{$relAlias}': $.extend(
                    {}, 
                    {"oId": "{$widget->getMetaObject()->getId()}"}, 
                    oData
                )
            }
        ]
    }
})()
JS;
            break;
        }
        
        return <<<JS
(function(){
    var jqCarousel = $('#{$this->getIdOfSlick()}');
    var aSelectedRows = [];
    var aAllRows = ((jqCarousel.data({$this->getJqDataProperty()}) || {}).rows || []);
    jqCarousel.find('.imagecarousel-item.selected').each(function(i, jqItem){
        aSelectedRows.push(aAllRows[$(jqItem).index()]);
    });
    // Remove any keys, that are not in the columns of the widget
    aSelectedRows = aSelectedRows.map(({ $colNamesList }) => ({ $colNamesList }));
    return {
        oId: '{$widget->getMetaObject()->getId()}',
        rows: aSelectedRows
    };
})()
JS;
    }

    /**
     * It checks all file names of given oData for duplicates
     * and renames those that are found.
     *
     * @param string $oDataJs
     * @return string
     */
    public function buildJsFileNameDuplicateRenamer(string $oDataJs) : string
    {
        
        $uploader = $this->getWidget()->getUploader();
        $fileStorageFieldName = $uploader->getFileContentAttribute()->getAliasWithRelationPath();
        $filenameColName = DataColumn::sanitizeColumnName($uploader->getFilenameAttribute()->getAliasWithRelationPath());

        return <<<JS
      
            (function(oData) {
              let aNameCopysSeen = {};
              
              // counts the names only for the old files:
              oData.rows.forEach(function(oRow) {
                // The fileStorageFieldName variable is only set with data for new file uploads. 
                // And only new file uploads can be renamed.
                if (oRow?.{$fileStorageFieldName} !== undefined || !oRow.{$filenameColName}) return;
                  fillNameCopysSeenArray(aNameCopysSeen, oRow.{$filenameColName});
              });
              
              // new uploads:
              oData.rows.forEach( oRow => {
                  if (oRow?.{$fileStorageFieldName} == undefined || !oRow.{$filenameColName}) return;
                  const sFileName = oRow.{$filenameColName};
                  fillNameCopysSeenArray(aNameCopysSeen, sFileName);
                  
                  if (aNameCopysSeen[sFileName.toLowerCase()] > 0){
                    const iCurrentExtIndex = sFileName.lastIndexOf(".");
                    const sFileNameBase = iCurrentExtIndex >= 0 ? sFileName.slice(0, iCurrentExtIndex) : sFileName;
                    const sCurrentExt = (/(?:\.([^.]+))?$/).exec((sFileName || ''))[1];
                    
                    if (sCurrentExt?.length > 0) {
                      oRow.{$filenameColName} = createNewBaseName(sFileNameBase, sCurrentExt);
                    } else {
                      oRow.{$filenameColName} = createNewBaseName(sFileName);
                    }
                  }
              });
            
              /** 
              * This inner function checks if the new name is also already existing and, 
              * if so, increases the counter number at the end of the file name.
              * ecample: image -> image_1 || image.jpeg -> image_1.jpeg
              * @param sFileNameBase
              * @param sFileExtension
              * @returns {string}
              */
              function createNewBaseName(sFileNameBase, sFileExtension = "") {
                let sDotFileExtension = sFileExtension ? "." + sFileExtension : "";
                let sCurrentFileName = sFileNameBase + sDotFileExtension;
                let nNameCounter = aNameCopysSeen[sCurrentFileName.toLowerCase()] ?? 0 ;
                let sNewFileName = sFileNameBase + "_" + nNameCounter + sDotFileExtension;
                       
                while (aNameCopysSeen[sNewFileName.toLowerCase()] !== undefined) {
                  nNameCounter++;
                  sNewFileName = sFileNameBase + "_" + nNameCounter + sDotFileExtension;
                }
                aNameCopysSeen[sNewFileName.toLowerCase()] = 0;
                return sNewFileName;
              }
              
              /**
              * This inner function fills the aNameCopysSeen array, 
              * witch stores the number of times a given file name has been seen.
              * 
              * @param aNameCopysSeen
              * @param sFileName
              */
              function fillNameCopysSeenArray(aNameCopysSeen, sFileName) {
                const sFileNameLowerCase = sFileName.toLowerCase();
                // aNameCopysSeen[sFileNameLowerCase] is undefined, if the name was not seen yet.
                if (aNameCopysSeen[sFileNameLowerCase] === undefined) {
                  aNameCopysSeen[sFileNameLowerCase] = 0;
                } else {
                  aNameCopysSeen[sFileNameLowerCase]++;
                }
              }
            })($oDataJs);     
JS;
    }

    /**
     * It normalizes filenames to standard NFC format that is used in windows and most linux systems.
     * macOS or other apple system might use NFD to encode unicode characters in filenames.
     * Those can clash with regex expression even though the filename seems valid for the user.
     * See https://aeb.win.tue.nl/linux/uc/nfc_vs_nfd.html
     * @param string $oDataJs
     * @return string
     */
    public function buildJsFileNameNormalizer(string $oDataJs) : string
    {
        $uploader = $this->getWidget()->getUploader();
        $fileStorageFieldName = $uploader->getFileContentAttribute()->getAliasWithRelationPath();
        $filenameColName = DataColumn::sanitizeColumnName($uploader->getFilenameAttribute()->getAliasWithRelationPath());

        return <<<JS
      
            (function(oData) {
              let aNameCopysSeen = {};
              
              // new uploads:
              oData.rows.forEach( oRow => {
                  if (oRow?.{$fileStorageFieldName} == undefined || !oRow.{$filenameColName}) return;
                  const sFileName = oRow.{$filenameColName};
                  oRow.{$filenameColName} = sFileName.normalize("NFC");
              });
            })($oDataJs);      
JS;
    }

    protected function buildJsUrlForHttpFileFacade(string $oRowJs, string $widthJs = null, string $heightJs = null) : string
    {
        $widget = $this->getWidget();
        // If there is no explicit thumbnail URL column, use the uid to generate a URL to the
        // HttpFileServerFacade.
        // IMPORTANT: the UID must not contain slashes - even if they are URL encoded (%2F) as
        // many servers (like Apache) will disallow this for security reasons. So if the UID
        // contains a slash, encode it as Base64URL first and prefix it by `base64URL,` - similarly
        // to a DataURI. See BinaryDataType::convertTextToBase64URL() for more information
        if (! $widget->hasUidColumn()) {
            throw new WidgetConfigurationError($widget, 'Cannot generate thumbnails for ' . $this->getWidget() . ' automatically: neither a `thumbnail_url_attribute_alias` is specified, nor does the widget have UID column!');
        }
        return <<<JS
                    function(){
                        var mUid = oRow['{$widget->getUidColumn()->getDataColumnName()}'];
                        if (mUid === null) {
                            mUid = '';
                        } else if ((typeof mUid === 'string' || mUid instanceof String) && mUid.includes('/')){
                            mUid = 'base64URL,' + btoa(encodeURIComponent(mUid)).replace(/\+/g, "-").replace(/\//g, "_").replace(/=/g, "");
                        }
                        return ('{$widget->buildUrlForImage('[#~uid#]', $widthJs, $heightJs)}').replace('[#~uid#]', encodeURIComponent(mUid));
                    }()
JS;
    }
    
    /**
     * 
     * @param string $oRowJs
     * @return string
     */
    protected function buildJsUrlForImage(string $oRowJs) : string
    {
        $widget = $this->getWidget();
        if (null !== $col = $widget->getImageUrlColumn()) {
            if (($urlType = $col->getDataType()) && $urlType instanceof UrlDataType) {
                $base = $urlType->getBaseUrl();
            }
            return "'{$base}' + {$oRowJs}['{$col->getDataColumnName()}']";
        }
        return $this->buildJsUrlForHttpFileFacade($oRowJs);
    }
    
    /**
     * 
     * @param string $oRowJs
     * @param string $widthJs
     * @param string $heightJs
     * @return string
     */
    protected function buildJsUrlForThumbnail(string $oRowJs, string $widthJs = null, string $heightJs = null) : string
    {
        $widget = $this->getWidget();
        if (null !== $col = $widget->getThumbnailUrlColumn()) {
            if (($urlType = $col->getDataType()) && $urlType instanceof UrlDataType) {
                $base = $urlType->getBaseUrl();
            }
            return "'{$base}' + {$oRowJs}['{$col->getDataColumnName()}']";
        } 
        if ($widget->getImageUrlColumn() !== null
            && $widget->getMetaObject()->getBehaviors()->getByPrototypeClass(FileBehaviorInterface::class)->isEmpty()) {
            return $this->buildJsUrlForImage($oRowJs);
        }
        return $this->buildJsUrlForHttpFileFacade($oRowJs, $widthJs, $heightJs);
    }
    
    /**
     * 
     * @param string $jqSlickJs
     * @param string $oDataJs
     * @return string
     */
    protected function buildJsSlickSlidesFromData(string $jqSlickJs, string $oDataJs) : string
    {
        $widget = $this->getWidget();
        
        if ($widget->hasMimeTypeColumn()) {
            $mimeTypeJs = "oRow['{$widget->getMimeTypeColumn()->getDataColumnName()}']";
        } else {
            $mimeTypeJs = 'null';
        }
        
        $tooltipJs = '';
        foreach ($widget->getColumns() as $col) {
            if ($col->isHidden()) {
                continue;
            }
            $colFormatter = $this->getFacade()->getDataTypeFormatter($col->getDataType());
            $tooltipJs .= ($tooltipJs !== '' ? 'sTooltip += "\\n";' : '') . "sTooltip += " . ($col->getCaption() ? '"' . $this->escapeString($col->getCaption(), false) . ': " ' : '""') . " + " . $colFormatter->buildJsFormatter("oRow['{$col->getDataColumnName()}']") . ";\n";
        }
        $titleJs = '';
        if ($widget->hasImageTitleColumn()) {
            $col = $widget->getImageTitleColumn();
            $titleJs = 'sTitle = ' . $this->getFacade()->getDataTypeFormatter($col->getDataType())->buildJsFormatter("oRow['{$col->getDataColumnName()}']") . ';';
            $tooltipJs = "sTooltip += sTitle;\n" . ($tooltipJs !== '' ? 'sTooltip += "\\n\\n";' . $tooltipJs : '');
        }
        
        
        return <<<JS

                (function(){
                    var aRows = ($oDataJs.rows || []);
                    $jqSlickJs.triggerHandler('exfGalleryDataReplaced');
                    $jqSlickJs.data({$this->getJqDataProperty()}, $oDataJs);
                    var oLastLoaded = {
                        oId: $oDataJs.oId || '{$this->getMetaObject()->getId()}',
                        rows: $oDataJs.rows ? Array.from($oDataJs.rows) : []
                    }
                    $('#{$this->getIdOfSlick()}').data({$this->getJqLastLoadedProperty()}, oLastLoaded);
    
                    $jqSlickJs.slick('slickRemove', null, null, true);
    
    				aRows.forEach(function(oRow, i) {
                        var sSrc = {$this->buildJsUrlForThumbnail('oRow', $this->getSlickThumbWidth(), $this->getSlickThumbHeight())};
                        var sSrcLarge = {$this->buildJsUrlForImage('oRow')};
                        var sTitle = '';
                        var sTooltip = '';
                        var sMimeType = {$mimeTypeJs};
                        var sIcon = '';

                        {$titleJs}
                        {$tooltipJs}

                        if (sMimeType === null || sMimeType.startsWith('image')) {
                            $jqSlickJs.slick('slickAdd', {$this->buildJsSlideTemplate("'<img class=\"exf-gallery-thumbnail\" src=\"' + sSrc + '\" src-download=\"' + sSrcLarge + '\" alt=\"' + sTitle + '\" />'", '', 'sTooltip')});
                        } else {
                            switch (sMimeType.toLowerCase()) {
                                case 'application/pdf': sIcon = 'fa fa-file-pdf-o'; break;
                                default: sIcon = 'fa fa-file-o';
                            }
                            $jqSlickJs.slick('slickAdd', {$this->buildJsSlideTemplateFile('sTitle', 'sMimeType', '', 'sTooltip', false, 'sSrcLarge')});
                        }
                    });

                    if (aRows.length > 0) {
                        $('#{$this->getIdOfSlick()}-nodata').hide();
                    } else {
                        {$this->buildJsShowNoDataOverlay()};
                    }
                    $jqSlickJs.triggerHandler('exfGallerySlidesRendered', [aRows]);

                })();

JS;
    }
    
    /**
     * Maximum width of a generated thumbnail at the configured slide height.
     * @return int
     */
    protected function getSlickThumbWidth() : int
    {
        [$width, $height] = explode('*', $this->getWidget()->getThumbnailAspectRatio());
        return max(1, (int) floor($this->getSlickThumbHeight() * ($width / $height)));
    }
    
    /**
     * 
     * @return int
     */
    protected function getSlickThumbHeight() : int
    {
        return 190;
    }
    
    /**
     * 
     * @param string $imgJs
     * @param string $cssClass
     * @return string
     */
    protected function buildJsSlideTemplate(string $imgJs, string $cssClass = '', string $sTooltipJs = '', bool $addPopupButton = false) : string
    {
        $buttonsHtml = '';
        if ($addPopupButton === true) {
            $buttonsHtml .= "<button><i class=\"fa fa-pencil-square\" aria-hidden=\"true\"></i></button>";
        }
        return "'<div class=\"imagecarousel-item {$cssClass}\" title=\"' + {$sTooltipJs} + '\">' + {$imgJs} + '{$buttonsHtml}</div>'";
    }
    
    /**
     * 
     * @param string $sFileNameJs
     * @param string $sMimeTypeJs
     * @param string $cssClass
     * @return string
     */
    protected function buildJsSlideTemplateFile(string $sFileNameJs, string $sMimeTypeJs, string $cssClass = '', string $sTooltipJs = null, bool $addPopupButton = false, string $sSrcLargeJs = null) : string
    {
        $sTooltipJs = $sTooltipJs ?? $sFileNameJs;
        $hiddenImg = $sSrcLargeJs === null ? '' : "<img class=\"imagecarousel-iframe\" src-download=\"iframe:' + $sSrcLargeJs + '\" />";
        return <<<JS
                            (function(){
                                var sHiddenImg = '';
                                switch ($sMimeTypeJs.toLowerCase()) {
                                    case 'application/pdf': 
                                        sIcon = 'fa fa-file-pdf-o';
                                        sHiddenImg = '{$hiddenImg}';
                                        break;
                                    default: 
                                        sIcon = 'fa fa-file-o';
                                }
                                return {$this->buildJsSlideTemplate("'<i class=\"' + sIcon + '\"></i>' + sHiddenImg + '<div class=\"imagecarousel-title\">' + $sFileNameJs + '</div>'", $cssClass . ' imagecarousel-file', $sTooltipJs, $addPopupButton)};
                            })()

JS;
    }
    
    /**
     * Returns a JS snippet, that empties the table (removes all rows).
     *
     * @return string
     */
    protected function buildJsDataResetter() : string
    {
        return <<<JS
        
            $('#{$this->getIdOfSlick()}').triggerHandler('exfGalleryDataReplaced');
            $('#{$this->getIdOfSlick()}')
                .data({$this->getJqDataProperty()}, {})
                .data({$this->getJqLastLoadedProperty()}, {})
                .slick('slickRemove', null, null, true);
            {$this->buildJsShowNoDataOverlay()};
           
JS;
    }
    
    /**
     * 
     * @see AbstractJqueryElement::buildCssWidthDefaultValue()
     */
    protected function buildCssWidthDefaultValue() : string
    {
        return $this->getWidget()->isHorizontal() ? '100%' : $this->getWidthRelativeUnit() . 'px';
    }
    
    /**
     * Makes a slick carousel have a default height of 6
     *
     * @see AbstractJqueryElement::buildCssHeightDefaultValue()
     */
    protected function buildCssHeightDefaultValue()
    {
        return $this->getWidget()->isHorizontal() ? ($this->getHeightRelativeUnit() * 6) . 'px' : '100%';
    }
    
    /**
     * Bind native file input, drop and paste events to a shared per-gallery upload queue.
     *
     * @param string $jqSlickJs
     * @return string
     */
    protected function buildJsUploaderInit(string $jqSlickJs, string $uploaderSlideCssClass = '') : string
    {
        if ($this->getWidget()->isUploadEnabled() === false) {
            return '';
        }
        
        $widget = $this->getWidget();
        $uploader = $this->getUploader();
        $instant = $uploader->isInstantUpload();
        $instantJs = $instant ? 'true' : 'false';
        $actionParams = [];
        $actionEffectsJs = '';
        if ($instant) {
            $uploadButton = $uploader->getInstantUploadButton();
            $uploadAction = $uploader->getInstantUploadAction();
            $actionParams = [
                'resource' => $this->getPageId(),
                'element' => $uploadButton->getId(),
                'object' => $widget->getMetaObject()->getId(),
                'action' => $uploadAction->getAliasWithNamespace(),
            ];
            $sendJs = $this->buildJsUploadSend('oParams', 'fnDone(true);', 'fnDone(false);', 'fnProgress');
            $uploadJs = <<<JS
                const bUploaded = await new Promise(function(fnDone) { {$sendJs} });
                if (bUploaded && iVersion === iDataVersion) {
                    sLastUploadedName = oFile.name;
                }
                return bUploaded;
JS;
            $actionEffectsJs = $this->getFacade()->getElement($uploadButton)->buildJsTriggerActionEffects($uploadAction);
        } else {
            $uploadJs = $this->buildJsUploadStore('oParams', <<<JS
                jqGallery.slick('slickAdd', jqPreview[0]);
                jqNoData.hide();
                fnRevealSlide(jqPreview.index());
JS);
        }
        $actionParamsJs = json_encode((object) $actionParams, JSON_THROW_ON_ERROR);
        
        $filenameColName = DataColumn::sanitizeColumnName($uploader->getFilenameAttribute()->getAliasWithRelationPath());
        $contentColName = DataColumn::sanitizeColumnName($uploader->getFileContentAttribute()->getAliasWithRelationPath());
        $fileColumnsJs = '';
        if ($uploader->hasFileModificationTimeAttribute()) {
            $fileColumnsJs .= DataColumn::sanitizeColumnName($uploader->getFileModificationTimeAttribute()->getAliasWithRelationPath()) . ": oFile.lastModified,";
        }
        if ($uploader->hasFileSizeAttribute()) {
            $fileColumnsJs .= DataColumn::sanitizeColumnName($uploader->getFileSizeAttribute()->getAliasWithRelationPath()) . ": oFile.size,";
        }
        if ($uploader->hasFileMimeTypeAttribute()) {
            $fileColumnsJs .= DataColumn::sanitizeColumnName($uploader->getFileMimeTypeAttribute()->getAliasWithRelationPath()) . ": oFile.type,";
        }

        $resizeJs = '';
        if ($uploader->getImageResizeToMaxSide() > 0) {
            $resize = $this->buildJsResizeImageFile('oFile', (string) $uploader->getImageResizeToMaxSide(), (string) ($uploader->getImageResizeQuality() / 100));
            $resizeJs = "if (['image/jpeg', 'image/png'].includes(oFile.type)) { oFile = await {$resize}; }";
        }
        $acceptJs = json_encode(implode(',', array_merge(
            array_map(fn ($extension) => '.' . $extension, $uploader->getAllowedFileExtensions()),
            $uploader->getAllowedMimeTypes()
        )), JSON_THROW_ON_ERROR);
        $multipleJs = $uploader->getMaxFiles() === 1 ? 'false' : 'true';
        $translator = $this->getWorkbench()->getCoreApp()->getTranslator();
        $dropTextJs = $this->escapeString($translator->translate('WIDGET.IMAGEGALLERY.HINT_DROP_HERE'));
        $uploadTextJs = $this->escapeString($translator->translate('WIDGET.IMAGEGALLERY.UPLOADING'));
        $newTextJs = $this->escapeString($translator->translate('WIDGET.IMAGEGALLERY.NEW_UNSAVED'));
        $editTextJs = $this->escapeString($translator->translate('WIDGET.UPLOADER.UPLOAD_EDIT_POPUP.TITLE'));
        $removeTextJs = $this->escapeString($this->getWidget()->getButtonToRemoveSlide()?->getCaption(), true, false);
        $removePressJs = $this->buildJsToRemoveSelectedSlide();
        $errorTextJs = $this->escapeString($translator->translate('WIDGET.IMAGEGALLERY.ERROR_PREPARE_UPLOAD'));
        $encoderJs = $this->buildJsFileContentEncoder($uploader->getFileContentAttribute()->getDataType(), 'sBinary', 'oFile.type');
        $slideClassJs = $this->escapeString(trim('imagecarousel-pending ' . $uploaderSlideCssClass));

        return <<<JS
    (function(jqGallery) {
        if (!jqGallery.length || jqGallery.data('_exfGalleryUploader')) {
            return;
        }
        const bInstant = {$instantJs};
        const jqNoData = jqGallery.children('.imagecarousel-overlay');
        const jqInput = $('<input type="file" hidden>').attr({
            id: '{$this->getIdOfSlick()}-uploader',
            accept: {$acceptJs}
        }).prop('multiple', {$multipleJs});
        const jqDrop = $('<div class="exf-gallery-drop" hidden>').text({$dropTextJs});
        const jqProgress = $('<progress max="100">').attr('aria-label', {$uploadTextJs});
        const jqStatus = $('<div class="exf-gallery-upload-status" hidden>').append(jqProgress);
        const aQueue = [];
        let bProcessing = false;
        let iActive = 0;
        let iCompleted = 0;
        let iDataVersion = 0;
        let iDragDepth = 0;
        let sLastUploadedName = null;

        const fnRevealSlide = function(iSlide) {
            if (iSlide < 0) {
                return;
            }
            const oSlick = jqGallery.slick('getSlick');
            let iFirstSlide = iSlide;
            if (oSlick.options.variableWidth && !oSlick.options.vertical && !oSlick.options.centerMode) {
                const domSlide = oSlick.\$slides[iSlide];
                const fViewportWidth = oSlick.\$list.width();
                const oSlideRect = domSlide.getBoundingClientRect();
                // Start at the earliest thumbnail that fits alongside the new one.
                while (iFirstSlide > 0) {
                    const oPreviousRect = oSlick.\$slides[iFirstSlide - 1].getBoundingClientRect();
                    const fSpan = oSlick.options.rtl ? oPreviousRect.right - oSlideRect.left : oSlideRect.right - oPreviousRect.left;
                    if (fSpan > fViewportWidth) {
                        break;
                    }
                    iFirstSlide--;
                }
            }
            jqGallery.slick('slickGoTo', iFirstSlide, true);
            jqGallery.slick('setPosition');
        };
        const fnGetRemovePress = function() {
            {$removePressJs}
        };
        const fnShowError = function(sError) { {$this->buildJsShowError('sError')} };
        const fnProgress = function(oEvent) {
            if (oEvent.lengthComputable && oEvent.total > 0) {
                jqProgress.val(100 * oEvent.loaded / oEvent.total);
            }
        };
        const fnPrepare = async function(oFile, iVersion) {
            {$resizeJs}
            if (!{$this->buildJsFileValidator('oFile', 'fnShowError')}) {
                return false;
            }
            const sBinary = await new Promise(function(fnResolve, fnReject) {
                const oReader = new FileReader();
                oReader.onload = () => fnResolve(oReader.result);
                oReader.onerror = () => fnReject(oReader.error);
                oReader.onabort = fnReject;
                oReader.readAsBinaryString(oFile);
            });
            if (!jqGallery[0].isConnected || iVersion !== iDataVersion) {
                return false;
            }
            const oParams = {$actionParamsJs};
            oParams.data = {
                oId: '{$widget->getMetaObject()->getId()}',
                rows: [{
                    {$filenameColName}: oFile.name,
                    {$fileColumnsJs}
                    {$contentColName}: {$encoderJs},
                }]
            };
            const jqPreview = $('<div class="imagecarousel-item">').attr('title', oFile.name).addClass({$slideClassJs});
            const jqFile = $('<div class="imagecarousel-file">')
                .append($('<i aria-hidden="true">').addClass(oFile.type === 'application/pdf' ? 'fa fa-file-pdf-o' : 'fa fa-file-o'))
                .append($('<div class="imagecarousel-title">').text(oFile.name));
            if (oFile.type.startsWith('image/')) {
                const jqImage = $('<img class="exf-gallery-thumbnail">').attr('alt', oFile.name)
                    .attr('src', 'data:' + oFile.type + ';base64,' + btoa(sBinary)).appendTo(jqPreview);
                // Measure the preview only after its intrinsic width is available.
                try {
                    await jqImage[0].decode();
                } catch (oError) {
                    console.warn('Could not decode the gallery thumbnail; showing the file icon instead.', oError);
                    jqImage.replaceWith(jqFile);
                }
                if (!jqGallery[0].isConnected || iVersion !== iDataVersion) {
                    return false;
                }
            } else {
                jqPreview.append(jqFile);
            }
            if (bInstant) {
                jqStatus.prepend(jqPreview);
            } else {
                const jqActions = $('<span class="exf-gallery-pending-actions">').append(
                    $('<button type="button" class="exf-gallery-edit">').attr({title: {$editTextJs}, 'aria-label': {$editTextJs}})
                        .append('<i class="fa fa-pencil-square" aria-hidden="true"></i>')
                );
                if (fnGetRemovePress()) {
                    jqActions.append(
                        $('<button type="button" class="exf-gallery-remove">').attr({title: {$removeTextJs}, 'aria-label': {$removeTextJs}})
                            .append('<i class="fa fa-trash" aria-hidden="true"></i>')
                            .on('click', function(oEvent) {
                                oEvent.stopPropagation();
                                const fnPress = fnGetRemovePress();
                                if (fnPress) {
                                    jqPreview.trigger('click');
                                    fnPress();
                                }
                            })
                    );
                }
                jqPreview.append($('<div class="exf-gallery-new">').append($('<span>').text({$newTextJs}), jqActions));
            }
            {$uploadJs}
        };
        const fnDrain = async function() {
            bProcessing = true;
            jqGallery.data('_exfGalleryPreparing', !bInstant);
            let bUploaded = false;
            try {
                while (aQueue.length && jqGallery[0].isConnected) {
                    const oEntry = aQueue.shift();
                    if (oEntry.iVersion !== iDataVersion) {
                        continue;
                    }
                    iActive = 1;
                    if (bInstant) {
                        jqProgress.removeAttr('value');
                        jqStatus.prop('hidden', false);
                    }
                    try {
                        if (await fnPrepare(oEntry.oFile, oEntry.iVersion)) {
                            iCompleted++;
                            bUploaded = true;
                        }
                    } catch (oError) {
                        console.error(oError);
                        fnShowError({$errorTextJs});
                    } finally {
                        iActive = 0;
                        jqStatus.children('.imagecarousel-item').remove();
                    }
                }
            } finally {
                aQueue.length = 0;
                jqStatus.prop('hidden', true);
                bProcessing = false;
                jqGallery.removeData('_exfGalleryPreparing');
            }
            if (bUploaded && jqGallery[0].isConnected) {
                {$actionEffectsJs}
            }
        };
        const fnAdd = function(aFiles) {
            if (!aFiles.length) {
                return;
            }
            const iCurrent = (jqGallery.data({$this->getJqDataProperty()})?.rows?.length || 0) + aQueue.length + iActive + iCompleted;
            if (!{$this->buildJsMaxFilesValidator('iCurrent', 'aFiles.length', 'fnShowError')}) {
                return;
            }
            aFiles.forEach(function(oFile) {
                let sName = oFile.name;
                if (!sName) {
                    const sType = oFile.type.split('/')[1] || '';
                    const sExtension = sType === 'jpeg' ? 'jpg' : sType.split('+')[0];
                    sName = 'Upload_' + Date.now() + (sExtension ? '.' + sExtension : '');
                }
                sName = sName.normalize('NFC');
                if (sName !== oFile.name) {
                    oFile = new File([oFile], sName, {type: oFile.type, lastModified: oFile.lastModified});
                }
                aQueue.push({oFile: oFile, iVersion: iDataVersion});
            });
            if (!bProcessing) {
                fnDrain();
            }
        };
        const fnIsFileDrag = oEvent => Array.from(oEvent.originalEvent?.dataTransfer?.types || []).includes('Files');
        const fnPaste = function(oEvent) {
            const aFiles = Array.from(oEvent.clipboardData?.files || []);
            if (aFiles.length) {
                oEvent.preventDefault();
                oEvent.stopPropagation();
                fnAdd(aFiles);
            }
        };
        const domDocument = jqGallery[0].ownerDocument;
        if (!$(domDocument).data('_exfGalleryPasteRouter')) {
            $(domDocument).data('_exfGalleryPasteRouter', true);
            // A native paste can target the document selection instead of the focused carousel.
            domDocument.addEventListener('paste', function(oEvent) {
                const domFocused = this.activeElement;
                const fnFocusedPaste = $(domFocused).data('_exfGalleryPaste');
                if (fnFocusedPaste && !domFocused.contains(oEvent.target)) {
                    fnFocusedPaste(oEvent);
                }
            }, {capture: true});
        }
        jqInput.on('change', function() {
            fnAdd(Array.from(this.files));
            this.value = '';
        });
        // Slick can stop clicks on the track from bubbling after a swipe.
        jqGallery[0].addEventListener('click', function(oEvent) {
            if (!$(oEvent.target).closest('button, a, input, textarea, select, [contenteditable="true"]').length) {
                this.focus({preventScroll: true});
            }
        }, {capture: true});
        jqGallery.data('_exfGalleryUploader', true)
            .data('_exfGalleryPaste', fnPaste)
            .attr('tabindex', '0')
            .append(jqInput, jqDrop, jqStatus)
            .on('exfGallerySlidesRendered', function(oEvent, aRows) {
                if (sLastUploadedName !== null) {
                    const iSlide = aRows.findLastIndex(oRow => oRow['{$filenameColName}'] === sLastUploadedName);
                    sLastUploadedName = null;
                    fnRevealSlide(iSlide);
                }
            })
            .on('exfGalleryDataReplaced', function() {
                iCompleted = 0;
                iDataVersion++;
                aQueue.length = 0;
            })
            .on('dragenter dragover', function(oEvent) {
                if (!fnIsFileDrag(oEvent)) {
                    return;
                }
                oEvent.preventDefault();
                oEvent.stopPropagation();
                if (oEvent.type === 'dragenter') {
                    iDragDepth++;
                }
                oEvent.originalEvent.dataTransfer.dropEffect = 'copy';
                jqDrop.prop('hidden', false);
            })
            .on('dragleave', function() {
                iDragDepth = Math.max(0, iDragDepth - 1);
                if (!iDragDepth) {
                    jqDrop.prop('hidden', true);
                }
            })
            .on('drop', function(oEvent) {
                iDragDepth = 0;
                jqDrop.prop('hidden', true);
                if (!fnIsFileDrag(oEvent)) {
                    return;
                }
                oEvent.preventDefault();
                oEvent.stopPropagation();
                fnAdd(Array.from(oEvent.originalEvent.dataTransfer.files));
            })
            .on('paste', function(oEvent) {
                if (!$(oEvent.target).closest('input, textarea, [contenteditable="true"]').length && oEvent.originalEvent) {
                    fnPaste(oEvent.originalEvent);
                }
            });
    })({$jqSlickJs});
JS;
    }
    
    /**
     *
     * @return JsDateFormatter
     */
    protected function getDateFormatter() : JsDateFormatter
    {
        return new JsDateFormatter(DataTypeFactory::createFromString($this->getWorkbench(), DateTimeDataType::class));
    }
    
    /**
     * 
     * @param string $oParamsJs
     * @param string $onUploadCompleteJs
     * @return string
     */
    protected function buildJsUploadStore(string $oParamsJs, string $onUploadCompleteJs) : string
    {
        return <<<JS

            (function(){
                var oNew = $oParamsJs.data;
                var oData = $('#{$this->getIdOfSlick()}').data({$this->getJqDataProperty()}) || {};
                oData.oId = oData.oId || oNew.oId;
                oData.rows = (oData.rows || []).concat(oNew.rows);
                $('#{$this->getIdOfSlick()}').data({$this->getJqDataProperty()}, oData);
                {$onUploadCompleteJs}
            })();

JS;
    }

    /**
     * @return string
     */
    public function buildJsLastLoadedGetter() : string
    {
        return "($('#{$this->getIdOfSlick()}').data({$this->getJqLastLoadedProperty()}) || {oId: '{$this->getWidget()->getMetaObject()->getId()}', rows: []})";
    }

    /**
     * @param string|null $oTableJs
     * @return string
     */
    protected function buildJsEditableChangesGetter(string $oTableJs = null) : string
    {
        $dataGetterJs = $this->buildJsDataGetter();
        $lasLoadedGetterJs = $this->buildJsLastLoadedGetter();
        
        return <<<JS

        (function (oLastLoadedData, oData) {
            if ({$this->buildJsIsDataPending()}) {
                // Can't check for changes, while data is pending.
                return [];
            }
            
            var aAllRows = oData?.rows || [];
            var aLoadedRows = oLastLoadedData?.rows || [];
            
            var aLoadedJson = [];
            aLoadedRows.forEach((row, index) => {
                aLoadedJson[index] = JSON.stringify(row);
            });
            
            var aChanges = [];
            var aAllJson = [];
            aAllRows.forEach((row, index) => {
                var json = JSON.stringify(row);
                aAllJson[index] = json;
                
                if(!aLoadedJson.includes(json)) {
                    aChanges.push(row);
                }
            });

            aLoadedJson.forEach((json, index) => {
                if (!aAllJson.includes(json)) {
                    aChanges.push(aLoadedRows[index]);
                }
            });
            
            return aChanges;
        })({$lasLoadedGetterJs}, {$dataGetterJs})
JS;
    }


    /**
     * Returns an inline JS snippet which validates the widget.
     * 
     * Returns TRUE if the widget is valid, returns FALSE if the widget is invalid.
     *
     * @param string|null $valJs
     * @return string
     */
    public function buildJsValidator(?string $valJs = null) : string
    {
        $readyJs = $this->getWidget()->isUploadEnabled() && !$this->getUploader()->isInstantUpload()
            ? "!$('#{$this->getIdOfSlick()}').data('_exfGalleryPreparing')"
            : 'true';
        if (!$this->getWidget()->isRequired()) {
            return $readyJs;
        }
        
        return <<<JS

(function () {
    var aData = {$this->buildJsDataGetter()};
    return {$readyJs} && aData?.rows?.length > 0;
})()
JS;
    }

    /**
     * Returns a JavaScript snippet which handles the situation where the widget is invalid e.g.
     * by overwriting this function the widget could be highlighted or an error message could be
     * shown.
     *
     * @return string
     */
    public function buildJsValidationError()
    {
        $translator = $this->getWorkbench()->getCoreApp()->getTranslator();
        $errorJs = $this->escapeString($translator->translate('WIDGET.IMAGEGALLERY.PREPARING_UPLOAD'));
        return <<<JS

if ($('#{$this->getIdOfSlick()}').data('_exfGalleryPreparing')) {
    {$this->buildJsShowError($errorJs)}
} else {
    {$this->buildJsShowNoDataOverlay(true)}
}
JS;

    }

    /**
     * Builds a JS-Snippet that displays an overlay to inform the user that the gallery is currently empty.
     * 
     * @param bool $error
     * If TRUE, the overlay will be highlighted in red.
     * @return string
     */
    public function buildJsShowNoDataOverlay(bool $error = false) : string
    {
        $styleBorder = $error ? "'.125rem solid #b00'" : "''";
        $styleColor = $error ? "'#b00'" : "''";
        
        return <<<JS

var jqNoData = $('#{$this->getIdOfSlick()}-nodata');
jqNoData.show();
jqNoData.children().eq(0)?.css('border', {$styleBorder});
jqNoData.children().eq(0)?.children().eq(1)?.css('color', {$styleColor});
JS;
    }
    
    /**
     * 
     * @return string
     */
    protected function buildHtmlNoDataOverlay() : string
    {
        return <<<HTML
        
            <div id="{$this->getIdOfSlick()}-nodata" class="imagecarousel-overlay">
                <div class="imagecarousel-nodata">
                    <i class="fa fa-file-image-o" aria-hidden="true"></i>
                    <div>
                        {$this->buildHtmlNoDataMessage()}
                    </div>
                </div>
            </div>
            
HTML;
    }

    /**
     * @return string
     */
    protected function buildHtmlNoDataMessage() : string
    {
        if ($this->getWidget()->isUploadEnabled()) {
            $message = $this->getWorkbench()->getCoreApp()->getTranslator()->translate('WIDGET.IMAGEGALLERY.HINT_UPLOAD');
            if($this->getWidget()->isRequired()) {
                $message .= '<div>' . $this->getWorkbench()->getCoreApp()->getTranslator()->translate('WIDGET.IMAGEGALLERY.HINT_REQUIRED') . '</div>';
            }
        } else {
            $message = $this->getWorkbench()->getCoreApp()->getTranslator()->translate('WIDGET.IMAGEGALLERY.HINT_EMPTY');
        }
        
        return $message;
    }
    
    /**
     * 
     * @return string
     */
    protected function buildHtmlUploadOverlay() : string
    {
        $translator = $this->getWorkbench()->getCoreApp()->getTranslator();
        return <<<HTML
        
            <div id="{$this->getIdOfSlick()}-uploader" class="imagecarousel-overlay">
                <div class="imagecarousel-uploader">
                    <i class="fa fa-mouse-pointer" aria-hidden="true"></i>
                    <div>
                        {$translator->translate('WIDGET.IMAGEGALLERY.HINT_DROP_HERE')}
                    </div>
                </div>
                <div class="imagecarousel-uploader">
                    <i class="fa fa-clipboard" aria-hidden="true"></i>
                    <div>
                        {$translator->translate('WIDGET.IMAGEGALLERY.HINT_PASTE_HERE')}
                    </div>
                </div>
                <div class="imagecarousel-uploader">
                    <i class="fa fa-folder-open-o" aria-hidden="true"></i>
                    <div>
                        {$translator->translate('WIDGET.IMAGEGALLERY.BUTTON_BROWSE')}
                    </div>
                </div>
            </div>
            
HTML;
    }
    
    /**
     *
     * @return AbstractJqueryElement|NULL
     */
    protected function getUploadEditorElement() : ?AbstractJqueryElement
    {
        if ($this->getWidget()->isUploadEnabled() === false || $this->getWidget()->getUploader()->hasUploadEditPopup() === false) {
            return null;
        }
        return $this->getFacade()->getElement($this->getWidget()->getUploader()->getUploadEditPopup());
    }
    
    /**
     * 
     * @return string|NULL
     */
    protected function getHintForSlick() : ?string
    {
        $widget = $this->getWidget();
        $hint = $widget->getHint() ? $widget->getHint() : $widget->getCaption();
        if ($widget->isUploadEnabled() === true) {
            $hint .= PHP_EOL . $this->getHintForUploadRestrictions();
        }
        return $hint;
    }
    
    protected function getJqDataProperty() : string
    {
        return "'_exfData'";
    }
    
    protected function getJqLastLoadedProperty() : string
    {
        return "'_exfLastLoaded'";
    }
}
