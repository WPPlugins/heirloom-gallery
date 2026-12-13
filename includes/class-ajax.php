<?php
/**
 * HEIRGAPR_AJAX - Heirloom AJAX Handler Collection
 * 
 * Organized AJAX handler methods for all gallery operations.
 * Domain-organized: gallery operations, validation, data retrieval, import, user management, albums, people, etc.
 * 
 * All handlers moved from monolithic heirloom.php for maintainability
 * Pattern: All handlers are static methods prefixed with prefix ajax_
 * Security: All handlers should call require_handler_auth() or check permissions explicitly
 */

if (!defined('ABSPATH')) exit;

class HEIRGAPR_AJAX {
  
  // ========================================
  // IMAGE SERVING (No auth required for public/share access)
  // ========================================

  /**
   * AJAX: Serve gallery image with access control
   * 
   * Access paths:
   * 1. PUBLIC GALLERY - check gallery_visibility setting
   * 2. SHARE HASH - validate share in database (unauthenticated)
   * 3. LOGGED-IN USER - private gallery access
   * 
   * Parameters: id (required), size (thumb/full), share_hash (optional)
   */
  public static function ajax_serve_image() {
    // Note: This handler uses GET parameters for direct image serving (img src=)
    // Nonce not applicable for direct GET requests; access control via permission checks below
    
    // Parse request parameters
    $id = isset($_GET['id']) ? absint(wp_unslash($_GET['id'])) : 0;
    $size = isset($_GET['size']) ? sanitize_text_field(wp_unslash($_GET['size'])) : 'thumb';
    $share_hash = isset($_GET['share_hash']) ? sanitize_text_field(wp_unslash($_GET['share_hash'])) : '';

    // Normalize size
    if ($size === 'full' || $size === 'orig') {
      $size = 'full';
    } else {
      $size = 'thumb';
    }

    if ($id < 1) {
      wp_die('Invalid request', 400);
    }

    // ============================================
    // ACCESS CONTROL
    // ============================================

    $gallery_visibility = get_option('HEIRGAPR_Gallery_visibility', 'private');
    $is_logged_in = is_user_logged_in();
    $access_allowed = false;

    // Path 1: PUBLIC GALLERY - no auth needed
    if ($gallery_visibility === 'public') {
      $access_allowed = true;
    }

    // Path 2: SHARE HASH - validate against wp_heirloom_shares
    if (!$access_allowed && !empty($share_hash)) {
      global $wpdb;
      
      $share = $wpdb->get_row($wpdb->prepare(
        "SELECT id, target_id, type, expires_at FROM {$wpdb->prefix}heirloom_shares 
         WHERE share_hash = %s AND is_active = 1",
        $share_hash
      ));
      
      if (!$share) {
        FG_Logger::log('[HEIRGAPR AJAX Serve] Share validation failed: share_hash=' . substr($share_hash, 0, 8) . '... - share not found or inactive');
        wp_die('Forbidden', 403);
      }
      
      // Check expiration
      if (!empty($share->expires_at) && strtotime($share->expires_at) < time()) {
        wp_die('Share has expired', 410);
      }
      
      // Validate image is in this share
      $image_matches = false;
      
      if ($share->type === 'image' && (int)$share->target_id === $id) {
        $image_matches = true;
      } elseif ($share->type === 'album') {
        // Check if image is in this album
        $in_album = $wpdb->get_var($wpdb->prepare(
          "SELECT COUNT(*) FROM {$wpdb->prefix}heirloom_album_images 
           WHERE album_id = %d AND image_id = %d",
          (int)$share->target_id,
          $id
        ));
        $image_matches = ($in_album > 0);
      } elseif ($share->type === 'person') {
        // Check if image has this person
        $has_person = $wpdb->get_var($wpdb->prepare(
          "SELECT COUNT(*) FROM {$wpdb->prefix}heirloom_person_images 
           WHERE person_id = %d AND image_id = %d",
          (int)$share->target_id,
          $id
        ));
        $image_matches = ($has_person > 0);
      }
      
      if ($image_matches) {
        $access_allowed = true;
        // Increment share view count
        $wpdb->query($wpdb->prepare(
          "UPDATE {$wpdb->prefix}heirloom_shares SET view_count = view_count + 1 WHERE id = %d",
          $share->id
        ));
      } else {
        FG_Logger::log('[HEIRGAPR AJAX Serve] Share validation failed: image does not match share');
        wp_die('Forbidden', 403);
      }
    }

    // Path 3: LOGGED-IN USER - private gallery
    if (!$access_allowed && $is_logged_in) {
      $access_allowed = true;
    }

    if (!$access_allowed) {
      wp_die('Unauthorized', 401);
    }

    // ============================================
    // GET FILE PATH
    // ============================================

    // Get post to verify it exists and is a heirloom_image
    $image = get_post($id);
    if (!$image || $image->post_type !== 'heirloom_image') {
      wp_die('Not found', 404);
    }

    // Get file path from metadata
    if ($size === 'thumb') {
      $file_path = get_post_meta($id, HEIRGAPR_Core::META_THUMB_PATH, true);
    } else {
      $file_path = get_post_meta($id, HEIRGAPR_Core::META_O, true);
      
      // Fallback: if metadata path not set, reconstruct from UUID hash + stored extension
      if (empty($file_path)) {
        $orig_uuid = get_post_meta($id, HEIRGAPR_Core::META_ORIG_HASH, true);
        $orig_ext = get_post_meta($id, HEIRGAPR_Core::META_ORIG_EXT, true);
        if (!empty($orig_uuid) && !empty($orig_ext)) {
          $uploads_dir = wp_upload_dir();
          $file_path = $uploads_dir['basedir'] . '/heirloom-gallery/originals/' . $orig_uuid . '.' . $orig_ext;
        }
      }
      
      // Legacy fallback: if still not found, search filesystem for file by pattern
      if (empty($file_path) || !file_exists($file_path)) {
        $orig_uuid = get_post_meta($id, HEIRGAPR_Core::META_ORIG_HASH, true);
        if (!empty($orig_uuid)) {
          $uploads_dir = wp_upload_dir();
          $pattern = $uploads_dir['basedir'] . '/heirloom-gallery/originals/' . $orig_uuid . '.*';
          $matches = glob($pattern);
          if (!empty($matches)) {
            $file_path = $matches[0];
          }
        }
      }
    }

    if (empty($file_path) || !file_exists($file_path)) {
      wp_die('File not found', 404);
    }

    // Serve the file
    self::serve_image_file($file_path);
    exit;
  }

  /**
   * Stream image file to client with proper headers and chunking
   */
  public static function serve_image_file($file_path) {
    $file_size = @filesize($file_path);
    if ($file_size === false || $file_size <= 0) {
      wp_die('Error', 500);
    }
    
    // Send headers
    http_response_code(200);
    header('Content-Type: ' . wp_check_filetype($file_path)['type']);
    header('Content-Length: ' . $file_size);
    header('Content-Disposition: inline');
    header('Cache-Control: private, max-age=3600');
    header('X-Content-Type-Options: nosniff');
    
    // Stream file in chunks
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Binary file streaming requires native fopen
    $fh = @fopen($file_path, 'rb');
    if ($fh === false) {
      wp_die('Error', 500);
    }
    
    $chunk_size = 65536;
    while (!feof($fh)) {
      if (connection_aborted()) {
        break;
      }
      
      // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Binary file streaming requires native fread
      $chunk = fread($fh, $chunk_size);
      if ($chunk === false || strlen($chunk) === 0) {
        break;
      }
      
      // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Binary image data cannot be escaped
      echo $chunk;
    }
    
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Binary file streaming requires native fclose
    @fclose($fh);
  }

  // ========================================
  // GALLERY OPERATIONS
  // ========================================

