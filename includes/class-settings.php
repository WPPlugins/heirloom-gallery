<?php
/**
 * Settings Class
 * Manages plugin configuration, defaults, and settings persistence
 * 
 * Handles:
 * - AJAX settings retrieval and updates
 * - Setting defaults and validation
 * - Configuration persistence to WordPress options table
 * 
 * @package Heirloom
 * @since 1.0.0
 */

if (!defined('ABSPATH')) exit;

class HEIRGAPR_Settings {
  
  /**
   * Get default settings configuration
   * 
   * Returns all plugin settings with their default values,
   * types, and validation rules
   * 
   * @return array Settings configuration array
   */
  private static function get_defaults() {
    return [
      HEIRGAPR_Core::OPT_ENABLE_FULL_DATES => false,
      HEIRGAPR_Core::OPT_EXIF_AUTO_POPULATE => true,
      HEIRGAPR_Core::OPT_MAX_FILE_SIZE => 'server',
      'heirgapr_images_per_load' => 60,
      'heirgapr_analytics_items_per_load' => 25,
      'HEIRGAPR_Gallery_visibility' => 'private'
    ];
  }

  /**
   * AJAX: Get appearance settings only
   * 
   * Retrieves appearance settings for frontend gallery rendering
   * Called by gallery.js to load display preferences
   * 
   * @return void Outputs JSON response
   */
  public static function ajax_get_appearance_settings() {
    HEIRGAPR_Auth::verify_ajax_request('heirgapr_get_appearance_settings');
    
    $empty_field_display = get_option('heirgapr_empty_field_display', 'show_dash');
    $field_hint_layout = get_option('heirgapr_field_hint_layout', 'tooltip');
    $show_breadcrumbs = get_option('heirgapr_show_breadcrumbs', true);
    $show_gallery_filters = get_option('heirgapr_show_gallery_filters', true);
    $show_gallery_footer = get_option('heirgapr_show_gallery_footer', true);
    $show_heirloom_credit = get_option('heirgapr_show_heirloom_credit', true);
    $gallery_sort_order = get_option('heirgapr_gallery_sort_order', 'photo_desc');
    
    $response = [
      'empty_field_display' => $empty_field_display,
      'field_hint_layout' => $field_hint_layout,
      'show_breadcrumbs' => (bool)$show_breadcrumbs,
      'show_gallery_filters' => (bool)$show_gallery_filters,
      'show_gallery_footer' => (bool)$show_gallery_footer,
      'show_heirloom_credit' => (bool)$show_heirloom_credit,
      'gallery_sort_order' => $gallery_sort_order,
    ];
    
    wp_send_json_success($response);
  }

