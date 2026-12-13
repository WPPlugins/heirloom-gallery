<?php
/**
 * HEIRGAPR_Auth - User authentication, roles, and permissions
 * 
 * Handles:
 * - User role determination
 * - Capability checking (including Pro overrides)
 * - Dashboard section visibility
 * - User counting by role
 * 
 * Dependencies: HEIRGAPR_Core (for constants)
 * Used by: heirgapr_AJAX, display code, shortcodes
 */

if (!defined('ABSPATH')) exit;

class HEIRGAPR_Auth {

  /**
   * Get user's Heirloom role
   * Reads from custom heirgapr_role usermeta (decoupled from WordPress roles)
   * @param int $user_id Optional user ID, defaults to current user
   * @return string 'admin'|'manager'|'standard'|'none'
   */
  public static function get_user_role($user_id = null) {
    if (!$user_id) {
      $user_id = get_current_user_id();
    }
    
    $user = get_userdata($user_id);
    if (!$user) return 'none';
    
    // Read from custom heirgapr_role usermeta (not WordPress roles)
    $heirgapr_role = get_user_meta($user_id, 'heirgapr_role', true);
    
    // Validate role is one of our valid values
    $valid_roles = ['admin', 'manager', 'standard'];
    if (!empty($heirgapr_role) && in_array($heirgapr_role, $valid_roles)) {
      return $heirgapr_role;
    }
    
    return 'none';
  }

  /**
   * Set user's Heirloom role
   * @param int $user_id User ID
   * @param string $role One of: 'admin', 'manager', 'standard'
   * @return bool True if set successfully, false otherwise
   */
  public static function set_user_role($user_id, $role) {
    $user_id = intval($user_id);
    if ($user_id < 1) {
      HEIRGAPR_Logger::error('[set_user_role] Invalid user_id: ' . $user_id);
      return false;
    }

    // Validate role
    $valid_roles = ['admin', 'manager', 'standard'];
    if (!in_array($role, $valid_roles)) {
      HEIRGAPR_Logger::error('[set_user_role] Invalid role "' . $role . '". Valid roles: ' . implode(', ', $valid_roles));
      return false;
    }

    // Set the heirgapr_role
    update_user_meta($user_id, 'heirgapr_role', $role);
    
    // Initialize heirgapr_user_capabilities to the role defaults
    // This ensures each user has their own capability set based on their role
    $role_defaults = HEIRGAPR_Core::ROLE_CAPABILITY_DEFAULTS[$role] ?? [];
    if (!empty($role_defaults)) {
      update_user_meta($user_id, HEIRGAPR_Core::META_USER_CAPABILITIES, $role_defaults);
    } else {
      HEIRGAPR_Logger::error('[set_user_role] No role defaults found for role: ' . $role);
    }
    
    return true;
  }

  /**
   * Get display name for a role
   * @param string $role Role key
   * @return string Display name
   */
  public static function get_role_display_name($role) {
    $role_display_names = HEIRGAPR_Core::get_role_display_names();
    return isset($role_display_names[$role]) 
      ? $role_display_names[$role] 
      : ucfirst($role);
  }

  /**
   * Get user's capability overrides (Pro feature)
   * @param int $user_id Optional user ID, defaults to current user
   * @return array Capability overrides, empty if none
   */
  public static function get_capabilities($user_id = null) {
    if (!$user_id) {
      $user_id = get_current_user_id();
    }

    // All users can have custom capabilities
    $capabilities = get_user_meta($user_id, HEIRGAPR_Core::META_USER_CAPABILITIES, true);
    if (is_array($capabilities)) {
      return $capabilities;
    }

    // If custom capabilities meta doesn't exist, fall back to role defaults
    $user_role = self::get_user_role($user_id);
    return HEIRGAPR_Core::ROLE_CAPABILITY_DEFAULTS[$user_role] ?? [];
  }

  /**
   * Check if user has a specific capability
   * Considers Pro overrides and role defaults
   * 
   * @param string $capability e.g. 'can_upload_images'
   * @param int $user_id Optional user ID, defaults to current user
   * @return bool
   */
  /**
   * Log a message to the plugin's error.log file
   */
  private static function debug_log($message) {
    if (!HEIRLOOM_GALLERY_DEBUG) {
      return;
    }
    $upload_dir = wp_upload_dir();
    $log_file = $upload_dir['basedir'] . '/heirloom-gallery-error.log';
    $timestamp = gmdate('Y-m-d H:i:s');
    $log_entry = "[{$timestamp}] {$message}\n";
    file_put_contents($log_file, $log_entry, FILE_APPEND | LOCK_EX);
  }

