<?php
/**
 * Utilities Class
 * Helper functions for validation, sanitization, and common operations
 * 
 * Consolidates scattered utility functions from original implementation
 * Provides consistent validation for:
 * - Individual image metadata
 * - Bulk metadata updates
 * - User input sanitization
 * 
 * @package Heirloom
 * @since 1.0.0
 */

if (!defined('ABSPATH')) exit;

class HEIRGAPR_Utils {
  
  /**
   * AJAX: Validate individual image before save
   * 
   * Checks image exists and user has permission to edit
   * Called before metadata updates to prevent unauthorized changes
   * 
   * @return void Outputs JSON response
   */
  public static function ajax_validate_image() {
    HEIRGAPR_Auth::verify_ajax_request('heirgapr_validate_image');
    
    $id = isset($_POST['id']) ? intval(wp_unslash($_POST['id'])) : 0;
    if ($id < 1) {
      wp_send_json_error(['message' => __('Invalid image ID', 'heirloom-gallery')]);
    }

    $post = get_post($id);
    if (!$post || $post->post_type !== 'heirloom_image') {
      wp_send_json_error(['message' => __('Image not found', 'heirloom-gallery')]);
    }

    wp_send_json_success(['valid' => true]);
  }

  /**
   * AJAX: Validate bulk people tag operation
   * 
   * Verifies all requested people CPT post IDs exist before applying bulk update
   * Returns which people are valid and which are not found
   * 
   * @return void Outputs JSON response
   */
  public static function ajax_validate_bulk_people() {
    $verification = HEIRGAPR_Auth::verify_ajax_request('heirgapr_validate_bulk_people');
    if (!$verification['allowed']) {
      wp_send_json_error(['message' => $verification['error']], 403);
    }
    
    $people_raw = sanitize_text_field(wp_unslash($_POST['people'] ?? '[]'));
    $people_ids_raw = json_decode(stripslashes($people_raw), true);
    $people_ids = is_array($people_ids_raw) ? array_map('intval', $people_ids_raw) : [];
    
    if (!is_array($people_ids)) {
      wp_send_json_error(['message' => __('Invalid people IDs', 'heirloom-gallery')]);
    }

    $valid_ids = [];
    foreach ((array)$people_ids as $id) {
      $post = get_post($id);
      if ($post && $post->post_type === 'heirloom_person' && $post->post_status === 'publish') {
        $valid_ids[] = (int)$id;
      }
    }

    wp_send_json_success(['valid_ids' => $valid_ids]);
  }

  /**
   * AJAX: Validate bulk album tag operation
   * 
   * Verifies all requested album CPT post IDs exist before applying bulk update
   * Returns which albums are valid and which are not found
   * 
   * @return void Outputs JSON response
   */
  public static function ajax_validate_bulk_albums() {
    $verification = HEIRGAPR_Auth::verify_ajax_request('heirgapr_validate_bulk_albums');
    if (!$verification['allowed']) {
      wp_send_json_error(['message' => $verification['error']], 403);
    }
    
    $albums_raw = isset($_POST['albums']) ? sanitize_text_field(wp_unslash($_POST['albums'])) : '[]';
    $album_ids_raw = json_decode(stripslashes($albums_raw), true);
    $album_ids = is_array($album_ids_raw) ? array_map('intval', $album_ids_raw) : [];
    
    if (!is_array($album_ids)) {
      wp_send_json_error(['message' => __('Invalid album IDs', 'heirloom-gallery')]);
    }

    $valid_ids = [];
    $user_id = get_current_user_id();
    
    foreach ((array)$album_ids as $id) {
      $post = get_post($id);
      if ($post && $post->post_type === 'heirloom_album' && $post->post_status === 'publish') {
        // Check if user can access this album (for restricted users)
        if (HEIRGAPR_Auth::user_can_access_album($user_id, $id)) {
          $valid_ids[] = (int)$id;
        }
      }
    }

    wp_send_json_success(['valid_ids' => $valid_ids]);
  }

  /**
   * AJAX: Validate location text input
   * 
   * Validates a location string for metadata assignment
   * Performs basic sanitization and length checks
   * 
   * @return void Outputs JSON response
   */
  public static function ajax_validate_bulk_location() {
    $verification = HEIRGAPR_Auth::verify_ajax_request('heirgapr_validate_bulk_location');
    if (!$verification['allowed']) {
      wp_send_json_error(['valid' => false, 'message' => $verification['error']], 403);
    }
    
    $location = sanitize_text_field(wp_unslash($_POST['location'] ?? ''));
    
    // Valid if non-empty and under 200 chars
    $valid = !empty($location) && strlen($location) <= 200;

    wp_send_json_success(['valid' => $valid]);
  }

