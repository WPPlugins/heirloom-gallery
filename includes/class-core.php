<?php
/**
 * HEIRGAPR_Core - Main plugin class
 * 
 * Handles:
 * - Plugin constants and configuration
 * - Initialization and lifecycle (activate/deactivate)
 * - WordPress hooks registration
 * - Post types, taxonomies, rewrites
 * - Shortcodes
 * - Setup wizard
 * 
 * Dependencies: None (this is the foundation)
 * Used by: All other classes reference constants from this class
 */

if (!defined('ABSPATH')) exit;

class HEIRGAPR_Core {
  // ========== VERSIONS & CONFIGURATION ==========
  const PRO_UPGRADE_URL = '#';

  // ========== ADD-ON FEATURES ==========
  // Centralized feature lists for all add-ons
  // Used by admin page and Gallery Manager tab to avoid duplication
  public static $addon_features = [
    'heirloom-gallery-engagement-addon' => [
      'Enable likes on images',
      'Add comments to engage viewers',
      'Track engagement metrics',
      'View analytics by engagement level',
    ],
    'heirloom-gallery-custom-fields-addon' => [
      'Create unlimited custom fields',
      'Multiple field types: text, textarea, number, dropdown, checkbox field types',
      'Organize photos with custom metadata',
    ],
  ];
  
  /**
   * Get plugin version from the main plugin file header
   * This is the single source of truth for versioning
   * @return string Plugin version (e.g., '0.1.0')
   */
  public static function get_version() {
    if (!function_exists('get_plugin_data')) {
      require_once(ABSPATH . 'wp-admin/includes/plugin.php');
    }
    $plugin_data = get_plugin_data(HEIRLOOM_PLUGIN_FILE);
    return $plugin_data['Version'] ?? '0.1.0';
  }

  // ========== VALIDATION LIMITS ==========
  const MAX_NAME_LENGTH = 32;
  const MAX_CUSTOM_FIELDS = 10;
  const MAX_DROPDOWN_OPTIONS = 50;



  // ========== FILE SYSTEM PATHS ==========
  const PRIV_ROOT = 'heirloom-gallery';  // Root directory in uploads for all protected files
  const INBOX_DIR = 'inbox';
  const ORIG_DIR  = 'originals';
  const LOGS_DIR  = 'logs';
  const PUBLIC_THUMBS_DIR = 'gallery-thumbs';  // Public obfuscated thumbnails (hashed filenames)

  // ========== CUSTOM POST TYPES & TAXONOMIES ==========
  // NOTE: Albums and people are now handled as CPTs (heirgapr_album, heirgapr_person)
  // Legacy taxonomy constants removed - see class-database-init.php for current CPT definitions

  // ========== META KEYS ==========
  const META_YEAR = 'heirgapr_year';
  const META_LOC  = 'heirgapr_location';
  const META_CAP  = 'heirgapr_caption';
  const META_CERT = 'heirgapr_certainty';
  const META_DEL  = 'heirgapr_is_deleted';
  const META_DATE_TRUTH = 'heirgapr_date_truth';  // Source of truth for photo date
  const META_O    = 'heirgapr_priv_orig_path';
  const META_THUMB_HASH = 'heirgapr_thumb_hash';  // Hash-based filename for public thumbnails
  const META_ORIG_HASH = 'heirgapr_orig_hash';    // UUID-based filename for original full-res images
  const META_ORIG_EXT = 'heirgapr_orig_ext';      // File extension for original image
  const META_HASH = 'heirgapr_sha1';
  const META_ROTATION = 'heirgapr_rotation';
  const META_CAMERA = 'heirgapr_camera_info';
  const META_EXIF_DATE = 'heirgapr_exif_date';
  const META_USER_DATE = 'heirgapr_user_date';
  const META_LAST_MODIFIED_BY = 'heirgapr_last_modified_by';
  const META_COLLECTION_DESCRIPTION = 'heirgapr_collection_description';
  const META_ALBUM_IS_UNORGANIZED = 'heirgapr_is_unorganized';
  const CUSTOM_METADATA_PREFIX = 'heirloom_custom_';
  
  // ========== STANDARD FIELDS CONFIGURATION ==========
  // Easily extensible list of standard metadata fields
  // Modify this array to add/remove/rename fields across the application
  // The 'order' key is used to determine display order; can be overridden per-site
  // The 'default_visible' key determines if this field shows by default in the gallery modal
  const STANDARD_FIELDS_RAW = [
    'title' => [
      'label' => 'Title',
      'description' => 'The main name or title of the image',
      'meta_key' => 'heirgapr_title',  // Custom postmeta field - not auto-populated on upload
      'order' => 0,
      'type' => 'text',
      'default_visible' => false,
      'placeholder' => 'e.g., Grandpa\'s birthday cake'
    ],
    'caption' => [
      'label' => 'Caption',
      'description' => 'A brief description or caption for the image',
      'meta_key' => 'heirgapr_caption',
      'order' => 1,
      'type' => 'textarea',
      'default_visible' => true,
      'placeholder' => 'Add a description or story about this photo...'
    ],
    'date' => [
      'label' => 'Date Taken',
      'description' => 'The date the photo was originally taken. Can be toggled between full date or year only',
      //'description' => '',
      'meta_key' => 'heirgapr_date',  // Stores full date (yyyy-mm-dd) when available
      'meta_year_key' => 'heirgapr_year',  // Stores year only
      'meta_flag_key' => 'heirgapr_full_date',  // Boolean flag: true = full date mode, false = year only mode
      'order' => 2,
      'type' => 'date',
      'default_visible' => true
    ],
    'location' => [
      'label' => 'Location',
      'description' => 'Where the image was taken',
      'meta_key' => 'heirgapr_location',
      'order' => 3,
      'type' => 'text',
      'default_visible' => true,
      'placeholder' => 'e.g., Paris, France'
    ],
    'certainty' => [
      'label' => 'Certainty',
      'description' => 'Confidence level or certainty rating',
      'meta_key' => 'heirgapr_certainty',
      'order' => 4,
      'type' => 'dropdown',
      'default_visible' => false,
      'options' => [
        '' => '—',
        'Unknown' => 'Unknown',
        'Certain' => 'Certain',
        'Pretty sure' => 'Pretty sure',
        'Guess' => 'Guess'
      ]
    ],
    'albums' => [
      'label' => 'Albums',
      'description' => 'Album(s) this image belongs to',
      'meta_key' => null,  // Uses CPT with junction table
      'order' => 5,
      'type' => 'taxonomy',
      'default_visible' => true
    ],
    'people' => [
      'label' => 'People',
      'description' => 'People shown in the image',
      'meta_key' => null,  // Uses CPT with junction table    
      'order' => 6,
      'type' => 'taxonomy',
      'default_visible' => true
    ]
  ];
  
  const META_USER_CAPABILITIES = 'heirgapr_user_capabilities';
  const META_USER_RESTRICTIONS = 'heirgapr_restrictions';

  // ========== CAPABILITIES ==========
  // Single source of truth for all capability metadata
  // Each capability defines its label and whether it can be customized per-user
  // Note: can_view_gallery is fundamental and always granted (non-customizable)
  const CAPABILITY_DEFINITIONS_RAW = [
    'can_view_gallery' => [
      'label' => 'Can view gallery',
      'customizable' => false,
    ],
    'can_like' => [
      'label' => 'Can like images',
      'customizable' => true,
    ],
    'can_comment' => [
      'label' => 'Can comment on images',
      'customizable' => true,
    ],
    'can_share' => [
      'label' => 'Can share images',
      'customizable' => true,
    ],
    'can_upload_images' => [
      'label' => 'Can upload images',
      'customizable' => true,
    ],
    'can_edit_photo_metadata' => [
      'label' => 'Can edit photo metadata',
      'customizable' => true,
    ],
    'can_delete_photos' => [
      'label' => 'Can delete photos',
      'customizable' => true,
    ],
    'can_manage_albums' => [
      'label' => 'Can manage albums & people',
      'customizable' => true,
    ],
    'can_manage_users' => [
      'label' => 'Can manage users',
      'customizable' => true,
    ],
    'can_manage_settings' => [
      'label' => 'Can manage settings',
      'customizable' => true,
    ],
  ];

  // ========== HELPER METHODS FOR DERIVED CAPABILITY LISTS ==========
  // These methods extract subsets from CAPABILITY_DEFINITIONS to avoid duplication
  public static function get_valid_capabilities() {
    return array_keys(self::CAPABILITY_DEFINITIONS_RAW);
  }

  public static function get_customizable_capabilities() {
    return array_keys(
      array_filter(self::CAPABILITY_DEFINITIONS_RAW, fn($c) => $c['customizable'] ?? false)
    );
  }

  public static function get_capability_display_names() {
    return array_map(fn($c) => $c['label'] ?? '', self::CAPABILITY_DEFINITIONS_RAW);
  }

  // ========== GETTER METHODS FOR TRANSLATABLE CONSTANTS ==========
  // These methods apply __() translation to raw constant values
  
  public static function get_standard_fields() {
    $fields = self::STANDARD_FIELDS_RAW;
    foreach ($fields as &$field) {
      // Note: Translatable strings are defined as literals in STANDARD_FIELDS_RAW
      // WordPress.org static analysis will extract them for translation
    }
    return $fields;
  }

  public static function get_capability_definitions() {
    $caps = self::CAPABILITY_DEFINITIONS_RAW;
    // Note: Translatable strings are defined as literals in CAPABILITY_DEFINITIONS_RAW
    return $caps;
  }

  public static function get_role_display_names() {
    $names = self::ROLE_DISPLAY_NAMES_RAW;
    // Note: Translatable strings are defined as literals in ROLE_DISPLAY_NAMES_RAW
    return $names;
  }

  public static function get_dashboard_sections() {
    $sections = self::DASHBOARD_SECTIONS_RAW;
    // Note: Translatable strings are defined as literals in DASHBOARD_SECTIONS_RAW
    return $sections;
  }

  public static function get_settings_subnav() {
    $subnav = self::SETTINGS_SUBNAV_RAW;
    // Note: Translatable strings are defined as literals in SETTINGS_SUBNAV_RAW
    return $subnav;
  }

  public static function get_role_descriptions() {
    $descs = self::ROLE_DESCRIPTIONS_RAW;
    // Note: Translatable strings are defined as literals in ROLE_DESCRIPTIONS_RAW
    return $descs;
  }

  public static function get_settings_config() {
    $config = self::SETTINGS_CONFIG_RAW;
    // Note: Translatable strings are defined as literals in SETTINGS_CONFIG_RAW
    return $config;
  }

  public static function get_settings_groups() {
    $groups = self::SETTINGS_GROUPS_RAW;
    // Note: Translatable strings are defined as literals in SETTINGS_GROUPS_RAW
    return $groups;
  }

  /**
   * Get user display name for gallery context
   * Shows "First Last" if available, otherwise user_login
   * Used for consistent user attribution across the app (e.g., "Uploaded By: Grandma Mary")
   *
   * @param int $user_id WordPress user ID
   * @return string User display handle or 'Unknown' if user not found
   */
  public static function get_user_display_handle($user_id) {
    $user = get_userdata($user_id);
    if (!$user) {
      return 'Unknown';
    }
    
    $first_name = get_user_meta($user_id, 'first_name', true);
    $last_name = get_user_meta($user_id, 'last_name', true);
    
    if ($first_name && $last_name) {
      return "$first_name $last_name";
    } elseif ($first_name) {
      return $first_name;
    } elseif ($last_name) {
      return $last_name;
    }
    
    return $user->user_login;
  }

  /**
   * Check if an addon has a valid license
   * 
   * @param string $addon_slug The addon slug (e.g., 'engagement', 'custom-fields')
   * @return bool True if addon is activated AND has valid license
   */
  public static function check_addon_has_license($addon_slug) {
    // Check if addon is activated
    $addon_flag = 'heirgapr_' . str_replace('-', '_', $addon_slug) . '_addon_active';
    if (!get_option($addon_flag, false)) {
      return false;
    }
    
    // Check for valid Freemius license
    if ($addon_slug === 'engagement') {
      if (function_exists('hgea_fs')) {
        return hgea_fs()->has_active_valid_license();
      }
    } elseif ($addon_slug === 'custom-fields') {
      if (function_exists('hgcf_fs')) {
        return hgcf_fs()->has_active_valid_license();
      }
    }
    
    return false;
  }

  /**
   * Update modified info: records who last modified an image and touches post_modified timestamp
   * 
   * @param int $post_id The image post ID
   * @return void
   */
  public static function update_modified_info($post_id) {
    $post_id = intval($post_id);
    if (!$post_id) {
      return;
    }
    
    // Get current user ID
    $user_id = get_current_user_id();
    
    // Store the user ID who last modified this image
    if ($user_id > 0) {
      update_post_meta($post_id, self::META_LAST_MODIFIED_BY, $user_id);
    }
    
    // Touch the post to update post_modified timestamp
    // Use wp_update_post to update the modified date without changing anything else
    wp_update_post([
      'ID' => $post_id,
      'edit_date' => true  // Make WordPress use current time for post_modified
    ]);
  }

  const ROLE_CAPABILITY_DEFAULTS = [
    'standard' => [
      'can_view_gallery' => '1',
      'can_like' => '1',
      'can_comment' => '1',
      'can_share' => '1',
      'can_upload_images' => '0',
      'can_edit_photo_metadata' => '0',
      'can_delete_photos' => '0',
      'can_manage_albums' => '0',
      'can_manage_users' => '0',
      'can_manage_settings' => '0',
    ],
    'manager' => [
      'can_view_gallery' => '1',
      'can_like' => '1',
      'can_comment' => '1',
      'can_share' => '1',
      'can_upload_images' => '1',
      'can_edit_photo_metadata' => '1',
      'can_delete_photos' => '1',
      'can_manage_albums' => '1',
      'can_manage_users' => '0',
      'can_manage_settings' => '0',
    ],
    'admin' => [
      'can_view_gallery' => '1',
      'can_like' => '1',
      'can_comment' => '1',
      'can_share' => '1',
      'can_upload_images' => '1',
      'can_edit_photo_metadata' => '1',
      'can_delete_photos' => '1',
      'can_manage_albums' => '1',
      'can_manage_users' => '1',
      'can_manage_settings' => '1',
    ],
  ];

  const ROLE_DISPLAY_NAMES_RAW = [
    'standard' => 'Standard',
    'manager' => 'Manager',
    'admin' => 'Admin',
  ];

  const ROLE_ICONS = [];

  // ========== LIMITS ==========
  // ⚠️ IMPORTANT: These limits can only be INCREASED or kept the same in future releases!
  // NEVER LOWER THESE VALUES - doing so will break existing installations.
  // 
  // Why? The frontend validation in gallery.js uses strict enforcement:
  // - If currentPeople >= maxPeople, users cannot save ANY changes (stuck)
  // - If currentAlbums >= maxAlbums, users cannot save ANY changes (stuck)
  // 
  // Lowering the limit would cause this scenario:
  // 1. User has 7 people tagged (at current limit)
  // 2. Limit is reduced to 5
  // 3. User tries to edit a caption → blocked from saving
  // 4. User is unable to make ANY edits unless they manually remove tags
  //
  // Solution: Only raise limits in the future, never lower them.
  // If you must support lower limits in future, implement Option 2 or 3 from
  // the grandfathering mitigation strategy documented in the conversation history.
  //const FREE_ALBUM_LIMIT = 8;
  //const FREE_PEOPLE_LIMIT = 7;
  const FREE_ALBUM_LIMIT = 5; //old
  const FREE_PEOPLE_LIMIT = 8; //old
  const DELETION_GRACE_PERIOD_DAYS = 30;

  // ========== UI CONFIGURATION ==========
  // Modal navigation behavior
  const UI_DEFAULT_FOCUS_FIELD = 'caption';  // Field to auto-focus when navigating images
  // Options: 'caption', 'year', 'date', 'location', 'people', 'albums', null

  // ========== DASHBOARD SECTIONS ==========
  const DASHBOARD_SECTIONS_RAW = [
    'upload' => [
      'label' => '📤 Upload',
      //'label' => 'Upload',
      'short_label' => 'Upload',
      'tab_id' => 'upload-tab',
      'panel_id' => 'upload-panel',
      'capabilities' => 'can_upload_images',
    ],
    'manage' => [
      'label' => '📚 Organize Gallery',
      //'label' => 'Albums & People',
      'short_label' => 'Organize',
      'tab_id' => 'manage-tab',
      'panel_id' => 'manage-panel',
      'capabilities' => 'can_manage_albums',
    ],
    'sharing' => [
      'label' => '🔗 Sharing',
      //'label' => 'Sharing',
      'short_label' => 'Sharing',
      'tab_id' => 'sharing-tab',
      'panel_id' => 'sharing-panel',
      'capabilities' => 'can_manage_settings',
    ],
    'custom_metadata' => [
      'label' => '🏷️ Image Fields',
      //'label' => 'Custom Fields',
      'short_label' => 'Fields',
      'tab_id' => 'custom-metadata-tab',
      'panel_id' => 'custom-metadata-panel',
      'capabilities' => 'can_manage_settings',
    ],
    'users' => [
      'label' => '👥 Manage Users',
      //'label' => 'Manage Users',
      'short_label' => 'Users',
      'tab_id' => 'users-tab',
      'panel_id' => 'users-panel',
      'capabilities' => 'can_manage_users',
    ],
    'settings' => [
      'label' => '⚙️ Settings',
      //'label' => 'Settings',
      'short_label' => 'Settings',
      'tab_id' => 'settings-tab',
      'panel_id' => 'settings-panel',
      'capabilities' => 'can_manage_settings',
    ],
    'analytics' => [
      'label' => '📈 Analytics',
      'short_label' => 'Analytics',
      'tab_id' => 'analytics-tab',
      'panel_id' => 'analytics-panel',
      'capabilities' => 'can_manage_settings',
    ],
    'addons' => [
      'label' => '🧩 Add-ons',
      'short_label' => 'Add-ons',
      'tab_id' => 'addons-tab',
      'panel_id' => 'addons-panel',
      'capabilities' => 'can_manage_settings',
    ],
  ];