  public static function user_can($capability, $user_id = null) {
    if (!$user_id) {
      $user_id = get_current_user_id();
    }

    if (!$user_id) {
      return false;
    }

    // Check if user is blocked from gallery access
    if (get_user_meta($user_id, 'heirgapr_user_blocked_access', true)) {
      HEIRGAPR_Logger::debug('[HEIRGAPR_Auth::user_can] User ' . $user_id . ' is blocked from gallery access');
      return false;
    }

    // Check capability overrides
    $capabilities = self::get_capabilities($user_id);
    
    // Check for view_only mode
    if (!empty($capabilities['view_only'])) {
      $read_only_caps = ['can_view_gallery'];
      if (!in_array($capability, $read_only_caps)) {
        return false;
      }
    }

    // Use override if set
    if (isset($capabilities[$capability])) {
      // Properly convert string values to boolean (handle '0' vs '1')
      $value = $capabilities[$capability];
      if (is_string($value)) {
        return $value === '1' || $value === 'true' || $value === 'on';
      }
      return (bool)$value;
    }

    // Fallback to role defaults
    $user_role = self::get_user_role($user_id);
    $default_value = HEIRGAPR_Core::ROLE_CAPABILITY_DEFAULTS[$user_role][$capability] ?? '0';
    
    // Debug logging
    $result = ($default_value === '1' || $default_value === 'true' || $default_value === 'on');
    HEIRGAPR_Logger::debug('[HEIRGAPR_Auth::user_can] User ' . $user_id . ', Role: ' . $user_role . ', Capability: ' . $capability . ', Value: ' . $default_value . ', Result: ' . ($result ? 'true' : 'false'));
    
    // Properly convert string values to boolean (handle '0' vs '1')
    if (is_string($default_value)) {
      return $default_value === '1' || $default_value === 'true' || $default_value === 'on';
    }
    return (bool)$default_value;
  }

  /**
   * Check if user can view a dashboard section
   * @param string $section_id Section ID from HEIRGAPR_Core::DASHBOARD_SECTIONS
   * @param int $user_id Optional user ID, defaults to current user
   * @return bool True if user should see this section
   */
  public static function can_view_section($section_id, $user_id = null) {
    $dashboard_sections = HEIRGAPR_Core::get_dashboard_sections();
    if (!isset($dashboard_sections[$section_id])) {
      return false;
    }

    $section = $dashboard_sections[$section_id];

    // No capability requirement = visible to all
    if (!isset($section['capabilities']) || $section['capabilities'] === null) {
      return true;
    }

    // Single capability (string)
    if (is_string($section['capabilities'])) {
      return self::user_can($section['capabilities'], $user_id);
    }

    // Multiple capabilities (array)
    if (is_array($section['capabilities'])) {
      $operator = isset($section['operator']) ? strtoupper($section['operator']) : 'OR';
      $has_any = false;
      $has_all = true;

      foreach ($section['capabilities'] as $cap) {
        $user_has_cap = self::user_can($cap, $user_id);
        if ($user_has_cap) {
          $has_any = true;
        } else {
          $has_all = false;
        }
      }

      return ($operator === 'AND') ? $has_all : $has_any;
    }

    return false;
  }

  /**
   * Reset user's capability overrides to role defaults (Pro feature)
   * @param int $user_id User ID
   */
  public static function reset_capabilities($user_id) {
    delete_user_meta($user_id, HEIRGAPR_Core::META_USER_CAPABILITIES);
  }

  /**
   * Check if user can access Gallery Manager (manager-level capabilities)
   * Returns true if user has ANY of the following capabilities:
   * - can_upload_images
   * - can_edit_photo_metadata
   * - can_delete_photos
   * - can_manage_albums
   * - can_manage_users
   * - can_manage_settings
   * 
   * @param int $user_id Optional user ID, defaults to current user
   * @return bool True if user has at least one manager capability
   */
  public static function user_can_access_gallery_manager($user_id = null) {
    if (!$user_id) {
      $user_id = get_current_user_id();
    }

    if (!$user_id) {
      return false;
    }

    // Manager capabilities - single source of truth
    $manager_capabilities = [
      'can_upload_images',
      'can_edit_photo_metadata',
      'can_delete_photos',
      'can_manage_albums',
      'can_manage_users',
      'can_manage_settings',
    ];

    // Check if user has ANY of these capabilities
    foreach ($manager_capabilities as $capability) {
      if (self::user_can($capability, $user_id)) {
        return true;
      }
    }

    return false;
  }