  /**
   * AJAX: Get paginated gallery with filtering
   * Filters: year, album, people, location, sort
   */
  public static function ajax_get_gallery() {
    // Extract share hash FIRST to determine access type
    $share_hash = isset($_POST['hash']) ? sanitize_text_field(wp_unslash($_POST['hash'])) : null;

    // SECURITY: Three access paths
    if (!empty($share_hash)) {
      // Public share access (with valid hash) - no nonce needed, validated below
    } elseif (is_user_logged_in()) {
      // Logged-in user access - requires nonce + permissions
      check_ajax_referer('heirgapr_admin_nonce', 'security');
      if (!current_user_can('read')) {
        wp_send_json_error(['message' => __('Insufficient permissions', 'heirloom-gallery')], 403);
      }
    } else {
      // Public gallery access (not logged in, no share hash)
      // Check if gallery is public
      $visibility = get_option('HEIRGAPR_Gallery_visibility', 'private');
      if ($visibility !== 'public') {
        wp_send_json_error(['message' => __('Gallery is not public', 'heirloom-gallery')], 403);
      }
    }

    // Check capability/access via internal auth
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_get_gallery');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }

    $page = max(1, absint(isset($_POST['page']) ? intval(wp_unslash($_POST['page'])) : 1));
    $per_page = (int)get_option('heirgapr_images_per_load', 60);

    $year = isset($_POST['year']) ? sanitize_text_field(wp_unslash($_POST['year'])) : 'all';
    $album = isset($_POST['album']) ? sanitize_text_field(wp_unslash($_POST['album'])) : 'all';
    $collection = isset($_POST['collection']) ? sanitize_text_field(wp_unslash($_POST['collection'])) : 'all';
    $caption = isset($_POST['caption']) ? sanitize_text_field(wp_unslash($_POST['caption'])) : '';
    $share_data = null;
    if (!empty($share_hash)) {
      heirloom_debug_log('[AJAX] ajax_get_gallery received hash: ' . substr($share_hash, 0, 8) . '...');
    }
    
    // If share hash provided, validate and get share details
    if (!empty($share_hash)) {
      global $wpdb;
      $share_data = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}heirloom_shares WHERE share_hash = %s AND is_active = 1",
        $share_hash
      ));
      
      heirloom_debug_log('[AJAX] Share query result: ' . ($share_data ? 'FOUND - type: ' . $share_data->type . ', target: ' . $share_data->target_id : 'NOT FOUND'));
      
      if (!$share_data) {
        wp_send_json_error(['message' => __('Invalid or inactive share', 'heirloom-gallery')], 403);
      }
      
      // Check if sharing is paused globally
      if (get_option('heirloom_shares_paused', false)) {
        wp_send_json_error(['message' => __('Sharing is currently paused', 'heirloom-gallery')], 403);
      }
      
      // Check expiration
      if (!empty($share_data->expires_at) && strtotime($share_data->expires_at) < time()) {
        heirloom_debug_log("[AJAX] Share {$share_data->id} expired! expires_at: {$share_data->expires_at}");
        wp_send_json_error(['message' => __('Share has expired', 'heirloom-gallery')], 403);
      }
    }
    
    // Handle person filter from JS (now a single value, not array)
    $person = 'all';
    if (isset($_POST['person'])) {
      $person_value = sanitize_text_field((string)wp_unslash($_POST['person']));
      if ($person_value !== 'all') {
        $person = intval($person_value);
      } else {
        $person = 'all';
      }
    }
    // Backwards compatibility: check for old 'people' parameter
    elseif (isset($_POST['people'])) {
      $people_data_raw = isset($_POST['people']) ? sanitize_text_field(wp_unslash($_POST['people'])) : '';
      $people = [];
      if (is_string($people_data_raw)) {
        $people_data_sanitized = $people_data_raw;
        $decoded = json_decode($people_data_sanitized, true);
        if (is_array($decoded) && !empty($decoded)) {
          $people = array_filter(array_map('intval', $decoded), function($p) { return $p > 0; });
          if (!empty($people)) {
            $person = $people[0]; // Take first person for single-select
          }
        }
      } elseif (is_array($people_data_raw) && !empty($people_data_raw)) {
        $people = array_filter(array_map(function($p) { return (int)sanitize_text_field((string)$p); }, $people_data_raw), function($val) { return $val > 0; });
        if (!empty($people)) {
          $person = $people[0]; // Take first person for single-select
        }
      }
    }
    
    $loc = isset($_POST['loc']) ? sanitize_text_field(wp_unslash($_POST['loc'])) : '';
    
    // Handle sort parameter from frontend
    $sort = isset($_POST['sort']) ? sanitize_key((string)wp_unslash($_POST['sort'])) : 'post_date_desc';
    $valid_sorts = ['post_date_desc', 'post_date_asc', 'photo_date_desc', 'photo_date_asc', 'views_desc'];
    $sort = in_array($sort, $valid_sorts) ? $sort : 'post_date_desc';

    // Handle trash/soft-deleted filter
    $is_soft_deleted = isset($_POST['isSoftDeleted']) ? rest_sanitize_boolean(wp_unslash($_POST['isSoftDeleted'])) : false;

    heirloom_debug_log('[AJAX] Gallery request - Sort: ' . $sort . ', isSoftDeleted: ' . ($is_soft_deleted ? 'TRUE' : 'FALSE') . ', Year: ' . $year . ', Collection: ' . $collection . ', Album: ' . $album . ', Person: ' . $person . ', Loc: ' . $loc . ', Caption: ' . $caption);

    $meta_query = ['relation' => 'AND'];

    // Filter by soft-delete status
    if ($is_soft_deleted) {
      $meta_query[] = ['key' => HEIRGAPR_Core::META_DEL, 'value' => '1', 'compare' => '=', 'type' => 'CHAR'];
    } else {
      $meta_query[] = [
        'relation' => 'OR',
        ['key' => HEIRGAPR_Core::META_DEL, 'compare' => 'NOT EXISTS'],
        ['key' => HEIRGAPR_Core::META_DEL, 'value' => '1', 'compare' => '!=', 'type' => 'CHAR'],
      ];
    }

    if ($year !== 'all') {
      $meta_query[] = ['key'=>HEIRGAPR_Core::META_YEAR,'value'=>(int)$year,'compare'=>'=','type'=>'NUMERIC'];
    }
    if ($loc !== '') {
      $meta_query[] = ['key'=>HEIRGAPR_Core::META_LOC,'value'=>$loc,'compare'=>'LIKE'];
    }

    // Build a proper SQL query for sorting since WP_Query has limitations
    global $wpdb;
    
    $sql = "SELECT DISTINCT p.ID FROM {$wpdb->prefix}posts p";
    $sql .= " LEFT JOIN {$wpdb->prefix}postmeta pm_del ON (p.ID = pm_del.post_id AND pm_del.meta_key = %s)";
    $sql .= " LEFT JOIN {$wpdb->prefix}postmeta pm_year ON (p.ID = pm_year.post_id AND pm_year.meta_key = %s)";
    $sql .= " LEFT JOIN {$wpdb->prefix}postmeta pm_loc ON (p.ID = pm_loc.post_id AND pm_loc.meta_key = %s)";
    $sql .= " LEFT JOIN {$wpdb->prefix}postmeta pm_cap ON (p.ID = pm_cap.post_id AND pm_cap.meta_key = %s)";
    $sql .= " LEFT JOIN {$wpdb->prefix}postmeta pm_date_truth ON (p.ID = pm_date_truth.post_id AND pm_date_truth.meta_key = %s)";
    
    // Add analytics join for view count sorting (only if engagement add-on is active)
    $engagement_addon_active = class_exists('HEIRGAPR_Engagement');
    if ($sort === 'views_desc' && $engagement_addon_active) {
      $sql .= " LEFT JOIN {$wpdb->prefix}heirloom_image_analytics ia ON p.ID = ia.image_id";
    } elseif ($sort === 'views_desc' && !$engagement_addon_active) {
      // Fallback: if engagement addon not active, sort by post_date instead
      $sort = 'post_date_desc';
    }
    
    // Add album/person joins BEFORE WHERE clause
    $needs_album_join = false;
    $needs_person_join = false;
    $needs_collection_join = false;
    
    // Check if user is restricted and get their allowed collections
    $user_id = get_current_user_id();
    $is_user_restricted = is_user_logged_in() && HEIRGAPR_Auth::is_user_restricted($user_id);
    $user_allowed_collections = [];
    if ($is_user_restricted) {
      $user_allowed_collections = HEIRGAPR_Auth::get_user_restrictions($user_id);
    }
    
    // If user is restricted and collection is 'all', convert to filter by their allowed collections
    $collection_filter = $collection;
    if ($is_user_restricted && $collection === 'all' && !empty($user_allowed_collections)) {
      $needs_collection_join = true;
    }
    
    // NOTE: Albums are now CPTs with junction table wp_heirloom_album_images
    // (changed from taxonomy-based system)
    if ($album !== 'all' || (!empty($share_data) && $share_data->type === 'album') || $collection_filter !== 'all' || $needs_collection_join) {
      $needs_album_join = true;
      $sql .= " INNER JOIN {$wpdb->prefix}heirloom_album_images hai ON p.ID = hai.image_id";
    }
    
    // NOTE: People are now CPTs with junction table wp_heirloom_person_images
    // (changed from taxonomy-based system)
    if ($person !== 'all' || (!empty($share_data) && $share_data->type === 'person')) {
      $needs_person_join = true;
      $sql .= " INNER JOIN {$wpdb->prefix}heirloom_person_images hpi ON p.ID = hpi.image_id";
    }
    
    // Add collection join if filtering by collection or if restricted user viewing "all"
    if ($needs_collection_join || $collection_filter !== 'all') {
      // Join through collection_albums table to filter by collection
      $sql .= " INNER JOIN {$wpdb->prefix}heirloom_collection_albums hca ON hai.album_id = hca.album_id";
    }
    
    $sql .= " WHERE p.post_type = %s AND p.post_status = %s";
    
    // Prepare parameters in order (JOINs params first, then WHERE params)
    $params = [
      HEIRGAPR_Core::META_DEL,
      HEIRGAPR_Core::META_YEAR,
      HEIRGAPR_Core::META_LOC,
      HEIRGAPR_Core::META_CAP,
      'heirgapr_date_truth',
      'heirloom_image',
      'publish'
    ];
    
    // Add soft-delete filter
    if ($is_soft_deleted) {
      $sql .= " AND pm_del.meta_value = %s";
      $params[] = '1';
    } else {
      $sql .= " AND (pm_del.meta_value IS NULL OR pm_del.meta_value != %s)";
      $params[] = '1';
    }
    
    // Add year filter
    if ($year !== 'all') {
      if ($year == -1) {
        // Unknown dates: no date from any source (EXIF, manual year, or manual date)
        // heirgapr_date_truth is deleted when no date exists
        $sql .= " AND pm_date_truth.meta_value IS NULL";
      } else {
        $sql .= " AND CAST(pm_year.meta_value AS SIGNED) = %d";
        $params[] = (int)$year;
      }
    }
    
    // Add location filter
    if ($loc !== '') {
      $sql .= " AND pm_loc.meta_value LIKE %s";
      $params[] = '%' . $wpdb->esc_like($loc) . '%';
    }
    
    // Add caption filter
    if ($caption !== '') {
      $sql .= " AND pm_cap.meta_value LIKE %s";
      $params[] = '%' . $wpdb->esc_like($caption) . '%';
    }
    
    // Add album filter
    // NOTE: Albums now use junction table wp_heirloom_album_images (changed from taxonomy)
    if ($needs_album_join) {
      if ($album !== 'all') {
        $sql .= " AND hai.album_id = %d";
        $params[] = (int)$album;
      } elseif (!empty($share_data) && $share_data->type === 'album') {
        $album_id = (int)$share_data->target_id;
        $sql .= " AND hai.album_id = %d";
        $params[] = $album_id;
      }
    }
    
    // Add person filter
    if ($needs_person_join) {
      if ($person !== 'all' && $person > 0) {
        $sql .= " AND hpi.person_id = %d";
        $params[] = (int)$person;
      } elseif (!empty($share_data) && $share_data->type === 'person') {
        $person_id = (int)$share_data->target_id;
        $sql .= " AND hpi.person_id = %d";
        $params[] = $person_id;
      }
    }
    
    // Add collection filter
    if ($needs_collection_join || $collection_filter !== 'all') {
      if ($collection_filter !== 'all') {
        // Explicit collection filter from user selection
        $sql .= " AND hca.collection_id = %d";
        $params[] = (int)$collection_filter;
      } elseif ($is_user_restricted && !empty($user_allowed_collections)) {
        // Restricted user viewing "All Collections" - only show their allowed collections
        $collection_ids = implode(',', array_map('intval', $user_allowed_collections));
        $sql .= " AND hca.collection_id IN (" . $collection_ids . ")";
      }
    }
    
    // Add single image filter
    if (!empty($share_data) && $share_data->type === 'image') {
      $image_id = (int)$share_data->target_id;
      $sql .= " AND p.ID = %d";
      $params[] = $image_id;
      heirloom_debug_log('[AJAX] Filtering to single image ID: ' . $image_id);
    }
    
    // Add ORDER BY
    switch ($sort) {
      case 'post_date_desc':
        // Upload Date - Newest: Sort by WordPress post_date (when uploaded to system) descending
        $sql .= " ORDER BY p.post_date DESC";
        break;
      case 'post_date_asc':
        // Upload Date - Oldest: Sort by WordPress post_date ascending
        $sql .= " ORDER BY p.post_date ASC";
        break;
      case 'photo_date_desc':
        // Photo Date - Newest: Sort by heirgapr_date_truth (source of truth for all photo dates)
        // Images without date data sort to end
        $sql .= " ORDER BY (pm_date_truth.meta_value IS NULL) ASC, pm_date_truth.meta_value DESC, p.post_date DESC, p.ID DESC";
        break;
      case 'photo_date_asc':
        // Photo Date - Oldest: Sort by heirgapr_date_truth (source of truth for all photo dates)
        // Images without date data sort to end
        $sql .= " ORDER BY (pm_date_truth.meta_value IS NULL) ASC, pm_date_truth.meta_value ASC, p.post_date ASC, p.ID ASC";
        break;
      case 'views_desc':
        // Most Viewed: Sort by view count descending
        $sql .= " ORDER BY COALESCE(ia.view_count, 0) DESC, p.post_date DESC";
        break;
      default:
        $sql .= " ORDER BY p.post_date DESC";
        break;
    }
    
    // Get total count - create a separate count query with proper prepare()
    // Create count query by replacing SELECT DISTINCT p.ID with COUNT(DISTINCT p.ID)
    $count_sql = str_replace('SELECT DISTINCT p.ID', 'SELECT COUNT(DISTINCT p.ID)', $sql);
    // Remove ORDER BY clause from count query (not needed and causes issues)
    $count_sql = preg_replace('/\s+ORDER BY\s+.*/i', '', $count_sql);
    
    // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- $count_sql is prepared via $wpdb->prepare() call below
    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $count_sql is built with placeholders, prepared below
    $total_count = (int)$wpdb->get_var($wpdb->prepare($count_sql, $params));
    
    // Debug collection filtering
    if ($needs_collection_join) {
      error_log('[HEIRLOOM COLLECTION DEBUG] Collection filter active - collection_id: ' . $collection . ', needs_collection_join: true');
    }
    
    heirloom_debug_log('[AJAX] Count query - Total: ' . $total_count . ', is_soft_deleted param: ' . ($is_soft_deleted ? 'true' : 'false'));
    
    // Add pagination and ORDER BY to main query
    $offset = ($page - 1) * $per_page;
    $sql .= " LIMIT %d OFFSET %d";
    $params[] = $per_page;
    $params[] = $offset;
    
    // Get image IDs - pass prepared query directly
    // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- $sql is safely prepared via $wpdb->prepare() with $params
    $image_ids = $wpdb->get_col($wpdb->prepare($sql, $params));
    
    heirloom_debug_log('[AJAX] Gallery query - Sort: ' . $sort . ', Total: ' . $total_count . ', Page: ' . $page . ', Found on page: ' . count($image_ids));
    heirloom_debug_log('[AJAX] Image IDs array count: ' . count($image_ids) . ', First 5 IDs: ' . implode(', ', array_slice($image_ids, 0, 5)));
    heirloom_debug_log('[AJAX] Last 5 IDs: ' . implode(', ', array_slice($image_ids, -5)));
    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared SQL for debug logging only
    heirloom_debug_log('[AJAX] SQL (first 800 chars): ' . substr($wpdb->prepare($sql, $params), 0, 800));
    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared SQL for debug logging only
    heirloom_debug_log('[AJAX] SQL (first 800 chars): ' . substr($wpdb->prepare($sql, $params), 0, 800));
    
    if (empty($image_ids)) {
      wp_send_json_success([
        'items' => [],
        'has_more' => false,
        'total_count' => 0,
        'filters' => null,
      ]);
      return;
    }
    
    // Fetch full posts using the sorted IDs directly (don't use WP_Query to avoid reordering)
    // Get posts in the exact order returned by our custom sorted SQL query
    $posts = [];
    foreach ($image_ids as $post_id) {
      $p = get_post($post_id);
      if ($p && $p->post_type === 'heirloom_image') {
        $posts[] = $p;
      }
    }
    
    heirloom_debug_log('[AJAX] Direct fetch - posts count: ' . count($posts));
    
    $items = [];
    foreach ($posts as $p) {
      $id = $p->ID;
      
      $user_date = null;
      $user_date_raw = get_post_meta($id, HEIRGAPR_Core::META_USER_DATE, true);
      if ($user_date_raw) {
        $user_date = json_decode($user_date_raw, true);
      }
      
      // Build image URLs
      // Thumbnails: Direct file URL (no PHP overhead)
      // Access control already validated by gallery shortcode (logged in, public, or share link)
      $thumb_hash = get_post_meta($id, HEIRGAPR_Core::META_THUMB_HASH, true);
      $uploads_dir = wp_upload_dir();
      $thumb_url = $uploads_dir['baseurl'] . '/heirloom-gallery/gallery-thumbs/' . $thumb_hash . '.jpg';
      
      // Full resolution: Via AJAX endpoint for access control validation
      // Share links need expiry checking, galleries need visibility checking
      $full_url = admin_url('admin-ajax.php') . '?action=heirgapr_serve_image&id=' . $id . '&size=full';
      
      // For shared gallery access, add the share hash to full images only
      if (!empty($share_data)) {
        $full_url .= '&share_hash=' . urlencode($share_data->share_hash);
      }
      
      // Get person names, filtered for restricted users to hide tags outside their collections
      $user_id = get_current_user_id();
      $people_names = self::_get_person_names_for_image_filtered($id, $user_id);
      
      $item = [
        'id' => $id,
        'thumb' => $thumb_url,
        'full' => $full_url,
        'title' => (string)get_post_meta($id, 'heirloom_title', true),  // Changed to use heirloom_title postmeta, not post_title
        'year' => (int)get_post_meta($id, HEIRGAPR_Core::META_YEAR, true),
        'location' => (string)get_post_meta($id, HEIRGAPR_Core::META_LOC, true),
        'caption' => (string)get_post_meta($id, HEIRGAPR_Core::META_CAP, true),
        'certainty' => (string)get_post_meta($id, HEIRGAPR_Core::META_CERT, true),
        'albums' => HEIRGAPR_Database::get_album_names_for_image_cpt($id),
        'people' => $people_names,
        'camera' => json_decode(get_post_meta($id, HEIRGAPR_Core::META_CAMERA, true), true) ?: [],
        'exif_date' => (string)get_post_meta($id, HEIRGAPR_Core::META_EXIF_DATE, true),
        'user_date' => $user_date,
        // New date fields - support both full date and year-only modes
        'heirloom_date' => (string)get_post_meta($id, 'heirgapr_date', true),  // Full date YYYY-MM-DD
        'heirloom_year' => (int)get_post_meta($id, 'heirgapr_year', true),  // Year only
        'heirloom_full_date' => (bool)get_post_meta($id, 'heirgapr_full_date', true),  // Flag: true = full date mode
        'uploaded_at' => $p->post_date,
        'post_modified' => $p->post_modified,
        'post_author' => (int)$p->post_author,
        'uploaded_by' => HEIRGAPR_Core::get_user_display_handle((int)$p->post_author),
        'custom' => self::get_image_custom_fields($id),  // Add custom field values
      ];
      
      // Hook: Allow add-ons to extend or modify image data before returning
      $item = apply_filters('heirloom_image_data', $item, $id);
      
      $items[] = $item;
    }

    $filters = null;
    // Only include filters for authenticated users, not for public shares
    if ($page === 1 && empty($share_data)) {
      $filters = [
        'years' => HEIRGAPR_Database::get_years_cpt(),
        'albums' => self::albums_with_counts(),
        'people' => self::people_with_counts(),
        'locations' => self::top_locations(),
      ];
    }

    heirloom_debug_log('[AJAX] Final response - items count: ' . count($items) . ', total_count: ' . $total_count . ', has_more: ' . (($page * $per_page < $total_count) ? 'true' : 'false'));

    wp_send_json_success([
      'items' => $items,
      'has_more' => ($page * $per_page < $total_count),
      'total_count' => (int)$total_count,
      'filters' => $filters,
    ]);
  }

  /**
   * AJAX: Save image metadata
   */
  public static function ajax_save_meta() {
    check_ajax_referer('heirgapr_admin_nonce', 'security');
    
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_save_meta');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }

    // Explicitly block unlogged-in users from saving (public shares)
    if (!is_user_logged_in()) {
      heirloom_debug_log('[AJAX] Blocked save attempt from unlogged-in user (public share)');
      wp_send_json_error(['message' => __('You must be logged in to edit', 'heirloom-gallery')], 403);
    }

    $id = isset($_POST['id']) ? absint(wp_unslash($_POST['id'])) : 0;
    if ($id < 1) wp_send_json_error(['message'=>'Bad ID'], 400);

    // Check that restricted user can access this image
    $user_id = get_current_user_id();
    if (!HEIRGAPR_Auth::user_can_access_image($user_id, $id)) {
      wp_send_json_error(['message' => __('You do not have access to this image', 'heirloom-gallery')], 403);
    }

    // Parse all incoming data first to determine if this is a taxonomy-only update
    $caption = isset($_POST['caption']) ? sanitize_textarea_field(wp_unslash($_POST['caption'])) : '';
    $loc = isset($_POST['location']) ? sanitize_text_field(wp_unslash($_POST['location'])) : '';
    $cert = isset($_POST['certainty']) ? sanitize_text_field(wp_unslash($_POST['certainty'])) : 'Unknown';
    $title = isset($_POST['title']) ? sanitize_text_field(wp_unslash($_POST['title'])) : '';  // Changed from heirloom_image_title to title
    $albums_raw = isset($_POST['albums']) ? wp_unslash($_POST['albums']) : '';
    $people_raw = isset($_POST['people']) ? wp_unslash($_POST['people']) : '';
    
    // Sanitize each field inline
    $year_post = isset($_POST['year']) ? sanitize_text_field(wp_unslash($_POST['year'])) : '';
    $date_post = isset($_POST['date']) ? wp_unslash($_POST['date']) : '';  // Do NOT sanitize dates before parsing
    $custom_metadata_post = isset($_POST['custom_metadata']) ? wp_unslash($_POST['custom_metadata']) : '';  // Do NOT sanitize JSON before parsing
    $expected_modified_post = isset($_POST['expected_modified']) ? sanitize_text_field(wp_unslash($_POST['expected_modified'])) : '';
    $original_year_post = isset($_POST['original_year']) ? sanitize_text_field(wp_unslash($_POST['original_year'])) : '';
    
    // Detect if this is a taxonomy-only update (only people/albums, no other fields)
    // If so, we skip conflict detection to avoid false positives from nested modal saves
    $has_other_updates = (trim($caption) !== '') || 
                         ($loc !== '') || 
                         (trim((string)$year_post) !== '') ||
                         (trim((string)$date_post) !== '') ||
                         (!empty((string)$custom_metadata_post)) ||
                         ($title !== '');
    
    $taxonomy_only_update = (!empty($albums_raw) || !empty($people_raw)) && !$has_other_updates;
    
    // CONFLICT DETECTION: Check if image exists, is deleted, or has been modified by another user
    // Skip for taxonomy-only updates since they shouldn't invalidate the main modal's timestamp
    if (!$taxonomy_only_update) {
      $expected_modified = !empty($expected_modified_post) ? sanitize_text_field($expected_modified_post) : null;
      $validation = HEIRGAPR_Utils::validate_image_for_operation($id, $expected_modified, true);
      
      if (!$validation['success']) {
        wp_send_json_error([
          'message' => $validation['error'],
          'type' => $validation['type'],
          'current_modified' => $validation['current_modified'] ?? null
        ]);
      }
    }

    // Handle year data (legacy support for backward compatibility)
    $year_raw = trim((string)$year_post);
    $original_year = !empty($original_year_post) ? (int)$original_year_post : -1;
    $year = -1;
    if ($year_raw !== '') {
      $year = (int)$year_raw;
      if ($year > (int)gmdate('Y')) wp_send_json_error(['message'=>__('Year cannot be in the future', 'heirloom-gallery')], 400);
    }
    
    // Handle new date fields (full date, year, and mode flag)
    $date_raw = trim((string)$date_post);
    // CRITICAL: Parse heirgapr_full_date correctly - '0' (string) must be false, not true!
    // When JavaScript sends 0, it becomes POST string '0', and (bool)'0' is true (non-empty string)
    $image_full_date_val = isset($_POST['heirgapr_full_date']) ? sanitize_text_field(wp_unslash($_POST['heirgapr_full_date'])) : '';
    $image_full_date = !empty($image_full_date_val) && $image_full_date_val !== '0' && $image_full_date_val !== 0;
    $image_date = '';
    $image_year = 0;
    
    if ($date_raw !== '') {
      if ($image_full_date) {
        // Full date mode: expect YYYY-MM-DD
        // Validate format before using
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date_raw)) {
          $image_date = sanitize_text_field($date_raw);  // Keep as YYYY-MM-DD
          $date_parts = explode('-', $image_date);
          if (count($date_parts) === 3) {
            $image_year = (int)$date_parts[0];
          }
        }
      } else {
        // Year-only mode: expect just a year integer
        if (preg_match('/^\d{4}$/', $date_raw)) {
          $image_year = (int)$date_raw;
          if ($image_year > (int)gmdate('Y')) wp_send_json_error(['message'=>__('Year cannot be in the future', 'heirloom-gallery')], 400);
        }
      }
    } else if (!$image_full_date && $year !== -1) {
      // Year-only mode with no date field: use the year field that was already parsed
      $image_year = $year;
    }
    
    HEIRGAPR_Logger::log('[Heirloom_DateSave] After parsing logic - $year=' . $year . ', $image_year=' . $image_year . ', $date_raw=' . ($date_raw ?: 'empty') . ', $image_full_date=' . ($image_full_date ? '1' : '0'));

    $allowed_cert = ['','Certain','Pretty sure','Guess','Unknown'];
    if (!in_array($cert, $allowed_cert, true)) $cert = 'Unknown';

    // Save basic metadata (only if not empty/default)
    if (trim($caption) !== '') {
      update_post_meta($id, HEIRGAPR_Core::META_CAP, $caption);
    }
    if ($loc !== '') {
      update_post_meta($id, HEIRGAPR_Core::META_LOC, $loc);
    }
    if ($year !== -1) {
      update_post_meta($id, HEIRGAPR_Core::META_YEAR, $year);
    }
    update_post_meta($id, HEIRGAPR_Core::META_CERT, $cert);
    // Only save title if provided (optional display title)
    if (trim($title) !== '') {
      update_post_meta($id, 'heirloom_title', $title);
    }
    
    // Check if date fields have actually changed before updating
    $existing_image_date = get_post_meta($id, 'heirgapr_date', true);
    $existing_image_year = get_post_meta($id, 'heirgapr_year', true);
    $existing_image_full_date = get_post_meta($id, 'heirgapr_full_date', true);
    
    // CRITICAL: Compare against the ORIGINAL values from the modal, not database
    // This lets us detect if the user actually changed the year field
    $date_changed = ($image_date !== $existing_image_date) || 
                    ((int)$image_year !== (int)$original_year) || 
                    ((int)$image_full_date !== (int)$existing_image_full_date);
    HEIRGAPR_Logger::log('[Heirloom_DateSave] Comparing: new_image_year(' . $image_year . ') vs original_year(' . $original_year . ') - Change detected: ' . ($date_changed ? 'YES' : 'NO'));
    
    // Save new date fields
    if ($image_date !== '') {
      update_post_meta($id, 'heirgapr_date', $image_date);
    }
    if ($image_year !== 0) {
      update_post_meta($id, 'heirgapr_year', $image_year);
    }
    update_post_meta($id, 'heirgapr_full_date', $image_full_date ? 1 : 0);
    
    // Always recompute heirgapr_date_truth after ANY date metadata change
    // This ensures sorting by Photo Date always uses the latest date info
    HEIRGAPR_Files::compute_and_save_date_truth($id);
    HEIRGAPR_Logger::log('[Heirloom_DateSave] Recomputed heirgapr_date_truth for post ' . $id);
    
    // Clear non-active date field to avoid stale data
    // If in year-only mode, clear the full date field
    if (!$image_full_date && $image_date === '') {
      delete_post_meta($id, 'heirgapr_date');
    }
    // If in full-date mode, the year is already extracted from the date,
    // so we keep both but the mode flag makes it clear which is primary

    // Albums: only update if explicitly provided in POST - NOW USING CPT + JUNCTION TABLES
    // NOTE: Do NOT sanitize JSON before decoding - sanitize individual values AFTER decode
    $albums_post = isset($_POST['albums[]']) ? wp_unslash($_POST['albums[]']) : (isset($_POST['albums']) ? wp_unslash($_POST['albums']) : ''); 
    
    if (!empty($albums_post)) {
      $names = [];
      
      if (is_array($albums_post)) {
        // PHP array - sanitize each element
        $names = array_filter(array_map(function($item) { return trim(sanitize_text_field((string)$item)); }, $albums_post));
      } else {
        // String: try JSON decode first, then sanitize each value
        $decoded = json_decode($albums_post, true);
        if (is_array($decoded)) {
          // Sanitize each decoded value immediately before use
          $names = array_filter(array_map(function($item) { return trim(sanitize_text_field((string)$item)); }, $decoded));
        } else {
          // Not JSON, try comma-separated
          $names = array_filter(array_map(function($item) { return trim(sanitize_text_field($item)); }, explode(',', $albums_post)));
        }
      }
      $names = array_slice($names, 0, 25);
      // Filter out the empty marker
      $names = array_filter($names, fn($n) => $n !== '__EMPTY__');
      
      // VALIDATION: Check for duplicates within this save request (case-insensitive)
      $seen_names = [];
      foreach ($names as $name) {
        $name_lower = strtolower(trim($name));
        if (in_array($name_lower, $seen_names, true)) {
          // translators: %s is the duplicate album name
          wp_send_json_error(['message' => sprintf(__('Duplicate album name in this request: "%s"', 'heirloom-gallery'), $name)], 400);
        }
        $seen_names[] = $name_lower;
      }
      
      $album_ids = [];
      
      global $wpdb;
      foreach ($names as $name) {
        if ($name === '') continue;
        
        // Check if album exists (case-insensitive to prevent duplicates with different cases)
        $existing_id = $wpdb->get_var($wpdb->prepare(
          "SELECT ID FROM $wpdb->posts WHERE post_type = 'heirloom_album' AND LOWER(post_title) = LOWER(%s) AND post_status = 'publish' LIMIT 1",
          $name
        ));
        
        if ($existing_id) {
          $album_ids[] = (int)$existing_id;
        } else {
          // Create new album CPT post
          $album_id = wp_insert_post([
            'post_type' => 'heirloom_album',
            'post_title' => $name,
            'post_status' => 'publish',
            'post_author' => get_current_user_id(),
          ], true);
          
          if (!is_wp_error($album_id)) {
            $album_ids[] = (int)$album_id;
          }
        }
      }
      
      // ALBUM COVER SAFETY: Get old albums BEFORE deleting associations
      // so we can reset covers if this image is being removed from any album
      global $wpdb;
      $old_albums = $wpdb->get_col($wpdb->prepare(
        "SELECT album_id FROM {$wpdb->prefix}heirloom_album_images WHERE image_id = %d",
        $id
      ));
      
      // Identify and preserve collection uploads albums
      $existing_unorganized_albums = [];
      foreach ($old_albums as $album_id) {
        if (HEIRGAPR_Database::is_unorganized_album($album_id)) {
          $existing_unorganized_albums[] = (int)$album_id;
        }
      }
      
      // Hidden preserve model: For restricted users, only modify albums within their scope
      $current_user_id = get_current_user_id();
      $is_user_restricted = HEIRGAPR_Auth::is_user_restricted($current_user_id);
      
      if ($is_user_restricted) {
        // Restricted user: only delete/modify albums in their allowed collections
        $user_collections = HEIRGAPR_Auth::get_user_restrictions($current_user_id);
        
        if (!empty($user_collections)) {
          // Get all existing album IDs for this image
          $existing_album_ids = self::_get_album_ids_for_image($id);
          
          // Get album IDs in their allowed collections
          $allowed_album_ids = self::_get_album_ids_in_collections($user_collections);
          
          // Find which existing albums are deletable (within their scope)
          $deletable_album_ids = array_intersect($existing_album_ids, $allowed_album_ids);
          
          // Delete only tags within their scope
          if (!empty($deletable_album_ids)) {
            $junction_table = $wpdb->prefix . 'heirloom_album_images';
            foreach ($deletable_album_ids as $album_id) {
              $wpdb->delete(
                $junction_table,
                ['image_id' => $id, 'album_id' => $album_id],
                ['%d', '%d']
              );
            }
          }
          
          // Filter new albums to only those in their allowed collections
          $album_ids_to_insert = array_intersect($album_ids, $allowed_album_ids);
          
          // Insert new selections (only those in their scope)
          foreach ($album_ids_to_insert as $album_id) {
            HEIRGAPR_Database::tag_image_to_album_cpt($id, $album_id);
          }
        }
        // If no allowed collections, do nothing (shouldn't happen but be safe)
      } else {
        // Unrestricted user: delete all and insert all (normal behavior)
        $wpdb->delete($wpdb->prefix . 'heirloom_album_images', ['image_id' => $id]);
        foreach ($album_ids as $album_id) {
          HEIRGAPR_Database::tag_image_to_album_cpt($id, $album_id);
        }
      }
      
      // If image has no regular albums, place it in default collection's unorganized album (restricted users only)
      if (empty($album_ids)) {
        $current_user_id = get_current_user_id();
        
        if (HEIRGAPR_Auth::is_user_restricted($current_user_id)) {
          $user_restrictions = HEIRGAPR_Auth::get_user_restrictions($current_user_id);
          
          if (!empty($user_restrictions)) {
            $default_collection_id = min($user_restrictions);
            $unorganized_album = HEIRGAPR_Database::get_unorganized_album($default_collection_id);
            
            if ($unorganized_album) {
              HEIRGAPR_Database::tag_image_to_album_cpt($id, $unorganized_album->ID);
            }
          }
        }
        // Unrestricted user: image stays in main pile (no albums, no collection)
      }
      // If image has regular albums: they are ONLY in those albums, not in unorganized
      
      // ALBUM COVER SAFETY: After updating associations, check if this image was the cover
      // for any albums it was removed from
      foreach ($old_albums as $old_album_id) {
        // If the image is no longer associated with this album, check if it was the cover
        if (!in_array((int)$old_album_id, $album_ids, true)) {
          self::reset_album_cover_if_orphaned((int)$old_album_id, $id);
        }
      }
    }

    // People: only update if explicitly provided in POST - NOW USING CPT + JUNCTION TABLES
    // NOTE: Do NOT sanitize JSON before decoding - sanitize individual values AFTER decode
    $people_post = isset($_POST['people[]']) ? wp_unslash($_POST['people[]']) : (isset($_POST['people']) ? wp_unslash($_POST['people']) : '');
    
    if (!empty($people_post)) {
      $people_names = [];
      
      if (is_array($people_post)) {
        // PHP array - sanitize each element
        $people_names = array_filter(array_map(function($item) { return trim(sanitize_text_field((string)$item)); }, $people_post));
      } else {
        // String: try JSON decode first, then sanitize each value
        $decoded = json_decode($people_post, true);
        if (is_array($decoded)) {
          // Sanitize each decoded value immediately before use
          $people_names = array_filter(array_map(function($item) { return trim(sanitize_text_field((string)$item)); }, $decoded));
        } else {
          // Fall back to comma-separated parsing
          $people_names = array_filter(array_map(function($item) { return trim(sanitize_text_field($item)); }, explode(',', $people_post)));
        }
      }
      $people_names = array_slice($people_names, 0, 50);
      // Filter out the empty marker
      $people_names = array_filter($people_names, fn($n) => $n !== '__EMPTY__');
      
      // VALIDATION: Check for duplicates within this save request (case-insensitive)
      $seen_people = [];
      foreach ($people_names as $name) {
        $name_lower = strtolower(trim($name));
        if (in_array($name_lower, $seen_people, true)) {
          // translators: %s is the duplicate person name
          wp_send_json_error(['message' => sprintf(__('Duplicate person name in this request: "%s"', 'heirloom-gallery'), $name)], 400);
        }
        $seen_people[] = $name_lower;
      }
      
      $person_ids = [];
      $newly_created_person_ids = []; // Track new people for collection assignment
      
      global $wpdb;
      foreach ($people_names as $name) {
        if ($name === '') continue;
        $name = sanitize_text_field($name);
        
        // Check if person exists (case-insensitive to prevent duplicates with different cases)
        $existing_id = $wpdb->get_var($wpdb->prepare(
          "SELECT ID FROM $wpdb->posts WHERE post_type = 'heirloom_person' AND LOWER(post_title) = LOWER(%s) AND post_status = 'publish' LIMIT 1",
          $name
        ));
        
        if ($existing_id) {
          $person_ids[] = (int)$existing_id;
        } else {
          // Create new person CPT post
          $person_id = wp_insert_post([
            'post_type' => 'heirloom_person',
            'post_title' => $name,
            'post_status' => 'publish',
            'post_author' => get_current_user_id(),
          ], true);
          
          if (!is_wp_error($person_id)) {
            $person_ids[] = (int)$person_id;
            $newly_created_person_ids[] = (int)$person_id;
          }
        }
      }
      
      // For newly created people, add them to restricted user's collections
      if (!empty($newly_created_person_ids)) {
        $current_user_id = get_current_user_id();
        
        if (HEIRGAPR_Auth::is_user_restricted($current_user_id)) {
          $user_collections = HEIRGAPR_Auth::get_user_restrictions($current_user_id);
          
          if (!empty($user_collections)) {
            $collection_people_table = $wpdb->prefix . 'heirloom_collection_people';
            
            foreach ($newly_created_person_ids as $person_id) {
              foreach ($user_collections as $collection_id) {
                $wpdb->insert(
                  $collection_people_table,
                  ['collection_id' => $collection_id, 'person_id' => $person_id],
                  ['%d', '%d']
                );
              }
            }
          }
        }
      }
      
      // Hidden preserve model: For restricted users, only modify tags within their scope
      $current_user_id = get_current_user_id();
      $is_user_restricted = HEIRGAPR_Auth::is_user_restricted($current_user_id);
      
      if ($is_user_restricted) {
        // Restricted user: only delete/modify tags in their allowed collections
        $user_collections = HEIRGAPR_Auth::get_user_restrictions($current_user_id);
        
        if (!empty($user_collections)) {
          // Get all existing person IDs for this image
          $existing_person_ids = self::_get_person_ids_for_image($id);
          
          // Get person IDs in their allowed collections
          $allowed_person_ids = self::_get_person_ids_in_collections($user_collections);
          
          // Find which existing people are deletable (within their scope)
          $deletable_person_ids = array_intersect($existing_person_ids, $allowed_person_ids);
          
          // Delete only tags within their scope
          if (!empty($deletable_person_ids)) {
            $junction_table = $wpdb->prefix . 'heirloom_person_images';
            foreach ($deletable_person_ids as $person_id) {
              $wpdb->delete(
                $junction_table,
                ['image_id' => $id, 'person_id' => $person_id],
                ['%d', '%d']
              );
            }
          }
          
          // Filter new people to only those in their allowed collections
          $person_ids_to_insert = array_intersect($person_ids, $allowed_person_ids);
          
          // Insert new selections (only those in their scope)
          foreach ($person_ids_to_insert as $person_id) {
            HEIRGAPR_Database::tag_image_to_person_cpt($id, $person_id);
          }
        }
        // If no allowed collections, do nothing (shouldn't happen but be safe)
      } else {
        // Unrestricted user: delete all and insert all (normal behavior)
        $wpdb->delete($wpdb->prefix . 'heirloom_person_images', ['image_id' => $id]);
        foreach ($person_ids as $person_id) {
          HEIRGAPR_Database::tag_image_to_person_cpt($id, $person_id);
        }
      }
    }

    // Save custom metadata fields
    // Hook: Allow add-ons to modify or intercept custom metadata before save
    // SECURITY: Sanitize POST data before passing to action hooks
    // Build a sanitized copy for add-ons to use instead of raw $_POST
    $sanitized_post_data = [
      'post_id' => isset($_POST['post_id']) ? absint(wp_unslash($_POST['post_id'])) : 0,
      'title' => isset($_POST['title']) ? sanitize_text_field(wp_unslash($_POST['title'])) : '',
      'caption' => isset($_POST['caption']) ? wp_kses_post(wp_unslash($_POST['caption'])) : '',
      'year' => isset($_POST['year']) ? sanitize_text_field(wp_unslash($_POST['year'])) : '',
      'location' => isset($_POST['location']) ? sanitize_text_field(wp_unslash($_POST['location'])) : '',
      'certainty' => isset($_POST['certainty']) ? sanitize_text_field(wp_unslash($_POST['certainty'])) : '',
      'fieldStructureHash' => isset($_POST['fieldStructureHash']) ? sanitize_text_field(wp_unslash($_POST['fieldStructureHash'])) : null,
      'custom_metadata' => isset($_POST['custom_metadata']) ? sanitize_text_field(wp_unslash($_POST['custom_metadata'])) : '',
    ];
    
    do_action('heirloom_before_save_custom_metadata', $id, $sanitized_post_data);
    
    // HASH VALIDATION: Check if field structure changed during editing
    // Skip check if no hash was sent (non-custom-fields users, older versions, etc.)
    $submitted_hash = isset($_POST['fieldStructureHash']) ? sanitize_text_field(wp_unslash($_POST['fieldStructureHash'])) : null;
    if (!empty($submitted_hash) && class_exists('HEIRGAPR_CustomMetadata')) {
      $current_hash = HEIRGAPR_CustomMetadata::get_field_structure_hash();
      
      if ($submitted_hash !== $current_hash) {
        HEIRGAPR_Logger::log('[HASH_MISMATCH] Field structure changed during editing', 'warning');
        wp_send_json_error([
          'message' => __('The field structure has been modified. Please reload the page and try again.', 'heirloom-gallery'),
          'type' => 'stale_field_structure'
        ], 409);
      }
    } else if ($submitted_hash) {
      HEIRGAPR_Logger::log('[HASH_CHECK_SKIPPED] HEIRGAPR_CustomMetadata class not available', 'info');
    }
    
    $custom_metadata_raw = isset($_POST['custom_metadata']) ? sanitize_text_field(wp_unslash($_POST['custom_metadata'])) : '';
    $custom_metadata = $custom_metadata_raw ? json_decode(stripslashes($custom_metadata_raw), true) : [];
    $custom_metadata = apply_filters('heirloom_custom_metadata_presave', $custom_metadata, $id);
    
    if (is_array($custom_metadata) && !empty($custom_metadata)) {
      foreach ($custom_metadata as $slug => $value) {
        $meta_key = HEIRGAPR_Core::CUSTOM_METADATA_PREFIX . $slug;
        $sanitized_value = sanitize_text_field((string)$value);
        
        // If value is empty or dash, delete the postmeta (treat as "unset")
        // Otherwise, save the value
        if ($sanitized_value === '' || $sanitized_value === '—') {
          delete_post_meta($id, $meta_key);
        } else {
          update_post_meta($id, $meta_key, $sanitized_value);
          
          // Lock the slug if this is the first data being saved
          $field = HEIRGAPR_CustomMetadata::get_field_by_slug($slug);
          if ($field && !$field->slug_lock) {
            HEIRGAPR_CustomMetadata::set_slug_lock($field->id);
          }
        }
      }
    }
    
    // Hook: Allow add-ons to act after custom metadata is saved
    do_action('heirloom_after_save_custom_metadata', $id, $custom_metadata);

    // Update modified info (skip for taxonomy-only updates to prevent invalidating main modal timestamp)
    // Only update if there are actual metadata changes
    if (!$taxonomy_only_update) {
      HEIRGAPR_Core::update_modified_info($id);
    }

    // Get updated post and modified info to return to client
    $updated_post = get_post($id);
    $new_post_modified = $updated_post ? $updated_post->post_modified : null;
    
    // Get who last modified the image for display
    $last_modified_by_id = get_post_meta($id, HEIRGAPR_Core::META_LAST_MODIFIED_BY, true);
    $last_modified_author = $last_modified_by_id ? HEIRGAPR_Core::get_user_display_handle($last_modified_by_id) : 'Unknown';
    
    // Format the modified date for display
    $modified_date_formatted = '';
    if ($updated_post) {
      $modified_date = new DateTime($updated_post->post_modified);
      $modified_date_formatted = $modified_date->format('F j, Y');  // e.g., "April 20, 2026"
    }

    wp_send_json_success([
      'message' => 'Saved',
      'post_modified' => $new_post_modified,
      'modified_date_formatted' => $modified_date_formatted,
      'modified_author' => $last_modified_author
    ]);
  }

  /**
   * AJAX: Rotate image 90 degrees counter-clockwise
   */
  public static function ajax_rotate_image() {
    check_ajax_referer('heirgapr_admin_nonce', 'security');
    
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_rotate_image');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }
    
    // Block unlogged-in users (public shares) from modifying images
    if (!is_user_logged_in()) {
      wp_send_json_error(['message' => __('You must be logged in to rotate images', 'heirloom-gallery')], 403);
    }
    
    $id = isset($_POST['id']) ? absint(wp_unslash($_POST['id'])) : 0;
    $expected_modified = isset($_POST['expected_modified']) ? sanitize_text_field(wp_unslash($_POST['expected_modified'])) : '';
    
    if ($id < 1) {
      wp_send_json_error(['message' => __('Invalid image ID', 'heirloom-gallery')], 400);
    }
    
    // Check that restricted user can access this image
    $user_id = get_current_user_id();
    if (!HEIRGAPR_Auth::user_can_access_image($user_id, $id)) {
      wp_send_json_error(['message' => __('You do not have access to this image', 'heirloom-gallery')], 403);
    }
    
    // Validate image (not deleted, exists, staleness check)
    $validation = HEIRGAPR_Utils::validate_image_for_operation($id, $expected_modified);
    if (!$validation['success']) {
      wp_send_json_error([
        'message' => $validation['error'],
        'type' => $validation['type'],
        'current_modified' => $validation['current_modified'] ?? null
      ]);
    }
    
    // Get image file paths
    $orig_path = get_post_meta($id, HEIRGAPR_Core::META_O, true);
    $thumb_hash = get_post_meta($id, HEIRGAPR_Core::META_THUMB_HASH, true);
    
    if (!$orig_path || !file_exists($orig_path)) {
      wp_send_json_error(['message' => __('Image file not found', 'heirloom-gallery')]);
    }
    
    // Rotate the original image
    if (!HEIRGAPR_Utils::rotate_image_file($orig_path)) {
      wp_send_json_error(['message' => __('Failed to rotate image', 'heirloom-gallery')]);
    }
    
    // Rotate the thumbnail if it exists
    if ($thumb_hash) {
      $uploads_dir = wp_upload_dir();
      $thumb_path = $uploads_dir['basedir'] . '/heirloom-gallery/gallery-thumbs/' . $thumb_hash . '.jpg';
      if (file_exists($thumb_path)) {
        HEIRGAPR_Utils::rotate_image_file($thumb_path);
      }
    }
    
    // Increment rotation count (0-3, wraps around)
    $current_rotation = (int)get_post_meta($id, HEIRGAPR_Core::META_ROTATION, true);
    $new_rotation = ($current_rotation + 1) % 4;
    update_post_meta($id, HEIRGAPR_Core::META_ROTATION, $new_rotation);
    
    // Update modified info (records who rotated the image and touches post_modified)
    HEIRGAPR_Core::update_modified_info($id);
    
    // Get updated post_modified
    $updated_post = get_post($id);
    $new_post_modified = $updated_post ? $updated_post->post_modified : null;
    
    // Get last modified author info for UI update
    $last_modified_user_id = (int)get_post_meta($id, HEIRGAPR_Core::META_LAST_MODIFIED_BY, true);
    $last_modified_author = $last_modified_user_id 
      ? HEIRGAPR_Core::get_user_display_handle($last_modified_user_id)
      : HEIRGAPR_Core::get_user_display_handle((int)$updated_post->post_author);
    
    $modified_date_formatted = $new_post_modified 
      ? wp_date('F j, Y', strtotime($new_post_modified))
      : null;
    
    wp_send_json_success([
      'message' => 'Image rotated successfully',
      'post_modified' => $new_post_modified,
      'modified_date_formatted' => $modified_date_formatted,
      'modified_author' => $last_modified_author
    ]);
  }

  /**
   * AJAX: Soft delete image (mark as deleted, not hard delete)
   */
  public static function ajax_soft_delete() {
    check_ajax_referer('heirgapr_admin_nonce', 'security');
    
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_soft_delete');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }

    $id = isset($_POST['id']) ? absint(wp_unslash($_POST['id'])) : 0;
    if ($id < 1) wp_send_json_error(['message'=>'Bad ID'], 400);
    
    // Check that restricted user can access this image
    $user_id = get_current_user_id();
    if (!HEIRGAPR_Auth::user_can_access_image($user_id, $id)) {
      wp_send_json_error(['message' => __('You do not have access to this image', 'heirloom-gallery')], 403);
    }
    
    // Clear any album covers that reference this image before soft deleting
    global $wpdb;
    heirloom_debug_log('[Cover Cleanup] Attempting to remove cover for image ' . $id);
    
    $query = $wpdb->prepare(
      "DELETE FROM {$wpdb->postmeta} 
       WHERE meta_key = 'heirgapr_album_cover_image_id' AND meta_value = %s",
      (string)$id
    );
    
    heirloom_debug_log('[Cover Cleanup] Query: ' . $query);
    
    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $query is prepared via $wpdb->prepare() above
    $result = $wpdb->query($query);
    
    heirloom_debug_log('[Cover Cleanup] Deletion result (rows affected): ' . $result);
    
    // Clear any person avatars that reference this image
    heirloom_debug_log('[Avatar Cleanup] Attempting to remove avatars for image ' . $id);
    
    $people = $wpdb->get_results(
      "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = 'heirgapr_avatar_url'"
    );
    
    foreach ($people as $person_row) {
      // Extract image ID from URL (format: ...&id=123&...)
      if (preg_match('/[&?]id=(\d+)/', $person_row->meta_value, $matches)) {
        $url_image_id = (int)$matches[1];
        if ($url_image_id === $id) {
          delete_post_meta($person_row->post_id, 'heirgapr_avatar_url');
          heirloom_debug_log('[Avatar Cleanup] Cleared avatar for person ' . $person_row->post_id);
        }
      }
    }
    
    // Delete any shares for this image
    heirloom_debug_log('[Shares Cleanup] Attempting to remove shares for image ' . $id);
    
    $wpdb->delete(
      $wpdb->prefix . 'heirloom_shares',
      [
        'type' => 'image',
        'target_id' => (int)$id
      ],
      ['%s', '%d']
    );
    
    heirloom_debug_log('[Shares Cleanup] Shares deleted for image ' . $id);
    
    update_post_meta($id, HEIRGAPR_Core::META_DEL, '1');
    
    wp_send_json_success(['message'=>'Soft deleted']);
  }

  /**
   * AJAX: Perform bulk image actions
   * Actions: remove (delete), restore, set-people, set-albums, set-location, set-date, clear-metadata
   * 
   * CONFLICT DETECTION:
   * - Deletion operations (remove/restore) are idempotent - no staleness check
   * - Metadata operations include staleness check - will skip if image modified by another user
   * - Deleted images are always skipped (can't edit deleted images)
   */
  public static function ajax_bulk_image_action() {
    check_ajax_referer('heirgapr_admin_nonce', 'security');
    
    $verification = HEIRGAPR_Auth::verify_ajax_request('heirgapr_bulk_image_action');
    if (!$verification['allowed']) {
      heirloom_debug_log('Bulk action rejected: ' . $verification['error']);
      wp_send_json_error(['message' => $verification['error']], 403);
    }
    
    // Block unlogged-in users (public shares) from modifying images
    if (!is_user_logged_in()) {
      wp_send_json_error(['message' => __('You must be logged in to perform bulk actions', 'heirloom-gallery')], 403);
    }
    
    $action_type = isset($_POST['action_type']) ? sanitize_key(wp_unslash($_POST['action_type'])) : '';
    $image_ids_raw = isset($_POST['image_ids']) ? sanitize_text_field(wp_unslash($_POST['image_ids'])) : '';
    $image_ids = $image_ids_raw ? array_map('intval', (array)json_decode(stripslashes($image_ids_raw), true) ?: []) : [];
    
    // Sanitize timestamps - each value is a string timestamp
    $timestamps_raw = json_decode(stripslashes(sanitize_text_field(wp_unslash($_POST['timestamps'] ?? '[]'))), true) ?: [];
    $timestamps = is_array($timestamps_raw) ? array_map('sanitize_text_field', $timestamps_raw) : [];
    
    heirloom_debug_log('[ajax_bulk_image_action] Processing bulk action', [
      'action' => $action_type,
      'image_count' => count($image_ids)
    ]);
    
    if (empty($image_ids)) {
      heirloom_debug_log('Bulk action rejected: no images selected');
      wp_send_json_error(['message' => __('No images selected', 'heirloom-gallery')], 400);
    }
    
    if (empty($action_type)) {
      heirloom_debug_log('Bulk action rejected: no action_type specified');
      wp_send_json_error(['message' => __('No action type specified', 'heirloom-gallery')], 400);
    }
    
    $valid_actions = ['remove', 'restore', 'set-people', 'set-albums', 'add-people', 'add-albums', 'set-location', 'set-date', 'clear-metadata'];
    if (!in_array($action_type, $valid_actions, true)) {
      heirloom_debug_log('Bulk action rejected: invalid action_type', ['action' => $action_type]);
      wp_send_json_error(['message' => __('Invalid action type', 'heirloom-gallery')], 400);
    }
    
    // Restore and remove (trash management) require can_manage_settings
    if (in_array($action_type, ['remove', 'restore'], true)) {
      if (!HEIRGAPR_Auth::user_can('can_manage_settings')) {
        heirloom_debug_log('Bulk action rejected: insufficient permissions for ' . $action_type);
        wp_send_json_error(['message' => __('You do not have permission to modify trash', 'heirloom-gallery')], 403);
      }
    }
    
    heirloom_debug_log('Processing bulk action', ['action' => $action_type, 'ids' => $image_ids]);
    
    $success = 0;
    $failed = 0;
    $errors = [];
    
    // Check if this is a hard delete (from trash) or soft delete (to trash)
    $is_trash_mode = isset($_POST['is_trash_mode']) ? rest_sanitize_boolean(wp_unslash($_POST['is_trash_mode'])) : false;
    
    // ===== REMOVE (Soft Delete or Hard Delete) - IDEMPOTENT, no staleness check =====
    if ($action_type === 'remove') {
      $user_id = get_current_user_id();
      foreach ($image_ids as $id) {
        // Check that user can access this image
        if (!HEIRGAPR_Auth::user_can_access_image($user_id, $id)) {
          $errors[] = ['id' => $id, 'error' => __('You do not have access to this image', 'heirloom-gallery'), 'type' => 'access_denied'];
          $failed++;
          continue;
        }
        
        if (get_post($id)) {
          if ($is_trash_mode) {
            // In trash view: permanently delete (hard delete) with file cleanup
            // Clear any album covers that reference this image
            global $wpdb;
            
            heirloom_debug_log('[Cover Cleanup] Hard deleting image ' . $id . ', removing covers...');
            
            $query = $wpdb->prepare(
              "DELETE FROM {$wpdb->postmeta} 
               WHERE meta_key = 'heirgapr_album_cover_image_id' AND meta_value = %s",
              (string)$id
            );
            
            heirloom_debug_log('[Cover Cleanup] Query: ' . $query);
            
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $query is prepared via $wpdb->prepare() above
            $result = $wpdb->query($query);
            
            heirloom_debug_log('[Cover Cleanup] Deletion result (rows affected): ' . $result);
            
            HEIRGAPR_Files::delete_image_files($id);
            $result = wp_delete_post($id, true);
            if ($result) {
              heirloom_debug_log('Image permanently deleted', ['id' => $id]);
              $success++;
            } else {
              $errors[] = ['id' => $id, 'error' => __('Failed to delete image', 'heirloom-gallery'), 'type' => 'delete_failed'];
              $failed++;
            }
          } else {
            // In normal view: send to trash (soft delete)
            // Clear any album covers that reference this image
            global $wpdb;
            
            heirloom_debug_log('[Cover Cleanup] Attempting to remove cover for image ' . $id);
            
            $query = $wpdb->prepare(
              "DELETE FROM {$wpdb->postmeta} 
               WHERE meta_key = 'heirgapr_album_cover_image_id' AND meta_value = %s",
              (string)$id
            );
            
            heirloom_debug_log('[Cover Cleanup] Query: ' . $query);
            
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $query is prepared via $wpdb->prepare() above
            $result = $wpdb->query($query);
            
            heirloom_debug_log('[Cover Cleanup] Deletion result (rows affected): ' . $result);
            
            // Clear any person avatars that reference this image
            heirloom_debug_log('[Avatar Cleanup] Attempting to remove avatars for image ' . $id);
            
            $people = $wpdb->get_results(
              "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = 'heirgapr_avatar_url'"
            );
            
            foreach ($people as $person_row) {
              // Extract image ID from URL (format: ...&id=123&...)
              if (preg_match('/[&?]id=(\d+)/', $person_row->meta_value, $matches)) {
                $url_image_id = (int)$matches[1];
                if ($url_image_id === $id) {
                  delete_post_meta($person_row->post_id, 'heirgapr_avatar_url');
                  heirloom_debug_log('[Avatar Cleanup] Cleared avatar for person ' . $person_row->post_id);
                }
              }
            }
            
            // Delete any shares for this image
            heirloom_debug_log('[Shares Cleanup] Attempting to remove shares for image ' . $id);
            
            $wpdb->delete(
              $wpdb->prefix . 'heirloom_shares',
              [
                'type' => 'image',
                'target_id' => (int)$id
              ],
              ['%s', '%d']
            );
            
            heirloom_debug_log('[Shares Cleanup] Shares deleted for image ' . $id);
            
            update_post_meta($id, HEIRGAPR_Core::META_DEL, '1');
            heirloom_debug_log('Image soft deleted', ['id' => $id]);
            $success++;
          }
        } else {
          $errors[] = ['id' => $id, 'error' => 'Image not found', 'type' => 'not_found'];
          $failed++;
        }
      }
    }
    // ===== RESTORE (Remove Soft Delete) - IDEMPOTENT, no staleness check =====
    elseif ($action_type === 'restore') {
      $user_id = get_current_user_id();
      foreach ($image_ids as $id) {
        // Check that user can access this image
        if (!HEIRGAPR_Auth::user_can_access_image($user_id, $id)) {
          $errors[] = ['id' => $id, 'error' => __('You do not have access to this image', 'heirloom-gallery'), 'type' => 'access_denied'];
          $failed++;
          continue;
        }
        
        if (get_post($id)) {
          delete_post_meta($id, HEIRGAPR_Core::META_DEL);
          wp_update_post([
            'ID' => $id,
            'post_modified' => current_time('mysql'),
            'post_modified_gmt' => current_time('mysql', true)
          ]);
          $success++;
        } else {
          $errors[] = ['id' => $id, 'error' => 'Image not found', 'type' => 'not_found'];
          $failed++;
        }
      }
    }
    // ===== ADD-PEOPLE (Tag People - Keep Existing) - WITH STALENESS CHECK =====
    elseif ($action_type === 'add-people') {
      $people_raw = sanitize_text_field(wp_unslash($_POST['people'] ?? '[]'));
      $people_json = stripslashes($people_raw);
      HEIRGAPR_Logger::log('[heirgapr Bulk Add People] Raw people JSON: ' . $people_json);
      
      $people_names = json_decode($people_json, true);
      if (!is_array($people_names)) $people_names = [];
      $people_names = array_filter($people_names, function($p) { return trim($p) !== ''; });
      HEIRGAPR_Logger::log('[heirgapr Bulk Add People] Processing ' . count($people_names) . ' people for ' . count($image_ids) . ' images');
      
      // Find or create person CPT posts
      $person_ids = [];
      global $wpdb;
      foreach ($people_names as $name) {
        $name = sanitize_text_field($name);
        
        $existing_id = $wpdb->get_var($wpdb->prepare(
          "SELECT ID FROM $wpdb->posts WHERE post_type = 'heirloom_person' AND post_title = %s AND post_status = 'publish' LIMIT 1",
          $name
        ));
        
        if ($existing_id) {
          $person_ids[] = (int)$existing_id;
        } else {
          $person_id = wp_insert_post([
            'post_type' => 'heirloom_person',
            'post_title' => $name,
            'post_status' => 'publish',
            'post_author' => get_current_user_id(),
          ], true);
          
          if (!is_wp_error($person_id)) {
            $person_ids[] = (int)$person_id;
          }
        }
      }
      
      // Tag images to people via junction table (ADD mode: keep existing)
      $user_id = get_current_user_id();
      foreach ($image_ids as $id) {
        // Check that user can access this image
        if (!HEIRGAPR_Auth::user_can_access_image($user_id, $id)) {
          $errors[] = ['id' => $id, 'error' => __('You do not have access to this image', 'heirloom-gallery'), 'type' => 'access_denied'];
          $failed++;
          continue;
        }
        
        $expected_modified = isset($timestamps[$id]) ? $timestamps[$id] : null;
        $validation = HEIRGAPR_Utils::validate_image_for_operation($id, $expected_modified, true);
        
        if (!$validation['success']) {
          HEIRGAPR_Logger::log('[heirgapr Bulk Add People] Validation failed for image ' . $id . ': ' . $validation['error']);
          $errors[] = ['id' => $id, 'error' => $validation['error'], 'type' => $validation['type']];
          $failed++;
          continue;
        }
        
        // Get existing person tags for this image
        $existing_person_ids = $wpdb->get_col($wpdb->prepare(
          "SELECT DISTINCT person_id FROM {$wpdb->prefix}heirloom_person_images WHERE image_id = %d",
          $id
        ));
        $existing_person_ids = array_map('intval', (array)$existing_person_ids);
        HEIRGAPR_Logger::log('[heirgapr Bulk Add People] Image ' . $id . ' has ' . count($existing_person_ids) . ' existing people');
        
        // Add only new person tags (avoid duplicates)
        foreach ($person_ids as $person_id) {
          if (!in_array($person_id, $existing_person_ids)) {
            HEIRGAPR_Logger::log('[heirgapr Bulk Add People] Adding person ' . $person_id . ' to image ' . $id);
            HEIRGAPR_Database::tag_image_to_person_cpt($id, $person_id);
          } else {
            HEIRGAPR_Logger::log('[heirgapr Bulk Add People] Person ' . $person_id . ' already tagged to image ' . $id . ', skipping');
          }
        }
        
        wp_update_post(['ID' => $id, 'post_modified' => current_time('mysql'), 'post_modified_gmt' => current_time('mysql', true)]);
        $success++;
      }
      HEIRGAPR_Logger::log('[heirgapr Bulk Add People] Complete - ' . $success . ' images updated');
    }
    
    // ===== SET-PEOPLE (Tag People) - WITH STALENESS CHECK =====
    elseif ($action_type === 'set-people') {
      $people_raw = sanitize_text_field(wp_unslash($_POST['people'] ?? '[]'));
      $people_json = stripslashes($people_raw);
      
      $people_names = json_decode($people_json, true);
      
      if (!is_array($people_names)) $people_names = [];
      $people_names = array_filter($people_names, function($p) { return trim($p) !== ''; });
      
      // Find or create person CPT posts
      $person_ids = [];
      global $wpdb;
      foreach ($people_names as $name) {
        $name = sanitize_text_field($name);
        
        // Check if person exists as CPT post - use direct query since get_posts() doesn't support 'title' parameter
        $existing_id = $wpdb->get_var($wpdb->prepare(
          "SELECT ID FROM $wpdb->posts WHERE post_type = 'heirloom_person' AND post_title = %s AND post_status = 'publish' LIMIT 1",
          $name
        ));
        
        if ($existing_id) {
          $person_ids[] = (int)$existing_id;
        } else {
          // Create new person CPT post
          $person_id = wp_insert_post([
            'post_type' => 'heirloom_person',
            'post_title' => $name,
            'post_status' => 'publish',
            'post_author' => get_current_user_id(),
          ], true);
          
          if (!is_wp_error($person_id)) {
            $person_ids[] = (int)$person_id;
          }
        }
      }
      
      // Tag images to people via junction table
      $user_id = get_current_user_id();
      foreach ($image_ids as $id) {
        // Check that user can access this image
        if (!HEIRGAPR_Auth::user_can_access_image($user_id, $id)) {
          $errors[] = ['id' => $id, 'error' => __('You do not have access to this image', 'heirloom-gallery'), 'type' => 'access_denied'];
          $failed++;
          continue;
        }
        
        $expected_modified = isset($timestamps[$id]) ? $timestamps[$id] : null;
        $validation = HEIRGAPR_Utils::validate_image_for_operation($id, $expected_modified, true);
        
        if (!$validation['success']) {
          $errors[] = ['id' => $id, 'error' => $validation['error'], 'type' => $validation['type']];
          $failed++;
          continue;
        }
        
        // Clear existing person tags for this image from junction table
        $delete_count = $wpdb->delete($wpdb->prefix . 'heirloom_person_images', ['image_id' => $id]);
        
        // Add new person tags via junction table
        foreach ($person_ids as $person_id) {
          $tag_result = HEIRGAPR_Database::tag_image_to_person_cpt($id, $person_id);
          if (!$tag_result) {
            // Silent failure - continue processing
          }
        }
        
        $update_result = wp_update_post(['ID' => $id, 'post_modified' => current_time('mysql'), 'post_modified_gmt' => current_time('mysql', true)]);
        
        $success++;
      }
    }
    // ===== ADD-ALBUMS (Tag Albums - Keep Existing) - WITH STALENESS CHECK - NOW USING CPT + JUNCTION TABLES =====
    elseif ($action_type === 'add-albums') {
      $albums_raw = sanitize_text_field(wp_unslash($_POST['albums'] ?? '[]'));
      $albums_json = stripslashes($albums_raw);
      
      $album_names = json_decode($albums_json, true);
      if (!is_array($album_names)) $album_names = [];
      $album_names = array_filter($album_names, function($a) { return trim($a) !== ''; });
      
      // Find or create album CPT posts
      $album_ids = [];
      global $wpdb;
      foreach ($album_names as $name) {
        $name = sanitize_text_field($name);
        
        $existing_id = $wpdb->get_var($wpdb->prepare(
          "SELECT ID FROM $wpdb->posts WHERE post_type = 'heirloom_album' AND post_title = %s AND post_status = 'publish' LIMIT 1",
          $name
        ));
        
        if ($existing_id) {
          $album_ids[] = (int)$existing_id;
        } else {
          $album_id = wp_insert_post([
            'post_type' => 'heirloom_album',
            'post_title' => $name,
            'post_status' => 'publish',
            'post_author' => get_current_user_id(),
          ], true);
          
          if (!is_wp_error($album_id)) {
            $album_ids[] = (int)$album_id;
          }
        }
      }
      
      // Tag images to albums via junction table (ADD mode: keep existing)
      $user_id = get_current_user_id();
      foreach ($image_ids as $id) {
        // Check that user can access this image
        if (!HEIRGAPR_Auth::user_can_access_image($user_id, $id)) {
          $errors[] = ['id' => $id, 'error' => __('You do not have access to this image', 'heirloom-gallery'), 'type' => 'access_denied'];
          $failed++;
          continue;
        }
        
        $expected_modified = isset($timestamps[$id]) ? $timestamps[$id] : null;
        $validation = HEIRGAPR_Utils::validate_image_for_operation($id, $expected_modified, true);
        
        if (!$validation['success']) {
          $errors[] = ['id' => $id, 'error' => $validation['error'], 'type' => $validation['type']];
          $failed++;
          continue;
        }
        
        // Get existing album tags for this image
        $existing_album_ids = $wpdb->get_col($wpdb->prepare(
          "SELECT DISTINCT album_id FROM {$wpdb->prefix}heirloom_album_images WHERE image_id = %d",
          $id
        ));
        $existing_album_ids = array_map('intval', (array)$existing_album_ids);
        
        // Add only new album tags (avoid duplicates)
        foreach ($album_ids as $album_id) {
          if (!in_array($album_id, $existing_album_ids)) {
            HEIRGAPR_Database::tag_image_to_album_cpt($id, $album_id);
          }
        }
        
        // If we just added regular albums to an image that was in unorganized, remove from unorganized
        // (image should only be in regular albums OR unorganized, never both)
        $newly_added_regular_albums = array_diff($album_ids, $existing_album_ids);
        if (!empty($newly_added_regular_albums)) {
          // Check if image is in any unorganized album and remove it
          $current_unorganized = $wpdb->get_col($wpdb->prepare(
            "SELECT ai.album_id FROM {$wpdb->prefix}heirloom_album_images ai
             INNER JOIN {$wpdb->prefix}postmeta pm ON ai.album_id = pm.post_id
             WHERE ai.image_id = %d AND pm.meta_key = %s AND pm.meta_value = '1'",
            $id,
            HEIRGAPR_Core::META_ALBUM_IS_UNORGANIZED
          ));
          
          if (!empty($current_unorganized)) {
            foreach ((array)$current_unorganized as $unorganized_id) {
              $wpdb->delete($wpdb->prefix . 'heirloom_album_images', [
                'image_id' => $id,
                'album_id' => (int)$unorganized_id
              ]);
            }
          }
        }
        
        wp_update_post(['ID' => $id, 'post_modified' => current_time('mysql'), 'post_modified_gmt' => current_time('mysql', true)]);
        $success++;
      }
      HEIRGAPR_Logger::log('[heirgapr Bulk Add Albums] Complete - ' . $success . ' images updated');
    }
    
    // ===== SET-ALBUMS (Tag Albums) - WITH STALENESS CHECK - NOW USING CPT + JUNCTION TABLES =====
    elseif ($action_type === 'set-albums') {
      $albums_raw = sanitize_text_field(wp_unslash($_POST['albums'] ?? '[]'));
      $albums_json = stripslashes($albums_raw);
      
      $album_names = json_decode($albums_json, true);
      
      if (!is_array($album_names)) $album_names = [];
      $album_names = array_filter($album_names, function($a) { return trim($a) !== ''; });
      
      // Find or create album CPT posts
      $album_ids = [];
      global $wpdb;
      foreach ($album_names as $name) {
        $name = sanitize_text_field($name);
        
        // Check if album exists as CPT post - use direct query since get_posts() doesn't support 'title' parameter
        $existing_id = $wpdb->get_var($wpdb->prepare(
          "SELECT ID FROM $wpdb->posts WHERE post_type = 'heirloom_album' AND post_title = %s AND post_status = 'publish' LIMIT 1",
          $name
        ));
        
        if ($existing_id) {
          $album_ids[] = (int)$existing_id;
        } else {
          // Create new album CPT post
          $album_id = wp_insert_post([
            'post_type' => 'heirloom_album',
            'post_title' => $name,
            'post_status' => 'publish',
            'post_author' => get_current_user_id(),
          ], true);
          
          if (!is_wp_error($album_id)) {
            $album_ids[] = (int)$album_id;
          }
        }
      }
      
      // Tag images to albums via junction table
      $user_id = get_current_user_id();
      foreach ($image_ids as $id) {
        // Check that user can access this image
        if (!HEIRGAPR_Auth::user_can_access_image($user_id, $id)) {
          $errors[] = ['id' => $id, 'error' => __('You do not have access to this image', 'heirloom-gallery'), 'type' => 'access_denied'];
          $failed++;
          continue;
        }
        
        $expected_modified = isset($timestamps[$id]) ? $timestamps[$id] : null;
        $validation = HEIRGAPR_Utils::validate_image_for_operation($id, $expected_modified, true);
        
        if (!$validation['success']) {
          $errors[] = ['id' => $id, 'error' => $validation['error'], 'type' => $validation['type']];
          $failed++;
          continue;
        }
        
        // Get old albums before deleting (to check covers)
        global $wpdb;
        $old_albums = $wpdb->get_col($wpdb->prepare(
          "SELECT DISTINCT album_id FROM {$wpdb->prefix}heirloom_album_images WHERE image_id = %d",
          $id
        ));
        
        // Clear existing album tags for this image from junction table
        $delete_count = $wpdb->delete($wpdb->prefix . 'heirloom_album_images', ['image_id' => $id]);
        
        // Check and reset covers for any albums this image is being removed from
        foreach ((array)$old_albums as $old_album_id) {
          self::reset_album_cover_if_orphaned((int)$old_album_id, $id);
        }
        
        // Add new album tags via junction table
        foreach ($album_ids as $album_id) {
          $tag_result = HEIRGAPR_Database::tag_image_to_album_cpt($id, $album_id);
          if (!$tag_result) {
            // Silent failure - continue processing
          }
        }
        
        // If image has no albums, handle default placement for restricted users
        if (empty($album_ids)) {
          $current_user_id = get_current_user_id();
          
          if (HEIRGAPR_Auth::is_user_restricted($current_user_id)) {
            // Restricted user: place in their default collection's unorganized album
            // Default collection = MIN collection_id from their restrictions
            $user_restrictions = HEIRGAPR_Auth::get_user_restrictions($current_user_id);
            
            if (!empty($user_restrictions)) {
              $default_collection_id = min($user_restrictions);
              $unorganized_album = HEIRGAPR_Database::get_unorganized_album($default_collection_id);
              
              if ($unorganized_album) {
                HEIRGAPR_Database::tag_image_to_album_cpt($id, $unorganized_album->ID);
              }
            }
          }
          // Unrestricted user: image stays in main pile (no albums, no collection)
        }

        
        $update_result = wp_update_post(['ID' => $id, 'post_modified' => current_time('mysql'), 'post_modified_gmt' => current_time('mysql', true)]);
        
        $success++;
      }
    }
    // ===== SET-LOCATION - WITH STALENESS CHECK =====
    elseif ($action_type === 'set-location') {
      $location = sanitize_text_field(wp_unslash($_POST['location'] ?? ''));
      $user_id = get_current_user_id();
      foreach ($image_ids as $id) {
        // Check that user can access this image
        if (!HEIRGAPR_Auth::user_can_access_image($user_id, $id)) {
          $errors[] = ['id' => $id, 'error' => __('You do not have access to this image', 'heirloom-gallery'), 'type' => 'access_denied'];
          $failed++;
          continue;
        }
        
        $expected_modified = isset($timestamps[$id]) ? $timestamps[$id] : null;
        $validation = HEIRGAPR_Utils::validate_image_for_operation($id, $expected_modified, true);
        
        if (!$validation['success']) {
          $errors[] = ['id' => $id, 'error' => $validation['error'], 'type' => $validation['type']];
          $failed++;
          continue;
        }
        
        update_post_meta($id, HEIRGAPR_Core::META_LOC, $location);
        wp_update_post(['ID' => $id, 'post_modified' => current_time('mysql'), 'post_modified_gmt' => current_time('mysql', true)]);
        $success++;
      }
    }
    // ===== SET-DATE - WITH STALENESS CHECK =====
    elseif ($action_type === 'set-date') {
      $date_raw = isset($_POST['date']) ? sanitize_text_field(wp_unslash($_POST['date'])) : '';
      $date_raw = trim($date_raw);
      heirloom_debug_log('Bulk set-date action', ['date_raw' => $date_raw]);
      
      $year = -1;
      $is_full_date = false;
      
      if ($date_raw !== '') {
        // Check if it's just a year (4 digits) or full date (YYYY-MM-DD)
        if (preg_match('/^\d{4}$/', $date_raw)) {
          $year = (int)$date_raw;
          $is_full_date = false;
        } else if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date_raw)) {
          // Full date format
          $parts = explode('-', $date_raw);
          $year = isset($parts[0]) ? (int)$parts[0] : -1;
          $is_full_date = true;
        } else {
          // Invalid format
          wp_send_json_error(['message' => __('Invalid date format. Use YYYY or YYYY-MM-DD', 'heirloom-gallery')], 400);
        }
        
        if ($year > (int)gmdate('Y')) {
          wp_send_json_error(['message' => __('Year cannot be in the future', 'heirloom-gallery')], 400);
        }
      }
      
      heirloom_debug_log('Bulk set-date parsed', ['year' => $year, 'is_full_date' => $is_full_date, 'date_raw' => $date_raw]);
      
      $user_id = get_current_user_id();
      foreach ($image_ids as $id) {
        // Check that user can access this image
        if (!HEIRGAPR_Auth::user_can_access_image($user_id, $id)) {
          $errors[] = ['id' => $id, 'error' => __('You do not have access to this image', 'heirloom-gallery'), 'type' => 'access_denied'];
          $failed++;
          continue;
        }
        
        $expected_modified = isset($timestamps[$id]) ? $timestamps[$id] : null;
        $validation = HEIRGAPR_Utils::validate_image_for_operation($id, $expected_modified, true);
        
        if (!$validation['success']) {
          $errors[] = ['id' => $id, 'error' => $validation['error'], 'type' => $validation['type']];
          $failed++;
          continue;
        }
        
        // Set year (always)
        update_post_meta($id, HEIRGAPR_Core::META_YEAR, $year);
        
        // For full dates, store the full date string and set flag; for year-only, clear full date
        if ($is_full_date) {
          // Store full date as YYYY-MM-DD string
          update_post_meta($id, 'heirgapr_date', $date_raw);
          // Set flag to indicate full date mode
          update_post_meta($id, 'heirgapr_full_date', 1);
        } else {
          // Clear full date for year-only mode
          delete_post_meta($id, 'heirgapr_date');
          // Set flag to indicate year-only mode
          update_post_meta($id, 'heirgapr_full_date', 0);
        }
        
        // Recompute heirgapr_date_truth for sorting by photo date
        HEIRGAPR_Files::compute_and_save_date_truth($id);
        HEIRGAPR_Logger::log('[heirgapr Bulk Set-Date] Computed heirgapr_date_truth for image ' . $id);
        
        wp_update_post(['ID' => $id, 'post_modified' => current_time('mysql'), 'post_modified_gmt' => current_time('mysql', true)]);
        $success++;
      }
    }
    // ===== CLEAR-METADATA - WITH STALENESS CHECK =====
    elseif ($action_type === 'clear-metadata') {
      // Define metadata keys to PRESERVE (system metadata that keeps images functional)
      $preserve_keys = [
        HEIRGAPR_Core::META_O,               // heirgapr_priv_orig_path - original image file path (essential for serve-image.php)
        HEIRGAPR_Core::META_THUMB_HASH,      // heirgapr_thumb_hash - thumbnail filename (essential for thumbnail serving)
        HEIRGAPR_Core::META_ORIG_HASH,       // heirgapr_orig_hash - original UUID (essential for serve-image.php)
        HEIRGAPR_Core::META_HASH,            // heirgapr_sha1 - duplicate detection (prevents re-uploading same file)
        HEIRGAPR_Core::META_LAST_MODIFIED_BY, // heirgapr_last_modified_by - tracks who last edited
        HEIRGAPR_Core::META_DEL,             // heirgapr_is_deleted - soft-delete marker
      ];
      
      $user_id = get_current_user_id();
      foreach ($image_ids as $id) {
        // Check that user can access this image
        if (!HEIRGAPR_Auth::user_can_access_image($user_id, $id)) {
          $errors[] = ['id' => $id, 'error' => __('You do not have access to this image', 'heirloom-gallery'), 'type' => 'access_denied'];
          $failed++;
          continue;
        }
        
        $expected_modified = isset($timestamps[$id]) ? $timestamps[$id] : null;
        $validation = HEIRGAPR_Utils::validate_image_for_operation($id, $expected_modified, true);
        
        if (!$validation['success']) {
          $errors[] = ['id' => $id, 'error' => $validation['error'], 'type' => $validation['type']];
          $failed++;
          continue;
        }
        
        // Get all metadata for this image
        $all_meta = get_post_meta($id);
        
        // Delete all metadata EXCEPT preserved keys
        foreach ($all_meta as $meta_key => $meta_values) {
          // Skip preserved system metadata
          if (in_array($meta_key, $preserve_keys, true)) {
            continue;
          }
          
          // Delete this metadata key (all values)
          delete_post_meta($id, $meta_key);
        }
        
        // Clear people and albums via CPT junction tables (not taxonomies)
        global $wpdb;
        $wpdb->delete($wpdb->prefix . 'heirloom_person_images', ['image_id' => $id]);
        
        // For albums: preserve collection uploads albums (system access links)
        $all_albums = $wpdb->get_col($wpdb->prepare(
          "SELECT album_id FROM {$wpdb->prefix}heirloom_album_images WHERE image_id = %d",
          $id
        ));
        
        // Identify which albums are collection uploads albums (system, not user-facing)
        $unorganized_albums_to_preserve = [];
        foreach ((array)$all_albums as $album_id) {
          if (HEIRGAPR_Database::is_unorganized_album($album_id)) {
            $unorganized_albums_to_preserve[] = (int)$album_id;
          }
        }
        
        // Delete ALL album associations
        $wpdb->delete($wpdb->prefix . 'heirloom_album_images', ['image_id' => $id]);
        
        // Restore unorganized albums (preserve access via collections)
        foreach ($unorganized_albums_to_preserve as $unorganized_album_id) {
          HEIRGAPR_Database::tag_image_to_album_cpt($id, $unorganized_album_id);
        }
        
        // Update post modified timestamp
        wp_update_post(['ID' => $id, 'post_modified' => current_time('mysql'), 'post_modified_gmt' => current_time('mysql', true)]);
        $success++;
      }
    }
    
    $response = ['success' => $success, 'failed' => $failed, 'total' => count($image_ids), 'errors' => $errors];
    heirloom_debug_log('Bulk action complete', ['action' => $action_type, 'response' => $response]);
    wp_send_json_success($response);
  }

  // ========================================
  // VALIDATION HANDLERS
  // ========================================

  public static function ajax_validate_bulk_location() {
    check_ajax_referer('heirgapr_admin_nonce', 'security');
    
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_validate_bulk_location');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }

    return HEIRGAPR_Utils::ajax_validate_bulk_location();
  }

  public static function ajax_validate_bulk_date() {
    check_ajax_referer('heirgapr_admin_nonce', 'security');
    
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_validate_bulk_date');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }

    return HEIRGAPR_Utils::ajax_validate_bulk_date();
  }

  public static function ajax_validate_bulk_people() {
    check_ajax_referer('heirgapr_admin_nonce', 'security');
    
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_validate_bulk_people');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }

    return HEIRGAPR_Utils::ajax_validate_bulk_people();
  }

  public static function ajax_validate_bulk_albums() {
    check_ajax_referer('heirgapr_admin_nonce', 'security');
    
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_validate_bulk_albums');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }

    return HEIRGAPR_Utils::ajax_validate_bulk_albums();
  }

  // ========================================
  // DATA RETRIEVAL HANDLERS
  // ========================================

  public static function ajax_get_locations() {
    // Explicit nonce check for WordPress.org compliance
    $nonce_verified = check_ajax_referer(
      is_user_logged_in() ? 'heirgapr_admin_nonce' : 'heirgapr_public_nonce',
      'security',
      false
    );
    if (!$nonce_verified) {
      wp_send_json_error(['message' => __('Security check failed', 'heirloom-gallery')], 403);
    }
    
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_get_locations');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }

    $search = sanitize_text_field(wp_unslash($_POST['search'] ?? ''));
    $user_id = get_current_user_id();
    $is_restricted = HEIRGAPR_Auth::is_user_restricted($user_id);
    
    global $wpdb;
    
    if ($is_restricted) {
      // Restricted user: only get locations from images in allowed collections
      $restrictions = HEIRGAPR_Auth::get_user_restrictions($user_id);
      if (empty($restrictions)) {
        wp_send_json_success(['locations' => []]);
        return;
      }
      
      $collection_ids_sql = implode(',', array_map('intval', $restrictions));
      $album_junction = $wpdb->prefix . 'heirloom_album_images';
      $collection_junction = $wpdb->prefix . 'heirloom_collection_albums';
      
      // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $collection_ids_sql and subquery are properly constructed
      $locations = $wpdb->get_col($wpdb->prepare("
        SELECT DISTINCT pm.meta_value
        FROM {$wpdb->postmeta} pm
        INNER JOIN {$album_junction} ai ON pm.post_id = ai.image_id
        INNER JOIN {$collection_junction} ca ON ai.album_id = ca.album_id
        WHERE pm.meta_key = %s 
          AND pm.meta_value != ''
          AND pm.meta_value LIKE %s
          AND ca.collection_id IN ($collection_ids_sql)
        ORDER BY pm.meta_value ASC
        LIMIT 20
      ", HEIRGAPR_Core::META_LOC, '%' . $wpdb->esc_like($search) . '%'));
    } else {
      // Unrestricted user: get all locations
      $locations = $wpdb->get_col($wpdb->prepare("
        SELECT DISTINCT meta_value
        FROM {$wpdb->postmeta}
        WHERE meta_key = %s 
          AND meta_value != ''
          AND meta_value LIKE %s
        ORDER BY meta_value ASC
        LIMIT 20
      ", HEIRGAPR_Core::META_LOC, '%' . $wpdb->esc_like($search) . '%'));
    }
    
    wp_send_json_success(['locations' => $locations ?: []]);
  }

  public static function ajax_get_limits() {
    // Explicit nonce check for WordPress.org compliance
    $nonce_verified = check_ajax_referer(
      is_user_logged_in() ? 'heirgapr_admin_nonce' : 'heirgapr_public_nonce',
      'security',
      false
    );
    if (!$nonce_verified) {
      wp_send_json_error(['message' => __('Security check failed', 'heirloom-gallery')], 403);
    }
    
    wp_send_json_success([
      'currentAlbums' => HEIRGAPR_Database::count_albums_cpt(),
      'currentPeople' => HEIRGAPR_Database::count_people_cpt(),
      'enableImageRecovery' => true,
      'enableLikes' => (bool)get_option('heirgapr_enable_likes', HEIRGAPR_Dashboard::get_setting_default('enable_likes')),
      'enableComments' => (bool)get_option('heirgapr_enable_comments', HEIRGAPR_Dashboard::get_setting_default('enable_comments')),
    ]);
  }

  /**
   * AJAX: Get checkout URL
   * Placeholder for now - add-ons will have separate upgrade flows
   */
  public static function ajax_get_checkout_url() {
    HEIRGAPR_Auth::verify_ajax_request('heirgapr_get_checkout_url');
    $checkout_url = '#';
    wp_send_json_success(['checkout_url' => $checkout_url]);
  }

  public static function ajax_save_gallery_slider_position() {
    // Explicit nonce check for WordPress.org compliance
    $nonce_verified = check_ajax_referer(
      is_user_logged_in() ? 'heirgapr_admin_nonce' : 'heirgapr_public_nonce',
      'security',
      false
    );
    if (!$nonce_verified) {
      wp_send_json_error(['message' => __('Security check failed', 'heirloom-gallery')], 403);
    }
    
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_save_gallery_slider_position');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }
    
    // Only logged-in users can save preferences
    if (!is_user_logged_in()) {
      wp_send_json_success(['position' => 170]);
      return;
    }
    
    $position = isset($_POST['position']) ? absint(wp_unslash($_POST['position'])) : 170;
    
    // Validate position is in valid range
    if ($position < 100 || $position > 300) {
      $position = 170;
    }
    
    update_user_meta(get_current_user_id(), 'HEIRGAPR_Gallery_thumb_slider_position', $position);
    
    wp_send_json_success(['position' => $position]);
  }

  public static function ajax_get_gallery_slider_position() {
    // Public endpoint - requires nonce verification
    $nonce = isset($_REQUEST['security']) ? sanitize_text_field(wp_unslash($_REQUEST['security'])): null;
    $nonce_action = is_user_logged_in() ? 'heirgapr_admin_nonce' : 'heirgapr_public_nonce';
    if (!$nonce || !wp_verify_nonce($nonce, $nonce_action)) {
      wp_send_json_error(['message' => __('Security check failed', 'heirloom-gallery')], 403);
    }
    
    // If not logged in, return default position
    if (!is_user_logged_in()) {
      wp_send_json_success(['position' => 170]);
      return;
    }
    
    $position = (int)get_user_meta(get_current_user_id(), 'HEIRGAPR_Gallery_thumb_slider_position', true);
    
    // Default to 170 if not set, or if invalid
    if (!$position || $position < 100 || $position > 300) {
      $position = 170;
    }
    
    wp_send_json_success(['position' => $position]);
  }

  public static function ajax_save_gallery_sort_order() {
    // Explicit nonce check for WordPress.org compliance
    $nonce_verified = check_ajax_referer(
      is_user_logged_in() ? 'heirgapr_admin_nonce' : 'heirgapr_public_nonce',
      'security',
      false
    );
    if (!$nonce_verified) {
      wp_send_json_error(['message' => __('Security check failed', 'heirloom-gallery')], 403);
    }
    
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_save_gallery_sort_order');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }
    
    // Only logged-in users can save preferences
    if (!is_user_logged_in()) {
      wp_send_json_success(['sort' => 'post_date_desc']);
      return;
    }
    
    $sort_value = isset($_POST['sort']) ? sanitize_text_field(wp_unslash($_POST['sort'])) : 'post_date_desc';
    
    // Validate sort value is one of the allowed options
    $allowed_sorts = ['post_date_desc', 'post_date_asc', 'photo_date_desc', 'photo_date_asc', 'views_desc'];
    if (!in_array($sort_value, $allowed_sorts)) {
      $sort_value = 'post_date_desc';
    }
    
    $result = update_user_meta(get_current_user_id(), 'HEIRGAPR_Gallery_sort_preference', $sort_value);
    
    wp_send_json_success(['sort' => $sort_value]);
  }

  public static function ajax_get_gallery_sort_order() {
    check_ajax_referer('heirgapr_admin_nonce', 'security', false);
    
    // Public endpoint - requires nonce verification
    $nonce = isset($_REQUEST['security']) ? sanitize_text_field(wp_unslash($_REQUEST['security'])): null;
    $nonce_action = is_user_logged_in() ? 'heirgapr_admin_nonce' : 'heirgapr_public_nonce';
    if (!$nonce || !wp_verify_nonce($nonce, $nonce_action)) {
      wp_send_json_error(['message' => __('Security check failed', 'heirloom-gallery')], 403);
    }
    
    $allowed_sorts = ['post_date_desc', 'post_date_asc', 'photo_date_desc', 'photo_date_asc', 'views_desc'];
    
    // For non-logged-in users, always use site-wide default
    if (!is_user_logged_in()) {
      $sort_value = get_option('heirgapr_gallery_sort_order', 'post_date_desc');
      if (!in_array($sort_value, $allowed_sorts)) {
        $sort_value = 'post_date_desc';
      }
      wp_send_json_success(['sort' => $sort_value]);
      return;
    }
    
    // For logged-in users: 1. Try user's saved preference
    $sort_value = get_user_meta(get_current_user_id(), 'HEIRGAPR_Gallery_sort_preference', true);
    
    // 2. If user hasn't set a preference, use site-wide default
    if (!$sort_value || !in_array($sort_value, $allowed_sorts)) {
      $sort_value = get_option('heirgapr_gallery_sort_order', 'post_date_desc');
    }
    
    // 3. Validate and fall back to post_date_desc if invalid
    if (!in_array($sort_value, $allowed_sorts)) {
      $sort_value = 'post_date_desc';
    }
    
    wp_send_json_success(['sort' => $sort_value]);
  }

  public static function ajax_get_appearance_settings() {
    check_ajax_referer('heirgapr_admin_nonce', 'security', false);
    
    // Public endpoint - fetch appearance settings for gallery display
    $settings = [
      'empty_field_display' => get_option('heirgapr_empty_field_display', 'show_dash'),
      'show_breadcrumbs' => get_option('heirgapr_show_breadcrumbs', true),
      'show_gallery_filters' => get_option('heirgapr_show_gallery_filters', true),
    ];
    
    wp_send_json_success($settings);
  }

  public static function ajax_get_people() {
    // Explicit nonce check for WordPress.org compliance
    $nonce_verified = check_ajax_referer(
      is_user_logged_in() ? 'heirgapr_admin_nonce' : 'heirgapr_public_nonce',
      'security',
      false
    );
    if (!$nonce_verified) {
      wp_send_json_error(['message' => __('Security check failed', 'heirloom-gallery')], 403);
    }
    
    $show_deleted = isset($_POST['show_deleted']) ? rest_sanitize_boolean(wp_unslash($_POST['show_deleted'])) : false;
    $user_id = get_current_user_id();
    $is_restricted = HEIRGAPR_Auth::is_user_restricted($user_id);
    
    // DEBUG: Gather debug info
    $debug = [
      'is_restricted' => $is_restricted,
      'user_id' => $user_id,
      'restrictions' => [],
      'people_count' => 0,
      'junction_count' => 0
    ];
    
    if ($is_restricted) {
      // Restricted user: only show people in their allowed collections
      $restrictions = HEIRGAPR_Auth::get_user_restrictions($user_id);
      $debug['restrictions'] = $restrictions;
      
      // Count how many people are in the junction table for these collections
      if (!empty($restrictions)) {
        global $wpdb;
        $collection_junction = $wpdb->prefix . 'heirloom_collection_people';
        $collection_ids_sql = implode(',', array_map('intval', $restrictions));
        $junction_count = $wpdb->get_var("SELECT COUNT(*) FROM $collection_junction WHERE collection_id IN ($collection_ids_sql)");
        $debug['junction_count'] = (int)$junction_count;
      }
      
      $people = self::_get_people_for_collections($restrictions, $show_deleted);
    } else {
      // Unrestricted user: show all people
      $people = HEIRGAPR_Database::get_people_cpt($show_deleted);
    }
    
    $debug['people_count'] = count($people);
    
    $response = ['people' => $people];
    
    // Add debug info if enabled
    if (defined('WP_DEBUG') && WP_DEBUG) {
      $response['_debug'] = $debug;
    }
    
    wp_send_json_success($response);
  }

  /**
   * Helper: Get people visible in specific collections
   * @param array $collection_ids Array of collection IDs user can access
   * @param bool $show_deleted Show deleted people
   * @return array Array of people filtered by collections
   */
  private static function _get_people_for_collections($collection_ids, $show_deleted = false) {
    global $wpdb;
    
    if (empty($collection_ids)) {
      return [];
    }
    
    // Get people in the allowed collections via junction table
    $collection_ids_sql = implode(',', array_map('intval', $collection_ids));
    $junction_table = $wpdb->prefix . 'heirloom_collection_people';
    
    // Get distinct person IDs in these collections
    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $collection_ids_sql is properly escaped above
    $person_ids = $wpdb->get_col(
      "SELECT DISTINCT person_id FROM $junction_table 
       WHERE collection_id IN ($collection_ids_sql)"
    );
    
    if (empty($person_ids)) {
      return [];
    }
    
    // Get all people, then filter to only those IDs
    $all_people = HEIRGAPR_Database::get_people_cpt($show_deleted);
    $person_ids_int = array_map('intval', $person_ids);
    
    return array_values(array_filter($all_people, function($person) use ($person_ids_int) {
      return in_array($person['id'], $person_ids_int);
    }));
  }

  /**
   * Helper: Get person IDs that are in allowed collections (for access control)
   * @param array $collection_ids Array of collection IDs user can access
   * @return array Array of person IDs in those collections
   */
  private static function _get_person_ids_in_collections($collection_ids) {
    global $wpdb;
    
    if (empty($collection_ids)) {
      return [];
    }
    
    $collection_ids_sql = implode(',', array_map('intval', $collection_ids));
    $junction_table = $wpdb->prefix . 'heirloom_collection_people';
    
    // Get distinct person IDs in these collections
    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $collection_ids_sql is properly escaped above
    $person_ids = $wpdb->get_col(
      "SELECT DISTINCT person_id FROM $junction_table 
       WHERE collection_id IN ($collection_ids_sql)"
    );
    
    return array_map('intval', $person_ids ?: []);
  }

  /**
   * Helper: Get all person IDs tagged to an image
   * @param int $image_id Image post ID
   * @return array Array of person IDs
   */
  private static function _get_person_ids_for_image($image_id) {
    global $wpdb;
    $junction_table = $wpdb->prefix . 'heirloom_person_images';
    
    $person_ids = $wpdb->get_col($wpdb->prepare(
      "SELECT person_id FROM $junction_table WHERE image_id = %d",
      (int)$image_id
    ));
    
    return array_map('intval', $person_ids ?: []);
  }

  /**
   * Helper: Get person names for image, optionally filtered by allowed collections
   * For restricted users, only returns people in their allowed collections
   * For unrestricted users, returns all people
   * @param int $image_id Image post ID
   * @param int $user_id User ID for access check
   * @return array Array of person names
   */
  private static function _get_person_names_for_image_filtered($image_id, $user_id) {
    global $wpdb;
    
    $is_restricted = HEIRGAPR_Auth::is_user_restricted($user_id);
    
    if (!$is_restricted) {
      // Unrestricted user: show all people
      return HEIRGAPR_Database::get_person_names_for_image_cpt($image_id);
    }
    
    // Restricted user: only show people in their collections
    $allowed_collections = HEIRGAPR_Auth::get_user_restrictions($user_id);
    if (empty($allowed_collections)) {
      return [];
    }
    
    $allowed_person_ids = self::_get_person_ids_in_collections($allowed_collections);
    if (empty($allowed_person_ids)) {
      return [];
    }
    
    // Get all people for this image
    $all_names = HEIRGAPR_Database::get_person_names_for_image_cpt($image_id);
    if (empty($all_names)) {
      return [];
    }
    
    // Map names to IDs, filter to allowed
    $junction_table = $wpdb->prefix . 'heirloom_person_images';
    $allowed_ids_sql = implode(',', array_map('intval', $allowed_person_ids));
    
    // Get person IDs for these names (in this image)
    $name_placeholders = implode(',', array_fill(0, count($all_names), '%s'));
    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $allowed_ids_sql and $name_placeholders are properly escaped
    $filtered_names = $wpdb->get_col($wpdb->prepare(
      "SELECT DISTINCT p.post_title FROM $junction_table hpi
       INNER JOIN {$wpdb->posts} p ON hpi.person_id = p.ID
       WHERE hpi.image_id = %d AND p.post_type = 'heirloom_person' 
       AND p.post_status = 'publish' AND p.post_title IN ($name_placeholders)
       AND hpi.person_id IN ($allowed_ids_sql)
       ORDER BY hpi.created_at DESC",
      array_merge([(int)$image_id], $all_names)
    ));
    
    return $filtered_names ?: [];
  }

  /**
   * Helper: Get all album IDs tagged to an image
   * @param int $image_id Image post ID
   * @return array Array of album IDs
   */
  private static function _get_album_ids_for_image($image_id) {
    global $wpdb;
    $junction_table = $wpdb->prefix . 'heirloom_album_images';
    
    $album_ids = $wpdb->get_col($wpdb->prepare(
      "SELECT album_id FROM $junction_table WHERE image_id = %d",
      (int)$image_id
    ));
    
    return array_map('intval', $album_ids ?: []);
  }

  /**
   * Helper: Get album IDs that are in allowed collections (for access control)
   * @param array $collection_ids Array of collection IDs user can access
   * @return array Array of album IDs in those collections
   */
  private static function _get_album_ids_in_collections($collection_ids) {
    global $wpdb;
    
    if (empty($collection_ids)) {
      return [];
    }
    
    $collection_ids_sql = implode(',', array_map('intval', $collection_ids));
    $collection_junction = $wpdb->prefix . 'heirloom_collection_albums';
    
    // Get distinct album IDs in these collections
    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $collection_ids_sql is properly escaped above
    $album_ids = $wpdb->get_col(
      "SELECT DISTINCT album_id FROM $collection_junction 
       WHERE collection_id IN ($collection_ids_sql)"
    );
    
    return array_map('intval', $album_ids ?: []);
  }

  public static function ajax_get_years() {
    // Explicit nonce check for WordPress.org compliance
    $nonce_verified = check_ajax_referer(
      is_user_logged_in() ? 'heirgapr_admin_nonce' : 'heirgapr_public_nonce',
      'security',
      false
    );
    if (!$nonce_verified) {
      wp_send_json_error(['message' => __('Security check failed', 'heirloom-gallery')], 403);
    }
    
    $show_deleted = isset($_POST['show_deleted']) ? rest_sanitize_boolean(wp_unslash($_POST['show_deleted'])) : false;
    $user_id = get_current_user_id();
    $is_restricted = HEIRGAPR_Auth::is_user_restricted($user_id);
    
    if ($is_restricted) {
      // Restricted user: only get years from images in allowed collections
      $restrictions = HEIRGAPR_Auth::get_user_restrictions($user_id);
      if (empty($restrictions)) {
        wp_send_json_success(['years' => []]);
        return;
      }
      
      global $wpdb;
      $collection_ids_sql = implode(',', array_map('intval', $restrictions));
      $album_junction = $wpdb->prefix . 'heirloom_album_images';
      $collection_junction = $wpdb->prefix . 'heirloom_collection_albums';
      
      $deleted_condition = $show_deleted 
        ? "AND pm.meta_value = '1'"
        : "AND (pm.meta_value IS NULL OR pm.meta_value != '1')";
      
      // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $collection_ids_sql and $deleted_condition are properly constructed
      $meta_del_key = HEIRGAPR_Core::META_DEL;
      // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Dynamic SQL fragments are intentional and safe (uses constants and wpdb table names)
      $years = $wpdb->get_col("SELECT DISTINCT YEAR(p.post_date) as year FROM {$wpdb->posts} p INNER JOIN {$album_junction} ai ON p.ID = ai.image_id INNER JOIN {$collection_junction} ca ON ai.album_id = ca.album_id LEFT JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id AND pm.meta_key = '" . $meta_del_key . "' WHERE p.post_type = 'heirloom_image' AND p.post_status = 'publish' AND ca.collection_id IN ($collection_ids_sql) $deleted_condition ORDER BY year DESC");
    } else {
      // Unrestricted user: get all years
      $years = HEIRGAPR_Database::get_years_cpt($show_deleted);
    }
    
    wp_send_json_success(['years' => $years ?: []]);
  }

  public static function ajax_search_people() {
    // Explicit nonce check for WordPress.org compliance
    $nonce_verified = check_ajax_referer(
      is_user_logged_in() ? 'heirgapr_admin_nonce' : 'heirgapr_public_nonce',
      'security',
      false
    );
    if (!$nonce_verified) {
      wp_send_json_error(['message' => __('Security check failed', 'heirloom-gallery')], 403);
    }
    
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_search_people');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }

    $search = isset($_GET['term']) ? sanitize_text_field(wp_unslash($_GET['term'])) : (isset($_POST['search']) ? sanitize_text_field(wp_unslash($_POST['search'])) : '');
    $image_id = isset($_POST['image_id']) ? absint(wp_unslash($_POST['image_id'])) : 0;
    
    // Get people matching search using CPT
    $user_id = get_current_user_id();
    $is_restricted = HEIRGAPR_Auth::is_user_restricted($user_id);
    
    if ($is_restricted) {
      // Restricted user: only show people in their allowed collections
      $restrictions = HEIRGAPR_Auth::get_user_restrictions($user_id);
      $people = self::_search_people_in_collections($search, $restrictions, 50, $image_id);
    } else {
      // Unrestricted user: search all people
      $people = HEIRGAPR_Database::search_people_cpt($search, 50, $image_id);
    }
    
    // Extract current assignments if image_id was provided
    $current_people = [];
    if ($image_id > 0) {
      foreach ($people as $person) {
        if ($person['is_assigned']) {
          $current_people[] = $person['name'];
        }
      }
    }
    
    // Get current post_modified timestamp to refresh client-side staleness detection
    $post_modified = null;
    if ($image_id > 0) {
      $post = get_post($image_id);
      if ($post) {
        $post_modified = $post->post_modified;
      }
    }
    
    wp_send_json_success([
      'people' => $people,
      'current_people' => $current_people,
      'post_modified' => $post_modified
    ]);
  }

  /**
   * Helper: Search people in specific collections
   * @param string $search Search term
   * @param array $collection_ids Array of collection IDs user can access
   * @param int $limit Maximum results
   * @param int $image_id Optional image ID to check assignments
   * @return array Search results
   */
  private static function _search_people_in_collections($search, $collection_ids, $limit = 50, $image_id = 0) {
    if (empty($collection_ids)) {
      return [];
    }
    
    // Get all people visible in these collections
    $all_people = self::_get_people_for_collections($collection_ids, false);
    
    // Filter by search term
    if (!empty($search)) {
      $search_lower = strtolower($search);
      $all_people = array_values(array_filter($all_people, function($person) use ($search_lower) {
        return stripos($person['name'], $search_lower) !== false;
      }));
    }
    
    // Check assignments if image_id provided
    if ($image_id > 0) {
      $assigned_ids = HEIRGAPR_Database::get_people_for_image_cpt($image_id);
      foreach ($all_people as &$person) {
        $person['is_assigned'] = in_array($person['id'], $assigned_ids);
      }
    }
    
    // Limit results
    return array_slice($all_people, 0, $limit);
  }

  public static function ajax_search_albums() {
    // Explicit nonce check for WordPress.org compliance
    $nonce_verified = check_ajax_referer(
      is_user_logged_in() ? 'heirgapr_admin_nonce' : 'heirgapr_public_nonce',
      'security',
      false
    );
    if (!$nonce_verified) {
      wp_send_json_error(['message' => __('Security check failed', 'heirloom-gallery')], 403);
    }
    
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_search_albums');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }

    $search = isset($_GET['term']) ? sanitize_text_field(wp_unslash($_GET['term'])) : (isset($_POST['search']) ? sanitize_text_field(wp_unslash($_POST['search'])) : '');
    $image_id = isset($_POST['image_id']) ? absint(wp_unslash($_POST['image_id'])) : 0;
    
    // Get albums matching search using CPT - includes is_assigned flag from junction table
    $user_id = get_current_user_id();
    $is_restricted = HEIRGAPR_Auth::is_user_restricted($user_id);
    
    // DEBUG: Gather debug info
    $debug = [
      'is_restricted' => $is_restricted,
      'user_id' => $user_id,
      'restrictions' => [],
      'albums_count' => 0,
      'junction_count' => 0
    ];
    
    if ($is_restricted) {
      // Restricted user: only show albums in their allowed collections
      $restrictions = HEIRGAPR_Auth::get_user_restrictions($user_id);
      $debug['restrictions'] = $restrictions;
      
      // Count how many albums are in the junction table for these collections
      if (!empty($restrictions)) {
        global $wpdb;
        $collection_junction = $wpdb->prefix . 'heirloom_collection_albums';
        $collection_ids_sql = implode(',', array_map('intval', $restrictions));
        $junction_count = $wpdb->get_var("SELECT COUNT(*) FROM $collection_junction WHERE collection_id IN ($collection_ids_sql)");
        $debug['junction_count'] = (int)$junction_count;
      }
      
      $albums = self::_search_albums_in_collections($search, $restrictions, 50, $image_id);
    } else {
      // Unrestricted user: search all albums
      $albums = HEIRGAPR_Database::search_albums_cpt($search, 50, $image_id);
    }
    
    $debug['albums_count'] = count($albums);
    
    // Extract current assignments if image_id was provided
    // search_albums_cpt() already populates is_assigned by checking the junction table
    $current_albums = [];
    if ($image_id > 0) {
      foreach ($albums as $album) {
        if ($album['is_assigned']) {
          $current_albums[] = $album['name'];
        }
      }
    }
    
    // Get current post_modified timestamp to refresh client-side staleness detection
    $post_modified = null;
    if ($image_id > 0) {
      $post = get_post($image_id);
      if ($post) {
        $post_modified = $post->post_modified;
      }
    }
    
    $response = [
      'albums' => $albums,
      'current_albums' => $current_albums,
      'post_modified' => $post_modified
    ];
    
    // Add debug info if enabled
    if (defined('WP_DEBUG') && WP_DEBUG) {
      $response['_debug'] = $debug;
    }
    
    wp_send_json_success($response);
  }

  /**
   * Helper: Search albums in specific collections
   * @param string $search Search term
   * @param array $collection_ids Array of collection IDs user can access
   * @param int $limit Maximum results
   * @param int $image_id Optional image ID to check assignments
   * @return array Search results
   */
  private static function _search_albums_in_collections($search, $collection_ids, $limit = 50, $image_id = 0) {
    if (empty($collection_ids)) {
      return [];
    }
    
    global $wpdb;
    $collection_ids_sql = implode(',', array_map('intval', $collection_ids));
    $collection_junction = $wpdb->prefix . 'heirloom_collection_albums';
    $album_images_junction = $wpdb->prefix . 'heirloom_album_images';
    
    // Build query to get albums in these collections
    // Properly handle search term with prepared statements
    if (!empty($search)) {
      $search_term = '%' . $wpdb->esc_like($search) . '%';
      // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $collection_ids_sql properly escaped above
      $albums = $wpdb->get_results($wpdb->prepare(
        "SELECT DISTINCT p.ID, p.post_title, p.post_name 
         FROM {$wpdb->posts} p
         INNER JOIN $collection_junction ca ON p.ID = ca.album_id
         WHERE p.post_type = 'heirloom_album'
         AND p.post_status = 'publish'
         AND ca.collection_id IN ($collection_ids_sql)
         AND p.post_title LIKE %s
         ORDER BY p.post_title ASC
         LIMIT %d",
        $search_term,
        $limit
      ));
    } else {
      // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $collection_ids_sql properly escaped above
      $albums = $wpdb->get_results(
        "SELECT DISTINCT p.ID, p.post_title, p.post_name 
         FROM {$wpdb->posts} p
         INNER JOIN $collection_junction ca ON p.ID = ca.album_id
         WHERE p.post_type = 'heirloom_album'
         AND p.post_status = 'publish'
         AND ca.collection_id IN ($collection_ids_sql)
         ORDER BY p.post_title ASC
         LIMIT " . intval($limit)
      );
    }
    
    if (empty($albums)) {
      return [];
    }
    
    // Format albums and get additional data
    $result = [];
    foreach ($albums as $album) {
      // Skip unorganized albums - they're for uploads only
      if (HEIRGAPR_Database::is_unorganized_album($album->ID)) {
        continue;
      }
      
      // Count images in this album
      $count = $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM $album_images_junction 
         INNER JOIN {$wpdb->posts} p ON {$album_images_junction}.image_id = p.ID
         WHERE {$album_images_junction}.album_id = %d
         AND p.post_type = 'attachment'
         AND p.post_status = 'inherit'",
        $album->ID
      ));
      
      // Check if this album is assigned to the image
      $is_assigned = false;
      if ($image_id > 0) {
        $is_assigned = (bool)$wpdb->get_var($wpdb->prepare(
          "SELECT COUNT(*) FROM $album_images_junction WHERE image_id = %d AND album_id = %d",
          (int)$image_id,
          (int)$album->ID
        ));
      }
      
      $result[] = [
        'slug' => $album->post_name,
        'name' => $album->post_title,
        'id' => (int)$album->ID,
        'count' => (int)$count,
        'is_assigned' => $is_assigned
      ];
    }
    
    return $result;
  }

  // ========================================
  // PUBLIC SHARE HANDLERS
  // ========================================

  /**
   * AJAX: Get image data for public share
   * Returns image metadata and URLs for rendering in shared image modal
   * No authentication required - validates via share hash
   */
  public static function ajax_get_image_for_share() {
    // Explicit nonce check for WordPress.org compliance
    $nonce_verified = check_ajax_referer(
      is_user_logged_in() ? 'heirgapr_admin_nonce' : 'heirgapr_public_nonce',
      'security',
      false
    );
    if (!$nonce_verified) {
      wp_send_json_error(['message' => __('Security check failed', 'heirloom-gallery')], 403);
    }

    $image_id = isset($_POST['image_id']) ? absint(wp_unslash($_POST['image_id'])) : 0;
    $share_hash = isset($_POST['hash']) ? sanitize_text_field(wp_unslash($_POST['hash'])): null;

    HEIRGAPR_Logger::log('[AJAX Get Image For Share] Called with image_id=' . $image_id . ', hash=' . (substr($share_hash ?? '', 0, 8) . '...'));

    if (!$image_id || !$share_hash) {
      HEIRGAPR_Logger::log('[AJAX Get Image For Share] Missing parameters - image_id=' . $image_id . ', hash=' . ($share_hash ? 'provided' : 'missing'));
      wp_send_json_error(['message' => __('Missing required parameters', 'heirloom-gallery')], 400);
    }

    global $wpdb;

    // Validate the share hash
    $share = $wpdb->get_row($wpdb->prepare(
      "SELECT * FROM {$wpdb->prefix}heirloom_shares WHERE share_hash = %s AND is_active = 1",
      $share_hash
    ));

    HEIRGAPR_Logger::log('[AJAX Get Image For Share] Share lookup result: ' . ($share ? 'FOUND (type=' . $share->type . ')' : 'NOT FOUND'));

    if (!$share) {
      wp_send_json_error(['message' => __('Invalid share', 'heirloom-gallery')], 403);
    }

    // Check expiration
    if (!empty($share->expires_at) && strtotime($share->expires_at) < time()) {
      wp_send_json_error(['message' => __('Share has expired', 'heirloom-gallery')], 403);
    }

    // Verify image access based on share type
    if ($share->type === 'image' && (int)$share->target_id !== $image_id) {
      wp_send_json_error(['message' => __('Image not in this share', 'heirloom-gallery')], 403);
    } elseif ($share->type === 'album') {
      $in_album = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}heirloom_album_images WHERE album_id = %d AND image_id = %d",
        (int)$share->target_id,
        $image_id
      ));
      if (!$in_album) {
        wp_send_json_error(['message' => __('Image not in shared album', 'heirloom-gallery')], 403);
      }
    } elseif ($share->type === 'person') {
      $has_person = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}heirloom_person_images WHERE person_id = %d AND image_id = %d",
        (int)$share->target_id,
        $image_id
      ));
      if (!$has_person) {
        wp_send_json_error(['message' => __('Image not in shared person', 'heirloom-gallery')], 403);
      }
    }

    // Get the image post
    $image = get_post($image_id);
    if (!$image || $image->post_type !== 'heirloom_image') {
      HEIRGAPR_Logger::log('[AJAX Get Image For Share] Post not found or wrong type');
      wp_send_json_error(['message' => __('Image not found', 'heirloom-gallery')], 404);
    }

    // Get image URLs