  // ========== SETTINGS SUBNAV SECTIONS ==========
  // Settings groups with dual labels for responsive navigation
  const SETTINGS_SUBNAV_RAW = [
    'upload' => [
      'label' => 'Upload',
      'short_label' => 'Upload',
      'tab_id' => 'settings-upload-tab',
      'panel_id' => 'settings-upload-panel',
    ],
    'user_experience' => [
      'label' => 'User Experience',
      'short_label' => 'UX',
      'tab_id' => 'settings-ux-tab',
      'panel_id' => 'settings-ux-panel',
    ],
    'admin_control' => [
      'label' => 'Admin Control',
      'short_label' => 'Admin',
      'tab_id' => 'settings-admin-tab',
      'panel_id' => 'settings-admin-panel',
    ],
    'status' => [
      'label' => 'Status & Info',
      'short_label' => 'Status',
      'tab_id' => 'settings-status-tab',
      'panel_id' => 'settings-status-panel',
    ],
    'help_support' => [
      'label' => 'Documentation',
      'short_label' => 'Docs',
      'tab_id' => 'settings-docs-tab',
      'panel_id' => 'settings-docs-panel',
      'external_url' => 'https://wpheirloom.com/gallery/docs/',
    ],
  ];

  const ROLE_DESCRIPTIONS_RAW = [
    'standard' => 'Can view and share images',
    'manager' => 'Can upload, edit, and organize photos; manage albums',
    'admin' => 'Full access to all features, users, and settings',
  ];

  // ========== AJAX HANDLERS METADATA ==========
  const AJAX_HANDLERS = [
    'heirgapr_get_gallery' => ['public' => true, 'capability' => null, 'user_triggered' => false, 'read_only' => true],
    'heirgapr_get_locations' => ['public' => true, 'capability' => null, 'user_triggered' => true, 'read_only' => true],
    'heirgapr_get_years' => ['public' => true, 'capability' => null, 'user_triggered' => true, 'read_only' => true],
    'heirgapr_get_albums' => ['public' => true, 'capability' => null, 'user_triggered' => true, 'read_only' => true],
    'heirgapr_get_people' => ['public' => true, 'capability' => null, 'user_triggered' => true, 'read_only' => true],
    'heirgapr_get_limits' => ['public' => true, 'capability' => null, 'user_triggered' => true, 'read_only' => true],
    'heirgapr_validate_image' => ['public' => true, 'capability' => null, 'user_triggered' => false, 'read_only' => true],
    'heirgapr_search_people' => ['public' => true, 'capability' => null, 'user_triggered' => true, 'read_only' => true],
    'heirgapr_search_albums' => ['public' => true, 'capability' => null, 'user_triggered' => true, 'read_only' => true],
    'heirgapr_get_image_for_share' => ['public' => true, 'capability' => null, 'user_triggered' => true, 'read_only' => true],
    'heirgapr_serve_image' => ['public' => true, 'capability' => null, 'user_triggered' => false, 'read_only' => true],
    'heirgapr_render_metadata_section' => ['public' => true, 'capability' => null, 'user_triggered' => true, 'read_only' => true],
    'heirgapr_get_modal_data' => ['public' => true, 'capability' => null, 'user_triggered' => false, 'read_only' => true],
    'heirgapr_save_meta' => ['public' => false, 'capability' => 'can_edit_photo_metadata', 'user_triggered' => true, 'read_only' => false],
    'heirgapr_soft_delete' => ['public' => false, 'capability' => 'can_delete_photos', 'user_triggered' => true, 'read_only' => false],
    'heirgapr_bulk_image_action' => ['public' => false, 'capability' => 'can_delete_photos', 'user_triggered' => true, 'read_only' => false],
    'heirgapr_validate_bulk_people' => ['public' => false, 'capability' => 'can_edit_photo_metadata', 'user_triggered' => true, 'read_only' => false],
    'heirgapr_validate_bulk_albums' => ['public' => false, 'capability' => 'can_edit_photo_metadata', 'user_triggered' => true, 'read_only' => false],
    'heirgapr_validate_bulk_location' => ['public' => false, 'capability' => 'can_edit_photo_metadata', 'user_triggered' => true, 'read_only' => false],
    'heirgapr_validate_bulk_date' => ['public' => false, 'capability' => 'can_edit_photo_metadata', 'user_triggered' => true, 'read_only' => false],
    'heirgapr_rotate_image' => ['public' => false, 'capability' => 'can_edit_photo_metadata', 'user_triggered' => true, 'read_only' => false],
    'heirgapr_get_all_images' => ['public' => false, 'capability' => 'can_edit_photo_metadata', 'user_triggered' => false, 'read_only' => true],
    'heirgapr_get_albums_people' => ['public' => false, 'capability' => 'can_manage_albums', 'user_triggered' => false, 'read_only' => true],
    'heirgapr_rename_album' => ['public' => false, 'capability' => 'can_manage_albums', 'user_triggered' => true, 'read_only' => false],
    'heirgapr_add_album' => ['public' => false, 'capability' => 'can_manage_albums', 'user_triggered' => true, 'read_only' => false],
    'heirgapr_delete_album' => ['public' => false, 'capability' => 'can_manage_albums', 'user_triggered' => true, 'read_only' => false],
    'heirgapr_get_album_meta' => ['public' => false, 'capability' => 'can_manage_albums', 'user_triggered' => false, 'read_only' => true],
    'heirgapr_edit_album' => ['public' => false, 'capability' => 'can_manage_albums', 'user_triggered' => true, 'read_only' => false],
    'heirgapr_get_album_images' => ['public' => false, 'capability' => 'can_manage_albums', 'user_triggered' => false, 'read_only' => true],
    'heirgapr_rename_person' => ['public' => false, 'capability' => 'can_manage_albums', 'user_triggered' => true, 'read_only' => false],
    'heirgapr_add_person' => ['public' => false, 'capability' => 'can_manage_albums', 'user_triggered' => true, 'read_only' => false],
    'heirgapr_edit_person' => ['public' => false, 'capability' => 'can_manage_albums', 'user_triggered' => true, 'read_only' => false],
    'heirgapr_get_person_meta' => ['public' => false, 'capability' => 'can_manage_albums', 'user_triggered' => false, 'read_only' => true],
    'heirgapr_get_person_collections' => ['public' => false, 'capability' => 'can_manage_albums', 'user_triggered' => false, 'read_only' => true],
    'heirgapr_delete_person' => ['public' => false, 'capability' => 'can_manage_albums', 'user_triggered' => true, 'read_only' => false],
    'heirgapr_get_person_tagged_images' => ['public' => false, 'capability' => 'can_manage_albums', 'user_triggered' => false, 'read_only' => true],
    'heirgapr_set_person_avatar' => ['public' => false, 'capability' => 'can_manage_albums', 'user_triggered' => true, 'read_only' => false],
    
    'heirgapr_get_collections' => ['public' => false, 'capability' => 'can_manage_albums', 'user_triggered' => false, 'read_only' => true],
    'heirgapr_get_collection' => ['public' => false, 'capability' => 'can_manage_albums', 'user_triggered' => false, 'read_only' => true],
    'heirgapr_add_collection' => ['public' => false, 'capability' => 'can_manage_albums', 'user_triggered' => true, 'read_only' => false],
    'heirgapr_edit_collection' => ['public' => false, 'capability' => 'can_manage_albums', 'user_triggered' => true, 'read_only' => false],
    'heirgapr_delete_collection' => ['public' => false, 'capability' => 'can_manage_albums', 'user_triggered' => true, 'read_only' => false],
    'heirgapr_get_albums_for_collection_picker' => ['public' => false, 'capability' => 'can_manage_albums', 'user_triggered' => false, 'read_only' => true],
    'heirgapr_get_collection_people' => ['public' => false, 'capability' => 'can_manage_albums', 'user_triggered' => true, 'read_only' => true],
    'heirgapr_update_collection_people' => ['public' => false, 'capability' => 'can_manage_albums', 'user_triggered' => true, 'read_only' => false],
    
    'heirgapr_get_users' => ['public' => false, 'capability' => 'can_manage_users', 'user_triggered' => false, 'read_only' => true],
    'heirgapr_add_user' => ['public' => false, 'capability' => 'can_manage_users', 'user_triggered' => true, 'read_only' => false],
    'heirgapr_update_user_role' => ['public' => false, 'capability' => 'can_manage_users', 'user_triggered' => true, 'read_only' => false],
    'heirgapr_delete_user' => ['public' => false, 'capability' => 'can_manage_users', 'user_triggered' => true, 'read_only' => false],
    'heirgapr_block_user_access' => ['public' => false, 'capability' => 'can_manage_users', 'user_triggered' => true, 'read_only' => false],
    'heirgapr_unblock_user_access' => ['public' => false, 'capability' => 'can_manage_users', 'user_triggered' => true, 'read_only' => false],
    'heirgapr_get_user_capabilities' => ['public' => false, 'capability' => 'can_manage_users', 'user_triggered' => false, 'read_only' => true],
    'heirgapr_set_user_capabilities' => ['public' => false, 'capability' => 'can_manage_users', 'user_triggered' => true, 'read_only' => false],
    'heirgapr_reset_user_capabilities' => ['public' => false, 'capability' => 'can_manage_users', 'user_triggered' => true, 'read_only' => false],
    'heirgapr_check_user_custom_capabilities' => ['public' => false, 'capability' => 'can_manage_users', 'user_triggered' => false, 'read_only' => true],
    'heirgapr_get_user_restrictions' => ['public' => false, 'capability' => 'can_manage_users', 'user_triggered' => false, 'read_only' => true],
    'heirgapr_set_user_restrictions' => ['public' => false, 'capability' => 'can_manage_users', 'user_triggered' => true, 'read_only' => false],
    'heirgapr_get_settings' => ['public' => true, 'capability' => null, 'user_triggered' => false, 'read_only' => true],
    'heirgapr_update_settings' => ['public' => false, 'capability' => 'can_manage_settings', 'user_triggered' => true, 'read_only' => false],
    'heirgapr_get_pages' => ['public' => false, 'capability' => 'can_manage_settings', 'user_triggered' => false, 'read_only' => true],
    'heirgapr_export_metadata' => ['public' => false, 'capability' => 'can_manage_settings', 'user_triggered' => false, 'read_only' => true],
    'heirgapr_import_metadata' => ['public' => false, 'capability' => 'can_manage_settings', 'user_triggered' => true, 'read_only' => false],
    'heirgapr_clear_all_data' => ['public' => false, 'capability' => 'can_manage_settings', 'user_triggered' => true, 'read_only' => false],
    'heirgapr_get_deleted_count' => ['public' => true, 'capability' => null, 'user_triggered' => false, 'read_only' => true],
    'heirgapr_get_footer' => ['public' => true, 'capability' => null, 'user_triggered' => false, 'read_only' => true],
    'heirgapr_restore_image' => ['public' => false, 'capability' => 'can_manage_settings', 'user_triggered' => true, 'read_only' => false],
    'heirgapr_check_restore_duplicate' => ['public' => false, 'capability' => 'can_manage_settings', 'user_triggered' => true, 'read_only' => true],
    'heirgapr_permanently_delete_image' => ['public' => false, 'capability' => 'can_manage_settings', 'user_triggered' => true, 'read_only' => false],
    'heirgapr_upload_file' => ['public' => false, 'capability' => 'can_upload_images', 'user_triggered' => true, 'read_only' => false],
    'heirgapr_extract_exif' => ['public' => false, 'capability' => 'can_upload_images', 'user_triggered' => true, 'read_only' => false],
    'heirgapr_get_upload_destination_defaults' => ['public' => false, 'capability' => 'can_upload_images', 'user_triggered' => false, 'read_only' => true],
    'heirgapr_get_upload_collections' => ['public' => false, 'capability' => 'can_upload_images', 'user_triggered' => false, 'read_only' => true],
    'heirgapr_get_upload_albums' => ['public' => false, 'capability' => 'can_upload_images', 'user_triggered' => true, 'read_only' => true],
    'heirgapr_request_access' => ['public' => true, 'capability' => null, 'user_triggered' => true, 'read_only' => true],
    'heirgapr_submit_access_request' => ['public' => true, 'capability' => null, 'user_triggered' => true, 'read_only' => false],
    'heirgapr_get_access_requests' => ['public' => false, 'capability' => 'can_manage_users', 'user_triggered' => false, 'read_only' => true],
    'heirgapr_approve_access_request' => ['public' => false, 'capability' => 'can_manage_users', 'user_triggered' => true, 'read_only' => false],
    'heirgapr_deny_access_request' => ['public' => false, 'capability' => 'can_manage_users', 'user_triggered' => true, 'read_only' => false],
    'heirgapr_debug_gallery' => ['public' => true, 'capability' => null, 'user_triggered' => true, 'read_only' => true],
    'heirgapr_cleanup_gallery' => ['public' => false, 'capability' => 'can_manage_settings', 'user_triggered' => true, 'read_only' => false],
    'heirgapr_wizard_create_pages' => ['public' => false, 'capability' => 'can_manage_settings', 'user_triggered' => true, 'read_only' => false],
    'heirgapr_wizard_check_pages_status' => ['public' => false, 'capability' => 'can_manage_settings', 'user_triggered' => false, 'read_only' => true],
    'heirgapr_wizard_create_dirs' => ['public' => false, 'capability' => 'can_manage_settings', 'user_triggered' => true, 'read_only' => false],
    'heirgapr_wizard_check_dirs_status' => ['public' => false, 'capability' => 'can_manage_settings', 'user_triggered' => false, 'read_only' => true],
    'heirgapr_wizard_set_visibility' => ['public' => false, 'capability' => 'can_manage_settings', 'user_triggered' => true, 'read_only' => false],
    'heirgapr_wizard_dismiss' => ['public' => false, 'capability' => 'can_manage_settings', 'user_triggered' => true, 'read_only' => false],
    'heirgapr_reset_wizard' => ['public' => false, 'capability' => 'can_manage_settings', 'user_triggered' => true, 'read_only' => false],
    
    // Share endpoints
    'heirgapr_create_share' => ['public' => false, 'capability' => 'can_share', 'user_triggered' => true, 'read_only' => false],
    'heirgapr_add_share_view' => ['public' => true, 'capability' => null, 'user_triggered' => false, 'read_only' => true],
    'heirgapr_list_shares' => ['public' => false, 'capability' => 'can_manage_settings', 'user_triggered' => false, 'read_only' => true],
    'heirgapr_delete_share' => ['public' => false, 'capability' => 'can_manage_settings', 'user_triggered' => true, 'read_only' => false],
    'heirgapr_reactivate_share' => ['public' => false, 'capability' => 'can_manage_settings', 'user_triggered' => true, 'read_only' => false],
    'heirgapr_check_shares_paused' => ['public' => false, 'capability' => 'can_manage_albums', 'user_triggered' => false, 'read_only' => true],
    'heirgapr_pause_all_shares' => ['public' => false, 'capability' => 'can_manage_settings', 'user_triggered' => true, 'read_only' => false],
    'heirgapr_unpause_all_shares' => ['public' => false, 'capability' => 'can_manage_settings', 'user_triggered' => true, 'read_only' => false],
    'heirgapr_remove_all_shares' => ['public' => false, 'capability' => 'can_manage_settings', 'user_triggered' => true, 'read_only' => false],
    'heirgapr_toggle_sharing' => ['public' => false, 'capability' => 'can_manage_settings', 'user_triggered' => true, 'read_only' => false],
    'heirgapr_get_shared_album' => ['public' => true, 'capability' => null, 'user_triggered' => true, 'read_only' => true],
    'heirgapr_serve_shared_image' => ['public' => true, 'capability' => null, 'user_triggered' => false, 'read_only' => true],
    
    // Social interactions endpoints (handled by engagement add-on)
    // Do not register here - engagement add-on owns these handlers
    
    'heirgapr_track_image_view' => ['public' => true, 'capability' => null, 'user_triggered' => false, 'read_only' => false],
    
    // Analytics endpoints
    'heirgapr_get_analytics' => ['public' => false, 'capability' => 'can_manage_settings', 'user_triggered' => true, 'read_only' => true],
    'heirgapr_refresh_all_analytics' => ['public' => false, 'capability' => 'can_manage_settings', 'user_triggered' => true, 'read_only' => false],
    'heirgapr_get_analytics_by_timeframe' => ['public' => false, 'capability' => 'can_manage_settings', 'user_triggered' => true, 'read_only' => true],
    'heirgapr_get_analytics_summary' => ['public' => false, 'capability' => 'can_manage_settings', 'user_triggered' => true, 'read_only' => true],
    'heirgapr_get_analytics_last_updated' => ['public' => false, 'capability' => 'can_manage_settings', 'user_triggered' => true, 'read_only' => true],
    'heirgapr_get_albums_by_timeframe' => ['public' => false, 'capability' => 'can_manage_settings', 'user_triggered' => true, 'read_only' => true],
    'heirgapr_get_users_by_timeframe' => ['public' => false, 'capability' => 'can_manage_settings', 'user_triggered' => true, 'read_only' => true],
    
    // User preference endpoints (public but handled gracefully for non-logged-in users)
    'heirgapr_save_gallery_slider_position' => ['public' => true, 'capability' => null, 'user_triggered' => true, 'read_only' => false],
    'heirgapr_get_gallery_slider_position' => ['public' => true, 'capability' => null, 'user_triggered' => false, 'read_only' => true],
    'heirgapr_save_gallery_sort_order' => ['public' => true, 'capability' => null, 'user_triggered' => true, 'read_only' => false],
    'heirgapr_get_gallery_sort_order' => ['public' => true, 'capability' => null, 'user_triggered' => false, 'read_only' => true],
    
    // Gallery appearance settings endpoints
    'heirgapr_get_appearance_settings' => ['public' => true, 'capability' => null, 'user_triggered' => false, 'read_only' => true],
    
    // Standard fields visibility endpoints
    'heirgapr_get_standard_fields_visibility' => ['public' => true, 'capability' => null, 'user_triggered' => false, 'read_only' => true],
    'heirgapr_update_standard_fields_visibility' => ['public' => false, 'capability' => 'can_manage_settings', 'user_triggered' => true, 'read_only' => false],
    'heirgapr_update_standard_fields_order' => ['public' => false, 'capability' => 'can_manage_settings', 'user_triggered' => true, 'read_only' => false],
    'heirgapr_reset_standard_fields_visibility' => ['public' => false, 'capability' => 'can_manage_settings', 'user_triggered' => true, 'read_only' => false],
  ];