  /**
   * Block a user from accessing the gallery entirely
   * @param int $user_id User ID
   * @return bool True if blocked, false otherwise
   */
  public static function block_user_access($user_id) {
    $user_id = intval($user_id);
    if ($user_id < 1) {
      return false;
    }
    update_user_meta($user_id, 'heirgapr_user_blocked_access', true);
    return true;
  }

  /**
   * Unblock a user from gallery access
   * @param int $user_id User ID
   * @return bool True if unblocked, false otherwise
   */
  public static function unblock_user_access($user_id) {
    $user_id = intval($user_id);
    if ($user_id < 1) {
      return false;
    }
    delete_user_meta($user_id, 'heirgapr_user_blocked_access');
    return true;
  }

  /**
   * Check if user access is blocked
   * @param int $user_id User ID
   * @return bool True if user is blocked, false otherwise
   */
  public static function is_user_blocked($user_id) {
    return (bool)get_user_meta($user_id, 'heirgapr_user_blocked_access', true);
  }

  // ========== NEW USER SYNCHRONIZATION SYSTEM ==========
  // These methods implement the new role/capability sync system that:
  // - Prevents user lockout by syncing WP admins to Heirloom admins on activation
  // - Auto-assigns Heirloom roles to new WP users based on their WP role
  // - Handles role transitions (admin <-> non-admin)
  // - Respects existing heirgapr_role settings on reactivation

  /**
   * Synchronize all WordPress users to Heirloom roles and capabilities
   * Called during plugin activation to prevent user lockout
   * 
   * Flow:
   * 1. Get all WP users with 'administrator' role → set to Heirloom admin
   * 2. Get remaining WP users (non-admin) → set to Heirloom standard
   * 3. Edge case: If zero WP admins exist, make currently logged-in user Heirloom admin
   * 4. Respects existing heirgapr_role settings (only assigns if not already set)
   * 
   * @return array ['synced' => count, 'skipped' => count, 'no_admins_edge_case' => bool]
   */
  public static function sync_wordpress_users() {
    $synced = 0;
    $skipped = 0;
    $no_admins_edge_case = false;

    try {

      // Get all WordPress users
      $all_users = get_users(['number' => -1]);
      
      if (empty($all_users)) {
        return ['synced' => 0, 'skipped' => 0, 'no_admins_edge_case' => false];
      }

      // Separate WP admins from non-admins
      $wp_admins = [];
      $wp_non_admins = [];

      foreach ($all_users as $user) {
        if (in_array('administrator', $user->roles)) {
          $wp_admins[] = $user;
        } else {
          $wp_non_admins[] = $user;
        }
      }

      // Process WP admins - make them Heirloom admin
      foreach ($wp_admins as $user) {
        if (self::_sync_user_if_not_set($user->ID, 'administrator')) {
          $synced++;
        } else {
          $skipped++;
        }
      }

      // Process non-admins - make them Heirloom standard
      foreach ($wp_non_admins as $user) {
        if (self::_sync_user_if_not_set($user->ID, $user->roles[0] ?? 'subscriber')) {
          $synced++;
        } else {
          $skipped++;
        }
      }

      // Edge case: If zero WP admins exist, make currently logged-in user Heirloom admin
      if (empty($wp_admins)) {
        $current_user_id = get_current_user_id();
        if ($current_user_id) {
          self::set_user_heirloom_admin($current_user_id);
          $no_admins_edge_case = true;
        }
      }

    } catch (Throwable $e) {
      return ['synced' => 0, 'skipped' => 0, 'no_admins_edge_case' => false];
    }

    return [
      'synced' => $synced,
      'skipped' => $skipped,
      'no_admins_edge_case' => $no_admins_edge_case,
    ];
  }

  /**
   * Helper: Sync a single user's role if not already set
   * @param int $user_id
   * @param string $wp_role WordPress role (e.g. 'administrator', 'subscriber')
   * @return bool True if synced, false if already had heirgapr_role set
   */
  private static function _sync_user_if_not_set($user_id, $wp_role) {
    // Check if already has heirgapr_role assigned
    $existing_heirgapr_role = get_user_meta($user_id, 'heirgapr_role', true);
    if (!empty($existing_heirgapr_role)) {
      return false;
    }

    // Assign based on WP role
    self::make_user_heirloom_user($user_id, $wp_role);
    return true;
  }

