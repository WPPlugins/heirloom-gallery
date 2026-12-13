<?php
/**
 * File Operations Class
 * Handles all file operations: EXIF extraction, import, upload, thumbnail generation
 * 
 * This class extracts all file handling logic from the monolithic heirloom.php file
 * Responsible for:
 * - File upload and validation
 * - Batch import processing
 * - EXIF metadata extraction
 * - GPS data parsing and reverse geocoding
 * - Thumbnail generation
 * - Duplicate detection (SHA1 hash checking)
 * - Inbox scanning and file discovery
 * 
 * @package Heirloom
 * @since 1.0.0
 */

if (!defined('ABSPATH')) exit;

class HEIRGAPR_Files {
  
  /**
   * Check if EXIF extraction is available on this server
   * 
   * Determines whether exif_read_data() function is available.
   * Used to gracefully degrade functionality if EXIF extension not installed.
   * 
   * @return bool True if exif_read_data() available, false otherwise
   */
  public static function exif_available() {
    return function_exists('exif_read_data');
  }
  
  /**
   * Parse PHP ini size strings to megabytes
   * 
   * Converts PHP ini format (e.g., "128M", "2G") to numeric MB values
   * 
   * @param string $value Size string from ini_get() (e.g., "128M", "2G")
   * @return int Size in megabytes
   */
  public static function parse_size_string($value) {
    $value = trim($value);
    if (!$value) return 0;
    
    $last_char = strtoupper(substr($value, -1));
    $numeric = (int)substr($value, 0, -1);
    
    switch ($last_char) {
      case 'G':
        return $numeric * 1024; // GB to MB
      case 'M':
        return $numeric;
      case 'K':
        return $numeric / 1024; // KB to MB
      default:
        return (int)$value / 1024 / 1024; // Assume bytes
    }
  }
  
  /**
   * Compute and save heirgapr_date_truth for chronological sorting
   * 
   * Creates a single sortable datetime value based on available date metadata:
   * 1. If heirgapr_exif_date exists → use it (full datetime from EXIF)
   * 2. Else if heirgapr_date exists → use it as "YYYY-MM-DD 00:00:00"
   * 3. Else if heirgapr_year exists → use "YYYY-01-01 00:00:00"
   * 4. Else → leave empty (images without dates sort to end)
   * 
   * This single field is used for efficient chronological sorting on 10k+ images.
   * Called after EXIF extraction or when date fields are manually updated.
   * 
   * @param int $post_id Post ID to compute date_truth for
   * @return void
   */
  public static function compute_and_save_date_truth($post_id) {
    $post_id = (int)$post_id;
    if ($post_id < 1) return;
    
    HEIRGAPR_Logger::log('[heirgapr_dateTruth] Computing for post_id: ' . $post_id);
    
    // Try to read date metadata in priority order
    $exif_date = get_post_meta($post_id, 'heirgapr_exif_date', true);
    $full_date = get_post_meta($post_id, 'heirgapr_date', true);
    $year_only = get_post_meta($post_id, 'heirgapr_year', true);
    
    $date_truth = '';
    
    // PRIORITY: User manual dates override EXIF (heirgapr_date_truth is source of truth for sorting)
    if ($full_date) {
      // Manual full date → add midnight (user-set overrides EXIF)
      $date_truth = $full_date . ' 00:00:00';
      HEIRGAPR_Logger::log('[heirgapr_dateTruth] Using heirgapr_date (user manual) with midnight: ' . $date_truth);
    } elseif ($year_only) {
      // Manual year only → use Jan 1st (user-set overrides EXIF)
      $date_truth = $year_only . '-01-01 00:00:00';
      HEIRGAPR_Logger::log('[heirgapr_dateTruth] Using heirgapr_year (user manual) with Jan 1st: ' . $date_truth);
    } elseif ($exif_date) {
      // EXIF datetime only if no manual dates (fallback)
      $date_truth = $exif_date;
      HEIRGAPR_Logger::log('[heirgapr_dateTruth] Using heirgapr_exif_date (fallback): ' . $date_truth);
    } else {
      HEIRGAPR_Logger::log('[heirgapr_dateTruth] No date metadata found');
    }
    
    // Save the computed value (even if empty - NULL sorts to end)
    if ($date_truth) {
      update_post_meta($post_id, 'heirgapr_date_truth', $date_truth);
      HEIRGAPR_Logger::log('[heirgapr_dateTruth] Saved: ' . $date_truth);
    } else {
      delete_post_meta($post_id, 'heirgapr_date_truth');
      HEIRGAPR_Logger::log('[heirgapr_dateTruth] Deleted (no date available)');
    }
  }
  
  /**
   * Delete image files from disk
   * 
   * Removes both original and thumbnail files associated with a gallery image
   * Called when image is permanently deleted
   * 
   * @param int $post_id Post ID of gallery image
   * @return void
   */
  public static function delete_image_files($post_id) {
    $post_id = (int)$post_id;
    if ($post_id < 1) return;
    
    // Get original file path from metadata
    $orig_file = get_post_meta($post_id, HEIRGAPR_Core::META_O, true);
    
    // Delete original if it exists
    if ($orig_file && file_exists($orig_file)) {
      wp_delete_file($orig_file);
    }
    // Thumbnails served directly from /uploads/heirloom-gallery/gallery-thumbs/{hash}.jpg - no cleanup needed
  }

