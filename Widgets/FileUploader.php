<?php
namespace exface\Core\Widgets;

/**
 * Selects a single file and uses its encoded contents as the input value.
 * 
 * Bind `attribute_alias` to the attribute that stores the file contents. The file
 * is submitted with the surrounding form, just like any other input value.
 * String attributes receive a Base64 data URL including the MIME type. Binary
 * attributes use their configured encoding, just like files in an ImageGallery.
 * This widget does not upload immediately or store the filename separately.
 * 
 * Use `allowed_extensions` and `max_file_size_bytes` to restrict the file picker.
 * These browser-side restrictions do not replace server-side validation.
 * 
 * ```json
 * {
 *     "widget_type": "FileUploader",
 *     "attribute_alias": "CONTENTS",
 *     "allowed_extensions": "pdf,txt",
 *     "max_file_size_bytes": 10000000
 * }
 * 
 * ```
 * 
 * @author Andrej Kabachnik
 *
 */
class FileUploader extends Input
{

    /**
     * @var string
     */
    private $default_file_description = 'Upload';

    /**
     * @var string
     */
    private $allowed_extensions = '';

    /**
     * @var integer
     */
    private $max_file_size_bytes = 10000000;

    /**
     * Returns the description used by facades that display file descriptions.
     * 
     * @return string
     */
    public function getDefaultFileDescription()
    {
        return $this->default_file_description;
    }

    /**
     * Default description for facades that display separate file descriptions.
     * 
     * The single-file input in jEasyUI does not display a separate description.
     * 
     * @uxon-property default_file_description
     * @uxon-type string
     * @uxon-default Upload
     * @uxon-translatable true
     * 
     * @param string $value
     * @return FileUploader
     */
    public function setDefaultFileDescription($value)
    {
        $this->default_file_description = $value;
        return $this;
    }

    /**
     * Returns the allowed file extensions, or an empty string for all files.
     * 
     * @return string
     */
    public function getAllowedExtensions()
    {
        return $this->allowed_extensions;
    }

    /**
     * Comma-separated file extensions, for example `pdf,txt` (case insensitive).
     * 
     * Leave empty to allow all file types. Leading dots are optional.
     * 
     * @uxon-property allowed_extensions
     * @uxon-type string
     * @uxon-default ""
     * 
     * @param string $value
     * @return \exface\Core\Widgets\FileUploader
     */
    public function setAllowedExtensions($value)
    {
        $this->allowed_extensions = $value;
        return $this;
    }

    /**
     * Returns the maximum size of the original file in bytes.
     * 
     * @return int
     */
    public function getMaxFileSizeBytes()
    {
        return $this->max_file_size_bytes;
    }

    /**
     * Maximum file size in bytes before encoding; set to 0 for no limit.
     * 
     * Base64 encoding increases the submitted size by about one third. The
     * server's request size limit must also accommodate the encoded contents.
     * 
     * @uxon-property max_file_size_bytes
     * @uxon-type integer
     * @uxon-default 10000000
     * 
     * @param int $value
     * @return \exface\Core\Widgets\FileUploader
     */
    public function setMaxFileSizeBytes($value)
    {
        $this->max_file_size_bytes = $value;
        return $this;
    }
}
?>