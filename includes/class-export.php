<?php
/**
 * Export Class
 * Handles data export and debug diagnostics
 * 
 * Features:
 * - Export all gallery metadata as JSON
 * - Debug status reporting (filesystem, database, integrity)
 * - System diagnostics for troubleshooting
 * 
 * @package Heirloom
 * @since 1.0.0
 */

if (!defined('ABSPATH')) exit;

class HEIRGAPR_Export {
  
  /**
   * AJAX: Export all gallery metadata as JSON
   * 
   * Creates a complete data export including:
   * - All images with metadata (year, caption, location, camera info)
   * - Album and people tag associations with full taxonomy definitions
   * - Person metadata (first_name, last_name, birth_date, bio)
   * - Avatar image IDs for reconstruction on import
   * - Structure suitable for backup or migration
   * 
   * Output format v1.1:
   * {
   *   "export_version": "1.1",
   *   "export_date": "2026-03-11T12:00:00+00:00",
   *   "taxonomies": {
   *     "albums": [{ "id": 250, "name": "Vacation", "slug": "vacation" }],
   *     "people": [{ "id": 254, "name": "John", "slug": "john", "avatar_image_id": "596" }]
   *   },
   *   "total_images": 150,
   *   "images": [
   *     {
   *       "id": 123,
   *       "filename": "photo.jpg",
   *       "metadata": { "year": 2024, "caption": "..." },
   *       "album_ids": [250],
   *       "people_ids": [254]
   *     }
   *   ]
   * }
   * 
   * Note: avatar_image_id stores the post ID of the image used as avatar,
   * allowing the import process to reconstruct the URL with the new post ID
   * after import.
   * 
   * @return void Outputs JSON response
   */
  public static function ajax_export_metadata() {
    
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_export_metadata');
    
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
      return;
    }