  /**
   * Generate thumbnail with obfuscated hash-based filename
   * 
   * Creates 600px wide JPEG thumbnail in public uploads folder
   * Uses random hash for filename to avoid LiteSpeed compression issues
   * Maintains aspect ratio and outputs as JPEG
   * Verifies file was actually written before returning success
   * 
   * @param int $att_id Attachment post ID
   * @param string $src Source image file path
   * @param int $width Target thumbnail width in pixels
   * @return bool True if successful, false otherwise
   */
  private static function make_thumb($att_id, $src, $width) {
    HEIRGAPR_Logger::log('[heirgapr_Thumb] Starting thumbnail generation for post_id=' . $att_id . ': ' . basename($src));
    
    // Generate random hash for obfuscated filename
    $thumb_hash = bin2hex(random_bytes(8));  // 16-character hex string
    $public_thumbs_dir = HEIRGAPR_Core::public_thumbs_abs();
    $dest = $public_thumbs_dir . '/' . $thumb_hash . '.jpg';
    
    HEIRGAPR_Logger::log('[heirgapr_Thumb] Hash: ' . $thumb_hash . ', Destination: ' . $dest);
    
    // Use lockfile to prevent concurrent generation of same thumbnail
    // This prevents race condition where multiple AJAX requests generate same file simultaneously
    $lock_file = $dest . '.lock';
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Required for file locking
    $lock_handle = @fopen($lock_file, 'c');
    
    if ($lock_handle === false) {
      HEIRGAPR_Logger::log('[heirgapr_Thumb] ERROR: Could not create lock file at: ' . $lock_file);
      return false;
    }
    
    // Try to acquire exclusive lock (blocks if another process is generating)
    if (!flock($lock_handle, LOCK_EX)) {
      HEIRGAPR_Logger::log('[heirgapr_Thumb] ERROR: Could not acquire lock for: ' . $dest);
      // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Required for file locking cleanup
      fclose($lock_handle);
      return false;
    }
    
    // Clear stat cache to get fresh file status (important for concurrent access)
    clearstatcache(true, $dest);
    
    // Check if another process already generated this thumbnail while we waited for lock
    if (file_exists($dest)) {
      $existing_size = filesize($dest);
      if ($existing_size !== false && $existing_size > 0) {
        HEIRGAPR_Logger::log('[heirgapr_Thumb] Thumbnail already exists (generated by another process): ' . basename($dest) . ' (' . $existing_size . ' bytes)');
        flock($lock_handle, LOCK_UN);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Required for file locking cleanup
        fclose($lock_handle);
        wp_delete_file($lock_file);
        return true;
      }
    }
    
    $editor = wp_get_image_editor($src);
    if (is_wp_error($editor)) {
      HEIRGAPR_Logger::log('[heirgapr_Thumb] ERROR: wp_get_image_editor failed: ' . $editor->get_error_message());
      flock($lock_handle, LOCK_UN);
      // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Required for file locking cleanup
      fclose($lock_handle);
      wp_delete_file($lock_file);
      return false;
    }

    // Resize by width, preserve aspect ratio
    $editor->resize($width, null, false);

    // Always output JPG thumbs for consistency
    $saved = $editor->save($dest, 'image/jpeg');
    
    if (is_wp_error($saved)) {
      HEIRGAPR_Logger::log('[heirgapr_Thumb] ERROR: save() failed: ' . $saved->get_error_message());
      flock($lock_handle, LOCK_UN);
      // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Required for file locking cleanup
      fclose($lock_handle);
      wp_delete_file($lock_file);
      return false;
    }
    
    // Force filesystem to sync the file to disk (critical for concurrent access)
    if (function_exists('fsync')) {
      // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Required for fsync
      $dest_handle = @fopen($dest, 'r');
      if ($dest_handle !== false) {
        fsync($dest_handle);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Required for file operation cleanup
        fclose($dest_handle);
      }
    }
    
    // Clear stat cache again after write
    clearstatcache(true, $dest);
    
    // Verify file was actually written to disk
    // This prevents serving partially-written or non-existent files
    if (!file_exists($dest)) {
      HEIRGAPR_Logger::log('[heirgapr_Thumb] ERROR: File verification failed - thumbnail file does not exist at: ' . $dest);
      flock($lock_handle, LOCK_UN);
      // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Required for file locking cleanup
      fclose($lock_handle);
      wp_delete_file($lock_file);
      return false;
    }
    
    $thumb_size = filesize($dest);
    if ($thumb_size === false || $thumb_size <= 0) {
      HEIRGAPR_Logger::log('[heirgapr_Thumb] ERROR: File size verification failed - size=' . ($thumb_size ?: 'FAILED'));
      flock($lock_handle, LOCK_UN);
      // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Required for file locking cleanup
      fclose($lock_handle);
      wp_delete_file($lock_file);
      return false;
    }
    
    // Release lock and clean up
    flock($lock_handle, LOCK_UN);
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Required for file locking cleanup
    fclose($lock_handle);
    wp_delete_file($lock_file);
    
    // Save thumbnail hash to post meta
    update_post_meta($att_id, HEIRGAPR_Core::META_THUMB_HASH, $thumb_hash);
    
    HEIRGAPR_Logger::log('[heirgapr_Thumb] SUCCESS: Thumbnail created (' . $thumb_size . ' bytes), hash=' . $thumb_hash);
    return true;
  }

