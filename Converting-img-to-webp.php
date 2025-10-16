<?php
/*
Plugin Name: Convert Uploaded Images to WebP
Description: Automatically converts uploaded PNG, JPG, and HEIC images to WebP format. Resizes images to max 1920px.
Version: 1.7
Author: Moritz Reitz
*/

//Exit if accessed directly

if(!defined('ABSPATH')){
    exit;
}

// Allow HEIC/HEIF uploads in WordPress
add_filter('mime_types', 'add_heic_mime_types');
function add_heic_mime_types($mimes) {
    $mimes['heic'] = 'image/heic';
    $mimes['heif'] = 'image/heif';
    return $mimes;
}

// Allow HEIC/HEIF file extensions
add_filter('upload_mimes', 'add_heic_upload_mimes');
function add_heic_upload_mimes($mimes) {
    $mimes['heic'] = 'image/heic';
    $mimes['heif'] = 'image/heif';
    return $mimes;
}

// Fix HEIC file type detection
add_filter('wp_check_filetype_and_ext', 'fix_heic_filetype', 10, 4);
function fix_heic_filetype($data, $file, $filename, $mimes) {
    $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    if ($ext === 'heic' || $ext === 'heif') {
        $data['ext'] = $ext;
        $data['type'] = 'image/heic';
    }
    return $data;
}

add_filter('wp_handle_upload', 'convert_image_to_webp');

function convert_image_to_webp($uploadedfile) {
    $file_path = $uploadedfile['file'];
    $file_type = $uploadedfile['type'];
    $extension = strtolower(pathinfo($file_path, PATHINFO_EXTENSION));
    $valid_extensions = ['jpg', 'jpeg', 'png', 'heic', 'heif'];

    if (!in_array($extension, $valid_extensions) || !in_array($file_type, ['image/jpeg', 'image/png', 'image/heic', 'image/heif'])) {
        error_log('WebP Conversion: Invalid file extension or MIME type. Extension: ' . $extension . ', Type: ' . $file_type);
        return $uploadedfile; // Skip processing
    }

    // Skip dimension check for HEIC as getimagesize may not support it
    if (!in_array($extension, ['heic', 'heif'])) {
        $size = @getimagesize($file_path);
        if ($size === false || $size[0] < 10 || $size[1] < 10) {
            error_log('WebP Conversion: Image dimensions too small or unable to read.');
            return $uploadedfile;
        }
    }

    $webp_path = preg_replace('/\.(jpg|jpeg|png|heic|heif)$/i', '.webp', $file_path);
    $conversion_successful = false;

    if (extension_loaded('imagick')) {
        try {
            $image = new Imagick($file_path);

            // For HEIC files, explicitly read the image
            if (in_array($extension, ['heic', 'heif'])) {
                $image->readImage($file_path);
            }

            // Resize if image is larger than 1920px on either dimension
            $width = $image->getImageWidth();
            $height = $image->getImageHeight();
            $max_dimension = 1920;

            if ($width > $max_dimension || $height > $max_dimension) {
                $image->resizeImage($max_dimension, $max_dimension, Imagick::FILTER_LANCZOS, 1, true);
                error_log('WebP Conversion: Resized image from ' . $width . 'x' . $height . ' to fit within ' . $max_dimension . 'px');
            }

            $image->setImageFormat('webp');
            $image->setImageCompressionQuality(85);
            $image->writeImage($webp_path);
            $image->clear();
            $image->destroy();
            $conversion_successful = true;
            error_log('WebP Conversion: Successfully converted ' . $extension . ' to WebP');
        } catch (Exception $e) {
            error_log('WebP Conversion: Imagick conversion failed: ' . $e->getMessage());
            return $uploadedfile;
        }
    } else if (extension_loaded('gd') && in_array($file_type, ['image/jpeg', 'image/png'])) {
        // GD only supports JPEG and PNG
        $image = ($file_type === 'image/jpeg') ? @imagecreatefromjpeg($file_path) : @imagecreatefrompng($file_path);
        if ($image === false) {
            error_log('WebP Conversion: Failed to create image from uploaded file.');
            return $uploadedfile;
        }

        // Resize if image is larger than 1920px on either dimension
        $width = imagesx($image);
        $height = imagesy($image);
        $max_dimension = 1920;

        if ($width > $max_dimension || $height > $max_dimension) {
            $ratio = min($max_dimension / $width, $max_dimension / $height);
            $new_width = intval($width * $ratio);
            $new_height = intval($height * $ratio);

            $resized_image = imagecreatetruecolor($new_width, $new_height);

            // Preserve transparency for PNGs
            if ($file_type === 'image/png') {
                imagealphablending($resized_image, false);
                imagesavealpha($resized_image, true);
            }

            imagecopyresampled($resized_image, $image, 0, 0, 0, 0, $new_width, $new_height, $width, $height);
            imagedestroy($image);
            $image = $resized_image;
            error_log('WebP Conversion: Resized image from ' . $width . 'x' . $height . ' to ' . $new_width . 'x' . $new_height);
        }

        $conversion_successful = imagewebp($image, $webp_path, 85);
        imagedestroy($image);
    } else {
        error_log('No suitable image library available for conversion.');
        return $uploadedfile; // No conversion possible, return original file
    }

    // Only proceed if conversion was successful
    if ($conversion_successful && file_exists($webp_path)) {
        // Delete the original file
        if (file_exists($file_path)) {
            @unlink($file_path);
        }

        $uploadedfile['file'] = $webp_path;
        $uploadedfile['type'] = 'image/webp';
    } else {
        error_log('WebP conversion failed or file not created.');
    }

    return $uploadedfile;
}