    try {
      global $wpdb;

      // Query all gallery images (not soft-deleted)
      $images_query = $wpdb->prepare("
        SELECT p.ID, p.post_title
        FROM {$wpdb->posts} p
        WHERE p.post_type = %s
          AND p.post_status = %s
          AND NOT EXISTS (
            SELECT 1 FROM {$wpdb->postmeta} pm
            WHERE pm.post_id = p.ID
              AND pm.meta_key = %s
              AND pm.meta_value = '1'
          )
        ORDER BY p.ID ASC
      ", 'heirloom_image', 'publish', HEIRGAPR_Core::META_DEL);
      
      // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $images_query is prepared above via $wpdb->prepare()
      $images = $wpdb->get_results($images_query);

      if (empty($images)) {
        wp_send_json_success([
          'export_version' => '1.1',
          'export_date' => current_time('c'),
          'taxonomies' => [
            'albums' => [],
            'people' => []
          ],
          'total_images' => 0,
          'images' => []
        ]);
        return;
      }

      // Collect all unique albums and people across all images
      $all_albums = [];
      $all_people = [];
      $album_to_id = [];
      $people_to_id = [];

      foreach ($images as $image) {
        $image_id = $image->ID;

        // Get album terms
        $album_terms = wp_get_post_terms($image_id, HEIRGAPR_Core::TAX_ALBUM);
        if (!is_wp_error($album_terms)) {
          foreach ($album_terms as $term) {
            if (!isset($album_to_id[$term->term_id])) {
              $album_to_id[$term->term_id] = [
                'id' => $term->term_id,
                'name' => $term->name,
                'slug' => $term->slug
              ];
            }
          }
        }

        // Get people terms with their metadata
        $people_terms = wp_get_post_terms($image_id, HEIRGAPR_Core::TAX_PEOPLE);
        if (!is_wp_error($people_terms)) {
          foreach ($people_terms as $term) {
            if (!isset($people_to_id[$term->term_id])) {
              // Fetch term metadata
              $first_name = get_term_meta($term->term_id, 'heirgapr_first_name', true) ?: '';
              $last_name = get_term_meta($term->term_id, 'heirgapr_last_name', true) ?: '';
              $birth_date = get_term_meta($term->term_id, 'heirgapr_birth_date', true) ?: '';
              $bio = get_term_meta($term->term_id, 'heirgapr_bio', true) ?: '';
              $avatar_url = get_term_meta($term->term_id, 'heirgapr_avatar_url', true) ?: '';
              
              // Extract post ID from avatar_url if present
              $avatar_image_id = '';
              if (!empty($avatar_url)) {
                // Extract post ID from URLs like "https://domain.com/heirloom/media/view/596"
                if (preg_match('#/media/view/(\d+)#', $avatar_url, $matches)) {
                  $avatar_image_id = $matches[1];
                }
              }
              
              $people_to_id[$term->term_id] = [
                'id' => $term->term_id,
                'name' => $term->name,
                'slug' => $term->slug,
                'first_name' => $first_name,
                'last_name' => $last_name,
                'birth_date' => $birth_date,
                'bio' => $bio,
                'avatar_image_id' => $avatar_image_id
              ];
            }
          }
        }
      }

      // Build export data with taxonomies section
      $export_data = [
        'export_version' => '1.1',
        'export_date' => current_time('c'),
        'taxonomies' => [
          'albums' => array_values($album_to_id),
          'people' => array_values($people_to_id)
        ],
        'total_images' => count($images),
        'images' => []
      ];

      // Metadata fields to export
      $meta_fields = [
        HEIRGAPR_Core::META_YEAR => 'year',
        HEIRGAPR_Core::META_LOC => 'location',
        HEIRGAPR_Core::META_CAP => 'caption',
        HEIRGAPR_Core::META_CAMERA => 'camera_info',
        HEIRGAPR_Core::META_EXIF_DATE => 'exif_date',
        HEIRGAPR_Core::META_CERT => 'certainty'
      ];

      foreach ($images as $image) {
        $image_id = $image->ID;

        // Build metadata object
        $metadata = [];
        foreach ($meta_fields as $meta_key => $field_name) {
          $value = get_post_meta($image_id, $meta_key, true);
          
          // Parse JSON fields
          if ($meta_key === HEIRGAPR_Core::META_CAMERA && !empty($value)) {
            $value = json_decode($value, true) ?: [];
          }
          
          $metadata[$field_name] = $value;
        }

        // Get album IDs only
        $album_ids = [];
        $album_terms = wp_get_post_terms($image_id, HEIRGAPR_Core::TAX_ALBUM);
        if (!is_wp_error($album_terms)) {
          foreach ($album_terms as $term) {
            $album_ids[] = $term->term_id;
          }
        }

        // Get people IDs only
        $people_ids = [];
        $people_terms = wp_get_post_terms($image_id, HEIRGAPR_Core::TAX_PEOPLE);
        if (!is_wp_error($people_terms)) {
          foreach ($people_terms as $term) {
            $people_ids[] = $term->term_id;
          }
        }

        // Get actual filenames from postmeta
        $meta_o_path = get_post_meta($image_id, 'heirgapr_priv_orig_path', true);
        $meta_t_path = get_post_meta($image_id, 'heirgapr_priv_thumb_path', true);
        
        $actual_filename = (!empty($meta_o_path)) ? basename($meta_o_path) : $image->post_title;
        $thumb_filename = (!empty($meta_t_path)) ? basename($meta_t_path) : '';

        // Build image entry
        $export_data['images'][] = [
          'id' => $image_id,
          'filename' => $image->post_title,
          'actual_filename' => $actual_filename,
          'thumb_filename' => $thumb_filename,
          'metadata' => $metadata,
          'album_ids' => $album_ids,
          'people_ids' => $people_ids
        ];
      }

      wp_send_json_success($export_data);
    } catch (Throwable $e) {
      /* translators: %s is the exception error message when export fails */
      wp_send_json_error(['message' => sprintf(__('Export failed: %s', 'heirloom-gallery'), $e->getMessage())], 500);
    }
  }

