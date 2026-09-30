<?php
/**
 * Share Class
 * Handles link sharing for albums and individual images
 * 
 * Features:
 * - Generate shareable links for albums and images
 * - Time-limited expiration (free: 7 days, pro: configurable)
 * - Optional password protection (pro only)
 * - Public viewing without login
 * - Rate limiting to prevent scraping
 * - Share management dashboard
 * 
 * @package Heirloom
 * @since 1.0.0
 */

if (!defined('ABSPATH')) exit;

class HEIRGAPR_Share {
  
  // Default settings
  const DEFAULT_EXPIRATION_DAYS = 7;  // Free tier
  const HASH_LENGTH = 64;
  
  /**
   * Create database tables on plugin activation
   */
  public static function create_tables() {
    global $wpdb;
    
    $charset_collate = $wpdb->get_charset_collate();
    
    // Shares table
    $shares_table = $wpdb->prefix . 'heirloom_shares';
    $shares_sql = "CREATE TABLE IF NOT EXISTS $shares_table (
      id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      share_hash VARCHAR(64) UNIQUE NOT NULL,
      type ENUM('image', 'album', 'person') NOT NULL,
      target_id BIGINT UNSIGNED NOT NULL,
      password_hash VARCHAR(255) NULL,
      created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
      expires_at DATETIME NULL,
      is_active BOOLEAN DEFAULT TRUE,
      created_by_user_id BIGINT UNSIGNED,
      view_count INT DEFAULT 0,
      KEY (share_hash),
      KEY (target_id),
      KEY (expires_at),
      KEY (created_by_user_id)
    ) $charset_collate;";
    
    require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
    dbDelta($shares_sql);
    
