<?php
/**
 * HEIRGAPR_Database - All database queries and data retrieval
 * 
 * Organized by entity/domain:
 * - Albums (get, add, delete, rename)
 * - People (get, add, delete, edit, tagging)
 * - Images (get gallery, search, counts)
 * - Locations (get, validate)
 * - Years/Dates (get, counts)
 * - Deletion tracking (restore, permanently delete)
 * - Stats/Debug (counts, diagnostics)
 * 
 * Dependencies: HEIRGAPR_Core (for constants)
 * Used by: heirgapr_AJAX handlers, display code
 */

if (!defined('ABSPATH')) exit;

class HEIRGAPR_Database {

  /**
   * Get locations with optional search
   * @param string $search Search term
   * @param int $limit Max results
   * @return array Array of location strings
   */
  public static function get_locations($search = '', $limit = 20) {
    $search = sanitize_text_field($search);
    
    global $wpdb;
    $locations = $wpdb->get_col($wpdb->prepare("
      SELECT DISTINCT meta_value
      FROM {$wpdb->postmeta}
      WHERE meta_key = %s 
        AND meta_value != ''
        AND meta_value LIKE %s
      ORDER BY meta_value ASC
      LIMIT %d
    ", HEIRGAPR_Core::META_LOC, '%' . $wpdb->esc_like($search) . '%', $limit));
    
    return $locations ?: [];
  }

  // ========== YEARS & DATES: Now use CPT versions below ==========

  // ========== DELETION & RECOVERY ==========
  // ========== COUNTS FOR DASHBOARD ==========

  /**
   * Count total images (non-deleted)
   * @return int
   */
  public static function count_images() {
    global $wpdb;
    
    // DEBUG: First check total heirloom_image posts
    $total = $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'heirloom_image'");
    
    return (int)$wpdb->get_var(
      $wpdb->prepare(
        "SELECT COUNT(DISTINCT p.ID)
         FROM {$wpdb->posts} p
         WHERE p.post_type = %s
         AND p.post_status = %s
         AND NOT EXISTS (
           SELECT 1 FROM {$wpdb->postmeta} 
           WHERE post_id = p.ID 
           AND meta_key = %s 
           AND meta_value = %s
         )",
        'heirloom_image',
        'publish',
        'heirgapr_is_deleted',
        '1'
      )
    );
  }

  /**
   * Count total albums
   * @return int
   */
  public static function count_albums() {
    $albums = self::get_albums_cpt(false);
    return count($albums);
  }

  /**
   * Count total people
   * @return int
   */
  public static function count_people() {
    $people = self::get_people_cpt(false);
    return count($people);
  }

  /**
   * Count soft-deleted images
   * @return int Count of deleted images
   */
  public static function count_deleted() {
    global $wpdb;
    
    return (int)$wpdb->get_var(
      $wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->postmeta} pm 
         INNER JOIN {$wpdb->posts} p ON pm.post_id = p.ID 
         WHERE pm.meta_key = %s AND pm.meta_value = '1'
         AND p.post_type = 'attachment'",
        HEIRGAPR_Core::META_DEL
      )
    );
  }