  /**
   * Extract EXIF metadata from image file
   * 
   * Reads EXIF data including:
   * - Date created (year)
   * - Camera make/model/settings
   * - GPS coordinates (converted to location via reverse geocoding)
   * - Datetime string
   * 
   * @param string $file_path Path to image file
   * @return array Associative array with keys: year, location, camera, datetime
   */
  private static function extract_exif($file_path) {
    // EXIF extraction - camera info + datetime
    $result = [
      'year' => -1,
      'location' => '',
      'camera' => [],
      'datetime' => ''
    ];
    
    try {
      // Check if exif_read_data is available
      if (!function_exists('exif_read_data')) {
        return $result;
      }
      
      // Read EXIF data
      $exif = @exif_read_data($file_path, 0, true);
      if (!is_array($exif)) {
        return $result;
      }
      
      // Extract datetime (DateTimeOriginal is the actual capture time)
      $datetime_str = '';
      if (isset($exif['EXIF']['DateTimeOriginal'])) {
        $datetime_str = $exif['EXIF']['DateTimeOriginal'];
        HEIRGAPR_Logger::log('[heirgapr EXIF] Found DateTimeOriginal: ' . $datetime_str);
      } elseif (isset($exif['IFD0']['DateTime'])) {
        $datetime_str = $exif['IFD0']['DateTime'];
        HEIRGAPR_Logger::log('[heirgapr EXIF] Found IFD0 DateTime: ' . $datetime_str);
      } else {
        HEIRGAPR_Logger::log('[heirgapr EXIF] No datetime found in EXIF');
      }
      
      // Convert EXIF datetime format (YYYY:MM:DD HH:MM:SS) to standard (YYYY-MM-DD HH:MM:SS)
      if ($datetime_str) {
        // Replace first two colons with dashes (YYYY:MM:DD → YYYY-MM-DD)
        HEIRGAPR_Logger::log('[heirgapr EXIF] About to convert: ' . $datetime_str);
        // Split and reconstruct to avoid str_replace issues
        $parts = explode(' ', $datetime_str, 2);
        $date_part = $parts[0]; // YYYY:MM:DD
        $time_part = isset($parts[1]) ? $parts[1] : ''; // HH:MM:SS
        $date_part = str_replace(':', '-', $date_part); // YYYY-MM-DD
        $result['datetime'] = $time_part ? $date_part . ' ' . $time_part : $date_part;
        HEIRGAPR_Logger::log('[heirgapr EXIF] After conversion: ' . $result['datetime']);
        // Extract year
        $result['year'] = (int)substr($result['datetime'], 0, 4);
        HEIRGAPR_Logger::log('[heirgapr EXIF] Extracted year: ' . $result['year']);
      }
      
      HEIRGAPR_Logger::log('[heirgapr EXIF] About to extract camera info');
      // Extract camera info
      $camera = [];
      
      // Make and Model
      if (isset($exif['IFD0']['Make'])) {
        $camera['make'] = trim($exif['IFD0']['Make']);
        HEIRGAPR_Logger::log('[heirgapr EXIF] Camera make: ' . $camera['make']);
      }
      if (isset($exif['IFD0']['Model'])) {
        $camera['model'] = trim($exif['IFD0']['Model']);
        HEIRGAPR_Logger::log('[heirgapr EXIF] Camera model: ' . $camera['model']);
      }
      
      HEIRGAPR_Logger::log('[heirgapr EXIF] About to extract ISO');
      // ISO - format as "ISO 100"
      if (isset($exif['EXIF']['ISOSpeedRatings'])) {
        $iso = $exif['EXIF']['ISOSpeedRatings'];
        if (is_array($iso)) {
          $iso = $iso[0];
        }
        $camera['iso'] = 'ISO ' . (int)$iso;
        HEIRGAPR_Logger::log('[heirgapr EXIF] ISO: ' . $camera['iso']);
      }
      
      HEIRGAPR_Logger::log('[heirgapr EXIF] About to extract aperture');
      // Aperture (F-Number) - format as "f/1.8"
      if (isset($exif['EXIF']['FNumber'])) {
        $fnumber = $exif['EXIF']['FNumber'];
        if (strpos($fnumber, '/') !== false) {
          $parts = explode('/', $fnumber);
          $fnumber = round($parts[0] / $parts[1], 1);
        }
        $camera['aperture'] = 'f/' . (float)$fnumber;
        HEIRGAPR_Logger::log('[heirgapr EXIF] Aperture: ' . $camera['aperture']);
      }
      
      HEIRGAPR_Logger::log('[heirgapr EXIF] About to extract shutter speed');
      // Shutter Speed (Exposure Time) - format as "1/125s" or "2.5s"
      if (isset($exif['EXIF']['ExposureTime'])) {
        $exposure = $exif['EXIF']['ExposureTime'];
        if (strpos($exposure, '/') !== false) {
          $camera['shutter_speed'] = $exposure . 's';
        } else {
          // Convert decimal to fraction
          $exposure = (float)$exposure;
          if ($exposure < 1) {
            $camera['shutter_speed'] = '1/' . round(1 / $exposure) . 's';
          } else {
            $camera['shutter_speed'] = round($exposure, 2) . 's';
          }
        }
        HEIRGAPR_Logger::log('[heirgapr EXIF] Shutter speed: ' . $camera['shutter_speed']);
      }
      
      HEIRGAPR_Logger::log('[heirgapr EXIF] About to extract focal length');
      // Focal Length - format as "26mm"
      if (isset($exif['EXIF']['FocalLength'])) {
        $focal = $exif['EXIF']['FocalLength'];
        if (strpos($focal, '/') !== false) {
          $parts = explode('/', $focal);
          $focal = round($parts[0] / $parts[1], 1);
        }
        $camera['focal_length'] = (float)$focal . 'mm';
        HEIRGAPR_Logger::log('[heirgapr EXIF] Focal length: ' . $camera['focal_length']);
      }
      
      HEIRGAPR_Logger::log('[heirgapr EXIF] Final result: ' . json_encode($result));
      $result['camera'] = $camera;
      HEIRGAPR_Logger::log('[heirgapr EXIF] Returning result with camera data');
      return $result;
      
    } catch (Exception $e) {
      HEIRGAPR_Logger::error('[heirgapr EXIF] Exception in extract_exif: ' . $e->getMessage());
      return $result;
    }
  }

  /**
   * Convert GPS coordinates from EXIF format to decimal
   * 
   * Converts DMS (Degrees, Minutes, Seconds) format from EXIF to decimal degrees
   * Applies direction reference (North/South for latitude, East/West for longitude)
   * 
   * @param array $coordinate GPS coordinate in EXIF format [degrees, minutes, seconds]
   * @param string $ref Direction reference: N, S, E, W
   * @return float|false Decimal coordinate or false if invalid
   */
  private static function gps_to_decimal($coordinate, $ref) {
    if (!is_array($coordinate) || count($coordinate) < 3) {
      return false;
    }

    // Convert DMS (degrees, minutes, seconds) to decimal
    $degrees = self::exif_frac_to_decimal($coordinate[0]);
    $minutes = self::exif_frac_to_decimal($coordinate[1]);
    $seconds = self::exif_frac_to_decimal($coordinate[2]);

    $decimal = $degrees + ($minutes / 60) + ($seconds / 3600);

    // Apply direction (N/S or E/W)
    if ($ref == 'S' || $ref == 'W') {
      $decimal *= -1;
    }

    return $decimal;
  }

  /**
   * Convert EXIF fraction string to decimal
   * 
   * EXIF data sometimes stores coordinates as fractions (e.g., "40/1")
   * This converts to decimal for calculation
   * 
   * @param mixed $frac Numeric value or fraction string (e.g., "40/1")
   * @return float Decimal value
   */
  private static function exif_frac_to_decimal($frac) {
    if (is_numeric($frac)) {
      return (float)$frac;
    }
    
    if (strpos($frac, '/') !== false) {
      $parts = explode('/', $frac);
      if (count($parts) == 2 && $parts[1] != 0) {
        return $parts[0] / $parts[1];
      }
    }
    
    return 0;
  }