  // ========== SETTINGS CONFIGURATION ==========
  // Master settings configuration with UI grouping for class-dashboard.php
  // This is the single source of truth for all plugin settings
  const SETTINGS_CONFIG_RAW = [
    'exif_auto_populate' => [
      'key' => 'heirgapr_exif_auto_populate',
      'type' => 'boolean',
      'default' => true,
      'label' => '📷 EXIF Auto-Populate Metadata',
      'description' => 'Automatically extract date and camera information from photos when available',
      'tip' => 'When enabled, Heirloom will extract capture date and camera details (make, model, ISO, aperture, shutter speed, focal length) from photos that contain EXIF data. Images without EXIF metadata are unaffected.',
      'group' => 'upload',
    ],
    'max_file_size' => [
      'key' => 'heirgapr_max_file_size',
      'type' => 'string',
      'default' => 'server',
      'label' => '📁 Max File Size Per Upload',
      'description' => 'Maximum file size allowed for uploads',
      'options' => ['server', 8, 16, 32, 50, 100, 200, 500, 1000, 2000, 4000],
      'option_labels' => ['Server Limit', '8 MB', '16 MB', '32 MB', '50 MB', '100 MB', '200 MB', '500 MB', '1 GB', '2 GB', '4 GB'],
      'suffix' => '',
      'group' => 'upload',
    ],
    'images_per_load' => [
      'key' => 'heirgapr_images_per_load',
      'type' => 'integer',
      'default' => 60,
      'label' => '🖼️ Images Per Load',
      'description' => 'Number of images to load on the Gallery page when scrolling',
      'tip' => 'Lower numbers = faster initial load, higher numbers = fewer clicks to see all photos',
      'options' => [30, 60, 100, 150, 200],
      'suffix' => 'images',
      'group' => 'user_experience',
    ],
    'enable_image_recovery' => [
      'key' => 'heirgapr_enable_image_recovery',
      'type' => 'boolean',
      'default' => true,
      'label' => '♻️ Enable Image Recovery',
      'description' => 'When enabled: Deleted images appear in Trash for 30 days before being permanently removed. During this period, you can restore images to your gallery. After 30 days, deleted images are automatically and permanently purged. Admins can always restore images from the Trash within this grace period.',
      'group' => 'admin_control',
    ],
    'enable_sharing' => [
      'key' => 'heirgapr_enable_sharing',
      'type' => 'boolean',
      'default' => true,
      'label' => '📤 Enable Sharing',
      'description' => 'When enabled: Users can share photos and create share links. Disable to turn off the single image share feature entirely.',
      'group' => 'admin_control',
    ],
    'gallery_visibility' => [
      'key' => 'HEIRGAPR_Gallery_visibility',
      'type' => 'string',
      'default' => 'private',
      'label' => '🔒 Gallery Visibility',
      'description' => 'Control who can access your gallery',
      'tip' => 'Private: Users must log in. Public: Anyone with the website link can view',
      'options' => ['private', 'public'],
      'option_labels' => ['🔒 Private', '🔗 Public'],
      'group' => 'admin_control',
    ],
    'share_expiration_days' => [
      'key' => 'HEIRGAPR_Share_expiration_days',
      'type' => 'integer',
      'default' => 30,
      'label' => '📤 Share Link Expiration',
      'description' => 'Length of time the share link stays active before expiring (in days)',
      'options' => [7, 14, 30, 60, 90],
      'option_labels' => ['7 days', '14 days', '30 days', '60 days', '90 days'],
      'group' => 'admin_control',
    ],
    'empty_field_display' => [
      'key' => 'heirgapr_empty_field_display',
      'type' => 'string',
      'default' => 'show_dash',
      'label' => '👁️ Empty Field Display',
      'description' => 'How to display empty fields in read-only mode (trash, no edit permission, or share link)',
      'options' => ['show_dash', 'hide'],
      'option_labels' => ['Show as "—"', 'Hide empty fields'],
      'tip' => '💡 Use "Show as —" to clearly indicate missing data, or "Hide" to show only populated fields.',
      'group' => 'user_experience',
    ],
    'field_hint_layout' => [
      'key' => 'heirgapr_field_hint_layout',
      'type' => 'string',
      'default' => 'tooltip',
      'label' => '💡 Field Hint Display',
      'description' => 'How to display help text for image fields',
      'options' => ['tooltip', 'below', 'none'],
      'option_labels' => ['Tooltip (hover)', 'Below Field', 'Don\'t Show'],
      'tip' => '💡 Tooltip: Use a "?" icon with hover text. Below: Show full text under field. Don\'t Show: Hide all hints.',
      'group' => 'user_experience',
    ],
    'show_gallery_filters' => [
      'key' => 'heirgapr_show_gallery_filters',
      'type' => 'boolean',
      'default' => true,
      'label' => '🔎 Show Gallery Filters',
      'description' => 'Display filter options (albums, people, search) in the gallery',
      'tip' => '💡 Filters let users find photos by year, album, people, or location. Disable if you prefer a simpler gallery view.',
      'group' => 'user_experience',
    ],
    'show_breadcrumbs' => [
      'key' => 'heirgapr_show_breadcrumbs',
      'type' => 'boolean',
      'default' => true,
      'label' => '🔗 Show Breadcrumbs',
      'description' => 'Display navigation breadcrumbs in the gallery',
      'tip' => '💡 Breadcrumbs show active filters (albums, people, locations) and a "Clear all" button. Useful for helping users understand what they\'re seeing.',
      'group' => 'user_experience',
      'depends_on' => 'show_gallery_filters',
    ],
    'show_gallery_footer' => [
      'key' => 'heirgapr_show_gallery_footer',
      'type' => 'boolean',
      'default' => true,
      'label' => '🔗 Display Gallery Footer',
      'description' => 'Show navigation links and branding in the gallery footer',
      'tip' => '💡 The footer provides quick access to Gallery and Gallery Manager pages. Helpful for users to navigate between views.',
      'group' => 'user_experience',
    ],
    'show_heirloom_credit' => [
      'key' => 'heirgapr_show_heirloom_credit',
      'type' => 'boolean',
      'default' => false,
      'label' => '🏆 Show Heirloom Gallery Credit',
      'description' => 'Display "Powered by Heirloom Gallery" link in the footer',
      'tip' => '💡 Disabled by default. Enable this option only if you want to show support for Heirloom Gallery by displaying a credit link in your gallery footer.',
      'group' => 'user_experience',
      'depends_on' => 'show_gallery_footer',
    ],
    'redirect_users_on_login' => [
      'key' => 'heirgapr_redirect_users_on_login',
      'type' => 'boolean',
      'default' => true,
      'label' => '🔀 Redirect Users on Login',
      'description' => 'When enabled, users are redirected to the Gallery Manager or Gallery page after login instead of WordPress admin',
      'tip' => '💡 Standard users go to Gallery. Manager and Admin users go to Gallery Manager. Admins can always manually visit <a href="{admin_url}">wp-admin</a> if needed. Recommended: Keep enabled for best user experience.',
      'group' => 'admin_control',
    ],
  ];

  const SETTINGS_GROUPS_RAW = [
    'upload' => [
      'label' => 'Upload',
      'description' => 'Control file uploads',
      'settings' => ['exif_auto_populate', 'max_file_size'],
    ],
    'user_experience' => [
      'label' => 'User Experience',
      'description' => 'Customize how your gallery looks and feels',
      'settings' => ['show_breadcrumbs', 'show_gallery_filters', 'show_gallery_footer', 'show_heirloom_credit', 'empty_field_display', 'field_hint_layout', 'images_per_load'],
    ],
    'admin_control' => [
      'label' => 'Admin Control',
      'description' => 'Admin-only settings for access and data management',
      'settings' => ['gallery_visibility', 'redirect_users_on_login', 'enable_image_recovery', 'enable_sharing', 'share_expiration_days'],
    ],
    'status' => [
      'label' => 'Status & Info',
      'description' => 'System status and information',
      'settings' => [],
    ],
    'help_support' => [
      'label' => 'Help & Support',
      'description' => 'Help resources',
      'settings' => [],
    ],
  ];

  // ========== MODAL TYPES CONFIGURATION ==========
  // Defines modal type templates for the unified modal system
  // Each type specifies icon, buttons, styling, and behavior
  const MODAL_TYPES = [
    'alert' => [
      'icon' => 'ℹ️',
      'buttons' => ['close'],
      'backdropClose' => true,
    ],
    'confirm' => [
      'icon' => '⚠️',
      'buttons' => ['cancel', 'confirm'],
      'backdropClose' => true,
      'confirmClass' => 'btn-primary',
    ],
    'danger' => [
      'icon' => '❌',
      'buttons' => ['cancel', 'confirm'],
      'backdropClose' => true,
      'confirmClass' => 'btn-danger',
      'confirmLabel' => 'Delete',
    ],
    'input' => [
      'icon' => '✏️',
      'buttons' => ['cancel', 'confirm'],
      'backdropClose' => true,
      'confirmClass' => 'btn-primary',
      'hasInput' => true,
    ],
    'warning' => [
      'icon' => '⚠️',
      'buttons' => ['close'],
      'backdropClose' => true,
    ],
    'premium' => [
      'icon' => '✨',
      'buttons' => ['cancel', 'upgrade'],
      'backdropClose' => true,
      'confirmClass' => 'btn-gradient',
    ],
  ];

  // ========== OPTIONS/SETTINGS KEYS ==========
  const OPT_ENABLE_FULL_DATES = 'heirgapr_enable_full_dates';
  const OPT_EXIF_AUTO_POPULATE = 'heirgapr_exif_auto_populate';
  const OPT_ENABLE_IMAGE_RECOVERY = 'heirgapr_enable_image_recovery';
  const OPT_ENABLE_APPROVAL_WORKFLOW = 'heirgapr_approval_workflow_enabled';
  const OPT_AUDIT_LOG_ENABLED = 'heirgapr_audit_log_enabled';
  const OPT_MAX_FILE_SIZE = 'heirgapr_max_file_size';
  const OPT_SHOW_GALLERY_FOOTER = 'heirgapr_show_gallery_footer';
  const OPT_SHOW_HEIRLOOM_CREDIT = 'heirgapr_show_heirloom_credit';

  // ========== ENGAGEMENT SCORING WEIGHTS ==========
  const ENGAGEMENT_WEIGHT_VIEW = 0.1;
  const ENGAGEMENT_WEIGHT_LIKE = 3;
  const ENGAGEMENT_WEIGHT_COMMENT = 8;

  /**
   * Initialize plugin - called on plugins_loaded hook
   */
  public static function init() {
    // Database initialization only runs on activation via register_activation_hook
    // Don't call init_database() here - it would cause repeated table creation attempts
    
    if (!get_option('HEIRGAPR_Gallery_visibility')) {
      update_option('HEIRGAPR_Gallery_visibility', 'private');
    }
    
    
    // Register WordPress hooks
    try {
      add_action('init', [__CLASS__, 'register_post_type']);
    } catch (Throwable $e) {
    }
    
    try {
      // Ensure share tables exist (for existing installs)
      require_once dirname(__FILE__) . '/class-share.php';
      add_action('init', ['HEIRGAPR_Share', 'ensure_tables_exist'], 5);
    } catch (Throwable $e) {
    }
    
    try {

    } catch (Throwable $e) {
    }
    
    try {
      // Register rewrite rules for media serving
      add_action('init', [__CLASS__, 'rewrite']);
    } catch (Throwable $e) {
    }
    
    // Initialize add-ons management (enqueue admin styles)
    try {
      if (class_exists('HEIRGAPR_Addons')) {
        HEIRGAPR_Addons::init();
      }
    } catch (Throwable $e) {
    }
    
    // Register custom query variables
    try {
      add_filter('query_vars', [__CLASS__, 'add_custom_query_vars']);
    } catch (Throwable $e) {
    }
    
    // Handle media view requests
    try {
      add_action('template_redirect', [__CLASS__, 'handle_media_view']);
    } catch (Throwable $e) {
    }
    
    // Flush rewrite rules if version changed
    try {
      add_action('admin_init', [__CLASS__, 'flush_rewrite_if_needed']);
    } catch (Throwable $e) {
    }
    
    try {
      add_action('admin_enqueue_scripts', [__CLASS__, 'load_plugin_styles']);
    } catch (Throwable $e) {
    }
    

    
    try {
      add_action('admin_menu', ['HEIRGAPR_Admin', 'register_menu']);
      add_action('admin_menu', ['HEIRGAPR_Admin', 'redirect_external_menus'], 11);
      add_action('admin_enqueue_scripts', ['HEIRGAPR_Admin', 'enqueue_admin_styles']);
      add_filter('plugin_action_links_heirloom-gallery/heirloom-gallery.php', ['HEIRGAPR_Admin', 'add_plugin_action_links']);
    } catch (Throwable $e) {
    }
    
    try {
      add_action('admin_init', [__CLASS__, 'check_wizard_redirect']);
    } catch (Throwable $e) {
    }

    try {
      add_action('admin_init', [__CLASS__, 'verify_setup']);
      add_action('admin_init', [__CLASS__, 'ensure_unorganized_albums']);
    } catch (Throwable $e) {
    }

    try {
      // Register default CTA for custom fields add-on
      add_action('heirloom_render_custom_fields_section', ['HEIRGAPR_Dashboard', 'render_custom_fields_addon_cta'], 1);
    } catch (Throwable $e) {
    }

    try {
      // Use 'pre_get_posts' hook to intercept and fix queries when share params are present
      add_action('pre_get_posts', [__CLASS__, 'inject_gallery_on_gallery_page'], 5);
      // Add filter to ensure gallery shortcode renders on gallery page
      add_filter('the_content', [__CLASS__, 'force_gallery_shortcode'], 1);
    } catch (Throwable $e) {
    }

    // User lifecycle hooks - ensure capabilities are assigned correctly
    try {
      add_action('user_register', ['HEIRGAPR_Auth', 'on_user_register']);
    } catch (Throwable $e) {
    }

    try {
      add_action('set_user_role', ['HEIRGAPR_Auth', 'on_set_user_role'], 10, 3);
    } catch (Throwable $e) {
    }
    
    // Login redirect is registered in heirloom-gallery.php to ensure it runs even if HEIRGAPR_Core::init() fails
    
    // Check gallery page health and show notice if missing
    try {
      add_action('admin_notices', [__CLASS__, 'display_missing_pages_notice']);
    } catch (Throwable $e) {
    }

    // Exclude Heirloom Shares page from all page queries
    // Covers both WP_Query and get_pages() methods
    add_filter('pre_get_posts', [__CLASS__, 'exclude_share_page_from_queries'], 10);
    add_filter('get_pages', [__CLASS__, 'exclude_share_page_from_get_pages'], 10);

    // Cleanup expired deletions on login (more reliable than wp-cron)
    try {
      add_action('wp_login', ['HEIRGAPR_Files', 'maybe_cleanup_expired_deletions'], 10);
      add_action('wp_admin_init', ['HEIRGAPR_Files', 'maybe_cleanup_expired_deletions'], 10);
    } catch (Throwable $e) {
    }
  }

