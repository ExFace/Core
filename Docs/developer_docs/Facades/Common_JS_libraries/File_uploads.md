# File uploads

Core shares upload configuration and browser-side helpers. It does not provide a complete uploader control: each supporting widget and its facade element still decide how users add files, where pending files live, and when they are submitted.

## What Core provides

- [`Widgets\Parts\Uploader`](../../../../Widgets/Parts/Uploader.php) holds the UXON configuration: file restrictions, image resize settings, the upload mode and action, file attribute mappings, and the optional `upload_edit_popup`.
- [`JsUploaderTrait`](../../../../Facades/AbstractAjaxFacade/Elements/JsUploaderTrait.php) generates JavaScript for per-file validation (`buildJsFileValidator()`), batch limits (`buildJsMaxFilesValidator()`), restriction hints, image resizing (`buildJsResizeImageFile()`), and content encoding (via [`JsFileContentEncoderTrait`](../../../../Facades/AbstractAjaxFacade/Elements/JsFileContentEncoderTrait.php)). Filename validation uses the filename attribute's data type and checks the name in Unicode NFC. The encoder uses the content attribute's data type; for example, a Base64 binary attribute receives the encoded bytes without a data URL prefix.
- The resize helper uses Canvas, preserves the aspect ratio, and does not upscale. The caller chooses which formats to pass to it and handles preparation errors. For example, the gallery resizes oversized JPEG and PNG files only and validates the resulting file, so the size limit applies to the bytes actually sent.

## Single-file form input

[`FileUploader`](../../../../Widgets/FileUploader.php) is a simpler alternative in jEasyUI:
one native file picker, with no preview, paste, drop area or immediate upload. Bind its
`attribute_alias` to the contents attribute. Its value is submitted with the surrounding
form, using the same content encoder as the gallery: a Base64 data URL for string
attributes, or the configured encoding for binary attributes. Filename and MIME type
are not submitted as separate columns.

`allowed_extensions` is a comma-separated, case-insensitive list; leading dots are
optional. `max_file_size_bytes` limits the original file size (default 10000000;
0 disables the limit). Validation blocks submission while a file is being read.
Browser-side restrictions do not replace server-side validation.

## What a supporting multi-file widget must implement

1. **Configuration and input.** Expose `getUploader(): Uploader` on the widget and make it available to the facade element using `JsUploaderTrait`. Wire the file picker and any supported drop or paste events to the widget's ingestion path. A picker filter is a hint, not validation.
2. **Preparation and state.** Supply the current and incoming file counts to the batch validator. Count queued and in-flight files as well as loaded or pending files if they count toward the same limit. Run per-file validation, read the accepted files, encode their contents, and build one action-data row per file using the configured filename and content attributes and optional MIME type, size, and modification time. The widget owns its queue, previews, editing, removal, and error feedback.
3. **Submission.** In deferred mode, keep rows locally and expose them through the widget's action-data getter, as a subsheet where required by the parent action. In instant mode, send the rows through the configured action using the facade's normal transport. For action-data uploads, file contents are field values, not multipart form parts. Browser checks do not replace server-side validation or permissions.
4. **Progress and completion.** If the widget shows transfer progress, pass real upload progress events from the transport when available. Keep progress indeterminate during preparation or an offline queue handoff, and clear the busy state on success or failure.

See [Slick Gallery](SlickGallery.md) for a widget that implements this workflow. Its `buildJsUploadSend()` hook is specific to the gallery: supply the facade action transport, forward upload progress when available, and run exactly one of the supplied success or error snippets.