  /**
   * Extract EXIF metadata and save to post postmeta
   * 
   * Public method that can be called after upload to extract and cache EXIF data.
   * Reads file path from postmeta, extracts EXIF, saves all metadata.
   * Gracefully handles missing exif_read_data() or missing file.
   * 
   * @param int $post_id Gallery image post ID
   * @return bool True if extraction successful or gracefully handled, false on error
   */
  public static function extract_and_save_exif_for_post($post_id) {
    $post_id = (int)$post_id;
    if ($post_id < 1) {
      HEIRGAPR_Logger::log('[heirgapr EXIF] Invalid post_id: ' . $post_id);
      return false;
    }

    try {
      // Get file path from postmeta
      $file_path = get_post_meta($post_id, HEIRGAPR_Core::META_O, true);
      if (!$file_path || !file_exists($file_path)) {
        HEIRGAPR_Logger::log('[heirgapr EXIF] File not found for post ' . $post_id . ': ' . ($file_path ?: 'no path'));
        return false;
      }

      // Check if server has EXIF support
      if (!function_exists('exif_read_data')) {
        HEIRGAPR_Logger::log('[heirgapr EXIF] exif_read_data not available for post ' . $post_id);
        return true; // Not an error, just unavailable
      }

      // Extract EXIF
      $exif = self::extract_exif($file_path);
      HEIRGAPR_Logger::log('[heirgapr EXIF] Extraction result for post ' . $post_id . ': ' . json_encode($exif));

      // Save camera data if available
      if (!empty($exif['camera'])) {
        update_post_meta($post_id, HEIRGAPR_Core::META_CAMERA, json_encode($exif['camera']));
        HEIRGAPR_Logger::log('[heirgapr EXIF] Saved camera data for post ' . $post_id);
      }

      // Save year if available
      if ($exif['year'] !== -1) {
        update_post_meta($post_id, HEIRGAPR_Core::META_YEAR, $exif['year']);
        HEIRGAPR_Logger::log('[heirgapr EXIF] Saved year ' . $exif['year'] . ' for post ' . $post_id);
      }

      // Save location if available
      if (!empty($exif['location'])) {
        update_post_meta($post_id, HEIRGAPR_Core::META_LOC, $exif['location']);
        HEIRGAPR_Logger::log('[heirgapr EXIF] Saved location for post ' . $post_id);
      }

      // Save datetime metadata if available
      if (!empty($exif['datetime'])) {
        update_post_meta($post_id, HEIRGAPR_Core::META_EXIF_DATE, $exif['datetime']);
        
        // Parse and save individual date components
        $date_parts = explode(' ', $exif['datetime']);
        if (count($date_parts) >= 1) {
          $date_only = $date_parts[0]; // YYYY-MM-DD
          $date_components = explode('-', $date_only);
          if (count($date_components) === 3) {
            $extracted_year = (int)$date_components[0];
            
            // Only populate if not already set (respect user overrides)
            if (empty(get_post_meta($post_id, 'heirgapr_date', true))) {
              update_post_meta($post_id, 'heirgapr_date', $date_only);
            }
            if (empty(get_post_meta($post_id, 'heirgapr_year', true))) {
              update_post_meta($post_id, 'heirgapr_year', $extracted_year);
            }
            if (empty(get_post_meta($post_id, 'heirgapr_full_date', true))) {
              update_post_meta($post_id, 'heirgapr_full_date', 1);
            }
            
            HEIRGAPR_Logger::log('[heirgapr EXIF] Saved datetime components for post ' . $post_id . ': ' . $exif['datetime']);
          }
        }
      }
      
      // Compute and save heirgapr_date_truth for chronological sorting
      self::compute_and_save_date_truth($post_id);

      HEIRGAPR_Logger::log('[heirgapr EXIF] Extraction complete for post ' . $post_id);
      return true;
      
    } catch (Exception $e) {
      HEIRGAPR_Logger::error('[heirgapr EXIF] Exception for post ' . $post_id . ': ' . $e->getMessage());
      return false;
    }
  }

  /**
   * AJAX: Permanently delete an image from the gallery
   * 
   * Hard-deletes a gallery image post from the database after:
   * - Verifying user has can_delete_photos capability
   * - Deleting physical image files from disk
   * - Cleaning up deletion tracking table
   * 
   * This is called after grace period expires or by admin action
   * 
   * @return void Outputs JSON response
   */
  public static function ajax_permanently_delete_image() {
    check_ajax_referer('heirgapr_admin_nonce', 'security');
    
    $verification = HEIRGAPR_Auth::verify_ajax_request('heirgapr_permanently_delete_image');
    if (!$verification['allowed']) {
      wp_send_json_error(['message' => $verification['error']], 403);
    }

    $id = isset($_POST['id']) ? absint(wp_unslash($_POST['id'])) : 0;
    if ($id < 1) {
      wp_send_json_error(['message' => __('Invalid image ID', 'heirloom-gallery')], 400);
    }

    // Check permission: user can only delete if they have can_delete_photos capability
    if (!HEIRGAPR_Auth::user_can('can_delete_photos')) {
      wp_send_json_error(['message' => __('Permission denied', 'heirloom-gallery')], 403);
    }

    // Clean up physical files before deleting the post
    self::delete_image_files($id);
    
    // Clean up deletion tracking entry (if exists)
    global $wpdb;
    $deletion_tracking_table = $wpdb->prefix . 'heirloom_deletion_tracking';
    $wpdb->delete(
      $deletion_tracking_table,
      ['post_id' => $id],
      ['%d']
    );
    
    // Hard delete the gallery image post and all its metadata
    wp_delete_post($id, true); // true = force-delete

    wp_send_json_success(['message' => __('Image permanently deleted', 'heirloom-gallery')]);
  }

