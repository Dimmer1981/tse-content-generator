<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Domain\Services;

defined('ABSPATH') || exit;

use wpdb;

final class MediaProcessor
{
    private wpdb $db;

    public function __construct(?wpdb $db = null)
    {
        global $wpdb;
        $this->db = $db instanceof wpdb ? $db : $wpdb;
    }

    /**
     * Process image generation result - pure-ish function (only upload, no side-effects)
     *
     * @param string $imageUrl URL of generated image
     * @param string $mainKeyword Main keyword for SEO metadata
     * @param array{alt?:string, title?:string, caption?:string, description?:string} $seoMetadata Structured SEO metadata from LLM (optional)
     * @return array{success:bool, attachment_id:int|null, image_url:string|null, error:string|null}
     */
    public function processGeneratedImage(string $imageUrl, string $mainKeyword, array $seoMetadata = []): array
    {
        if (empty($imageUrl) || !filter_var($imageUrl, FILTER_VALIDATE_URL)) {
            return [
                'success' => false,
                'attachment_id' => null,
                'image_url' => null,
                'error' => 'Invalid image URL provided'
            ];
        }

        try {
            // Download image
            $tempFile = $this->downloadImage($imageUrl);
            if (!$tempFile) {
                return [
                    'success' => false,
                    'attachment_id' => null,
                    'error' => 'Failed to download image from URL'
                ];
            }

            // Optimize and convert to WebP
            $optimizedFile = $this->optimizeImage($tempFile, $mainKeyword);
            if (!$optimizedFile) {
                return [
                    'success' => false,
                    'attachment_id' => null,
                    'error' => 'Failed to optimize image to WebP format'
                ];
            }

            // Sideload to WordPress Media Library
            $attachmentId = $this->sideloadImage($optimizedFile, $mainKeyword);
            if (!$attachmentId) {
                return [
                    'success' => false,
                    'attachment_id' => null,
                    'error' => 'Failed to sideload image to WordPress Media Library'
                ];
            }

            // Set SEO metadata (structured or keyword-based)
            $this->setImageSeoMetadata($attachmentId, $mainKeyword, $seoMetadata);

            return [
                'success' => true,
                'attachment_id' => $attachmentId,
                'image_url' => $imageUrl,
                'error' => null
            ];

        } catch (\Throwable $e) {
            return [
                'success' => false,
                'attachment_id' => null,
                'error' => 'Image processing exception: ' . $e->getMessage()
            ];
        } finally {
            // Гарантированная очистка временных файлов
            if (isset($tempFile) && file_exists($tempFile)) {
                unlink($tempFile);
            }
            if (isset($optimizedFile) && file_exists($optimizedFile)) {
                unlink($optimizedFile);
            }
        }
    }

    /**
     * Download image from URL
     */
    private function downloadImage(string $imageUrl): ?string
    {
        $timeout = 30;
        $response = wp_remote_get($imageUrl, [
            'timeout' => $timeout,
            'headers' => [
                'User-Agent' => 'TSE Content Generator v1.5.3'
            ]
        ]);

        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
            return null;
        }

        $imageData = wp_remote_retrieve_body($response);
        if (empty($imageData)) {
            return null;
        }

        // Create temporary file
        $tempDir = sys_get_temp_dir();
        $tempFile = tempnam($tempDir, 'tse_img_');
        if ($tempFile === false) {
            return null;
        }

        // Write image data to temp file
        $bytesWritten = file_put_contents($tempFile, $imageData);
        if ($bytesWritten === false) {
            unlink($tempFile);
            return null;
        }

        // Verify it's actually an image
        $imageInfo = @getimagesize($tempFile);
        if ($imageInfo === false) {
            unlink($tempFile);
            return null;
        }