  /**
   * Assign Heirloom role and capabilities to a user based on their WordPress role
   * 
   * Called by:
   * 1. User registration (user_register hook) - passes newly created user's WP role
   * 2. Role synchronization (sync_wordpress_users) - passes WP role
   * 
   * Logic:
   * - If WP role is 'administrator' → Heirloom admin (all 10 capabilities)
   * - Otherwise → Heirloom standard (4 capabilities: view, like, comment, share)
   * 
   * @param int $user_id User ID
   * @param string $wp_role WordPress role
   * @return bool True if assigned, false otherwise
   */
  public static function make_user_heirloom_user($user_id, $wp_role) {
    $user_id = intval($user_id);
    if ($user_id < 1) {
      return false;
    }

    try {
      if ($wp_role === 'administrator') {
        self::set_user_heirloom_admin($user_id);
      } else {
        self::set_user_heirloom_standard($user_id);
      }
      return true;
    } catch (Throwable $e) {
      return false;
    }
  }

  /**
   * Set a user to Heirloom admin role
   * Grants all 10 capabilities
   * 
   * @param int $user_id User ID
   * @return bool True if set successfully
   */
  public static function set_user_heirloom_admin($user_id) {
    $user_id = intval($user_id);
    if ($user_id < 1) {
      return false;
    }

    try {
      update_user_meta($user_id, 'heirgapr_role', 'admin');
      
      // Set all admin capabilities
      $admin_caps = HEIRGAPR_Core::ROLE_CAPABILITY_DEFAULTS['admin'] ?? [];
      update_user_meta($user_id, HEIRGAPR_Core::META_USER_CAPABILITIES, $admin_caps);
      
      return true;
    } catch (Throwable $e) {
      return false;
    }
  }

  /**
   * Set a user to Heirloom standard role
   * Grants standard capabilities: view, like, comment, share
   * 
   * @param int $user_id User ID
   * @return bool True if set successfully
   */
  public static function set_user_heirloom_standard($user_id) {
    $user_id = intval($user_id);
    if ($user_id < 1) {
      return false;
    }

    try {
      update_user_meta($user_id, 'heirgapr_role', 'standard');
      
      // Set all standard capabilities
      $standard_caps = HEIRGAPR_Core::ROLE_CAPABILITY_DEFAULTS['standard'] ?? [];
      update_user_meta($user_id, HEIRGAPR_Core::META_USER_CAPABILITIES, $standard_caps);
      
      return true;
    } catch (Throwable $e) {
      return false;
    }
  }

  /**
   * Hook handler: Called on user_register
   * Routes to make_user_heirloom_user with the new user's WordPress role
   * 
   * @param int $user_id Newly created user ID
   */
  public static function on_user_register($user_id) {
    // Skip if heirgapr_role already set - respects AJAX/manual assignments
    // Only assign default role if heirgapr_role hasn't been configured yet
    if (get_user_meta($user_id, 'heirgapr_role', true)) {
      return;
    }

    $user = get_userdata($user_id);
    if (!$user) {
      return;
    }

    // Get first WordPress role (usually will be just one for new users)
    $wp_role = $user->roles[0] ?? 'subscriber';
    self::make_user_heirloom_user($user_id, $wp_role);
  }

  /**
   * Hook handler: Called on set_user_role (WordPress core hook)
   * Detects admin <-> non-admin transitions and updates Heirloom role accordingly
   * Ignores transitions where both old and new are admin or both are non-admin
   * 
   * WordPress passes:
   * @param int $user_id User ID
   * @param string $new_role New WordPress role
   * @param array $old_roles Previous WordPress roles (as array)
   */
  public static function on_set_user_role($user_id, $new_role, $old_roles = []) {
    $user_id = intval($user_id);
    
    // Determine if old and new roles are admin status
    $was_admin = in_array('administrator', (array)$old_roles);
    $is_admin = ($new_role === 'administrator');

    // Only update on admin <-> non-admin transitions
    // Ignore same-status transitions (admin still admin, or non-admin still non-admin)
    if ($was_admin === $is_admin) {
      return;
    }

    // Execute transition
    if ($is_admin) {
      // Promoted to admin
      self::set_user_heirloom_admin($user_id);
    } else {
      // Demoted from admin
      self::set_user_heirloom_standard($user_id);
    }
  }

  // ========== DEPRECATED METHODS (kept for backward compatibility) ==========
  // These methods are superseded by the new system above.
  // They are kept to avoid breaking any external code that may call them directly.