  /**
   * Ensure all collections have uploads albums
   * Runs on admin_init to handle retroactive creation for existing collections
   */
  public static function ensure_unorganized_albums() {
    // Only run once per page load to avoid hammering the DB
    static $completed = false;
    if ($completed) {
      return;
    }
    $completed = true;

    // Get all collections
    $collections = get_posts([
      'post_type' => 'heirloom_collection',
      'posts_per_page' => -1,
      'post_status' => 'publish',
      'fields' => 'ids',
    ]);

    if (!$collections) {
      return;
    }

    require_once dirname(__FILE__) . '/class-database.php';

    foreach ($collections as $collection_id) {
      // Check if this collection already has an unorganized album
      $unorganized_album = HEIRGAPR_Database::get_unorganized_album($collection_id);
      
      // If not, create one
      if (!$unorganized_album) {
        $collection = get_post($collection_id);
        if ($collection) {
          HEIRGAPR_Database::create_unorganized_album($collection_id, $collection->post_title);
        }
      }
    }
  }

  /**
   * Activation hook
   */
  public static function activate() {
    try {
      self::create_required_directories();
    } catch (Throwable $e) {
      error_log('[HEIRLOOM] create_required_directories failed: ' . $e->getMessage());
      throw $e;
    }
    
    try {
      self::create_tables();
    } catch (Throwable $e) {
      error_log('[HEIRLOOM] create_tables failed: ' . $e->getMessage());
      throw $e;
    }
    
    // Create junction tables (images, analytics, relationships)
    if (!class_exists('HEIRGAPR_Database_Init')) {
      require_once dirname(__FILE__) . '/class-database-init.php';
    }
    HEIRGAPR_Database_Init::create_junction_tables();
    
    // Create share tables
    require_once dirname(__FILE__) . '/class-share.php';
    if (class_exists('HEIRGAPR_Share')) {
      HEIRGAPR_Share::create_tables();
      HEIRGAPR_Share::register_hooks();
    }
    
    // Initialize all default option values
    self::initialize_default_options();
    
    // Create required pages for gallery and dashboard (allows login redirect to work)
    self::create_required_pages();
    
    // Require and initialize analytics
    require_once dirname(__FILE__) . '/class-analytics.php';
    
    if (class_exists('HEIRGAPR_Analytics')) {
      HEIRGAPR_Analytics::ensure_analytics_columns();
      HEIRGAPR_Analytics::ensure_album_analytics_columns();
      HEIRGAPR_Analytics::ensure_user_analytics_columns();
      HEIRGAPR_Analytics::ensure_album_analytics();
      HEIRGAPR_Analytics::ensure_user_analytics();
      HEIRGAPR_Analytics::register_hooks();
    }
    
    // Synchronize all WordPress users to Heirloom roles and capabilities
    // This prevents user lockout by syncing WP admins to Heirloom admins
    try {
      HEIRGAPR_Auth::sync_wordpress_users();
    } catch (Throwable $e) {
    }
    

  }

  /**
   * Initialize default option values on activation
   * These options are only created on first activation (add_option doesn't overwrite)
   * To reset them, delete from wp_options table and reactivate the plugin
   * 
   * Note: If these options are ever made user-customizable (Pro feature),
   * switch to merge strategy to preserve user settings on plugin update
   */
  private static function initialize_default_options() {
    $standard_fields = self::get_standard_fields();
    
    // Build default visibility from field config - use default_visible property
    $visibility = [];
    foreach ($standard_fields as $field_id => $field_config) {
      $visibility[$field_id] = $field_config['default_visible'] ?? false;
    }
    
    // Build default order from field config
    $order = [];
    foreach ($standard_fields as $field_id => $field_config) {
      $order[$field_id] = $field_config['order'] ?? 999;
    }
    
    // Only set these options if they don't exist (first activation only)
    if (!get_option('heirgapr_standard_fields_visibility')) {
      add_option('heirgapr_standard_fields_visibility', $visibility);
    }
    
    if (!get_option('heirgapr_standard_fields_order')) {
      add_option('heirgapr_standard_fields_order', $order);
    }

    // Initialize all SETTINGS_CONFIG defaults to wp_options
    // This ensures settings have proper defaults even if user never opens Settings page
    foreach (self::get_settings_config() as $setting_id => $setting_config) {
      if (isset($setting_config['key']) && isset($setting_config['default'])) {
        $option_key = $setting_config['key'];
        // add_option only creates if not exists, so user values are preserved
        if (!get_option($option_key)) {
          add_option($option_key, $setting_config['default']);
        }
      }
    }
  }

  /**
   * Deactivation hook
   */
  public static function deactivate() {
    // Cleanup: clear old cron if it was scheduled
    wp_clear_scheduled_hook('heirgapr_hourly_analytics_refresh');
  }

  /**
   * Create required directories on activation
   */
  private static function create_required_directories() {
    $base = self::priv_root_abs();
    $subdirs = [self::INBOX_DIR, self::ORIG_DIR, self::LOGS_DIR];
    
    foreach ($subdirs as $subdir) {
      $path = $base . '/' . $subdir;
      if (!is_dir($path)) {
        wp_mkdir_p($path);
      }
    }
  }

  /**
   * Create required pages for gallery and dashboard on activation
   * This ensures login redirect has valid page IDs to redirect to
   * 
   * If stored options are invalid, searches for existing pages with required shortcodes
   * before creating new ones to avoid duplicates on reactivation
   */
  private static function create_required_pages() {
    // Helper: Check if page exists and is valid (has marker AND correct shortcode)
    $is_page_valid = function($page_id, $shortcode) {
      if (empty($page_id)) return false;
      
      $page = get_post($page_id);
      if (!$page || $page->post_type !== 'page' || $page->post_status !== 'publish') {
        return false;
      }
      
      // Must have our meta marker
      if (get_post_meta($page_id, '_heirloom_gallery_page_type', true) === '') {
        return false;
      }
      
      // Must have the correct shortcode
      return has_shortcode($page->post_content, $shortcode);
    };

    // Helper: Find existing page by postmeta marker
    $find_page_by_marker = function($page_type) {
      $pages = get_posts([
        'post_type' => 'page',
        'post_status' => 'publish',
        'meta_key' => '_heirloom_gallery_page_type',
        'meta_value' => $page_type,
        'number' => 1,
      ]);
      return !empty($pages) ? $pages[0]->ID : 0;
    };

    // Create Gallery page if missing
    $gallery_page_id = get_option('HEIRGAPR_Gallery_page_id', 0);
    if (!$is_page_valid($gallery_page_id, 'HEIRGAPR_Gallery')) {
      // Try to find existing page with our marker
      $existing_id = $find_page_by_marker('gallery');
      if ($existing_id) {
        $gallery_page_id = $existing_id;
        update_option('HEIRGAPR_Gallery_page_id', $gallery_page_id);
        // If shortcode is missing or wrong, restore it
        $page = get_post($existing_id);
        if (!has_shortcode($page->post_content, 'HEIRGAPR_Gallery')) {
          wp_update_post([
            'ID' => $existing_id,
            'post_content' => '[HEIRGAPR_Gallery]',
          ]);
        }
      } else {
        // Create new page only if none exists
        $gallery_page_id = wp_insert_post([
          'post_type' => 'page',
          'post_title' => 'Gallery',
          'post_name' => 'gallery',
          'post_content' => '[HEIRGAPR_Gallery]',
          'post_status' => 'publish',
        ]);
        if ($gallery_page_id && !is_wp_error($gallery_page_id)) {
          update_option('HEIRGAPR_Gallery_page_id', $gallery_page_id);
          update_post_meta($gallery_page_id, '_heirloom_gallery_page_type', 'gallery');
        }
      }
    }

    // Create Gallery Manager page if missing
    $dashboard_page_id = get_option('HEIRGAPR_Gallery_dashboard_page_id', 0);
    if (!$is_page_valid($dashboard_page_id, 'HEIRGAPR_Dashboard')) {
      // Try to find existing page with our marker
      $existing_id = $find_page_by_marker('dashboard');
      if ($existing_id) {
        $dashboard_page_id = $existing_id;
        update_option('HEIRGAPR_Gallery_dashboard_page_id', $dashboard_page_id);
        // If shortcode is missing or wrong, restore it
        $page = get_post($existing_id);
        if (!has_shortcode($page->post_content, 'HEIRGAPR_Dashboard')) {
          wp_update_post([
            'ID' => $existing_id,
            'post_content' => '[HEIRGAPR_Dashboard]',
          ]);
        }
      } else {
        // Create new page only if none exists
        $dashboard_page_id = wp_insert_post([
          'post_type' => 'page',
          'post_title' => 'Gallery Manager',
          'post_name' => 'gallery-manager',
          'post_content' => '[HEIRGAPR_Dashboard]',
          'post_status' => 'publish',
        ]);
        if ($dashboard_page_id && !is_wp_error($dashboard_page_id)) {
          update_option('HEIRGAPR_Gallery_dashboard_page_id', $dashboard_page_id);
          update_post_meta($dashboard_page_id, '_heirloom_gallery_page_type', 'dashboard');
        }
      }
    }

    // Create Share page if missing (for public share links - always has permanent URL)
    $share_page_id = get_option('HEIRGAPR_Share_page_id', 0);
    if (!$is_page_valid($share_page_id, 'HEIRGAPR_Gallery')) {
      // Try to find existing page with our marker
      $existing_id = $find_page_by_marker('shares');
      if ($existing_id) {
        $share_page_id = $existing_id;
        update_option('HEIRGAPR_Share_page_id', $share_page_id);
        // If shortcode is missing or wrong, restore it
        $page = get_post($existing_id);
        if (!has_shortcode($page->post_content, 'HEIRGAPR_Gallery')) {
          wp_update_post([
            'ID' => $existing_id,
            'post_content' => '[HEIRGAPR_Gallery]',
          ]);
        }
      } else {
        // Create new share page only if none exists
        $share_page_id = wp_insert_post([
          'post_type' => 'page',
          'post_title' => 'Gallery Shares',
          'post_name' => 'gallery-shares',
          'post_content' => '[HEIRGAPR_Gallery]',
          'post_status' => 'publish',
        ]);
        if ($share_page_id && !is_wp_error($share_page_id)) {
          update_option('HEIRGAPR_Share_page_id', $share_page_id);
          update_post_meta($share_page_id, '_heirloom_gallery_page_type', 'shares');
          // Exclude from nav menus - standard WordPress meta that most themes/plugins respect
          update_post_meta($share_page_id, '_exclude_from_nav_menus', true);
        }
      }
    }
  }

  /**
   * Create custom database tables
   */
  private static function create_tables() {
    global $wpdb;
    $charset_collate = $wpdb->get_charset_collate();
    
    // Access requests table
    $table_name = $wpdb->prefix . 'heirloom_access_requests';
    $sql = "CREATE TABLE IF NOT EXISTS $table_name (
      id mediumint(9) NOT NULL AUTO_INCREMENT,
      user_id bigint(20) DEFAULT NULL,
      name varchar(255) NOT NULL,
      email varchar(255) NOT NULL,
      reason text NOT NULL,
      relationship varchar(255),
      status varchar(20) DEFAULT 'pending',
      requested_at datetime DEFAULT CURRENT_TIMESTAMP,
      reviewed_at datetime,
      reviewed_by bigint(20),
      PRIMARY KEY (id)
    ) $charset_collate;";
    
    require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
    dbDelta($sql);