  /**
   * AJAX: Get current settings
   * 
   * Retrieves all plugin settings for display in dashboard
   * Includes feature toggles, file size limits, pagination settings
   * 
   * @return void Outputs JSON response
   */
  public static function ajax_get_settings() {
    try {
      HEIRGAPR_Auth::verify_ajax_request('heirgapr_get_settings');
      
      $enable_full_dates = get_option(HEIRGAPR_Core::OPT_ENABLE_FULL_DATES, false);
      $exif_auto_populate = get_option(HEIRGAPR_Core::OPT_EXIF_AUTO_POPULATE, true);
      $enable_image_recovery = get_option(HEIRGAPR_Core::OPT_ENABLE_IMAGE_RECOVERY, true);
      $enable_sharing = get_option('heirgapr_enable_sharing', HEIRGAPR_Dashboard::get_setting_default('enable_sharing'));
      $max_file_size = get_option(HEIRGAPR_Core::OPT_MAX_FILE_SIZE, 'server');
      $images_per_load = get_option('heirgapr_images_per_load', 60);
      $analytics_items_per_load = get_option('heirgapr_analytics_items_per_load', 25);
      $gallery_visibility = get_option('HEIRGAPR_Gallery_visibility', 'private');
      $share_expiration_days = get_option('HEIRGAPR_Share_expiration_days', 30);
      
      // Get appearance settings
      $empty_field_display = get_option('heirgapr_empty_field_display', 'show_dash');
      $field_hint_layout = get_option('heirgapr_field_hint_layout', 'tooltip');
      $show_breadcrumbs = get_option('heirgapr_show_breadcrumbs', true);
      $show_gallery_filters = get_option('heirgapr_show_gallery_filters', true);
      $show_gallery_footer = get_option('heirgapr_show_gallery_footer', true);
      $show_heirloom_credit = get_option('heirgapr_show_heirloom_credit', true);
      $gallery_sort_order = get_option('heirgapr_gallery_sort_order', 'post_date_desc');
      
      // Privacy/Login settings
      $redirect_users_on_login = get_option('heirgapr_redirect_users_on_login', true);
      
      // Get gallery and dashboard page IDs and URLs
      $gallery_page_id = get_option('HEIRGAPR_Gallery_page_id', '');
      $gallery_page_url = $gallery_page_id ? get_page_link((int)$gallery_page_id) : '';
      
      $dashboard_page_id = get_option('HEIRGAPR_Gallery_dashboard_page_id', '');
      $dashboard_page_url = $dashboard_page_id ? get_page_link((int)$dashboard_page_id) : '';
      
      $response = [
        'enable_full_dates' => (bool)$enable_full_dates,
        'exif_auto_populate' => (bool)$exif_auto_populate,
        'enable_image_recovery' => (bool)$enable_image_recovery,
        'enable_sharing' => (bool)$enable_sharing,
        'max_file_size' => (string)$max_file_size,
        'server_file_size_limit' => HEIRGAPR_Core::get_server_file_size_limit(),
        'images_per_load' => (string)$images_per_load,
        'analytics_items_per_load' => (string)$analytics_items_per_load,
        'gallery_visibility' => $gallery_visibility,
        'share_expiration_days' => (string)$share_expiration_days,
        'empty_field_display' => $empty_field_display,
        'field_hint_layout' => $field_hint_layout,
        'show_breadcrumbs' => (bool)$show_breadcrumbs,
        'show_gallery_filters' => (bool)$show_gallery_filters,
        'show_gallery_footer' => (bool)$show_gallery_footer,
        'show_heirloom_credit' => (bool)$show_heirloom_credit,
        'gallery_sort_order' => $gallery_sort_order,
        'redirect_users_on_login' => (bool)$redirect_users_on_login,
        'gallery_page_id' => (int)$gallery_page_id,
        'gallery_page_url' => $gallery_page_url,
        'gallery_has_shortcode' => self::has_shortcode_in_page($gallery_page_id, 'HEIRGAPR_Gallery'),
        'dashboard_page_id' => (int)$dashboard_page_id,
        'dashboard_page_url' => $dashboard_page_url,
        'dashboard_has_shortcode' => self::has_shortcode_in_page($dashboard_page_id, 'HEIRGAPR_Dashboard')
      ];
      
      wp_send_json_success($response);
    } catch (Throwable $e) {
      HEIRGAPR_Logger::error('[HEIRGAPR_Settings::ajax_get_settings] Error: ' . $e->getMessage() . ' | File: ' . $e->getFile() . ' | Line: ' . $e->getLine());
      wp_send_json_error(['message' => __('Failed to load settings', 'heirloom-gallery')], 500);
    }
  }