  /**
   * AJAX: Get debug status and system diagnostics
   * 
   * Reports on:
   * - Filesystem structure (directories accessible/writable)
   * - File counts (inbox, originals, thumbnails)
   * - Database integrity (attachment count, heirloom images)
   * - Recent attachment samples for verification
   * 
   * Useful for troubleshooting import issues, file permission problems,
   * and database inconsistencies
   * 
   * @return void Outputs JSON response with diagnostic data
   */
  public static function ajax_debug_status() {
    HEIRGAPR_Auth::verify_ajax_request('heirgapr_debug_status');
    
    // Check permission: only admin/editor can access debug status
    if (!HEIRGAPR_Auth::user_can('can_manage_photos')) {
      wp_send_json_error(['message' => __('Permission denied', 'heirloom-gallery')], 403);
    }

    global $wpdb;
    
    // Check file system directories
    $priv_root = HEIRGAPR_Core::priv_root_abs();
    $inbox = HEIRGAPR_Core::inbox_abs();
    $originals = HEIRGAPR_Core::originals_abs();
    $thumbs = HEIRGAPR_Core::thumbs_abs();
    
    // Count files in each directory
    $inbox_files = [];
    $originals_files = [];
    $thumbs_files = [];
    
    if (is_dir($inbox)) {
      $inbox_files = @array_diff(scandir($inbox), ['.', '..']);
    }
    if (is_dir($originals)) {
      $originals_files = @array_diff(scandir($originals), ['.', '..']);
    }
    if (is_dir($thumbs)) {
      $thumbs_files = @array_diff(scandir($thumbs), ['.', '..']);
    }
    
    // Count gallery images in database (non-deleted)
    $heirloom_count = $wpdb->get_var($wpdb->prepare("
      SELECT COUNT(DISTINCT p.ID)
      FROM {$wpdb->posts} p
      WHERE p.post_type = %s
        AND p.post_status = %s
        AND NOT EXISTS (
          SELECT 1 FROM {$wpdb->postmeta} pm
          WHERE pm.post_id = p.ID
            AND pm.meta_key = %s
            AND pm.meta_value = '1'
        )
    ", 'heirloom_image', 'publish', HEIRGAPR_Core::META_DEL));
    
    // Get count of soft-deleted images
    $deleted_count = $wpdb->get_var($wpdb->prepare("
      SELECT COUNT(DISTINCT p.ID)
      FROM {$wpdb->posts} p
      WHERE p.post_type = %s
        AND p.post_status = %s
        AND EXISTS (
          SELECT 1 FROM {$wpdb->postmeta} pm
          WHERE pm.post_id = p.ID
            AND pm.meta_key = %s
            AND pm.meta_value = '1'
        )
    ", 'heirloom_image', 'publish', HEIRGAPR_Core::META_DEL));
    
    // Get sample of recent gallery images
    $recent = $wpdb->get_results($wpdb->prepare("
      SELECT p.ID, p.post_title,
        (SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = p.ID AND meta_key = %s LIMIT 1) as orig_file,
        (SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = p.ID AND meta_key = %s LIMIT 1) as thumb_file
      FROM {$wpdb->posts} p
      WHERE p.post_type = %s
        AND p.post_status = %s
        AND NOT EXISTS (
          SELECT 1 FROM {$wpdb->postmeta} pm
          WHERE pm.post_id = p.ID
            AND pm.meta_key = %s
            AND pm.meta_value = '1'
        )
      ORDER BY p.ID DESC
      LIMIT 5
    ", HEIRGAPR_Core::META_O, 'heirloom_image', 'publish', HEIRGAPR_Core::META_DEL));
    
    // Check WordPress version and PHP version
    global $wp_version;
    
    wp_send_json_success([
      'system' => [
        'wp_version' => $wp_version,
        'php_version' => phpversion(),
        'plugin_version' => '0.3.8'
      ],
      'file_system' => [
        'private_root' => $priv_root,
        'private_root_exists' => is_dir($priv_root),
        'private_root_writable' => wp_is_writable($priv_root),
        'inbox_path' => $inbox,
        'inbox_exists' => is_dir($inbox),
        'inbox_writable' => wp_is_writable($inbox),
        'inbox_file_count' => count($inbox_files),
        'inbox_sample_files' => array_slice($inbox_files, 0, 10),
        'originals_path' => $originals,
        'originals_exists' => is_dir($originals),
        'originals_writable' => wp_is_writable($originals),
        'originals_file_count' => count($originals_files),
        'originals_sample_files' => array_slice($originals_files, 0, 10),
        'thumbs_path' => $thumbs,
        'thumbs_exists' => is_dir($thumbs),
        'thumbs_writable' => wp_is_writable($thumbs),
        'thumbs_file_count' => count($thumbs_files),
        'thumbs_sample_files' => array_slice($thumbs_files, 0, 10),
      ],
      'database' => [
        'total_heirloom_images' => (int)$heirloom_count,
        'soft_deleted_images' => (int)$deleted_count,
        'total_with_deleted' => (int)($heirloom_count + $deleted_count),
        'recent_sample' => $recent
      ]
    ]);
  }
}
