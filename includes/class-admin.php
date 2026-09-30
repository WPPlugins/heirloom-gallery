<?php
/**
 * Heirloom Admin Dashboard & Pages
 * Handles admin menu, dashboard rendering, and first-time setup wizard
 */

if (!defined('ABSPATH')) exit;

class HEIRGAPR_Admin {
  
  /**
   * Add plugin action links (on plugins page)
   * Hooked to: plugin_action_links_heirloom-gallery/heirloom-gallery.php
   * 
   * Safety check: Only add if Freemius hasn't already added them
   * (in case Freemius auto-registration ever starts working)
   */
  public static function add_plugin_action_links($links) {
    // Upgrade link placeholder - add-ons will provide specific upgrade flows
    // For now, core is completely free
    // Uncomment when add-ons are ready:
    // $upgrade_url = HEIRGAPR_Core::get_upgrade_url();
    // if (!empty($upgrade_url)) {
    //   $links['upgrade'] = '<a href="' . esc_url($upgrade_url) . '" ... target="_blank" rel="noopener noreferrer">⭐ Upgrade</a>';
    // }
    
    return $links;
  }
  
  /**
   * Register admin menu and submenus
   */
  public static function register_menu() {
    add_menu_page(
      __('Heirloom Gallery', 'heirloom-gallery'),
      __('Heirloom Gallery', 'heirloom-gallery'),
      'manage_options',
      'heirloom-gallery-welcome',
      ['HEIRGAPR_Admin', 'render_welcome_page'],
      'dashicons-images-alt',
      99
    );

    // Welcome submenu (first item - duplicate of parent)
    add_submenu_page(
      'heirloom-gallery-welcome',
      __('Welcome', 'heirloom-gallery'),
      __('👋 Welcome', 'heirloom-gallery'),
      'manage_options',
      'heirloom-gallery-welcome',
      ['HEIRGAPR_Admin', 'render_welcome_page']
    );

    // Docs submenu (external link)
    add_submenu_page(
      'heirloom-gallery-welcome',
      __('Documentation', 'heirloom-gallery'),
      __('📚 Documentation', 'heirloom-gallery'),
      'manage_options',
      'heirloom-docs-link',
      function() {} // Empty callback - external link will be redirected by redirect_external_menus()
    );

    // Add-ons submenu
    add_submenu_page(
      'heirloom-gallery-welcome',
      __('Add-ons', 'heirloom-gallery'),
      __('🧩 Add-ons', 'heirloom-gallery'),
      'manage_options',
      'heirloom-addons',
      ['HEIRGAPR_Addons', 'render_addons_page']
    );
  }

  /**
   * Enqueue admin CSS
   */
  public static function enqueue_admin_styles() {
    // Only enqueue on Heirloom Gallery pages
    $screen = get_current_screen();
    if (!$screen) {
      return;
    }
    
    // Check if we're on a Heirloom Gallery admin page
    $page_param = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
    $is_heirloom_page = (
      strpos($screen->base, 'heirloom') !== false || 
      strpos($screen->id, 'heirloom') !== false ||
      strpos($page_param, 'heirloom') !== false
    );
    
    if (!$is_heirloom_page) {
      return;
    }

    wp_enqueue_style(
      'heirloom-gallery-admin',
      heirgapr_PLUGIN_URL . 'gallery-admin.css',
      [],
      '1.0'
    );
  }

  /**
   * Redirect external menu links (Docs, Upgrade)
   */
  public static function redirect_external_menus() {
    global $submenu;
    
    if (!isset($submenu['heirloom-gallery-welcome'])) {
      HEIRGAPR_Logger::log('[Redirect Menu] No heirloom-gallery-welcome submenu found');
      return;
    }
    
    foreach ($submenu['heirloom-gallery-welcome'] as &$item) {
      if (isset($item[2])) {
        if ($item[2] === 'heirloom-docs-link') {
          $item[2] = 'https://wpheirloom.com/gallery/docs/';
          HEIRGAPR_Logger::debug('[Redirect Menu] Set docs link');
        } elseif ($item[2] === 'heirloom-upgrade-link') {
          // Use embedded checkout page (respects is_live => false for sandbox mode)
          $upgrade_url = HEIRGAPR_Core::get_upgrade_url();
          if (!empty($upgrade_url)) {
            $item[2] = $upgrade_url;
          }
          HEIRGAPR_Logger::debug('[Redirect Menu] Using embedded checkout URL for menu item');
        } elseif ($item[2] === 'heirloom-gallery-checkout') {
          // External upgrade URL - links to Freemius checkout
          $upgrade_url = HEIRGAPR_Core::get_upgrade_url();
          if (!empty($upgrade_url)) {
            $item[2] = $upgrade_url;
          }
          HEIRGAPR_Logger::debug('[Redirect Menu] Set checkout to external upgrade URL');
        }
      }
    }
  }