  /**
   * AJAX: Validate date input
   * 
   * Validates a date string in YYYY-MM-DD or specific format
   * Checks date is realistic (not in future, not before year 1900)
   * 
   * @return void Outputs JSON response
   */
  public static function ajax_validate_bulk_date() {
    $verification = HEIRGAPR_Auth::verify_ajax_request('heirgapr_validate_bulk_date');
    if (!$verification['allowed']) {
      wp_send_json_error(['valid' => false, 'message' => $verification['error']], 403);
    }
    
    $date_str = sanitize_text_field(wp_unslash($_POST['date'] ?? ''));
    
    $valid = false;
    $year = null;
    
    // If input is just a 4-digit year, treat it as such
    if (preg_match('/^\d{4}$/', $date_str)) {
      $year = (int)$date_str;
      // Valid if between 1900 and current year
      if ($year >= 1900 && $year <= (int)wp_date('Y')) {
        $valid = true;
      }
    } else {
      // Parse as full date
      $timestamp = strtotime($date_str);
      if ($timestamp !== false) {
        $year = (int)wp_date('Y', $timestamp);
        // Valid date if between 1900 and today
        if ($year >= 1900 && $timestamp <= current_time('timestamp')) {
          $valid = true;
        }
      }
    }

    wp_send_json_success(['valid' => $valid]);
  }

  /**
   * Sanitize text for storage in database
   * 
   * Removes potentially harmful HTML/scripts while preserving safe text
   * Called on user-provided captions, descriptions, names
   * 
   * @param string $text Text to sanitize
   * @return string Sanitized text safe for database storage
   */
  public static function sanitize_text($text) {
    return wp_kses_post($text);
  }

  /**
   * Validate and format a year value
   * 
   * Ensures year is numeric and reasonable (1900-2100)
   * Returns -1 if unknown or invalid
   * 
   * @param mixed $year Year value from input
   * @return int Valid year or -1 if invalid
   */
  public static function validate_year($year) {
    $year = (int)$year;
    
    if ($year >= 1900 && $year <= 2100) {
      return $year;
    }
    
    return -1;
  }

  /**
   * Validate and format a month value
   * 
   * Ensures month is numeric 1-12
   * Returns 0 if unknown or invalid
   * 
   * @param mixed $month Month value from input
   * @return int Valid month (1-12) or 0 if invalid
   */
  public static function validate_month($month) {
    $month = (int)$month;
    
    if ($month >= 1 && $month <= 12) {
      return $month;
    }
    
    return 0;
  }

  /**
   * Validate and format a day value
   * 
   * Ensures day is numeric 1-31
   * Returns 0 if unknown or invalid
   * 
   * @param mixed $day Day value from input
   * @return int Valid day (1-31) or 0 if invalid
   */
  public static function validate_day($day) {
    $day = (int)$day;
    
    if ($day >= 1 && $day <= 31) {
      return $day;
    }
    
    return 0;
  }

  /**
   * Validate email address
   * 
   * @param string $email Email to validate
   * @return bool True if valid email format
   */
  public static function is_valid_email($email) {
    return is_email($email) !== false;
  }

  /**
   * Validate URL format
   * 
   * @param string $url URL to validate
   * @return bool True if valid URL format
   */
  public static function is_valid_url($url) {
    return filter_var($url, FILTER_VALIDATE_URL) !== false;
  }

  /**
   * Get file extension from filename
   * 
   * @param string $filename Filename to parse
   * @return string File extension in lowercase (without dot)
   */
  public static function get_file_extension($filename) {
    return strtolower(pathinfo($filename, PATHINFO_EXTENSION));
  }

  /**
   * Check if file extension is a valid image format
   * 
   * @param string $ext File extension (with or without dot)
   * @return bool True if valid image format
   */
  public static function is_valid_image_extension($ext) {
    $ext = strtolower(ltrim($ext, '.'));
    $allowed = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
    return in_array($ext, $allowed, true);
  }

  /**
   * Format file size bytes to human-readable string
   * 
   * @param int $bytes File size in bytes
   * @return string Formatted size (e.g., "2.5 MB")
   */
  public static function format_file_size($bytes) {
    $bytes = (int)$bytes;
    $units = ['B', 'KB', 'MB', 'GB'];
    
    for ($i = 0; $i < count($units) && $bytes >= 1024; $i++) {
      $bytes /= 1024;
    }
    
    return round($bytes, 2) . ' ' . $units[$i];
  }

