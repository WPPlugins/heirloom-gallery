<?php
/**
 * Plugin Name: Heirloom Gallery – Private Media Archive
 * Plugin URI: https://wpheirloom.com/gallery/
 * Description: A self-hosted photo archive for preserving and organizing images with intelligent date detection, custom metadata, tagging, and albums. Share with granular access control—your data, your server, your rules.
 * Version: 1.0.0
 * Author: Adam Sisco
 * Author URI: https://adamsisco.com/
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: heirloom-gallery
 * Domain Path: /languages
 * Requires PHP: 7.4
 * Requires at least: 5.8
 */

if (!defined('ABSPATH')) exit;

// Define debug mode (enable by setting define('HEIRLOOM_GALLERY_DEBUG', true); in wp-config.php)
if (!defined('HEIRLOOM_GALLERY_DEBUG')) {
    define('HEIRLOOM_GALLERY_DEBUG', false);
}

// Checkout now handled by front-end modal system - no early redirect needed

// Define testing mode (set to false for production)
if (!defined('HEIRLOOM_TESTING_MODE')) {
  define('HEIRLOOM_TESTING_MODE', false);
}

// Define validation limits as global constants
if (!defined('heirgapr_MAX_NAME_LENGTH')) {
  define('heirgapr_MAX_NAME_LENGTH', 32);
}

// Define plugin paths and URLs
if (!defined('HEIRLOOM_PLUGIN_FILE')) {
  define('HEIRLOOM_PLUGIN_FILE', __FILE__);
}
if (!defined('heirgapr_PLUGIN_DIR')) {
  define('heirgapr_PLUGIN_DIR', plugin_dir_path(__FILE__));
}
if (!defined('heirgapr_PLUGIN_URL')) {
  define('heirgapr_PLUGIN_URL', plugin_dir_url(__FILE__));
}
if (!defined('HEIRGAPR_PLUGIN_DIR')) {
  define('HEIRGAPR_PLUGIN_DIR', plugin_dir_path(__FILE__));
}
if (!defined('HEIRGAPR_PLUGIN_URL')) {
  define('HEIRGAPR_PLUGIN_URL', plugin_dir_url(__FILE__));
}

// Load HEIRGAPR_Logger first so we can use it in error handlers
require_once plugin_dir_path(__FILE__) . 'includes/class-logger.php';

// Guard: Use global flag to prevent multiple bootstrap executions
global $heirgapr_bootstrap_done;
if (!empty($heirgapr_bootstrap_done)) {
  return;
}
$heirgapr_bootstrap_done = true;

// Debug logging helper: respects HEIRLOOM_GALLERY_DEBUG flag (class-ajax.php + others use this)
if (!function_exists('heirloom_debug_log')) {
  function heirloom_debug_log($message) {
    if (defined('HEIRLOOM_GALLERY_DEBUG') && HEIRLOOM_GALLERY_DEBUG && class_exists('HEIRGAPR_Logger')) {
      HEIRGAPR_Logger::debug($message);
    }
  }
}

$classes_to_load = [
  'includes/class-database-init.php' => 'HEIRGAPR_Database_Init',
  'includes/class-core.php' => 'HEIRGAPR_Core',
  'includes/class-auth.php' => 'HEIRGAPR_Auth',
  'includes/class-database.php' => 'HEIRGAPR_Database',
  'includes/class-addons.php' => 'HEIRGAPR_Addons',
  'includes/class-admin.php' => 'HEIRGAPR_Admin',
  'includes/class-ajax.php' => 'HEIRGAPR_AJAX',
  'includes/class-files.php' => 'HEIRGAPR_Files',
  'includes/class-gallery.php' => 'HEIRGAPR_Gallery',
  'includes/class-footer.php' => 'HEIRGAPR_Footer',
  'includes/class-dashboard.php' => 'HEIRGAPR_Dashboard',
  'includes/class-settings.php' => 'HEIRGAPR_Settings',
  'includes/class-utils.php' => 'HEIRGAPR_Utils',
  'includes/class-export.php' => 'HEIRGAPR_Export',
  'includes/class-share.php' => 'HEIRGAPR_Share',
  'includes/class-analytics.php' => 'HEIRGAPR_Analytics',
];