  /**
   * AJAX: Handle web file upload
   * 
   * Accepts file upload, validates type/size, stores in inbox, immediately imports
   * Returns attachment ID and verification that files exist
   * 
   * @return void Outputs JSON response
   */
  public static function ajax_upload_file() {
    HEIRGAPR_Logger::log('[heirgapr Upload] Handler called - starting');
    
    // Debug: Log incoming request details
    
    $verification = HEIRGAPR_Auth::verify_ajax_request('heirgapr_upload_file');
    
    if (!$verification['allowed']) {
      HEIRGAPR_Logger::log('[heirgapr Upload] Auth verification failed: ' . $verification['error']);
      wp_send_json_error(['message' => $verification['error']], 403);
    }

    
    if (!isset($_FILES['file'])) {
      HEIRGAPR_Logger::log('[heirgapr Upload] No file in $_FILES');
      wp_send_json_error(['message' => __('No file uploaded', 'heirloom-gallery')]);
    }

    // Extract destination collection and album from POST
    $collection_id = isset($_POST['collection_id']) ? intval($_POST['collection_id']) : 0;
    $album_id = isset($_POST['album_id']) ? intval($_POST['album_id']) : 0;
    
    HEIRGAPR_Logger::log('[heirgapr Upload] Destination - Collection: ' . $collection_id . ', Album: ' . $album_id);
    
    // Check if user is restricted
    $current_user_id = get_current_user_id();
    $is_user_restricted = HEIRGAPR_Auth::is_user_restricted($current_user_id);
    
    // Validate destination parameters
    if ($is_user_restricted) {
      // Restricted users MUST specify both collection and album
      if (!$collection_id || !$album_id) {
        HEIRGAPR_Logger::log('[heirgapr Upload] Restricted user missing destination: collection_id=' . $collection_id . ', album_id=' . $album_id);
        wp_send_json_error(['message' => __('Invalid upload destination', 'heirloom-gallery')]);
      }
    } else {
      // Unrestricted users can upload to unorganized (both 0) OR to a collection/album
      // But if they specify one, both must be valid
      if (($collection_id && !$album_id) || (!$collection_id && $album_id)) {
        HEIRGAPR_Logger::log('[heirgapr Upload] Invalid destination: collection_id=' . $collection_id . ', album_id=' . $album_id);
        wp_send_json_error(['message' => __('Invalid upload destination', 'heirloom-gallery')]);
      }
    }
    
    // Validate user can access this collection (only if collection specified)
    if ($collection_id) {
      if (!HEIRGAPR_Auth::user_can_access_collection($current_user_id, $collection_id)) {
        HEIRGAPR_Logger::log('[heirgapr Upload] User ' . $current_user_id . ' cannot access collection ' . $collection_id);
        wp_send_json_error(['message' => __('You do not have access to upload to this collection', 'heirloom-gallery')], 403);
      }
    }
    
    // Verify the album belongs to the collection (only if album specified)
    if ($album_id) {
      $album = get_post($album_id);
      if (!$album || $album->post_type !== 'heirloom_album') {
        HEIRGAPR_Logger::log('[heirgapr Upload] Album ' . $album_id . ' not found or invalid');
        wp_send_json_error(['message' => __('Invalid album', 'heirloom-gallery')]);
      }
      
      // Verify album belongs to collection using junction table
      global $wpdb;
      $junction_table = $wpdb->prefix . 'heirloom_collection_albums';
      $album_belongs_to_collection = $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM $junction_table WHERE collection_id = %d AND album_id = %d",
        $collection_id,
        $album_id
      ));
      