  /**
   * Get list of soft-deleted images
   * @return array Array of post IDs
   */
  public static function get_deleted_images() {
    global $wpdb;
    
    $rows = $wpdb->get_col($wpdb->prepare("
      SELECT pm.post_id
      FROM {$wpdb->postmeta} pm
      WHERE pm.meta_key = %s AND pm.meta_value = '1'
      ORDER BY pm.post_id DESC
      LIMIT 1000
    ", HEIRGAPR_Core::META_DEL));
    
    return $rows ?: [];
  }

  /**
   * Get expired deletion entries (deleted > 30 days ago)
   * @return array Array of deletion tracking records
   */
  public static function get_expired_deletions() {
    global $wpdb;
    
    $deletion_tracking_table = $wpdb->prefix . 'heirloom_deletion_tracking';
    $expiry_date = gmdate('Y-m-d H:i:s', strtotime('-' . HEIRGAPR_Core::DELETION_GRACE_PERIOD_DAYS . ' days'));
    
    return $wpdb->get_results($wpdb->prepare(
      "SELECT id, post_id FROM $deletion_tracking_table 
       WHERE deleted_at < %s
       ORDER BY deleted_at ASC
       LIMIT 100",
      $expiry_date
    ));
  }

  /**
   * Mark image as deleted in tracking table
   * @param int $image_id Post ID
   * @return bool Success
   */
  public static function track_deletion($image_id) {
    global $wpdb;
    $deletion_tracking_table = $wpdb->prefix . 'heirloom_deletion_tracking';
    
    $result = $wpdb->insert(
      $deletion_tracking_table,
      ['post_id' => (int)$image_id],
      ['%d']
    );
    
    return (bool)$result;
  }

  /**
   * Remove deletion tracking entry
   * @param int $image_id Post ID
   * @return bool Success
   */
  public static function untrack_deletion($image_id) {
    global $wpdb;
    $deletion_tracking_table = $wpdb->prefix . 'heirloom_deletion_tracking';
    
    $result = $wpdb->delete(
      $deletion_tracking_table,
      ['post_id' => (int)$image_id],
      ['%d']
    );
    
    return (bool)$result;
  }

  /**
   * Clear deletion tracking entries (for cleanups)
   * @param array $image_ids Array of post IDs to remove tracking for
   * @return int Rows affected
   */
  public static function clear_deletion_tracking($image_ids) {
    if (empty($image_ids)) return 0;
    
    global $wpdb;
    $deletion_tracking_table = $wpdb->prefix . 'heirloom_deletion_tracking';
    
    $placeholders = implode(',', array_fill(0, count($image_ids), '%d'));
    return $wpdb->query($wpdb->prepare(
      "DELETE FROM $deletion_tracking_table WHERE post_id IN ($placeholders)",
      ...$image_ids
    )) ?: 0;
  }

  // ========== STATS & DEBUG ==========

  /**
   * Get system diagnostics
   * @return array File system and database stats
   */
  public static function get_debug_status() {
    global $wpdb;
    
    $priv_root = HEIRGAPR_Core::priv_root_abs_check_only();
    $inbox = HEIRGAPR_Core::inbox_abs();
    $originals = HEIRGAPR_Core::originals_abs();
    $thumbs = HEIRGAPR_Core::thumbs_abs();
    
    $inbox_files = is_dir($inbox) ? @array_diff(scandir($inbox), ['.', '..']) : [];
    $originals_files = is_dir($originals) ? @array_diff(scandir($originals), ['.', '..']) : [];
    $thumbs_files = is_dir($thumbs) ? @array_diff(scandir($thumbs), ['.', '..']) : [];
    
    $attachment_count = $wpdb->get_var("
      SELECT COUNT(ID)
      FROM {$wpdb->posts}
      WHERE post_type = 'attachment'
    ");
    
    $heirloom_count = $wpdb->get_var($wpdb->prepare("
      SELECT COUNT(DISTINCT pm.post_id)
      FROM {$wpdb->postmeta} pm
      WHERE pm.meta_key = %s
    ", HEIRGAPR_Core::META_O));
    
    $recent_attachments = $wpdb->get_results($wpdb->prepare("
      SELECT p.ID, p.post_title,
        (SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = p.ID AND meta_key = %s LIMIT 1) as orig_file,
        (SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = p.ID AND meta_key = %s LIMIT 1) as thumb_file
      FROM {$wpdb->posts} p
      WHERE p.post_type = 'attachment'
      ORDER BY p.ID DESC
      LIMIT 5
    ", HEIRGAPR_Core::META_O));
    
    return [
      'file_system' => [
        'private_root' => $priv_root,
        'private_root_exists' => is_dir($priv_root),
        'inbox_path' => $inbox,
        'inbox_exists' => is_dir($inbox),
        'inbox_file_count' => count($inbox_files),
        'inbox_files' => array_slice($inbox_files, 0, 20),
        'originals_path' => $originals,
        'originals_exists' => is_dir($originals),
        'originals_file_count' => count($originals_files),
        'originals_files' => array_slice($originals_files, 0, 20),
        'thumbs_path' => $thumbs,
        'thumbs_exists' => is_dir($thumbs),
        'thumbs_file_count' => count($thumbs_files),
        'thumbs_files' => array_slice($thumbs_files, 0, 20),
      ],
      'database' => [
        'total_attachments' => $attachment_count,
        'heirloom_attachments' => $heirloom_count,
        'recent_sample' => $recent_attachments
      ]
    ];
  }

  /**
  /**
   * Check if image exists and is not deleted
   * @param int $image_id Post ID
   * @return bool True if image exists and is active
   */
  public static function image_exists($image_id) {
    $post = get_post((int)$image_id);
    
    if (!$post) {
      return false;
    }
    
    if (get_post_meta($image_id, HEIRGAPR_Core::META_DEL, true)) {
      return false;
    }
    
    return true;
  }

  /**
   * Get all gallery images for export (no soft-deleted)
   * @return array Array of image post objects
   */
  public static function get_all_heirloom_images() {
    global $wpdb;
    
    $images_query = $wpdb->prepare(
      "SELECT p.ID, p.post_title FROM {$wpdb->posts} p WHERE p.post_type = %s AND p.post_status = 'inherit' ORDER BY p.ID ASC",
      'heirloom_image'
    );
    
    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Already prepared via $wpdb->prepare()
    return $wpdb->get_results($images_query) ?: [];
  }

  // ========== NEW CPT-BASED FUNCTIONS (Phase 2B) ==========
  // These parallel the taxonomy versions but use CPTs + junction tables

  /**
   * Get all albums using CPT (replaces get_albums for new architecture)
   * @return array Array of album objects with: id, name, count
   */
  public static function get_albums_cpt($show_deleted = false) {
    global $wpdb;
    
    // Get all heirloom_album CPT posts
    $albums = get_posts([
      'post_type' => 'heirloom_album',
      'posts_per_page' => -1,
      'orderby' => 'title',
      'order' => 'ASC',
    ]);
    
    if (empty($albums)) {
      return [];
    }
    
    // Count images in each album from junction table
    $deleted_condition = $show_deleted 
      ? "AND pm.meta_value = '1'"
      : "AND (pm.meta_value IS NULL OR pm.meta_value != '1')";
    
    $result = [];
    $junction_table = $wpdb->prefix . 'heirloom_album_images';
    
    foreach ($albums as $album) {
      // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $deleted_condition is internal business logic (not user-controlled) and HEIRGAPR_Core::META_DEL is a predefined constant
      $sql = $wpdb->prepare(
        "SELECT COUNT(*) FROM $junction_table hai
         INNER JOIN {$wpdb->posts} p ON hai.image_id = p.ID
         LEFT JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id AND pm.meta_key = %s
         WHERE hai.album_id = %d
         AND p.post_type = 'heirloom_image'
         AND p.post_status = 'publish'
         {$deleted_condition}",
        HEIRGAPR_Core::META_DEL,
        $album->ID
      );
      
      // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Prepared via $wpdb->prepare() with internal business logic
      $count = $wpdb->get_var($sql);
      
      // Get album metadata (cover image, description, etc.)
      $metadata = self::get_album_metadata($album->ID);
      
      $result[] = [
        'id' => (int)$album->ID,
        'name' => $album->post_title,
        'count' => (int)$count,
        'cover_image_url' => $metadata['cover_image_url'],
        'cover_image_id' => $metadata['cover_image_id'],
        'description' => $metadata['description'],
        'is_unorganized' => self::is_unorganized_album($album->ID),
      ];
    }
    
    // Sort by count descending
    usort($result, function($a, $b) {
      return $b['count'] - $a['count'];
    });
    
    return $result;
  }

  /**
   * Get all people using CPT (replaces get_people for new architecture)
   * @return array Array of people objects with: id, name, count
   */
  public static function get_people_cpt($show_deleted = false) {
    global $wpdb;
    
    // Get all heirloom_person CPT posts
    $people = get_posts([
      'post_type' => 'heirloom_person',
      'posts_per_page' => -1,
      'orderby' => 'title',
      'order' => 'ASC',
    ]);
    
    if (empty($people)) {
      return [];
    }
    
    // Count images for each person from junction table
    $deleted_condition = $show_deleted 
      ? "AND pm.meta_value = '1'"
      : "AND (pm.meta_value IS NULL OR pm.meta_value != '1')";
    
    $result = [];
    $junction_table = $wpdb->prefix . 'heirloom_person_images';
    
    foreach ($people as $person) {
      // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $deleted_condition is internal business logic (not user-controlled) and HEIRGAPR_Core::META_DEL is a predefined constant
      $sql = $wpdb->prepare(
        "SELECT COUNT(*) FROM $junction_table hpi
         INNER JOIN {$wpdb->posts} p ON hpi.image_id = p.ID
         LEFT JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id AND pm.meta_key = %s
         WHERE hpi.person_id = %d
         AND p.post_type = 'heirloom_image'
         AND p.post_status = 'publish'
         {$deleted_condition}",
        HEIRGAPR_Core::META_DEL,
        $person->ID
      );
      
      // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Prepared via $wpdb->prepare() with internal business logic
      $count = $wpdb->get_var($sql);
      
      // Get person metadata
      $first_name = get_post_meta($person->ID, 'heirgapr_first_name', true) ?: '';
      $last_name = get_post_meta($person->ID, 'heirgapr_last_name', true) ?: '';
      
      // Build avatar URL from image ID
      $avatar_url = '';
      $avatar_image_id = get_post_meta($person->ID, 'heirgapr_person_avatar_image_id', true);
      if (!empty($avatar_image_id)) {
        $thumb_hash = get_post_meta($avatar_image_id, HEIRGAPR_Core::META_THUMB_HASH, true);
        if ($thumb_hash) {
          $uploads_dir = wp_upload_dir();
          $avatar_url = $uploads_dir['baseurl'] . '/heirloom-gallery/gallery-thumbs/' . $thumb_hash . '.jpg';
        }
      }
      
      $result[] = [
        'id' => (int)$person->ID,
        'name' => $person->post_title,
        'count' => (int)$count,
        'first_name' => $first_name,
        'last_name' => $last_name,
        'avatar_url' => $avatar_url
      ];
    }
    
    // Sort by count descending
    usort($result, function($a, $b) {
      return $b['count'] - $a['count'];
    });
    
    return $result;
  }

  /**
   * Get albums for a specific image using CPT
   * @param int $image_id Attachment post ID
   * @return array Array of album IDs this image belongs to
   */
  public static function get_albums_for_image_cpt($image_id) {
    global $wpdb;
    $junction_table = $wpdb->prefix . 'heirloom_album_images';
    
    $album_ids = $wpdb->get_col($wpdb->prepare(
      "SELECT album_id FROM $junction_table 
       WHERE image_id = %d
       ORDER BY created_at DESC",
      (int)$image_id
    ));
    
    return array_map('intval', $album_ids ?: []);
  }

  /**
   * Get people tagged on a specific image using CPT
   * @param int $image_id Attachment post ID
   * @return array Array of person IDs tagged in this image
   */
  public static function get_people_for_image_cpt($image_id) {
    global $wpdb;
    $junction_table = $wpdb->prefix . 'heirloom_person_images';
    
    $person_ids = $wpdb->get_col($wpdb->prepare(
      "SELECT person_id FROM $junction_table 
       WHERE image_id = %d
       ORDER BY created_at DESC",
      (int)$image_id
    ));
    
    return array_map('intval', $person_ids ?: []);
  }

  /**
   * Get album names for a specific image using CPT
   * @param int $image_id Attachment post ID
   * @return array Array of album names
   */
  public static function get_album_names_for_image_cpt($image_id) {
    global $wpdb;
    $junction_table = $wpdb->prefix . 'heirloom_album_images';
    $postmeta_table = $wpdb->prefix . 'postmeta';
    
    $names = $wpdb->get_col($wpdb->prepare(
      "SELECT p.post_title FROM $junction_table hai
       INNER JOIN {$wpdb->posts} p ON hai.album_id = p.ID
       LEFT JOIN $postmeta_table pm ON p.ID = pm.post_id 
         AND pm.meta_key = %s
       WHERE hai.image_id = %d 
       AND p.post_type = 'heirloom_album' 
       AND p.post_status = 'publish'
       AND (pm.meta_value IS NULL OR pm.meta_value != '1')
       ORDER BY hai.created_at DESC",
      HEIRGAPR_Core::META_ALBUM_IS_UNORGANIZED,
      (int)$image_id
    ));
    
    return $names ?: [];
  }

  /**
   * Get person names for a specific image using CPT
   * @param int $image_id Attachment post ID
   * @return array Array of person names
   */
  public static function get_person_names_for_image_cpt($image_id) {
    global $wpdb;
    $junction_table = $wpdb->prefix . 'heirloom_person_images';
    
    $names = $wpdb->get_col($wpdb->prepare(
      "SELECT p.post_title FROM $junction_table hpi
       INNER JOIN {$wpdb->posts} p ON hpi.person_id = p.ID
       WHERE hpi.image_id = %d AND p.post_type = 'heirloom_person' AND p.post_status = 'publish'
       ORDER BY hpi.created_at DESC",
      (int)$image_id
    ));
    
    return $names ?: [];
  }

  /**
   * Get images in an album using CPT
   * @param int $album_id Album CPT post ID
   * @param string $orderby SQL orderby clause
   * @return array Array of image post IDs
   */
  public static function get_images_for_album_cpt($album_id, $orderby = 'date') {
    global $wpdb;
    $junction_table = $wpdb->prefix . 'heirloom_album_images';
    
    $order_clause = 'p.post_date DESC'; // default
    if ($orderby === 'title') {
      $order_clause = 'p.post_title ASC';
    } elseif ($orderby === 'random') {
      $order_clause = 'RAND()';
    }
    
    $image_ids = $wpdb->get_col($wpdb->prepare(
      "SELECT p.ID FROM {$wpdb->posts} p
       INNER JOIN $junction_table hai ON p.ID = hai.image_id
       WHERE hai.album_id = %d
       AND p.post_type = 'heirloom_image'
       AND p.post_status = 'publish'
       ORDER BY $order_clause",
      (int)$album_id
    ));
    
    return array_map('intval', $image_ids ?: []);
  }

  /**
   * Get images tagged with a person using CPT
   * @param int $person_id Person CPT post ID
   * @param string $orderby SQL orderby clause
   * @return array Array of image post IDs
   */
  public static function get_images_for_person_cpt($person_id, $orderby = 'date') {
    global $wpdb;
    $junction_table = $wpdb->prefix . 'heirloom_person_images';
    
    $order_clause = 'p.post_date DESC'; // default
    if ($orderby === 'title') {
      $order_clause = 'p.post_title ASC';
    } elseif ($orderby === 'random') {
      $order_clause = 'RAND()';
    }
    
    $image_ids = $wpdb->get_col($wpdb->prepare(
      "SELECT p.ID FROM {$wpdb->posts} p
       INNER JOIN $junction_table hpi ON p.ID = hpi.image_id
       WHERE hpi.person_id = %d
       AND p.post_type = 'heirloom_image'
       AND p.post_status = 'publish'
       ORDER BY $order_clause",
      (int)$person_id
    ));
    
    return array_map('intval', $image_ids ?: []);
  }

  /**
   * Tag an image to an album (adds entry to junction table)
   * @param int $image_id Attachment post ID
   * @param int $album_id Album CPT post ID
   * @return bool Success
   */
  public static function tag_image_to_album_cpt($image_id, $album_id) {
    global $wpdb;
    $junction_table = $wpdb->prefix . 'heirloom_album_images';
    
    // Check if already tagged
    $exists = $wpdb->get_var($wpdb->prepare(
      "SELECT id FROM $junction_table WHERE image_id = %d AND album_id = %d",
      (int)$image_id,
      (int)$album_id
    ));
    
    if ($exists) {
      return true; // Already tagged
    }
    
    $result = $wpdb->insert(
      $junction_table,
      [
        'image_id' => (int)$image_id,
        'album_id' => (int)$album_id,
      ],
      ['%d', '%d']
    );
    
    return (bool)$result;
  }

  /**
   * Tag image to album and auto-sync to collection uploads albums
   * This wraps tag_image_to_album_cpt() and adds automatic collection linking
   * @param int $image_id Attachment post ID
   * @param int $album_id Album CPT post ID
   * @return bool Success
   */
  public static function tag_image_to_album_and_collections($image_id, $album_id) {
    // Tag image to the album
    // Images in regular albums should NOT also be in unorganized albums
    return self::tag_image_to_album_cpt($image_id, $album_id);
  }

  /**
   * Get all collection IDs that contain a given album
   * @param int $album_id Album CPT post ID
   * @return array Array of collection IDs
   */
  public static function get_collection_ids_for_album($album_id) {
    global $wpdb;
    
    $album_id = (int)$album_id;
    $table = $wpdb->prefix . 'heirloom_collection_albums';
    
    $collection_ids = $wpdb->get_col($wpdb->prepare(
      "SELECT collection_id FROM $table WHERE album_id = %d ORDER BY collection_id ASC",
      $album_id
    ));
    
    return array_map('intval', $collection_ids);
  }

  /**
   * Tag image to collection uploads albums
   * Ensures image is linked to all collections containing the album
   * @param int $image_id Attachment post ID
   * @param array $collection_ids Array of collection IDs
   * @return bool Success
   */
  public static function tag_image_to_unorganized_albums($image_id, $collection_ids = []) {
    $image_id = (int)$image_id;
    $collection_ids = array_filter(array_map('intval', (array)$collection_ids));

    if (empty($collection_ids)) {
      return true; // Nothing to do
    }

    $success = true;
    foreach ($collection_ids as $collection_id) {
      $unorganized_album = self::get_unorganized_album($collection_id);
      if ($unorganized_album) {
        // Tag to the collection's unorganized album (duplicate check is built in)
        if (!self::tag_image_to_album_cpt($image_id, $unorganized_album->ID)) {
          $success = false;
        }
      }
    }

    return $success;
  }

  /**
   * Remove image from album (removes from junction table)
   * @param int $image_id Attachment post ID
   * @param int $album_id Album CPT post ID
   * @return bool Success
   */
  public static function untag_image_from_album_cpt($image_id, $album_id) {
    global $wpdb;
    $junction_table = $wpdb->prefix . 'heirloom_album_images';
    
    $result = $wpdb->delete(
      $junction_table,
      [
        'image_id' => (int)$image_id,
        'album_id' => (int)$album_id,
      ],
      ['%d', '%d']
    );
    
    return (bool)$result;
  }

  /**
   * Tag an image to a person (adds entry to junction table)
   * @param int $image_id Attachment post ID
   * @param int $person_id Person CPT post ID
   * @return bool Success
   */
  public static function tag_image_to_person_cpt($image_id, $person_id) {
    global $wpdb;
    $junction_table = $wpdb->prefix . 'heirloom_person_images';
    
    // Check if already tagged
    $exists = $wpdb->get_var($wpdb->prepare(
      "SELECT id FROM $junction_table WHERE image_id = %d AND person_id = %d",
      (int)$image_id,
      (int)$person_id
    ));
    
    if ($exists) {
      return true; // Already tagged
    }
    
    $result = $wpdb->insert(
      $junction_table,
      [
        'image_id' => (int)$image_id,
        'person_id' => (int)$person_id,
      ],
      ['%d', '%d']
    );
    
    return (bool)$result;
  }

  /**
   * Remove person tag from image (removes from junction table)
   * @param int $image_id Attachment post ID
   * @param int $person_id Person CPT post ID
   * @return bool Success
   */
  public static function untag_image_from_person_cpt($image_id, $person_id) {
    global $wpdb;
    $junction_table = $wpdb->prefix . 'heirloom_person_images';
    
    $result = $wpdb->delete(
      $junction_table,
      [
        'image_id' => (int)$image_id,
        'person_id' => (int)$person_id,
      ],
      ['%d', '%d']
    );
    
    return (bool)$result;
  }

  /**
   * Count albums using CPT
   * @return int Number of albums
   */
  public static function count_albums_cpt() {
    HEIRGAPR_Logger::log('[Database] count_albums_cpt called');
    try {
      global $wpdb;
      $count = $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s AND post_status = %s",
        'heirloom_album',
        'publish'
      ));
      $count = (int)$count;
      HEIRGAPR_Logger::log('[Database] count_albums_cpt returning: ' . $count);
      return $count;
    } catch (Exception $e) {
      HEIRGAPR_Logger::log('[Database] count_albums_cpt EXCEPTION: ' . $e->getMessage(), 'error');
      return 0;
    }
  }

  /**
   * Count people using CPT
   * @return int Number of people
   */
  public static function count_people_cpt() {
    HEIRGAPR_Logger::log('[Database] count_people_cpt called');
    try {
      global $wpdb;
      $count = $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s AND post_status = %s",
        'heirloom_person',
        'publish'
      ));
      $count = (int)$count;
      HEIRGAPR_Logger::log('[Database] count_people_cpt returning: ' . $count);
      return $count;
    } catch (Exception $e) {
      HEIRGAPR_Logger::log('[Database] count_people_cpt EXCEPTION: ' . $e->getMessage(), 'error');
      return 0;
    }
  }

  /**
   * Get count of images in album using CPT
   * @param int $album_id Album CPT post ID
   * @return int Image count
   */
  public static function get_album_image_count_cpt($album_id) {
    global $wpdb;
    $junction_table = $wpdb->prefix . 'heirloom_album_images';
    
    return (int)$wpdb->get_var($wpdb->prepare(
      "SELECT COUNT(*) FROM $junction_table WHERE album_id = %d",
      (int)$album_id
    ));
  }

  /**
   * Get count of images tagged with person using CPT
   * @param int $person_id Person CPT post ID
   * @return int Image count
   */
  public static function get_person_image_count_cpt($person_id) {
    global $wpdb;
    $junction_table = $wpdb->prefix . 'heirloom_person_images';
    
    return (int)$wpdb->get_var($wpdb->prepare(
      "SELECT COUNT(*) FROM $junction_table WHERE person_id = %d",
      (int)$person_id
    ));
  }

  /**
   * Get distinct years from all images using CPT
   * @param bool $show_deleted Include soft-deleted images
   * @return array Array of year strings ordered by year DESC
   */
  public static function get_years_cpt($show_deleted = false) {
    global $wpdb;
    
    // Extract constants to variables for proper parameterization
    $meta_del_key = HEIRGAPR_Core::META_DEL;
    $meta_year_key = HEIRGAPR_Core::META_YEAR;
    
    // Build deleted condition and parameters based on flag
    if ($show_deleted) {
      $query = $wpdb->prepare(
        "SELECT DISTINCT pm_year.meta_value as year
         FROM {$wpdb->posts} p
         LEFT JOIN {$wpdb->postmeta} pm_deleted ON p.ID = pm_deleted.post_id AND pm_deleted.meta_key = %s
         LEFT JOIN {$wpdb->postmeta} pm_year ON p.ID = pm_year.post_id AND pm_year.meta_key = %s
         WHERE p.post_type IN ('attachment', 'heirloom_image')
         AND pm_year.meta_value IS NOT NULL
         AND (pm_deleted.meta_value = %s OR pm_deleted.meta_value IS NULL)
         ORDER BY CAST(pm_year.meta_value AS SIGNED) DESC",
        $meta_del_key,
        $meta_year_key,
        '1'
      );
    } else {
      $query = $wpdb->prepare(
        "SELECT DISTINCT pm_year.meta_value as year
         FROM {$wpdb->posts} p
         LEFT JOIN {$wpdb->postmeta} pm_deleted ON p.ID = pm_deleted.post_id AND pm_deleted.meta_key = %s
         LEFT JOIN {$wpdb->postmeta} pm_year ON p.ID = pm_year.post_id AND pm_year.meta_key = %s
         WHERE p.post_type IN ('attachment', 'heirloom_image')
         AND pm_year.meta_value IS NOT NULL
         AND (pm_deleted.meta_value IS NULL OR pm_deleted.meta_value != %s)
         ORDER BY CAST(pm_year.meta_value AS SIGNED) DESC",
        $meta_del_key,
        $meta_year_key,
        '1'
      );
    }
    
    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $query is prepared by $wpdb->prepare() above
    $years = $wpdb->get_col($query);
    
    $years = array_map('strval', $years ?: []);
    
    // Check if any images exist with no date (heirgapr_date_truth IS NULL)
    // Uses EXISTS with LIMIT 1 for efficiency - stops after finding first undated image
    if ($show_deleted) {
      $has_undated = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT EXISTS(
          SELECT 1
          FROM {$wpdb->posts} p
          LEFT JOIN {$wpdb->postmeta} pm_deleted ON p.ID = pm_deleted.post_id AND pm_deleted.meta_key = %s
          LEFT JOIN {$wpdb->postmeta} pm_date_truth ON p.ID = pm_date_truth.post_id AND pm_date_truth.meta_key = 'heirgapr_date_truth'
          WHERE p.post_type IN ('attachment', 'heirloom_image')
          AND pm_date_truth.meta_value IS NULL
          AND (pm_deleted.meta_value = %s OR pm_deleted.meta_value IS NULL)
          LIMIT 1
        )",
        $meta_del_key,
        '1'
      ));
    } else {
      $has_undated = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT EXISTS(
          SELECT 1
          FROM {$wpdb->posts} p
          LEFT JOIN {$wpdb->postmeta} pm_deleted ON p.ID = pm_deleted.post_id AND pm_deleted.meta_key = %s
          LEFT JOIN {$wpdb->postmeta} pm_date_truth ON p.ID = pm_date_truth.post_id AND pm_date_truth.meta_key = 'heirgapr_date_truth'
          WHERE p.post_type IN ('attachment', 'heirloom_image')
          AND pm_date_truth.meta_value IS NULL
          AND (pm_deleted.meta_value IS NULL OR pm_deleted.meta_value != %s)
          LIMIT 1
        )",
        $meta_del_key,
        '1'
      ));
    }
    