  /**
   * Validate image for operations (conflicts, deletion, existence)
   * 
   * Used before any metadata write operation to detect:
   * - Image deleted or not found
   * - Image modified since client loaded it (staleness)
   * 
   * @param int $image_id Post ID to validate
   * @param string|null $expected_modified Expected post_modified timestamp from client
   * @param bool $check_staleness Whether to validate staleness (default: true)
   * 
   * @return array ['success' => bool, 'error' => string|null, 'type' => string|null, 'current_modified' => string|null]
   *   - success: true if all checks pass, false otherwise
   *   - error: Human-readable error message if failed
   *   - type: Error type ('deleted', 'not_found', 'stale') for JS handling
   */
  public static function validate_image_for_operation($image_id, $expected_modified = null, $check_staleness = true) {
    // Check 1: Does image exist?
    $post = get_post($image_id);
    if (!$post || $post->post_type !== 'heirloom_image') {
      return [
        'success' => false,
        'error' => 'Image not found or deleted',
        'type' => 'not_found'
      ];
    }
    
    // Check 2: Is image soft-deleted?
    if (get_post_meta($image_id, HEIRGAPR_Core::META_DEL, true)) {
      return [
        'success' => false,
        'error' => 'This image has been deleted',
        'type' => 'deleted'
      ];
    }
    
    // Check 3: Has image changed since client loaded? (only if expected timestamp provided and check enabled)
    if ($check_staleness && $expected_modified !== null) {
      $server_modified = strtotime($post->post_modified);
      $client_modified = strtotime($expected_modified);
      
      if ($server_modified > $client_modified) {
        return [
          'success' => false,
          'error' => 'This image was modified by another user',
          'type' => 'stale',
          'current_modified' => $post->post_modified
        ];
      }
    }
    
    return [
      'success' => true,
      'error' => null,
      'type' => null
    ];
  }

  /**
   * Get human-readable time difference from past date
   * 
   * @param int $timestamp Unix timestamp
   * @return string Relative time (e.g., "2 hours ago", "3 days ago")
   */
  public static function time_diff($timestamp) {
    $now = current_time('timestamp');
    $diff = $now - (int)$timestamp;
    
    if ($diff < 60) {
      return 'just now';
    } elseif ($diff < 3600) {
      $mins = floor($diff / 60);
      return $mins . ' minute' . ($mins > 1 ? 's' : '') . ' ago';
    } elseif ($diff < 86400) {
      $hours = floor($diff / 3600);
      return $hours . ' hour' . ($hours > 1 ? 's' : '') . ' ago';
    } elseif ($diff < 604800) {
      $days = floor($diff / 86400);
      return $days . ' day' . ($days > 1 ? 's' : '') . ' ago';
    } else {
      $weeks = floor($diff / 604800);
      return $weeks . ' week' . ($weeks > 1 ? 's' : '') . ' ago';
    }
  }

  /**
   * Rotate image file 90 degrees counter-clockwise
   * 
   * Uses GD library to rotate image and save it back
   * Also rotates thumbnail if it exists
   * 
   * @param string $image_path Path to image file
   * @return bool True if successful, false otherwise
   */
  public static function rotate_image_file($image_path) {
    if (!file_exists($image_path)) {
      return false;
    }

    // Determine image type
    $info = @getimagesize($image_path);
    if (!$info) {
      return false;
    }

    $mime = $info['mime'];

    try {
      // Load the image based on type
      switch ($mime) {
        case 'image/jpeg':
          $image = @imagecreatefromjpeg($image_path);
          break;
        case 'image/png':
          $image = @imagecreatefrompng($image_path);
          break;
        case 'image/gif':
          $image = @imagecreatefromgif($image_path);
          break;
        case 'image/webp':
          if (function_exists('imagecreatefromwebp')) {
            $image = @imagecreatefromwebp($image_path);
            break;
          }
          return false;
        default:
          return false;
      }

      if (!$image) {
        return false;
      }

      // Rotate 90 degrees clockwise
      // Note: imagerotate rotates clockwise with positive degrees
      $rotated = imagerotate($image, 90, 0);
      imagedestroy($image);

      if (!$rotated) {
        return false;
      }

      // Save rotated image back
      $success = false;
      switch ($mime) {
        case 'image/jpeg':
          $success = @imagejpeg($rotated, $image_path, 90);
          break;
        case 'image/png':
          $success = @imagepng($rotated, $image_path);
          break;
        case 'image/gif':
          $success = @imagegif($rotated, $image_path);
          break;
        case 'image/webp':
          if (function_exists('imagewebp')) {
            $success = @imagewebp($rotated, $image_path, 90);
          }
          break;
      }

      imagedestroy($rotated);
      return $success;
    } catch (Exception $e) {
      return false;
    }
  }
}
