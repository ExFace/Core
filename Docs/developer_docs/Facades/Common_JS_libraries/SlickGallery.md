# Slick Gallery

`SlickGalleryTrait` provides a shared browser implementation of `ImageGallery` for facades. Slick Carousel and the optional Slick Lightbox handle slides and zoom. The gallery uses native browser APIs and Core's [shared file upload helpers](File_uploads.md), so it needs no separate JavaScript uploader dependency. It loads one shared stylesheet for upload controls.

## Adding files and sizing thumbnails

- `thumbnail_url_attribute_alias` takes precedence for saved thumbnails. Without it, objects with `FileBehavior` use generated thumbnails via `HttpFileServerFacade`; objects without that behavior use `image_url_attribute_alias` when configured.
- The existing Browse action opens a native picker. `max_files: 1` makes it single-select; the configured limit also applies to drop and paste, counting loaded, queued and active files.
- The drop overlay appears only during a file drag. Paste reads files from the clipboard while focus is inside the gallery, not while editing a text field. Clipboard support depends on what the browser and source application expose as files.
- If `image_resize_to_max_side` is set, the gallery resizes oversized JPEG and PNG files before validating them. JPEG uses `image_resize_quality`; the browser's PNG encoder is lossless. Other formats are kept unchanged.
- Set `"thumbnail_aspect_ratio": "4*3"` to specify the maximum thumbnail width relative to its height. `4*3` is the default; for example, use `16*9` for wider thumbnails. Saved images and upload previews use the same bounds without cropping or stretching and do not exceed the gallery width. The instant-upload status uses a smaller box with the same ratio.
- Clicking empty gallery space or a thumbnail focuses the upload-enabled gallery for paste without taking focus from its buttons or editors. A new preview appears after the existing thumbnails. The horizontal gallery keeps as many preceding thumbnails visible as fit alongside it. After an instant upload, the refreshed gallery reveals the uploaded file when it can match its filename.

## Zoom

Double-click a saved image to open it in the lightbox unless a gallery button is already bound to double-click. The Zoom toolbar button remains available, and `zoom_on_click: true` still enables single-click zoom. With more than one zoomable item, the lightbox shows Previous and Next buttons.

## Upload behavior

- **Deferred:** Rows are appended locally, and follow the existing action-data getter and subsheet rules. The translucent **New (unsaved)** strip contains a pencil for editing the file's metadata via `upload_edit_popup`. If the gallery's Remove button is available, the strip also shows a trash icon that selects that thumbnail and presses the existing Remove button.
- **Instant:** The queue submits one row at a time through the configured upload action. The bar shows bytes transferred for the current request when the facade's XHR exposes progress, and stays indeterminate during preparation or an offline queue handoff. The normal facade action effects run after the queue finishes if any request succeeded.

`ImageGallery::getButtonToRemoveSlide()` provides the deferred-upload Remove button. The toolbar and the pending thumbnail's trash icon use the same button instance; the thumbnail does not define a separate removal action.

## Regression checklist

Click empty gallery space and check that the paste focus indicator matches the active facade theme. Select saved and unsaved images and verify that the selection uses the theme color without moving or resizing either thumbnail.

With more thumbnails than fit in the gallery, navigate to a pending thumbnail, open and close its editor, then use the left arrow to return to the first slide. The clipped viewport must not scroll independently of Slick when focus returns to the pencil.

Add an image to a deferred-upload gallery in an edit dialog, rename it with the pencil, save, and reopen the same record. Check that the renamed attachment renders without the unsaved strip. Open it both by double-click and with the Zoom toolbar button. If captions are configured, verify the renamed filename in the lightbox. With multiple saved images, use both navigation arrows and close the lightbox to verify that the gallery is still interactive.

Test single- and multi-select, dropping two files onto an empty gallery, and pasting a screenshot while the gallery has keyboard focus. Try a blocked extension and size, and resize a large portrait image to confirm that its preview isn't cropped. In deferred mode, edit and remove a pending file, then submit and check the remaining action rows. In instant mode, throttle the network and verify that the bar advances, disappears on success or failure, and a failure doesn't block subsequent files.

In a new, unsaved DevMan ticket, paste an image into the Attachments gallery. The missing-filters message should disappear when the preview appears and return when you remove the last attachment. The Subtickets message should be unaffected.

Save an attachment, close the ticket, and reopen it without reloading the page. Click the saved thumbnail and paste another image. It should appear as **New (unsaved)**. With enough attachments to swipe, repeat after dragging the track; focusing the gallery must not turn a drag into a thumbnail selection.

At a narrow viewport, select text in the ticket table before opening the ticket. Click blank space next to the saved thumbnail and paste an image. The gallery should accept the file even if the browser targets the earlier table selection. Pasting into the ticket editor should not add an attachment.

## Facade integration examples

- [jEasyUI](https://github.com/exface/jeasyuifacade/blob/1.x-dev/Docs/Developer_docs/SlickGallery.md)
- [UI5](https://github.com/exface/ui5facade/blob/master/Docs/developer_docs/SlickGallery.md)