// Load each class with detailed error handling
foreach ($classes_to_load as $path => $class_name) {
  $full_path = plugin_dir_path(__FILE__) . $path;
  
  if (!file_exists($full_path)) {
    error_log('[HEIRLOOM-GALLERY] Class file not found: ' . $path);
    continue;
  }
  
  try {
    require_once $full_path;
  } catch (ParseError $e) {
    error_log('[HEIRLOOM-GALLERY] PARSE ERROR in ' . $path . ': ' . $e->getMessage() . ' at line ' . $e->getLine());
    continue;
  } catch (Throwable $e) {
    error_log('[HEIRLOOM-GALLERY] ERROR loading ' . $path . ': ' . $e->getMessage());
    continue;
  }
  
  if (!class_exists($class_name)) {
    error_log('[HEIRLOOM-GALLERY] Class not defined after loading ' . $path . ' - expected class: ' . $class_name);
  }
}

// Shortcodes - register on plugins_loaded after classes are guaranteed loaded
add_action('plugins_loaded', function() {
  try {
    if (class_exists('HEIRGAPR_Gallery')) {
      // Register both versions for compatibility
      add_shortcode('HEIRGAPR_Gallery', ['HEIRGAPR_Gallery', 'shortcode_gallery']);
      add_shortcode('heirgapr_gallery', ['HEIRGAPR_Gallery', 'shortcode_gallery']);
    }
    if (class_exists('HEIRGAPR_Dashboard')) {
      // Register both versions for compatibility
      add_shortcode('HEIRGAPR_Dashboard', ['HEIRGAPR_Dashboard', 'sc_admin_dashboard']);
      add_shortcode('heirgapr_dashboard', ['HEIRGAPR_Dashboard', 'sc_admin_dashboard']);
    }
  } catch (Throwable $e) {
    error_log('[HEIRLOOM-GALLERY] Failed to register shortcodes: ' . $e->getMessage());
    if (class_exists('HEIRGAPR_Logger')) {
      HEIRGAPR_Logger::error('[HEIRLOOM-GALLERY] Failed to register shortcodes: ' . $e->getMessage());
    }
  }
}, 20); // Priority 20: AFTER HEIRGAPR_Core::init() at priority 0 (lower = runs first)

// Enqueue dashboard CSS/JS on frontend - must happen on wp_enqueue_scripts hook
add_action('wp_enqueue_scripts', function() {
  try {
    if (class_exists('HEIRGAPR_Dashboard')) {
      HEIRGAPR_Dashboard::enqueue_dashboard_assets();
    }
  } catch (Throwable $e) {
    error_log('[HEIRLOOM-GALLERY] Failed to enqueue dashboard assets: ' . $e->getMessage());
    if (class_exists('HEIRGAPR_Logger')) {
      HEIRGAPR_Logger::error('[HEIRLOOM-GALLERY] Failed to enqueue dashboard assets: ' . $e->getMessage());
    }
  }
});

// Plugin activation hook - create database tables
register_activation_hook(__FILE__, function() {
  // Verify class exists before doing anything
  if (!class_exists('HEIRGAPR_Core')) {
    // Log to error_log, don't output anything
    error_log('[HEIRLOOM-GALLERY] CRITICAL: HEIRGAPR_Core class not found during plugin activation');
    return; // Silently fail - WordPress will show activation error if needed
  }
  
  // Verify required methods exist
  if (!method_exists('HEIRGAPR_Core', 'activate')) {
    error_log('[HEIRLOOM-GALLERY] CRITICAL: HEIRGAPR_Core::activate method not found');
    return;
  }
  
  if (!method_exists('HEIRGAPR_Core', 'silently_setup_directories')) {
    error_log('[HEIRLOOM-GALLERY] CRITICAL: HEIRGAPR_Core::silently_setup_directories method not found');
    return;
  }
  
  if (!method_exists('HEIRGAPR_Core', 'silently_create_pages')) {
    error_log('[HEIRLOOM-GALLERY] CRITICAL: HEIRGAPR_Core::silently_create_pages method not found');
    return;
  }
  
  try {
    // Step 1: Create database tables and initialize
    HEIRGAPR_Core::activate();
    
    // Step 2: Silently set up directories and pages
    HEIRGAPR_Core::silently_setup_directories();
    HEIRGAPR_Core::silently_create_pages();
    
    // Step 3: Set gallery to private by default (access control is in Settings)
    if (!get_option('HEIRGAPR_Gallery_visibility')) {
      update_option('HEIRGAPR_Gallery_visibility', 'private');
    }
    
    // Step 4: Register rewrite rules BEFORE flushing (init hook runs before flush)
    if (method_exists('HEIRGAPR_Core', 'rewrite')) {
      HEIRGAPR_Core::rewrite();
    }
    
    // Step 5: Flush rewrite rules to enable /media/view/ endpoint
    flush_rewrite_rules();
    
    // Log successful activation
    if (class_exists('HEIRGAPR_Logger')) {
      HEIRGAPR_Logger::log('[HEIRLOOM-GALLERY] Plugin activated successfully');
    }
  } catch (Throwable $e) {
    // Log the error but don't output anything (would break activation)
    error_log('[HEIRLOOM-GALLERY] Activation error: ' . $e->getMessage() . ' ' . $e->getFile() . ':' . $e->getLine());
    if (class_exists('HEIRGAPR_Logger')) {
      HEIRGAPR_Logger::log('[HEIRLOOM-GALLERY] Activation error: ' . $e->getMessage());
    }
    // Don't call wp_die() - it outputs and breaks things. Just silently fail.
    // WordPress will handle the error appropriately.
    return;
  }
});