  /**
   * Render setup wizard page (accessible via heirgapr-setup-wizard submenu)
   */
  public static function render_setup_wizard_page() {
    if (!current_user_can('manage_options')) {
      wp_die('Unauthorized');
    }

    // Reset wizard completion flag to show wizard
    delete_option('heirloom_setup_wizard_completed');
    self::render_welcome_page();
  }

  /**
   * Render welcome page (post-activation landing page)
   */
  public static function render_welcome_page() {
    if (!current_user_can('manage_options')) {
      wp_die('You do not have permission to access this page.');
    }
    
    // Always use embedded checkout (respects is_live => false for sandbox mode)
    // Wrapped in try-catch to handle Freemius callback timing issues
    try {
      $upgrade_url = HEIRGAPR_Core::get_upgrade_url();
    } catch (Throwable $e) {
      HEIRGAPR_Logger::log('[render_welcome_page] Error getting upgrade URL: ' . $e->getMessage(), 'warning');
      // Fallback to embedded checkout page
      $upgrade_url = admin_url('admin.php?page=heirloom-gallery-checkout');
    }
    
    // Get front-end gallery page URL
    $gallery_page_id = (int)get_option('HEIRGAPR_Gallery_page_id', 0);
    $gallery_url = $gallery_page_id ? get_permalink($gallery_page_id) : home_url('/heirloom-gallery/');
    
    // No pro version anymore - all features available
    $is_pro = false;
    ?>
    <div class="heirloom-welcome-page">
      <div class="wrap">
        <!-- Welcome Header -->
        <div class="heirloom-welcome-header">
          <h1>👋 Welcome to Heirloom Gallery</h1>
          <p>Your private media archive is ready to use</p>
        </div>

        <!-- Quick Start Links -->
        <div class="heirloom-welcome-quick-start">
          <a href="<?php echo esc_url($gallery_url); ?>" class="heirloom-welcome-card">
            <strong>📸 Go to Gallery</strong>
            <small>Manage photos, albums, and people</small>
          </a>

          <a href="https://wpheirloom.com/gallery/docs/" target="_blank" class="heirloom-welcome-card">
            <strong>📚 Documentation</strong>
            <small>Learn features and best practices</small>
          </a>
        </div>

        <!-- Feature Comparison Table -->
        <div class="heirloom-welcome-section">
          <h2>Feature Overview</h2>
          <table class="heirloom-feature-table">
            <thead>
              <tr>
                <th>Feature</th>                
                <th>&nbsp;</th>
              </tr>
            </thead>
            <tbody>
              <tr>
                <td>Albums</td>                
                <td><span class="heirloom-pro-value">Unlimited</span></td>
              </tr>
              <tr>
                <td>People Tags</td>                
                <td><span class="heirloom-pro-value">Unlimited</span></td>
              </tr>
              <tr>
                <td>Custom Metadata Fields</td>                
                <td><a href="<?php echo esc_url(HEIRGAPR_Addons::get_addon_checkout_url(35405, 'heirloom-gallery-custom-fields-addon')); ?>" class="heirloom-pro-value" target="_blank" rel="noopener noreferrer" style="text-decoration: underline;">Available with Add-on</a></td>
              </tr>
              <tr>
                <td>Album & People Sharing</td>                
                <td><span class="heirloom-check">✓</span></td>
              </tr>
              <tr>
                <td>Custom Share Expirations</td>                
                <td><span class="heirloom-check">✓</span></td>
              </tr>
              <tr>
                <td>Likes & Comments</td>                                
                <td><a href="<?php echo esc_url(HEIRGAPR_Addons::get_addon_checkout_url(36370, 'heirloom-gallery-engagement-addon')); ?>" class="heirloom-pro-value" target="_blank" rel="noopener noreferrer" style="text-decoration: underline;">Available with Add-on</a></td>
              </tr>
              <tr>
                <td>Analytics Dashboard</td>                
                <td><span class="heirloom-check">✓</span></td>
              </tr>
              <tr>
                <td>Bulk Operations</td>                
                <td><span class="heirloom-check">✓</span></td>
              </tr>
              <tr>
                <td>Image Recovery (Trash)</td>                
                <td><span class="heirloom-check">✓</span> <?php echo esc_html(HEIRGAPR_Core::DELETION_GRACE_PERIOD_DAYS); ?> days</td>
              </tr>
            </tbody>
          </table>
        </div>

        <!-- Help Footer -->
        <div class="heirloom-welcome-footer">
          <p>Need help? Visit our <a href="https://wpheirloom.com/gallery/docs/">documentation</a> for guides, troubleshooting, and FAQs.</p>
        </div>
      </div>
    </div>
    <?php
  }