  /**
   * DEPRECATED: Use sync_wordpress_users() instead
   * 
   * Assign default capabilities to a user based on their role
   * Only assigns if user doesn't already have custom capabilities
   * Works in both free and Pro modes
   * 
   * @param int $user_id User ID
   * @return bool True if assigned, false if user already has custom capabilities
   * @deprecated Use make_user_heirloom_user() or the new hook handlers instead
   */
  public static function assign_default_capabilities($user_id) {
    // First, ensure user has an heirgapr_role assigned
    $heirgapr_role = get_user_meta($user_id, 'heirgapr_role', true);
    if (empty($heirgapr_role)) {
      // Assign default 'standard' role if not set
      self::set_user_role($user_id, 'standard');
    }

    // If user already has custom capabilities, don't override them
    if (self::has_custom_capabilities($user_id)) {
      return false;
    }

    // Assign defaults based on user's role
    $user_role = self::get_user_role($user_id);
    $defaults = HEIRGAPR_Core::ROLE_CAPABILITY_DEFAULTS[$user_role] ?? [];

    if (!empty($defaults)) {
      update_user_meta($user_id, HEIRGAPR_Core::META_USER_CAPABILITIES, $defaults);
      return true;
    }

    return false;
  }

  /**
   * DEPRECATED: Use on_set_user_role() instead
   * 
   * Ensure user has default capabilities for their current role
   * Forces assignment even if they have custom capabilities (for role changes)
   * Works in both free and Pro modes
   * 
   * @param int $user_id User ID
   * @return bool True if assigned/updated, false otherwise
   * @deprecated Use on_set_user_role() or set_user_heirloom_*() methods instead
   */
  public static function ensure_user_capabilities($user_id) {
    // Always assign latest defaults for current role
    $user_role = self::get_user_role($user_id);
    $defaults = HEIRGAPR_Core::ROLE_CAPABILITY_DEFAULTS[$user_role] ?? [];

    if (!empty($defaults)) {
      update_user_meta($user_id, HEIRGAPR_Core::META_USER_CAPABILITIES, $defaults);
      return true;
    }

    return false;
  }

  /**
   * DEPRECATED: Use sync_wordpress_users() instead
   * 
   * Assign default capabilities to all users who don't have them yet
   * Called during plugin activation for first-time setup
   * Works in both free and Pro modes
   * 
   * @return array ['assigned' => count, 'skipped' => count]
   * @deprecated Use sync_wordpress_users() instead
   */
  public static function assign_all_users_default_capabilities() {
    $assigned = 0;
    $skipped = 0;

    try {
      // Get all users
      $users = get_users(['number' => -1]);
      
      if (empty($users)) {
        return ['assigned' => 0, 'skipped' => 0];
      }

      foreach ($users as $user) {
        try {
          if (self::assign_default_capabilities($user->ID)) {
            $assigned++;
          } else {
            $skipped++;
          }
        } catch (Throwable $e) {
          $skipped++;
        }
      }

    } catch (Throwable $e) {
      return ['assigned' => 0, 'skipped' => 0];
    }

    return [
      'assigned' => $assigned,
      'skipped' => $skipped,
    ];
  }

  /**
   * Check if user has custom capabilities (differs from role defaults)
   * @param int $user_id User ID
   * @return bool True if user has custom capabilities, false if using role defaults
   */
  public static function has_custom_capabilities($user_id) {
    // All users can have custom capabilities
    $user_meta = get_user_meta($user_id, HEIRGAPR_Core::META_USER_CAPABILITIES, true);
    
    if (empty($user_meta) || !is_array($user_meta)) {
      return false;
    }

    $user_role = self::get_user_role($user_id);

    foreach (HEIRGAPR_Core::get_valid_capabilities() as $cap) {
      $user_value = $user_meta[$cap] ?? '0';
      $default_value = HEIRGAPR_Core::ROLE_CAPABILITY_DEFAULTS[$user_role][$cap] ?? '0';
      
      if ($user_value !== $default_value) {
        return true;
      }
    }

    return false;
  }

  /**
   * Count users by heirgapr_role
   * @return array ['admin' => 2, 'manager' => 1, 'standard' => 5, 'unassigned' => 3]
   */
  public static function count_by_role() {
    global $wpdb;
    
    $standard_count = $wpdb->get_var(
      "SELECT COUNT(DISTINCT user_id) FROM {$wpdb->usermeta} 
       WHERE meta_key = 'heirgapr_role' AND meta_value = 'standard'"
    );
    
    $manager_count = $wpdb->get_var(
      "SELECT COUNT(DISTINCT user_id) FROM {$wpdb->usermeta} 
       WHERE meta_key = 'heirgapr_role' AND meta_value = 'manager'"
    );
    
    $admin_count = $wpdb->get_var(
      "SELECT COUNT(DISTINCT user_id) FROM {$wpdb->usermeta} 
       WHERE meta_key = 'heirgapr_role' AND meta_value = 'admin'"
    );
    
    // Count users without heirgapr_role assigned
    $total_users = count_users();
    $total = $total_users['total_users'] ?? 0;
    $assigned = (int)$standard_count + (int)$manager_count + (int)$admin_count;
    $unassigned = $total - $assigned;
    
    return [
      'admin' => (int)$admin_count,
      'manager' => (int)$manager_count,
      'standard' => (int)$standard_count,
      'unassigned' => $unassigned,
    ];
  }