// Plugin uninstall hook - cleanup all plugin data
register_uninstall_hook(__FILE__, 'heirgapr_plugin_uninstall');

if (!function_exists('heirgapr_plugin_uninstall')) {
  function heirgapr_plugin_uninstall() {
    global $wpdb;

    // Security: Only uninstall if current user can manage plugins
    if (!current_user_can('manage_plugins')) {
      return;
    }

    // === DELETE CUSTOM TABLES ===
    $tables_to_delete = [
      'heirloom_custom_metadata_fields',
      'heirloom_custom_metadata_options',
      'heirloom_image_analytics',
      'heirloom_album_analytics',
      'heirloom_user_analytics',
      'heirloom_image_likes',
      'heirloom_image_comments',
      'heirloom_image_views',
      'heirloom_access_requests',
      'heirgapr_access_requests', // Legacy table name
    ];

    foreach ($tables_to_delete as $table_name) {
      $full_table_name = $wpdb->prefix . $table_name;
      $wpdb->query("DROP TABLE IF EXISTS `$full_table_name`");
    }

    // === DELETE OPTIONS ===
    $options_to_delete = [
      'heirgapr_enable_full_dates',
      'heirgapr_exif_auto_populate',
      'heirgapr_enable_image_recovery',
      'heirgapr_approval_workflow_enabled',
      'heirgapr_audit_log_enabled',
      'heirgapr_max_file_size',
      'heirgapr_images_per_load',
      'heirgapr_analytics_items_per_load',
      'HEIRGAPR_Gallery_visibility',
      'heirgapr_empty_field_display',
      'heirgapr_show_breadcrumbs',
      'heirgapr_show_gallery_filters',
      'heirgapr_gallery_sort_order',
      'HEIRGAPR_Gallery_slider_position',
      'heirgapr_setup_wizard_config',
      'heirloom_setup_wizard_completed',
    ];

    foreach ($options_to_delete as $option_name) {
      delete_option($option_name);
    }

    // === DELETE TRANSIENTS ===
    $wpdb->query(
      "DELETE FROM `{$wpdb->options}` 
       WHERE `option_name` LIKE '%heirgapr_%' 
       AND `option_name` LIKE '%transient%'"
    );

    $wpdb->query(
      "DELETE FROM `{$wpdb->options}` 
       WHERE `option_name` LIKE '%heirloom_%' 
       AND `option_name` LIKE '%transient%'"
    );

    delete_transient('heirgapr_setup_wizard_needed');
    delete_transient('heirgapr_wizard_redirect');

    $wpdb->query(
      "DELETE FROM `{$wpdb->options}` 
       WHERE `option_name` LIKE '_transient_heirgapr_public_share_data_%'"
    );
    $wpdb->query(
      "DELETE FROM `{$wpdb->options}` 
       WHERE `option_name` LIKE '_transient_timeout_heirgapr_public_share_data_%'"
    );

    // === DELETE USER META ===
    $wpdb->query(
      "DELETE FROM `{$wpdb->usermeta}` 
       WHERE `meta_key` = 'heirgapr_wizard_dismissed'"
    );
  }
}

// Add catch-all logging for ALL AJAX requests
add_action('wp_ajax_nopriv_', function() {
  $action = isset($_REQUEST['action']) ? sanitize_text_field(wp_unslash($_REQUEST['action'])) : 'unknown';
}, 0);

add_action('wp_ajax_', function() {
  $action = isset($_REQUEST['action']) ? sanitize_text_field(wp_unslash($_REQUEST['action'])) : 'unknown';
}, 0);