    if ($has_undated) {
      $years[] = '-1';
    }
    
    return $years;
  }

  /**
   * Search albums by name using CPT
   * @param string $search Search term
   * @param int $limit Result limit
   * @param int $image_id If provided, returns currently assigned albums too
   * @return array Array of albums with: slug, name, count, is_assigned (if image_id provided)
   */
  public static function search_albums_cpt($search = '', $limit = 50, $image_id = 0) {
    global $wpdb;
    
    // Get CPT posts matching search
    $args = [
      'post_type' => 'heirloom_album',
      'posts_per_page' => $limit,
      'orderby' => 'title',
      'order' => 'ASC',
      's' => $search,
    ];
    
    $albums_posts = get_posts($args);
    
    // Filter by user access if user is restricted
    $user_id = get_current_user_id();
    if (is_user_logged_in() && HEIRGAPR_Auth::is_user_restricted($user_id)) {
      $allowed_collections = HEIRGAPR_Auth::get_user_restrictions($user_id);
      if (!empty($allowed_collections)) {
        // Get album IDs accessible to this user
        $collection_ids = implode(',', array_map('intval', $allowed_collections));
        $accessible_album_ids = $wpdb->get_col(
          "SELECT DISTINCT album_id FROM {$wpdb->prefix}heirloom_collection_albums 
           WHERE collection_id IN ({$collection_ids})"
        );
        
        // Filter albums to only those user can access
        $albums_posts = array_filter($albums_posts, function($album) use ($accessible_album_ids) {
          return in_array($album->ID, $accessible_album_ids);
        });
      } else {
        // Restricted user with no allowed collections - show no albums
        $albums_posts = [];
      }
    }
    
    $albums = [];
    $junction_table = $wpdb->prefix . 'heirloom_album_images';
    
    foreach ($albums_posts as $album) {
      // Skip unorganized albums - they should not be shown in UI
      if (self::is_unorganized_album($album->ID)) {
        continue;
      }

      // Count images in this album
      $count = $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM $junction_table 
         INNER JOIN {$wpdb->posts} p ON {$junction_table}.image_id = p.ID
         LEFT JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id AND pm.meta_key = %s
         WHERE {$junction_table}.album_id = %d
         AND p.post_type = 'attachment'
         AND p.post_status = 'inherit'
         AND (pm.meta_value IS NULL OR pm.meta_value != '1')",
        HEIRGAPR_Core::META_DEL,
        $album->ID
      ));
      
      $is_assigned = false;
      if ($image_id > 0) {
        $is_assigned = (bool)$wpdb->get_var($wpdb->prepare(
          "SELECT COUNT(*) FROM $junction_table WHERE image_id = %d AND album_id = %d",
          (int)$image_id,
          (int)$album->ID
        ));
      }
      
      $albums[] = [
        'slug' => $album->post_name,
        'name' => $album->post_title,
        'count' => (int)$count,
        'is_assigned' => $is_assigned
      ];
    }
    
    return $albums;
  }

  /**
   * Search people by name using CPT
   * @param string $search Search term
   * @param int $limit Result limit
   * @param int $image_id If provided, returns currently assigned people too
   * @return array Array of people with: slug, name, count, is_assigned (if image_id provided)
   */
  public static function search_people_cpt($search = '', $limit = 50, $image_id = 0) {
    global $wpdb;
    
    // Get CPT posts matching search
    $args = [
      'post_type' => 'heirloom_person',
      'posts_per_page' => $limit,
      'orderby' => 'title',
      'order' => 'ASC',
      's' => $search,
    ];
    
    $people_posts = get_posts($args);
    
    $people = [];
    $junction_table = $wpdb->prefix . 'heirloom_person_images';
    
    foreach ($people_posts as $person) {
      // Count images tagged with this person
      $count = $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM $junction_table 
         INNER JOIN {$wpdb->posts} p ON {$junction_table}.image_id = p.ID
         LEFT JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id AND pm.meta_key = %s
         WHERE {$junction_table}.person_id = %d
         AND p.post_type = 'attachment'
         AND p.post_status = 'inherit'
         AND (pm.meta_value IS NULL OR pm.meta_value != '1')",
        HEIRGAPR_Core::META_DEL,
        $person->ID
      ));
      
      $is_assigned = false;
      if ($image_id > 0) {
        $is_assigned = (bool)$wpdb->get_var($wpdb->prepare(
          "SELECT COUNT(*) FROM $junction_table WHERE image_id = %d AND person_id = %d",
          (int)$image_id,
          (int)$person->ID
        ));
      }
      
      $people[] = [
        'slug' => $person->post_name,
        'name' => $person->post_title,
        'count' => (int)$count,
        'is_assigned' => $is_assigned
      ];
    }
    
    return $people;
  }

  /**
   * Get the first image uploaded to an album (for auto-selecting as default cover)
   * @param int $album_id Album CPT post ID
   * @return array|null Image post object or null if no images
   */
  public static function get_first_image_in_album($album_id) {
    global $wpdb;
    $junction_table = $wpdb->prefix . 'heirloom_album_images';
    
    $image_post = $wpdb->get_row($wpdb->prepare(
      "SELECT p.* FROM {$wpdb->posts} p
       INNER JOIN $junction_table hai ON p.ID = hai.image_id
       WHERE hai.album_id = %d
       AND p.post_type = 'attachment'
       AND p.post_status = 'inherit'
       ORDER BY p.post_date ASC
       LIMIT 1",
      (int)$album_id
    ));
    
    return $image_post ?: null;
  }

  /**
   * Get album metadata (description and cover image)
   * @param int $album_id Album CPT post ID
   * @return array Array with: description, cover_image_id, cover_image_url
   */
  public static function get_album_metadata($album_id) {
    $album = get_post($album_id);
    
    if (!$album || $album->post_type !== 'heirloom_album') {
      return null;
    }
    
    $description = get_post_meta($album_id, 'heirgapr_album_description', true) ?: '';
    $cover_image_id = (int)(get_post_meta($album_id, 'heirgapr_album_cover_image_id', true) ?: 0);
    
    // If no cover set, auto-select first image
    if (!$cover_image_id) {
      $first_image = self::get_first_image_in_album($album_id);
      if ($first_image) {
        $cover_image_id = (int)$first_image->ID;
      }
    }
    
    $cover_image_url = '';
    if ($cover_image_id) {
      // CRITICAL: Verify the cover image has actual file metadata before using it
      // If the image post exists but has no file metadata, don't try to serve it (404s)
      $thumb_hash = get_post_meta($cover_image_id, HEIRGAPR_Core::META_THUMB_HASH, true);
      if (!empty($thumb_hash)) {
        // Use direct file URL for thumbnail (same as gallery page - proven to work)
        $uploads_dir = wp_upload_dir();
        $cover_image_url = $uploads_dir['baseurl'] . '/heirloom-gallery/gallery-thumbs/' . $thumb_hash . '.jpg';
      } else {
        // Cover image doesn't have file metadata, don't use it
        $cover_image_id = 0;
      }
    }
    
    return [
      'description' => $description,
      'cover_image_id' => $cover_image_id,
      'cover_image_url' => $cover_image_url
    ];
  }

  /**
   * Update album metadata
   * @param int $album_id Album CPT post ID
   * @param string $description Album description
   * @param int $cover_image_id Cover image attachment ID
   * @return bool Success
   */
  public static function update_album_metadata($album_id, $description = '', $cover_image_id = 0) {
    $album = get_post($album_id);
    
    if (!$album || $album->post_type !== 'heirloom_album') {
      return false;
    }
    
    // Update description
    if ($description !== '') {
      update_post_meta($album_id, 'heirgapr_album_description', sanitize_text_field($description));
    }
    
    // Update cover image (store as ID or empty if clearing)
    $cover_image_id = (int)$cover_image_id;
    if ($cover_image_id > 0) {
      // Verify the image exists and is in this album
      global $wpdb;
      $junction_table = $wpdb->prefix . 'heirloom_album_images';
      $exists = $wpdb->get_var($wpdb->prepare(
        "SELECT id FROM $junction_table WHERE image_id = %d AND album_id = %d",
        $cover_image_id,
        $album_id
      ));
      
      if ($exists) {
        update_post_meta($album_id, 'heirgapr_album_cover_image_id', $cover_image_id);
      }
    } else {
      // Clear cover image
      delete_post_meta($album_id, 'heirgapr_album_cover_image_id');
    }
    
    return true;
  }

  // ========== COLLECTIONS ==========

  /**
   * Get all collections
   * @return array Array of collection objects with album counts
   */
  public static function get_collections() {
    $collections = get_posts([
      'post_type' => 'heirloom_collection',
      'numberposts' => -1,
      'orderby' => 'title',
      'order' => 'ASC',
    ]);

    $result = [];
    foreach ($collections as $collection) {
      $album_ids = self::get_collection_album_ids($collection->ID);
      
      // Filter out unorganized albums (hidden from users)
      $visible_album_ids = array_values(array_filter($album_ids, function($album_id) {
        return !self::is_unorganized_album($album_id);
      }));
      
      $result[] = (object)[
        'ID' => $collection->ID,
        'name' => $collection->post_title,
        'description' => get_post_meta($collection->ID, HEIRGAPR_Core::META_COLLECTION_DESCRIPTION, true),
        'album_ids' => $visible_album_ids, // Return only visible albums
        'album_count' => count($visible_album_ids),
      ];
    }

    return $result;
  }

  /**
   * Get single collection by ID
   * @param int $collection_id Collection CPT post ID
   * @return object|false Collection object or false if not found
   */
  public static function get_collection($collection_id) {
    $collection = get_post($collection_id);
    
    if (!$collection || $collection->post_type !== 'heirloom_collection') {
      return false;
    }

    $album_ids = self::get_collection_album_ids($collection_id);
    
    // Filter out unorganized albums (hidden from users)
    $visible_album_ids = array_values(array_filter($album_ids, function($album_id) {
      return !self::is_unorganized_album($album_id);
    }));
    
    return (object)[
      'ID' => $collection->ID,
      'name' => $collection->post_title,
      'description' => get_post_meta($collection_id, HEIRGAPR_Core::META_COLLECTION_DESCRIPTION, true),
      'album_ids' => $visible_album_ids, // Return only visible albums
      'album_count' => count($visible_album_ids),
    ];
  }

  /**
   * Get collection album IDs using junction table
   * @param int $collection_id Collection CPT post ID
   * @return array Array of album IDs
   */
  public static function get_collection_album_ids($collection_id) {
    global $wpdb;
    
    $table = $wpdb->prefix . 'heirloom_collection_albums';
    $album_ids = $wpdb->get_col($wpdb->prepare(
      "SELECT album_id FROM $table WHERE collection_id = %d ORDER BY album_id ASC",
      $collection_id
    ));
    
    return array_map('intval', $album_ids);
  }

  /**
   * Create or update collection
   * @param int $collection_id Collection post ID (0 for new)
   * @param string $name Collection name
   * @param string $description Collection description
   * @param array $album_ids Array of album IDs to include
   * @return int|WP_Error Collection post ID or WP_Error
   */
  public static function save_collection($collection_id, $name, $description = '', $album_ids = []) {
    $name = sanitize_text_field($name);
    $description = sanitize_textarea_field($description);
    $album_ids = array_filter(array_map('intval', (array)$album_ids));

    $post_data = [
      'post_title' => $name,
      'post_type' => 'heirloom_collection',
      'post_status' => 'publish',
    ];

    if ($collection_id > 0) {
      $post_data['ID'] = $collection_id;
      $result = wp_update_post($post_data);
      $is_new = false;
    } else {
      $result = wp_insert_post($post_data);
      $is_new = true;
    }

    if (is_wp_error($result)) {
      return $result;
    }

    // Update metadata
    update_post_meta($result, HEIRGAPR_Core::META_COLLECTION_DESCRIPTION, $description);

    // Update junction table entries for albums
    if (!self::set_collection_albums($result, $album_ids)) {
      return new WP_Error('collection_albums_update_failed', __('Failed to update collection albums', 'heirloom-gallery'));
    }

    // Create default "Unorganized Photos" album for new collections
    if ($is_new) {
      self::create_unorganized_album($result, $name);
    } else {
      // Ensure unorganized album title includes collection ID
      $unorganized_album = self::get_unorganized_album($result);
      $expected_title = 'Unorganized Photos - ' . $result;
      if ($unorganized_album && $unorganized_album->post_title !== $expected_title) {
        wp_update_post([
          'ID' => $unorganized_album->ID,
          'post_title' => $expected_title,
        ]);
      }
    }

    return $result;
  }

  /**
   * Set albums for a collection (updates junction table)
   * @param int $collection_id Collection post ID
   * @param array $album_ids Array of album IDs
   * @return bool Success
   */
  public static function set_collection_albums($collection_id, $album_ids = []) {
    global $wpdb;
    
    $collection_id = (int)$collection_id;
    $album_ids = array_filter(array_map('intval', (array)$album_ids));
    
    $table = $wpdb->prefix . 'heirloom_collection_albums';

    $unorganized_album_ids = array_values(array_filter(self::get_collection_album_ids($collection_id), function($album_id) {
      return self::is_unorganized_album($album_id);
    }));

    if ($unorganized_album_ids) {
      $placeholders = implode(', ', array_fill(0, count($unorganized_album_ids), '%d'));
      // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name and placeholders are generated internally.
      $deleted = $wpdb->query($wpdb->prepare(
        "DELETE FROM $table WHERE collection_id = %d AND album_id NOT IN ($placeholders)",
        array_merge([$collection_id], $unorganized_album_ids)
      ));
    } else {
      $deleted = $wpdb->delete($table, ['collection_id' => $collection_id], ['%d']);
    }

    if ($deleted === false) {
      return false;
    }

    // Insert new relationships
    foreach (array_unique($album_ids) as $album_id) {
      if (in_array($album_id, $unorganized_album_ids, true)) {
        continue;
      }
      if ($wpdb->insert(
        $table,
        [
          'collection_id' => $collection_id,
          'album_id' => $album_id,
        ],
        ['%d', '%d']
      ) === false) {
        return false;
      }
    }
    
    return true;
  }

  /**
   * Delete collection
   * @param int $collection_id Collection CPT post ID
   * @return bool Success
   */
  public static function delete_collection($collection_id) {
    $collection = get_post($collection_id);
    
    if (!$collection || $collection->post_type !== 'heirloom_collection') {
      return false;
    }

    // Delete associated unorganized album(s)
    // Query by meta flag directly to catch any orphaned albums, even if junction table is inconsistent
    global $wpdb;
    $postmeta_table = $wpdb->postmeta;
    
    $unorganized_album_ids = $wpdb->get_col($wpdb->prepare(
      "SELECT pm.post_id 
       FROM $postmeta_table pm
       WHERE pm.meta_key = %s AND pm.meta_value = '1'
       AND pm.post_id IN (
         SELECT album_id FROM {$wpdb->prefix}heirloom_collection_albums 
         WHERE collection_id = %d
       )",
      HEIRGAPR_Core::META_ALBUM_IS_UNORGANIZED,
      $collection_id
    ));
    
    foreach ($unorganized_album_ids as $album_id) {
      wp_delete_post($album_id, true); // Force delete, don't use trash
    }

    // Delete the collection post
    $collection_deleted = wp_delete_post($collection_id, true) !== false;

    // Clean up collection-album associations (remove this collection's album list)
    if ($collection_deleted) {
      $wpdb->delete($wpdb->prefix . 'heirloom_collection_albums', ['collection_id' => $collection_id]);

      // Clean up user restrictions: remove this collection from any user's restrictions
      // If a user ends up with 0 accessible collections, block them
      require_once dirname(__FILE__) . '/class-auth.php';
      
      $users = get_users([
        'meta_key' => HEIRGAPR_Core::META_USER_RESTRICTIONS,
        'fields' => 'ID',
      ]);

      foreach ($users as $user_id) {
        $restrictions = get_user_meta($user_id, HEIRGAPR_Core::META_USER_RESTRICTIONS, true);
        if (!is_array($restrictions)) {
          continue;
        }

        // Remove the deleted collection from user's restrictions
        $restrictions = array_filter($restrictions, function($id) use ($collection_id) {
          return (int)$id !== (int)$collection_id;
        });

        // If user has no more accessible collections, block them
        if (empty($restrictions)) {
          delete_user_meta($user_id, HEIRGAPR_Core::META_USER_RESTRICTIONS);
          HEIRGAPR_Auth::block_user_access($user_id);
        } else {
          // Otherwise, update their restrictions with the filtered list
          update_user_meta($user_id, HEIRGAPR_Core::META_USER_RESTRICTIONS, array_values($restrictions));
        }
      }
    }

    return $collection_deleted;
  }

  /**
   * Create default "Unorganized Photos" album for a collection
   * This album serves as the default destination for unorganized uploads to this collection
   * @param int $collection_id Collection post ID
   * @param string $collection_name Collection name
   * @return int|WP_Error Album ID or error
   */
  public static function create_unorganized_album($collection_id, $collection_name) {
    $collection_id = (int)$collection_id;
    $collection_name = sanitize_text_field($collection_name);
    
    if ($collection_id <= 0 || empty($collection_name)) {
      return new WP_Error('invalid_params', 'Invalid collection ID or name');
    }

    // Check if unorganized album already exists for this collection
    $existing = self::get_unorganized_album($collection_id);
    if ($existing) {
      return $existing->ID;
    }

    // Album title now includes collection ID for easier identification
    $album_title = 'Unorganized Photos - ' . $collection_id;
    $album_post = [
      'post_type' => 'heirloom_album',
      'post_title' => $album_title,
      'post_status' => 'publish',
      'post_author' => get_current_user_id(),
    ];

    $album_id = wp_insert_post($album_post);
    if (is_wp_error($album_id)) {
      return $album_id;
    }

    // Mark as a system-generated unorganized album
    update_post_meta($album_id, HEIRGAPR_Core::META_ALBUM_IS_UNORGANIZED, true);

    // Add this album to the collection
    global $wpdb;
    $table = $wpdb->prefix . 'heirloom_collection_albums';
    $wpdb->insert(
      $table,
      [
        'collection_id' => $collection_id,
        'album_id' => $album_id,
      ],
      ['%d', '%d']
    );

    return $album_id;
  }

  /**
   * Get the unorganized photos album for a collection
   * @param int $collection_id Collection post ID
   * @return WP_Post|null Album post object or null
   */
  public static function get_unorganized_album($collection_id) {
    $collection_id = (int)$collection_id;
    if ($collection_id <= 0) {
      return null;
    }

    global $wpdb;
    $table = $wpdb->prefix . 'heirloom_collection_albums';
    $postmeta_table = $wpdb->postmeta;
    
    // Query: junction table + postmeta to find album with the system flag
    $album_id = $wpdb->get_var($wpdb->prepare(
      "SELECT ca.album_id 
       FROM $table ca
       INNER JOIN $postmeta_table pm ON ca.album_id = pm.post_id
       WHERE ca.collection_id = %d 
       AND pm.meta_key = %s 
       AND pm.meta_value = '1'
       LIMIT 1",
      $collection_id,
      HEIRGAPR_Core::META_ALBUM_IS_UNORGANIZED
    ));

    if (!$album_id) {
      return null;
    }

    return get_post($album_id);
  }

  /**
   * Check if an album is an unorganized photos album (system-protected)
   * @param int $album_id Album post ID
   * @return bool True if unorganized, false otherwise
   */
  public static function is_unorganized_album($album_id) {
    return (bool)get_post_meta($album_id, HEIRGAPR_Core::META_ALBUM_IS_UNORGANIZED, true);
  }

  /**
   * Remove album from all collections
   * Called when an album is deleted
   * @param int $album_id Album CPT post ID
   * @return void
   */
  public static function remove_album_from_collections($album_id) {
    global $wpdb;
    
    $album_id = (int)$album_id;
    $table = $wpdb->prefix . 'heirloom_collection_albums';
    
    $wpdb->delete($table, ['album_id' => $album_id]);
  }

  /**
   * Get all albums (for collection picker in modal)
   * Returns albums with flag indicating if they're in the collection
   * @param int $collection_id Collection post ID (0 if new collection)
   * @return array Array of album objects
   */
  public static function get_albums_for_collection_picker($collection_id = 0) {
    $collection_album_ids = [];
    if ($collection_id > 0) {
      $collection_album_ids = self::get_collection_album_ids($collection_id);
    }

    $albums = self::get_albums_cpt(false);
    
    // Filter out unorganized albums (system plumbing, not user-facing)
    $albums = array_filter($albums, function($album) {
      return !self::is_unorganized_album($album['id']);
    });
    
    // Re-index array after filtering (ensures JSON serializes as array, not object)
    $albums = array_values($albums);
    
    foreach ($albums as &$album) {
      $album['in_collection'] = in_array($album['id'], $collection_album_ids);
    }
    unset($album);

    return $albums;
  }

  /**
   * Get albums for upload destination selector
   * Returns only albums in the specified collection
   * 
   * @param int $collection_id Collection ID
   * @return array Array of albums with id, name, is_unorganized fields
   */
  public static function get_albums_for_upload($collection_id) {
    $collection_id = intval($collection_id);
    if ($collection_id <= 0) {
      return [];
    }

    $album_ids = self::get_collection_album_ids($collection_id);
    if (empty($album_ids)) {
      return [];
    }

    $albums = self::get_albums_cpt(false);
    
    // Filter to only albums in this collection
    $result = [];
    foreach ($albums as $album) {
      if (in_array($album['id'], $album_ids)) {
        $result[] = [
          'id' => $album['id'],
          'name' => $album['name'],
          'is_unorganized' => isset($album['is_unorganized']) ? $album['is_unorganized'] : false,
        ];
      }
    }

    return $result;
  }

}