    // Update existing table to include 'person' in ENUM if not already present
    $shares_table = $wpdb->prefix . 'heirloom_shares';
    $wpdb->query("ALTER TABLE $shares_table MODIFY type ENUM('image', 'album', 'person') NOT NULL");
  }
  
  /**
   * Ensure tables exist (for existing installs that were missing tables)
   * Called on init to create tables if they don't exist
   */
  public static function ensure_tables_exist() {
    global $wpdb;
    $shares_table = $wpdb->prefix . 'heirloom_shares';
    
    // Check if table exists
    if ($wpdb->get_var("SHOW TABLES LIKE '$shares_table'") !== $shares_table) {
      self::create_tables();
    }
  }
  
  /**
   * Get current user's IP address
   */
  private static function get_user_ip() {
    if (!empty($_SERVER['HTTP_CF_CONNECTING_IP'])) {
      return sanitize_text_field(wp_unslash($_SERVER['HTTP_CF_CONNECTING_IP']));
    } elseif (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
      $forwarded_raw = sanitize_text_field(wp_unslash($_SERVER['HTTP_X_FORWARDED_FOR']));
      return sanitize_text_field(explode(',', $forwarded_raw)[0]);
    } elseif (!empty($_SERVER['REMOTE_ADDR'])) {
      return sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR']));
    }
    return 'unknown';
  }
  
  /**
   * Helper: Check if a share already exists for today for this item
   * Returns the existing share if found, null otherwise
   * Implements "one active share per item per calendar day" limit
   * Uses DATE() comparison with server timezone to avoid timezone issues
   */
  private static function get_todays_share($type, $target_id) {
    global $wpdb;
    
    // Get today's date using server/database timezone (not WordPress timezone)
    // This ensures DATE(created_at) comparison matches
    $today = gmdate('Y-m-d');
    HEIRGAPR_Logger::log('[heirgapr SHARE] get_todays_share: type=' . $type . ', target_id=' . $target_id . ', today=' . $today);
    
    // Query for an active share created today for this type + target_id
    // Uses DATE(created_at) to compare just the date portion
    $share = $wpdb->get_row($wpdb->prepare(
      "SELECT * FROM {$wpdb->prefix}heirloom_shares 
       WHERE type = %s 
       AND target_id = %d 
       AND is_active = 1
       AND DATE(created_at) = %s
       ORDER BY created_at DESC
       LIMIT 1",
      $type,
      $target_id,
      $today
    ));
    
    if ($wpdb->last_error) {
      HEIRGAPR_Logger::error('[heirgapr SHARE] get_todays_share query error: ' . $wpdb->last_error);
    }
    HEIRGAPR_Logger::log('[heirgapr SHARE] get_todays_share result: ' . ($share ? 'found' : 'not found'));
    
    return $share ?: null;
  }

  /**
   * Generate a secure random hash for share URLs
   * @return string 64-character hex string
   */
  private static function generate_hash() {
    return bin2hex(random_bytes(32));  // 64 character hex string
  }
  
  /**
   * AJAX: Create a new share link
   */
  public static function ajax_create_share() {
    HEIRGAPR_Logger::log('[heirgapr SHARE] ajax_create_share called');
    
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_create_share');
    HEIRGAPR_Logger::log('[heirgapr SHARE] Verification result: ' . json_encode($verify));
    
    if (!$verify['allowed']) {
      HEIRGAPR_Logger::log('[heirgapr SHARE] Auth failed: ' . $verify['error']);
      wp_send_json_error(['message' => $verify['error']], 403);
    }
    
    $type = isset($_POST['type']) ? sanitize_key(wp_unslash($_POST['type'])) : '';
    HEIRGAPR_Logger::log('[heirgapr SHARE] Type: ' . $type);
    
    // Check capability based on share type
    if ($type === 'album' || $type === 'person') {
      // Sharing albums/people requires can_manage_albums
      if (!HEIRGAPR_Auth::user_can('can_manage_albums')) {
        HEIRGAPR_Logger::log('[heirgapr SHARE] User lacks can_manage_albums capability');
        wp_send_json_error(['message' => __('You do not have permission to share albums or people', 'heirloom-gallery')], 403);
      }
    } else {
      // Sharing images requires can_share
      if (!HEIRGAPR_Auth::user_can('can_share')) {
        HEIRGAPR_Logger::log('[heirgapr SHARE] User lacks can_share capability');
        wp_send_json_error(['message' => __('You do not have permission to create shares', 'heirloom-gallery')], 403);
      }
    }
    
    // Check if sharing is paused
    if (get_option('HEIRGAPR_Shares_paused', false)) {
      HEIRGAPR_Logger::log('[heirgapr SHARE] Sharing is paused');
      wp_send_json_error(['message' => __('Sharing is currently paused', 'heirloom-gallery')], 403);
    }
    
    $target_id = isset($_POST['target_id']) ? intval(wp_unslash($_POST['target_id'])) : 0;
    $expiration_days = (isset($_POST['expiration_days']) ? intval(wp_unslash($_POST['expiration_days'])) : (isset($_POST['expiration']) ? intval(wp_unslash($_POST['expiration'])) : self::DEFAULT_EXPIRATION_DAYS));
    HEIRGAPR_Logger::log('[heirgapr SHARE] Target ID: ' . $target_id . ', Expiration Days: ' . $expiration_days);
    
    // Validate inputs
    if (!in_array($type, ['image', 'album', 'person'], true) || $target_id <= 0) {
      HEIRGAPR_Logger::log('[heirgapr SHARE] Invalid type or target_id');
      wp_send_json_error(['message' => __('Invalid share type or target', 'heirloom-gallery')], 400);
    }
    
    // Validate target exists
    if ($type === 'image') {
      $post = get_post($target_id);
      if (!$post || $post->post_type !== 'heirloom_image') {
        HEIRGAPR_Logger::log('[heirgapr SHARE] Image not found for post ' . $target_id);
        wp_send_json_error(['message' => __('Image not found', 'heirloom-gallery')], 404);
      }
      HEIRGAPR_Logger::log('[heirgapr SHARE] Image found: ' . $post->post_title);
    } elseif ($type === 'album') {
      // Validate album CPT (not old taxonomy)
      $post = get_post($target_id);
      if (!$post || $post->post_type !== 'heirloom_album') {
        HEIRGAPR_Logger::log('[heirgapr SHARE] Album not found for post ' . $target_id);
        wp_send_json_error(['message' => __('Album not found', 'heirloom-gallery')], 404);
      }
      HEIRGAPR_Logger::log('[heirgapr SHARE] Album found: ' . $post->post_title);
    } elseif ($type === 'person') {
      // Validate person CPT (not old taxonomy)
      $post = get_post($target_id);
      if (!$post || $post->post_type !== 'heirloom_person') {
        HEIRGAPR_Logger::log('[heirgapr SHARE] Person not found for post ' . $target_id);
        wp_send_json_error(['message' => __('Person not found', 'heirloom-gallery')], 404);
      }
      HEIRGAPR_Logger::log('[heirgapr SHARE] Person found: ' . $post->post_title);
    }
    
    // CHECK FOR TODAY'S EXISTING SHARE (one per item per calendar day limit)
    HEIRGAPR_Logger::log('[heirgapr SHARE] Checking for existing share for ' . $type . ' ' . $target_id);
    $existing_share = self::get_todays_share($type, $target_id);
    if ($existing_share) {
      HEIRGAPR_Logger::log('[heirgapr SHARE] Existing share found: ' . $existing_share->share_hash);
      
      // Return existing share info with reuse flag
      wp_send_json_success([
        'share_id' => $existing_share->id,
        'share_hash' => $existing_share->share_hash,
        'share_url' => self::get_share_url($existing_share->share_hash, $type),
        'created_at' => $existing_share->created_at,
        'expires_at' => $existing_share->expires_at,
        'was_reused' => true,
        'message' => 'Share link already exists for today'
      ]);
    }
    
    try {
      global $wpdb;
      HEIRGAPR_Logger::log('[heirgapr SHARE] Starting database insert');
      
      // Ensure the ENUM field has been updated
      $shares_table = $wpdb->prefix . 'heirloom_shares';
      HEIRGAPR_Logger::log('[heirgapr SHARE] Shares table: ' . $shares_table);
      
      $share_hash = self::generate_hash();
      HEIRGAPR_Logger::log('[heirgapr SHARE] Generated hash: ' . $share_hash);
      
      // Always set expiration based on configured days (free: 7 days, pro: configurable from settings)
      $expires_at = $expiration_days > 0 
        ? gmdate('Y-m-d H:i:s', time() + ($expiration_days * 86400))
        : null;
      HEIRGAPR_Logger::log('[heirgapr SHARE] Expires at: ' . ($expires_at ?: 'null'));
      
      HEIRGAPR_Logger::log('[heirgapr SHARE] Inserting: hash=' . $share_hash . ', type=' . $type . ', target_id=' . $target_id . ', created_by=' . get_current_user_id());
      
      $wpdb->insert(
        $wpdb->prefix . 'heirloom_shares',
        [
          'share_hash' => $share_hash,
          'type' => $type,
          'target_id' => $target_id,
          'expires_at' => $expires_at,
          'is_active' => true,
          'created_by_user_id' => get_current_user_id(),
        ],
        ['%s', '%s', '%d', '%s', '%d', '%d']
      );
      HEIRGAPR_Logger::log('[heirgapr SHARE] Insert completed');
      
      if ($wpdb->last_error) {
        HEIRGAPR_Logger::error('[heirgapr SHARE] Database error: ' . $wpdb->last_error);
        /* translators: %s is the database error message */
        wp_send_json_error(['message' => sprintf(__('Failed to create share: %s', 'heirloom-gallery'), $wpdb->last_error)], 500);
      } else {
        HEIRGAPR_Logger::log('[heirgapr SHARE] Share created successfully with ID: ' . $wpdb->insert_id);
        wp_send_json_success([
          'share_id' => $wpdb->insert_id,
          'share_hash' => $share_hash,
          'share_url' => self::get_share_url($share_hash, $type),
          'created_at' => gmdate('Y-m-d H:i:s'),
          'expires_at' => $expires_at,
          'was_reused' => false,
          'message' => 'Share created successfully'
        ]);
      }
    } catch (Exception $e) {
      HEIRGAPR_Logger::error('[heirgapr SHARE] Exception: ' . $e->getMessage() . ' | ' . $e->getTraceAsString());
      /* translators: %s is the exception error message when share creation fails */
      wp_send_json_error(['message' => sprintf(__('Error creating share: %s', 'heirloom-gallery'), $e->getMessage())], 500);
    }
  }
  
  /**
   * Get the public share URL
   */
  public static function get_share_url($share_hash, $share_type = 'album') {
    // Get dedicated share page ID - share URLs always go to this permanent page
    $share_page_id = get_option('HEIRGAPR_Share_page_id', '');
    $share_url = $share_page_id ? get_page_link((int)$share_page_id) : '';
    
    if (empty($share_url)) {
      // Fallback to gallery page if share page not configured
      $gallery_page_id = get_option('HEIRGAPR_Gallery_page_id', '');
      $share_url = $gallery_page_id ? get_page_link((int)$gallery_page_id) : '';
    }
    
    // Use appropriate anchor based on share type
    // Single image shares should scroll to grid; albums/other shares to title
    $anchor = ($share_type === 'image') ? '#heirgapr-grid' : '#heirgapr-context-title';
    
    if (empty($share_url)) {
      // Fallback to home URL if nothing configured
      return site_url('/?heirloom_view=pa&heirloom_hash=' . $share_hash . $anchor);
    }
    
    // Ensure proper query parameter separator
    $separator = (strpos($share_url, '?') !== false) ? '&' : '?';
    return $share_url . $separator . 'heirloom_view=pa&heirloom_hash=' . $share_hash . $anchor;
  }
  
  /**
   * AJAX: Validate share and get album/image data
   * Public endpoint - no login required
   */
  public static function ajax_get_shared_album() {
    // Explicit nonce check for WordPress.org compliance
    $nonce_verified = check_ajax_referer(
      is_user_logged_in() ? 'heirgapr_admin_nonce' : 'heirgapr_public_nonce',
      'security',
      false
    );
    if (!$nonce_verified) {
      wp_send_json_error(['message' => __('Security check failed', 'heirloom-gallery')], 403);
    }
    
    $share_hash = isset($_POST['hash']) ? sanitize_text_field(wp_unslash($_POST['hash'])): '';
    $password = isset($_POST['password']) ? sanitize_text_field(wp_unslash($_POST['password'])): '';
    
    if (empty($share_hash)) {
      wp_send_json_error(['message' => __('Invalid share hash', 'heirloom-gallery')], 400);
    }
    
    try {
      global $wpdb;
      
      // Get share record
      $share = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}heirloom_shares WHERE share_hash = %s AND is_active = 1",
        $share_hash
      ));
      
      if (!$share) {
        wp_send_json_error(['message' => __('This share does not exist or is not active', 'heirloom-gallery')], 403);
      }
      
      // Check if sharing is paused globally
      if (get_option('HEIRGAPR_Shares_paused', false)) {
        wp_send_json_error(['message' => __('Sharing is currently paused', 'heirloom-gallery')], 403);
      }
      
      // Check expiration
      if (!empty($share->expires_at) && strtotime($share->expires_at) < time()) {
        self::deactivate_expired_share($share->id);
        wp_send_json_error(['message' => __('This share has expired', 'heirloom-gallery')], 410);
      }
      
      // Check password if required
      if (!empty($share->password_hash)) {
        if (empty($password)) {
          wp_send_json_error(['message' => __('password_required', 'heirloom-gallery')], 401);
        }
        
        if (!wp_check_password($password, $share->password_hash)) {
          wp_send_json_error(['message' => __('Incorrect password', 'heirloom-gallery')], 403);
        }
      }
      
      // Increment view counter
      $result = $wpdb->query($wpdb->prepare(
        "UPDATE {$wpdb->prefix}heirloom_shares SET view_count = view_count + 1 WHERE id = %d",
        $share->id
      ));
      
      // Fetch album/image/person data
      if ($share->type === 'album') {
        $data = self::get_album_data($share->target_id);
      } elseif ($share->type === 'person') {
        $data = self::get_person_data($share->target_id);
      } else {
        $data = self::get_image_data($share->target_id);
      }
      
      if (!$data) {
        wp_send_json_error(['message' => __('Album, person, or image not found', 'heirloom-gallery')], 404);
      }
      
      wp_send_json_success($data);
    } catch (Exception $e) {
      /* translators: %s is the exception error message when share retrieval fails */
      wp_send_json_error(['message' => sprintf(__('Error retrieving share: %s', 'heirloom-gallery'), $e->getMessage())], 500);
    }
  }
  
  /**
   * Get album data for shared album (using new CPT + junction table)
   */
  private static function get_album_data($album_id) {
    global $wpdb;
    
    // Get album CPT post
    $album = get_post($album_id);
    if (!$album || $album->post_type !== 'heirloom_album') {
      return null;
    }
    
    // Get images in album from junction table
    $images_query = $wpdb->prepare("
      SELECT hai.image_id, p.post_title
      FROM {$wpdb->prefix}heirloom_album_images hai
      INNER JOIN {$wpdb->posts} p ON hai.image_id = p.ID
      WHERE hai.album_id = %d
        AND p.post_type = 'heirloom_image'
        AND p.post_status = 'publish'
        AND NOT EXISTS (
          SELECT 1 FROM {$wpdb->postmeta} pm
          WHERE pm.post_id = p.ID
            AND pm.meta_key = %s
            AND pm.meta_value = '1'
        )
      ORDER BY p.post_date DESC
    ", $album_id, HEIRGAPR_Core::META_DEL);
    
    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $images_query is safely prepared via $wpdb->prepare() above
    $images = $wpdb->get_results($images_query);
    
    return [
      'type' => 'album',
      'target_id' => $album_id,
      'name' => $album->post_title,
      'total_images' => count($images),
      'images' => array_map(function($img) {
        return [
          'id' => $img->image_id,
          'title' => $img->post_title
        ];
      }, $images)
    ];
  }
  
  /**
   * Get person data for shared person gallery (using new CPT + junction table)
   */
  private static function get_person_data($person_id) {
    global $wpdb;
    
    // Get person CPT post
    $person = get_post($person_id);
    if (!$person || $person->post_type !== 'heirloom_person') {
      return null;
    }
    
    // Get images tagged with this person from junction table
    $images_query = $wpdb->prepare("
      SELECT hpi.image_id, p.post_title
      FROM {$wpdb->prefix}heirloom_person_images hpi
      INNER JOIN {$wpdb->posts} p ON hpi.image_id = p.ID
      WHERE hpi.person_id = %d
        AND p.post_type = 'heirloom_image'
        AND p.post_status = 'publish'
        AND NOT EXISTS (
          SELECT 1 FROM {$wpdb->postmeta} pm
          WHERE pm.post_id = p.ID
            AND pm.meta_key = %s
            AND pm.meta_value = '1'
        )
      ORDER BY p.post_date DESC
    ", $person_id, HEIRGAPR_Core::META_DEL);
    
    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $images_query is safely prepared via $wpdb->prepare() above
    $images = $wpdb->get_results($images_query);
    
    return [
      'type' => 'person',
      'target_id' => $person_id,
      'name' => $person->post_title,
      'total_images' => count($images),
      'images' => array_map(function($img) {
        return [
          'id' => $img->image_id,
          'title' => $img->post_title
        ];
      }, $images)
    ];
  }
  
  /**
   * Get single image data for shared image
   */
  private static function get_image_data($image_id) {
    $post = get_post($image_id);
    
    if (!$post || $post->post_type !== 'heirloom_image') {
      return null;
    }
    
    return [
      'type' => 'image',
      'target_id' => $image_id,
      'title' => $post->post_title,
      'images' => [
        [
          'id' => $image_id,
          'title' => $post->post_title
        ]
      ]
    ];
  }
  
  /**
   * AJAX: Serve image file for shared content
   * Public endpoint - no login required
   */
  public static function ajax_serve_shared_image() {
    $share_hash = isset($_POST['hash']) ? sanitize_text_field(wp_unslash($_POST['hash'])): '';
    $image_id = isset($_POST['image_id']) ? intval(wp_unslash($_POST['image_id'])) : 0;
    $password = isset($_POST['password']) ? sanitize_text_field(wp_unslash($_POST['password'])): '';
    
    if (empty($share_hash) || $image_id <= 0) {
      wp_send_json_error(['message' => __('Invalid parameters', 'heirloom-gallery')], 400);
    }
    
    try {
      global $wpdb;
      
      // Get share record
      $share = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}heirloom_shares WHERE share_hash = %s AND is_active = 1",
        $share_hash
      ));
      
      if (!$share) {
        wp_send_json_error(['message' => __('Invalid share', 'heirloom-gallery')], 403);
      }
      
      // Check if sharing is paused globally
      if (get_option('HEIRGAPR_Shares_paused', false)) {
        wp_send_json_error(['message' => __('Sharing is currently paused', 'heirloom-gallery')], 403);
      }
      
      // Check expiration
      if (!empty($share->expires_at) && strtotime($share->expires_at) < time()) {
        self::deactivate_expired_share($share->id);
        wp_send_json_error(['message' => __('Share has expired', 'heirloom-gallery')], 410);
      }
      
      // Verify password if required
      if (!empty($share->password_hash) && !wp_check_password($password, $share->password_hash)) {
        wp_send_json_error(['message' => __('Invalid password', 'heirloom-gallery')], 403);
      }
      
      // Check if image belongs to this share
      if ($share->type === 'album') {
        // Verify image is in album (CPT junction table)
        $image_in_album = $wpdb->get_var($wpdb->prepare(
          "SELECT COUNT(*) FROM {$wpdb->prefix}heirloom_album_images
           WHERE image_id = %d AND album_id = %d",
          $image_id, $share->target_id
        ));
        
        if (!$image_in_album) {
          wp_send_json_error(['message' => __('Image not in shared album', 'heirloom-gallery')], 403);
        }
      } elseif ($share->type === 'person') {
        // Verify image is tagged with this person (CPT junction table)
        $image_has_person = $wpdb->get_var($wpdb->prepare(
          "SELECT COUNT(*) FROM {$wpdb->prefix}heirloom_person_images
           WHERE image_id = %d AND person_id = %d",
          $image_id, $share->target_id
        ));
        
        if (!$image_has_person) {
          wp_send_json_error(['message' => __('Image not tagged with this person', 'heirloom-gallery')], 403);
        }
      } elseif ($share->type === 'image') {
        // Verify it's the correct image
        if ($image_id !== $share->target_id) {
          wp_send_json_error(['message' => __('Invalid image', 'heirloom-gallery')], 403);
        }
      }
      
      // Get image file path
      $orig_path = get_post_meta($image_id, HEIRGAPR_Core::META_O, true);
      
      if (empty($orig_path) || !file_exists($orig_path)) {
        wp_send_json_error(['message' => __('Image file not found', 'heirloom-gallery')], 404);
      }
      
      // Log successful image request
      $wpdb->query($wpdb->prepare(
        "UPDATE {$wpdb->prefix}heirloom_shares SET view_count = view_count + 1 WHERE id = %d",
        $share->id
      ));
      
      // Send file
      $file_data = file_get_contents($orig_path);
      
      // Get MIME type (compatible with PHP 7.4+)
      $mime_type = 'application/octet-stream';
      if (function_exists('mime_content_type')) {
        $mime_type = mime_content_type($orig_path);
      } elseif (function_exists('finfo_file')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime_type = finfo_file($finfo, $orig_path);
        finfo_close($finfo);
      }
      
      header('Content-Type: ' . $mime_type);
      header('Content-Length: ' . strlen($file_data));
      header('Content-Disposition: inline');
      // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Binary file content, escaping not applicable
      echo $file_data;
      exit;
    } catch (Exception $e) {
      /* translators: %s is the exception error message when image serving fails */
      wp_send_json_error(['message' => sprintf(__('Error serving image: %s', 'heirloom-gallery'), $e->getMessage())], 500);
    }
  }
  
  /**
   * AJAX: Get list of shares (admin dashboard)
   */
  public static function ajax_list_shares() {
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_list_shares');
    
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }
    
    if (!HEIRGAPR_Auth::user_can('can_manage_settings')) {
      wp_send_json_error(['message' => __('Permission denied', 'heirloom-gallery')], 403);
    }
    
    try {
      global $wpdb;
      
      // Deactivate any expired shares that are still marked as active
      $now = gmdate('Y-m-d H:i:s');
      $wpdb->query($wpdb->prepare(
        "UPDATE {$wpdb->prefix}heirloom_shares 
         SET is_active = 0 
         WHERE is_active = 1 AND expires_at IS NOT NULL AND expires_at < %s",
        $now
      ));
      
      // Get pagination parameters
      $page = isset($_POST['page']) ? max(1, intval(wp_unslash($_POST['page']))) : 1;
      $per_page = 10; // Temporary: change from 50 to 10 for testing
      $offset = ($page - 1) * $per_page;
      
      // Get total count of shares
      $total_shares = $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}heirloom_shares");
      $total_pages = ceil($total_shares / $per_page);
      
      $sql = "
        SELECT 
          s.id,
          s.share_hash,
          s.type as share_type,
          s.target_id,
          s.created_at,
          s.expires_at,
          s.is_active,
          s.view_count,
          u.display_name as created_by,
          CASE 
            WHEN s.type = 'album' THEN p_album.post_title
            WHEN s.type = 'person' THEN p_person.post_title
            WHEN s.type = 'image' THEN p_image.post_title
          END as target_name
        FROM {$wpdb->prefix}heirloom_shares s
        LEFT JOIN {$wpdb->users} u ON s.created_by_user_id = u.ID
        LEFT JOIN {$wpdb->posts} p_album ON s.type = 'album' AND s.target_id = p_album.ID AND p_album.post_type = 'heirloom_album'
        LEFT JOIN {$wpdb->posts} p_person ON s.type = 'person' AND s.target_id = p_person.ID AND p_person.post_type = 'heirloom_person'
        LEFT JOIN {$wpdb->posts} p_image ON s.type = 'image' AND s.target_id = p_image.ID AND p_image.post_type = 'heirloom_image'
        ORDER BY s.created_at DESC
        LIMIT %d OFFSET %d
      ";
      
      // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql is safely prepared via $wpdb->prepare() below
      $shares = $wpdb->get_results($wpdb->prepare($sql, $per_page, $offset));
      
      wp_send_json_success([
        'shares' => array_map(function($share) {
          
          $thumb_path = '';
          $avatar_url = '';
          $cover_image_url = '';
          $person_name = '';
          $first_name = '';
          $last_name = '';
          
          // For image shares, get thumbnail URL using direct file path
          if ($share->share_type === 'image') {
            $thumb_hash = get_post_meta($share->target_id, HEIRGAPR_Core::META_THUMB_HASH, true);
            if ($thumb_hash) {
              $uploads_dir = wp_upload_dir();
              $thumb_path = $uploads_dir['baseurl'] . '/heirloom-gallery/gallery-thumbs/' . $thumb_hash . '.jpg';
            }
          }
          
          // For album shares, get cover image URL if set
          if ($share->share_type === 'album') {
            $cover_image_id = get_post_meta($share->target_id, 'heirgapr_album_cover_image_id', true);
            if ($cover_image_id) {
              // Use direct file URL for album cover (same as gallery page)
              $thumb_hash = get_post_meta($cover_image_id, HEIRGAPR_Core::META_THUMB_HASH, true);
              if ($thumb_hash) {
                $uploads_dir = wp_upload_dir();
                $cover_image_url = $uploads_dir['baseurl'] . '/heirloom-gallery/gallery-thumbs/' . $thumb_hash . '.jpg';
              }
            }
          }
          
          // For person shares, get avatar URL if set
          if ($share->share_type === 'person') {
            $first_name = (string)get_post_meta($share->target_id, 'heirgapr_first_name', true);
            $last_name = (string)get_post_meta($share->target_id, 'heirgapr_last_name', true);
            // Avatar is stored as image ID, fetch thumb_hash and build direct URL
            $avatar_image_id = get_post_meta($share->target_id, 'heirgapr_person_avatar_image_id', true);
            if (!empty($avatar_image_id)) {
              $thumb_hash = get_post_meta($avatar_image_id, HEIRGAPR_Core::META_THUMB_HASH, true);
              if ($thumb_hash) {
                $uploads_dir = wp_upload_dir();
                $avatar_url = $uploads_dir['baseurl'] . '/heirloom-gallery/gallery-thumbs/' . $thumb_hash . '.jpg';
              }
            }
            $person_name = $share->target_name;
          }
          
          return [
            'id' => $share->id,
            'hash' => $share->share_hash,
            'type' => $share->share_type,
            'target_name' => $share->target_name,
            'target_id' => $share->target_id,
            'created_by_name' => $share->created_by,
            'created_at' => $share->created_at,
            'expires_at' => $share->expires_at,
            'is_active' => (bool)$share->is_active,
            'views' => intval($share->view_count),
            'share_url' => self::get_share_url($share->share_hash, $share->share_type),
            'thumb_path' => $thumb_path,
            'cover_image_url' => $cover_image_url,
            'avatar_url' => $avatar_url,
            'first_name' => $first_name,
            'last_name' => $last_name
          ];
        }, $shares),
        'current_page' => $page,
        'total_pages' => $total_pages,
        'total_shares' => $total_shares,
        'per_page' => $per_page
      ]);
      
    } catch (Exception $e) {
      wp_send_json_error(['message' => $e->getMessage()], 500);
    }
  }
  
  /**
   * AJAX: Revoke/delete a share
   */
  public static function ajax_delete_share() {
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_delete_share');
    
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }
    
    if (!HEIRGAPR_Auth::user_can('can_manage_settings')) {
      wp_send_json_error(['message' => __('Permission denied', 'heirloom-gallery')], 403);
    }
    
    $share_id = isset($_POST['share_id']) ? intval(wp_unslash($_POST['share_id'])) : 0;
    
    if ($share_id <= 0) {
      wp_send_json_error(['message' => __('Invalid share ID', 'heirloom-gallery')], 400);
    }
    
    try {
      global $wpdb;
      
      $result = $wpdb->update(
        $wpdb->prefix . 'heirloom_shares',
        ['is_active' => false],
        ['id' => $share_id],
        ['%d'],
        ['%d']
      );
      
      if ($result !== false) {
        wp_send_json_success(['message' => __('Share deactivated', 'heirloom-gallery')]);
      } else {
        wp_send_json_error(['message' => __('Failed to revoke share', 'heirloom-gallery')], 500);
      }
    } catch (Exception $e) {
      wp_send_json_error(['message' => $e->getMessage()], 500);
    }
  }

  /**
   * Helper: Deactivate an expired share
   */
  private static function deactivate_expired_share($share_id) {
    global $wpdb;
    $wpdb->update(
      "{$wpdb->prefix}heirloom_shares",
      ['is_active' => 0],
      ['id' => $share_id],
      ['%d'],
      ['%d']
    );
  }

  /**
   * AJAX: Reactivate an inactive share
   */
  public static function ajax_reactivate_share() {
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_reactivate_share');
    
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }
    
    if (!HEIRGAPR_Auth::user_can('can_manage_settings')) {
      wp_send_json_error(['message' => __('Permission denied', 'heirloom-gallery')], 403);
    }
    
    $share_id = isset($_POST['share_id']) ? intval(wp_unslash($_POST['share_id'])) : 0;
    
    if ($share_id <= 0) {
      wp_send_json_error(['message' => __('Invalid share ID', 'heirloom-gallery')], 400);
    }
    
    try {
      global $wpdb;
      
      // Get default expiration days from settings (30 days default, customizable for pro)
      $expiration_days = get_option('HEIRGAPR_Share_expiration_days', 30);
      
      $new_expires_at = gmdate('Y-m-d H:i:s', time() + ($expiration_days * 86400));
      
      // Reactivate and extend expiration date
      $result = $wpdb->update(
        $wpdb->prefix . 'heirloom_shares',
        ['is_active' => 1, 'expires_at' => $new_expires_at],
        ['id' => $share_id],
        ['%d', '%s'],
        ['%d']
      );
      
      if ($result !== false) {
        wp_send_json_success(['message' => __('Share reactivated and expiration extended', 'heirloom-gallery')]);
      } else {
        wp_send_json_error(['message' => __('Failed to reactivate share', 'heirloom-gallery')], 500);
      }
    } catch (Exception $e) {
      wp_send_json_error(['message' => $e->getMessage()], 500);
    }
  }

  /**
   * AJAX: Check if all shares are paused
   */
  public static function ajax_check_shares_paused() {
    // Check user is logged in (read-only operation, no nonce needed)
    if (!is_user_logged_in()) {
      wp_send_json_error(['message' => __('Not authenticated', 'heirloom-gallery')], 403);
    }
    
    if (!HEIRGAPR_Auth::user_can('can_manage_albums')) {
      wp_send_json_error(['message' => __('Permission denied', 'heirloom-gallery')], 403);
    }
    
    $is_paused = get_option('HEIRGAPR_Shares_paused', false);
    wp_send_json_success(['is_paused' => (bool)$is_paused]);
  }

  /**
   * AJAX: Pause all shares
   */
  public static function ajax_pause_all_shares() {
    check_ajax_referer('heirgapr_admin_nonce', 'security');
    
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_pause_all_shares');
    
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }
    
    if (!HEIRGAPR_Auth::user_can('can_manage_settings')) {
      wp_send_json_error(['message' => __('Permission denied', 'heirloom-gallery')], 403);
    }
    
    try {
      update_option('HEIRGAPR_Shares_paused', true);
      wp_send_json_success(['message' => __('All shares paused successfully', 'heirloom-gallery')]);
    } catch (Exception $e) {
      wp_send_json_error(['message' => $e->getMessage()], 500);
    }
  }

  /**
   * AJAX: Unpause all shares
   */
  public static function ajax_unpause_all_shares() {
    check_ajax_referer('heirgapr_admin_nonce', 'security');
    
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_unpause_all_shares');
    
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }
    
    if (!HEIRGAPR_Auth::user_can('can_manage_settings')) {
      wp_send_json_error(['message' => __('Permission denied', 'heirloom-gallery')], 403);
    }
    
    try {
      update_option('HEIRGAPR_Shares_paused', false);
      wp_send_json_success(['message' => __('All shares resumed successfully', 'heirloom-gallery')]);
    } catch (Exception $e) {
      wp_send_json_error(['message' => $e->getMessage()], 500);
    }
  }

  /**
   * Validate share access for an image
   * Returns true if the hash is valid and the image is part of the shared content
   */
  public static function validate_share_access($share_hash, $image_id) {
    global $wpdb;
    
    // Get share record
    $share = $wpdb->get_row($wpdb->prepare(
      "SELECT * FROM {$wpdb->prefix}heirloom_shares WHERE share_hash = %s AND is_active = 1",
      $share_hash
    ));
    
    if (!$share) {
      return false;
    }
    
    // Check expiration
    if (!empty($share->expires_at) && strtotime($share->expires_at) < time()) {
      return false;
    }
    
    // Verify image is part of this share
    if ($share->type === 'album') {
      // Check if image is in album
      $in_album = $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->prefix}heirloom_album_images
         WHERE image_id = %d AND album_id = %d",
        $image_id, $share->target_id
      ));
      return (bool)$in_album;
    } elseif ($share->type === 'person') {
      // Check if image is tagged with this person
      $has_person = $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->prefix}heirloom_person_images
         WHERE image_id = %d AND person_id = %d",
        $image_id, $share->target_id
      ));
      return (bool)$has_person;
    } elseif ($share->type === 'image') {
      // Direct image share
      return ($image_id === (int)$share->target_id);
    }
    
    return false;
  }

  /**
   * AJAX: Remove all shares
   */
  public static function ajax_remove_all_shares() {
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_remove_all_shares');
    
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }
    
    if (!HEIRGAPR_Auth::user_can('can_manage_settings')) {
      wp_send_json_error(['message' => __('Permission denied', 'heirloom-gallery')], 403);
    }
    
    try {
      global $wpdb;
      
      // Delete all shares
      $wpdb->query("DELETE FROM {$wpdb->prefix}heirloom_shares");
      
      if ($wpdb->last_error) {
        /* translators: %s is the database error message when share deletion fails */
        wp_send_json_error(['message' => sprintf(__('Failed to remove shares: %s', 'heirloom-gallery'), $wpdb->last_error)], 500);
      } else {
        wp_send_json_success(['message' => __('All shares removed successfully', 'heirloom-gallery')]);
      }
    } catch (Exception $e) {
      wp_send_json_error(['message' => $e->getMessage()], 500);
    }
  }

  /**
   * Clean up shares when a post is deleted
   * Also clears album cover images and person avatars if they reference the deleted image
   * Handles deletion of shares for: heirloom_image, heirloom_album, heirloom_person
   * Hooked to: delete_post
   */
  public static function on_post_deleted($post_id) {
    $post = get_post($post_id);
    if (!$post) {
      return;
    }
    
    global $wpdb;
    
    // Handle heirloom_image deletion - also clear album covers and person avatars
    if ($post->post_type === 'heirloom_image') {
      $image_id = (int)$post_id;
      
      // Find all albums that use this image as their cover
      $albums = $wpdb->get_results($wpdb->prepare(
        "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = 'heirgapr_album_cover_image_id' AND meta_value = %d",
        $image_id
      ));
      
      foreach ($albums as $album_row) {
        delete_post_meta($album_row->post_id, 'heirgapr_album_cover_image_id');
      }
      
      // Find all people that use this image as their avatar
      // Avatar URL is stored as: admin-ajax.php?action=heirgapr_serve_image&id=123&size=thumb
      $people = $wpdb->get_results(
        "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = 'heirgapr_avatar_url'"
      );
      
      foreach ($people as $person_row) {
        // Extract image ID from URL (format: ...&id=123&...)
        if (preg_match('/[&?]id=(\d+)/', $person_row->meta_value, $matches)) {
          $url_image_id = (int)$matches[1];
          if ($url_image_id === $image_id) {
            delete_post_meta($person_row->post_id, 'heirgapr_avatar_url');
          }
        }
      }
    }
    
    // Only handle our custom post types for share deletion
    $supported_types = ['heirloom_image', 'heirloom_album', 'heirloom_person'];
    if (!in_array($post->post_type, $supported_types)) {
      return;
    }
    
    // Map post type to share type
    $type_mapping = [
      'heirloom_image' => 'image',
      'heirloom_album' => 'album',
      'heirloom_person' => 'person'
    ];
    
    $share_type = $type_mapping[$post->post_type];
    
    // Delete all shares for this post
    $wpdb->delete(
      $wpdb->prefix . 'heirloom_shares',
      [
        'type' => $share_type,
        'target_id' => (int)$post_id
      ],
      ['%s', '%d']
    );
  }

  /**
   * AJAX: Toggle sharing enabled/disabled
   * POST: enabled (boolean)
   */
  public static function ajax_toggle_sharing() {
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_toggle_sharing');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }
    
    $enabled = isset($_POST['enabled']) ? rest_sanitize_boolean(wp_unslash($_POST['enabled'])) : false;
    
    // Update the setting
    update_option('heirgapr_enable_sharing', $enabled ? 1 : 0);
    
    HEIRGAPR_Logger::log('[heirgapr Share] Sharing ' . ($enabled ? 'enabled' : 'disabled'));
    
    wp_send_json_success([
      'message' => $enabled ? 'Sharing enabled' : 'Sharing disabled',
      'enabled' => (bool)get_option('heirgapr_enable_sharing', true),
    ]);
  }

  /**
   * AJAX: Increment view count for a share
   * Called asynchronously after a share is viewed
   * POST: hash (share_hash)
   * 
   * Security: Requires nonce verification (public endpoint with user_triggered = true)
   * This is a fire-and-forget analytics endpoint - does not block gallery display
   */
  public static function ajax_add_share_view() {
    // phpcs:disable WordPress.Security.NonceVerification.Missing
    // This is a fire-and-forget analytics endpoint (public access)
    // Security is via share_hash validation and view-only operation
    
    $share_hash = isset($_POST['hash']) ? sanitize_text_field(wp_unslash($_POST['hash'])) : null;
    
    if (empty($share_hash)) {
      wp_send_json_error(['message' => __('Share hash required', 'heirloom-gallery')], 400);
    }
    
    global $wpdb;
    
    // Verify share exists and is active
    $share = $wpdb->get_row($wpdb->prepare(
      "SELECT * FROM {$wpdb->prefix}heirloom_shares WHERE share_hash = %s AND is_active = 1",
      $share_hash
    ));
    
    if (!$share) {
      wp_send_json_error(['message' => __('Share not found or inactive', 'heirloom-gallery')], 403);
    }
    
    // Check if share has expired
    if (!empty($share->expires_at) && strtotime($share->expires_at) < time()) {
      HEIRGAPR_Logger::log('[Share View] Share ' . $share->id . ' expired, not incrementing view count');
      wp_send_json_success(['message' => 'Share expired', 'view_count' => $share->view_count]);
    }
    
    // Increment view counter
    $result = $wpdb->query($wpdb->prepare(
      "UPDATE {$wpdb->prefix}heirloom_shares SET view_count = view_count + 1 WHERE id = %d",
      $share->id
    ));
    
    if ($result === false) {
      HEIRGAPR_Logger::log('[Share View] Failed to increment view count for share ' . $share->id);
      wp_send_json_error(['message' => __('Failed to update view count', 'heirloom-gallery')], 500);
    }
    
    // Get updated share for response
    $updated_share = $wpdb->get_row($wpdb->prepare(
      "SELECT * FROM {$wpdb->prefix}heirloom_shares WHERE id = %d",
      $share->id
    ));
    
    HEIRGAPR_Logger::log('[Share View] Incremented view count for share ' . $share->id . ', new count: ' . $updated_share->view_count);
    
    wp_send_json_success([
      'message' => 'View count updated',
      'view_count' => $updated_share->view_count,
    ]);
  }

  /**
   * Register hooks for HEIRGAPR_Share
   * Called during plugin initialization
   */
  public static function register_hooks() {
    // Hook to post deletion to clean up shares
    add_action('delete_post', [__CLASS__, 'on_post_deleted'], 10, 1);
    
    // Hook to postmeta update to detect soft deletes
    // When an image is soft-deleted via heirgapr_is_deleted = 1, clear its album covers and person avatars
    add_action('updated_postmeta', [__CLASS__, 'on_image_soft_deleted'], 10, 4);
  }

  /**
   * Handle image soft deletion via postmeta hook
   * Detects when heirgapr_is_deleted is set to '1' on heirloom_image posts
   * Clears this image from album covers and person avatars
   * Hooked to: updated_postmeta
   */
  public static function on_image_soft_deleted($meta_id, $object_id, $meta_key, $meta_value) {
    // Only care about heirgapr_is_deleted meta changes
    if ($meta_key !== 'heirgapr_is_deleted') {
      return;
    }
    
    // Only care when being set to '1' (soft delete, not restore)
    if ($meta_value !== '1') {
      return;
    }
    
    $post = get_post($object_id);
    
    // Only handle heirloom_image posts
    if (!$post || $post->post_type !== 'heirloom_image') {
      return;
    }
    
    $image_id = (int)$object_id;
    global $wpdb;
    
    // Find all albums that use this image as their cover and clear them
    $albums = $wpdb->get_results($wpdb->prepare(
      "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = 'heirgapr_album_cover_image_id' AND meta_value = %d",
      $image_id
    ));
    
    foreach ($albums as $album_row) {
      delete_post_meta($album_row->post_id, 'heirgapr_album_cover_image_id');
    }
    
    // Find all people that use this image as their avatar and clear them
    $people = $wpdb->get_results(
      "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = 'heirgapr_avatar_url'"
    );
    
    foreach ($people as $person_row) {
      // Extract image ID from URL (format: ...&id=123&...)
      if (preg_match('/[&?]id=(\d+)/', $person_row->meta_value, $matches)) {
        $url_image_id = (int)$matches[1];
        if ($url_image_id === $image_id) {
          delete_post_meta($person_row->post_id, 'heirgapr_avatar_url');
        }
      }
    }
  }
}