add_action('plugins_loaded', function() {
  // Register AJAX handlers based on HEIRGAPR_Core::AJAX_HANDLERS constant
  // This runs after all classes are loaded
  if (!class_exists('HEIRGAPR_Core')) {
    HEIRGAPR_Logger::error('[HEIRLOOM-GALLERY] HEIRGAPR_Core class not found during plugins_loaded');
    return;
  }
  
  if (HEIRLOOM_GALLERY_DEBUG) {
    HEIRGAPR_Logger::debug('[AJAX Registration] STARTING - HEIRGAPR_AJAX exists: ' . (class_exists('HEIRGAPR_AJAX') ? 'yes' : 'no'));
  }
  
  $ajax_handlers = HEIRGAPR_Core::AJAX_HANDLERS;
  
  $registered_count = 0;
  foreach ($ajax_handlers as $action => $config) {
    try {
      // Convert action name to method name: heirgapr_get_albums -> ajax_get_albums
      $method_name = 'ajax_' . substr($action, 9); // Remove 'heirgapr_' prefix (9 chars) and add 'ajax_'
      
      // Determine which class this handler belongs to
      $class = 'HEIRGAPR_AJAX'; // Default
      
      if ($action === 'heirgapr_get_modal_data') {
        $class = 'HEIRGAPR_Gallery';
      } elseif (in_array($action, ['heirgapr_upload_file', 'heirgapr_extract_exif'])) {
        $class = 'HEIRGAPR_Files';
      } elseif (in_array($action, ['heirgapr_create_share', 'heirgapr_list_shares', 'heirgapr_delete_share', 'heirgapr_reactivate_share', 'heirgapr_check_shares_paused', 'heirgapr_pause_all_shares', 'heirgapr_unpause_all_shares', 'heirgapr_remove_all_shares', 'heirgapr_toggle_sharing', 'heirgapr_get_shared_album', 'heirgapr_serve_shared_image', 'heirgapr_add_share_view'])) {
        $class = 'HEIRGAPR_Share';
      } elseif (in_array($action, ['heirgapr_get_settings', 'heirgapr_update_settings', 'heirgapr_get_pages'])) {
        // Settings endpoints
        $class = 'HEIRGAPR_Settings';
      } elseif (in_array($action, ['heirgapr_like_image', 'heirgapr_unlike_image', 'heirgapr_get_likes', 'heirgapr_create_comment', 'heirgapr_delete_comment', 'heirgapr_update_comment', 'heirgapr_get_comments', 'heirgapr_track_image_view', 'heirgapr_get_analytics', 'heirgapr_refresh_all_analytics', 'heirgapr_get_analytics_by_timeframe', 'heirgapr_get_albums_by_timeframe', 'heirgapr_get_users_by_timeframe', 'heirgapr_get_analytics_summary', 'heirgapr_get_standard_fields_visibility', 'heirgapr_update_standard_fields_visibility', 'heirgapr_update_standard_fields_order', 'heirgapr_reset_standard_fields_visibility'])) {
        // Social interactions, analytics, and standard fields
        $class = 'HEIRGAPR_AJAX';
      }
      // Standard fields handlers stay in heirgapr_AJAX (default class)
      // NOTE: Custom metadata handlers (heirgapr_custom_metadata_*) are registered by the add-on, not here
      
      // Check if public based on config array
      $is_public = is_array($config) && isset($config['public']) && $config['public'];
      
      // Log the 5 target actions
      if (HEIRLOOM_GALLERY_DEBUG && in_array($action, ['heirgapr_get_gallery', 'heirgapr_get_gallery_sort_order', 'heirgapr_get_people', 'heirgapr_get_years', 'heirgapr_get_deleted_count', 'heirgapr_get_collections'])) {
        HEIRGAPR_Logger::debug('[AJAX Registration] Action: ' . $action . ' | Class: ' . $class . ' | Method: ' . $method_name . ' | Public: ' . ($is_public ? 'yes' : 'no'));
      }
      
      // Register the action
      if ($is_public) {
        add_action('wp_ajax_nopriv_' . $action, [$class, $method_name]);
      }
      add_action('wp_ajax_' . $action, [$class, $method_name]);
      $registered_count++;
      
    } catch (Exception $e) {
      if (HEIRLOOM_GALLERY_DEBUG) {
        HEIRGAPR_Logger::debug('[AJAX Registration] ERROR for ' . $action . ': ' . $e->getMessage(), 'error');
      }
    }
  }
  if (HEIRLOOM_GALLERY_DEBUG) {
    HEIRGAPR_Logger::debug('[AJAX Registration] COMPLETE - Registered: ' . $registered_count);
  }
  
  // Register image serving endpoint (public access allowed)
  add_action('wp_ajax_nopriv_heirgapr_serve_image', ['HEIRGAPR_AJAX', 'ajax_serve_image']);
  add_action('wp_ajax_heirgapr_serve_image', ['HEIRGAPR_AJAX', 'ajax_serve_image']);
}, 15); // Run AFTER HEIRGAPR_Core::init() (priority 10)