  /**
   * AJAX: Update plugin settings
   * 
   * Validates and persists user setting changes
   * Includes validation for ranges, enums, and data types
   * 
   * Settings updated:
   * - enable_full_dates: Whether to show full date/time for photos
   * - exif_auto_populate: Auto-extract EXIF on file import

   * - max_file_size: Max file upload size (1-1000 MB)
   * - images_per_load: Pagination size (30, 60, 100, 150, 200)
   * - gallery_visibility: Private or public gallery access
   * 
   * @return void Outputs JSON response with updated settings
   */
  public static function ajax_update_settings() {
    check_ajax_referer('heirgapr_admin_nonce', 'security');
    
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_update_settings');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }

    $enable_full_dates = isset($_POST['enable_full_dates']) ? rest_sanitize_boolean(wp_unslash($_POST['enable_full_dates'])) : false;
    $exif_auto_populate = isset($_POST['exif_auto_populate']) ? rest_sanitize_boolean(wp_unslash($_POST['exif_auto_populate'])) : true;
    $enable_image_recovery = array_key_exists('enable_image_recovery', $_POST) ? rest_sanitize_boolean(wp_unslash($_POST['enable_image_recovery'])) : true;
    $enable_sharing = array_key_exists('enable_sharing', $_POST) ? rest_sanitize_boolean(wp_unslash($_POST['enable_sharing'])) : HEIRGAPR_Dashboard::get_setting_default('enable_sharing');
    
    $max_file_size = isset($_POST['max_file_size']) ? sanitize_text_field(wp_unslash($_POST['max_file_size'])) : 'server';
    $images_per_load = isset($_POST['images_per_load']) ? sanitize_text_field(wp_unslash($_POST['images_per_load'])) : '60';
    $analytics_items_per_load = isset($_POST['analytics_items_per_load']) ? sanitize_text_field(wp_unslash($_POST['analytics_items_per_load'])) : '25';
    $gallery_visibility = isset($_POST['gallery_visibility']) ? sanitize_key(wp_unslash($_POST['gallery_visibility'])) : 'private';
    $share_expiration_days = isset($_POST['share_expiration_days']) ? intval(wp_unslash($_POST['share_expiration_days'])) : 30;
    $force_override = isset($_POST['force_override']) ? rest_sanitize_boolean(wp_unslash($_POST['force_override'])) : false;
    
    // Appearance settings - FormData sends as strings, so check for '1' or 'true'
    // Preserve existing values when not submitted (for partial updates like visibility toggle)
    $empty_field_display = isset($_POST['empty_field_display']) ? sanitize_text_field(wp_unslash($_POST['empty_field_display'])) : get_option('heirgapr_empty_field_display', 'show_dash');
    $field_hint_layout = isset($_POST['field_hint_layout']) ? sanitize_text_field(wp_unslash($_POST['field_hint_layout'])) : get_option('heirgapr_field_hint_layout', 'tooltip');
    $show_breadcrumbs_raw = isset($_POST['show_breadcrumbs']) ? sanitize_text_field(wp_unslash($_POST['show_breadcrumbs'])) : '';
    $show_breadcrumbs = $show_breadcrumbs_raw !== '' ? ($show_breadcrumbs_raw === '1' || $show_breadcrumbs_raw === 'true') : (bool)get_option('heirgapr_show_breadcrumbs', true);
    $show_gallery_filters_raw = isset($_POST['show_gallery_filters']) ? sanitize_text_field(wp_unslash($_POST['show_gallery_filters'])) : '';
    $show_gallery_filters = $show_gallery_filters_raw !== '' ? ($show_gallery_filters_raw === '1' || $show_gallery_filters_raw === 'true') : (bool)get_option('heirgapr_show_gallery_filters', true);
    $show_gallery_footer_raw = isset($_POST['show_gallery_footer']) ? sanitize_text_field(wp_unslash($_POST['show_gallery_footer'])) : '';
    $show_gallery_footer = $show_gallery_footer_raw !== '' ? ($show_gallery_footer_raw === '1' || $show_gallery_footer_raw === 'true') : (bool)get_option('heirgapr_show_gallery_footer', true);
    $show_heirloom_credit_raw = isset($_POST['show_heirloom_credit']) ? sanitize_text_field(wp_unslash($_POST['show_heirloom_credit'])) : '';
    $show_heirloom_credit = $show_heirloom_credit_raw !== '' ? ($show_heirloom_credit_raw === '1' || $show_heirloom_credit_raw === 'true') : (bool)get_option('heirgapr_show_heirloom_credit', true);
    $gallery_sort_order = isset($_POST['gallery_sort_order']) ? sanitize_text_field(wp_unslash($_POST['gallery_sort_order'])) : get_option('heirgapr_gallery_sort_order', 'post_date_desc');
    $redirect_users_on_login_raw = isset($_POST['redirect_users_on_login']) ? sanitize_text_field(wp_unslash($_POST['redirect_users_on_login'])) : '';
    $redirect_users_on_login = $redirect_users_on_login_raw !== '' ? ($redirect_users_on_login_raw === '1' || $redirect_users_on_login_raw === 'true') : (bool)get_option('heirgapr_redirect_users_on_login', true);
    
    // Validate visibility option
    if (!in_array($gallery_visibility, ['private', 'public'], true)) {
      $gallery_visibility = 'private';
    }
    
    // Validate max_file_size (either 'server' or numeric 1-1000 MB)
    if ($max_file_size !== 'server' && (!is_numeric($max_file_size) || (int)$max_file_size < 1 || (int)$max_file_size > 1000)) {
      $max_file_size = 'server';
    }
    
    // Validate images_per_load (must be one of: 30, 60, 100, 150, 200)
    $valid_per_load = [30, 60, 100, 150, 200];
    if (!in_array((int)$images_per_load, $valid_per_load, true)) {
      $images_per_load = '60';
    }
    
    // Validate analytics_items_per_load (must be one of: 5, 10, 25, 50, 100)
    $valid_analytics_per_load = [5, 10, 25, 50, 100];
    if (!in_array((int)$analytics_items_per_load, $valid_analytics_per_load, true)) {
      $analytics_items_per_load = '25';
    }
    
    // Validate share_expiration_days (must be one of: 7, 14, 30, 60, 90)
    $valid_expiration_days = [7, 14, 30, 60, 90];
    if (!in_array($share_expiration_days, $valid_expiration_days, true)) {
      $share_expiration_days = 30;
    }
    
    // Validate appearance settings
    if (!in_array($empty_field_display, ['show_dash', 'hide'], true)) {
      $empty_field_display = 'show_dash';
    }
    if (!in_array($field_hint_layout, ['tooltip', 'below', 'none'], true)) {
      $field_hint_layout = 'tooltip';
    }
    $show_breadcrumbs = (bool)$show_breadcrumbs;
    $show_gallery_filters = (bool)$show_gallery_filters;
    $show_gallery_footer = (bool)$show_gallery_footer;
    $show_heirloom_credit = (bool)$show_heirloom_credit;
    
    // UX Rule: If gallery filters are hidden, breadcrumbs don't make sense (no filters to show in breadcrumb)
    if (!$show_gallery_filters && $show_breadcrumbs) {
      HEIRGAPR_Logger::log('[heirgapr Settings] Auto-disabling breadcrumbs because gallery filters are disabled');
      $show_breadcrumbs = false;
    }
    
    // UX Rule: If gallery footer is hidden, heirloom credit can't be displayed (it lives in footer)
    if (!$show_gallery_footer && $show_heirloom_credit) {
      HEIRGAPR_Logger::log('[heirgapr Settings] Auto-disabling heirloom credit because gallery footer is disabled');
      $show_heirloom_credit = false;
    }
    
    $allowed_sort_orders = ['post_date_desc', 'post_date_asc', 'photo_date_desc', 'photo_date_asc', 'views_desc'];
    if (!in_array($gallery_sort_order, $allowed_sort_orders, true)) {
      $gallery_sort_order = 'post_date_desc';
    }
    

    
    // Persist all settings to database
    update_option(HEIRGAPR_Core::OPT_ENABLE_FULL_DATES, (int)$enable_full_dates);
    update_option(HEIRGAPR_Core::OPT_EXIF_AUTO_POPULATE, (int)$exif_auto_populate);
    update_option(HEIRGAPR_Core::OPT_ENABLE_IMAGE_RECOVERY, (int)$enable_image_recovery);
    update_option('heirgapr_enable_sharing', (int)$enable_sharing);
    update_option(HEIRGAPR_Core::OPT_MAX_FILE_SIZE, $max_file_size);
    update_option('heirgapr_images_per_load', (int)$images_per_load);
    update_option('heirgapr_analytics_items_per_load', (int)$analytics_items_per_load);
    update_option('HEIRGAPR_Gallery_visibility', $gallery_visibility);
    update_option('HEIRGAPR_Share_expiration_days', $share_expiration_days);
    
    // Appearance settings
    update_option('heirgapr_empty_field_display', $empty_field_display);
    update_option('heirgapr_field_hint_layout', $field_hint_layout);
    update_option('heirgapr_show_breadcrumbs', (int)$show_breadcrumbs);
    update_option('heirgapr_show_gallery_filters', (int)$show_gallery_filters);
    update_option('heirgapr_show_gallery_footer', (int)$show_gallery_footer);
    update_option('heirgapr_show_heirloom_credit', (int)$show_heirloom_credit);
    update_option('heirgapr_gallery_sort_order', $gallery_sort_order);
    
    // Privacy/Login settings
    update_option('heirgapr_redirect_users_on_login', (int)$redirect_users_on_login);
    
    // Get page URLs for frontend response
    $gallery_page_url = !empty($gallery_page_id) ? get_permalink($gallery_page_id) : '';
    $dashboard_page_url = !empty($dashboard_page_id) ? get_permalink($dashboard_page_id) : '';
    
    // Prepare response
    $response = [
      'message' => 'Settings updated successfully',
      'enable_full_dates' => $enable_full_dates,
      'exif_auto_populate' => $exif_auto_populate,
      'enable_image_recovery' => $enable_image_recovery,
      'enable_sharing' => $enable_sharing,
      'max_file_size' => (string)$max_file_size,
      'images_per_load' => (string)$images_per_load,
      'analytics_items_per_load' => (string)$analytics_items_per_load,
      'gallery_visibility' => $gallery_visibility,
      'share_expiration_days' => (string)$share_expiration_days,
      'empty_field_display' => $empty_field_display,
      'field_hint_layout' => $field_hint_layout,
      'show_breadcrumbs' => (bool)$show_breadcrumbs,
      'show_gallery_filters' => (bool)$show_gallery_filters,
      'show_gallery_footer' => (bool)$show_gallery_footer,
      'show_heirloom_credit' => (bool)$show_heirloom_credit,
      'gallery_sort_order' => $gallery_sort_order,
      'redirect_users_on_login' => (bool)$redirect_users_on_login
    ];
    

    
    wp_send_json_success($response);
  }