  /**
   * Render dashboard page
   */
  public static function render_dashboard() {
    if (!current_user_can('manage_options')) {
      wp_die('You do not have permission to access this page.');
    }
    
    // Render dashboard (wizard removed - all settings in Gallery Manager)
    self::render_dashboard_content();
  }

  /**
   * Render dashboard content (after setup complete)
   */
  public static function render_dashboard_content() {
    $gallery_page_id = get_option('HEIRGAPR_Gallery_page_id');
    $dashboard_page_id = get_option('HEIRGAPR_Gallery_dashboard_page_id');
    $access_model = get_option('HEIRGAPR_Gallery_access_model', 'private');
    
    $total_photos = HEIRGAPR_Database::count_images();
    $total_albums = HEIRGAPR_Database::count_albums();
    $total_people = HEIRGAPR_Database::count_people();
    $is_pro = false; // No pro version
    
    $dashboard_url = esc_url(get_permalink($dashboard_page_id));
    
    ?>
    <div class="wrap heirgapr-admin-dashboard">
      <h1>Heirloom Gallery</h1>
      
      <div class="heirgapr-admin-card">
        <!-- Gradient Header (subtitle and status) -->
        <div class="heirgapr-admin-card-header">
          <h2>Dashboard Overview</h2>
          <p>Your photo management hub. Organize, share, and explore your memories in one beautiful place.</p>
          <div class="heirgapr-admin-status">
            <div class="heirgapr-admin-access-badge">
              <?php 
              $model_labels = [
                'private' => '🔒 Private Access',
                'invite' => '👥 Invite-Only',
                'public' => '🔗 Public Link'
              ];
              echo esc_html($model_labels[$access_model] ?? '🔒 Private');
              ?>
            </div>
            <?php if ($is_pro): ?>
              <div class="heirgapr-admin-pro-badge">✨ PRO Member</div>
            <?php endif; ?>
          </div>
        </div>
        
        <!-- Card Content -->
        <div class="heirgapr-admin-card-content">
        <!-- Stats Label -->
        <h3 class="heirgapr-admin-section-title">Current Gallery Counts</h3>
        
        <!-- Stats Grid -->
        <div class="heirgapr-admin-stats-grid">
          <div class="heirgapr-admin-stat-card">
            <div class="heirgapr-admin-stat-number stat-blue">
              <?php echo number_format($total_photos); ?>
            </div>
            <div class="heirgapr-admin-stat-label">Photos</div>
          </div>
          
          <div class="heirgapr-admin-stat-card">
            <div class="heirgapr-admin-stat-number stat-green">
              <?php echo number_format($total_albums); ?>
            </div>
            <div class="heirgapr-admin-stat-label">Albums</div>
          </div>
          
          <div class="heirgapr-admin-stat-card">
            <div class="heirgapr-admin-stat-number stat-orange">
              <?php echo number_format($total_people); ?>
            </div>
            <div class="heirgapr-admin-stat-label">People Tagged</div>
          </div>
        </div>
        
        <!-- Primary CTA Button -->
        <div class="heirgapr-admin-cta-section">
          <a href="<?php echo esc_url($dashboard_url); ?>" class="heirgapr-admin-cta-button">
            → Go to Gallery Manager
          </a>
          <p class="heirgapr-admin-help-text">All your settings and photo management tools are in the Gallery Manager</p>
        </div>
        
        <!-- Quick Links -->
        <div class="heirgapr-admin-quick-links">
          <h2>Quick Actions</h2>
          <ul>
            <li>
              <a href="<?php echo esc_url(get_permalink($gallery_page_id)); ?>" target="_blank">
                📸 View Gallery
              </a>
            </li>
            <li>
              <a href="<?php echo esc_url($dashboard_url); ?>">
                ⚙️ Gallery Manager
              </a>
            </li>
            <li>
              <a href="https://wpheirloom.com/gallery/docs/" target="_blank">
                📚 Documentation
              </a>
            </li>
          </ul>
        </div>
      </div>
    </div>
    <?php
  }

  /**
   * Get the direct upgrade URL (bypasses broken Freemius embedded page)
   */
  public static function get_freemius_upgrade_url() {
    // Always use direct checkout URL
    return HEIRGAPR_Core::get_upgrade_url();
  }

  /**
   * Get the support URL
   */
  public static function get_freemius_support_url() {
    return 'https://wpheirloom.com/gallery/pro-support/';
  }
}