  /**
   * Verify AJAX request is allowed based on handler metadata
   * Checks nonce, permission, and capability
   * 
   * @param string $action AJAX action name (e.g. 'heirgapr_save_meta')
   * @return array ['allowed' => bool, 'error' => string|null]
   */
  public static function verify_ajax_request($action) {
    if (!isset(HEIRGAPR_Core::AJAX_HANDLERS[$action])) {
      self::debug_log("verify_ajax_request - Invalid action: {$action}");
      return ['allowed' => false, 'error' => 'Invalid AJAX action'];
    }

    $handler = HEIRGAPR_Core::AJAX_HANDLERS[$action];
    self::debug_log("verify_ajax_request - Action: {$action}, Public: " . ($handler['public'] ? 'yes' : 'no') . ", Capability: {$handler['capability']}");

    // Check if public
    if (!$handler['public'] && !is_user_logged_in()) {
      self::debug_log("verify_ajax_request - Not logged in for non-public action");
      return ['allowed' => false, 'error' => 'Must be logged in'];
    }

    // Check capability
    if ($handler['capability']) {
      $user_can = self::user_can($handler['capability']);
      self::debug_log("verify_ajax_request - Checking capability {$handler['capability']}: " . ($user_can ? 'YES' : 'NO'));
      if (!$user_can) {
        return ['allowed' => false, 'error' => 'Permission denied'];
      }
    }

    // Check nonce for user-triggered actions
    // WordPress.org compliance: use explicit check_ajax_referer()
    if ($handler['user_triggered']) {
      $nonce_action = is_user_logged_in() ? 'heirgapr_admin_nonce' : 'heirgapr_public_nonce';
      
      // Use check_ajax_referer with $die = false to get boolean return
      if (!check_ajax_referer($nonce_action, 'security', false)) {
        self::debug_log("verify_ajax_request - Nonce verification failed for action: {$nonce_action}");
        return ['allowed' => false, 'error' => 'Security check failed. Please refresh and try again.'];
      }
      
      self::debug_log("verify_ajax_request - Nonce verification passed for action: {$nonce_action}");
    }

    self::debug_log("verify_ajax_request - ALLOWED for {$action}");
    return ['allowed' => true, 'error' => null];
  }

  /**
   * Explicit nonce verification for WordPress.org scanner compliance
   * Checks nonce with appropriate action based on user login status
   * Dies with JSON error if nonce check fails
   * 
   * @param bool $die_on_fail If true, wp_die() on nonce failure. If false, return bool.
   * @return bool|void Returns true if nonce valid, false/dies if not
   */
  public static function verify_nonce($die_on_fail = true) {
    $nonce = isset($_REQUEST['security']) ? sanitize_text_field(wp_unslash($_REQUEST['security'])) : null;
    $nonce_action = is_user_logged_in() ? 'heirgapr_admin_nonce' : 'heirgapr_public_nonce';
    
    if (!$nonce || !wp_verify_nonce($nonce, $nonce_action)) {
      if ($die_on_fail) {
        wp_send_json_error(['message' => __('Security check failed. Please refresh and try again.', 'heirloom-gallery')], 403);
      }
      return false;
    }
    
    return true;
  }

  // ========== USER RESTRICTIONS (Gallery Access Limitations) ==========

  /**
   * Check if a user can be restricted (standard or manager role only)
   * Admins cannot be restricted
   * 
   * @param int $user_id
   * @return bool True if user can be restricted
   */
  public static function can_be_restricted($user_id) {
    $user_id = intval($user_id);
    if (!$user_id) {
      return false;
    }

    $user_role = self::get_user_role($user_id);
    return in_array($user_role, ['standard', 'manager']);
  }

  /**
   * Check if user has restrictions on gallery access
   * 
   * @param int $user_id
   * @return bool True if user has restrictions set
   */
  public static function is_user_restricted($user_id) {
    $user_id = intval($user_id);
    if (!$user_id) {
      return false;
    }

    $restrictions = get_user_meta($user_id, HEIRGAPR_Core::META_USER_RESTRICTIONS, true);
    return !empty($restrictions) && is_array($restrictions) && count($restrictions) > 0;
  }