$orig_path = get_post_meta($image_id, HEIRGAPR_Core::META_O, true);

    HEIRGAPR_Logger::log('[AJAX Get Image For Share] Image ID ' . $image_id . ': orig_path=' . ($orig_path ?: '(empty)'));

    // Build image URLs
    // Thumbnails: Direct file URL (share validation already happened server-side)
    $thumb_hash = get_post_meta($image_id, HEIRGAPR_Core::META_THUMB_HASH, true);
    $uploads_dir = wp_upload_dir();
    $thumb_url = $uploads_dir['baseurl'] . '/heirloom-gallery/gallery-thumbs/' . $thumb_hash . '.jpg';
    
    // Full image: Via AJAX endpoint to validate share expiry and image inclusion
    $full_url = admin_url('admin-ajax.php') . '?action=heirgapr_serve_image&id=' . $image_id . '&size=full&share_hash=' . urlencode($share_hash);

    // Get image metadata
    $title = get_post_meta($image_id, 'heirgapr_title', true) ?: $image->post_title;
    $caption = $image->post_excerpt ?: '';

    HEIRGAPR_Logger::log('[AJAX Get Image For Share] Returning success - title=' . ($title ?: '(empty)'));

    wp_send_json_success([
      'id' => $image_id,
      'title' => $title,
      'caption' => $caption,
      'thumb' => $thumb_url,
      'full' => $full_url,
      'post_modified' => $image->post_modified
    ]);
  }

  // ========================================
  // IMPORT & UPLOAD HANDLERS
  // ========================================

  public static function ajax_upload_file() {
    check_ajax_referer('heirgapr_admin_nonce', 'security');

    return HEIRGAPR_Files::ajax_upload_file();
  }

  public static function ajax_extract_exif() {
    check_ajax_referer('heirgapr_admin_nonce', 'security');

    return HEIRGAPR_Files::ajax_extract_exif();
  }

  /**
   * AJAX: Import gallery metadata from JSON export
   * 
   * Restores gallery data (images, metadata, albums, people) from a JSON export file.
   * Designed for fresh installations only - requires empty gallery (no existing images).
   * 
   * JSON format:
   * {
   *   "export_version": "1.0",
   *   "export_date": "ISO date",
   *   "total_images": N,
   *   "images": [
   *     {
   *       "id": image_id,
   *       "filename": "name",
   *       "metadata": { year, location, caption, camera_info, exif_date, certainty },
   *       "albums": ["Album1", "Album2"],
   *       "people": ["Person1", "Person2"]
   *     },
   *     ...
   *   ]
   * }
   * 
   * Process:
   * - Create new image post with filename as title
   * - Restore all metadata fields
   * - Create/attach albums as taxonomy terms
   * - Create/attach people as taxonomy terms
   * 
   * Returns success/failure counts
   */
  public static function ajax_import_metadata() {
    wp_send_json_error([
      'message' => 'Import/Export feature coming in v2.0'
    ], 501); // 501 = Not Implemented
  }


  // ========================================
  // CLEAR ALL DATA (TESTING UTILITY)
  // ========================================

  public static function ajax_clear_all_data() {
    check_ajax_referer('heirgapr_admin_nonce', 'security');
    
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_clear_all_data');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }

    global $wpdb;

    // Get mode from request (data_only vs data_and_files)
    $mode = isset($_POST['mode']) ? sanitize_key(wp_unslash($_POST['mode'])) : 'data_only';
    $delete_files = ($mode === 'data_and_files' && defined('HEIRLOOM_TESTING_MODE') && HEIRLOOM_TESTING_MODE);

    // Query all heirloom_image posts
    $posts = get_posts([
      'post_type' => 'heirloom_image',
      'posts_per_page' => -1,
      'post_status' => 'any'
    ]);

    $deleted_count = 0;
    $deleted_files = 0;
    $errors = [];

    // Delete each image and its files
    foreach ($posts as $post) {
      $post_id = $post->ID;

      // Only delete files if mode is data_and_files AND testing mode is enabled
      if ($delete_files) {
        // Get file paths from post meta
        $orig_path = get_post_meta($post_id, HEIRGAPR_Core::META_O, true);
        $thumb_hash = get_post_meta($post_id, HEIRGAPR_Core::META_THUMB_HASH, true);

        // Delete actual image files
        if ($orig_path && file_exists($orig_path)) {
          if (wp_delete_file($orig_path)) {
            $deleted_files++;
          } else {
            $errors[] = "Failed to delete original: $orig_path";
          }
        }

        if ($thumb_hash) {
          $uploads_dir = wp_upload_dir();
          $thumb_path = $uploads_dir['basedir'] . '/heirloom-gallery/gallery-thumbs/' . $thumb_hash . '.jpg';
          if (file_exists($thumb_path)) {
            if (wp_delete_file($thumb_path)) {
              $deleted_files++;
            } else {
              $errors[] = "Failed to delete thumbnail: $thumb_path";
            }
          }
        }
      }

      // Delete post and all post meta
      wp_delete_post($post_id, true); // true = force delete
      $deleted_count++;
    }

    // If deleting files, wipe contents but preserve directory structure
    if ($delete_files) {
      $private_media_dir = HEIRGAPR_Core::priv_root_abs();
      
      // Define subdirectories to preserve
      $preserve_dirs = ['inbox', 'originals', 'thumbnails'];
      
      if (file_exists($private_media_dir) && is_dir($private_media_dir)) {
        // Empty out the preserve directories
        foreach ($preserve_dirs as $subdir) {
          $dir_path = $private_media_dir . '/' . $subdir;
          if (file_exists($dir_path) && is_dir($dir_path)) {
            self::empty_directory($dir_path);
          }
        }
        
        // Delete unwanted directories (like avatars)
        $dir_contents = @scandir($private_media_dir);
        if ($dir_contents) {
          foreach ($dir_contents as $item) {
            if ($item === '.' || $item === '..') continue;
            if (in_array($item, $preserve_dirs)) continue; // Skip preserved dirs
            
            $item_path = $private_media_dir . '/' . $item;
            if (is_dir($item_path)) {
              self::recursive_delete_directory($item_path);
            } elseif (is_file($item_path)) {
              wp_delete_file($item_path);
            }
          }
        }
      }
    }

    // Delete all album terms
    $album_terms = get_terms([
      'taxonomy' => HEIRGAPR_Core::TAX_ALBUM,
      'hide_empty' => false
    ]);

    $deleted_terms = 0;
    if (!is_wp_error($album_terms)) {
      foreach ($album_terms as $term) {
        if (wp_delete_term($term->term_id, HEIRGAPR_Core::TAX_ALBUM)) {
          $deleted_terms++;
        }
      }
    }

    // Delete all people terms
    $people_terms = get_terms([
      'taxonomy' => HEIRGAPR_Core::TAX_PEOPLE,
      'hide_empty' => false
    ]);

    if (!is_wp_error($people_terms)) {
      foreach ($people_terms as $term) {
        if (wp_delete_term($term->term_id, HEIRGAPR_Core::TAX_PEOPLE)) {
          $deleted_terms++;
        }
      }
    }

    wp_send_json_success([
      'deleted_posts' => $deleted_count,
      'deleted_files' => $deleted_files,
      'deleted_terms' => $deleted_terms,
      'errors' => count($errors) > 0 ? $errors : null,
      'message' => "Cleared $deleted_count images, $deleted_files files, $deleted_terms terms"
    ]);
  }

  /**
   * Recursively delete a directory and all its contents
   */
  private static function recursive_delete_directory($dir) {
    if (!is_dir($dir)) return false;
    
    $files = @scandir($dir);
    if ($files === false) return false;

    foreach ($files as $file) {
      if ($file === '.' || $file === '..') continue;
      
      $path = $dir . '/' . $file;
      
      if (is_dir($path)) {
        if (!self::recursive_delete_directory($path)) {
          return false;
        }
      } else {
        if (!@wp_delete_file($path)) {
          return false;
        }
      }
    }

    // Use WP_Filesystem to remove directory
    require_once(ABSPATH . 'wp-admin/includes/file.php');
    WP_Filesystem();
    global $wp_filesystem;
    return $wp_filesystem->delete($dir, true);
  }

  /**
   * Empty a directory but keep it in place
   */
  private static function empty_directory($dir) {
    if (!is_dir($dir)) return false;
    
    $files = @scandir($dir);
    if ($files === false) return false;

    foreach ($files as $file) {
      if ($file === '.' || $file === '..') continue;
      
      $path = $dir . '/' . $file;
      
      if (is_dir($path)) {
        self::recursive_delete_directory($path);
      } else {
        @wp_delete_file($path);
      }
    }

    return true;
  }

  // ========================================
  // SETTINGS & DEBUG HANDLERS
  // ========================================

  // ========================================
  // DELETION & RESTORATION HANDLERS
  // ========================================

  public static function ajax_get_deleted_count() {
    // Public endpoint - non-logged-in users get 0
    check_ajax_referer('heirgapr_admin_nonce', 'security', false);
    
    global $wpdb;

    // Only logged-in users can see trash count
    if (!is_user_logged_in()) {
      wp_send_json_success([
        'deleted_count' => 0
      ]);
      return;
    }

    // Query count of soft-deleted gallery images
    $deleted_count = $wpdb->get_var(
      $wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->postmeta} pm 
         INNER JOIN {$wpdb->posts} p ON pm.post_id = p.ID 
         WHERE pm.meta_key = %s AND pm.meta_value = '1'
         AND p.post_type = 'heirloom_image' AND p.post_status = 'publish'",
        HEIRGAPR_Core::META_DEL
      )
    );

    wp_send_json_success([
      'deleted_count' => (int)($deleted_count ?? 0)
    ]);
  }

  // Pre-flight check for restore - checks if restoring would create a duplicate
  public static function ajax_check_restore_duplicate() {
    check_ajax_referer('heirgapr_admin_nonce', 'security');
    
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_check_restore_duplicate');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }
    
    // Block unlogged-in users (public shares) from modifying images
    if (!is_user_logged_in()) {
      wp_send_json_error(['message' => __('You must be logged in to restore images', 'heirloom-gallery')], 403);
    }
    
    // Check if image recovery is enabled (Pro feature)
    $recovery_enabled = get_option(HEIRGAPR_Core::OPT_ENABLE_IMAGE_RECOVERY, true);
    if (!$recovery_enabled) {
      wp_send_json_error(['message' => __('Image recovery is not enabled', 'heirloom-gallery')], 403);
    }
    
    $id = isset($_POST['id']) ? absint(wp_unslash($_POST['id'])) : 0;
    if ($id < 1) wp_send_json_error(['message' => __('Invalid image ID', 'heirloom-gallery')], 400);
    
    // Check if restoring would create a duplicate
    $sha1 = get_post_meta($id, HEIRGAPR_Core::META_HASH, true);
    $response = ['has_duplicate' => false];
    
    if ($sha1) {
      $dup_info = HEIRGAPR_Files::get_soft_deleted_duplicate($sha1);
      if ($dup_info) {
        $response['has_duplicate'] = true;
        $response['duplicate_upload_date'] = wp_date('M j, Y', strtotime($dup_info['upload_date']));
      }
    }
    
    wp_send_json_success($response);
  }

  public static function ajax_restore_image() {
    check_ajax_referer('heirgapr_admin_nonce', 'security');
    
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_restore_image');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }
    
    // Block unlogged-in users (public shares) from modifying images
    if (!is_user_logged_in()) {
      wp_send_json_error(['message' => __('You must be logged in to restore images', 'heirloom-gallery')], 403);
    }
    
    // Check if image recovery is enabled (Pro feature)
    $recovery_enabled = get_option(HEIRGAPR_Core::OPT_ENABLE_IMAGE_RECOVERY, true);
    if (!$recovery_enabled) {
      wp_send_json_error(['message' => __('Image recovery is not enabled', 'heirloom-gallery')], 403);
    }
    
    $id = isset($_POST['id']) ? absint(wp_unslash($_POST['id'])) : 0;
    if ($id < 1) wp_send_json_error(['message' => __('Invalid image ID', 'heirloom-gallery')], 400);
    
    // Check that restricted user can access this image
    $user_id = get_current_user_id();
    if (!HEIRGAPR_Auth::user_can_access_image($user_id, $id)) {
      wp_send_json_error(['message' => __('You do not have access to this image', 'heirloom-gallery')], 403);
    }
    
    delete_post_meta($id, HEIRGAPR_Core::META_DEL);
    
    wp_send_json_success(['message' => __('Image restored', 'heirloom-gallery')]);
  }

  // ========================================
  // USER MANAGEMENT HANDLERS
  // ========================================

  public static function ajax_add_user() {
    check_ajax_referer('heirgapr_admin_nonce', 'security');
    
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_add_user');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }
    
    $email = isset($_POST['email']) ? sanitize_email(wp_unslash($_POST['email'])) : '';
    $heirgapr_role = isset($_POST['role']) ? sanitize_text_field(wp_unslash($_POST['role'])) : 'standard';
    $first_name = isset($_POST['first_name']) ? sanitize_text_field(wp_unslash($_POST['first_name'])) : '';
    $last_name = isset($_POST['last_name']) ? sanitize_text_field(wp_unslash($_POST['last_name'])) : '';
    
    if (!is_email($email)) {
      wp_send_json_error(['message' => __('Invalid email address.', 'heirloom-gallery')]);
    }
    
    // Check if user already exists
    if (email_exists($email)) {
      wp_send_json_error(['message' => __('A user with this email already exists.', 'heirloom-gallery')]);
    }

    // Validate heirgapr_role
    $valid_roles = ['admin', 'manager', 'standard'];
    if (!in_array($heirgapr_role, $valid_roles)) {
      wp_send_json_error(['message' => __('Invalid role selected', 'heirloom-gallery')]);
    }
    
    // Generate random password
    $password = wp_generate_password(12, true, true);
    
    // Create user
    $user_id = wp_create_user($email, $password, $email);
    
    if (is_wp_error($user_id)) {
      wp_send_json_error(['message' => $user_id->get_error_message()]);
    }
    
    // Assign subscriber role (minimal WordPress role, zero capabilities)
    // Gallery permissions controlled via custom Heirloom role system
    $user = new WP_User($user_id);
    $user->add_role('subscriber');
    
    // Store first and last name as usermeta (standard WordPress usermeta keys)
    if ($first_name) {
      update_user_meta($user_id, 'first_name', $first_name);
    }
    if ($last_name) {
      update_user_meta($user_id, 'last_name', $last_name);
    }

    // Assign custom heirgapr_role
    HEIRGAPR_Auth::set_user_role($user_id, $heirgapr_role);
    HEIRGAPR_Logger::log('[heirgapr Add User] User ' . $user_id . ' created with role: ' . $heirgapr_role);
    
    // Verify role was saved
    $saved_role = HEIRGAPR_Auth::get_user_role($user_id);
    HEIRGAPR_Logger::log('[heirgapr Add User] Verification - saved role for user ' . $user_id . ': ' . $saved_role);
    
    // Get user object for password reset
    $user = get_userdata($user_id);
    
    // Send password reset email
    $reset_key = get_password_reset_key($user);
    $reset_url = network_site_url("wp-login.php?action=rp&key=$reset_key&login=" . rawurlencode($email), 'login');
    
    $site_name = get_bloginfo('name') ?: 'Heirloom Gallery';
    $subject = "Welcome to the {$site_name} Gallery - Set Your Password";
    $message = "You've been invited to join our shared photo gallery!\n\n";
    $message .= "Click here to set your password and log in:\n";
    $message .= "$reset_url\n\n";
    
    // Build readable capability list based on role
    $role_capabilities = HEIRGAPR_Core::ROLE_CAPABILITY_DEFAULTS[$heirgapr_role] ?? [];
    $enabled_capabilities = array_filter($role_capabilities, fn($val) => $val == '1');
    
    $capability_names = [
      'can_view_gallery' => 'View the gallery and photos',
      'can_share' => 'Share photos with others',
      'can_upload_images' => 'Upload and add photos',
      'can_edit_photo_metadata' => 'Edit photo information (titles, captions, dates)',
      'can_delete_photos' => 'Delete photos',
      'can_manage_albums' => 'Create and manage albums',
      'can_manage_users' => 'Add and manage gallery members',
      'can_manage_settings' => 'Manage gallery settings',
      'can_like' => 'Like photos (engagement add-on)',
      'can_comment' => 'Comment on photos (engagement add-on)',
    ];
    
    $message .= "As a member, you can:\n";
    foreach (array_keys($enabled_capabilities) as $capability) {
      $readable = $capability_names[$capability] ?? $capability;
      $message .= "• $readable\n";
    }
    $message .= "\n";
    
    wp_mail($email, $subject, $message);
    
    // Clear usermeta cache after role assignment to ensure fresh reads
    wp_cache_delete($user_id, 'user_meta');
    
    wp_send_json_success([
      'message' => 'User created successfully! A password setup email has been sent.',
      'user' => [
        'id' => $user_id,
        'user_name' => $email,
        'email' => $email,
        'first_name' => $first_name,
        'last_name' => $last_name,
        'display_name' => ($first_name && $last_name) ? "$first_name $last_name" : ($first_name ?: $email),
        'name' => ($first_name && $last_name) ? "$first_name $last_name" : ($first_name ?: $email),
        'role' => $heirgapr_role,
        'has_custom_capabilities' => false,
        'is_blocked' => false,
      ],
    ]);
  }

  public static function ajax_update_user_role() {
    check_ajax_referer('heirgapr_admin_nonce', 'security');
    
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_update_user_role');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }
    
    $user_id = isset($_POST['user_id']) ? intval(wp_unslash($_POST['user_id'])) : 0;
    $new_role = isset($_POST['role']) ? sanitize_text_field(wp_unslash($_POST['role'])) : '';
    
    // Prevent changing your own role
    if ($user_id === get_current_user_id()) {
      wp_send_json_error(['message' => __('You cannot change your own role.', 'heirloom-gallery')]);
    }
    
    $user = get_userdata($user_id);
    if (!$user) {
      wp_send_json_error(['message' => __('User not found', 'heirloom-gallery')]);
    }

    // Validate heirgapr_role
    $valid_roles = ['admin', 'manager', 'standard'];
    if (!in_array($new_role, $valid_roles)) {
      wp_send_json_error(['message' => __('Invalid role selected', 'heirloom-gallery')]);
    }
    
    // Update heirgapr_role via HEIRGAPR_Auth
    if (!HEIRGAPR_Auth::set_user_role($user_id, $new_role)) {
      wp_send_json_error(['message' => __('Failed to update user role.', 'heirloom-gallery')]);
    }
    
    // Set default capabilities for the new role
    $role_defaults = HEIRGAPR_Core::ROLE_CAPABILITY_DEFAULTS[$new_role] ?? [];
    update_user_meta($user_id, 'heirgapr_user_capabilities', $role_defaults);
    
    // Reset capability overrides when role changes (Pro feature)
    //not sure why this was ever added (June 8, 2026) - it seems to cause more problems than it solves by wiping out any custom capability overrides whenever the role is changed, which is a common action when managing users. The default capabilities for the new role are already set above, so there's no need to reset overrides here. If anything, we should preserve existing overrides to allow for more granular control.
    //if (HEIRGAPR_Core::is_pro()) {
    //  HEIRGAPR_Auth::reset_capabilities($user_id);
    //}
    
    wp_send_json_success([
      'message' => 'User role updated successfully.',
    ]);
  }

  public static function ajax_delete_user() {
    check_ajax_referer('heirgapr_admin_nonce', 'security');
    
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_delete_user');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }
    
    // Require WordPress native delete_users capability for actual user deletion
    if (!current_user_can('delete_users')) {
      wp_send_json_error(['message' => __('Insufficient permissions to delete WordPress users', 'heirloom-gallery')], 403);
    }
    
    $user_id = intval(wp_unslash($_POST['user_id'] ?? 0));
    
    // Prevent deleting yourself
    if ($user_id === get_current_user_id()) {
      wp_send_json_error(['message' => __('You cannot delete your own account.', 'heirloom-gallery')]);
    }
    
    // Delete user and leave their posts as orphaned (showing "Unknown" as author)
    $result = wp_delete_user($user_id);
    
    if (!$result) {
      wp_send_json_error(['message' => __('Failed to delete user.', 'heirloom-gallery')]);
    }
    
    wp_send_json_success([
      'message' => 'User deleted successfully.',
    ]);
  }

  /**
   * AJAX: Block user from gallery access
   */
  public static function ajax_block_user_access() {
    heirloom_debug_log('[ajax_block_user_access] ENTRY - Current user: ' . get_current_user_id());
    
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_block_user_access');
    heirloom_debug_log('[ajax_block_user_access] Verify result: ' . json_encode($verify));
    
    if (!$verify['allowed']) {
      heirloom_debug_log('[ajax_block_user_access] Permission denied: ' . $verify['error']);
      wp_send_json_error(['message' => $verify['error']], 403);
    }
    
    $user_id = intval(wp_unslash($_POST['user_id'] ?? 0));
    heirloom_debug_log('[ajax_block_user_access] Target user_id: ' . $user_id);
    
    if ($user_id < 1) {
      heirloom_debug_log('[ajax_block_user_access] Invalid user ID');
      wp_send_json_error(['message' => __('Invalid user ID', 'heirloom-gallery')]);
    }
    
    // Prevent blocking yourself
    if ($user_id === get_current_user_id()) {
      heirloom_debug_log('[ajax_block_user_access] Cannot block yourself');
      wp_send_json_error(['message' => __('You cannot block your own access.', 'heirloom-gallery')]);
    }
    
    heirloom_debug_log('[ajax_block_user_access] Calling HEIRGAPR_Auth::block_user_access(' . $user_id . ')');
    if (HEIRGAPR_Auth::block_user_access($user_id)) {
      heirloom_debug_log('[ajax_block_user_access] SUCCESS - User blocked');
      wp_send_json_success([
        'message' => 'User access blocked successfully.',
      ]);
    } else {
      heirloom_debug_log('[ajax_block_user_access] FAILED - block_user_access returned false');
      wp_send_json_error(['message' => __('Failed to block user access.', 'heirloom-gallery')]);
    }
  }

  /**
   * AJAX: Unblock user from gallery access
   */
  public static function ajax_unblock_user_access() {
    heirloom_debug_log('[ajax_unblock_user_access] ENTRY - Current user: ' . get_current_user_id());
    
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_unblock_user_access');
    heirloom_debug_log('[ajax_unblock_user_access] Verify result: ' . json_encode($verify));
    
    if (!$verify['allowed']) {
      heirloom_debug_log('[ajax_unblock_user_access] Permission denied: ' . $verify['error']);
      wp_send_json_error(['message' => $verify['error']], 403);
    }
    
    $user_id = intval(wp_unslash($_POST['user_id'] ?? 0));
    heirloom_debug_log('[ajax_unblock_user_access] Target user_id: ' . $user_id);
    
    if ($user_id < 1) {
      heirloom_debug_log('[ajax_unblock_user_access] Invalid user ID');
      wp_send_json_error(['message' => __('Invalid user ID', 'heirloom-gallery')]);
    }
    
    heirloom_debug_log('[ajax_unblock_user_access] Calling HEIRGAPR_Auth::unblock_user_access(' . $user_id . ')');
    if (HEIRGAPR_Auth::unblock_user_access($user_id)) {
      heirloom_debug_log('[ajax_unblock_user_access] SUCCESS - User unblocked');
      wp_send_json_success([
        'message' => 'User access unblocked successfully.',
      ]);
    } else {
      heirloom_debug_log('[ajax_unblock_user_access] FAILED - unblock_user_access returned false');
      wp_send_json_error(['message' => __('Failed to unblock user access.', 'heirloom-gallery')]);
    }
  }

  public static function ajax_get_users() {
    check_ajax_referer('heirgapr_admin_nonce', 'security');
    
    global $wpdb;
    
    try {
      if (!is_user_logged_in()) {
        wp_send_json_error(['message' => __('Must be logged in', 'heirloom-gallery')], 401);
        return;
      }
      
      // Get engagement weights
      $weight_view = (float)HEIRGAPR_Core::ENGAGEMENT_WEIGHT_VIEW;
      $weight_like = (float)HEIRGAPR_Core::ENGAGEMENT_WEIGHT_LIKE;
      $weight_comment = (float)HEIRGAPR_Core::ENGAGEMENT_WEIGHT_COMMENT;
      
      // Check if engagement tables exist (requires engagement add-on)
      $has_engagement_tables = false;
      $likes_table = $wpdb->prefix . 'heirloom_likes';
      $comments_table = $wpdb->prefix . 'heirloom_comments';
      if ($wpdb->get_var("SHOW TABLES LIKE '$likes_table'") === $likes_table &&
          $wpdb->get_var("SHOW TABLES LIKE '$comments_table'") === $comments_table) {
        $has_engagement_tables = true;
      }
      
      // Get all WordPress users (not just those with engagement)
      $all_wp_users = get_users([
        'number' => -1,  // Get all users
        'fields' => 'ID'
      ]);
      
      $users = [];
      $counts = ['admin' => 0, 'manager' => 0, 'standard' => 0, 'none' => 0];
      
      // Time boundaries
      $today_start = current_time('Y-m-d 00:00:00', false);
      $today_end = current_time('Y-m-d 23:59:59', false);
      $week_start = gmdate('Y-m-d 00:00:00', strtotime('Monday this week', time()));
      $month_start = current_time('Y-m-01 00:00:00', false);
      $year_start = current_time('Y-01-01 00:00:00', false);
      
      // Get WordPress user data and their analytics
      foreach ($all_wp_users as $user_id) {
        $user_id = (int)$user_id;
        // Clear WordPress user cache to ensure fresh data from DB
        wp_cache_delete( $user_id, 'users' );
        $wp_user = get_user_by('id', $user_id);
        
        if (!$wp_user) {
          continue; // Skip if user doesn't exist
        }
        
        // Get user role
        $user_role = HEIRGAPR_Auth::get_user_role($user_id);
        $counts[$user_role]++;
        
        // COMPUTE FRESH: Get user engagement from source tables (if engagement add-on is active)
        $like_count = 0;
        $comment_count = 0;
        $likes_today = 0;
        $comments_today = 0;
        $likes_this_week = 0;
        $comments_this_week = 0;
        $likes_this_month = 0;
        $comments_this_month = 0;
        $likes_this_year = 0;
        $comments_this_year = 0;
        
        // View count for user (always available from core plugin)
        $view_count = (int)$wpdb->get_var($wpdb->prepare(
          "SELECT COUNT(*) FROM {$wpdb->prefix}heirloom_image_views WHERE user_id = %d",
          $user_id
        ));
        
        $views_today = (int)$wpdb->get_var($wpdb->prepare(
          "SELECT COUNT(*) FROM {$wpdb->prefix}heirloom_image_views WHERE user_id = %d AND created_at >= %s AND created_at <= %s",
          $user_id, $today_start, $today_end
        ));
        
        $views_this_week = (int)$wpdb->get_var($wpdb->prepare(
          "SELECT COUNT(*) FROM {$wpdb->prefix}heirloom_image_views WHERE user_id = %d AND created_at >= %s",
          $user_id, $week_start
        ));
        
        $views_this_month = (int)$wpdb->get_var($wpdb->prepare(
          "SELECT COUNT(*) FROM {$wpdb->prefix}heirloom_image_views WHERE user_id = %d AND created_at >= %s",
          $user_id, $month_start
        ));
        
        $views_this_year = (int)$wpdb->get_var($wpdb->prepare(
          "SELECT COUNT(*) FROM {$wpdb->prefix}heirloom_image_views WHERE user_id = %d AND created_at >= %s",
          $user_id, $year_start
        ));
        
        if ($has_engagement_tables) {
          $like_count = (int)$wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}heirloom_likes WHERE user_id = %d",
            $user_id
          ));
          
          $comment_count = (int)$wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}heirloom_comments WHERE user_id = %d",
            $user_id
          ));
          
          // Time-windowed counts
          $likes_today = (int)$wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}heirloom_likes WHERE user_id = %d AND created_at >= %s AND created_at <= %s",
            $user_id, $today_start, $today_end
          ));
          
          $comments_today = (int)$wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}heirloom_comments WHERE user_id = %d AND created_at >= %s AND created_at <= %s",
            $user_id, $today_start, $today_end
          ));
          
          $likes_this_week = (int)$wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}heirloom_likes WHERE user_id = %d AND created_at >= %s",
            $user_id, $week_start
          ));
          
          $comments_this_week = (int)$wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}heirloom_comments WHERE user_id = %d AND created_at >= %s",
            $user_id, $week_start
          ));
          
          $likes_this_month = (int)$wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}heirloom_likes WHERE user_id = %d AND created_at >= %s",
            $user_id, $month_start
          ));
          
          $comments_this_month = (int)$wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}heirloom_comments WHERE user_id = %d AND created_at >= %s",
            $user_id, $month_start
          ));
          
          $likes_this_year = (int)$wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}heirloom_likes WHERE user_id = %d AND created_at >= %s",
            $user_id, $year_start
          ));
          
          $comments_this_year = (int)$wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}heirloom_comments WHERE user_id = %d AND created_at >= %s",
            $user_id, $year_start
          ));
        }
        
        // Calculate engagement score
        $engagement_score = ($view_count * $weight_view) + ($like_count * $weight_like) + ($comment_count * $weight_comment);
        
        // UPDATE CACHE TABLE: Store computed user analytics
        $user_analytics_exists = $wpdb->get_var($wpdb->prepare(
          "SELECT id FROM {$wpdb->prefix}heirloom_user_analytics WHERE user_id = %d",
          $user_id
        ));
        
        if ($user_analytics_exists) {
          $wpdb->update(
            $wpdb->prefix . 'heirloom_user_analytics',
            [
              'view_count' => $view_count,
              'like_count' => $like_count,
              'comment_count' => $comment_count,
              'views_today' => $views_today,
              'likes_today' => $likes_today,
              'comments_today' => $comments_today,
              'views_this_week' => $views_this_week,
              'likes_this_week' => $likes_this_week,
              'comments_this_week' => $comments_this_week,
              'views_this_month' => $views_this_month,
              'likes_this_month' => $likes_this_month,
              'comments_this_month' => $comments_this_month,
              'views_this_year' => $views_this_year,
              'likes_this_year' => $likes_this_year,
              'comments_this_year' => $comments_this_year,
              'engagement_score' => $engagement_score,
              'updated_at' => current_time('mysql', false),
            ],
            ['user_id' => $user_id],
            ['%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%f', '%s'],
            ['%d']
          );
        } else {
          $wpdb->insert(
            $wpdb->prefix . 'heirloom_user_analytics',
            [
              'user_id' => $user_id,
              'view_count' => $view_count,
              'like_count' => $like_count,
              'comment_count' => $comment_count,
              'views_today' => $views_today,
              'likes_today' => $likes_today,
              'comments_today' => $comments_today,
              'views_this_week' => $views_this_week,
              'likes_this_week' => $likes_this_week,
              'comments_this_week' => $comments_this_week,
              'views_this_month' => $views_this_month,
              'likes_this_month' => $likes_this_month,
              'comments_this_month' => $comments_this_month,
              'views_this_year' => $views_this_year,
              'likes_this_year' => $likes_this_year,
              'comments_this_year' => $comments_this_year,
              'engagement_score' => $engagement_score,
              'engagement_trend' => 'stable',
              'created_at' => current_time('mysql', true),
              'updated_at' => current_time('mysql', true),
            ],
            ['%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%f', '%s', '%s', '%s']
          );
        }
        
        $users[] = [
          'id' => $wp_user->ID,
          'user_name' => $wp_user->user_login,
          'first_name' => get_user_meta($wp_user->ID, 'first_name', true),
          'last_name' => get_user_meta($wp_user->ID, 'last_name', true),
          'display_name' => $wp_user->display_name,
          'email' => $wp_user->user_email,
          'role' => $user_role,
          'avatar' => get_avatar_url($wp_user->ID, ['size' => 32]),
          'is_blocked' => (bool)get_user_meta($wp_user->ID, 'heirgapr_user_blocked_access', true),
          'is_restricted' => HEIRGAPR_Auth::is_user_restricted($wp_user->ID),
          'has_custom_capabilities' => HEIRGAPR_Auth::has_custom_capabilities($wp_user->ID),
          'debug_email_from_db' => $wp_user->user_email,  // TEMPORARY: See what email we're actually sending
          'analytics' => [
            'view_count' => $view_count,
            'like_count' => $like_count,
            'comment_count' => $comment_count,
            'views_today' => $views_today,
            'likes_today' => $likes_today,
            'comments_today' => $comments_today,
            'views_this_week' => $views_this_week,
            'likes_this_week' => $likes_this_week,
            'comments_this_week' => $comments_this_week,
            'views_this_month' => $views_this_month,
            'likes_this_month' => $likes_this_month,
            'comments_this_month' => $comments_this_month,
            'views_this_year' => $views_this_year,
            'likes_this_year' => $likes_this_year,
            'comments_this_year' => $comments_this_year,
            'engagement_score' => $engagement_score,
            'engagement_trend' => 'stable',
          ]
        ];
      }
      
      wp_send_json_success([
        'users' => $users,
        'counts' => $counts,
        'limits' => HEIRGAPR_Core::get_initial_limits(),
      ]);
      
    } catch (Throwable $e) {
      /* translators: %s is the exception error message */
      wp_send_json_error(['message' => sprintf(__('Error: %s', 'heirloom-gallery'), $e->getMessage())], 500);
    }
  }

  public static function ajax_get_user_capabilities() {
    check_ajax_referer('heirgapr_admin_nonce', 'security');
    
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_get_user_capabilities');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }

    // All users can access custom capabilities feature
    $user_id = intval(wp_unslash($_POST['user_id'] ?? 0));
    if (!$user_id) {
      wp_send_json_error(['message' => __('Invalid user ID', 'heirloom-gallery')]);
    }
    
    $user = get_userdata($user_id);
    if (!$user) {
      wp_send_json_error(['message' => __('User not found', 'heirloom-gallery')]);
    }
    
    $user_role = HEIRGAPR_Auth::get_user_role($user_id);
    
    // Get custom capability overrides (if any)
    $custom_capabilities = HEIRGAPR_Auth::get_capabilities($user_id);
    if (!is_array($custom_capabilities)) {
      $custom_capabilities = [];
    }
    
    // Build effective capabilities: start with role defaults, then apply custom overrides
    $role_defaults = HEIRGAPR_Core::ROLE_CAPABILITY_DEFAULTS[$user_role] ?? [];
    $effective_capabilities = array_merge($role_defaults, $custom_capabilities);
    
    // Filter to only include valid capabilities (removes any stale/old capabilities from database)
    $effective_capabilities = array_intersect_key($effective_capabilities, array_flip(HEIRGAPR_Core::get_valid_capabilities()));
    
    wp_send_json_success([
      'user' => [
        'id' => $user_id,
        'login' => $user->user_login,
        'first_name' => get_user_meta($user_id, 'first_name', true),
        'last_name' => get_user_meta($user_id, 'last_name', true),
        'email' => $user->user_email,
        'role' => $user_role,
      ],
      'capabilities' => $effective_capabilities,
      'roleDefaults' => $role_defaults,
      'customizable_capabilities' => HEIRGAPR_Core::get_customizable_capabilities(),
      'capability_display_names' => HEIRGAPR_Core::get_capability_display_names(),
    ]);
  }

  public static function ajax_set_user_capabilities() {
    check_ajax_referer('heirgapr_admin_nonce', 'security');
    
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_set_user_capabilities');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }

    // All users can manage custom capabilities
    $user_id = intval(wp_unslash($_POST['user_id'] ?? 0));
    if (!$user_id) {
      wp_send_json_error(['message' => __('Invalid user ID', 'heirloom-gallery')]);
    }

    // Prevent modifying your own capabilities
    if ($user_id === get_current_user_id()) {
      wp_send_json_error(['message' => __('You cannot modify your own capabilities.', 'heirloom-gallery')]);
    }
    
    $user = get_userdata($user_id);
    if (!$user) {
      wp_send_json_error(['message' => __('User not found', 'heirloom-gallery')]);
    }
    
    // Build capabilities from POST data
    // For customizable capabilities: use POST data
    // For non-customizable capabilities: always use role default value
    $capabilities = [];
    $user_role = HEIRGAPR_Auth::get_user_role($user_id);
    $role_defaults = HEIRGAPR_Core::ROLE_CAPABILITY_DEFAULTS[$user_role] ?? [];
    $customizable = HEIRGAPR_Core::get_customizable_capabilities();
    
    foreach (HEIRGAPR_Core::get_valid_capabilities() as $cap) {
      if (in_array($cap, $customizable)) {
        // Customizable capability: use POST data (form only includes these)
        $capabilities[$cap] = isset($_POST[$cap]) && (bool)sanitize_text_field(wp_unslash($_POST[$cap])) ? '1' : '0';
      } else {
        // Non-customizable capability (e.g., can_view_gallery): always use role default
        $capabilities[$cap] = $role_defaults[$cap] ?? '0';
      }
    }
    
    // Check if capabilities differ from role defaults
    $is_custom = false;
    foreach (HEIRGAPR_Core::get_valid_capabilities() as $cap) {
      $user_value = $capabilities[$cap];
      $default_value = $role_defaults[$cap] ?? '0';
      if ($user_value !== $default_value) {
        $is_custom = true;
        break;
      }
    }
    
    // Save to user meta only if custom; delete if matching defaults
    if ($is_custom) {
      update_user_meta($user_id, HEIRGAPR_Core::META_USER_CAPABILITIES, $capabilities);
    } else {
      delete_user_meta($user_id, HEIRGAPR_Core::META_USER_CAPABILITIES);
    }
    
    wp_send_json_success([
      'message' => 'Capabilities updated for ' . $user->display_name,
      'capabilities' => $capabilities,
      'is_custom' => $is_custom,
    ]);
  }

  public static function ajax_reset_user_capabilities() {
    check_ajax_referer('heirgapr_admin_nonce', 'security');
    
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_reset_user_capabilities');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }

    // All users can reset custom capabilities
    $user_id = intval(wp_unslash($_POST['user_id'] ?? 0));
    if (!$user_id) {
      wp_send_json_error(['message' => __('Invalid user ID', 'heirloom-gallery')]);
    }

    // Prevent resetting your own capabilities
    if ($user_id === get_current_user_id()) {
      wp_send_json_error(['message' => __('You cannot reset your own capabilities.', 'heirloom-gallery')]);
    }
    
    $user = get_userdata($user_id);
    if (!$user) {
      wp_send_json_error(['message' => __('User not found', 'heirloom-gallery')]);
    }
    
    // Get role defaults
    $user_role = HEIRGAPR_Auth::get_user_role($user_id);
    $role_defaults = HEIRGAPR_Core::ROLE_CAPABILITY_DEFAULTS[$user_role] ?? [];
    
    // Save role defaults as explicit user capabilities (instead of deleting meta)
    if (!empty($role_defaults)) {
      update_user_meta($user_id, HEIRGAPR_Core::META_USER_CAPABILITIES, $role_defaults);
    } else {
      // If no role defaults found, just delete the meta
      delete_user_meta($user_id, HEIRGAPR_Core::META_USER_CAPABILITIES);
    }
    
    wp_send_json_success([
      'message' => $user->display_name . ' has been reset to role defaults.',
      'capabilities' => $role_defaults,
    ]);
  }

  public static function ajax_check_user_custom_capabilities() {
    check_ajax_referer('heirgapr_admin_nonce', 'security');
    
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_check_user_custom_capabilities');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }

    // All users can have custom capabilities
    $user_id = intval(wp_unslash($_POST['user_id'] ?? 0));
    if (!$user_id) {
      wp_send_json_error(['message' => __('Invalid user ID', 'heirloom-gallery')]);
    }
    
    $user = get_userdata($user_id);
    if (!$user) {
      wp_send_json_error(['message' => __('User not found', 'heirloom-gallery')]);
    }
    
    // Use the helper to determine if user has custom capabilities
    $has_custom = HEIRGAPR_Auth::has_custom_capabilities($user_id);
    
    wp_send_json_success([
      'user_id' => $user_id,
      'has_custom' => $has_custom,
    ]);
  }

  // ========================================
  // ALBUMS MANAGEMENT HANDLERS
  // ========================================

  /**
   * Get all albums for the gallery dropdown filter
   * Public endpoint - used to populate the album filter in the gallery view
   */
  public static function ajax_get_albums() {
    // Explicit nonce check for WordPress.org compliance
    $nonce_verified = check_ajax_referer(
      is_user_logged_in() ? 'heirgapr_admin_nonce' : 'heirgapr_public_nonce',
      'security',
      false
    );
    if (!$nonce_verified) {
      wp_send_json_error(['message' => __('Security check failed', 'heirloom-gallery')], 403);
    }
    
    try {
      // Allow access if gallery is public OR user is logged in
      $visibility = get_option('HEIRGAPR_Gallery_visibility', 'private');
      if ($visibility !== 'public' && !is_user_logged_in()) {
        wp_send_json_error(['message' => __('Must be logged in', 'heirloom-gallery')], 401);
        return;
      }
      
      if (!class_exists('HEIRGAPR_Analytics')) {
        require_once dirname(__FILE__) . '/class-analytics.php';
      }
      
      global $wpdb;
      
      if (!class_exists('HEIRGAPR_Core')) {
        wp_send_json_error(['message' => __('Configuration error: HEIRGAPR_Core missing', 'heirloom-gallery')], 500);
        return;
      }
      
      // Check if caller wants to include albums with zero engagement (default: true)
      $include_zero_engagement = true;
      if (isset($_POST['include_zero_engagement'])) {
        $val = sanitize_text_field(wp_unslash($_POST['include_zero_engagement']));
        if ($val === 'false' || $val === '0' || $val === false || $val === 0) {
          $include_zero_engagement = false;
        } elseif ($val === 'true' || $val === '1' || $val === true || $val === 1) {
          $include_zero_engagement = true;
        }
      }
      
      // Compute directly from engagement tables - no stale cache
      $where_clause = "p.post_type = %s AND p.post_status = %s";
      $join_clause_extra = ""; // Extra joins for collection filtering
      
      // Exclude system-generated unorganized albums from dropdown
      $where_clause .= $wpdb->prepare(
        " AND p.ID NOT IN (SELECT post_id FROM {$wpdb->prefix}postmeta WHERE meta_key = %s AND meta_value = '1')",
        HEIRGAPR_Core::META_ALBUM_IS_UNORGANIZED
      );
      
      // Filter by user's accessible collections if user is restricted
      $user_id = get_current_user_id();
      $is_user_restricted = is_user_logged_in() && HEIRGAPR_Auth::is_user_restricted($user_id);
      
      if ($is_user_restricted) {
        $allowed_collections = HEIRGAPR_Auth::get_user_restrictions($user_id);
        if (!empty($allowed_collections)) {
          // Only show albums from collections the user has access to
          $collection_ids = implode(',', array_map('intval', $allowed_collections));
          $join_clause_extra = "INNER JOIN {$wpdb->prefix}heirloom_collection_albums ca ON p.ID = ca.album_id";
          $where_clause .= " AND ca.collection_id IN (" . $collection_ids . ")";
        } else {
          // User is restricted but has no allowed collections - show no albums
          $where_clause .= " AND 1=0";
        }
      }
      
      // Check if engagement tables exist (only if engagement add-on is installed)
      $engagement_tables_exist = (
        $wpdb->get_var("SHOW TABLES LIKE '{$wpdb->prefix}heirloom_image_views'") === "{$wpdb->prefix}heirloom_image_views" &&
        $wpdb->get_var("SHOW TABLES LIKE '{$wpdb->prefix}heirloom_image_likes'") === "{$wpdb->prefix}heirloom_image_likes" &&
        $wpdb->get_var("SHOW TABLES LIKE '{$wpdb->prefix}heirloom_image_comments'") === "{$wpdb->prefix}heirloom_image_comments"
      );
      
      if ($engagement_tables_exist) {
        $join_clause = "LEFT JOIN {$wpdb->prefix}heirloom_album_images ai ON p.ID = ai.album_id
                        LEFT JOIN {$wpdb->prefix}heirloom_image_views v ON ai.image_id = v.image_id
                        LEFT JOIN {$wpdb->prefix}heirloom_image_likes l ON ai.image_id = l.image_id
                        LEFT JOIN {$wpdb->prefix}heirloom_image_comments c ON ai.image_id = c.image_id";
      } else {
        // Fallback: no engagement tables - just get basic album data
        $join_clause = "LEFT JOIN {$wpdb->prefix}heirloom_album_images ai ON p.ID = ai.album_id";
      }
      
      // Combine join clauses
      $join_clause = $join_clause_extra . " " . $join_clause;
      
      if (!$include_zero_engagement && !$engagement_tables_exist) {
        // Can't filter by engagement if tables don't exist - just include all albums
        $include_zero_engagement = true;
      }
      
      if (!$include_zero_engagement) {
        $where_clause .= " AND (v.id IS NOT NULL OR l.id IS NOT NULL OR c.id IS NOT NULL)";
      }
      
      // Build SELECT clause based on whether engagement tables exist
      if ($engagement_tables_exist) {
        $sql_template = "SELECT 
          p.ID as album_id,
          p.post_title as name,
          COUNT(DISTINCT ai.image_id) as image_count,
          COUNT(DISTINCT v.id) as view_count,
          COUNT(DISTINCT l.id) as like_count,
          COUNT(DISTINCT c.id) as comment_count,
          (COUNT(DISTINCT v.id) * " . (float)HEIRGAPR_Core::ENGAGEMENT_WEIGHT_VIEW . " + 
           COUNT(DISTINCT l.id) * " . (float)HEIRGAPR_Core::ENGAGEMENT_WEIGHT_LIKE . " + 
           COUNT(DISTINCT c.id) * " . (float)HEIRGAPR_Core::ENGAGEMENT_WEIGHT_COMMENT . ") as engagement_score,
          'stable' as engagement_trend,
          SUM(CASE WHEN DATE(v.created_at) = CURDATE() THEN 1 ELSE 0 END) as views_today,
          SUM(CASE WHEN DATE(l.created_at) = CURDATE() THEN 1 ELSE 0 END) as likes_today,
          SUM(CASE WHEN DATE(c.created_at) = CURDATE() THEN 1 ELSE 0 END) as comments_today,
          SUM(CASE WHEN WEEK(v.created_at) = WEEK(CURDATE()) THEN 1 ELSE 0 END) as views_this_week,
          SUM(CASE WHEN WEEK(l.created_at) = WEEK(CURDATE()) THEN 1 ELSE 0 END) as likes_this_week,
          SUM(CASE WHEN WEEK(c.created_at) = WEEK(CURDATE()) THEN 1 ELSE 0 END) as comments_this_week,
          SUM(CASE WHEN MONTH(v.created_at) = MONTH(CURDATE()) AND YEAR(v.created_at) = YEAR(CURDATE()) THEN 1 ELSE 0 END) as views_this_month,
          SUM(CASE WHEN MONTH(l.created_at) = MONTH(CURDATE()) AND YEAR(l.created_at) = YEAR(CURDATE()) THEN 1 ELSE 0 END) as likes_this_month,
          SUM(CASE WHEN MONTH(c.created_at) = MONTH(CURDATE()) AND YEAR(c.created_at) = YEAR(CURDATE()) THEN 1 ELSE 0 END) as comments_this_month,
          SUM(CASE WHEN YEAR(v.created_at) = YEAR(CURDATE()) THEN 1 ELSE 0 END) as views_this_year,
          SUM(CASE WHEN YEAR(l.created_at) = YEAR(CURDATE()) THEN 1 ELSE 0 END) as likes_this_year,
          SUM(CASE WHEN YEAR(c.created_at) = YEAR(CURDATE()) THEN 1 ELSE 0 END) as comments_this_year
        FROM {$wpdb->posts} p
        " . $join_clause . "
        WHERE " . $where_clause . "
        GROUP BY p.ID, p.post_title
        ORDER BY engagement_score DESC, p.post_title ASC";
      } else {
        // Fallback query without engagement data
        $sql_template = "SELECT 
          p.ID as album_id,
          p.post_title as name,
          COUNT(DISTINCT ai.image_id) as image_count,
          0 as view_count,
          0 as like_count,
          0 as comment_count,
          0 as engagement_score,
          'stable' as engagement_trend,
          0 as views_today,
          0 as likes_today,
          0 as comments_today,
          0 as views_this_week,
          0 as likes_this_week,
          0 as comments_this_week,
          0 as views_this_month,
          0 as likes_this_month,
          0 as comments_this_month,
          0 as views_this_year,
          0 as likes_this_year,
          0 as comments_this_year
        FROM {$wpdb->posts} p
        " . $join_clause . "
        WHERE " . $where_clause . "
        GROUP BY p.ID, p.post_title
        ORDER BY p.post_title ASC";
      }
      
      // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql_template is safely prepared via $wpdb->prepare() below
      $query = $wpdb->prepare($sql_template, 'heirloom_album', 'publish');
      
      // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $query is prepared via $wpdb->prepare() above
      $albums_with_analytics = $wpdb->get_results($query);
      
      if ($wpdb->last_error) {
        /* translators: %s is the database error message */
        wp_send_json_error(['message' => sprintf(__('Database error: %s', 'heirloom-gallery'), $wpdb->last_error)], 500);
        return;
      }
      
      $albums = [];
      
      if (is_array($albums_with_analytics)) {
        foreach ($albums_with_analytics as $row) {
          $album_id = (int)$row->album_id;
          
          // Extract engagement values
          $view_count = (int)$row->view_count;
          $like_count = (int)$row->like_count;
          $comment_count = (int)$row->comment_count;
          $engagement_score = (float)$row->engagement_score;
          $views_today = (int)$row->views_today;
          $likes_today = (int)$row->likes_today;
          $comments_today = (int)$row->comments_today;
          $views_this_week = (int)$row->views_this_week;
          $likes_this_week = (int)$row->likes_this_week;
          $comments_this_week = (int)$row->comments_this_week;
          $views_this_month = (int)$row->views_this_month;
          $likes_this_month = (int)$row->likes_this_month;
          $comments_this_month = (int)$row->comments_this_month;
          $views_this_year = (int)$row->views_this_year;
          $likes_this_year = (int)$row->likes_this_year;
          $comments_this_year = (int)$row->comments_this_year;
          
          // UPDATE CACHE TABLE: Store computed album analytics
          $album_analytics_exists = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}heirloom_album_analytics WHERE album_id = %d",
            $album_id
          ));
          
          if ($album_analytics_exists) {
            $wpdb->update(
              $wpdb->prefix . 'heirloom_album_analytics',
              [
                'view_count' => $view_count,
                'like_count' => $like_count,
                'comment_count' => $comment_count,
                'views_today' => $views_today,
                'likes_today' => $likes_today,
                'comments_today' => $comments_today,
                'views_this_week' => $views_this_week,
                'likes_this_week' => $likes_this_week,
                'comments_this_week' => $comments_this_week,
                'views_this_month' => $views_this_month,
                'likes_this_month' => $likes_this_month,
                'comments_this_month' => $comments_this_month,
                'views_this_year' => $views_this_year,
                'likes_this_year' => $likes_this_year,
                'comments_this_year' => $comments_this_year,
                'engagement_score' => $engagement_score,
                'engagement_trend' => $row->engagement_trend,
                'updated_at' => current_time('mysql', false),
              ],
              ['album_id' => $album_id],
              ['%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%f', '%s', '%s'],
              ['%d']
            );
          } else {
            $wpdb->insert(
              $wpdb->prefix . 'heirloom_album_analytics',
              [
                'album_id' => $album_id,
                'view_count' => $view_count,
                'like_count' => $like_count,
                'comment_count' => $comment_count,
                'views_today' => $views_today,
                'likes_today' => $likes_today,
                'comments_today' => $comments_today,
                'views_this_week' => $views_this_week,
                'likes_this_week' => $likes_this_week,
                'comments_this_week' => $comments_this_week,
                'views_this_month' => $views_this_month,
                'likes_this_month' => $likes_this_month,
                'comments_this_month' => $comments_this_month,
                'views_this_year' => $views_this_year,
                'likes_this_year' => $likes_this_year,
                'comments_this_year' => $comments_this_year,
                'engagement_score' => $engagement_score,
                'engagement_trend' => $row->engagement_trend,
                'created_at' => current_time('mysql', true),
                'updated_at' => current_time('mysql', true),
              ],
              ['%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%f', '%s', '%s', '%s']
            );
          }
          
          $albums[] = [
            'id' => $album_id,
            'name' => $row->name,
            'count' => (int)$row->image_count,
            'analytics' => [
              'view_count' => $view_count,
              'like_count' => $like_count,
              'comment_count' => $comment_count,
              'views_today' => $views_today,
              'views_this_week' => $views_this_week,
              'views_this_month' => $views_this_month,
              'views_this_year' => $views_this_year,
              'likes_today' => $likes_today,
              'likes_this_week' => $likes_this_week,
              'likes_this_month' => $likes_this_month,
              'likes_this_year' => $likes_this_year,
              'comments_today' => $comments_today,
              'comments_this_week' => $comments_this_week,
              'comments_this_month' => $comments_this_month,
              'comments_this_year' => $comments_this_year,
              'engagement_score' => $engagement_score,
              'engagement_trend' => $row->engagement_trend,
            ],
          ];
        }
      }
      
      wp_send_json_success([
        'albums' => $albums,
        'total_albums' => count($albums),
      ]);
      
    } catch (Throwable $e) {
      /* translators: %s is the exception error message */
      wp_send_json_error(['message' => sprintf(__('Error: %s', 'heirloom-gallery'), $e->getMessage())], 500);
    }
  }

  public static function ajax_get_albums_people() {
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_get_albums_people');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }
    
    $albums_meta = isset($_POST['metadata']) ? json_decode(wp_unslash($_POST['metadata']), true) : [];
    
    // Debug logging removed for cleaner output
    
    $albums = self::albums_with_counts();
    $people = self::people_with_counts();
    
    // Debug logging removed for cleaner output
    
    wp_send_json_success([
      'albums' => $albums,
      'people' => $people
    ]);
  }

  public static function ajax_add_album() {
    $t_start = microtime(true);
    heirloom_debug_log('[AJAX] ajax_add_album() called');
    
    check_ajax_referer('heirgapr_admin_nonce', 'security');
    
    $t0 = microtime(true);
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_add_album');
    $t1 = microtime(true);
    heirloom_debug_log('[AJAX] verify_ajax_request took ' . round(($t1 - $t0) * 1000, 2) . 'ms');
    
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }

    $album_name = isset($_POST['album_name']) ? sanitize_text_field(wp_unslash($_POST['album_name'])) : '';
    $description = isset($_POST['description']) ? sanitize_textarea_field(wp_unslash($_POST['description'])) : '';
    
    if (!$album_name) {
      wp_send_json_error(['message' => __('Album name is required', 'heirloom-gallery')]);
    }
    
    $max_len = heirgapr_MAX_NAME_LENGTH;
    heirloom_debug_log('[AJAX] album_name length check', ['strlen' => strlen($album_name), 'MAX' => $max_len]);
    
    if (strlen($album_name) > $max_len) {
      /* translators: %d is the maximum character length allowed for album name */
      wp_send_json_error(['message' => sprintf(__('Album name cannot exceed %d characters', 'heirloom-gallery'), $max_len)]);
    }
    
    // Album limits removed - all users can create unlimited albums
    
    $t4 = microtime(true);
    heirloom_debug_log('[AJAX] About to call wp_insert_post');
    
    $album_id = wp_insert_post([
      'post_type' => 'heirloom_album',
      'post_title' => $album_name,
      'post_status' => 'publish',
      'post_author' => get_current_user_id(),
    ], true);
    
    $t5 = microtime(true);
    heirloom_debug_log('[AJAX] wp_insert_post took ' . round(($t5 - $t4) * 1000, 2) . 'ms');
    
    if (is_wp_error($album_id)) {
      wp_send_json_error(['message' => $album_id->get_error_message()]);
    }
    
    // Save album metadata (description)
    if (!empty($description)) {
      HEIRGAPR_Database::update_album_metadata($album_id, $description, 0);
    }
    
    // Validate collection associations for restricted managers
    $current_user_id = get_current_user_id();
    $is_restricted = HEIRGAPR_Auth::is_user_restricted($current_user_id);
    
    if ($is_restricted) {
      $collections = isset($_POST['collections']) ? wp_unslash($_POST['collections']) : [];
      
      // Ensure collections is an array
      if (!is_array($collections)) {
        $collections = [];
      }
      
      // Sanitize collection IDs
      $collections = array_filter(array_map('intval', $collections));
      
      // Validate that user has access to all selected collections
      $user_collections_meta = get_user_meta($current_user_id, HEIRGAPR_Core::META_USER_RESTRICTIONS, true);
      $user_collections = $user_collections_meta ? (array)$user_collections_meta : [];
      $user_collection_ids = array_map('intval', $user_collections);
      
      // Verify all selected collections belong to user's accessible collections
      foreach ($collections as $collection_id) {
        if (!in_array($collection_id, $user_collection_ids)) {
          // User tried to associate album with a collection they don't have access to
          wp_delete_post($album_id, true);
          wp_send_json_error(['message' => __('Invalid collection selection', 'heirloom-gallery')], 403);
        }
      }
      
      // Associate album to selected collections via junction table
      global $wpdb;
      $junction_table = $wpdb->prefix . 'heirloom_collection_albums';
      
      foreach ($collections as $collection_id) {
        $wpdb->insert(
          $junction_table,
          [
            'collection_id' => $collection_id,
            'album_id' => $album_id,
          ],
          ['%d', '%d']
        );
      }
    }
    
    $t_end = microtime(true);
    heirloom_debug_log('[AJAX] ajax_add_album() TOTAL TIME: ' . round(($t_end - $t_start) * 1000, 2) . 'ms');
    
    wp_send_json_success(['message' => __('Album created successfully.', 'heirloom-gallery'), 'album_id' => $album_id]);
  }

  public static function ajax_rename_album() {
    $t0 = microtime(true);
    heirloom_debug_log('[AJAX] ajax_rename_album() called');
    
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_rename_album');
    $t1 = microtime(true);
    heirloom_debug_log('[AJAX] verify_ajax_request took ' . round(($t1 - $t0) * 1000, 2) . 'ms');
    
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }
    
    $album_id = isset($_POST['album_id']) ? intval(wp_unslash($_POST['album_id'])) : 0;
    $new_name = isset($_POST['new_name']) ? sanitize_text_field(wp_unslash($_POST['new_name'])) : '';
    
    heirloom_debug_log('[AJAX] rename_album params', ['album_id' => $album_id, 'new_name' => $new_name]);
    
    if (!$album_id || !$new_name) {
      wp_send_json_error(['message' => __('Invalid album ID or name.', 'heirloom-gallery')]);
    }
    
    // Check if user can access this album (for restricted users)
    $user_id = get_current_user_id();
    if (!HEIRGAPR_Auth::user_can_access_album($user_id, $album_id)) {
      wp_send_json_error(['message' => 'You do not have access to this album'], 403);
    }
    
    $max_len = heirgapr_MAX_NAME_LENGTH;
    heirloom_debug_log('[AJAX] name_length_check', ['strlen' => strlen($new_name), 'MAX' => $max_len]);
    
    if (strlen($new_name) > $max_len) {
      /* translators: %d is the maximum character length allowed for album name */
      wp_send_json_error(['message' => sprintf(__('Album name cannot exceed %d characters', 'heirloom-gallery'), $max_len)]);
    }
    
    // Verify album exists
    $album = get_post($album_id);
    if (!$album || $album->post_type !== 'heirloom_album') {
      wp_send_json_error(['message' => __('Album not found', 'heirloom-gallery')]);
    }
    
    heirloom_debug_log('[AJAX] About to update post', ['album_id' => $album_id, 'new_name' => $new_name]);
    
    $t_wp_update = microtime(true);
    $result = wp_update_post([
      'ID' => $album_id,
      'post_title' => $new_name,
    ], true);
    $t_after = microtime(true);
    heirloom_debug_log('[AJAX] wp_update_post took ' . round(($t_after - $t_wp_update) * 1000, 2) . 'ms');
    
    if (is_wp_error($result)) {
      wp_send_json_error(['message' => $result->get_error_message()]);
    }
    
    wp_send_json_success(['message' => __('Album renamed successfully.', 'heirloom-gallery')]);
  }

  public static function ajax_delete_album() {
    check_ajax_referer('heirgapr_admin_nonce', 'security');
    
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_delete_album');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }
    
    $album_id = isset($_POST['album_id']) ? intval(wp_unslash($_POST['album_id'])) : 0;
    $force_delete = isset($_POST['force']) && sanitize_text_field(wp_unslash($_POST['force'])) === 'true';
    
    if (!$album_id) {
      wp_send_json_error(['message' => __('Invalid album ID', 'heirloom-gallery')]);
    }
    if (!$album_id) {
      wp_send_json_error(['message' => __('Invalid album ID', 'heirloom-gallery')]);
    }
    
    // Check if user can access this album (for restricted users)
    $user_id = get_current_user_id();
    if (!HEIRGAPR_Auth::user_can_access_album($user_id, $album_id)) {
      wp_send_json_error(['message' => 'You do not have access to this album'], 403);
    }
    
    // Check if album exists and has photos
    $album = get_post($album_id);
    if (!$album || $album->post_type !== 'heirloom_album') {
      wp_send_json_error(['message' => __('Album not found', 'heirloom-gallery')]);
    }

    // Prevent deletion of collection uploads albums
    if (!HEIRGAPR_Auth::can_delete_album($album_id)) {
      wp_send_json_error(['message' => __('This album is system-protected and cannot be deleted.', 'heirloom-gallery')], 403);
    }
    
    $image_count = HEIRGAPR_Database::get_album_image_count_cpt($album_id);
    
    if ($image_count > 0 && !$force_delete) {
      wp_send_json_error([
        'message' => "This album contains {$image_count} photo(s). Are you sure you want to delete it? This will untag all photos from this album.",
        'needs_confirmation' => true,
        'count' => $image_count,
      ]);
    }
    
    // Get all images in this album BEFORE deletion
    $affected_images = HEIRGAPR_Database::get_images_for_album_cpt($album_id);
    
    // Delete the album post
    $result = wp_delete_post($album_id, true); // true = permanent delete
    
    if (!$result) {
      wp_send_json_error(['message' => __('Failed to delete album.', 'heirloom-gallery')]);
    }
    
    // Delete all junction relationships for this album
    global $wpdb;
    $wpdb->delete($wpdb->prefix . 'heirloom_album_images', ['album_id' => $album_id]);
    
    // Clean up collection-album associations (album removed from all collections)
    $wpdb->delete($wpdb->prefix . 'heirloom_collection_albums', ['album_id' => $album_id]);
    
    // Clean up any shares for this album
    $wpdb->delete(
      $wpdb->prefix . 'heirloom_shares',
      ['type' => 'album', 'target_id' => $album_id],
      ['%s', '%d']
    );
    
    wp_send_json_success(['message' => __('Album deleted successfully.', 'heirloom-gallery')]);
  }

  public static function ajax_get_album_meta() {
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_get_album_meta');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }
    
    $album_id = intval(wp_unslash($_POST['album_id'] ?? 0));
    
    if (!$album_id) {
      wp_send_json_error(['message' => __('Invalid album ID', 'heirloom-gallery')]);
    }
    
    // Check if user can access this album (for restricted users)
    $user_id = get_current_user_id();
    if (!HEIRGAPR_Auth::user_can_access_album($user_id, $album_id)) {
      wp_send_json_error(['message' => 'You do not have access to this album'], 403);
    }
    
    $album = get_post($album_id);
    if (!$album || $album->post_type !== 'heirloom_album') {
      wp_send_json_error(['message' => __('Album not found', 'heirloom-gallery')]);
    }
    
    // Fetch metadata
    $metadata = HEIRGAPR_Database::get_album_metadata($album_id);
    
    wp_send_json_success([
      'id' => $album_id,
      'name' => $album->post_title,
      'description' => $metadata['description'],
      'cover_image_id' => $metadata['cover_image_id'],
      'cover_image_url' => $metadata['cover_image_url'],
    ]);
  }

  public static function ajax_edit_album() {
    check_ajax_referer('heirgapr_admin_nonce', 'security');
    
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_edit_album');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }

    $album_id = isset($_POST['album_id']) ? intval(wp_unslash($_POST['album_id'])) : 0;
    $name = isset($_POST['name']) ? sanitize_text_field(wp_unslash($_POST['name'])) : '';
    $description = isset($_POST['description']) ? sanitize_textarea_field(wp_unslash($_POST['description'])) : '';
    $cover_image_id = isset($_POST['cover_image_id']) ? intval(wp_unslash($_POST['cover_image_id'])) : 0;
    
    if (!$album_id) {
      wp_send_json_error(['message' => __('Invalid album ID', 'heirloom-gallery')]);
    }
    
    if (!$name) {
      wp_send_json_error(['message' => __('Album name is required', 'heirloom-gallery')]);
    }
    
    // Check if user can access this album (for restricted users)
    $user_id = get_current_user_id();
    if (!HEIRGAPR_Auth::user_can_access_album($user_id, $album_id)) {
      wp_send_json_error(['message' => 'You do not have access to this album'], 403);
    }
    
    $album = get_post($album_id);
    if (!$album || $album->post_type !== 'heirloom_album') {
      wp_send_json_error(['message' => __('Album not found', 'heirloom-gallery')]);
    }

    // Prevent editing of collection uploads albums
    if (!HEIRGAPR_Auth::can_edit_album($album_id)) {
      wp_send_json_error(['message' => __('This album is system-protected and cannot be edited.', 'heirloom-gallery')], 403);
    }
    
    // Update album post title
    wp_update_post([
      'ID' => $album_id,
      'post_title' => $name,
    ]);
    
    // Update album metadata
    HEIRGAPR_Database::update_album_metadata($album_id, $description, $cover_image_id);
    
    // Get updated metadata
    $metadata = HEIRGAPR_Database::get_album_metadata($album_id);
    
    wp_send_json_success([
      'message' => 'Album updated successfully.',
      'name' => $name,
      'description' => $description,
      'cover_image_id' => $metadata['cover_image_id'],
      'cover_image_url' => $metadata['cover_image_url'],
    ]);
  }

  public static function ajax_get_album_images() {
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_get_album_images');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }
    
    $album_id = intval(wp_unslash($_POST['album_id'] ?? 0));
    $page = intval(wp_unslash($_POST['page'] ?? 1));
    $per_page = 20;
    $sort = sanitize_text_field(wp_unslash($_POST['sort'] ?? 'newest'));
    
    if (!$album_id) {
      wp_send_json_error(['message' => __('Invalid album ID', 'heirloom-gallery')]);
    }
    
    // Check if user can access this album (for restricted users)
    $user_id = get_current_user_id();
    if (!HEIRGAPR_Auth::user_can_access_album($user_id, $album_id)) {
      wp_send_json_error(['message' => 'You do not have access to this album'], 403);
    }
    
    $album = get_post($album_id);
    if (!$album || $album->post_type !== 'heirloom_album') {
      wp_send_json_error(['message' => __('Album not found', 'heirloom-gallery')]);
    }
    
    global $wpdb;
    $junction_table = esc_sql($wpdb->prefix . 'heirloom_album_images');
    $postmeta_table = esc_sql($wpdb->postmeta);
    $posts_table = esc_sql($wpdb->posts);
    
    // Build sort clause
    $order_clause = 'p.post_date DESC'; // default: newest
    if ($sort === 'oldest') {
      $order_clause = 'p.post_date ASC';
    } elseif ($sort === 'year-desc') {
      $order_clause = 'YEAR(p.post_date) DESC, p.post_date DESC';
    } elseif ($sort === 'year-asc') {
      $order_clause = 'YEAR(p.post_date) ASC, p.post_date ASC';
    }
    
    $offset = ($page - 1) * $per_page;
    
    // Get total count (excluding deleted images)
    $total = $wpdb->get_var($wpdb->prepare(
      "SELECT COUNT(*) FROM {$posts_table} p
       INNER JOIN {$junction_table} hai ON p.ID = hai.image_id
       LEFT JOIN {$postmeta_table} pm ON (p.ID = pm.post_id AND pm.meta_key = %s)
       WHERE hai.album_id = %d
       AND p.post_type = 'heirloom_image'
       AND p.post_status = 'publish'
       AND (pm.meta_value IS NULL OR pm.meta_value != '1')",
      HEIRGAPR_Core::META_DEL,
      $album_id
    ));
    
    // Get images for this page (excluding deleted images)
    $images = $wpdb->get_results($wpdb->prepare(
      "SELECT p.ID, p.post_title, p.post_date FROM {$posts_table} p
       INNER JOIN {$junction_table} hai ON p.ID = hai.image_id
       LEFT JOIN {$postmeta_table} pm ON (p.ID = pm.post_id AND pm.meta_key = %s)
       WHERE hai.album_id = %d
       AND p.post_type = 'heirloom_image'
       AND p.post_status = 'publish'
       AND (pm.meta_value IS NULL OR pm.meta_value != '1')
       ORDER BY " . esc_sql($order_clause) . "
       LIMIT %d, %d",
      HEIRGAPR_Core::META_DEL,
      $album_id,
      $offset,
      $per_page
    ));
    
    $image_data = [];
    foreach ($images as $image) {
      // Get thumbnail URL using direct file path (same as gallery page)
      $thumb_hash = get_post_meta($image->ID, HEIRGAPR_Core::META_THUMB_HASH, true);
      $thumb_url = '';
      if ($thumb_hash) {
        $uploads_dir = wp_upload_dir();
        $thumb_url = $uploads_dir['baseurl'] . '/heirloom-gallery/gallery-thumbs/' . $thumb_hash . '.jpg';
      }
      // Full URL uses AJAX endpoint for access control
      $full_url = admin_url('admin-ajax.php?action=heirgapr_serve_image&id=' . $image->ID . '&size=full');
      
      $image_data[] = [
        'id' => (int)$image->ID,
        'title' => $image->post_title,
        'url' => $full_url,
        'thumbnail_url' => $thumb_url,
      ];
    }
    
    wp_send_json_success([
      'images' => $image_data,
      'total' => (int)$total,
      'page' => $page,
      'per_page' => $per_page,
      'has_more' => ($offset + $per_page) < $total,
    ]);
  }

  // ========================================
  // PEOPLE MANAGEMENT HANDLERS
  // ========================================

  public static function ajax_add_person() {
    check_ajax_referer('heirgapr_admin_nonce', 'security');
    
    heirloom_debug_log('[AJAX] ajax_add_person() called');
    
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_add_person');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }

    $user_id = get_current_user_id();
    $display_name = isset($_POST['display_name']) ? sanitize_text_field(wp_unslash($_POST['display_name'])) : '';
    $first_name = isset($_POST['first_name']) ? sanitize_text_field(wp_unslash($_POST['first_name'])) : '';
    $last_name = isset($_POST['last_name']) ? sanitize_text_field(wp_unslash($_POST['last_name'])) : '';
    $birth_date = isset($_POST['birth_date']) ? sanitize_text_field(wp_unslash($_POST['birth_date'])) : '';
    $bio = isset($_POST['bio']) ? wp_kses_post(wp_unslash($_POST['bio'])) : '';
    $collection_ids_raw = isset($_POST['collection_ids']) ? wp_unslash($_POST['collection_ids']) : [];
    
    if (!$display_name) {
      wp_send_json_error(['message' => __('Display name is required.', 'heirloom-gallery')]);
    }
    
    $max_len = heirgapr_MAX_NAME_LENGTH;
    heirloom_debug_log('[AJAX] display_name length check', ['strlen' => strlen($display_name), 'MAX' => $max_len]);
    
    if (strlen($display_name) > $max_len) {
      /* translators: %d is the maximum character length allowed for person display name */
      wp_send_json_error(['message' => sprintf(__('Display name cannot exceed %d characters', 'heirloom-gallery'), $max_len)]);
    }
    
    // Create new person post
    $person_id = wp_insert_post([
      'post_type' => 'heirloom_person',
      'post_title' => $display_name,
      'post_status' => 'publish',
      'post_author' => get_current_user_id(),
    ], true);
    
    if (is_wp_error($person_id)) {
      wp_send_json_error(['message' => $person_id->get_error_message()]);
    }
    
    // Store metadata
    update_post_meta($person_id, 'heirgapr_first_name', $first_name);
    update_post_meta($person_id, 'heirgapr_last_name', $last_name);
    update_post_meta($person_id, 'heirgapr_birth_date', $birth_date);
    update_post_meta($person_id, 'heirgapr_bio', $bio);
    
    // Handle collection assignments
    global $wpdb;
    $table = $wpdb->prefix . 'heirloom_collection_people';
    $collections_to_add = [];
    
    // If collection_ids is "all" (unrestricted user selecting checkbox), add to all collections
    if ($collection_ids_raw === 'all') {
      $collections = HEIRGAPR_Database::get_collections();
      if (!empty($collections)) {
        foreach ($collections as $collection) {
          $collections_to_add[] = $collection->ID;
        }
      }
    } 
    // If collection_ids is an array (restricted user, automatically set to their collections)
    elseif (is_array($collection_ids_raw) && !empty($collection_ids_raw)) {
      $collection_ids_filtered = array_filter(array_map('intval', $collection_ids_raw));
      
      // For restricted users, only allow adding to their accessible collections
      if (HEIRGAPR_Auth::is_user_restricted($user_id)) {
        $user_collections = HEIRGAPR_Auth::get_user_restrictions($user_id);
        $collections_to_add = array_intersect($collection_ids_filtered, $user_collections);
      } else {
        $collections_to_add = $collection_ids_filtered;
      }
    }
    
    // Insert collection-people entries
    if (!empty($collections_to_add)) {
      foreach ($collections_to_add as $collection_id) {
        $wpdb->insert(
          $table,
          ['collection_id' => $collection_id, 'person_id' => $person_id],
          ['%d', '%d']
        );
      }
    }
    
    wp_send_json_success(['message' => __('Person added successfully.', 'heirloom-gallery'), 'person_id' => $person_id]);
  }

  public static function ajax_edit_person() {
    heirloom_debug_log('[AJAX] ajax_edit_person() called');
    
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_edit_person');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }

    $person_id = intval($_POST['person_id'] ?? 0);
    $display_name = sanitize_text_field(wp_unslash($_POST['display_name'] ?? ''));
    $first_name = sanitize_text_field(wp_unslash($_POST['first_name'] ?? ''));
    $last_name = sanitize_text_field(wp_unslash($_POST['last_name'] ?? ''));
    $birth_date = sanitize_text_field(wp_unslash($_POST['birth_date'] ?? ''));
    $bio = wp_kses_post(wp_unslash($_POST['bio'] ?? ''));
    $collection_ids_raw = isset($_POST['collection_ids']) ? (array)wp_unslash($_POST['collection_ids']) : [];
    
    if (!$person_id || !$display_name) {
      wp_send_json_error(['message' => __('Invalid person ID or display name.', 'heirloom-gallery')]);
    }
    
    $max_len = heirgapr_MAX_NAME_LENGTH;
    heirloom_debug_log('[AJAX] display_name length check', ['strlen' => strlen($display_name), 'MAX' => $max_len]);
    
    if (strlen($display_name) > $max_len) {
      /* translators: %d is the maximum character length allowed for person display name */
      wp_send_json_error(['message' => sprintf(__('Display name cannot exceed %d characters', 'heirloom-gallery'), $max_len)]);
    }
    
    // Verify person exists
    $person = get_post($person_id);
    if (!$person || $person->post_type !== 'heirloom_person') {
      wp_send_json_error(['message' => __('Person not found', 'heirloom-gallery')]);
    }
    
    // Update person post
    wp_update_post([
      'ID' => $person_id,
      'post_title' => $display_name,
    ], true);
    
    // Store metadata
    update_post_meta($person_id, 'heirgapr_first_name', $first_name);
    update_post_meta($person_id, 'heirgapr_last_name', $last_name);
    update_post_meta($person_id, 'heirgapr_birth_date', $birth_date);
    update_post_meta($person_id, 'heirgapr_bio', $bio);
    
    // Handle collection updates (for restricted users)
    if (!empty($collection_ids_raw)) {
      $user_id = get_current_user_id();
      $collection_ids = array_filter(array_map('intval', $collection_ids_raw));
      
      // For restricted users, only allow updating collections they have access to
      $allowed_collections = $collection_ids;
      if (HEIRGAPR_Auth::is_user_restricted($user_id)) {
        $user_collections = HEIRGAPR_Auth::get_user_restrictions($user_id);
        // Intersect: only allow updating collections the user has access to
        $allowed_collections = array_intersect($collection_ids, $user_collections);
      }
      
      // Delete all existing collection-people entries for this person
      global $wpdb;
      $table = $wpdb->prefix . 'heirloom_collection_people';
      $wpdb->delete($table, ['person_id' => $person_id], ['%d']);
      
      // Insert new collection-people entries
      foreach ($allowed_collections as $collection_id) {
        $wpdb->insert(
          $table,
          ['collection_id' => $collection_id, 'person_id' => $person_id],
          ['%d', '%d']
        );
      }
    }
    
    wp_send_json_success(['message' => __('Person updated successfully.', 'heirloom-gallery')]);
  }

  public static function ajax_get_person_meta() {
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_get_person_meta');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }
    
    $person_id = intval($_POST['person_id'] ?? 0);
    
    if (!$person_id) {
      wp_send_json_error(['message' => __('Invalid person ID', 'heirloom-gallery')]);
    }
    
    $person = get_post($person_id);
    if (!$person || $person->post_type !== 'heirloom_person') {
      wp_send_json_error(['message' => __('Person not found', 'heirloom-gallery')]);
    }
    
    // Fetch metadata
    $first_name = get_post_meta($person_id, 'heirgapr_first_name', true) ?: '';
    $last_name = get_post_meta($person_id, 'heirgapr_last_name', true) ?: '';
    $birth_date = get_post_meta($person_id, 'heirgapr_birth_date', true) ?: '';
    $bio = get_post_meta($person_id, 'heirgapr_bio', true) ?: '';
    
    // Build avatar URL from image ID
    $avatar_url = '';
    $avatar_image_id = get_post_meta($person_id, 'heirgapr_person_avatar_image_id', true);
    if (!empty($avatar_image_id)) {
      $thumb_hash = get_post_meta($avatar_image_id, HEIRGAPR_Core::META_THUMB_HASH, true);
      if ($thumb_hash) {
        $uploads_dir = wp_upload_dir();
        $avatar_url = $uploads_dir['baseurl'] . '/heirloom-gallery/gallery-thumbs/' . $thumb_hash . '.jpg';
      }
    }
    
    wp_send_json_success([
      'display_name' => $person->post_title,
      'first_name' => $first_name,
      'last_name' => $last_name,
      'birth_date' => $birth_date,
      'bio' => $bio,
      'avatar_url' => $avatar_url,
    ]);
  }

  public static function ajax_get_person_collections() {
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_get_person_collections');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }
    
    $person_id = intval($_POST['person_id'] ?? 0);
    
    if (!$person_id) {
      wp_send_json_error(['message' => __('Invalid person ID', 'heirloom-gallery')]);
    }
    
    $person = get_post($person_id);
    if (!$person || $person->post_type !== 'heirloom_person') {
      wp_send_json_error(['message' => __('Person not found', 'heirloom-gallery')]);
    }
    
    global $wpdb;
    $table = $wpdb->prefix . 'heirloom_collection_people';
    
    // Get collection IDs for this person
    $collection_ids = $wpdb->get_col($wpdb->prepare(
      "SELECT collection_id FROM $table WHERE person_id = %d ORDER BY collection_id",
      $person_id
    ));
    
    wp_send_json_success(['collection_ids' => array_map('intval', (array)$collection_ids)]);
  }

  public static function ajax_delete_person() {
    check_ajax_referer('heirgapr_admin_nonce', 'security');
    
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_delete_person');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }
    
    $person_id = intval($_POST['person_id'] ?? 0);
    $force_delete = isset($_POST['force']) && $_POST['force'] === 'true';
    
    if (!$person_id) {
      wp_send_json_error(['message' => __('Invalid person ID', 'heirloom-gallery')]);
    }
    
    // Check if person exists and is tagged in photos
    $person = get_post($person_id);
    if (!$person || $person->post_type !== 'heirloom_person') {
      wp_send_json_error(['message' => __('Person not found', 'heirloom-gallery')]);
    }
    
    $image_count = HEIRGAPR_Database::get_person_image_count_cpt($person_id);
    
    if ($image_count > 0 && !$force_delete) {
      wp_send_json_error([
        'message' => "{$person->post_title} is tagged in {$image_count} photo(s). Are you sure you want to delete this person? This will untag them from all photos.",
        'needs_confirmation' => true,
        'count' => $image_count,
      ]);
    }
    
    // Delete the person post
    $result = wp_delete_post($person_id, true); // true = permanent delete
    
    if (!$result) {
      wp_send_json_error(['message' => __('Failed to delete person', 'heirloom-gallery')]);
    }
    
    // Delete all junction relationships for this person
    global $wpdb;
    $wpdb->delete($wpdb->prefix . 'heirloom_person_images', ['person_id' => $person_id]);
    
    // Clean up any shares for this person
    $wpdb->delete(
      $wpdb->prefix . 'heirloom_shares',
      ['type' => 'person', 'target_id' => $person_id],
      ['%s', '%d']
    );
    
    wp_send_json_success(['message' => __('Person deleted successfully', 'heirloom-gallery')]);
  }

  public static function ajax_get_person_tagged_images() {
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_get_person_tagged_images');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }
    
    $person_id = absint(wp_unslash($_POST['person_id'] ?? 0));
    $page = max(1, absint(wp_unslash($_POST['page'] ?? 1)));
    $per_page = absint(get_option('heirgapr_images_per_load', 60));
    $sort = sanitize_key(wp_unslash($_POST['sort'] ?? 'newest'));
    $valid_sorts = ['newest', 'oldest', 'year-desc', 'year-asc'];
    $sort = in_array($sort, $valid_sorts) ? $sort : 'newest';
    
    if (!$person_id) {
      wp_send_json_error(['message' => __('Invalid person ID', 'heirloom-gallery')]);
    }
    
    // Verify person exists
    $person = get_post($person_id);
    if (!$person || $person->post_type !== 'heirloom_person') {
      wp_send_json_error(['message' => __('Person not found', 'heirloom-gallery')]);
    }
    
    // Check user can access this person (if restricted)
    $user_id = get_current_user_id();
    $is_restricted = HEIRGAPR_Auth::is_user_restricted($user_id);
    
    if ($is_restricted) {
      // Restricted user: verify person is in one of their allowed collections
      $restrictions = HEIRGAPR_Auth::get_user_restrictions($user_id);
      global $wpdb;
      $table = $wpdb->prefix . 'heirloom_collection_people';
      $collection_ids_sql = implode(',', array_map('intval', $restrictions));
      
      // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $collection_ids_sql is properly escaped above
      $found = $wpdb->get_var(
        "SELECT COUNT(*) FROM $table 
         WHERE collection_id IN ($collection_ids_sql) 
         AND person_id = " . intval($person_id)
      );
      
      if (!$found) {
        wp_send_json_error(['message' => __('You do not have access to this person', 'heirloom-gallery')], 403);
      }
    }
    
    // Get images for this person using CPT junction table
    $image_ids = HEIRGAPR_Database::get_images_for_person_cpt($person_id, 'date');
    
    // Filter by user domain if restricted
    if ($is_restricted) {
      $image_ids = array_filter($image_ids, function($image_id) use ($user_id) {
        return HEIRGAPR_Auth::user_can_access_image($user_id, $image_id);
      });
    }
    
    // Paginate the results
    $total = count($image_ids);
    $offset = ($page - 1) * $per_page;
    $image_ids = array_slice($image_ids, $offset, $per_page);
    
    $images = [];
    foreach ($image_ids as $id) {
      $thumb_hash = get_post_meta($id, HEIRGAPR_Core::META_THUMB_HASH, true);
      $uploads_dir = wp_upload_dir();
      $thumb_url = !empty($thumb_hash) ? $uploads_dir['baseurl'] . '/heirloom-gallery/gallery-thumbs/' . $thumb_hash . '.jpg' : '';
      // Full URL uses AJAX endpoint for access control
      $full_url = admin_url('admin-ajax.php?action=heirgapr_serve_image&id=' . $id . '&size=full');
      
      $images[] = [
        'id' => $id,
        'url' => $full_url,
        'thumb' => $thumb_url,
      ];
    }
    
    $total_pages = ceil($total / $per_page);
    
    wp_send_json_success([
      'images' => $images,
      'has_more' => $total_pages > $page,
      'page' => $page,
    ]);
  }

  public static function ajax_set_person_avatar() {
    check_ajax_referer('heirgapr_admin_nonce', 'security');
    
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_set_person_avatar');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }
    
    $person_id = intval($_POST['person_id'] ?? 0);
    $avatar_image_id = intval($_POST['avatar_image_id'] ?? 0);
    
    if (!$person_id) {
      wp_send_json_error(['message' => __('Invalid person ID', 'heirloom-gallery')]);
    }
    
    // Verify person exists
    $person = get_post($person_id);
    if (!$person || $person->post_type !== 'heirloom_person') {
      wp_send_json_error(['message' => __('Person not found', 'heirloom-gallery')]);
    }
    
    if (!$avatar_image_id) {
      // Clear avatar if empty
      delete_post_meta($person_id, 'heirgapr_person_avatar_image_id');
      wp_send_json_success(['message' => __('Avatar cleared', 'heirloom-gallery')]);
    } else {
      // Verify image exists and is a gallery image
      $avatar_image = get_post($avatar_image_id);
      if (!$avatar_image || $avatar_image->post_type !== 'heirloom_image') {
        wp_send_json_error(['message' => __('Invalid avatar image', 'heirloom-gallery')]);
      }
      // Save avatar image ID (not URL)
      update_post_meta($person_id, 'heirgapr_person_avatar_image_id', $avatar_image_id);
      
      // Build thumbnail URL for immediate display
      $thumb_hash = get_post_meta($avatar_image_id, HEIRGAPR_Core::META_THUMB_HASH, true);
      $thumb_url = '';
      if ($thumb_hash) {
        $uploads_dir = wp_upload_dir();
        $thumb_url = $uploads_dir['baseurl'] . '/heirloom-gallery/gallery-thumbs/' . $thumb_hash . '.jpg';
      }
      
      wp_send_json_success(['message' => __('Avatar updated', 'heirloom-gallery'), 'thumb_url' => $thumb_url]);
    }
  }

  public static function ajax_rename_person() {
    heirloom_debug_log('[AJAX] ajax_rename_person() called');
    
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_rename_person');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }
    
    $person_id = intval($_POST['person_id'] ?? 0);
    $new_name = sanitize_text_field(wp_unslash($_POST['new_name'] ?? ''));
    
    if (!$person_id || !$new_name) {
      wp_send_json_error(['message' => __('Invalid person ID or display name', 'heirloom-gallery')]);
    }
    
    $max_len = heirgapr_MAX_NAME_LENGTH;
    heirloom_debug_log('[AJAX] name_length_check', ['strlen' => strlen($new_name), 'MAX' => $max_len]);
    
    if (strlen($new_name) > $max_len) {
      /* translators: %d is the maximum character length allowed for person display name */
      wp_send_json_error(['message' => sprintf(__('Display name cannot exceed %d characters', 'heirloom-gallery'), $max_len)]);
    }
    
    // Verify person exists
    $person = get_post($person_id);
    if (!$person || $person->post_type !== 'heirloom_person') {
      wp_send_json_error(['message' => __('Person not found', 'heirloom-gallery')]);
    }
    
    // Update person post
    wp_update_post([
      'ID' => $person_id,
      'post_title' => $new_name,
    ], true);
    
    wp_send_json_success(['message' => __('Person renamed successfully', 'heirloom-gallery')]);
    
    wp_send_json_success(['message' => __('Person renamed successfully', 'heirloom-gallery')]);
  }

  // ========================================
  // GALLERY VIEW HANDLERS
  // ========================================

  public static function ajax_get_all_images() {
    check_ajax_referer('heirgapr_admin_nonce', 'security');
    
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_get_all_images');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }
    
    $page = max(1, absint(wp_unslash($_POST['page'] ?? 1)));
    $per_page = absint(get_option('heirgapr_images_per_load', 60));
    $sort = sanitize_key(wp_unslash($_POST['sort'] ?? 'newest'));
    $valid_sorts = ['newest', 'oldest', 'year-desc', 'year-asc'];
    $sort = in_array($sort, $valid_sorts) ? $sort : 'newest';
    
    // Get all images (not deleted)
    $args = [
      'post_type' => 'heirloom_image',
      'post_status' => 'publish',
      'posts_per_page' => $per_page,
      'paged' => $page,
      'meta_query' => [
        [
          'relation' => 'OR',
          ['key' => HEIRGAPR_Core::META_DEL, 'compare' => 'NOT EXISTS'],
          ['key' => HEIRGAPR_Core::META_DEL, 'value' => '1', 'compare' => '!='],
        ],
      ],
    ];
    
    // Apply sort order
    switch ($sort) {
      case 'oldest':
        $args['orderby'] = 'post_date';
        $args['order'] = 'ASC';
        break;
      case 'year-desc':
        $args['orderby'] = [
          'meta_value_num' => 'DESC',
          'post_date' => 'DESC'
        ];
        $args['meta_key'] = HEIRGAPR_Core::META_YEAR;
        break;
      case 'year-asc':
        $args['orderby'] = [
          'meta_value_num' => 'ASC',
          'post_date' => 'ASC'
        ];
        $args['meta_key'] = HEIRGAPR_Core::META_YEAR;
        break;
      default:
        $args['orderby'] = 'post_date';
        $args['order'] = 'DESC';
    }
    
    $query = new WP_Query($args);
    $images = [];
    
    foreach ($query->posts as $post) {
      $id = $post->ID;
      $thumb_hash = get_post_meta($id, HEIRGAPR_Core::META_THUMB_HASH, true);
      $uploads_dir = wp_upload_dir();
      $thumb_url = !empty($thumb_hash) ? $uploads_dir['baseurl'] . '/heirloom-gallery/gallery-thumbs/' . $thumb_hash . '.jpg' : '';
      // Full URL uses AJAX endpoint for access control
      $full_url = admin_url('admin-ajax.php?action=heirgapr_serve_image&id=' . $id . '&size=full');
      
      $images[] = [
        'id' => $id,
        'url' => $full_url,
        'thumb' => $thumb_url,
      ];
    }
    
    wp_send_json_success([
      'images' => $images,
      'has_more' => $query->max_num_pages > $page,
      'page' => $page,
    ]);
  }

  // ========================================
  // WIZARD & SETUP HANDLERS
  // ========================================

  public static function ajax_wizard_create_pages() {
    check_ajax_referer('heirgapr_admin_nonce', 'security');
    heirloom_debug_log('[WIZARD_CREATE_PAGES] Handler called');
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_wizard_create_pages');
    if (!$verify['allowed']) {
      heirloom_debug_log('[WIZARD_CREATE_PAGES] Auth failed: ' . $verify['error']);
      wp_send_json_error(['message' => $verify['error']], 403);
    }
    
    try {
      $pages_created = 0;
      $gallery_page_id = null;
      $dashboard_page_id = null;
      
      // Helper function to check if page is valid (exists, published, has shortcode)
      $is_page_valid = function($page_id, $shortcode) {
        if (empty($page_id)) return false;
        
        $page = get_post($page_id);
        if (!$page || $page->post_type !== 'page' || $page->post_status !== 'publish') {
          return false;
        }
        
        return has_shortcode($page->post_content, $shortcode);
      };

      // ===== GALLERY PAGE =====
      $current_gallery_page_id = get_option('HEIRGAPR_Gallery_page_id', 0);
      
      if ($is_page_valid($current_gallery_page_id, 'HEIRGAPR_Gallery')) {
        // Page exists, is published, and has shortcode - use it
        $gallery_page_id = $current_gallery_page_id;
      } else {
        // Page missing, unpublished, deleted, or shortcode removed - create new one
        $gallery_page_id = wp_insert_post([
          'post_type' => 'page',
          'post_title' => 'Gallery',
          'post_name' => 'gallery',
          'post_content' => '[HEIRGAPR_Gallery]',
          'post_status' => 'publish',
        ]);
        
        if ($gallery_page_id && !is_wp_error($gallery_page_id)) {
          update_option('HEIRGAPR_Gallery_page_id', $gallery_page_id);
          $pages_created++;
        }
      }

      // ===== DASHBOARD PAGE =====
      $current_dashboard_page_id = get_option('HEIRGAPR_Gallery_dashboard_page_id', 0);
      
      if ($is_page_valid($current_dashboard_page_id, 'HEIRGAPR_Dashboard')) {
        // Page exists, is published, and has shortcode - use it
        $dashboard_page_id = $current_dashboard_page_id;
      } else {
        // Page missing, unpublished, deleted, or shortcode removed - create new one
        $dashboard_page_id = wp_insert_post([
          'post_type' => 'page',
          'post_title' => 'Gallery Manager',
          'post_name' => 'gallery-manager',
          'post_content' => '[HEIRGAPR_Dashboard]',
          'post_status' => 'publish',
        ]);
        
        if ($dashboard_page_id && !is_wp_error($dashboard_page_id)) {
          update_option('HEIRGAPR_Gallery_dashboard_page_id', $dashboard_page_id);
          $pages_created++;
        }
      }

      // Mark wizard as completed since pages are now ready
      HEIRGAPR_Core::mark_wizard_completed();
      
      // Verify it was set
      $check = get_option('heirloom_setup_wizard_completed', false);

      wp_send_json_success([
        'pages_created' => $pages_created,
        'gallery_page_id' => $gallery_page_id ?: $current_gallery_page_id,
        'dashboard_page_id' => $dashboard_page_id ?: $current_dashboard_page_id
      ]);
    } catch (Exception $e) {
      wp_send_json_error(['message' => $e->getMessage()]);
    }
  }

  public static function ajax_wizard_check_pages_status() {
    check_ajax_referer('heirgapr_admin_nonce', 'security');
    
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_wizard_check_pages_status');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }
    
    $status = HEIRGAPR_Core::check_pages_status();
    $all_exist = array_reduce($status, function($carry, $item) { return $carry && $item; }, true);
    
    // If all required pages exist with proper shortcodes, mark wizard as complete
    if ($all_exist) {
      HEIRGAPR_Core::mark_wizard_completed();
    }
    
    wp_send_json_success([
      'status' => $status,
      'all_exist' => $all_exist
    ]);
  }

  public static function ajax_wizard_check_dirs_status() {
    check_ajax_referer('heirgapr_admin_nonce', 'security');
    
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_wizard_check_dirs_status');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }
    
    $status = HEIRGAPR_Core::check_dirs_status();
    $all_exist = array_reduce($status, function($carry, $item) { return $carry && $item; }, true);
    
    wp_send_json_success([
      'status' => $status,
      'all_exist' => $all_exist
    ]);
  }

  public static function ajax_wizard_create_dirs() {
    check_ajax_referer('heirgapr_admin_nonce', 'security');
    
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_wizard_create_dirs');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }
    
    try {
      // Create private directories (also creates .htaccess for security)
      HEIRGAPR_Core::priv_root_abs();
      
      // Verify .htaccess was created
      $ht_path = HEIRGAPR_Core::priv_root_abs() . '/.htaccess';
      if (!file_exists($ht_path)) {
        wp_send_json_error(['message' => __('Failed to create security protection (.htaccess)', 'heirloom-gallery')]);
      }
      
      wp_send_json_success([
        'message' => 'Directories created and secured',
        'details' => [
          'private_dir' => HEIRGAPR_Core::priv_root_abs(),
          'htaccess_protected' => true
        ]
      ]);
    } catch (Exception $e) {
      wp_send_json_error(['message' => $e->getMessage()]);
    }
  }

  public static function ajax_wizard_set_visibility() {
    check_ajax_referer('heirgapr_admin_nonce', 'security');
    
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_wizard_set_visibility');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }
    
    $visibility = sanitize_text_field(wp_unslash($_POST['visibility'] ?? 'private'));
    if (!in_array($visibility, ['private', 'public'])) {
      wp_send_json_error(['message' => __('Invalid visibility value', 'heirloom-gallery')]);
    }

    update_option('HEIRGAPR_Gallery_visibility', $visibility);
    wp_send_json_success(['visibility' => $visibility]);
  }

  public static function ajax_wizard_dismiss() {
    check_ajax_referer('heirgapr_admin_nonce', 'security');
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_wizard_dismiss');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }
    
    $user_id = get_current_user_id();
    $is_completed = isset($_POST['completed']) && rest_sanitize_boolean(wp_unslash($_POST['completed']));
    
    // Dismiss wizard from UI
    update_user_meta($user_id, 'heirgapr_wizard_dismissed', time());
    delete_transient('heirgapr_setup_wizard_needed');
    
    // If wizard was completed (not skipped), mark it as completed globally
    if ($is_completed) {
      update_option('heirloom_setup_wizard_completed', true);
    }
    
    wp_send_json_success();
  }

  public static function ajax_reset_wizard() {
    check_ajax_referer('heirgapr_admin_nonce', 'security');
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_reset_wizard');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }
    
    // Reset the wizard completion flag
    HEIRGAPR_Core::reset_wizard();
    
    // Also dismiss the wizard from the current user's view so it shows on next page reload
    $user_id = get_current_user_id();
    delete_user_meta($user_id, 'heirgapr_wizard_dismissed');
    
    wp_send_json_success(['message' => __('Setup wizard has been reset. It will appear as incomplete', 'heirloom-gallery')]);
  }

  public static function ajax_run_wizard() {
    check_ajax_referer('heirgapr_admin_nonce', 'security');
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_run_wizard');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }
    
    $user_id = get_current_user_id();
    // Reset wizard state so it shows again on page load
    delete_user_meta($user_id, 'heirgapr_wizard_dismissed');
    wp_send_json_success(['redirect' => admin_url('admin.php?page=heirloom-setup')]);
  }

  // ========================================
  // ACCESS REQUEST HANDLERS
  // ========================================

  public static function ajax_submit_access_request() {
    // Explicit nonce check for WordPress.org compliance
    $nonce_verified = check_ajax_referer(
      is_user_logged_in() ? 'heirgapr_admin_nonce' : 'heirgapr_public_nonce',
      'security',
      false
    );
    if (!$nonce_verified) {
      wp_send_json_error(['message' => __('Security check failed', 'heirloom-gallery')], 403);
    }
    
    global $wpdb;
    
    // Verify request (public endpoint, no user authentication required)
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_submit_access_request');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }

    $name = sanitize_text_field(wp_unslash($_POST['name'] ?? ''));
    $email = sanitize_email(wp_unslash($_POST['email'] ?? ''));
    $reason = sanitize_textarea_field(wp_unslash($_POST['reason'] ?? ''));
    $relationship = sanitize_text_field(wp_unslash($_POST['relationship'] ?? ''));

    if (!$name || !$email || !is_email($email) || !$reason) {
      wp_send_json_error(['message' => __('Please provide a valid name, email, and reason', 'heirloom-gallery')]);
    }

    // Check if request already exists (prevent duplicates)
    $existing = $wpdb->get_row($wpdb->prepare(
      "SELECT id FROM {$wpdb->prefix}heirloom_access_requests WHERE email = %s AND status = %s",
      $email,
      'pending'
    ));

    if ($existing) {
      wp_send_json_error(['message' => __('You already have a pending access request. Please wait for admin approval', 'heirloom-gallery')]);
    }

    // Get requester's IP address
    $ip_address = '';
    if (!empty($_SERVER['HTTP_CLIENT_IP'])) {
      $ip_address = sanitize_text_field(wp_unslash($_SERVER['HTTP_CLIENT_IP']));
    } elseif (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
      $forwarded = sanitize_text_field(wp_unslash($_SERVER['HTTP_X_FORWARDED_FOR']));
      $ip_address = sanitize_text_field(explode(',', $forwarded)[0]);
    } elseif (!empty($_SERVER['REMOTE_ADDR'])) {
      $ip_address = sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR']));
    }

    // Insert into access requests table
    $result = $wpdb->insert(
      $wpdb->prefix . 'heirloom_access_requests',
      [
        'name' => $name,
        'email' => $email,
        'reason' => $reason,
        'relationship' => $relationship,
        'status' => 'pending'
      ],
      ['%s', '%s', '%s', '%s', '%s']
    );

    if (!$result) {
      wp_send_json_error(['message' => __('Failed to submit access request', 'heirloom-gallery')]);
    }

    // Send email to admins
    $admin_email_results = get_users([
      'role' => 'administrator',
      'fields' => 'ID'
    ]);

    $admin_emails = array_map(function($user_id) {
      return get_userdata($user_id)->user_email;
    }, $admin_email_results);

    if (!empty($admin_emails)) {
      $admin_url = admin_url('admin.php?page=heirloom-dashboard&tab=access-requests');
      $subject = '[Heirloom] New Gallery Access Request from ' . $name;
      $message = "New gallery access request:\n\n";
      $message .= "Name: " . $name . "\n";
      $message .= "Email: " . $email . "\n";
      $message .= "Connection: " . ($relationship ?: 'Not provided') . "\n\n";
      $message .= "Why they need access:\n";
      $message .= $reason . "\n\n";
      $message .= "Review and approve this request here:\n";
      $message .= $admin_url . "\n";

      wp_mail($admin_emails, $subject, $message);
    }

    wp_send_json_success(['message' => __('Access request submitted successfully', 'heirloom-gallery')]);
  }

  public static function ajax_get_access_requests() {
    global $wpdb;
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_get_access_requests');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }

    $requests = $wpdb->get_results(
      "SELECT id, name, email, reason, relationship, requested_at FROM {$wpdb->prefix}heirloom_access_requests WHERE status = 'pending' ORDER BY requested_at DESC"
    );

    // Strip slashes from all text fields to remove escaped quotes
    if ($requests) {
      foreach ($requests as $req) {
        $req->name = stripslashes($req->name);
        $req->email = stripslashes($req->email);
        $req->reason = stripslashes($req->reason);
        $req->relationship = stripslashes($req->relationship);
      }
    }

    wp_send_json_success($requests ?: []);
  }

  public static function ajax_approve_access_request() {
    global $wpdb;
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_approve_access_request');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }

    if (!isset($_POST['request_id']) || !isset($_POST['role'])) {
      wp_send_json_error(['message' => __('Missing request_id or role', 'heirloom-gallery')]);
    }

    $request_id = intval($_POST['request_id']);
    $role = sanitize_text_field(wp_unslash($_POST['role']));

    // Validate role - use custom Heirloom roles
    $valid_roles = array_keys(HEIRGAPR_Core::ROLE_CAPABILITY_DEFAULTS);
    if (!in_array($role, $valid_roles)) {
      wp_send_json_error(['message' => __('Invalid role', 'heirloom-gallery')]);
    }

    // Get the access request
    $request = $wpdb->get_row($wpdb->prepare(
      "SELECT * FROM {$wpdb->prefix}heirloom_access_requests WHERE id = %d",
      $request_id
    ));

    if (!$request) {
      wp_send_json_error(['message' => __('Request not found', 'heirloom-gallery')]);
    }

    // Check if user already exists
    if (email_exists($request->email)) {
      wp_send_json_error(['message' => __('User account already exists for this email', 'heirloom-gallery')]);
    }

    // Create the user account
    // Generate username from email local part (everything before @)
    $email_parts = explode('@', $request->email);
    $username_base = sanitize_user($email_parts[0]);
    
    // Ensure unique username by appending random suffix if needed
    $user_login = $username_base;
    $counter = 1;
    while (username_exists($user_login)) {
      $user_login = $username_base . $counter;
      $counter++;
    }
    
    $user_data = [
      'user_login' => $user_login,
      'user_email' => $request->email,
      'user_pass' => wp_generate_password(16, true),
      'display_name' => $request->name,
      'first_name' => explode(' ', $request->name)[0],
      'last_name' => count(explode(' ', $request->name)) > 1 ? explode(' ', $request->name)[1] : ''
    ];

    $user_id = wp_insert_user($user_data);

    if (is_wp_error($user_id)) {
      HEIRGAPR_Logger::error('[heirgapr_AJAX::approve_access_request] Failed to create user: ' . $user_id->get_error_message());
      wp_send_json_error(['message' => __('Failed to create user account', 'heirloom-gallery')]);
    }

    // Assign subscriber role (minimal WordPress role, zero capabilities)
    // Gallery permissions controlled via custom Heirloom role system
    $user = new WP_User($user_id);
    $user->add_role('subscriber');

    // Set custom Heirloom role (using same method as Add User modal for consistency)
    HEIRGAPR_Auth::set_user_role($user_id, $role);

    // Update request status to approved
    $wpdb->update(
      $wpdb->prefix . 'heirloom_access_requests',
      ['status' => 'approved'],
      ['id' => $request_id]
    );

    // Send approval email to user with password reset link
    $user_obj = new WP_User($user_id);
    
    // Log user creation for debugging
    HEIRGAPR_Logger::log('[heirgapr_AJAX::approve_access_request] User created - ID: ' . $user_id . ', Login: ' . $user_obj->user_login . ', Email: ' . $user_obj->user_email);
    
    // Generate password reset key and URL
    $reset_key = get_password_reset_key($user_obj);
    if (is_wp_error($reset_key)) {
      HEIRGAPR_Logger::error('[heirgapr_AJAX::approve_access_request] Password reset key generation failed: ' . $reset_key->get_error_message() . ' for user_id: ' . $user_id);
      // Fallback: use basic login URL if reset key fails
      $reset_url = wp_login_url();
      HEIRGAPR_Logger::error('[heirgapr_AJAX::approve_access_request] Using fallback login URL: ' . $reset_url);
    } else {
      // Build password reset URL using WordPress standard format
      $reset_url = add_query_arg(
        [
          'action' => 'rp',
          'key' => urlencode($reset_key),
          'login' => rawurlencode($user_obj->user_login)
        ],
        wp_login_url()
      );
      HEIRGAPR_Logger::log('[heirgapr_AJAX::approve_access_request] Password reset URL generated: ' . $reset_url);
      
      // Verify the key was stored in database
      $stored_key = get_user_meta($user_id, 'user_activation_key', true);
      if (empty($stored_key)) {
        HEIRGAPR_Logger::error('[heirgapr_AJAX::approve_access_request] WARNING: Reset key not stored in database for user_id: ' . $user_id);
      } else {
        HEIRGAPR_Logger::log('[heirgapr_AJAX::approve_access_request] Reset key stored successfully in database');
      }
    }

    $role_display_names = HEIRGAPR_Core::get_role_display_names();
    $role_display = $role_display_names[$role] ?? $role;
    $subject = '[Heirloom] Your Gallery Access Has Been Approved';
    $message = "Dear " . $request->name . ",\n\n";
    $message .= "Your request for gallery access has been approved!\n\n";
    $message .= "You can now log in to the gallery with your email address: " . $request->email . "\n";
    $message .= "Your role is: " . $role_display . "\n\n";
    $message .= "Set your password here: " . $reset_url . "\n\n";
    $message .= "Visit the gallery: " . home_url() . "\n";

    if (!wp_mail($request->email, $subject, $message)) {
      HEIRGAPR_Logger::error('[heirgapr_AJAX::approve_access_request] Failed to send approval email to: ' . $request->email);
    }

    // Return newly created user data so frontend can add it to table immediately
    $new_user_data = [
      'id' => $user_id,
      'user_name' => $user_data['user_login'],
      'email' => $user_data['user_email'],
      'first_name' => $user_data['first_name'],
      'last_name' => $user_data['last_name'],
      'name' => $user_data['display_name'],
      'role' => $role,
      'has_custom_capabilities' => false,
      'is_blocked' => false,
    ];

    wp_send_json_success([
      'message' => 'Access approved and user account created',
      'user' => $new_user_data
    ]);
  }

  public static function ajax_deny_access_request() {
    // Explicit nonce check for WordPress.org compliance
    $nonce_verified = check_ajax_referer('heirgapr_admin_nonce', 'security', false);
    if (!$nonce_verified) {
      wp_send_json_error(['message' => __('Security check failed', 'heirloom-gallery')], 403);
    }
    
    global $wpdb;
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_deny_access_request');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }

    if (!isset($_POST['request_id'])) {
      wp_send_json_error(['message' => __('Missing request_id', 'heirloom-gallery')]);
    }

    $request_id = intval($_POST['request_id']);

    // Get the access request
    $request = $wpdb->get_row($wpdb->prepare(
      "SELECT * FROM {$wpdb->prefix}heirloom_access_requests WHERE id = %d",
      $request_id
    ));

    if (!$request) {
      wp_send_json_error(['message' => __('Request not found', 'heirloom-gallery')]);
    }

    // Update request status to denied
    $wpdb->update(
      $wpdb->prefix . 'heirloom_access_requests',
      ['status' => 'denied'],
      ['id' => $request_id]
    );

    // Send denial email to requester
    $subject = '[Heirloom] Gallery Access Request - Not Approved';
    $message = "Dear " . $request->name . ",\n\n";
    $message .= "Thank you for your interest in accessing the gallery.\n\n";
    $message .= "Unfortunately, your access request has not been approved at this time.\n\n";
    $message .= "If you have questions, please contact the gallery administrator.\n";

    wp_mail($request->email, $subject, $message);

    wp_send_json_success(['message' => __('Request denied', 'heirloom-gallery')]);
  }

  // ========================================
  // DEBUG & UTILITY HANDLERS
  // ========================================

  public static function ajax_debug_gallery() {
    // Explicit nonce check for WordPress.org compliance
    $nonce_verified = check_ajax_referer(
      is_user_logged_in() ? 'heirgapr_admin_nonce' : 'heirgapr_public_nonce',
      'security',
      false
    );
    if (!$nonce_verified) {
      wp_send_json_error(['message' => __('Security check failed', 'heirloom-gallery')], 403);
    }
    
    wp_send_json_success([
      'user_logged_in' => is_user_logged_in(),
      'user_id' => get_current_user_id(),
    ]);
  }

  public static function ajax_cleanup_gallery() {
    check_ajax_referer('heirgapr_admin_nonce', 'security');
    
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_cleanup_gallery');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }
    
    global $wpdb;
    
    // Clean up orphaned postmeta entries
    $wpdb->query(
      "DELETE FROM {$wpdb->postmeta} WHERE post_id NOT IN (SELECT ID FROM {$wpdb->posts})"
    );
    
    // Clean up orphaned term relationships
    $wpdb->query(
      "DELETE FROM {$wpdb->term_relationships} WHERE object_id NOT IN (SELECT ID FROM {$wpdb->posts} WHERE post_type = 'heirloom_image')"
    );
    
    wp_send_json_success(['message' => __('Gallery cleanup complete', 'heirloom-gallery')]);
  }

  // ========================================
  // ADDITIONAL HANDLERS (Previously Missing)
  // ========================================

  // NOTE: Settings methods moved to HEIRGAPR_Settings class for better organization
  // DEPRECATED: Use HEIRGAPR_Settings::ajax_get_settings instead
  /*
  public static function ajax_get_settings() {
    HEIRGAPR_Auth::verify_ajax_request('heirgapr_get_settings');
    
    $enable_full_dates = get_option(HEIRGAPR_Core::OPT_ENABLE_FULL_DATES, false);
    $exif_auto_populate = get_option(HEIRGAPR_Core::OPT_EXIF_AUTO_POPULATE, true);
    $enable_image_recovery = get_option(HEIRGAPR_Core::OPT_ENABLE_IMAGE_RECOVERY, true);
    $max_file_size = get_option(HEIRGAPR_Core::OPT_MAX_FILE_SIZE, '32');
    $images_per_load = get_option('heirgapr_images_per_load', 60);
    $gallery_visibility = get_option('HEIRGAPR_Gallery_visibility', 'private');
    $gallery_page_url = get_option('HEIRGAPR_Gallery_page_url', '');
    
    wp_send_json_success([
      'enable_full_dates' => (bool)$enable_full_dates,
      'exif_auto_populate' => (bool)$exif_auto_populate,
      'enable_image_recovery' => (bool)$enable_image_recovery,
      'max_file_size' => (string)$max_file_size,
      'images_per_load' => (string)$images_per_load,
      'gallery_visibility' => $gallery_visibility,
      'gallery_page_url' => $gallery_page_url
    ]);
  }
  */

  public static function ajax_update_settings() {
    check_ajax_referer('heirgapr_admin_nonce', 'security');
    HEIRGAPR_Settings::ajax_update_settings();
  }

  public static function ajax_validate_image() {
    check_ajax_referer('heirgapr_admin_nonce', 'security', false);
    
    $image_id = isset($_POST['id']) ? intval($_POST['id']) : 0;
    
    if (!$image_id) {
      wp_send_json_error(['message' => __('Invalid image ID', 'heirloom-gallery')]);
    }
    
    $post = get_post($image_id);
    if (!$post || $post->post_type !== 'heirloom_image') {
      wp_send_json_error(['message' => __('Image not found', 'heirloom-gallery')]);
    }
    
    wp_send_json_success(['exists' => true, 'id' => $image_id]);
  }

  public static function ajax_permanently_delete_image() {
    check_ajax_referer('heirgapr_admin_nonce', 'security');
    
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_permanently_delete_image');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }
    
    // Block unlogged-in users (public shares) from modifying images
    if (!is_user_logged_in()) {
      wp_send_json_error(['message' => __('You must be logged in to delete images', 'heirloom-gallery')], 403);
    }
    
    $image_id = isset($_POST['id']) ? intval($_POST['id']) : 0;
    
    if (!$image_id) {
      wp_send_json_error(['message' => __('Invalid image ID', 'heirloom-gallery')]);
    }
    
    // Check that restricted user can access this image
    $user_id = get_current_user_id();
    if (!HEIRGAPR_Auth::user_can_access_image($user_id, $image_id)) {
      wp_send_json_error(['message' => __('You do not have access to this image', 'heirloom-gallery')], 403);
    }
    
    // Clean up physical files before deleting the post
    HEIRGAPR_Files::delete_image_files($image_id);
    
    // Clean up deletion tracking entry (if exists)
    global $wpdb;
    $deletion_tracking_table = $wpdb->prefix . 'heirloom_deletion_tracking';
    $wpdb->delete(
      $deletion_tracking_table,
      ['post_id' => $image_id],
      ['%d']
    );
    
    // Clean up any shares for this image
    $wpdb->delete(
      $wpdb->prefix . 'heirloom_shares',
      ['type' => 'image', 'target_id' => $image_id],
      ['%s', '%d']
    );
    
    $result = wp_delete_post($image_id, true);
    if (!$result) {
      wp_send_json_error(['message' => __('Failed to delete image', 'heirloom-gallery')]);
    }
    
    wp_send_json_success(['message' => __('Image permanently deleted', 'heirloom-gallery'), 'id' => $image_id]);
  }

  // ========================================
  // HELPER METHODS
  // ========================================

  private static function albums_with_counts() {
    $albums = HEIRGAPR_Database::get_albums_cpt(false);
    
    // Filter out unorganized albums (system plumbing, not user-facing)
    $albums = array_filter($albums, function($album) {
      return !HEIRGAPR_Database::is_unorganized_album($album['id']);
    });
    
    // Filter by user access for restricted users
    $user_id = get_current_user_id();
    $is_restricted = HEIRGAPR_Auth::is_user_restricted($user_id);
    
    if ($is_restricted) {
      // Get user's accessible collections
      $user_collections_meta = get_user_meta($user_id, HEIRGAPR_Core::META_USER_RESTRICTIONS, true);
      $user_collections = $user_collections_meta ? (array)$user_collections_meta : [];
      $user_collection_ids = array_map('intval', $user_collections);
      
      heirloom_debug_log('[albums_with_counts] Restricted user ' . $user_id . ' has collections: ' . json_encode($user_collection_ids));
      
      if (!empty($user_collection_ids)) {
        // Only show albums that belong to user's accessible collections
        global $wpdb;
        $junction_table = $wpdb->prefix . 'heirloom_collection_albums';
        
        // Get album IDs that belong to user's collections
        $placeholders = implode(',', array_fill(0, count($user_collection_ids), '%d'));
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Placeholders are safely generated from array_fill
        $accessible_album_ids = $wpdb->get_col($wpdb->prepare(
          "SELECT DISTINCT album_id FROM {$junction_table} WHERE collection_id IN ({$placeholders})",
          ...$user_collection_ids
        ));
        
        heirloom_debug_log('[albums_with_counts] Accessible album IDs: ' . json_encode($accessible_album_ids));
        heirloom_debug_log('[albums_with_counts] Total albums before filter: ' . count($albums));
        
        // Filter albums to only those in user's accessible collections
        $albums = array_filter($albums, function($album) use ($accessible_album_ids) {
          return in_array($album['id'], $accessible_album_ids);
        });
        
        heirloom_debug_log('[albums_with_counts] Total albums after filter: ' . count($albums));
      } else {
        // Restricted user with no collection access - show no albums
        heirloom_debug_log('[albums_with_counts] Restricted user ' . $user_id . ' has no collection access');
        $albums = [];
      }
    }

    return $albums;
  }

  private static function people_with_counts() {
    $user_id = get_current_user_id();
    $is_restricted = HEIRGAPR_Auth::is_user_restricted($user_id);
    
    if ($is_restricted) {
      // Restricted user: only show people in their allowed collections
      $restrictions = HEIRGAPR_Auth::get_user_restrictions($user_id);
      $people = self::_get_people_for_collections($restrictions, false);
    } else {
      // Unrestricted user: show all people
      $people = HEIRGAPR_Database::get_people_cpt(false);
    }
    
    return $people;
  }

  private static function top_locations() {
    global $wpdb;
    $results = $wpdb->get_results($wpdb->prepare("
      SELECT meta_value as location, COUNT(*) as count
      FROM {$wpdb->postmeta}
      WHERE meta_key = %s AND meta_value != ''
      GROUP BY meta_value
      ORDER BY count DESC
      LIMIT 15
    ", HEIRGAPR_Core::META_LOC), ARRAY_A);
    
    return $results ?: [];
  }

  /**
   * AJAX: Export all gallery metadata as JSON
   */
  public static function ajax_export_metadata() {
    wp_send_json_error([
      'message' => 'Import/Export feature coming in v2.0'
    ], 501); // 501 = Not Implemented
  }

  // ========================================
  // COLLECTIONS
  // ========================================

  public static function ajax_get_collections() {
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_get_collections');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }

    $user_id = get_current_user_id();
    
    $all_collections = HEIRGAPR_Database::get_collections();
    
    // Filter by user access - only show collections the user can access
    $collections = [];
    foreach ($all_collections as $col) {
      if (HEIRGAPR_Auth::user_can_access_collection($user_id, $col->ID)) {
        $collections[] = $col;
      }
    }
    
    wp_send_json_success(['collections' => $collections]);
  }

  public static function ajax_get_collection() {
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_get_collection');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }

    $user_id = get_current_user_id();
    
    // Restricted users cannot manage collections
    if (HEIRGAPR_Auth::is_user_restricted($user_id)) {
      wp_send_json_error(['message' => 'Restricted users cannot manage collections'], 403);
    }

    $collection_id = isset($_POST['collection_id']) ? intval($_POST['collection_id']) : 0;
    if (!$collection_id) {
      wp_send_json_error(['message' => __('Collection ID required', 'heirloom-gallery')], 400);
    }

    $collection = HEIRGAPR_Database::get_collection($collection_id);
    if (!$collection) {
      wp_send_json_error(['message' => __('Collection not found', 'heirloom-gallery')], 404);
    }

    wp_send_json_success(['collection' => $collection]);
  }

  public static function ajax_add_collection() {
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_add_collection');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }

    $user_id = get_current_user_id();
    
    // Restricted users cannot manage collections
    if (HEIRGAPR_Auth::is_user_restricted($user_id)) {
      wp_send_json_error(['message' => 'Restricted users cannot manage collections'], 403);
    }

    $name = isset($_POST['name']) ? sanitize_text_field(wp_unslash($_POST['name'])) : '';
    $description = isset($_POST['description']) ? sanitize_textarea_field(wp_unslash($_POST['description'])) : '';
    $album_ids = isset($_POST['album_ids']) ? array_map('intval', (array)wp_unslash($_POST['album_ids'])) : [];
    $add_all_people = isset($_POST['add_all_people']) && $_POST['add_all_people'] === '1';

    if (empty($name)) {
      wp_send_json_error(['message' => __('Collection name is required', 'heirloom-gallery')], 400);
    }

    $collection_id = HEIRGAPR_Database::save_collection(0, $name, $description, $album_ids);
    
    if (is_wp_error($collection_id)) {
      wp_send_json_error(['message' => $collection_id->get_error_message()], 400);
    }

    // Add all existing people to collection if checkbox was checked
    if ($add_all_people) {
      global $wpdb;
      $table = $wpdb->prefix . 'heirloom_collection_people';
      
      // Get all people
      $people = HEIRGAPR_Database::get_people_cpt();
      
      if (!empty($people)) {
        foreach ($people as $person) {
          $wpdb->insert(
            $table,
            ['collection_id' => $collection_id, 'person_id' => $person['id']],
            ['%d', '%d']
          );
        }
      }
    }

    $collection = HEIRGAPR_Database::get_collection($collection_id);
    wp_send_json_success([
      'message' => __('Collection created successfully', 'heirloom-gallery'),
      'collection' => $collection,
    ]);
  }

  public static function ajax_edit_collection() {
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_edit_collection');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }

    $user_id = get_current_user_id();
    
    // Restricted users cannot manage collections
    if (HEIRGAPR_Auth::is_user_restricted($user_id)) {
      wp_send_json_error(['message' => 'Restricted users cannot manage collections'], 403);
    }

    $collection_id = isset($_POST['collection_id']) ? intval($_POST['collection_id']) : 0;
    $name = isset($_POST['name']) ? sanitize_text_field(wp_unslash($_POST['name'])) : '';
    $description = isset($_POST['description']) ? sanitize_textarea_field(wp_unslash($_POST['description'])) : '';
    $album_ids = isset($_POST['album_ids']) ? array_map('intval', (array)wp_unslash($_POST['album_ids'])) : [];

    if (!$collection_id) {
      wp_send_json_error(['message' => __('Collection ID required', 'heirloom-gallery')], 400);
    }

    if (!HEIRGAPR_Database::get_collection($collection_id)) {
      wp_send_json_error(['message' => __('Collection not found', 'heirloom-gallery')], 404);
    }

    if (empty($name)) {
      wp_send_json_error(['message' => __('Collection name is required', 'heirloom-gallery')], 400);
    }

    $result = HEIRGAPR_Database::save_collection($collection_id, $name, $description, $album_ids);
    
    if (is_wp_error($result)) {
      wp_send_json_error(['message' => $result->get_error_message()], 400);
    }

    $collection = HEIRGAPR_Database::get_collection($collection_id);
    wp_send_json_success([
      'message' => __('Collection updated successfully', 'heirloom-gallery'),
      'collection' => $collection,
    ]);
  }

  public static function ajax_delete_collection() {
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_delete_collection');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }

    $user_id = get_current_user_id();
    
    // Restricted users cannot manage collections
    if (HEIRGAPR_Auth::is_user_restricted($user_id)) {
      wp_send_json_error(['message' => 'Restricted users cannot manage collections'], 403);
    }

    $collection_id = isset($_POST['collection_id']) ? intval($_POST['collection_id']) : 0;
    if (!$collection_id) {
      wp_send_json_error(['message' => __('Collection ID required', 'heirloom-gallery')], 400);
    }

    $success = HEIRGAPR_Database::delete_collection($collection_id);
    if (!$success) {
      wp_send_json_error(['message' => __('Failed to delete collection', 'heirloom-gallery')], 400);
    }

    wp_send_json_success(['message' => __('Collection deleted successfully', 'heirloom-gallery')]);
  }

  public static function ajax_get_albums_for_collection_picker() {
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_get_albums_for_collection_picker');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }

    $user_id = get_current_user_id();
    
    // Restricted users cannot manage collections
    if (HEIRGAPR_Auth::is_user_restricted($user_id)) {
      wp_send_json_error(['message' => 'Restricted users cannot manage collections'], 403);
    }

    $collection_id = isset($_POST['collection_id']) ? intval($_POST['collection_id']) : 0;
    $albums = HEIRGAPR_Database::get_albums_for_collection_picker($collection_id);
    
    wp_send_json_success(['albums' => $albums]);
  }

  public static function ajax_get_collection_people() {
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_get_collection_people');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }

    $user_id = get_current_user_id();
    
    // Restricted users cannot use this endpoint - they manage people via editPerson instead
    if (HEIRGAPR_Auth::is_user_restricted($user_id)) {
      wp_send_json_error(['message' => __('Restricted users cannot access this endpoint', 'heirloom-gallery')], 403);
    }

    $collection_id = isset($_POST['collection_id']) ? intval($_POST['collection_id']) : 0;
    if (!$collection_id) {
      wp_send_json_error(['message' => __('Collection ID required', 'heirloom-gallery')], 400);
    }

    if (!HEIRGAPR_Database::get_collection($collection_id)) {
      wp_send_json_error(['message' => __('Collection not found', 'heirloom-gallery')], 404);
    }

    global $wpdb;
    $table = $wpdb->prefix . 'heirloom_collection_people';
    
    // Get person IDs for this collection
    $person_ids = $wpdb->get_col($wpdb->prepare(
      "SELECT person_id FROM $table WHERE collection_id = %d ORDER BY person_id",
      $collection_id
    ));
    
    wp_send_json_success(['person_ids' => array_map('intval', (array)$person_ids)]);
  }

  public static function ajax_update_collection_people() {
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_update_collection_people');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }

    $user_id = get_current_user_id();
    
    // Restricted users cannot use this endpoint - they manage people via editPerson instead
    if (HEIRGAPR_Auth::is_user_restricted($user_id)) {
      wp_send_json_error(['message' => __('Restricted users cannot access this endpoint', 'heirloom-gallery')], 403);
    }

    $collection_id = isset($_POST['collection_id']) ? intval($_POST['collection_id']) : 0;
    $person_ids_raw = isset($_POST['person_ids']) ? (array)wp_unslash($_POST['person_ids']) : [];
    
    // Filter out __EMPTY__ marker and convert to integers
    $person_ids = array_filter(array_map(function($id) {
      return $id !== '__EMPTY__' ? intval($id) : false;
    }, $person_ids_raw), function($id) {
      return $id !== false && $id > 0;
    });
    $person_ids = array_values($person_ids); // Re-index array

    if (!$collection_id) {
      wp_send_json_error(['message' => __('Collection ID required', 'heirloom-gallery')], 400);
    }

    if (!HEIRGAPR_Database::get_collection($collection_id)) {
      wp_send_json_error(['message' => __('Collection not found', 'heirloom-gallery')], 404);
    }

    global $wpdb;
    $table = $wpdb->prefix . 'heirloom_collection_people';
    
    // Delete all existing entries for this collection
    $wpdb->delete($table, ['collection_id' => $collection_id], ['%d']);
    
    // Insert new entries
    if (!empty($person_ids)) {
      foreach ($person_ids as $person_id) {
        // Verify person exists
        if (!get_post($person_id)) {
          /* translators: %d is a person ID number */
          wp_send_json_error(['message' => sprintf(__('Person %d not found', 'heirloom-gallery'), $person_id)], 404);
        }
        
        $wpdb->insert(
          $table,
          ['collection_id' => $collection_id, 'person_id' => $person_id],
          ['%d', '%d']
        );
      }
    }
    
    wp_send_json_success([
      'message' => __('Collection people updated successfully', 'heirloom-gallery'),
      'person_ids' => $person_ids,
    ]);
  }

  private static function get_image_custom_fields($post_id) {
    global $wpdb;
    $custom_data = [];
    
    $fields_table = $wpdb->prefix . 'heirloom_custom_metadata_fields';
    $options_table = $wpdb->prefix . 'heirloom_custom_metadata_options';
    
    // Check if custom metadata fields table exists (only created if custom fields add-on is installed)
    $table_exists = $wpdb->get_var("SHOW TABLES LIKE '$fields_table'") === $fields_table;
    if (!$table_exists) {
      // Custom fields add-on not installed - return empty data
      return $custom_data;
    }
    
    // Get all custom field definitions with their type
    $custom_rows = $wpdb->get_results("SELECT id, slug, type FROM $fields_table");
    
    if (!empty($custom_rows)) {
      foreach ($custom_rows as $row) {
        $meta_key = HEIRGAPR_Core::CUSTOM_METADATA_PREFIX . $row->slug;
        $saved_value = get_post_meta($post_id, $meta_key, true);
        
        if (!empty($saved_value)) {
          // For dropdown fields, resolve the value to its option label
          if ($row->type === 'dropdown') {
            // Frontend stores 1-indexed values (1, 2, 3), but sort_order is 0-indexed (0, 1, 2)
            // Try to find it as a sort_order with 1-indexed to 0-indexed conversion
            $option_row = $wpdb->get_row($wpdb->prepare(
              "SELECT label FROM $options_table WHERE field_id = %d AND sort_order = %d LIMIT 1",
              $row->id,
              intval($saved_value) - 1  // Convert 1-indexed to 0-indexed
            ));
            
            if ($option_row) {
              // Found by sort_order (with index conversion)
              $custom_data[$row->slug] = $option_row->label;
            } else {
              // Try to find by label (in case value is stored as string)
              $option_row = $wpdb->get_row($wpdb->prepare(
                "SELECT label FROM $options_table WHERE field_id = %d AND label = %s LIMIT 1",
                $row->id,
                $saved_value
              ));
              
              if ($option_row) {
                // Value is already a label, use it
                $custom_data[$row->slug] = $option_row->label;
              } else {
                // Fallback: use raw value if no match found
                $custom_data[$row->slug] = $saved_value;
              }
            }
          } else {
            // Non-dropdown field: use value as-is
            $custom_data[$row->slug] = $saved_value;
          }
        } else {
          $custom_data[$row->slug] = '';
        }
      }
    }
    
    return $custom_data;
  }

  /**
   * Reset an album's cover image if it's been orphaned (removed/deleted)
   * Clears the cover entirely, showing the default SVG placeholder
   */
  private static function reset_album_cover_if_orphaned($album_id, $orphaned_image_id) {
    $current_cover = (int)get_post_meta($album_id, 'heirgapr_album_cover_image_id', true);
    
    if ($current_cover === (int)$orphaned_image_id) {
      heirloom_debug_log('[Album Cover] Album ' . $album_id . ' cover image ' . $orphaned_image_id . ' is being removed, clearing cover...');
      
      // Clear the cover entirely - show default SVG
      delete_post_meta($album_id, 'heirgapr_album_cover_image_id');
      delete_post_meta($album_id, 'heirgapr_album_cover_image_url');
      heirloom_debug_log('[Album Cover Cleared] Album ' . $album_id . ' cover cleared (shows default SVG)');
    }
  }

  /**
   * Reset all album covers that reference a deleted image
   * When an image is deleted entirely, find all albums using it as cover
   */
  private static function reset_all_album_covers_for_deleted_image($image_id) {
    // Find all albums (posts of type heirloom_album) where this image is set as the cover
    $albums = get_posts([
      'post_type' => 'heirloom_album',
      'post_status' => 'publish',
      'numberposts' => -1,
      'fields' => 'ids',
      'meta_query' => [
        [
          'key' => 'heirgapr_album_cover_image_id',
          'value' => (int)$image_id,
          'compare' => '=',
          'type' => 'NUMERIC'
        ]
      ]
    ]);
    
    if (!empty($albums)) {
      heirloom_debug_log('[Album Cover] Image ' . $image_id . ' is cover for ' . count($albums) . ' album(s), clearing covers...');
      foreach ($albums as $album_id) {
        self::reset_album_cover_if_orphaned((int)$album_id, $image_id);
      }
    }
  }

  /**
   * Get standard fields visibility settings
   */
  public static function ajax_get_standard_fields_visibility() {
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_get_standard_fields_visibility');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }

    $visibility = get_option('heirloom_standard_fields_visibility', []);
    $fields = HEIRGAPR_Core::STANDARD_FIELDS_RAW;
    
    // If visibility is empty or not properly initialized, build defaults from field config
    if (empty($visibility) || !is_array($visibility)) {
      $visibility = [];
      foreach ($fields as $field_id => $field_config) {
        $visibility[$field_id] = $field_config['default_visible'] ?? false;
      }
    }

    wp_send_json_success([
      'visibility' => $visibility,
      'fields' => $fields,
      'order' => get_option('heirloom_standard_fields_order', [])
    ]);
  }

  /**
   * Update standard fields visibility settings
   */
  public static function ajax_update_standard_fields_visibility() {
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_update_standard_fields_visibility');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }

    if (!HEIRGAPR_Auth::user_can('can_manage_settings')) {
      wp_send_json_error(['message' => __('Permission denied', 'heirloom-gallery')], 403);
    }

    $fields = HEIRGAPR_Core::STANDARD_FIELDS_RAW;
    
    // Get current visibility settings
    $current_visibility = get_option('heirloom_standard_fields_visibility', []);
    
    // Initialize with defaults for all fields if not set yet
    $visibility = [];
    foreach ($fields as $field_id => $field) {
      $visibility[$field_id] = isset($current_visibility[$field_id]) ? $current_visibility[$field_id] : $field['default_visible'];
    }
    
    // Check if this is a single field toggle (field + visible params)
    if (isset($_POST['field'])) {
      $field = sanitize_text_field(wp_unslash($_POST['field']));
      $visible = isset($_POST['visible']) ? intval($_POST['visible']) > 0 : true;
      
      // Validate field ID exists
      if (!isset($fields[$field])) {
        wp_send_json_error(['message' => __('Invalid field ID', 'heirloom-gallery')], 400);
      }
      
      // Update only this field
      $visibility[$field] = $visible;
    } else if (isset($_POST['visibility'])) {
      // Bulk visibility update
      $visibility_raw = isset($_POST['visibility']) ? sanitize_text_field(wp_unslash($_POST['visibility'])) : '[]';
      $posted_visibility = is_array($visibility_raw) ? array_map('sanitize_text_field', $visibility_raw) : (json_decode($visibility_raw, true) ?: []);
      
      // Update all fields from posted data
      foreach ($fields as $field_id => $config) {
        $visibility[$field_id] = isset($posted_visibility[$field_id]) ? (bool)$posted_visibility[$field_id] : false;
      }
    }
    
    update_option('heirloom_standard_fields_visibility', $visibility);
    
    // Regenerate field structure hash when visibility changes (vital change)
    if (class_exists('HEIRGAPR_CustomMetadata')) {
      HEIRGAPR_CustomMetadata::regenerate_field_structure_hash();
    }

    wp_send_json_success([
      'visibility' => $visibility,
      'message' => 'Standard fields visibility updated'
    ]);
  }

  /**
   * Update standard fields display order
   */
  public static function ajax_update_standard_fields_order() {
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_update_standard_fields_order');
    
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }
    
    if (!HEIRGAPR_Auth::user_can('can_manage_settings')) {
      wp_send_json_error(['message' => __('Permission denied', 'heirloom-gallery')], 403);
    }
    
    // Get the new order from POST data
    $order_raw = isset($_POST['order']) ? sanitize_text_field(wp_unslash($_POST['order'])) : '[]';
    
    // Sanitize based on type
    if (is_string($order_raw)) {
      $new_order_raw = sanitize_text_field($order_raw);
    } else {
      $new_order_raw = is_array($order_raw) ? array_map('sanitize_text_field', $order_raw) : [];
    }
    
    // If it's a JSON string, decode it
    if (is_string($new_order_raw)) {
      $new_order = json_decode($new_order_raw, true);
    } else {
      $new_order = $new_order_raw;
    }
    
    if (empty($new_order)) {
      wp_send_json_error(['message' => __('No order data provided', 'heirloom-gallery')], 400);
    }
    
    // Get all standard fields from configuration
    $standard_fields = HEIRGAPR_Core::STANDARD_FIELDS_RAW;
    
    // Sanitize: ensure all field IDs are valid
    $sanitized_order = [];
    foreach ($standard_fields as $field_id => $config) {
      if (isset($new_order[$field_id]) && is_numeric($new_order[$field_id])) {
        $sanitized_order[$field_id] = intval($new_order[$field_id]);
      } elseif (isset($config['order'])) {
        // If not in request, keep default
        $sanitized_order[$field_id] = $config['order'];
      }
    }
    
    update_option('heirloom_standard_fields_order', $sanitized_order);
    
    wp_send_json_success(['message' => __('Field order updated', 'heirloom-gallery'), 'order' => $sanitized_order]);
  }

  /**
   * Reset standard fields visibility to defaults
   */
  public static function ajax_reset_standard_fields_visibility() {
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_reset_standard_fields_visibility');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }

    $fields = HEIRGAPR_Core::STANDARD_FIELDS_RAW;
    $defaults = [];
    $reset_order = [];

    foreach ($fields as $field_id => $field) {
      $defaults[$field_id] = isset($field['default_visible']) ? (bool)$field['default_visible'] : true;
      $reset_order[$field_id] = isset($field['order']) ? (int)$field['order'] : 0;
    }

    update_option('heirloom_standard_fields_visibility', $defaults);
    update_option('heirloom_standard_fields_order', $reset_order);
    
    // Regenerate field structure hash when visibility is reset (vital change)
    if (class_exists('HEIRGAPR_CustomMetadata')) {
      HEIRGAPR_CustomMetadata::regenerate_field_structure_hash();
    }

    wp_send_json_success([
      'visibility' => $defaults,
      'order' => $reset_order,
      'message' => 'Standard fields reset to defaults'
    ]);
  }

  /**
   * Get analytics data
   * Stub method - returns empty data if engagement add-on not active
   */
  public static function ajax_get_analytics() {
    // Explicit nonce check for WordPress.org scanner compliance
    $nonce_verified = check_ajax_referer('heirgapr_admin_nonce', 'security', false);
    if (!$nonce_verified) {
      HEIRGAPR_Logger::log('[ajax_get_analytics] Nonce verification failed', 'warning');
      wp_send_json_error(['message' => __('Security check failed', 'heirloom-gallery')], 403);
    }
    
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_get_analytics');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }

    try {
      if (!class_exists('HEIRGAPR_Analytics')) {
        require_once dirname(__FILE__) . '/class-analytics.php';
      }

      global $wpdb;

      $force_refresh = isset($_POST['force_refresh']) && $_POST['force_refresh'] === 'true';

      // Check if 60+ minutes have passed since last update - auto-refresh if needed
      $last_updated = get_option('heirgapr_analytics_last_updated');
      if (!$force_refresh && ($last_updated && (time() - (int)$last_updated) >= 3600)) {
        HEIRGAPR_Logger::debug('[ajax_get_analytics] Auto-refreshing (60+ mins since last update)');
        $force_refresh = true;
      }

      // If force refresh requested (explicitly or by time threshold), regenerate analytics data
      if ($force_refresh) {
        HEIRGAPR_Analytics::refresh_all_analytics();
        // Verify refresh completed by reading the timestamp - ensures all updates are written
        $updated_timestamp = get_option('heirgapr_analytics_last_updated');
      }

      // Query top performing images from heirloom_image_analytics
      // Use column aliases to match UI expectations
      // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
      $images = $wpdb->get_results("
        SELECT 
          ia.image_id as id,
          ia.image_id,
          p.post_title as title,
          p.post_date,
          ia.view_count as views,
          ia.like_count as likes,
          ia.comment_count as comments,
          ia.engagement_score,
          ia.engagement_trend,
          ia.views_today,
          ia.likes_today,
          ia.comments_today,
          ia.views_this_week,
          ia.likes_this_week,
          ia.comments_this_week,
          ia.views_this_month,
          ia.likes_this_month,
          ia.comments_this_month,
          ia.views_this_year,
          ia.likes_this_year,
          ia.comments_this_year,
          (SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = ia.image_id AND meta_key = 'heirgapr_thumb_hash' LIMIT 1) as thumb_hash
        FROM {$wpdb->prefix}heirloom_image_analytics ia
        LEFT JOIN {$wpdb->posts} p ON ia.image_id = p.ID
        ORDER BY ia.engagement_score DESC
        LIMIT 50
      ");

      // Add thumbnail URLs to each image
      foreach ($images as $image) {
        $thumb_hash = $image->thumb_hash;
        $uploads_dir = wp_upload_dir();
        $image->thumb_url = !empty($thumb_hash) ? $uploads_dir['baseurl'] . '/heirloom-gallery/gallery-thumbs/' . $thumb_hash . '.jpg' : '';
      }

      // Include fresh timestamp with response to confirm data freshness
      $timestamp = (int) get_option('heirgapr_analytics_last_updated');

      wp_send_json_success([
        'images' => $images ?: [],
        'summary' => [],
        'timestamp' => $timestamp
      ]);
    } catch (Exception $e) {
      HEIRGAPR_Logger::error('[ajax_get_analytics] Exception: ' . $e->getMessage());
      wp_send_json_error(['message' => __('Error retrieving analytics', 'heirloom-gallery')], 500);
    }
  }

  /**
   * Get albums by timeframe
   * Queries heirloom_album_analytics table based on timeframe
   * Includes engagement data (views, likes, comments) when engagement add-on is active
   */
  public static function ajax_get_albums_by_timeframe() {
    check_ajax_referer('heirgapr_admin_nonce', 'security');
    
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_get_albums_by_timeframe');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }

    try {
      if (!class_exists('HEIRGAPR_Analytics')) {
        require_once dirname(__FILE__) . '/class-analytics.php';
      }

      global $wpdb;

      // Only refresh analytics if 60+ minutes have passed since last update
      $last_updated = get_option('heirgapr_analytics_last_updated');
      if (!$last_updated || (time() - (int)$last_updated) >= 3600) {
        HEIRGAPR_Logger::debug('[ajax_get_albums_by_timeframe] Refreshing analytics (last updated: ' . ($last_updated ?: 'never') . ')');
        HEIRGAPR_Analytics::refresh_all_analytics();
      } else {
        HEIRGAPR_Logger::debug('[ajax_get_albums_by_timeframe] Using cached analytics (updated ' . (time() - (int)$last_updated) . 's ago)');
      }

      $timeframe = isset($_POST['timeframe']) ? sanitize_text_field(wp_unslash($_POST['timeframe'])) : 'all_time';

      // Build column selection based on timeframe
      // For JS compatibility: views, likes, comments for all_time
      // And views_today, likes_today, comments_today for other timeframes
      $timeframe_column = '';
      switch ($timeframe) {
        case 'today':
          $timeframe_column = 'aa.views_today, aa.likes_today, aa.comments_today';
          break;
        case 'this_week':
          $timeframe_column = 'aa.views_this_week, aa.likes_this_week, aa.comments_this_week';
          break;
        case 'this_month':
          $timeframe_column = 'aa.views_this_month, aa.likes_this_month, aa.comments_this_month';
          break;
        case 'this_year':
          $timeframe_column = 'aa.views_this_year, aa.likes_this_year, aa.comments_this_year';
          break;
        default: // all_time
          $timeframe_column = 'aa.view_count as views, aa.like_count as likes, aa.comment_count as comments';
      }

      // Query album analytics with image count
      // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- timeframe_column is hardcoded, not user input
      $albums = $wpdb->get_results("
        SELECT 
          aa.album_id,
          p.post_title as name,
          aa.view_count,
          aa.like_count,
          aa.comment_count,
          aa.views_today,
          aa.likes_today,
          aa.comments_today,
          aa.views_this_week,
          aa.likes_this_week,
          aa.comments_this_week,
          aa.views_this_month,
          aa.likes_this_month,
          aa.comments_this_month,
          aa.views_this_year,
          aa.likes_this_year,
          aa.comments_this_year,
          aa.engagement_score,
          aa.engagement_trend,
          (SELECT COUNT(*) FROM {$wpdb->prefix}heirloom_album_images WHERE album_id = aa.album_id) as count,
          $timeframe_column
        FROM {$wpdb->prefix}heirloom_album_analytics aa
        LEFT JOIN {$wpdb->posts} p ON aa.album_id = p.ID
        WHERE p.post_status = 'publish'
        ORDER BY aa.engagement_score DESC
      ");

      wp_send_json_success([
        'albums' => $albums ?: [],
        'timeframe' => $timeframe
      ]);
    } catch (Exception $e) {
      HEIRGAPR_Logger::error('[ajax_get_albums_by_timeframe] Exception: ' . $e->getMessage());
      wp_send_json_error(['message' => __('Error retrieving albums', 'heirloom-gallery')], 500);
    }
  }

  /**
   * Get users by timeframe
   * Queries heirloom_user_analytics table based on timeframe
   * Includes engagement data (views, likes, comments) when engagement add-on is active
   */
  public static function ajax_get_users_by_timeframe() {
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_get_users_by_timeframe');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }

    try {
      if (!class_exists('HEIRGAPR_Analytics')) {
        require_once dirname(__FILE__) . '/class-analytics.php';
      }

      global $wpdb;

      // Only refresh analytics if 60+ minutes have passed since last update
      $last_updated = get_option('heirgapr_analytics_last_updated');
      if (!$last_updated || (time() - (int)$last_updated) >= 3600) {
        HEIRGAPR_Logger::debug('[ajax_get_users_by_timeframe] Refreshing analytics (last updated: ' . ($last_updated ?: 'never') . ')');
        HEIRGAPR_Analytics::refresh_all_analytics();
      } else {
        HEIRGAPR_Logger::debug('[ajax_get_users_by_timeframe] Using cached analytics (updated ' . (time() - (int)$last_updated) . 's ago)');
      }

      $timeframe = isset($_POST['timeframe']) ? sanitize_text_field(wp_unslash($_POST['timeframe'])) : 'all_time';

      // Build column selection based on timeframe
      // For JS compatibility, we need to return: views, likes, comments for all_time
      // And views_today, likes_today, comments_today for other timeframes (which get mapped in getFilteredUsers)
      $timeframe_column = '';
      switch ($timeframe) {
        case 'today':
          $timeframe_column = 'ua.views_today, ua.likes_today, ua.comments_today';
          break;
        case 'this_week':
          $timeframe_column = 'ua.views_this_week, ua.likes_this_week, ua.comments_this_week';
          break;
        case 'this_month':
          $timeframe_column = 'ua.views_this_month, ua.likes_this_month, ua.comments_this_month';
          break;
        case 'this_year':
          $timeframe_column = 'ua.views_this_year, ua.likes_this_year, ua.comments_this_year';
          break;
        default: // all_time
          $timeframe_column = 'ua.view_count as views, ua.like_count as likes, ua.comment_count as comments';
      }

      // Query user analytics
      // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- timeframe_column is hardcoded, not user input
      $users = $wpdb->get_results("
        SELECT 
          ua.user_id,
          u.user_login as user_name,
          u.user_email as user_email,
          ua.view_count,
          ua.like_count,
          ua.comment_count,
          ua.views_today,
          ua.likes_today,
          ua.comments_today,
          ua.views_this_week,
          ua.likes_this_week,
          ua.comments_this_week,
          ua.views_this_month,
          ua.likes_this_month,
          ua.comments_this_month,
          ua.views_this_year,
          ua.likes_this_year,
          ua.comments_this_year,
          ua.engagement_score,
          ua.engagement_trend,
          $timeframe_column
        FROM {$wpdb->prefix}heirloom_user_analytics ua
        LEFT JOIN {$wpdb->users} u ON ua.user_id = u.ID
        ORDER BY ua.engagement_score DESC
      ");

      wp_send_json_success([
        'users' => $users ?: [],
        'timeframe' => $timeframe
      ]);
    } catch (Exception $e) {
      HEIRGAPR_Logger::error('[ajax_get_users_by_timeframe] Exception: ' . $e->getMessage());
      wp_send_json_error(['message' => __('Error retrieving users', 'heirloom-gallery')], 500);
    }
  }

  /**
   * Get analytics summary across all albums
   * Returns aggregated stats by timeframe (all_time, this_year, this_month, this_week, today)
   */
  public static function ajax_get_analytics_summary() {
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_get_analytics_summary');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }

    try {
      if (!class_exists('HEIRGAPR_Analytics')) {
        require_once dirname(__FILE__) . '/class-analytics.php';
      }

      global $wpdb;

      // Only refresh analytics if 60+ minutes have passed since last update
      $last_updated = get_option('heirgapr_analytics_last_updated');
      if (!$last_updated || (time() - (int)$last_updated) >= 3600) {
        HEIRGAPR_Logger::debug('[ajax_get_analytics_summary] Refreshing analytics (last updated: ' . ($last_updated ?: 'never') . ')');
        HEIRGAPR_Analytics::refresh_all_analytics();
      } else {
        HEIRGAPR_Logger::debug('[ajax_get_analytics_summary] Using cached analytics (updated ' . (time() - (int)$last_updated) . 's ago)');
      }

      $summary = [];

      // Query all-time totals
      // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
      $all_time = $wpdb->get_row("
        SELECT 
          COALESCE(SUM(ia.view_count), 0) as views,
          COALESCE(SUM(ia.like_count), 0) as likes,
          COALESCE(SUM(ia.comment_count), 0) as comments,
          COUNT(DISTINCT ia.image_id) as engaged_images
        FROM {$wpdb->prefix}heirloom_image_analytics ia
        WHERE ia.view_count > 0 OR ia.like_count > 0 OR ia.comment_count > 0
      ");

      $summary['all_time'] = [
        'views' => (int)$all_time->views,
        'likes' => (int)$all_time->likes,
        'comments' => (int)$all_time->comments,
        'engaged_images' => (int)$all_time->engaged_images
      ];

      // Query this year
      // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
      $this_year = $wpdb->get_row("
        SELECT 
          COALESCE(SUM(ia.views_this_year), 0) as views,
          COALESCE(SUM(ia.likes_this_year), 0) as likes,
          COALESCE(SUM(ia.comments_this_year), 0) as comments,
          COUNT(DISTINCT ia.image_id) as engaged_images
        FROM {$wpdb->prefix}heirloom_image_analytics ia
        WHERE ia.views_this_year > 0 OR ia.likes_this_year > 0 OR ia.comments_this_year > 0
      ");

      $summary['this_year'] = [
        'views' => (int)$this_year->views,
        'likes' => (int)$this_year->likes,
        'comments' => (int)$this_year->comments,
        'engaged_images' => (int)$this_year->engaged_images
      ];

      // Query this month
      // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
      $this_month = $wpdb->get_row("
        SELECT 
          COALESCE(SUM(ia.views_this_month), 0) as views,
          COALESCE(SUM(ia.likes_this_month), 0) as likes,
          COALESCE(SUM(ia.comments_this_month), 0) as comments,
          COUNT(DISTINCT ia.image_id) as engaged_images
        FROM {$wpdb->prefix}heirloom_image_analytics ia
        WHERE ia.views_this_month > 0 OR ia.likes_this_month > 0 OR ia.comments_this_month > 0
      ");

      $summary['this_month'] = [
        'views' => (int)$this_month->views,
        'likes' => (int)$this_month->likes,
        'comments' => (int)$this_month->comments,
        'engaged_images' => (int)$this_month->engaged_images
      ];

      // Query this week
      // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
      $this_week = $wpdb->get_row("
        SELECT 
          COALESCE(SUM(ia.views_this_week), 0) as views,
          COALESCE(SUM(ia.likes_this_week), 0) as likes,
          COALESCE(SUM(ia.comments_this_week), 0) as comments,
          COUNT(DISTINCT ia.image_id) as engaged_images
        FROM {$wpdb->prefix}heirloom_image_analytics ia
        WHERE ia.views_this_week > 0 OR ia.likes_this_week > 0 OR ia.comments_this_week > 0
      ");

      $summary['this_week'] = [
        'views' => (int)$this_week->views,
        'likes' => (int)$this_week->likes,
        'comments' => (int)$this_week->comments,
        'engaged_images' => (int)$this_week->engaged_images
      ];

      // Query today
      // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
      $today = $wpdb->get_row("
        SELECT 
          COALESCE(SUM(ia.views_today), 0) as views,
          COALESCE(SUM(ia.likes_today), 0) as likes,
          COALESCE(SUM(ia.comments_today), 0) as comments,
          COUNT(DISTINCT ia.image_id) as engaged_images
        FROM {$wpdb->prefix}heirloom_image_analytics ia
        WHERE ia.views_today > 0 OR ia.likes_today > 0 OR ia.comments_today > 0
      ");

      $summary['today'] = [
        'views' => (int)$today->views,
        'likes' => (int)$today->likes,
        'comments' => (int)$today->comments,
        'engaged_images' => (int)$today->engaged_images
      ];

      wp_send_json_success([
        'summary' => $summary
      ]);
    } catch (Exception $e) {
      HEIRGAPR_Logger::error('[ajax_get_analytics_summary] Exception: ' . $e->getMessage());
      wp_send_json_error(['message' => __('Error retrieving analytics summary', 'heirloom-gallery')], 500);
    }
  }

  /**
   * Track image view event
   * Records when a user views an image in the gallery
   */
  public static function ajax_track_image_view() {
    // Note: This is marked as public in AJAX_HANDLERS, so no auth check needed
    // Track views from both logged-in users and public gallery access via shares
    
    try {
      if (!class_exists('HEIRGAPR_Analytics')) {
        require_once dirname(__FILE__) . '/class-analytics.php';
      }

      $image_id = isset($_POST['image_id']) ? (int)$_POST['image_id'] : 0;
      $viewer_type = isset($_POST['viewer_type']) ? sanitize_text_field(wp_unslash($_POST['viewer_type'])) : 'user';
      $share_id = isset($_POST['share_id']) ? (int)$_POST['share_id'] : null;

      if (empty($image_id)) {
        wp_send_json_error(['message' => __('Missing image_id', 'heirloom-gallery')], 400);
        return;
      }

      // Get user_id if logged in
      $user_id = null;
      if (is_user_logged_in()) {
        $user_id = get_current_user_id();
      }

      // Track the view with share_id if available
      $result = HEIRGAPR_Analytics::track_view($image_id, $user_id, $viewer_type, $share_id);

      if ($result) {
        wp_send_json_success(['message' => __('View tracked', 'heirloom-gallery')]);
      } else {
        wp_send_json_error(['message' => __('Failed to track view', 'heirloom-gallery')], 500);
      }
    } catch (Exception $e) {
      HEIRGAPR_Logger::error('[ajax_track_image_view] Exception: ' . $e->getMessage());
      wp_send_json_error(['message' => __('Error tracking view', 'heirloom-gallery')], 500);
    }
  }

  /**
   * Request access to the private gallery
   * Returns access status and requirements
   */
  public static function ajax_request_access() {
    // Explicit nonce check for WordPress.org compliance
    $nonce_verified = check_ajax_referer(
      is_user_logged_in() ? 'heirgapr_admin_nonce' : 'heirgapr_public_nonce',
      'security',
      false
    );
    if (!$nonce_verified) {
      wp_send_json_error(['message' => __('Security check failed', 'heirloom-gallery')], 403);
    }

    $gallery_visibility = get_option('HEIRGAPR_Gallery_visibility', 'private');
    $access_request_enabled = get_option('HEIRGAPR_Access_request_enabled', true);

    wp_send_json_success([
      'gallery_visibility' => $gallery_visibility,
      'access_request_enabled' => $access_request_enabled,
      'user_logged_in' => is_user_logged_in()
    ]);
  }

  /**
   * Render metadata section for image modal
   * Returns formatted HTML for metadata display
   */
  public static function ajax_render_metadata_section() {
    // Explicit nonce check for WordPress.org compliance
    $nonce_verified = check_ajax_referer(
      is_user_logged_in() ? 'heirgapr_admin_nonce' : 'heirgapr_public_nonce',
      'security',
      false
    );
    if (!$nonce_verified) {
      wp_send_json_error(['message' => __('Security check failed', 'heirloom-gallery')], 403);
    }

    $post_id = isset($_POST['post_id']) ? absint(wp_unslash($_POST['post_id'])) : 0;
    if (!$post_id) {
      wp_send_json_error(['message' => __('Missing post_id parameter', 'heirloom-gallery')], 400);
    }

    $post = get_post($post_id);
    if (!$post || $post->post_type !== 'heirloom_image') {
      wp_send_json_error(['message' => __('Image not found', 'heirloom-gallery')], 404);
    }

    wp_send_json_success([
      'html' => '<div class="heirloom-metadata"></div>',
      'message' => __('Metadata section rendered', 'heirloom-gallery')
    ]);
  }

  // ========== USER RESTRICTIONS ==========

  /**
   * Get user's current restrictions and all available collections
   */
  public static function ajax_get_user_restrictions() {
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_admin_nonce');
    if (!$verify) {
      return;
    }

    $user_id = isset($_POST['user_id']) ? intval($_POST['user_id']) : 0;
    if (!$user_id) {
      wp_send_json_error(['message' => __('Invalid user ID', 'heirloom-gallery')], 400);
      return;
    }

    // Check if user can be restricted
    if (!HEIRGAPR_Auth::can_be_restricted($user_id)) {
      wp_send_json_error(['message' => __('This user role cannot be restricted', 'heirloom-gallery')], 403);
      return;
    }

    // Get user data
    $user = get_userdata($user_id);
    if (!$user) {
      wp_send_json_error(['message' => __('User not found', 'heirloom-gallery')], 404);
      return;
    }

    // Get current restrictions
    $current_restrictions = HEIRGAPR_Auth::get_user_restrictions($user_id);
    
    // Get blocked status
    $is_blocked = HEIRGAPR_Auth::is_user_blocked($user_id);

    // Get all collections
    $collections = get_posts([
      'post_type' => 'heirloom_collection',
      'posts_per_page' => -1,
      'orderby' => 'title',
      'order' => 'ASC',
      'post_status' => 'publish'
    ]);

    $collection_list = [];
    foreach ($collections as $collection) {
      $collection_list[] = [
        'id' => $collection->ID,
        'name' => $collection->post_title,
        'is_restricted' => in_array($collection->ID, $current_restrictions)
      ];
    }

    // Check which capabilities will be disabled
    $user_caps = HEIRGAPR_Auth::get_capabilities($user_id);
    $will_disable_caps = [];
    if (!empty($user_caps['can_manage_users'])) {
      $will_disable_caps[] = 'can_manage_users';
    }
    if (!empty($user_caps['can_manage_settings'])) {
      $will_disable_caps[] = 'can_manage_settings';
    }

    wp_send_json_success([
      'user' => [
        'id' => $user->ID,
        'first_name' => get_user_meta($user->ID, 'first_name', true),
        'last_name' => get_user_meta($user->ID, 'last_name', true),
        'email' => $user->user_email,
        'role' => HEIRGAPR_Auth::get_user_role($user->ID),
        'is_blocked' => $is_blocked
      ],
      'collections' => $collection_list,
      'current_restrictions' => $current_restrictions,
      'will_disable_caps' => $will_disable_caps
    ]);
  }

  /**
   * Save user restrictions
   */
  public static function ajax_set_user_restrictions() {
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_admin_nonce');
    if (!$verify) {
      return;
    }

    $user_id = isset($_POST['user_id']) ? intval($_POST['user_id']) : 0;
    $collection_ids = isset($_POST['collection_ids']) ? $_POST['collection_ids'] : [];

    if (!$user_id) {
      wp_send_json_error(['message' => __('Invalid user ID', 'heirloom-gallery')], 400);
      return;
    }

    // Ensure collection_ids is an array and contains only integers
    if (!is_array($collection_ids)) {
      $collection_ids = [];
    }
    $collection_ids = array_map('intval', array_filter($collection_ids));

    // Set restrictions (handles validation and capability disabling)
    $result = HEIRGAPR_Auth::set_user_restrictions($user_id, $collection_ids);

    if (!$result['success']) {
      wp_send_json_error(['message' => $result['message']], 400);
      return;
    }

    // Log the action
    HEIRGAPR_Logger::log('[HEIRGAPR_AJAX::ajax_set_user_restrictions] User ' . get_current_user_id() . ' set restrictions for user ' . $user_id . ' to collections: ' . implode(', ', $collection_ids));

    wp_send_json_success([
      'message' => $result['message'],
      'disabled_caps' => $result['disabled_caps']
    ]);
  }

  // ========================================
  // UPLOAD DESTINATION SELECTOR
  // ========================================

  /**
   * AJAX: Get default upload destination for current user
   * 
   * Returns default collection_id and album_id based on user restrictions
   * Unrestricted: null collection, null album (uploads to main pile)
   * Restricted: first allowed collection, its uploads album
   */
  public static function ajax_get_upload_destination_defaults() {
    check_ajax_referer('heirgapr_admin_nonce', 'security');

    $user_id = get_current_user_id();
    if (!$user_id) {
      wp_send_json_error(['message' => 'Not authenticated'], 401);
      return;
    }

    $is_restricted = HEIRGAPR_Auth::is_user_restricted($user_id);
    $default_collection_id = null;
    $default_album_id = null;

    if ($is_restricted) {
      // Get first allowed collection alphabetically
      $default_collection_id = HEIRGAPR_Auth::get_user_default_collection($user_id);
      
      if ($default_collection_id) {
        // Get that collection's unorganized album
        $unorganized_album = HEIRGAPR_Database::get_unorganized_album($default_collection_id);
        if ($unorganized_album) {
          $default_album_id = $unorganized_album->ID;
        }
      }
    }

    wp_send_json_success([
      'collection_id' => $default_collection_id,
      'album_id' => $default_album_id,
      'is_restricted' => $is_restricted,
    ]);
  }

  /**
   * AJAX: Get collections available for upload
   * 
   * For unrestricted users: returns all collections
   * For restricted users: returns only their allowed collections
   * 
   * Response: [{id, name, uploadAlbumId}, ...]
   */
  public static function ajax_get_upload_collections() {
    check_ajax_referer('heirgapr_admin_nonce', 'security');

    $user_id = get_current_user_id();
    if (!$user_id) {
      wp_send_json_error(['message' => 'Not authenticated'], 401);
      return;
    }

    // Get all collections
    $all_collections = HEIRGAPR_Database::get_collections();
    
    // Filter by user access
    $collections = [];
    foreach ($all_collections as $col) {
      if (HEIRGAPR_Auth::user_can_access_collection($user_id, $col->ID)) {
        // Get the unorganized album for this collection
        $unorganized_album = HEIRGAPR_Database::get_unorganized_album($col->ID);
        
        $collections[] = [
          'id' => $col->ID,
          'name' => $col->name,
          'uploadAlbumId' => $unorganized_album ? $unorganized_album->ID : null,
        ];
      }
    }

    wp_send_json_success(['collections' => $collections]);
  }

  /**
   * AJAX: Get albums for a collection
   * 
   * Validates user can access this collection before returning albums
   * 
   * Parameters: collection_id (required)
   * Response: [{id, name, is_unorganized}, ...]
   */
  public static function ajax_get_upload_albums() {
    check_ajax_referer('heirgapr_admin_nonce', 'security');

    $user_id = get_current_user_id();
    if (!$user_id) {
      wp_send_json_error(['message' => 'Not authenticated'], 401);
      return;
    }

    $collection_id = isset($_POST['collection_id']) ? intval(wp_unslash($_POST['collection_id'])) : 0;
    if ($collection_id <= 0) {
      wp_send_json_error(['message' => 'Invalid collection ID'], 400);
      return;
    }

    // Verify user can access this collection
    if (!HEIRGAPR_Auth::user_can_access_collection($user_id, $collection_id)) {
      wp_send_json_error(['message' => 'Access denied to this collection'], 403);
      return;
    }

    // Get albums for this collection
    $albums = HEIRGAPR_Database::get_albums_for_upload($collection_id);

    wp_send_json_success(['albums' => $albums]);
  }
}