      if (!$album_belongs_to_collection) {
        HEIRGAPR_Logger::log('[heirgapr Upload] Album ' . $album_id . ' does not belong to collection ' . $collection_id);
        wp_send_json_error(['message' => __('Album does not belong to the selected collection', 'heirloom-gallery')]);
      }
    }
    
    $file_name = isset($_FILES['file']['name']) ? sanitize_file_name($_FILES['file']['name']) : '';
    $file_size = isset($_FILES['file']['size']) ? intval($_FILES['file']['size']) : 0;
    $file_error = isset($_FILES['file']['error']) ? intval($_FILES['file']['error']) : 0;
    $file_tmp = isset($_FILES['file']['tmp_name']) ? sanitize_text_field($_FILES['file']['tmp_name']) : '';
    $file_type = isset($_FILES['file']['type']) ? sanitize_text_field($_FILES['file']['type']) : '';
    
    HEIRGAPR_Logger::log('[heirgapr Upload] File received: ' . $file_name . ' (' . $file_size . ' bytes)');
    
    // Check for upload errors
    if ($file_error !== UPLOAD_ERR_OK) {
      HEIRGAPR_Logger::log('[heirloom Upload] Upload error: ' . $file_error);
      /* translators: %s is the upload error code or message */
      wp_send_json_error(['message' => sprintf(__('Upload error: %s', 'heirloom-gallery'), $file_error)]);
    }

    // Validate file type
    $allowed_types = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/heic', 'image/heif'];
    $file_ext = strtolower(pathinfo($file_name, PATHINFO_EXTENSION));
    
    if (!in_array($file_type, $allowed_types) && !in_array($file_ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'heic', 'heif'])) {
      wp_send_json_error(['message' => __('Invalid file type. Supported formats: JPG, PNG, WebP, GIF, HEIC.', 'heirloom-gallery')]);
    }

    // Validate file size (configurable, default: server limit)
    $max_size_setting = get_option(HEIRGAPR_Core::OPT_MAX_FILE_SIZE, 'server');
    
    if ($max_size_setting === 'server') {
      // Use PHP limits
      $upload_max_str = ini_get('upload_max_filesize');
      $post_max_str = ini_get('post_max_size');
      
      $upload_max_mb = self::parse_size_string($upload_max_str);
      $post_max_mb = self::parse_size_string($post_max_str);
      
      $max_size_mb = min($upload_max_mb, $post_max_mb);
    } else {
      $max_size_mb = (int)$max_size_setting;
    }
    
    $max_size = $max_size_mb * 1024 * 1024;
    if ($file_size > $max_size) {
      /* translators: %d is the maximum file size in megabytes */
      wp_send_json_error(['message' => sprintf(__('File too large. Maximum %d MB', 'heirloom-gallery'), $max_size_mb)]);
    }

    // Create inbox directory
    $inbox_path = HEIRGAPR_Core::inbox_abs();
    if (!file_exists($inbox_path)) {
      wp_mkdir_p($inbox_path);
    }

    // Use WordPress file upload handler with security validation
    // Filter to customize upload directory to our inbox (temporary processing location)
    $upload_filter = function($uploads) use ($inbox_path) {
      $uploads['path'] = $inbox_path;
      $uploads['url'] = get_option('siteurl') . '/wp-content/uploads/heirloom-gallery/inbox';
      return $uploads;
    };
    add_filter('upload_dir', $upload_filter);
    
    // Use WordPress file upload (validates MIME type, security checks, etc.)
    $upload_result = wp_handle_upload($_FILES['file'], array('test_form' => false));
    
    // Remove filter
    remove_filter('upload_dir', $upload_filter);
    
    // Handle upload errors
    if (isset($upload_result['error'])) {
      wp_send_json_error(['message' => $upload_result['error']]);
    }
    
    // Get the uploaded file path (WordPress validated)
    $dest_path = $upload_result['file'];


    // Immediately import the file
    HEIRGAPR_Logger::log('[heirgapr Upload] Calling import_single_file with: ' . $dest_path);
    $result = self::import_single_file($dest_path);
    HEIRGAPR_Logger::log('[heirgapr Upload] import_single_file returned: ' . (is_wp_error($result) ? $result->get_error_message() : $result));
    
    if (is_wp_error($result)) {
      wp_delete_file($dest_path);
      wp_send_json_error(['message' => $result->get_error_message()]);
    }

    
    // Update modified info (records who uploaded the image)
    HEIRGAPR_Core::update_modified_info($result);
    
    // Tag image to the selected album and auto-sync to collection uploads albums (only if album specified)
    if ($album_id) {
      HEIRGAPR_Logger::log('[heirgapr Upload] Tagging image ' . $result . ' to album ' . $album_id);
      $tag_result = HEIRGAPR_Database::tag_image_to_album_and_collections($result, $album_id);
      if (!$tag_result) {
        HEIRGAPR_Logger::log('[heirgapr Upload] Failed to tag image to album');
        wp_send_json_error(['message' => __('File uploaded but failed to assign to album', 'heirloom-gallery')]);
      }
    }
    
    // Verify attachment was actually created and has metadata
    $meta_o = get_post_meta($result, HEIRGAPR_Core::META_O, true);
    $file_exists = file_exists($meta_o);
    
    wp_send_json_success([
      'message' => 'File uploaded and imported successfully',
      'filename' => basename($dest_path),
      'attachment_id' => $result,
      'isDuplicate' => false,
      'debug' => [
        'original_file' => $meta_o,
        'original_exists' => $file_exists,
      ]
    ]);
  }

  /**
   * AJAX: Extract and save EXIF metadata for an image
   * 
   * Called after successful upload to extract EXIF data asynchronously.
   * Gracefully handles missing exif_read_data() or file errors.
   * 
   * @return void Outputs JSON response
   */
  public static function ajax_extract_exif() {
    HEIRGAPR_Logger::log('[heirgapr EXIF AJAX] Handler called - starting authentication');
    
    $verification = HEIRGAPR_Auth::verify_ajax_request('heirgapr_extract_exif');
    
    if (!$verification['allowed']) {
      HEIRGAPR_Logger::log('[heirgapr EXIF AJAX] Auth failed: ' . $verification['error']);
      wp_send_json_error(['message' => $verification['error']], 403);
    }

    // Check if EXIF auto-population is enabled
    $exif_enabled = get_option(HEIRGAPR_Core::OPT_EXIF_AUTO_POPULATE, true);
    if (!$exif_enabled) {
      HEIRGAPR_Logger::log('[heirgapr EXIF AJAX] EXIF auto-populate is disabled, skipping');
      wp_send_json_success([
        'message' => 'EXIF auto-populate is disabled',
        'skipped' => true,
      ]);
      return;
    }

    $post_id = absint(wp_unslash($_POST['post_id'] ?? 0));
    HEIRGAPR_Logger::log('[heirgapr EXIF AJAX] Post ID: ' . $post_id);
    
    if ($post_id < 1) {
      HEIRGAPR_Logger::log('[heirgapr EXIF AJAX] Invalid post ID');
      wp_send_json_error(['message' => __('Invalid post ID', 'heirloom-gallery')]);
    }

    HEIRGAPR_Logger::log('[heirgapr EXIF AJAX] Extracting EXIF for post ' . $post_id);

    // Extract and save EXIF
    $success = self::extract_and_save_exif_for_post($post_id);
    
    if ($success) {
      HEIRGAPR_Logger::log('[heirgapr EXIF AJAX] Success for post ' . $post_id);
      wp_send_json_success([
        'message' => 'EXIF extraction completed',
        'post_id' => $post_id,
      ]);
    } else {
      HEIRGAPR_Logger::log('[heirgapr EXIF AJAX] Failed for post ' . $post_id);
      wp_send_json_error(['message' => __('EXIF extraction failed', 'heirloom-gallery')]);
    }
  }

  /**
   * Import a single file from the inbox
   * 
   * Complete import workflow:
   * 1. Validate file exists and is readable
   * 2. Compute SHA1 hash for duplicate detection
   * 3. Create heirloom_image post
   * 4. Move file to originals folder
   * 5. Generate thumbnail
   * 6. Extract EXIF metadata
   * 7. Save all metadata to post meta
   * 
   * @param string $src File path in inbox
   * @return int|WP_Error Attachment ID on success, WP_Error on failure
   */
  private static function import_single_file($src) {
    HEIRGAPR_Logger::log('[heirgapr Upload] import_single_file called with: ' . $src);
    
    if (!file_exists($src)) {
      HEIRGAPR_Logger::log('[heirgapr Upload] File not found: ' . $src);
      return new WP_Error('file_not_found', 'File not found');
    }

    $sha1 = @sha1_file($src);
    HEIRGAPR_Logger::log('[heirgapr Upload] SHA1 computed: ' . ($sha1 ?: 'FAILED'));
    if (!$sha1) {
      return new WP_Error('hash_failed', 'Cannot compute file hash');
    }

    // Note: Duplicate checking removed to avoid privacy leaks when users see "duplicate found"
    // This prevents revealing to restricted users that an image exists in a collection they can't access
    // Users can upload the same image multiple times across different collections
    
    HEIRGAPR_Logger::log('[heirgapr Upload] Creating post...');

    // Create gallery image post
    // Note: post_title is kept empty - users set display title via heirgapr_title postmeta if desired
    $att_id = wp_insert_post([
      'post_title' => '',  // No auto-populated title
      'post_status' => 'publish',
      'post_type' => 'heirloom_image',
    ]);
    HEIRGAPR_Logger::log('[heirgapr Upload] Post created: ' . ($att_id ?: 'FAILED'));
    
    if (is_wp_error($att_id) || !$att_id) {
      HEIRGAPR_Logger::log('[heirgapr Upload] Post creation error: ' . (is_wp_error($att_id) ? $att_id->get_error_message() : 'Invalid ID'));
      wp_delete_file($src);
      return new WP_Error('attachment_creation_failed', 'Failed to create attachment');
    }
    

    // Ensure originals directory exists and is writable
    $originals_dir = HEIRGAPR_Core::originals_abs();
    HEIRGAPR_Logger::log('[heirgapr Upload] Originals dir: ' . $originals_dir . ' | exists: ' . (is_dir($originals_dir) ? 'yes' : 'no') . ' | writable: ' . (wp_is_writable($originals_dir) ? 'yes' : 'no'));
    
    if (!is_dir($originals_dir)) {
      if (!wp_mkdir_p($originals_dir)) {
        wp_delete_post($att_id, true);
        wp_delete_file($src);
        return new WP_Error('dir_creation_failed', 'Failed to create originals directory');
      }
    }
    
    if (!wp_is_writable($originals_dir)) {
      $perms = substr(sprintf('%o', fileperms($originals_dir)), -4);
      wp_delete_post($att_id, true);
      wp_delete_file($src);
      return new WP_Error('dir_not_writable', 'Originals directory is not writable');
    }

    // Move original to managed folder
    $ext = strtolower(pathinfo($src, PATHINFO_EXTENSION));
    // NEW: Generate UUID for original image filename (like thumbnails)
    $orig_uuid = bin2hex(random_bytes(16));  // 32-character hex string (UUID-like)
    $orig_dest = $originals_dir . '/' . $orig_uuid . '.' . $ext;
    
    
    $move_success = false;
    $move_method = 'none';
    
    // Try rename first (fastest)
    // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- File move requires native rename for efficiency
    if (@rename($src, $orig_dest)) {
      $move_success = true;
      $move_method = 'rename';
    } else {
      
      // Try copy + unlink (works across filesystems)
      if (@copy($src, $orig_dest)) {
        
        if (wp_delete_file($src)) {
          $move_success = true;
          $move_method = 'copy+unlink';
        } else {
          wp_delete_file($orig_dest);
        }
      } else {
      }
    }
    
    if (!$move_success) {
      wp_delete_post($att_id, true);
      wp_delete_file($src);
      return new WP_Error('file_move_failed', 'Failed to move file to originals folder');
    }
    
    // Verify file was actually moved
    if (!file_exists($orig_dest)) {
      wp_delete_post($att_id, true);
      return new WP_Error('file_verify_failed', 'File move verification failed');
    }
    
    
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- File permissions must be set after move
    @chmod($orig_dest, 0644);

    // Generate thumbnail
    $thumb_result = self::make_thumb($att_id, $orig_dest, 600);
    if (!$thumb_result) {
    }

    // Save basic metadata (file paths and hash only)
    // EXIF extraction happens as a separate post-upload step
    update_post_meta($att_id, HEIRGAPR_Core::META_HASH, $sha1);
    update_post_meta($att_id, HEIRGAPR_Core::META_O, $orig_dest);
    update_post_meta($att_id, HEIRGAPR_Core::META_ORIG_HASH, $orig_uuid);  // NEW: Store UUID for serving
    update_post_meta($att_id, HEIRGAPR_Core::META_ORIG_EXT, $ext);         // Store extension for path reconstruction
    
    return $att_id;
  }

  /**
   * Check if a file with given SHA1 hash already exists in gallery
   * 
   * Used for duplicate detection - prevents the same photo from being imported twice
   * Compares against META_HASH metadata field
   * 
   * @param string $sha1 SHA1 hash to check
   * @return bool True if hash exists, false otherwise
   */
  private static function hash_exists($sha1) {
    global $wpdb;
    $key = HEIRGAPR_Core::META_HASH;
    $del_key = HEIRGAPR_Core::META_DEL;
    // Only check non-soft-deleted images
    $found = $wpdb->get_var($wpdb->prepare("
      SELECT pm.post_id FROM {$wpdb->postmeta} pm
      LEFT JOIN {$wpdb->postmeta} pm_del ON pm.post_id = pm_del.post_id AND pm_del.meta_key = %s
      WHERE pm.meta_key = %s AND pm.meta_value = %s
      AND (pm_del.meta_value IS NULL OR pm_del.meta_value != '1')
      LIMIT 1
    ", $del_key, $key, $sha1));
    return !empty($found);
  }

  /**
   * Check if a soft-deleted image with matching hash exists
   * Used to warn users when restoring would create a duplicate
   * 
   * @param string $sha1 SHA1 hash to search for
   * @return array|false Array with 'id' and 'upload_date' if found, false otherwise
   */
  public static function get_soft_deleted_duplicate($sha1) {
    global $wpdb;
    $key = HEIRGAPR_Core::META_HASH;
    $del_key = HEIRGAPR_Core::META_DEL;
    
    // Check if there's an active (non-deleted) image with the same sha1
    // This tells us if restoring would create a duplicate in the active gallery
    $result = $wpdb->get_row($wpdb->prepare("
      SELECT pm.post_id, p.post_date FROM {$wpdb->postmeta} pm
      JOIN {$wpdb->posts} p ON pm.post_id = p.ID
      LEFT JOIN {$wpdb->postmeta} pm_del ON pm.post_id = pm_del.post_id AND pm_del.meta_key = %s
      WHERE pm.meta_key = %s AND pm.meta_value = %s
      AND (pm_del.meta_value IS NULL OR pm_del.meta_value = '0')
      LIMIT 1
    ", $del_key, $key, $sha1));
    
    if ($result) {
      return [
        'id' => $result->post_id,
        'upload_date' => $result->post_date
      ];
    }
    
    return false;
  }

  /**
   * Automatic cleanup of expired soft-deleted images
   * 
   * Runs at most once per day (rate limited via option)
   * Called on wp_login and wp_admin_init hooks
   * Finds images deleted > DELETION_GRACE_PERIOD_DAYS ago and permanently deletes them
   * 
   * @return void
   */
  public static function maybe_cleanup_expired_deletions() {
    // Rate limit: Run at most once per 24 hours
    $last_cleanup = get_option('heirgapr_last_deletion_cleanup', 0);
    $now = time();
    
    if ($now - $last_cleanup < 86400) { // 86400 seconds = 24 hours
      return;
    }
    
    // Update the last cleanup timestamp
    update_option('heirgapr_last_deletion_cleanup', $now);
    
    // Get all expired deletions
    $expired = HEIRGAPR_Database::get_expired_deletions();
    
    if (empty($expired)) {
      HEIRGAPR_Logger::debug('[Deletion Cleanup] No expired deletions found');
      return;
    }
    
    $deleted_count = 0;
    $failed_ids = [];
    
    foreach ($expired as $item) {
      $post_id = $item->post_id;
      
      try {
        // Delete associated files
        self::delete_image_files($post_id);
        
        // Hard delete the post
        wp_delete_post($post_id, true);
        
        // Clear deletion tracking record
        HEIRGAPR_Database::clear_deletion_tracking([$post_id]);
        
        $deleted_count++;
      } catch (Exception $e) {
        HEIRGAPR_Logger::log('[Deletion Cleanup] Error deleting post ' . $post_id . ': ' . $e->getMessage(), 'error');
        $failed_ids[] = $post_id;
      }
    }
    
    // Log results
    HEIRGAPR_Logger::log('[Deletion Cleanup] Purged ' . $deleted_count . ' expired image(s) from trash', 'info');
    
    if (!empty($failed_ids)) {
      HEIRGAPR_Logger::log('[Deletion Cleanup] Failed to delete: ' . implode(', ', $failed_ids), 'warning');
    }
  }

  /**
   * Get list of all years with photos for filter dropdown
   * 
   * Returns distinct years from gallery images (non-deleted only)
   * Sorted in reverse chronological order (newest first)
   * 
   * @return array Array of years as integers
   */
  public static function distinct_years() {
    global $wpdb;
    $results = $wpdb->get_results($wpdb->prepare("
      SELECT DISTINCT pm.meta_value as year
      FROM {$wpdb->postmeta} pm
      INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
      WHERE pm.meta_key = %s
        AND pm.meta_value != '-1'
        AND pm.meta_value != ''
        AND p.post_type = 'heirloom_image'
        AND p.post_status = 'publish'
        AND NOT EXISTS (
          SELECT 1 FROM {$wpdb->postmeta} pm2
          WHERE pm2.post_id = p.ID
            AND pm2.meta_key = %s
            AND pm2.meta_value = '1'
        )
      ORDER BY CAST(pm.meta_value AS UNSIGNED) DESC
    ", HEIRGAPR_Core::META_YEAR, HEIRGAPR_Core::META_DEL));
    
    return array_map(function($r) { return (int)$r->year; }, $results);
  }

  /**
   * Get albums with image counts for dropdown
   * 
   * Returns list of all albums with count of images belonging to each
   * Counts only non-deleted images
   * 
   * @return array Array of objects with properties: ID (post id), post_title (album name), count
   */
  public static function albums_with_counts() {
    global $wpdb;
    
    $results = $wpdb->get_results($wpdb->prepare("
      SELECT 
        p.ID,
        p.post_title,
        COUNT(ai.image_id) as count
      FROM {$wpdb->posts} p
      LEFT JOIN {$wpdb->prefix}heirloom_album_images ai ON p.ID = ai.album_id
      LEFT JOIN {$wpdb->posts} img ON ai.image_id = img.ID
      WHERE p.post_type = %s
        AND p.post_status = %s
        AND (img.ID IS NULL OR (img.post_type = %s AND img.post_status = %s AND NOT EXISTS (
          SELECT 1 FROM {$wpdb->postmeta} pm
          WHERE pm.post_id = img.ID
            AND pm.meta_key = %s
            AND pm.meta_value = '1'
        )))
      GROUP BY p.ID, p.post_title
      ORDER BY p.post_title ASC
    ", 'heirloom_album', 'publish', 'heirloom_image', 'publish', HEIRGAPR_Core::META_DEL));
    
    return $results;
  }

  /**
   * Get people tags with image counts for filter
   * 
   * Returns list of all people tags with count of images tagged with each
   * Counts only non-deleted images
   * 
   * @return array Array of objects with properties: term_id, name, slug, count
   */
  public static function people_with_counts() {
    global $wpdb;
    
    $results = $wpdb->get_results($wpdb->prepare("
      SELECT 
        p.ID,
        p.post_title,
        COUNT(pi.image_id) as count
      FROM {$wpdb->posts} p
      LEFT JOIN {$wpdb->prefix}heirloom_person_images pi ON p.ID = pi.person_id
      LEFT JOIN {$wpdb->posts} img ON pi.image_id = img.ID
      WHERE p.post_type = %s
        AND p.post_status = %s
        AND (img.ID IS NULL OR (img.post_type = %s AND img.post_status = %s AND NOT EXISTS (
          SELECT 1 FROM {$wpdb->postmeta} pm
          WHERE pm.post_id = img.ID
            AND pm.meta_key = %s
            AND pm.meta_value = '1'
        )))
      GROUP BY p.ID, p.post_title
      ORDER BY p.post_title ASC
    ", 'heirloom_person', 'publish', 'heirloom_image', 'publish', HEIRGAPR_Core::META_DEL));
    
    return $results;
  }

  /**
   * Get top 15 most common photo locations
   * 
   * Returns locations where photos were taken, ranked by frequency
   * Counts only non-deleted images
   * Locations come from reverse geocoding of GPS data (city, state, country)
   * 
   * @return array Array of objects with properties: location, count
   */
  public static function top_locations() {
    global $wpdb;
    
    $results = $wpdb->get_results($wpdb->prepare("
      SELECT 
        pm.meta_value as location,
        COUNT(*) as count
      FROM {$wpdb->postmeta} pm
      INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
      WHERE pm.meta_key = %s
        AND pm.meta_value NOT IN ('', NULL)
        AND p.post_type = 'heirloom_image'
        AND p.post_status = 'publish'
        AND NOT EXISTS (
          SELECT 1 FROM {$wpdb->postmeta} pm2
          WHERE pm2.post_id = p.ID
            AND pm2.meta_key = %s
            AND pm2.meta_value = '1'
        )
      GROUP BY pm.meta_value
      ORDER BY count DESC
      LIMIT 15
    ", HEIRGAPR_Core::META_LOC, HEIRGAPR_Core::META_DEL));
    
    return $results;
  }
}