  /**
   * Get collection IDs that a user is restricted to
   * Returns empty array if user is not restricted
   * 
   * @param int $user_id
   * @return array Array of collection IDs, empty if unrestricted
   */
  public static function get_user_restrictions($user_id) {
    $user_id = intval($user_id);
    if (!$user_id) {
      return [];
    }

    $restrictions = get_user_meta($user_id, HEIRGAPR_Core::META_USER_RESTRICTIONS, true);
    if (!is_array($restrictions)) {
      return [];
    }

    // Ensure all IDs are integers
    return array_map('intval', array_filter($restrictions, function($id) {
      return !empty($id) && is_numeric($id);
    }));
  }

  /**
   * Check if user can access a specific collection
   * Returns true if user is unrestricted OR if collection is in user's allowed list
   * 
   * @param int $user_id
   * @param int $collection_id
   * @return bool
   */
  public static function user_can_access_collection($user_id, $collection_id) {
    $user_id = intval($user_id);
    $collection_id = intval($collection_id);

    if (!$user_id || !$collection_id) {
      return false;
    }

    // Unrestricted users can access all collections
    if (!self::is_user_restricted($user_id)) {
      return true;
    }

    $allowed_collections = self::get_user_restrictions($user_id);
    return in_array($collection_id, $allowed_collections);
  }

  /**
   * Check if user can access an album (for restricted users)
   * Returns true if user is unrestricted OR album is in one of their accessible collections
   * @param int $user_id User ID
   * @param int $album_id Album CPT post ID
   * @return bool True if user can access the album
   */
  public static function user_can_access_album($user_id, $album_id) {
    $user_id = intval($user_id);
    $album_id = intval($album_id);

    if (!$user_id || !$album_id) {
      return false;
    }

    // Unrestricted users can access all albums
    if (!self::is_user_restricted($user_id)) {
      return true;
    }

    // For restricted users, check if album is in one of their accessible collections
    global $wpdb;
    $junction_table = $wpdb->prefix . 'heirloom_collection_albums';
    
    $allowed_collections = self::get_user_restrictions($user_id);
    if (empty($allowed_collections)) {
      return false; // No accessible collections
    }

    // Check if this album belongs to any of the user's allowed collections
    $placeholders = implode(',', array_fill(0, count($allowed_collections), '%d'));
    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Placeholders are safely generated from array_fill
    return (bool)$wpdb->get_var($wpdb->prepare(
      "SELECT COUNT(*) FROM {$junction_table} WHERE album_id = %d AND collection_id IN ({$placeholders})",
      $album_id,
      ...$allowed_collections
    ));
  }

  /**
   * Check if user can access an image
   * 
   * An image is accessible if it's in at least one album the user can access.
   * Unrestricted users can access all images.
   * Restricted users can only access images in albums within their allowed collections.
   * 
   * @param int $user_id User ID
   * @param int $image_id Image post ID
   * @return bool True if user can access the image
   */
  public static function user_can_access_image($user_id, $image_id) {
    $user_id = intval($user_id);
    $image_id = intval($image_id);

    if (!$user_id || !$image_id) {
      return false;
    }

    // Unrestricted users can access all images
    if (!self::is_user_restricted($user_id)) {
      return true;
    }

    // For restricted users, check if image is in an album they can access
    global $wpdb;
    $album_junction_table = $wpdb->prefix . 'heirloom_album_images';
    
    // Get all albums for this image
    $albums = $wpdb->get_col($wpdb->prepare(
      "SELECT album_id FROM {$album_junction_table} WHERE image_id = %d",
      $image_id
    ));
    
    if (empty($albums)) {
      return false; // Image not in any album
    }

    // Check if user can access any of these albums
    foreach ($albums as $album_id) {
      if (self::user_can_access_album($user_id, intval($album_id))) {
        return true;
      }
    }

    return false;
  }