        return $tempFile;
    }

    /**
     * Optimize image: convert to WebP and resize to max 1200px width
     */
    private function optimizeImage(string $sourceFile, string $mainKeyword): ?string
    {
        // Check if GD is available with WebP support
        if (!function_exists('imagecreatefromstring') || !function_exists('imagewebp')) {
            // Fallback to Imagick if available
            return $this->optimizeImageWithImagick($sourceFile, $mainKeyword);
        }

        // Load image with GD
        $imageData = file_get_contents($sourceFile);
        if ($imageData === false) {
            return null;
        }

        $image = imagecreatefromstring($imageData);
        if ($image === false) {
            return null;
        }

        $originalWidth = imagesx($image);
        $originalHeight = imagesy($image);

        // Resize if width > 1200px
        $newWidth = $originalWidth;
        $newHeight = $originalHeight;
        if ($originalWidth > 1200) {
            $ratio = $originalHeight / $originalWidth;
            $newWidth = 1200;
            $newHeight = (int) (1200 * $ratio);
        }

        $resizedImage = imagecreatetruecolor($newWidth, $newHeight);
        if ($resizedImage === false) {
            imagedestroy($image);
            return null;
        }

        // Preserve transparency for PNG
        imagealphablending($resizedImage, false);
        imagesavealpha($resizedImage, true);

        // Resize
        imagecopyresampled($resizedImage, $image, 0, 0, 0, 0, $newWidth, $newHeight, $originalWidth, $originalHeight);

        // Create optimized WebP file
        $outputFile = tempnam(sys_get_temp_dir(), 'tse_webp_');
        if ($outputFile === false) {
            imagedestroy($image);
            imagedestroy($resizedImage);
            return null;
        }

        // Save as WebP at 80% quality
        $result = imagewebp($resizedImage, $outputFile, 80);
        
        imagedestroy($image);
        imagedestroy($resizedImage);

        if (!$result) {
            unlink($outputFile);
            return null;
        }

        return $outputFile;
    }

    /**
     * Fallback optimization using Imagick
     */
    private function optimizeImageWithImagick(string $sourceFile, string $mainKeyword): ?string
    {
        if (!class_exists('Imagick')) {
            return null;
        }

        try {
            $image = new \Imagick($sourceFile);
            
            // Resize if width > 1200px
            $width = $image->getImageWidth();
            if ($width > 1200) {
                $ratio = $image->getImageHeight() / $width;
                $image->resizeImage(1200, (int) (1200 * $ratio), \Imagick::FILTER_LANCZOS, 1);
            }

            // Convert to WebP at 80% quality
            $image->setImageFormat('WEBP');
            $image->setImageCompressionQuality(80);

            $outputFile = tempnam(sys_get_temp_dir(), 'tse_webp_');
            if ($outputFile === false) {
                return null;
            }

            $image->writeImage($outputFile);
            $image->clear();
            $image->destroy();

            return $outputFile;

        } catch (\ImagickException $e) {
            return null;
        }
    }

    /**
     * Sideload image to WordPress Media Library with SEO metadata
     */
    private function sideloadImage(string $filePath, string $mainKeyword): ?int
    {
        if (!file_exists($filePath)) {
            return null;
        }

        // Create filename based on main keyword
        $slug = sanitize_title($mainKeyword);
        $filename = $slug . '.webp';

        // Prepare file array for media_handle_sideload
        $fileArray = [
            'name' => $filename,
            'tmp_name' => $filePath,
            'error' => 0,
            'size' => filesize($filePath)
        ];

        // Load required WordPress media files for cron execution
        require_once(ABSPATH . 'wp-admin/includes/file.php');
        require_once(ABSPATH . 'wp-admin/includes/media.php');
        require_once(ABSPATH . 'wp-admin/includes/image.php');

        // Sideload the file
        $id = media_handle_sideload($fileArray, 0);
        if (is_wp_error($id)) {
            error_log("TSE ERROR: media_handle_sideload failed: " . $id->get_error_message());
            unlink($filePath); // Clean up temp file on error
            return null;
        }

        $attachmentId = (int) $id;
        if (!$attachmentId) {
            error_log("TSE ERROR: media_handle_sideload returned invalid ID");
            unlink($filePath); // Clean up temp file on error
            return null;
        }

        return $attachmentId;
    }

    /**
     * Set SEO metadata for image attachment.
     * Uses structured LLM metadata when available, falls back to mainKeyword.
     *
     * @param int $attachmentId WordPress attachment ID
     * @param string $mainKeyword Fallback keyword for all fields
     * @param array{alt?:string, title?:string, caption?:string, description?:string} $seoMetadata Structured metadata
     */
    private function setImageSeoMetadata(int $attachmentId, string $mainKeyword, array $seoMetadata = []): void
    {
        $alt         = sanitize_text_field($seoMetadata['alt'] ?? $mainKeyword);
        $title       = sanitize_text_field($seoMetadata['title'] ?? $mainKeyword);
        $caption     = sanitize_text_field($seoMetadata['caption'] ?? $mainKeyword);
        $description = sanitize_text_field($seoMetadata['description'] ?? $mainKeyword);

        // Set alt text
        update_post_meta($attachmentId, '_wp_attachment_image_alt', $alt);

        // Set image title, caption and description through wp_update_post
        wp_update_post([
            'ID'           => $attachmentId,
            'post_title'   => $title,
            'post_excerpt' => $caption,      // This is the caption
            'post_content' => $description,  // This is the description
        ]);
    }

    /**
     * Upload image from base64 encoded data.
     *
     * @param string $base64Data Base64 encoded image data (without data: prefix)
     * @param string $altText Alt text and title for the image
     * @return int|\WP_Error Attachment ID on success, WP_Error on failure
     */
    public function uploadFromBase64(string $base64Data, string $altText): int|\WP_Error
    {
        $decoded = base64_decode($base64Data, true);
        if ($decoded === false || strlen($decoded) < 100) {
            return new \WP_Error('decode_failed', 'Failed to decode base64 image data (length: ' . strlen($base64Data) . ')');
        }

        // Detect image type from decoded data
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mimeType = $finfo->buffer($decoded);

        // Log detected MIME type for debugging
        error_log("TSE MediaProcessor: Decoded " . strlen($decoded) . " bytes, MIME: " . $mimeType);

        // Check if it's actually an image
        if (!str_starts_with($mimeType, 'image/')) {
            // Check magic bytes manually for common image formats
            $header = substr($decoded, 0, 16);
            $hexHeader = bin2hex($header);

            // PNG: 89504E47
            if (str_starts_with($hexHeader, '89504e47')) {
                $mimeType = 'image/png';
            }
            // JPEG: FFD8FF
            elseif (str_starts_with($hexHeader, 'ffd8ff')) {
                $mimeType = 'image/jpeg';
            }
            // WebP: 52494646...57454250
            elseif (str_starts_with($hexHeader, '52494646') && strpos($hexHeader, '57454250') !== false) {
                $mimeType = 'image/webp';
            }
            // GIF: 47494638
            elseif (str_starts_with($hexHeader, '47494638')) {
                $mimeType = 'image/gif';
            }
            else {
                return new \WP_Error('invalid_mime', "Not an image (MIME: {$mimeType}, hex: " . substr($hexHeader, 0, 32) . ")");
            }
        }

        $extensions = [
            'image/png'  => 'png',
            'image/jpeg' => 'jpg',
            'image/gif'  => 'gif',
            'image/webp' => 'webp',
        ];

        $extension = $extensions[$mimeType] ?? 'png';

        // Generate filename from alt text
        $uploadDir = wp_upload_dir();
        $slug = sanitize_file_name(substr(md5($altText . microtime()), 0, 12));
        $filename = $slug . '.' . $extension;
        $filepath = $uploadDir['path'] . '/' . $filename;

        // Write file
        $bytesWritten = file_put_contents($filepath, $decoded);
        if ($bytesWritten === false) {
            return new \WP_Error('write_failed', 'Failed to write image file');
        }

        // Verify it's a valid image (try multiple methods)
        $imageInfo = @getimagesize($filepath);
        if ($imageInfo === false) {
            // Try with GD as fallback
            $gdImage = @imagecreatefromstring($decoded);
            if ($gdImage !== false) {
                imagedestroy($gdImage);
                // GD could read it, so it's valid - construct imageInfo manually
                $imageInfo = [
                    0 => imagesx(@imagecreatefromstring($decoded)),
                    1 => imagesy(@imagecreatefromstring($decoded)),
                    'mime' => $mimeType,
                ];
            } else {
                @unlink($filepath);
                return new \WP_Error('invalid_image', "Image validation failed (size: {$bytesWritten}, mime: {$mimeType})");
            }
        }

        // Create attachment
        $attachment = [
            'guid'           => $uploadDir['url'] . '/' . $filename,
            'post_mime_type' => $mimeType,
            'post_title'     => sanitize_text_field($altText),
            'post_content'   => '',
            'post_status'    => 'inherit',
            'post_excerpt'   => sanitize_text_field($altText),
        ];

        // Load required WordPress files
        require_once(ABSPATH . 'wp-admin/includes/image.php');

        $attachmentId = wp_insert_attachment($attachment, $filepath);

        if (is_wp_error($attachmentId)) {
            @unlink($filepath);
            return $attachmentId;
        }

        // Generate attachment metadata
        $metadata = wp_generate_attachment_metadata($attachmentId, $filepath);
        wp_update_attachment_metadata($attachmentId, $metadata);

        // Set SEO metadata
        update_post_meta($attachmentId, '_wp_attachment_image_alt', sanitize_text_field($altText));

        return $attachmentId;
    }

    /**
     * Upload image from URL (wrapper around processGeneratedImage for compatibility).
     *
     * @param string $url Image URL
     * @param string $altText Alt text and title for the image
     * @return int|\WP_Error Attachment ID on success, WP_Error on failure
     */
    public function uploadFromUrl(string $url, string $altText): int|\WP_Error
    {
        $result = $this->processGeneratedImage($url, $altText);

        if (!$result['success']) {
            return new \WP_Error('upload_failed', $result['error'] ?? 'Failed to upload image from URL');
        }

        return $result['attachment_id'];
    }
}