    // Deletion tracking table
    $deletion_tracking_table = $wpdb->prefix . 'heirloom_deletion_tracking';
    $sql = "CREATE TABLE IF NOT EXISTS $deletion_tracking_table (
      id mediumint(9) NOT NULL AUTO_INCREMENT,
      post_id bigint(20) NOT NULL,
      deleted_at datetime DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY (id),
      KEY post_id (post_id)
    ) $charset_collate;";
    
    dbDelta($sql);

    // Social Interactions & Analytics tables (Pro feature)
    // Note: heirloom_likes and heirloom_comments tables are created by engagement addon
    
    // Image Views table (raw event log)
    $views_table = $wpdb->prefix . 'heirloom_image_views';
    $sql = "CREATE TABLE IF NOT EXISTS $views_table (
      id bigint(20) NOT NULL AUTO_INCREMENT,
      image_id bigint(20) NOT NULL,
      user_id bigint(20),
      viewer_type varchar(20) NOT NULL COMMENT 'user or share_link',
      share_id bigint(20),
      created_at datetime DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY (id),
      KEY image_id (image_id),
      KEY user_id (user_id),
      KEY viewer_type (viewer_type),
      KEY share_id (share_id),
      KEY created_at (created_at),
      KEY image_viewer (image_id, viewer_type)
    ) $charset_collate;";
    
    dbDelta($sql);
    
    // 4. Image Analytics table (denormalized summary)
    $analytics_table = $wpdb->prefix . 'heirloom_image_analytics';
    $sql = "CREATE TABLE IF NOT EXISTS $analytics_table (
      id bigint(20) NOT NULL AUTO_INCREMENT,
      image_id bigint(20) NOT NULL,
      created_at datetime DEFAULT CURRENT_TIMESTAMP,
      updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
      view_count bigint(20) DEFAULT 0,
      unique_viewer_count bigint(20) DEFAULT 0,
      like_count bigint(20) DEFAULT 0,
      comment_count bigint(20) DEFAULT 0,
      views_today bigint(20) DEFAULT 0,
      views_this_week bigint(20) DEFAULT 0,
      views_this_month bigint(20) DEFAULT 0,
      views_this_year bigint(20) DEFAULT 0,
      likes_today bigint(20) DEFAULT 0,
      likes_this_week bigint(20) DEFAULT 0,
      likes_this_month bigint(20) DEFAULT 0,
      likes_this_year bigint(20) DEFAULT 0,
      comments_today bigint(20) DEFAULT 0,
      comments_this_week bigint(20) DEFAULT 0,
      comments_this_month bigint(20) DEFAULT 0,
      comments_this_year bigint(20) DEFAULT 0,
      engagement_score float DEFAULT 0,
      engagement_trend varchar(20) COMMENT 'increasing, stable, decreasing',
      first_view datetime,
      last_viewed datetime,
      first_like datetime,
      last_like datetime,
      PRIMARY KEY (id),
      UNIQUE KEY image_id (image_id),
      KEY created_at (created_at),
      KEY updated_at (updated_at),
      KEY engagement_score (engagement_score),
      KEY view_count (view_count)
    ) $charset_collate;";
    
    dbDelta($sql);
    
    // 5. Album Analytics table (denormalized aggregation from images)
    $album_analytics_table = $wpdb->prefix . 'heirloom_album_analytics';
    $sql = "CREATE TABLE IF NOT EXISTS $album_analytics_table (
      id bigint(20) NOT NULL AUTO_INCREMENT,
      album_id bigint(20) NOT NULL,
      created_at datetime DEFAULT CURRENT_TIMESTAMP,
      updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
      view_count bigint(20) DEFAULT 0,
      like_count bigint(20) DEFAULT 0,
      comment_count bigint(20) DEFAULT 0,
      views_today bigint(20) DEFAULT 0,
      likes_today bigint(20) DEFAULT 0,
      comments_today bigint(20) DEFAULT 0,
      views_this_week bigint(20) DEFAULT 0,
      likes_this_week bigint(20) DEFAULT 0,
      comments_this_week bigint(20) DEFAULT 0,
      views_this_month bigint(20) DEFAULT 0,
      likes_this_month bigint(20) DEFAULT 0,
      comments_this_month bigint(20) DEFAULT 0,
      views_this_year bigint(20) DEFAULT 0,
      likes_this_year bigint(20) DEFAULT 0,
      comments_this_year bigint(20) DEFAULT 0,
      engagement_score float DEFAULT 0,
      engagement_trend varchar(20),
      image_count bigint(20) DEFAULT 0,
      PRIMARY KEY (id),
      UNIQUE KEY album_id (album_id),
      KEY created_at (created_at),
      KEY updated_at (updated_at),
      KEY engagement_score (engagement_score)
    ) $charset_collate;";
    
    dbDelta($sql);
    // Fallback: try direct creation if dbDelta didn't work
    if (!$wpdb->get_var("SHOW TABLES LIKE '$album_analytics_table'")) {
      // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Schema creation with predefined table name from wpdb->prefix
      $wpdb->query($sql);
    }
    
    // 6. User Analytics table
    $user_analytics_table = $wpdb->prefix . 'heirloom_user_analytics';
    $sql = "CREATE TABLE IF NOT EXISTS $user_analytics_table (
      id bigint(20) NOT NULL AUTO_INCREMENT,
      user_id bigint(20) NOT NULL,
      created_at datetime DEFAULT CURRENT_TIMESTAMP,
      updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
      view_count bigint(20) DEFAULT 0,
      like_count bigint(20) DEFAULT 0,
      comment_count bigint(20) DEFAULT 0,
      views_today bigint(20) DEFAULT 0,
      views_this_week bigint(20) DEFAULT 0,
      views_this_month bigint(20) DEFAULT 0,
      views_this_year bigint(20) DEFAULT 0,
      likes_today bigint(20) DEFAULT 0,
      likes_this_week bigint(20) DEFAULT 0,
      likes_this_month bigint(20) DEFAULT 0,
      likes_this_year bigint(20) DEFAULT 0,
      comments_today bigint(20) DEFAULT 0,
      comments_this_week bigint(20) DEFAULT 0,
      comments_this_month bigint(20) DEFAULT 0,
      comments_this_year bigint(20) DEFAULT 0,
      engagement_score float DEFAULT 0,
      engagement_trend varchar(20),
      PRIMARY KEY (id),
      UNIQUE KEY user_id (user_id),
      KEY created_at (created_at),
      KEY updated_at (updated_at),
      KEY engagement_score (engagement_score)
    ) $charset_collate;";;
    
    dbDelta($sql);
    // Fallback: try direct creation if dbDelta didn't work
    if (!$wpdb->get_var("SHOW TABLES LIKE '$user_analytics_table'")) {
      // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Schema creation with predefined table name from wpdb->prefix
      $wpdb->query($sql);
    }
    
    // Ensure all columns exist (migration for older tables)
    $required_columns = [
      'view_count', 'like_count', 'comment_count',
      'views_today', 'views_this_week', 'views_this_month', 'views_this_year',
      'likes_today', 'likes_this_week', 'likes_this_month', 'likes_this_year',
      'comments_today', 'comments_this_week', 'comments_this_month', 'comments_this_year',
      'engagement_score', 'engagement_trend'
    ];
    
    $migrations_run = 0;
    foreach ($required_columns as $col) {
      $col_exists = $wpdb->get_var("SHOW COLUMNS FROM $user_analytics_table WHERE Field = '$col'");
      if (!$col_exists) {
        $migrations_run++;
        if ($col === 'engagement_score') {
          $wpdb->query("ALTER TABLE $user_analytics_table ADD COLUMN `$col` float DEFAULT 0");
        } elseif ($col === 'engagement_trend') {
          $wpdb->query("ALTER TABLE $user_analytics_table ADD COLUMN `$col` varchar(20)");
        } else {
          $wpdb->query("ALTER TABLE $user_analytics_table ADD COLUMN `$col` bigint(20) DEFAULT 0");
        }
      }
    }
    if ($migrations_run > 0) {
    }
    
    // Create indexes using dbDelta for WordPress compatibility
    require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
    $sql = "CREATE INDEX idx_heirgapr_year ON {$wpdb->postmeta} (meta_key, meta_value(10))";
    dbDelta($sql);
  }

  /**
   * Get absolute path to protected media root (originals, inbox, logs)
   * All protected files stored in /uploads/heirloom-gallery with .htaccess protection on subdirs
   * Gallery-thumbs is PUBLIC (accessible for image display, protected only by hash-based filenames)
   * SECURITY NOTE: .htaccess denies direct HTTP access to originals/inbox/logs; 
   * files served through serve-image.php with access control verification
   */
  public static function priv_root_abs() {
    $upload_dir = wp_upload_dir();
    $dir = $upload_dir['basedir'] . '/' . self::PRIV_ROOT;
    if (!is_dir($dir)) wp_mkdir_p($dir);

    // Create protected subdirectories with individual .htaccess protection
    foreach ([self::INBOX_DIR, self::ORIG_DIR, self::LOGS_DIR] as $sub) {
      $p = $dir . '/' . $sub;
      if (!is_dir($p)) wp_mkdir_p($p);
      
      // Add .htaccess to each protected subdirectory
      $ht = $p . '/.htaccess';
      if (!file_exists($ht)) {
        WP_Filesystem();
        global $wp_filesystem;
        if ($wp_filesystem instanceof WP_Filesystem_Direct) {
          $wp_filesystem->put_contents($ht, "Deny from all\n", FS_CHMOD_FILE);
        }
      }
    }
    return $dir;
  }

  /**
   * Get absolute path to protected media root (check-only, no creation)
   */
  public static function priv_root_abs_check_only() {
    $upload_dir = wp_upload_dir();
    return $upload_dir['basedir'] . '/' . self::PRIV_ROOT;
  }

  /**
   * Get absolute path to inbox directory
   */
  public static function inbox_abs() {
    return self::priv_root_abs() . '/' . self::INBOX_DIR;
  }

  /**
   * Get absolute path to originals directory
   */
  public static function originals_abs() {
    return self::priv_root_abs() . '/' . self::ORIG_DIR;
  }

  /**
   * Get absolute path to logs directory
   */
  public static function logs_abs() {
    return self::priv_root_abs() . '/' . self::LOGS_DIR;
  }

  /**
   * Get absolute path to public thumbnails directory
   * Stores obfuscated (hashed) thumbnail filenames in /uploads/heirloom-gallery/gallery-thumbs/
   * Prevents LiteSpeed from intercepting/compressing them
   */
  public static function public_thumbs_abs() {
    $upload_dir = wp_upload_dir();
    $dir = $upload_dir['basedir'] . '/heirloom-gallery/' . self::PUBLIC_THUMBS_DIR;
    if (!is_dir($dir)) wp_mkdir_p($dir);

    // Disable directory listing for security (just like before)
    $ht = $dir . '/.htaccess';
    if (!file_exists($ht)) {
      WP_Filesystem();
      global $wp_filesystem;
      if ($wp_filesystem instanceof WP_Filesystem_Direct) {
        $wp_filesystem->put_contents($ht, "Options -Indexes\n", FS_CHMOD_FILE);
      }
    }

    // Create index.php to prevent directory access
    $index = $dir . '/index.php';
    if (!file_exists($index)) {
      WP_Filesystem();
      global $wp_filesystem;
      if ($wp_filesystem instanceof WP_Filesystem_Direct) {
        $wp_filesystem->put_contents($index, "<?php // Silence is golden\n", FS_CHMOD_FILE);
      }
    }

    return $dir;
  }

  /**
   * Get upgrade URL
   * Returns main addons page where users can learn about and upgrade to available add-ons
   * 
   * @return string URL for upgrade/addons page
   */
  /**
   * Addon product URLs for upselling when addons are not active
   * WP.org compliant - just metadata about where to purchase addons
   */
  private static $addon_urls = [
    'engagement' => 'https://checkout.freemius.com/product/36370/',
    'custom_fields' => 'https://checkout.freemius.com/product/35405/',
  ];

  /**
   * Get the URL for a specific addon
   */
  public static function get_addon_url($addon_key) {
    return self::$addon_urls[$addon_key] ?? 'https://wpheirloom.com/addons/';
  }

  /**
   * Get the main addons/upgrade page URL
   */
  public static function get_upgrade_url() {
    return 'https://wpheirloom.com/addons/';
  }

  /**
   * Get limit for feature (albums, people, etc.)
   * All users get unlimited access (no pro/free distinction)
   */
  public static function get_limit($limit) {
    return 999999; // No limits for anyone
  }

  /**
   * Get current counts object for passing to JavaScript
   * No artificial limits - users can create unlimited albums and add unlimited people
   */
  public static function get_initial_limits() {
    // Count albums from custom post type (not taxonomy)
    $current_albums_obj = wp_count_posts('heirgapr_album');
    $current_albums = isset($current_albums_obj->publish) ? $current_albums_obj->publish : 0;
    
    // Count people from custom post type (not taxonomy)
    $current_people_obj = wp_count_posts('heirgapr_person');
    $current_people = isset($current_people_obj->publish) ? $current_people_obj->publish : 0;
    
    return [
      'currentAlbums' => (int)$current_albums,
      'currentPeople' => (int)$current_people,
    ];
  }

  /**
   * Get the actual server file upload limit in MB
   * 
   * Reads upload_max_filesize and post_max_size from PHP ini settings
   * Returns the minimum of the two (whichever is more restrictive)
   * 
   * @return int Maximum file size in MB
   */
  public static function get_server_file_size_limit() {
    $upload_max_str = ini_get('upload_max_filesize');
    $post_max_str = ini_get('post_max_size');
    
    HEIRGAPR_Logger::log('[get_server_file_size_limit] Raw values: upload_max_filesize=' . $upload_max_str . ', post_max_size=' . $post_max_str);
    
    $upload_max_mb = HEIRGAPR_Files::parse_size_string($upload_max_str);
    $post_max_mb = HEIRGAPR_Files::parse_size_string($post_max_str);
    
    $limit = min($upload_max_mb, $post_max_mb);
    
    HEIRGAPR_Logger::log('[get_server_file_size_limit] Parsed: upload_max_filesize=' . $upload_max_mb . 'MB, post_max_size=' . $post_max_mb . 'MB, returning limit=' . $limit . 'MB');
    
    return (int)$limit;
  }

  /**
   * Register custom post type for gallery images
   */
  public static function register_post_type() {
    register_post_type('heirloom_image', [
      'labels' => [
        'name' => 'Gallery Images',
        'singular_name' => 'Gallery Image',
      ],
      'public' => false,
      'show_ui' => false,
      'show_in_rest' => false,
      'show_in_menu' => false,
      'has_archive' => false,
      'supports' => ['title', 'custom-fields'],
      'rewrite' => false,
      'can_export' => true,
      'capabilities' => [
        'create_posts' => false,
        'delete_post' => false,
        'delete_posts' => false,
        'delete_others_posts' => false,
        'edit_post' => false,
        'edit_posts' => false,
        'edit_others_posts' => false,
        'publish_posts' => false,
        'read_post' => false,
        'read_private_posts' => false,
      ],
      'map_meta_cap' => false,
    ]);
  }

  /**
   * Register rewrite rules for /media/view/ endpoint
   */
  public static function rewrite() {
    try {
      add_rewrite_rule('^media/view/([0-9]+)/?$', 'index.php?heirgapr_media_view=1&heirgapr_id=$matches[1]', 'top');
    } catch (Throwable $e) {
    }
    
    try {
      add_rewrite_tag('%heirgapr_media_view%', '1');
    } catch (Throwable $e) {
    }
    
    try {
      add_rewrite_tag('%heirgapr_id%', '([0-9]+)');
    } catch (Throwable $e) {
    }
  }

  /**
   * Register custom query variables for share links and media serving
   */
  public static function add_custom_query_vars($vars) {
    $vars[] = 'heirloom_view';
    $vars[] = 'heirloom_hash';
    $vars[] = 'heirgapr_media_view';
    $vars[] = 'heirgapr_id';
    return $vars;
  }

  /**
   * Flush rewrite rules if version changed
   */
  public static function flush_rewrite_if_needed() {
    $stored = get_option('heirgapr_rewrite_ver');
    $current = self::get_version();
    
    if ($stored !== $current || empty($stored)) {
      flush_rewrite_rules(false);
      update_option('heirgapr_rewrite_ver', $current);
    }
  }

  /**
   * Handle /media/view/ requests to serve private images
   * Works both with rewrite rules and without (fallback URL parsing)
   */
  public static function handle_media_view() {
    // Check via rewrite rule (if enabled)
    $id = (int)get_query_var('heirgapr_id');
    
    // Fallback: parse from REQUEST_URI if rewrite rule didn't work
    if ($id < 1 && !empty($_SERVER['REQUEST_URI'])) {
      $uri = sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI']));
      // Match /media/view/123 or /h/media/view/123 patterns
      if (preg_match('#/media/view/(\d+)#', $uri, $matches)) {
        $id = (int)$matches[1];
      }
    }
    
    if ($id < 1) { 
      return; // Not a media view request
    }

    $size = sanitize_key(wp_unslash($_GET['size'] ?? 'thumb')); // thumb|full
    $download = isset($_GET['download']) && sanitize_text_field(wp_unslash($_GET['download'])) === '1';

    // Check if this is a public share link
    $view_param = null;
    $hash_param = null;
    
    if (!empty($_SERVER['QUERY_STRING'])) {
      $sanitized_query = sanitize_text_field(wp_unslash($_SERVER['QUERY_STRING']));
      parse_str($sanitized_query, $params);
      $view_param = isset($params['view']) ? sanitize_key($params['view']) : null;
      $hash_param = isset($params['hash']) ? sanitize_text_field($params['hash']) : null;
    }

    // Public share: verify share hash
    if ($view_param === 'pa' && $hash_param) {
      global $wpdb;
      $share = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}heirloom_shares WHERE share_hash = %s AND is_active = 1",
        $hash_param
      ));

      if (!$share || ($share->expires_at && strtotime($share->expires_at) < time())) {
        status_header(403);
        exit;
      }
    } else {
      // Private access: user must be logged in
      if (!is_user_logged_in()) {
        status_header(401);
        exit;
      }
    }

    // Get image post
    $image = get_post($id);
    if (!$image || $image->post_type !== 'heirloom_image') {
      status_header(404);
      exit;
    }

    // Get file path
    if ($size === 'thumb') {
      // Thumbnails now use hash-based direct files
      $thumb_hash = get_post_meta($id, self::META_THUMB_HASH, true);
      if (!$thumb_hash) {
        status_header(404);
        exit;
      }
      // Use global helper function for thumbnail directory
      $file_path = heirgapr_get_thumbs_dir() . '/' . $thumb_hash . '.jpg';
    } else {
      $file_path = get_post_meta($id, self::META_O, true);
    }

    if (!$file_path || !file_exists($file_path)) {
      status_header(404);
      exit;
    }

    // Serve file
    $filename = sanitize_file_name(basename($file_path));
    header('Content-Type: image/jpeg');
    header('Content-Length: ' . filesize($file_path));
    
    if ($download) {
      header('Content-Disposition: attachment; filename="' . $filename . '"');
    } else {
      header('Content-Disposition: inline; filename="' . $filename . '"');
    }
    
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- Binary file output requires readfile()
    readfile($file_path);
    exit;
  }

  public static function sc_gallery() {
    // TODO: Move from original heirloom.php
    return '<p>Gallery shortcode - to be implemented</p>';
  }

  public static function sc_admin_dashboard() {
    // TODO: Move from original heirloom.php
    return '<p>Dashboard shortcode - to be implemented</p>';
  }

  /**
   * Load plugin CSS and JS dependencies
   * Called on all pages to ensure assets load regardless of where they're needed
   */
  public static function load_plugin_styles() {
    // Get plugin root URL - use the constant defined in heirloom-gallery.php
    $plugin_root = HEIRGAPR_PLUGIN_URL;

    // 1. Heirloom UI CSS
    if (!wp_style_is('heirgapr-ui', 'enqueued')) {
      wp_enqueue_style(
        'heirgapr-ui',
        $plugin_root . 'fg-ui/fg-ui.css',
        [],
        self::get_version()
      );
    }
    
    // 2. Heirloom UI JS
    if (!wp_script_is('heirgapr-ui', 'enqueued')) {
      wp_enqueue_script(
        'heirgapr-ui',
        $plugin_root . 'fg-ui/fg-ui.js',
        [],
        self::get_version(),
        true
      );
    }

    // 3. Gallery CSS (depends on heirgapr-ui)
    if (!wp_style_is('heirgapr-gallery', 'enqueued')) {
      wp_enqueue_style(
        'heirgapr-gallery',
        $plugin_root . 'gallery.css',
        ['heirgapr-ui'],
        self::get_version()
      );
    }

    // 4. Gallery JS
    if (!wp_script_is('heirgapr-gallery', 'enqueued')) {
      wp_enqueue_script(
        'heirgapr-gallery',
        $plugin_root . 'gallery.js',
        [],
        self::get_version(),
        true
      );
    }

    // 5. Localize script with nonce and globals - critical for AJAX calls including uploads
    // This must happen in load_plugin_styles() to work on BOTH admin and frontend
    self::localize_gallery_script();
  }

  /**
   * Localize gallery.js script with necessary data (nonce, ajax URL, user info)
   * Called from load_plugin_styles() and shortcodes to ensure it works on both admin and frontend
   */
  public static function localize_gallery_script() {
    // Only localize once
    if (did_action('heirgapr_localize_gallery_script')) {
      return;
    }
    do_action('heirgapr_localize_gallery_script');

    $current_user_id = get_current_user_id();
    $user_role = $current_user_id ? HEIRGAPR_Auth::get_user_role($current_user_id) : 'none';
    $user_capabilities = $current_user_id ? HEIRGAPR_Auth::get_capabilities($current_user_id) : [];
    
    // Build effective capabilities for current user (role defaults + custom overrides)
    $role_defaults = self::ROLE_CAPABILITY_DEFAULTS[$user_role] ?? [];
    $effective_capabilities = array_merge($role_defaults, $user_capabilities);
    
    // URL for addons page
    $upgrade_url = 'https://wpheirloom.com/addons/';
    HEIRGAPR_Logger::log('[localize_gallery_script] Localizing upgradeUrl: ' . $upgrade_url);
    HEIRGAPR_Logger::log('[localize_gallery_script] is_admin: ' . (is_admin() ? 'true' : 'false'));
    HEIRGAPR_Logger::log('[localize_gallery_script] current_user_can(manage_options): ' . (current_user_can('manage_options') ? 'true' : 'false'));
    
    $heirgapr_enable_sharing = get_option('heirgapr_enable_sharing', '1');
    $sharing_enabled_bool = $heirgapr_enable_sharing === '1';
    HEIRGAPR_Logger::log('[localize_gallery_script] heirgapr_enable_sharing option value: ' . var_export($heirgapr_enable_sharing, true));
    HEIRGAPR_Logger::log('[localize_gallery_script] sharingEnabled boolean: ' . var_export($sharing_enabled_bool, true));
    
    // Get current user's restrictions
    $current_user_id = get_current_user_id();
    $is_user_restricted = HEIRGAPR_Auth::is_user_restricted($current_user_id);
    $user_collections = [];
    if ($is_user_restricted) {
      $user_collections_meta = get_user_meta($current_user_id, HEIRGAPR_Core::META_USER_RESTRICTIONS, true);
      $user_collections = $user_collections_meta ? (array)$user_collections_meta : [];
    }
    
    wp_localize_script(
        'heirgapr-gallery',
        'heirgaprDashboard',
        [
            'ajax' => admin_url('admin-ajax.php'),
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => is_user_logged_in() ? wp_create_nonce('heirgapr_admin_nonce') : wp_create_nonce('heirgapr_public_nonce'),
            'accessRequestNonce' => wp_create_nonce('heirgapr_public_nonce'),
            'mediaBase' => site_url('/media/view/'),
            'isAdmin' => current_user_can('manage_options'),
            'canMakeUpgrade' => current_user_can('manage_options'),
            'isPro' => true,
            'isEngagementAddonActive' => (bool)get_option('heirgapr_engagement_addon_active', false),
            'upgradeUrl' => esc_url($upgrade_url),
            'imagesPerLoad' => intval(get_option('heirgapr_images_per_load', 60)),
            'analyticsItemsPerLoad' => intval(get_option('heirgapr_analytics_items_per_load', 25)),
            'analyticsLastUpdated' => (int) get_option('heirgapr_analytics_last_updated', null),
            'maxCustomFields' => self::MAX_CUSTOM_FIELDS,
            'limits' => self::get_initial_limits(),
            'roleDisplayNames' => self::get_role_display_names(),
            'roleDescriptions' => self::get_role_descriptions(),
            'roleCapabilityDefaults' => self::ROLE_CAPABILITY_DEFAULTS,
            'capabilityDisplayNames' => self::get_capability_display_names(),
            'customizableCapabilities' => self::get_customizable_capabilities(),
            'userRole' => $user_role,
            'userCapabilities' => $effective_capabilities,
            'canDeleteUsers' => current_user_can('delete_users'),
            'sharesPaused' => (bool)get_option('HEIRGAPR_Shares_paused', false),
            'sharingEnabled' => get_option('heirgapr_enable_sharing', '1') === '1',
            'loginUrl' => wp_login_url(),
            'ajaxHandlers' => self::AJAX_HANDLERS,
            'modalTypes' => self::MODAL_TYPES,
            'currentUserId' => $current_user_id,
            'isUserRestricted' => $is_user_restricted,
            'userCollections' => $user_collections,
            // Gallery.js i18n strings
            'i18n' => [
                // General
                'loadingCheckout' => __('Loading checkout...', 'heirloom-gallery'),
                'sendRequest' => __('Send Request', 'heirloom-gallery'),
                'sending' => __('Sending...', 'heirloom-gallery'),
                'networkError' => __('Network error', 'heirloom-gallery'),
                'serverError' => __('Server error. Please try again.', 'heirloom-gallery'),
                'somethingWentWrong' => __('Something went wrong. Please try again.', 'heirloom-gallery'),
                'unexpectedError' => __('An unexpected error occurred', 'heirloom-gallery'),
                'unauthorized' => __('Unauthorized', 'heirloom-gallery'),
                'sessionExpired' => __('Your session has expired. Please log in again.', 'heirloom-gallery'),
                'pleaseLogIn' => __('You must be logged in to perform this action', 'heirloom-gallery'),
                'permissionDenied' => __('You do not have permission to perform this action', 'heirloom-gallery'),
                
                // Image Access & Sharing
                'shareInvalid' => __('The share link is no longer valid.', 'heirloom-gallery'),
                'shareExpired' => __('The share link has expired and is no longer available.', 'heirloom-gallery'),
                'imageNotInShare' => __('This image is not included in the shared album.', 'heirloom-gallery'),
                'sharingDisabled' => __('Sharing is currently disabled.', 'heirloom-gallery'),
                'imageNotFound' => __('Image not found', 'heirloom-gallery'),
                
                // Forms & Validation
                'requiredFields' => __('Please fill in all required fields (marked with *)', 'heirloom-gallery'),
                'emailRequired' => __('Email address is required.', 'heirloom-gallery'),
                'invalidEmail' => __('Please enter a valid email address (e.g., user@example.com).', 'heirloom-gallery'),
                'roleRequired' => __('Please select a role.', 'heirloom-gallery'),
                'failedToAddUser' => __('Failed to add user', 'heirloom-gallery'),
                // Add User form fields
                'emailAddress' => __('Email Address', 'heirloom-gallery'),
                'firstName' => __('First Name', 'heirloom-gallery'),
                'lastName' => __('Last Name', 'heirloom-gallery'),
                'role' => __('Role', 'heirloom-gallery'),
                'roleStandardDesc' => __('Standard — View, like, comment, share', 'heirloom-gallery'),
                'roleManagerDesc' => __('Manager — Upload, edit, delete, manage albums', 'heirloom-gallery'),
                'roleAdminDesc' => __('Admin — Full control of gallery and members', 'heirloom-gallery'),
                'chooseAccessLevel' => __('Choose the level of access this user will have', 'heirloom-gallery'),
                'requestSent' => __('Your request has been sent! We\'ll be in touch soon.', 'heirloom-gallery'),
                'errorSubmitting' => __('Error submitting request. Please try again.', 'heirloom-gallery'),
                'albumsUpdated' => __('Albums updated', 'heirloom-gallery'),
                'peopleUpdated' => __('People updated', 'heirloom-gallery'),
                'failedToSave' => __('Failed to save', 'heirloom-gallery'),
                'failedToReset' => __('Failed to reset', 'heirloom-gallery'),
                'failedToLoadCapabilities' => __('Failed to load capabilities', 'heirloom-gallery'),
                'resetToDefaults' => __('Reset to defaults', 'heirloom-gallery'),
                'roleUpdated' => __('Role updated successfully!', 'heirloom-gallery'),
                'userAdded' => __('User added successfully', 'heirloom-gallery'),
                'userDeleted' => __('User deleted successfully!', 'heirloom-gallery'),
                'userActivated' => __('User activated successfully', 'heirloom-gallery'),
                'userDeactivated' => __('User deactivated successfully', 'heirloom-gallery'),
                'settingsSaved' => __('Settings saved!', 'heirloom-gallery'),
                'settingsError' => __('Error saving settings', 'heirloom-gallery'),
                'galleryPublic' => __('Gallery is now public', 'heirloom-gallery'),
                'galleryPrivate' => __('Gallery is now private', 'heirloom-gallery'),
                'sharingEnabled' => __('Sharing enabled', 'heirloom-gallery'),
                'sharingDisabled' => __('Sharing disabled', 'heirloom-gallery'),
                
                // Images & Media
                'noFilesToProcess' => __('No files to process', 'heirloom-gallery'),
                'imageRestored' => __('Image restored!', 'heirloom-gallery'),
                'failedToRestore' => __('Failed to restore image', 'heirloom-gallery'),
                'imagePermanentlyDeleted' => __('Image permanently deleted', 'heirloom-gallery'),
                'failedToDeleteImage' => __('Failed to delete image', 'heirloom-gallery'),
                'networkErrorRotating' => __('Network error rotating image', 'heirloom-gallery'),
                'imageMetadataSaved' => __('Image metadata saved successfully!', 'heirloom-gallery'),
                'networkErrorSavingMetadata' => __('Network error saving metadata', 'heirloom-gallery'),
                
                // Sharing & Links
                'onlyAuthenticatedCanShare' => __('Only authenticated users can create shares', 'heirloom-gallery'),
                'sharingCurrentlyPaused' => __('Sharing is currently paused', 'heirloom-gallery'),
                'shareLinkCopied' => __('Link copied to clipboard!', 'heirloom-gallery'),
                'shareNotAvailable' => __('Web Share not available on this device', 'heirloom-gallery'),
                'shareCreationFailed' => __('Failed to create share', 'heirloom-gallery'),
                'errorCreatingShare' => __('Error creating share', 'heirloom-gallery'),
                'shareDeactivated' => __('Share deactivated', 'heirloom-gallery'),
                'shareReactivated' => __('Share reactivated', 'heirloom-gallery'),
                'errorRevokingShare' => __('Error revoking share', 'heirloom-gallery'),
                'sharesRemoved' => __('All shares removed', 'heirloom-gallery'),
                'errorRemovingShares' => __('Error removing shares', 'heirloom-gallery'),
                'errorTogglingShare' => __('Error toggling sharing', 'heirloom-gallery'),
                
                // Albums
                'creating' => __('Creating...', 'heirloom-gallery'),
                'albumUpdated' => __('Album updated successfully', 'heirloom-gallery'),
                'albumCreated' => __('Album created successfully', 'heirloom-gallery'),
                'albumDeleted' => __('Album deleted successfully', 'heirloom-gallery'),
                'failedToDeleteAlbum' => __('Failed to delete album', 'heirloom-gallery'),
                'errorLoadingAlbumDetails' => __('Error loading album details', 'heirloom-gallery'),
                'errorLoadingAlbumImages' => __('Error loading album images', 'heirloom-gallery'),
                'errorSavingCoverImage' => __('Error saving cover image', 'heirloom-gallery'),
                'errorLoadingAlbums' => __('Error loading albums', 'heirloom-gallery'),
                
                // Collections
                'collectionUpdated' => __('Collection updated successfully', 'heirloom-gallery'),
                'collectionCreated' => __('Collection created successfully', 'heirloom-gallery'),
                'collectionDeleted' => __('Collection deleted successfully', 'heirloom-gallery'),
                
                // People/Persons
                'personAdded' => __('Person added successfully', 'heirloom-gallery'),
                'personUpdated' => __('Person updated successfully', 'heirloom-gallery'),
                'personDeleted' => __('Person deleted successfully', 'heirloom-gallery'),
                'personRenamed' => __('Person renamed successfully', 'heirloom-gallery'),
                'savePersonFirst' => __('Save the person first, then you can set their avatar', 'heirloom-gallery'),
                'avatarUpdated' => __('Avatar updated', 'heirloom-gallery'),
                'failedToSaveAvatar' => __('Failed to save avatar', 'heirloom-gallery'),
                'errorSavingAvatar' => __('Error saving avatar', 'heirloom-gallery'),
                'avatarResetToDefault' => __('Avatar reset to default', 'heirloom-gallery'),
                'failedToResetAvatar' => __('Failed to reset avatar', 'heirloom-gallery'),
                'errorResettingAvatar' => __('Error resetting avatar', 'heirloom-gallery'),
                
                // Admin & Setup
                'setupWizardReset' => __('Setup wizard reset. Page reloading...', 'heirloom-gallery'),
                'errorResettingWizard' => __('Error resetting wizard', 'heirloom-gallery'),
                'pleaseSelectJsonFile' => __('Please select a JSON file', 'heirloom-gallery'),
                'invalidJsonFile' => __('Please select a valid JSON file (.json)', 'heirloom-gallery'),
                'invalidExportStructure' => __('Invalid export file structure', 'heirloom-gallery'),
                'importingImages' => __('Importing images...', 'heirloom-gallery'),
                'importSuccessful' => __('Successfully imported all images!', 'heirloom-gallery'),
                'noImagesCouldImport' => __('No images could be imported. Check that files exist in originals/ directory.', 'heirloom-gallery'),
                'importFailed' => __('Import failed', 'heirloom-gallery'),
                'networkErrorDuringImport' => __('Network error during import', 'heirloom-gallery'),
                'clearing' => __('Clearing...', 'heirloom-gallery'),
                'clearedSuccessfully' => __('Cleared successfully', 'heirloom-gallery'),
                'clearedWithWarnings' => __('Cleared with warnings (check console)', 'heirloom-gallery'),
                'clearFailed' => __('Clear failed', 'heirloom-gallery'),
                'networkErrorDuringClear' => __('Network error during clear operation', 'heirloom-gallery'),
                
                // Fields & Collections
                'fieldCreated' => __('Field created', 'heirloom-gallery'),
                'fieldUpdated' => __('Field updated successfully', 'heirloom-gallery'),
                'fieldUpdatedWithReorderFailed' => __('Field updated (reorder failed)', 'heirloom-gallery'),
                'fieldDeleted' => __('Field deleted successfully', 'heirloom-gallery'),
                'errorCreatingField' => __('Error creating field', 'heirloom-gallery'),
                'errorUpdatingField' => __('Error updating field', 'heirloom-gallery'),
                'errorDeletingField' => __('Error deleting field', 'heirloom-gallery'),
                'errorReorderingFields' => __('Error reordering fields', 'heirloom-gallery'),
                'fieldOrderSaved' => __('Field order saved', 'heirloom-gallery'),
                'fieldOrderResetToDefaults' => __('Reset to default visibility and field order', 'heirloom-gallery'),
                'fieldVisibilityChanged' => __('Field visibility changed', 'heirloom-gallery'),
                'errorUpdatingFieldVisibility' => __('Error updating field visibility', 'heirloom-gallery'),
                'invalidServerResponse' => __('Invalid response from server', 'heirloom-gallery'),
                
                // Collections/Groups
                'collectionCreated' => __('Collection created successfully', 'heirloom-gallery'),
                'collectionUpdated' => __('Collection updated successfully', 'heirloom-gallery'),
                'collectionDeleted' => __('Collection deleted successfully', 'heirloom-gallery'),
                'errorLoadingCollection' => __('Error loading collection details', 'heirloom-gallery'),
                
                // Access Requests
                'selectRole' => __('Please select a role', 'heirloom-gallery'),
                'accessApproved' => __('Access request approved! User account created.', 'heirloom-gallery'),
                'failedToApprove' => __('Failed to approve', 'heirloom-gallery'),
                'accessDenied' => __('Access request denied', 'heirloom-gallery'),
                'failedToDeny' => __('Failed to deny', 'heirloom-gallery'),
                
                // Selection & Bulk Actions
                'imagesSelected' => __('images selected. Total:', 'heirloom-gallery'),
                'selectActionAbove' => __('Image(s) selected. Choose an action above or clear selection.', 'heirloom-gallery'),
                'errorPerformingBulkAction' => __('Error performing bulk action', 'heirloom-gallery'),
                
                // Buttons & Actions
                'clearCover' => __('↺ Clear Cover', 'heirloom-gallery'),
                'disableSharing' => __('Disable Sharing', 'heirloom-gallery'),
                'enableSharing' => __('Enable Sharing', 'heirloom-gallery'),
                'delete' => __('Delete', 'heirloom-gallery'),
                'hideDetails' => __('Hide Details', 'heirloom-gallery'),
                'showDetails' => __('Show Details', 'heirloom-gallery'),
                'restore' => __('Restore', 'heirloom-gallery'),
                'permanentlyDelete' => __('Permanently Delete', 'heirloom-gallery'),
                
                // Forms & Placeholders
                'albumName' => __('Album name', 'heirloom-gallery'),
                'albumDescription' => __('Album description...', 'heirloom-gallery'),
                'noCoverSelected' => __('No Cover Selected', 'heirloom-gallery'),
                'noCover' => __('No Cover', 'heirloom-gallery'),
                'clickToEnlarge' => __('Click to enlarge', 'heirloom-gallery'),
                'searchItems' => __('Search items...', 'heirloom-gallery'),
                'exampleFamilyVacation' => __('e.g., Family Vacation', 'heirloom-gallery'),
                
                // Empty States & Loading
                'noItemsSelected' => __('No items selected', 'heirloom-gallery'),
                'noItemsFound' => __('No items found', 'heirloom-gallery'),
                'loading' => __('Loading...', 'heirloom-gallery'),
                'noAlbumsYet' => __('No albums yet', 'heirloom-gallery'),
                'noPeopleYet' => __('No people yet', 'heirloom-gallery'),
                'noPendingRequests' => __('No pending access requests', 'heirloom-gallery'),
                'noEngagementImages' => __('No images with engagement for this period', 'heirloom-gallery'),
                'noEngagementAlbums' => __('No albums with engagement for this period', 'heirloom-gallery'),
                'noEngagementUsers' => __('No user engagement for this period', 'heirloom-gallery'),
                
                // Error Messages (General)
                'errorLoadingAlbums' => __('Error loading albums', 'heirloom-gallery'),
                'errorLoadingPeople' => __('Error loading people', 'heirloom-gallery'),
                'authenticationError' => __('Authentication error. Please log in again.', 'heirloom-gallery'),
                'errorLoadingItems' => __('Error loading items', 'heirloom-gallery'),
                
                // Export & Import
                'exporting' => __('Exporting...', 'heirloom-gallery'),
                'uploadResults' => __('✓ Upload Results', 'heirloom-gallery'),
                'processingComplete' => __('✓ Processing complete!', 'heirloom-gallery'),
                'errorDuringExport' => __('Error during export', 'heirloom-gallery'),
                'exportFailed' => __('Export failed', 'heirloom-gallery'),
                
                // Sort & Filter
                'newest' => __('Newest', 'heirloom-gallery'),
                'oldest' => __('Oldest', 'heirloom-gallery'),
                'yearNewest' => __('Year (Newest)', 'heirloom-gallery'),
                'yearOldest' => __('Year (Oldest)', 'heirloom-gallery'),
                'sort' => __('Sort', 'heirloom-gallery'),
                'size' => __('Size', 'heirloom-gallery'),
                
                // Engagement UI
                'likesComments' => __('♡ Likes · 💬 Comments', 'heirloom-gallery'),
                'likeComment' => __('♡ Like · 💬 Comment', 'heirloom-gallery'),
                'featureNotAvailable' => __('Feature not available', 'heirloom-gallery'),
                'enableEngagementAddon' => __('Enable with Engagement Add-On', 'heirloom-gallery'),
                
                // User Management
                'editCapabilities' => __('Edit Capabilities', 'heirloom-gallery'),
                'deleteUser' => __('Delete User', 'heirloom-gallery'),
                'blockUser' => __('Block User', 'heirloom-gallery'),
                'unblockUser' => __('Unblock User', 'heirloom-gallery'),
                'trash' => __('Trash', 'heirloom-gallery'),
                
                // Progress & Status
                'processing' => __('Processing', 'heirloom-gallery'),
                'processingOf' => __('Processing', 'heirloom-gallery'),
                'startingDots' => __('Starting...', 'heirloom-gallery'),
                'uploading' => __('Uploading...', 'heirloom-gallery'),
                'clearing' => __('Clearing...', 'heirloom-gallery'),
                'lastUpdated' => __('Last updated:', 'heirloom-gallery'),
                'lastUpdatedNever' => __('Last updated: never', 'heirloom-gallery'),
                'pageOf' => __('Page', 'heirloom-gallery'),
                'of' => __('of', 'heirloom-gallery'),
                'perPage' => __('per page', 'heirloom-gallery'),
                
                // Manager UI
                'availableItems' => __('Available Items', 'heirloom-gallery'),
                'addNewItem' => __('Add New', 'heirloom-gallery'),
                'addNewAlbum' => __('Add New Album', 'heirloom-gallery'),
                'addNewPerson' => __('Add New Person', 'heirloom-gallery'),
                
                // Upload & Processing
                'imported' => __('Imported', 'heirloom-gallery'),
                'duplicates' => __('Duplicates', 'heirloom-gallery'),
                'errors' => __('Errors', 'heirloom-gallery'),
                'processingComplete' => __('✓ Processing complete!', 'heirloom-gallery'),
                'uploadComplete' => __('Upload Complete', 'heirloom-gallery'),
                'uploadQueue' => __('Upload Queue', 'heirloom-gallery'),
                
                // Timestamps & Sorting
                'clickToRefresh' => __('Click to refresh analytics', 'heirloom-gallery'),
                'clickToEnlargeImage' => __('Click to enlarge', 'heirloom-gallery'),
                'ascendingOrder' => __('▲', 'heirloom-gallery'),
                'descendingOrder' => __('▼', 'heirloom-gallery'),
                
                // Server Errors
                'serverError' => __('Server error. Please try again.', 'heirloom-gallery'),
                'serverErrorLoading' => __('Server error loading users. Please try again.', 'heirloom-gallery'),
            ],
        ]
    );

    // Only localize HEIRLOOM_LIMITS if NOT in public access mode
    // In public access mode (share pages), the shortcode defines it with all public access properties
    // On other pages, we need this localization to provide the initial limits
    $view_param = isset($_GET['heirloom_view']) ? sanitize_text_field(wp_unslash($_GET['heirloom_view'])): null;
    $is_public_share = (!empty($view_param) && $view_param === 'pa');

    if (!$is_public_share) {
      wp_localize_script(
          'heirgapr-gallery',
          'HEIRLOOM_LIMITS',
          self::get_initial_limits()
      );
    }
  }

  public static function enqueue_front() {
    global $post;
    
    // Load core styles and scripts on all pages
    // This also localizes the heirgapr-gallery script with nonce and globals
    self::load_plugin_styles();
    if (!$post) {
      return;
    }
    
$has_shortcode = (has_shortcode($post->post_content, 'HEIRGAPR_Gallery') ||
                      has_shortcode($post->post_content, 'HEIRGAPR_Dashboard'));
    
    // Also check if this is the gallery page (dynamically injected)
    $gallery_page_id = get_option('HEIRGAPR_Gallery_page_id', '');
    $is_gallery_page = (!empty($gallery_page_id) && get_the_ID() === (int)$gallery_page_id);
    
    if (!$has_shortcode && !$is_gallery_page) {
      return;
    }

    // Get plugin root URL
    $plugin_root = plugin_dir_url(dirname(__FILE__));

    // Dashboard JS (admin dashboard)
    wp_enqueue_script(
        'heirgapr-dashboard',
        $plugin_root . 'dashboard.js',
        ['heirgapr-gallery'],
        self::get_version(),
        true
    );
  }

  /**
   * Force gallery shortcode to render on gallery page
   * Safety net: ensures gallery always displays, even if WordPress routing is confused
   */
  public static function force_gallery_shortcode($content) {
    global $post;
    
    if (is_admin() || !$post) {
      return $content;
    }
    
    $gallery_page_id = (int)get_option('HEIRGAPR_Gallery_page_id', 0);
    if (empty($gallery_page_id) || $post->ID !== $gallery_page_id) {
      return $content;
    }
    
    // If shortcode already in content, don't add again
    if (has_shortcode($content, 'heirgapr_gallery')) {
      return $content;
    }
    
    // Check if we have heirloom query params
    $view_param = isset($_GET['heirloom_view']) ? sanitize_text_field(wp_unslash($_GET['heirloom_view'])): null;
    $hash_param = isset($_GET['heirloom_hash']) ? sanitize_text_field(wp_unslash($_GET['heirloom_hash'])): null;
    
    // If share params exist, definitely inject shortcode
    if (!empty($view_param) && $view_param === 'pa' && !empty($hash_param)) {
      // Check if sharing is enabled
      $sharing_enabled = get_option('heirgapr_enable_sharing', 1);
      if (!$sharing_enabled) {
        // Sharing disabled - don't validate or inject gallery
        return $content;
      }

      // Validate and store share data
      global $wpdb;
      $share = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}heirloom_shares WHERE share_hash = %s AND is_active = 1",
        $hash_param
      ));
      
      if ($share && (empty($share->expires_at) || strtotime($share->expires_at) >= time())) {
        set_transient('heirgapr_public_share_data_' . $gallery_page_id, [
          'hash' => $hash_param,
          'type' => $share->type,
          'target_id' => $share->target_id,
          'id' => $share->id
        ], 3600);
      }
      
      return '[heirgapr_gallery]' . $content;
    }
    
    return $content;
  }

  /**
   * Fix: When homepage has query params, ensure we still serve the gallery page
   * WordPress doesn't properly recognize homepage when query params are present
   */
  public static function inject_gallery_on_gallery_page( $query ) {
    if (is_admin() || !$query->is_main_query()) {
      return;
    }
    
    $gallery_page_id = (int)get_option('HEIRGAPR_Gallery_page_id', 0);
    if (empty($gallery_page_id)) {
      return;
    }
    
    // Check if we're at the root URL (/) with or without query params
    // This catches cases where query params break WordPress homepage detection
    $request_uri = sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'] ?? ''));
    $parsed = wp_parse_url($request_uri);
    $path = $parsed['path'] ?? '/';
    
    // Normalize path - check if it's root or site root
    $home_path = wp_parse_url(home_url(), PHP_URL_PATH) ?: '/';
    $is_root_request = ($path === $home_path || $path === '/');
    
    // If at root with query params and no page is loaded yet, force gallery page
    if ($is_root_request && !empty($_SERVER['QUERY_STRING'])) {
      // Check if WordPress has already found a page
      $posts = $query->get_posts();
      
      // If no posts found or it's trying to show homepage, force gallery page
      if (empty($posts) || $query->is_home()) {
        $query->set('page_id', $gallery_page_id);
        $query->set('post__in', array($gallery_page_id));
        $query->set('is_singular', 1);
        $query->set('is_home', 0);
        
        // Preserve heirloom query params
        $view_param = $query->get('heirloom_view');
        $hash_param = $query->get('heirloom_hash');
        
        if (!empty($view_param) && $view_param === 'pa' && !empty($hash_param)) {
          // Check if sharing is enabled
          $sharing_enabled = get_option('heirgapr_enable_sharing', 1);
          if (!$sharing_enabled) {
            // Sharing disabled - don't validate or store share data
            return;
          }

          // Validate share
          global $wpdb;
          $share = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}heirloom_shares WHERE share_hash = %s AND is_active = 1",
            $hash_param
          ));
          
          if ($share && (empty($share->expires_at) || strtotime($share->expires_at) >= time())) {
            set_transient('heirgapr_public_share_data_' . $gallery_page_id, [
              'hash' => $hash_param,
              'type' => $share->type,
              'target_id' => $share->target_id,
              'id' => $share->id
            ], 3600);
          }
        }
      }
    }
  }

  public static function show_setup_notice() {
    if (!current_user_can('manage_options')) return;
    
    // Don't show notice if already on the wizard page
    if (!empty($_GET['page']) && $_GET['page'] === 'heirgapr-setup-wizard') return;
    
    // Check if wizard should be shown
    if (!get_transient('heirgapr_setup_wizard_needed')) return;
    
    // Check if user dismissed it
    $user_id = get_current_user_id();
    $dismissed = get_user_meta($user_id, 'heirgapr_wizard_dismissed', true);
    if ($dismissed) return;
    
    // Add wizard dismiss script using WordPress enqueue system
    wp_enqueue_script('jquery');
    
    $wizard_script = "
      document.addEventListener('DOMContentLoaded', function() {
        var dismissBtn = document.getElementById('heirgapr-dismiss-wizard');
        if (dismissBtn) {
          dismissBtn.addEventListener('click', function() {
            fetch('" . esc_url(admin_url('admin-ajax.php')) . "', {
              method: 'POST',
              headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
              body: new URLSearchParams({
                action: 'heirgapr_wizard_dismiss',
                nonce: '" . esc_attr(wp_create_nonce('heirgapr_wizard_nonce')) . "'
              })
            }).then(() => {
              var notice = document.getElementById('heirgapr-wizard-notice');
              if (notice) notice.remove();
            });
          });
        }
      });
    ";
    wp_add_inline_script('jquery', $wizard_script);
    ?>
    <div class="notice notice-info is-dismissible" id="heirgapr-wizard-notice">
      <p>
        <strong>🖼️ Heirloom Setup Wizard</strong><br>
        Get your family photo gallery up and running in just a few minutes.
      </p>
      <p>
        <a href="<?php echo esc_url(admin_url('admin.php?page=heirgapr-setup-wizard')); ?>" class="button button-primary">Run Setup Wizard</a>
        <button type="button" class="button button-link" id="heirgapr-dismiss-wizard">Dismiss</button>
      </p>
    </div>
    <?php
  }

  public static function add_gallery_dashboard_menu() {
    // Get the gallery manager page URL
    $dashboard_page_id = get_option('HEIRGAPR_Gallery_dashboard_page_id', '');
    
    if ($dashboard_page_id) {
      $dashboard_url = get_permalink($dashboard_page_id);
      if ($dashboard_url) {
        // Add a menu item that links to the gallery manager page
        global $menu;
        $menu[3] = array('Gallery Manager', 'read', $dashboard_url, 'Gallery Manager', '', 'dashicons-images-alt2');
      }
    }
  }

  /**
   * Render access denied prompt with login and request access options
   * Reusable markup for both gallery and dashboard shortcodes
   * 
   * @param string $title The main heading (e.g., "This gallery is private")
   * @param string $description Subtitle/description text (e.g., "Please log in to view")
   * @return string HTML markup for access denied prompt
   */
  /**
   * Render access denied prompt with customizable message type
   * 
   * @param string $title Main heading
   * @param string $description Subtitle/description text
   * @param string $type Type of prompt: 'login' (with login/request buttons) or 'insufficient_permissions' (for logged-in users without access)
   * @return string HTML markup for access denied prompt
   */
  public static function render_access_denied_prompt($title = 'Access Restricted', $description = 'Please log in to continue', $type = 'login') {
    ob_start(); ?>
    <div class="login-prompt-container">
      <div class="login-prompt-icon">🔒</div>
      <h2 class="login-prompt-title"><?php echo esc_html($title); ?></h2>
      <p class="login-prompt-description"><?php echo esc_html($description); ?></p>
      
      <?php if ($type === 'login'): ?>
        <div class="login-prompt-actions">
          <a href="<?php echo esc_url(wp_login_url(home_url(isset($_SERVER['REQUEST_URI']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'])) : '/'))); ?>" class="btn btn-primary">Log In</a>
          <a href="#" onclick="heirgapr_open_request_access_modal(); return false;" class="btn btn-outline-secondary">Request Access</a>
        </div>
      <?php elseif ($type === 'insufficient_permissions'): ?>
        <div class="login-prompt-actions">
          <p style="color:#666;font-size:13px;margin:20px 0 0 0;">If you believe you should have access, please contact the gallery administrator.</p>
        </div>
      <?php endif; ?>
    </div>

    <!-- Request Access Modal - positioned outside container for full-screen overlay (only show for login type) -->
    <?php if ($type === 'login'): ?>
    <div id="heirgapr-request-access-modal" class="heirloom-ui modal-wrapper" style="display:none;">
      <div class="modal-dialog">
        <div class="modal-content">
          <div class="modal-header">
            <h5 class="modal-title">Request Access</h5>
            <button type="button" class="modal-close" onclick="heirgapr_close_request_access_modal()">×</button>
          </div>
          <div class="modal-body">
            <div id="heirgapr-request-access-message" style="margin-bottom:12px;padding:10px;border-radius:4px;text-align:center;font-size:13px;display:none;"></div>
            <p style="color:#666;margin-bottom:12px;font-size:13px;">Complete the form below to request access to this gallery.</p>
            <form id="heirgapr-request-access-form">
              <div style="margin-bottom:10px;" class="heirgapr-form-group">
                <label for="heirgapr-req-name" style="display:block;font-weight:600;margin-bottom:4px;font-size:13px;">Your Name <span style="color:#ef4444;">*</span></label>
                <input type="text" id="heirgapr-req-name" name="name" required placeholder="Your full name" style="width:100%;padding:6px;border:1px solid #ddd;border-radius:3px;font-size:13px;box-sizing:border-box;" />
              </div>
              <div style="margin-bottom:10px;" class="heirgapr-form-group">
                <label for="heirgapr-req-email" style="display:block;font-weight:600;margin-bottom:4px;font-size:13px;">Your Email <span style="color:#ef4444;">*</span></label>
                <input type="email" id="heirgapr-req-email" name="email" required placeholder="your@email.com" style="width:100%;padding:6px;border:1px solid #ddd;border-radius:3px;font-size:13px;box-sizing:border-box;" />
              </div>
              <div style="margin-bottom:10px;" class="heirgapr-form-group">
                <label for="heirgapr-req-reason" style="display:block;font-weight:600;margin-bottom:4px;font-size:13px;">Why do you need access? <span style="color:#ef4444;">*</span></label>
                <textarea id="heirgapr-req-reason" name="reason" required placeholder="Please tell us why you'd like access..." style="width:100%;padding:6px;border:1px solid #ddd;border-radius:3px;font-size:13px;box-sizing:border-box;font-family:inherit;min-height:60px;resize:vertical;" ></textarea>
              </div>
              <div style="margin-bottom:10px;" class="heirgapr-form-group">
                <label for="heirgapr-req-relationship" style="display:block;font-weight:600;margin-bottom:4px;font-size:13px;">Your connection to this collection (optional)</label>
                <input type="text" id="heirgapr-req-relationship" name="relationship" placeholder="e.g. friend, researcher, colleague, etc." style="width:100%;padding:6px;border:1px solid #ddd;border-radius:3px;font-size:13px;box-sizing:border-box;" />
              </div>
            </form>
          </div>
          <div class="modal-footer">
            <button type="button" class="btn btn-outline-secondary" id="heirgapr-close-request-access-btn">Cancel</button>
            <button type="button" class="btn btn-primary" id="heirgapr-submit-access-request-btn">Send Request</button>
          </div>
        </div>
      </div>
    </div>
    <?php endif; ?>
    <?php
    return ob_get_clean();
  }

  public static function check_wizard_redirect() {
    if (!current_user_can('manage_options')) return;
    
    // Show dashboard on first admin visit
    if (get_transient('heirgapr_setup_wizard_show')) {
      delete_transient('heirgapr_setup_wizard_show');
      wp_redirect(admin_url('admin.php?page=heirloom-dashboard'));
      exit;
    }
  }

  public static function debug_log($message) {
    if (!HEIRLOOM_GALLERY_DEBUG) {
      return;
    }
    // Use WordPress uploads directory for debug logs
    $upload_dir = wp_upload_dir();
    $debug_file = $upload_dir['basedir'] . '/heirloom-gallery-debug.log';
    $timestamp = gmdate('Y-m-d H:i:s');
    file_put_contents($debug_file, "[$timestamp] $message" . PHP_EOL, FILE_APPEND);
  }

  /**
   * Check if the setup wizard has been completed
   * 
   * @return bool True if wizard marked as completed, false otherwise
   */
  public static function is_wizard_completed() {
    $value = get_option('heirloom_setup_wizard_completed', false);
    return $value === true || $value === '1';
  }

  /**
   * Display admin notice on WordPress dashboard if wizard is incomplete
   */
  public static function display_admin_notice_incomplete_wizard() {
    
    // Only show on main dashboard, not on Heirloom pages
    $screen = get_current_screen();
    
    if (!$screen || $screen->id !== 'dashboard') {
      return;
    }

    // Only show if wizard is not completed
    $is_completed = self::is_wizard_completed();
    
    if ($is_completed) {
      return;
    }

    // Check user permissions
    $can_manage = current_user_can('manage_options');
    
    if (!$can_manage) {
      return;
    }

    
    // Show the notice
    ?>
    <div class="notice notice-warning is-dismissible" style="border-left: 4px solid #f59e0b; background: #fef3c7; color: #92400e;">
      <p>
        <strong>⚠️ Heirloom Gallery Setup Incomplete</strong><br>
        Your Heirloom gallery needs to be set up to start using it. 
        <a href="<?php echo esc_url(admin_url('admin.php?page=heirgapr-setup-wizard')); ?>" style="color: #92400e; font-weight: 600; text-decoration: underline;">Complete the setup wizard →</a>
      </p>
    </div>
    <?php
  }

  /**
   * Mark the wizard as completed
   */
  public static function mark_wizard_completed() {
    update_option('heirgapr_setup_wizard_completed', true);
  }

  /**
   * Reset wizard completion flag (for re-running wizard)
   */
  public static function reset_wizard() {
    delete_option('heirloom_setup_wizard_completed');
  }

  public static function check_pages_status() {
    $gallery_page = get_posts([
      'post_type' => 'page',
      'post_status' => 'publish',
      'numberposts' => -1,
      's' => ''
    ]);
    
    $has_gallery = false;
    $has_dashboard = false;
    
    $gallery_pages = get_posts([
      'post_type' => 'page',
      'post_status' => 'publish',
      'numberposts' => -1,
    ]);
    
    foreach ($gallery_pages as $page) {
      if (has_shortcode($page->post_content, 'heirgapr_gallery')) {
        $has_gallery = true;
      }
      if (has_shortcode($page->post_content, 'HEIRGAPR_Dashboard')) {
        $has_dashboard = true;
      }
    }
    
    return [
      'gallery' => $has_gallery,
      'dashboard' => $has_dashboard,
    ];
  }

  public static function check_dirs_status() {
    $root = self::priv_root_abs_check_only();
    return [
      'originals' => is_dir($root . '/' . self::ORIG_DIR),
      'inbox' => is_dir($root . '/' . self::INBOX_DIR),
    ];
  }

  public static function page_has_shortcode($shortcode) {
    $pages = get_posts([
      'post_type' => 'page',
      'post_status' => 'publish',
      'numberposts' => -1,
    ]);
    
    foreach ($pages as $page) {
      if (has_shortcode($page->post_content, $shortcode)) {
        return true;
      }
    }
    
    return false;
  }

  /**
   * Silently create default pages if they don't exist
   * Used during activation and first-time setup
   * Searches for existing pages with required shortcodes before creating new ones
   */
  public static function silently_create_pages() {
    // Helper: Check if page exists and is valid (has marker AND correct shortcode)
    $is_page_valid = function($page_id, $shortcode) {
      if (empty($page_id)) return false;
      
      $page = get_post($page_id);
      if (!$page || $page->post_type !== 'page' || $page->post_status !== 'publish') {
        return false;
      }
      
      // Must have our meta marker
      if (get_post_meta($page_id, '_heirloom_gallery_page_type', true) === '') {
        return false;
      }
      
      // Must have the correct shortcode
      return has_shortcode($page->post_content, $shortcode);
    };

    // Helper: Find existing page by postmeta marker
    $find_page_by_marker = function($page_type) {
      $pages = get_posts([
        'post_type' => 'page',
        'post_status' => 'publish',
        'meta_key' => '_heirloom_gallery_page_type',
        'meta_value' => $page_type,
        'number' => 1,
      ]);
      return !empty($pages) ? $pages[0]->ID : 0;
    };

    // Create Gallery page if needed
    $current_gallery_page_id = get_option('HEIRGAPR_Gallery_page_id', 0);
    
    if (!$is_page_valid($current_gallery_page_id, 'heirgapr_gallery')) {
      // Try to find existing page with our marker
      $existing_id = $find_page_by_marker('gallery');
      if ($existing_id) {
        update_option('HEIRGAPR_Gallery_page_id', $existing_id);
        // If shortcode is missing or wrong, restore it
        $page = get_post($existing_id);
        if (!has_shortcode($page->post_content, 'HEIRGAPR_Gallery')) {
          wp_update_post([
            'ID' => $existing_id,
            'post_content' => '[HEIRGAPR_Gallery]',
          ]);
        }
      } else {
        // Create new page only if none exists
        $gallery_page_id = wp_insert_post([
          'post_type' => 'page',
          'post_title' => 'Gallery',
          'post_name' => 'gallery',
          'post_content' => '[HEIRGAPR_Gallery]',
          'post_status' => 'publish',
        ]);
        
        if ($gallery_page_id && !is_wp_error($gallery_page_id)) {
          update_option('HEIRGAPR_Gallery_page_id', $gallery_page_id);
          update_post_meta($gallery_page_id, '_heirloom_gallery_page_type', 'gallery');
        }
      }
    }

    // Create Gallery Manager page if needed
    $current_dashboard_page_id = get_option('HEIRGAPR_Gallery_dashboard_page_id', 0);
    
    if (!$is_page_valid($current_dashboard_page_id, 'HEIRGAPR_Dashboard')) {
      // Try to find existing page with our marker
      $existing_id = $find_page_by_marker('dashboard');
      if ($existing_id) {
        update_option('HEIRGAPR_Gallery_dashboard_page_id', $existing_id);
        // If shortcode is missing or wrong, restore it
        $page = get_post($existing_id);
        if (!has_shortcode($page->post_content, 'HEIRGAPR_Dashboard')) {
          wp_update_post([
            'ID' => $existing_id,
            'post_content' => '[HEIRGAPR_Dashboard]',
          ]);
        }
      } else {
        // Create new page only if none exists
        $dashboard_page_id = wp_insert_post([
          'post_type' => 'page',
          'post_title' => 'Gallery Manager',
          'post_name' => 'gallery-manager',
          'post_content' => '[HEIRGAPR_Dashboard]',
          'post_status' => 'publish',
        ]);
        
        if ($dashboard_page_id && !is_wp_error($dashboard_page_id)) {
          update_option('HEIRGAPR_Gallery_dashboard_page_id', $dashboard_page_id);
          update_post_meta($dashboard_page_id, '_heirloom_gallery_page_type', 'dashboard');
        }
      }
    }

    // Create Share page if missing (for public share links - always has permanent URL)
    $share_page_id = get_option('HEIRGAPR_Share_page_id', 0);
    if (!$is_page_valid($share_page_id, 'HEIRGAPR_Gallery')) {
      // Try to find existing page with our marker
      $existing_id = $find_page_by_marker('shares');
      if ($existing_id) {
        update_option('HEIRGAPR_Share_page_id', $existing_id);
        // If shortcode is missing or wrong, restore it
        $page = get_post($existing_id);
        if (!has_shortcode($page->post_content, 'HEIRGAPR_Gallery')) {
          wp_update_post([
            'ID' => $existing_id,
            'post_content' => '[HEIRGAPR_Gallery]',
          ]);
        }
      } else {
        // Create new share page only if none exists
        $share_page_id = wp_insert_post([
          'post_type' => 'page',
          'post_title' => 'Gallery Shares',
          'post_name' => 'gallery-shares',
          'post_content' => '[HEIRGAPR_Gallery]',
          'post_status' => 'publish',
        ]);
        if ($share_page_id && !is_wp_error($share_page_id)) {
          update_option('HEIRGAPR_Share_page_id', $share_page_id);
          update_post_meta($share_page_id, '_heirloom_gallery_page_type', 'shares');
          // Exclude from nav menus - standard WordPress meta that most themes/plugins respect
          update_post_meta($share_page_id, '_exclude_from_nav_menus', true);
        }
      }
    }

    // Set gallery page as homepage if site is using default blog homepage
    $gallery_page_id = get_option('HEIRGAPR_Gallery_page_id', 0);
    if ($gallery_page_id) {
      $show_on_front = get_option('show_on_front', 'posts');
      // Only auto-set if showing default posts (not a static homepage already configured)
      if ($show_on_front === 'posts') {
        update_option('show_on_front', 'page');
        update_option('page_on_front', $gallery_page_id);
        HEIRGAPR_Logger::log('[HEIRGAPR_Core] Homepage set to Gallery page on activation');
      }
    }
  }

  /**
   * Silently set up private media directories
   * Used during activation and first-time setup
   */
  public static function silently_setup_directories() {
    $root = self::priv_root_abs();
    
    if (!is_dir($root)) {
      wp_mkdir_p($root);
    }
    
    $dirs = [
      $root . '/' . self::ORIG_DIR,
      $root . '/' . self::INBOX_DIR,
      $root . '/' . self::LOGS_DIR,
    ];
    
    foreach ($dirs as $dir) {
      if (!is_dir($dir)) {
        wp_mkdir_p($dir);
      }
    }
  }

  /**
   * Handle login redirect - send users to Gallery or Dashboard based on heirgapr_role
   * 
   * Redirect logic:
   * - Standard users → Gallery page (view photos, engagement based on custom capabilities)
   * - Manager/Admin users → Gallery Manager (manage albums, users, settings)
   * - Fallback: Gallery page if no heirgapr_role is set
   * - Note: WordPress admins can always manually visit <a href="/wp-admin/">wp-admin</a> if needed.
   * 
   * @param string $redirect_to The redirect destination URL passed as a query parameter
   * @param string $request_to The requested redirect URL
   * @param WP_User $user The logged-in user object
   * @return string The redirect URL
   */
  /**
   * Handle login redirect - kept for backup/reference (actual implementation is in heirloom-gallery.php)
   * @deprecated Use the login_redirect filter registered in heirloom-gallery.php instead
   */
  public static function handle_login_redirect($redirect_to, $request_to, $user) {
    if (!$user || is_wp_error($user)) {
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
  }

  /**
   * Check if Gallery and Gallery Manager pages exist and have proper shortcodes
   * 
   * @return array Array with 'gallery_exists' and 'dashboard_exists' booleans
   */
  public static function check_gallery_pages_health() {
    $helper = function($page_id, $shortcode) {
      if (empty($page_id)) return false;
      
      $page = get_post($page_id);
      if (!$page || $page->post_type !== 'page' || $page->post_status !== 'publish') {
        return false;
      }
      
      // Check if this page has our marker
      if (get_post_meta($page_id, '_heirloom_gallery_page_type', true) === '') {
        return false;
      }
      
      // Also verify the shortcode is present
      return has_shortcode($page->post_content, $shortcode);
    };

    $gallery_page_id = get_option('HEIRGAPR_Gallery_page_id', 0);
    $dashboard_page_id = get_option('HEIRGAPR_Gallery_dashboard_page_id', 0);

    return [
      'gallery_exists' => $helper($gallery_page_id, 'HEIRGAPR_Gallery'),
      'dashboard_exists' => $helper($dashboard_page_id, 'HEIRGAPR_Dashboard'),
    ];
  }

  /**
   * Display admin notice if Gallery or Dashboard pages are missing
   */
  public static function display_missing_pages_notice() {
    if (!current_user_can('manage_options')) {
      return;
    }

    $health = self::check_gallery_pages_health();
    
    if ($health['gallery_exists'] && $health['dashboard_exists']) {
      return; // All good
    }

    $missing = [];
    if (!$health['gallery_exists']) {
      $missing[] = 'Gallery';
    }
    if (!$health['dashboard_exists']) {
      $missing[] = 'Gallery Manager';
    }

    ?>
    <div class="notice notice-error is-dismissible" style="border-left: 4px solid #dc2626; padding: 12px 12px;">
      <p><strong>⚠️ Heirloom Gallery: Missing Required Pages</strong></p>
      <p style="margin-bottom: 12px;">The following pages are missing or have invalid shortcodes: <strong><?php echo esc_html(implode(', ', $missing)); ?></strong></p>
      <p style="margin: 0; color: #666; font-size: 13px;">
        To repair, deactivate this plugin and then reactivate it. This will automatically recreate or restore the missing pages.
      </p>
    </div>
    <?php
  }

  /**
   * AJAX handler to repair missing Gallery pages
   */
  /**
   * Verify that the plugin is properly set up
   * Checks rewrite rules and other critical configuration
   * Called on admin_init to show notices if issues detected
   */
  public static function verify_setup() {
    if (!is_admin() || !current_user_can('manage_options')) {
      return;
    }

    $transient_key = 'heirgapr_setup_verified_' . self::get_version();
    if (get_transient($transient_key)) {
      return; // Already verified in last hour
    }

    // Check if media/view rewrite rule exists
    $rewrite_rules = get_option('rewrite_rules', []);
    $media_rule_exists = isset($rewrite_rules['^media/view/([0-9]+)/?$']);

    if (!$media_rule_exists) {
      add_action('admin_notices', function() {
        echo '<div class="notice notice-error"><p>';
        echo '<strong>Heirloom Gallery:</strong> Rewrite rules need to be flushed. ';
        echo '<a href="' . esc_url(admin_url('options-permalink.php')) . '">Go to Permalink Settings</a> and click Save Changes.';
        echo '</p></div>';
      });
      return;
    }

    // If we got here, everything is OK - cache the result for 1 hour
    set_transient($transient_key, true, HOUR_IN_SECONDS);
  }

  /**
   * Exclude Heirloom Shares page from all page queries
   * Catches block-based themes (like Twenty Twenty-Five) that query pages directly
   * Users can still access the page via direct URL or share links
   * 
   * @param WP_Query $query The query object
   */
  public static function exclude_share_page_from_queries($query) {
    // Only filter frontend queries, skip admin and REST API
    if (is_admin() || (defined('REST_REQUEST') && REST_REQUEST)) {
      return;
    }

    // Only filter page post type queries (both main and secondary)
    $post_type = $query->get('post_type');
    if (!$post_type || (is_array($post_type) ? !in_array('page', $post_type) : $post_type !== 'page')) {
      return;
    }

    $share_page_id = get_option('HEIRGAPR_Share_page_id', 0);
    if (!$share_page_id) return;

    // Exclude the share page from this query
    $post__not_in = $query->get('post__not_in');
    if (!is_array($post__not_in)) {
      $post__not_in = [];
    }

    if (!in_array($share_page_id, $post__not_in)) {
      $post__not_in[] = $share_page_id;
      $query->set('post__not_in', $post__not_in);
    }
  }

  /**
   * Exclude Heirloom Shares page from get_pages() results
   * Some themes use get_pages() instead of WP_Query, which bypasses pre_get_posts
   * 
   * @param array $pages The array of pages
   * @return array Filtered pages without Heirloom Shares
   */
  public static function exclude_share_page_from_get_pages($pages) {
    // Only filter frontend, skip admin and REST API
    if (is_admin() || (defined('REST_REQUEST') && REST_REQUEST)) {
      return $pages;
    }

    $share_page_id = get_option('HEIRGAPR_Share_page_id', 0);
    if (!$share_page_id) return $pages;

    // Filter out the share page
    return array_filter($pages, function($page) use ($share_page_id) {
      return intval($page->ID) !== intval($share_page_id);
    });
  }

  /**
   * Register or unregister an add-on as active
   * Called by add-ons in their activation/deactivation hooks
   * 
   * Updates the WordPress option that controls whether an add-on is active
   * 
   * @param string $option_name The WordPress option name (e.g., 'heirgapr_custom_fields_addon_active')
   * @param bool   $active      True to activate, false to deactivate
   * @return void
   */
  public static function set_addon_active($option_name, $active) {
    if (WP_DEBUG) {
      error_log('[HEIRGAPR_Core::set_addon_active] ' . esc_attr($option_name) . ' = ' . ($active ? 'true' : 'false'));
    }
    update_option($option_name, (bool)$active);
    HEIRGAPR_Logger::log('[set_addon_active] ' . esc_attr($option_name) . ' = ' . ($active ? 'true' : 'false'));
  }
}