  /**
   * Set restrictions for a user and disable incompatible capabilities
   * 
   * Restrictions require that these capabilities are disabled:
   * - can_manage_users
   * - can_manage_settings
   * 
   * If user has can_manage_albums, those restrictions apply:
   * - Only show albums from allowed collections
   * - Only show those collections in manager
   * - Hide collection management section
   * 
   * @param int $user_id
   * @param array $collection_ids Array of collection IDs to restrict to
   * @return array ['success' => bool, 'message' => string, 'disabled_caps' => array]
   */
  public static function set_user_restrictions($user_id, $collection_ids = []) {
    $user_id = intval($user_id);
    if (!$user_id) {
      return [
        'success' => false,
        'message' => __('Invalid user ID', 'heirloom-gallery'),
        'disabled_caps' => []
      ];
    }

    // Verify user can be restricted
    if (!self::can_be_restricted($user_id)) {
      $user_role = self::get_user_role($user_id);
      /* translators: %s is the user's role (e.g., "Administrator", "Editor") */
      return [
        'success' => false,
        /* translators: %s is the user's role */
        'message' => sprintf(__('Only standard and manager users can be restricted. This user is "%s".', 'heirloom-gallery'), $user_role),
        'disabled_caps' => []
      ];
    }

    // Normalize collection IDs
    if (!is_array($collection_ids)) {
      $collection_ids = [];
    }
    $collection_ids = array_map('intval', array_filter($collection_ids, function($id) {
      return !empty($id) && is_numeric($id);
    }));

    // Get current user capabilities
    $current_caps = self::get_capabilities($user_id);
    $disabled_caps = [];

    // Force disable incompatible capabilities
    $must_disable = ['can_manage_users', 'can_manage_settings'];
    foreach ($must_disable as $cap) {
      if (!empty($current_caps[$cap])) {
        $current_caps[$cap] = false;
        $disabled_caps[] = $cap;
      }
    }

    // Update capabilities
    update_user_meta($user_id, HEIRGAPR_Core::META_USER_CAPABILITIES, $current_caps);

    // Update restrictions
    if (!empty($collection_ids)) {
      update_user_meta($user_id, HEIRGAPR_Core::META_USER_RESTRICTIONS, $collection_ids);
      // If setting restrictions, unblock the user (if they were blocked)
      self::unblock_user_access($user_id);
    } else {
      // Empty array means remove restrictions
      delete_user_meta($user_id, HEIRGAPR_Core::META_USER_RESTRICTIONS);
      // Also unblock the user (if they were blocked)
      self::unblock_user_access($user_id);
    }

    return [
      'success' => true,
      'message' => __('User restrictions updated successfully', 'heirloom-gallery'),
      'disabled_caps' => $disabled_caps
    ];
  }

  /**
   * Remove all restrictions from a user (unrestrict them)
   * Does NOT restore previously disabled capabilities - that's manual
   * 
   * @param int $user_id
   * @return bool Success
   */
  public static function remove_user_restrictions($user_id) {
    $user_id = intval($user_id);
    if (!$user_id) {
      return false;
    }

    return delete_user_meta($user_id, HEIRGAPR_Core::META_USER_RESTRICTIONS);
  }

  /**
   * Check if an album can be edited/modified by the current user
   * Collection uploads albums are system-protected and cannot be edited
   * 
   * @param int $album_id Album post ID
   * @return bool True if can be edited, false if protected
   */
  public static function can_edit_album($album_id) {
    // Unorganized albums are system-protected
    if (HEIRGAPR_Database::is_unorganized_album($album_id)) {
      return false;
    }
    return true;
  }

  /**
   * Check if an album can be deleted by the current user
   * Unorganized albums are system-protected and cannot be deleted
   * 
   * @param int $album_id Album post ID
   * @return bool True if can be deleted, false if protected
   */
  public static function can_delete_album($album_id) {
    // Unorganized albums are system-protected
    if (HEIRGAPR_Database::is_unorganized_album($album_id)) {
      return false;
    }
    return true;
  }

  /**
   * Get the default collection for upload destination for a user
   * 
   * For unrestricted users: returns null (uploads to main unorganized pile)
   * For restricted users: returns first allowed collection (alphabetically)
   * 
   * @param int $user_id User ID
   * @return int|null Collection ID or null if unrestricted
   */
  public static function get_user_default_collection($user_id) {
    $user_id = intval($user_id);
    if (!$user_id) {
      return null;
    }

    // Unrestricted users have no default - they upload to main pile
    if (!self::is_user_restricted($user_id)) {
      return null;
    }

    // Get user's allowed collections
    $allowed = self::get_user_restrictions($user_id);
    if (empty($allowed)) {
      return null;
    }

    // Get collection details to sort alphabetically
    require_once dirname(__FILE__) . '/class-database.php';
    $all_collections = HEIRGAPR_Database::get_collections();
    
    // Filter to only allowed collections
    $allowed_collections = array_filter($all_collections, function($col) use ($allowed) {
      return in_array($col->ID, $allowed);
    });

    // Sort by name
    usort($allowed_collections, function($a, $b) {
      return strcmp($a->name, $b->name);
    });

    // Return first one
    if (!empty($allowed_collections)) {
      return reset($allowed_collections)->ID;
    }

    return null;
  }
}