  /**
   * Get a single setting value with default fallback
   * 
   * @param string $option_name Option key from get_option()
   * @param mixed $default Default value if not set
   * @return mixed Setting value or default
   */
  public static function get($option_name, $default = null) {
    if ($default === null) {
      $defaults = self::get_defaults();
      $default = $defaults[$option_name] ?? null;
    }
    return get_option($option_name, $default);
  }

  /**
   * Update a single setting value
   * 
   * @param string $option_name Option key
   * @param mixed $value New value to store
   * @return bool True if updated, false otherwise
   */
  public static function set($option_name, $value) {
    return update_option($option_name, $value);
  }

  /**
   * Check if a shortcode exists in page content
   * 
   * @param int $page_id Page ID to check
   * @param string $shortcode Shortcode tag (e.g., 'HEIRGAPR_Gallery')
   * @return bool True if shortcode exists in page content
   */
  public static function has_shortcode_in_page($page_id, $shortcode) {
    if (!$page_id) {
      return false;
    }
    
    $page = get_post($page_id);
    if (!$page || $page->post_type !== 'page') {
      return false;
    }
    
    return has_shortcode($page->post_content, $shortcode);
  }

  /**
   * Add a shortcode to page content
   * 
   * @param int $page_id Page ID to update
   * @param string $shortcode Shortcode to add (e.g., '[HEIRGAPR_Gallery]')
   * @return bool True if successful
   */
  public static function add_shortcode_to_page($page_id, $shortcode) {
    if (!$page_id) {
      return false;
    }
    
    $page = get_post($page_id);
    if (!$page || $page->post_type !== 'page') {
      return false;
    }
    
    // If shortcode already exists, don't add again
    if (has_shortcode($page->post_content, $shortcode)) {
      return true;
    }
    
    // Add shortcode to page content
    $new_content = $page->post_content . "\n" . $shortcode;
    
    $result = wp_update_post([
      'ID' => $page_id,
      'post_content' => $new_content
    ], true);
    
    if (is_wp_error($result)) {
      return false;
    }
    
    return true;
  }