// Login redirect - register directly here to ensure it runs even if HEIRGAPR_Core::init() crashes
add_action('plugins_loaded', function() {
  try {
    HEIRGAPR_Core::init();
  } catch (Throwable $e) {
    // HEIRGAPR_Core::init() may fail, but critical hooks still work (registered below)
    HEIRGAPR_Logger::error('[HEIRLOOM-GALLERY] HEIRGAPR_Core::init() failed: ' . $e->getMessage());
  }
  
  // Register login redirect hook with role-based routing
  add_filter('login_redirect', function($redirect_to, $request_to, $user) {
    if (!$user || is_wp_error($user)) {
      return $redirect_to;
    }

    // Check if redirect is enabled - default to true for backwards compatibility
    $redirect_enabled = get_option('heirgapr_redirect_users_on_login', true);
    if (!$redirect_enabled) {
      return $redirect_to;
    }

    $heirgapr_role = HEIRGAPR_Auth::get_user_role($user->ID);

    if ($heirgapr_role === 'manager' || $heirgapr_role === 'admin') {
      $dashboard_page_id = get_option('HEIRGAPR_Gallery_dashboard_page_id', 0);
      if (!empty($dashboard_page_id)) {
        return get_permalink($dashboard_page_id);
      }
      // Fallback to hardcoded slug if page not configured
      return home_url('/gallery-manager/');
    }
    
    return home_url('/gallery/');
  }, 1, 3);
  
  try {
    if (class_exists('HEIRGAPR_Analytics')) {
      HEIRGAPR_Analytics::init();
    }
  } catch (Throwable $e) {
  }
}, 0);

// Media serving rewrite rules - register on init to ensure /media/view/ endpoint works
add_action('init', function() {
  // Register CPTs (must happen on init hook, not plugins_loaded)
  if (class_exists('HEIRGAPR_Database_Init')) {
    HEIRGAPR_Database_Init::on_init();
  }
  
  add_rewrite_rule('^media/view/([0-9]+)/?$', 'index.php?heirgapr_media_view=1&heirgapr_id=$matches[1]', 'top');
  add_rewrite_tag('%heirgapr_media_view%', '1');
  add_rewrite_tag('%heirgapr_id%', '([0-9]+)');
}, 5); // Priority 5 ensures it runs before other init hooks

// Query variables - needed for rewrite rules to work
add_filter('query_vars', function($vars) {
  $vars[] = 'heirloom_view';
  $vars[] = 'heirloom_hash';
  $vars[] = 'heirgapr_media_view';
  $vars[] = 'heirgapr_id';
  return $vars;
}, 5);

// Force gallery page to load as singular page even when it's set as homepage
// This ensures the page content and shortcode render properly
add_action('wp', function() {
  global $wp_query;
  
  // Only on frontend, not in admin
  if (is_admin()) {
    return;
  }
  
  // Check if this is the homepage
  if (!is_home() && !is_front_page()) {
    return;
  }
  
  // Get the gallery page ID
  $gallery_page_id = (int)get_option('HEIRGAPR_Gallery_page_id', 0);
  if (empty($gallery_page_id)) {
    return;
  }
  
  // Force the query to load the gallery page as a singular page
  $wp_query->set('page_id', $gallery_page_id);
  $wp_query->set('post_type', 'page');
  $wp_query->set('posts_per_page', 1);
  $wp_query->set('paged', 0);
  
  // Override homepage detection
  $wp_query->is_home = false;
  $wp_query->is_singular = true;
  $wp_query->is_page = true;
  
  // Force the query to actually query the database for this post
  $gallery_post = get_post($gallery_page_id);
  if ($gallery_post && $gallery_post->post_status === 'publish') {
    $wp_query->posts = array($gallery_post);
    $wp_query->post_count = 1;
    $wp_query->found_posts = 1;
    $wp_query->max_num_pages = 1;
  }
}, 100);

// Add body class to share page for custom styling
add_filter('body_class', function($classes) {
  if (is_admin()) {
    return $classes;
  }
  
  global $post;
  if (!$post) {
    return $classes;
  }
  
  $share_page_id = (int)get_option('HEIRGAPR_Share_page_id', 0);
  if (!empty($share_page_id) && $post->ID === $share_page_id) {
    $classes[] = 'heirgapr-share-page';
  }
  
  return $classes;
});

// Media view handler - serve private images via /media/view/ endpoint
add_action('template_redirect', function() {
  if (class_exists('HEIRGAPR_Core')) {
    HEIRGAPR_Core::handle_media_view();
  }
}, 5);