  /**
   * Remove a shortcode from page content
   * 
   * @param int $page_id Page ID to update
   * @param string $shortcode Shortcode to remove (e.g., 'HEIRGAPR_Gallery')
   * @return bool True if successful
   */
  public static function remove_shortcode_from_page($page_id, $shortcode) {
    if (!$page_id) {
      return false;
    }
    
    $page = get_post($page_id);
    if (!$page || $page->post_type !== 'page') {
      return false;
    }
    
    // Remove all instances of the shortcode
    $new_content = $page->post_content;
    $new_content = preg_replace('/\[' . preg_quote($shortcode, '/') . '\]/g', '', $new_content);
    $new_content = trim($new_content);
    
    $result = wp_update_post([
      'ID' => $page_id,
      'post_content' => $new_content
    ], true);
    
    if (is_wp_error($result)) {
      return false;
    }
    
    return true;
  }

  /**
   * AJAX: Get WordPress Pages
   * 
   * Retrieves list of published pages for dropdown selection
   * Used when configuring the gallery page URL setting
   * 
   * @return void Outputs JSON response with pages or empty array
   */
  public static function ajax_get_pages() {
    HEIRGAPR_Auth::verify_ajax_request('heirgapr_get_pages');
    
    $pages = get_pages([
      'post_status' => 'publish',
      'posts_per_page' => -1,
      'orderby' => 'title',
      'order' => 'ASC'
    ]);
    
    $page_options = [];
    if (!empty($pages)) {
      foreach ($pages as $page) {
        $page_options[] = [
          'id' => $page->ID,
          'title' => $page->post_title,
          'url' => get_page_link($page->ID),
          'slug' => $page->post_name
        ];
      }
    }
    wp_send_json_success([
      'pages' => $page_options,
      'count' => count($page_options)
    ]);
  }

  /**
   * Initialize plugin settings to defaults on first activation
   * 
   * Called from HEIRGAPR_Core::activate()
   * Sets up all option defaults if they don't exist
   * 
   * @return void
   */
  public static function initialize_defaults() {
    $defaults = self::get_defaults();
    foreach ($defaults as $key => $value) {
      if (get_option($key) === false) {
        add_option($key, $value);
      }
    }
  }
}
