<?php

if (!defined('ABSPATH')) exit;

class HEIRGAPR_Dashboard {
  
  // Dashboard sections are centralized in HEIRGAPR_Core::DASHBOARD_SECTIONS
  
  // Role capability defaults (now centralized in HEIRGAPR_Core, keeping reference here for backward compatibility)
  // Use HEIRGAPR_Core::ROLE_CAPABILITY_DEFAULTS instead
  const ROLE_CAPABILITY_DEFAULTS = [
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
  ];

  // URLs and keys
  const PRO_UPGRADE_URL = '#';
  
  // Role names and descriptions (now centralized in HEIRGAPR_Core, keeping reference here for backward compatibility)
  const ROLE_DISPLAY_NAMES = [
    'admin' => 'Admin',
    'manager' => 'Manager',
    'standard' => 'Standard',
  ];
  
  // Role icons (standardized across dashboard)
  const ROLE_ICONS = [];
  
  // Role descriptions - displayed on the user management dashboard
  const ROLE_DESCRIPTIONS = [
    'admin' => 'Full access to all features, users, and settings',
    'manager' => 'Can upload, edit, and organize photos; manage albums',
    'standard' => 'Can view, like, comment, and share images',
  ];

  // Color schemes for settings UI
  const COLOR_SCHEMES = [
    'pro' => ['bg' => '#f0f9ff', 'border' => '#667eea'],           // Light Blue + Purple
    'performance' => ['bg' => '#f0fdf4', 'border' => '#10b981'],   // Light Green + Emerald
    'engagement' => ['bg' => '#fdf2f8', 'border' => '#ec4899'],    // Light Pink + Rose
    'system' => ['bg' => '#f1f5f9', 'border' => '#64748b'],        // Light Slate + Slate
    'insights' => ['bg' => '#fffbeb', 'border' => '#f59e0b'],      // Light Amber + Amber
    'security' => ['bg' => '#fef2f2', 'border' => '#ef4444'],      // Light Red + Red
  ];

  /**
   * Enqueue dashboard styles and scripts early (before head closes)
   * This is called via wp_enqueue_scripts hook, not from within the shortcode
   */
  public static function enqueue_dashboard_assets() {
    // Don't enqueue on admin pages
    if (is_admin()) {
      return;
    }

    // Always enqueue dashboard assets on frontend
    // The shortcode will use them if present, no harm if not
    $version = HEIRGAPR_Core::get_version();
    
    // Enqueue heirgapr-ui first (base dependency)
    wp_enqueue_style('heirgapr-ui', HEIRGAPR_PLUGIN_URL . 'fg-ui/fg-ui.css', [], $version);
    wp_enqueue_script('heirgapr-ui', HEIRGAPR_PLUGIN_URL . 'fg-ui/fg-ui.js', ['jquery'], $version, true);
    
    // Enqueue dashboard styles and scripts
    wp_enqueue_style('heirloom-gallery-admin', HEIRGAPR_PLUGIN_URL . 'gallery-admin.css', [], $version);
    wp_enqueue_style('heirloom-gallery', HEIRGAPR_PLUGIN_URL . 'gallery.css', ['heirgapr-ui'], $version);
    wp_enqueue_script('heirgapr-gallery', HEIRGAPR_PLUGIN_URL . 'gallery.js', ['heirgapr-ui', 'jquery'], $version, true);
    wp_enqueue_script('heirgapr-dashboard', HEIRGAPR_PLUGIN_URL . 'dashboard.js', ['heirgapr-gallery', 'jquery'], $version, true);
    
    // Localize gallery script with nonce and globals (dependencies for dashboard.js)
    HEIRGAPR_Core::localize_gallery_script();
    
    // Enqueue Dropzone.js library for file uploads (must come after heirgapr-ui, before dashboard.js)
    wp_enqueue_script('dropzone', HEIRGAPR_PLUGIN_URL . 'assets/js/dropzone.min.js', ['jquery'], '5.9.2', true);
    wp_enqueue_style('dropzone', HEIRGAPR_PLUGIN_URL . 'assets/css/dropzone.min.css', [], '5.9.2');
    
    // Enqueue and add inline styles for dashboard
    // Attach to heirloom-gallery (already enqueued above, guaranteed to exist)
    wp_enqueue_style('heirloom-gallery', HEIRGAPR_PLUGIN_URL . 'gallery.css', ['heirgapr-ui'], $version);
    
    $dashboard_styles = <<<'CSS'
        .heirgapr-admin-dashboard {
          max-width: 1200px;
        }
        .heirgapr-admin-header {
          display: none;
        }
        .heirgapr-admin-nav {
          display: flex;
          gap: 10px;
          margin-bottom: 30px;
        }
        .heirgapr-admin-card {
          background: white;
          border: 1px solid #e0e0e0;
          border-radius: 8px;
          padding: 25px;
          margin-bottom: 20px;
          box-shadow: 0 2px 4px rgba(0,0,0,0.05);
        }
        .heirgapr-admin-card h2 {
          margin-top: 0;
          color: #333;
          font-size: 24px;
          font-weight: 600;
        }
        .heirgapr-import-info {
          background: #f0f4ff;
          padding: 15px;
          border-radius: 6px;
          margin: 15px 0;
          border-left: 4px solid #667eea;
        }
        .heirgapr-import-stats {
          display: grid;
          grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
          gap: 15px;
          margin: 20px 0;
        }
        .heirgapr-stat {
          background: #f9f9f9;
          padding: 15px;
          border-radius: 6px;
          text-align: center;
        }
        .heirgapr-stat-value {
          font-size: 32px;
          font-weight: bold;
          color: #667eea;
          display: block;
        }
        .heirgapr-stat-label {
          font-size: 12px;
          color: #666;
          text-transform: uppercase;
          margin-top: 5px;
        }
        .heirgapr-progress-bar {
          width: 100%;
          height: 40px;
          background: #e0e0e0;
          border-radius: 20px;
          overflow: hidden;
          margin: 15px 0;
          position: relative;
        }
        .heirgapr-progress-fill {
          height: 100%;
          background: linear-gradient(90deg, #667eea 0%, #764ba2 100%);
          width: 0%;
          transition: width 0.3s ease;
          display: flex;
          align-items: center;
          justify-content: center;
          color: white;
          font-weight: bold;
        }
        .heirgapr-import-log {
          background: #f9f9f9;
          padding: 15px;
          border-radius: 6px;
          max-height: 200px;
          overflow-y: auto;
          font-family: monospace;
          font-size: 12px;
          margin-top: 15px;
        }
        .heirgapr-log-item {
          padding: 4px 0;
          border-bottom: 1px solid #e0e0e0;
        }
        .heirgapr-log-item:last-child {
          border-bottom: none;
        }
        .heirgapr-log-success { color: #10b981; }
        .heirgapr-log-skip { color: #f59e0b; }
        .heirgapr-log-error { color: #ef4444; }
        
        /* Drag & Drop Uploader Styles */
        .heirgapr-dropzone {
          border: 3px dashed #ccc;
          border-radius: 12px;
          padding: 40px 20px;
          text-align: center;
          background: #fafafa;
          cursor: pointer;
          transition: all 0.3s ease;
        }
        .heirgapr-dropzone:hover {
          border-color: #667eea;
          background: #f5f7ff;
        }
        .heirgapr-dropzone.dragging {
          border-color: #667eea;
          background: linear-gradient(135deg, rgba(102, 126, 234, 0.1) 0%, rgba(118, 75, 162, 0.1) 100%);
          transform: scale(1.02);
        }
        .heirgapr-upload-list {
          max-height: 300px;
          overflow-y: auto;
          border: 1px solid #e0e0e0;
          border-radius: 6px;
          padding: 10px;
        }
        .heirgapr-upload-item {
          display: flex;
          align-items: center;
          gap: 10px;
          padding: 10px;
          background: white;
          border: 1px solid #e0e0e0;
          border-radius: 6px;
          margin-bottom: 8px;
        }
        .heirgapr-upload-item:last-child {
          margin-bottom: 0;
        }
        .heirgapr-upload-thumb {
          width: 50px;
          height: 50px;
          object-fit: cover;
          border-radius: 4px;
        }
        .heirgapr-upload-info {
          flex: 1;
        }
        .heirgapr-upload-name {
          font-weight: 600;
          font-size: 14px;
          margin-bottom: 4px;
        }
        .heirgapr-upload-size {
          font-size: 12px;
          color: #666;
        }
        .heirgapr-upload-remove {
          background: #ef4444;
          color: white;
          border: none;
          padding: 6px 12px;
          border-radius: 4px;
          cursor: pointer;
          font-size: 12px;
        }
        .heirgapr-upload-remove:hover {
          background: #dc2626;
        }
        
        /* Settings Tab Navigation */
        .heirgapr-settings-tab-nav {
          display: flex;
          flex-wrap: wrap;
          list-style: none;
          padding-left: 0;
          margin-bottom: 0;
          gap: 0;
          border-bottom: 2px solid #e5e7eb;
        }
        
        .heirgapr-settings-tab-nav .heirgapr-nav-item {
          display: block;
          margin: 0;
        }
        
        .heirgapr-settings-tab-nav .heirgapr-nav-link {
          display: inline-block;
          padding: 0.75rem 1.25rem;
          background: transparent;
          border: none;
          border-bottom: 3px solid transparent;
          color: #6c757d;
          font-weight: 600;
          font-size: 0.95rem;
          cursor: pointer;
          transition: all 0.2s ease-in-out;
          white-space: nowrap;
        }
        
        .heirgapr-settings-tab-nav .heirgapr-nav-link:hover:not(.active) {
          color: #495057;
          border-bottom-color: #dee2e6;
        }
        
        .heirgapr-settings-tab-nav .heirgapr-nav-link.active {
          color: #0d6efd;
          border-bottom-color: #0d6efd;
          background-color: transparent;
        }
        
        /* Tab Navigation Fixes */
        .nav-tabs .nav-link {
          color: #495057;
          font-weight: 500;
        }
        .nav-tabs .nav-link:hover {
          background-color: #e9ecef;
          color: #212529;
          border-color: transparent;
        }
        .nav-tabs .nav-link.active {
          color: #667eea;
          font-weight: 600;
        }
        .nav-tabs .nav-link.active:hover {
          background-color: white;
          color: #667eea;
        }

        /* Disabled Tab Styling */
        .heirgapr-tab-disabled {
          opacity: 0.5;
          cursor: not-allowed;
          color: #999 !important;
        }
        .heirgapr-tab-disabled:hover {
          background-color: transparent !important;
          color: #999 !important;
        }
        .heirgapr-tab-disabled::after {
          content: ' 🔒';
          font-size: 0.85em;
        }
        
        /* Settings Style Schemes */
        .heirgapr-setting-box {
          padding: 15px;
          border-radius: 6px;
          border-left: 4px solid transparent;
        }
        
        /* Pro Features Style */
        .heirgapr-setting-pro {
          background: #f0f9ff;
          border-left-color: #667eea;
        }
        
        /* Performance Settings Style */
        .heirgapr-setting-performance {
          background: #f0fdf4;
          border-left-color: #10b981;
        }
        
        /* Engagement Settings Style */
        .heirgapr-setting-engagement {
          background: #fdf2f8;
          border-left-color: #ec4899;
        }
        
        /* System Settings Style */
        .heirgapr-setting-system {
          background: #f1f5f9;
          border-left-color: #64748b;
        }
        
        /* Insights Settings Style */
        .heirgapr-setting-insights {
          background: #fffbeb;
          border-left-color: #f59e0b;
        }
        
        /* Security Settings Style */
        .heirgapr-setting-security {
          background: #fef2f2;
          border-left-color: #ef4444;
        }

        /* Dropdown styling for settings */
        .heirgapr-setting-box select {
          max-width: 400px;
        }

        /* Help & Support Section */
        .heirgapr-help-support-grid {
          display: grid;
          grid-template-columns: 1fr 1fr;
          gap: 15px;
        }

        .heirgapr-help-card {
          padding: 15px;
          border: 1px solid;
          border-radius: 6px;
        }

        .heirgapr-help-card-kb {
          background: #f0f9ff;
          border-color: #bfdbfe;
        }

        .heirgapr-help-card-support {
          background: #fef3c7;
          border-color: #fcd34d;
        }

        .heirgapr-help-card-support.free {
          background: #f3f4f6;
          border-color: #d1d5db;
        }

        .heirgapr-help-card-title {
          margin: 0 0 10px 0;
          font-weight: 600;
          font-size: 20px;
          line-height: 1.4;
        }

        .heirgapr-help-card-kb .heirgapr-help-card-title {
          color: #1e40af;
        }

        .heirgapr-help-card-support .heirgapr-help-card-title {
          color: #92400e;
        }

        .heirgapr-help-card-support.free .heirgapr-help-card-title {
          color: #6b7280;
        }

        .heirgapr-help-card-description {
          margin: 0 0 40px 0;
          font-size: 16px;
          color: #1f2937;
          line-height: 1.5;
        }

        #heirgapr-no-shares {
          border: 1px solid #ddd;
          background: #f9f9f9;
        }
      CSS;
    
    wp_add_inline_style('heirloom-gallery', $dashboard_styles);
  }

  public static function sc_admin_dashboard() {
    // Styles and scripts are now enqueued early via wp_enqueue_scripts hook
    // (see enqueue_dashboard_assets method)
    
    // Start output buffering
    ob_start();
    
    try {
      // Security check: must be logged in
      if (!is_user_logged_in()) {
        return HEIRGAPR_Core::render_access_denied_prompt(
          'Gallery Manager - Access Required',
          'You must be logged in to access the Gallery Manager'
        );
      }

      // Security check: user must have manager-level capabilities
      $current_user_id = get_current_user_id();
      
      if (!HEIRGAPR_Auth::user_can_access_gallery_manager($current_user_id)) {
        return HEIRGAPR_Core::render_access_denied_prompt(
          'Gallery Manager - Access Restricted',
          'You do not have sufficient permissions to access the Gallery Manager. Please contact the administrator to request access.',
          'insufficient_permissions'
        );
      }

      // Ensure private directories exist
      HEIRGAPR_Core::priv_root_abs();

      ?>
      <div class="heirgapr-admin-dashboard">
      <div class="heirgapr-admin-header">
        <h1>🖼️ Gallery Admin Dashboard</h1>
        <p>Manage your family photo gallery</p>
      </div>

      <div class="heirgapr-admin-nav-bar">
        <?php 
          $gallery_page_id = get_option('HEIRGAPR_Gallery_page_id', '');
          $gallery_url = !empty($gallery_page_id) ? get_permalink($gallery_page_id) : site_url('/gallery');
        ?>
        <a href="<?php echo esc_url($gallery_url); ?>" class="btn btn-outline-primary">← Back to Gallery</a>
      </div>

      <?php
      // Get current usage counts for header badge
      // Query the actual counts from the database
      if (!class_exists('HEIRGAPR_Database')) {
        require_once dirname(__FILE__) . '/class-database.php';
      }
      $current_albums = HEIRGAPR_Database::count_albums_cpt();
      $current_people = HEIRGAPR_Database::count_people_cpt();
      
      ?>
      
      <!-- Tab Navigation -->
      <ul class="nav nav-tabs" id="adminTabs" role="tablist">
        <?php 
        $sections = HEIRGAPR_Core::get_dashboard_sections();
        $current_user_id = get_current_user_id();
        $first_accessible_section = self::get_first_accessible_dashboard_section($current_user_id);
        $first_visible = true;
        
        foreach ($sections as $section_id => $section): 
          if (!self::can_view_section($section_id, $current_user_id)) {
            continue;
          }
          
          // All sections are accessible now
        ?>
        <li class="heirgapr-nav-item" role="presentation">
          <button class="heirgapr-nav-link<?php echo esc_attr($first_visible ? ' active' : ''); ?>" id="<?php echo esc_attr($section['tab_id']); ?>" data-heirloom-toggle="tab" data-heirloom-target="#<?php echo esc_attr($section['panel_id']); ?>" type="button">
            <span class="nav-label-full"><?php echo esc_html($section['label']); ?></span>
            <span class="nav-label-short"><?php echo esc_html($section['short_label']); ?></span>
          </button>
        </li>
        <?php 
          $first_visible = false;
        endforeach; 
        ?>
      </ul>

      <?php
      // Get limits for display
      $max_albums = self::get_limit('albums');
      $max_people = self::get_limit('people');
      $max_batch = self::get_limit('upload_batch');
      
      // Calculate percentages for free users
      $albums_percent = $max_albums > 100 ? 0 : ($current_albums / $max_albums * 100);
      $people_percent = $max_people > 100 ? 0 : ($current_people / $max_people * 100);
      ?>

      <!-- Tab Content -->
      <div class="tab-content" id="adminTabContent">
        
        <!-- UPLOAD TAB -->
        <div class="tab-pane fade<?php echo esc_attr($first_accessible_section === 'upload' ? ' show active' : ''); ?>" id="upload-panel" role="tabpanel" data-heirloom-pane>
          
          <div class="heirgapr-admin-card">
            <h2><?php esc_html_e('Add Photos', 'heirloom-gallery'); ?></h2>
            
            <!-- STEP 1: Choose Destination & Files -->
            <div id="heirgapr-upload-step-1" class="heirgapr-upload-step heirgapr-is-visible">
              <!-- Upload Destination Selector -->
              <div id="heirgapr-upload-destination" class="heirgapr-upload-destination">
                <!-- Contextual blurb -->
                <div id="heirgapr-destination-blurb" class="heirgapr-destination-blurb"></div>
                
                <div class="heirgapr-destination-row">
                  <div class="heirgapr-destination-group">
                    <label for="heirgapr-destination-collection">Collection:</label>
                    <select id="heirgapr-destination-collection" class="heirgapr-destination-select">
                      <option value="">Loading...</option>
                    </select>
                  </div>
                  <div class="heirgapr-destination-group">
                    <label for="heirgapr-destination-album">Album:</label>
                    <select id="heirgapr-destination-album" class="heirgapr-destination-select">
                      <option value="">Loading...</option>
                    </select>
                  </div>
                </div>
              </div>
              
              <!-- Unified File Intake -->
              <div id="heirgapr-intake-section" class="heirgapr-intake-section">
                <h3><?php esc_html_e('📁 Drag & Drop Your Photos', 'heirloom-gallery'); ?></h3>
                
                <div id="heirgapr-dropzone" class="heirgapr-dropzone">
                  <div class="heirgapr-dropzone-content">
                    <span class="heirgapr-dropzone-header">📸</span>
                    <p class="heirgapr-dropzone-title"><?php esc_html_e('Drag photos here or click to browse', 'heirloom-gallery'); ?></p>
                    <p class="heirgapr-dropzone-subtitle"><span id="heirgapr-upload-limits"><?php esc_html_e('Supports: JPG, PNG, WebP, GIF, HEIC • Multiple files • Subject to server limits', 'heirloom-gallery'); ?></span></p>
                    <p class="heirgapr-dropzone-subtitle"><span id="heirgapr-upload-batch-limits"><?php esc_html_e('You can upload up to unlimited images per batch', 'heirloom-gallery'); ?></span></p>
                    <p class="heirgapr-dropzone-help-text">
                      <strong><?php esc_html_e('✓ iPhone Photos (HEIC):', 'heirloom-gallery'); ?></strong> <?php esc_html_e('Supported! Safari browsers auto-convert to JPEG. Chrome/Firefox/Edge require WordPress 7.1+ for server-side processing.', 'heirloom-gallery'); ?>
                    </p>
                  </div>
                </div>

                <input type="file" id="heirgapr-file-input" class="heirgapr-file-input" multiple accept="image/jpeg,image/jpg,image/png,image/webp,image/gif,image/heic,image/heif" />

                <!-- File Queue Summary (Collapsible) -->
                <div id="heirgapr-upload-queue" class="heirgapr-upload-queue-container heirgapr-hidden">
                  <div id="heirgapr-queue-summary" class="heirgapr-queue-summary">
                    <span class="heirgapr-queue-summary-text">
                      📦 <span id="heirgapr-queue-count">0</span> file<span id="heirgapr-queue-plural">s</span> ready
                    </span>
                    <span id="heirgapr-queue-toggle" class="heirgapr-queue-toggle">▼</span>
                  </div>
                  
                  <div id="heirgapr-upload-list-wrapper" class="heirgapr-upload-list-wrapper">
                    <div id="heirgapr-upload-list" class="heirgapr-upload-list"></div>
                  </div>

                  <div class="heirgapr-upload-actions">
                    <button id="heirgapr-upload-start" class="btn btn-primary" type="button"><?php esc_html_e('➜ Process Files', 'heirloom-gallery'); ?></button>
                    <button id="heirgapr-upload-clear" class="btn btn-outline-secondary" type="button"><?php esc_html_e('Clear', 'heirloom-gallery'); ?></button>
                  </div>
                </div>
              </div>
            </div>

            <!-- STEP 2: Processing & Results -->
            <div id="heirgapr-upload-step-2" class="heirgapr-upload-step heirgapr-hidden">
              <!-- Unified Processing Progress -->
              <div id="heirgapr-processing-progress" class="heirgapr-processing-progress heirgapr-is-visible">
                <h3><?php esc_html_e('Processing Files', 'heirloom-gallery'); ?></h3>
                <div class="heirgapr-progress-bar">
                  <div class="heirgapr-progress-fill" id="heirgapr-progress-fill">0%</div>
                </div>
                <p id="heirgapr-progress-text" class="heirgapr-progress-text"><?php esc_html_e('Starting...', 'heirloom-gallery'); ?></p>
                
                <!-- Stats -->
                <div class="heirgapr-import-stats">
                  <div class="heirgapr-stat">
                    <span class="heirgapr-stat-value heirgapr-log-success" id="heirgapr-success-count">0</span>
                    <span class="heirgapr-stat-label"><?php esc_html_e('Imported', 'heirloom-gallery'); ?></span>
                  </div>
                  <div class="heirgapr-stat">
                    <span class="heirgapr-stat-value heirgapr-log-error" id="heirgapr-error-count">0</span>
                    <span class="heirgapr-stat-label"><?php esc_html_e('Errors', 'heirloom-gallery'); ?></span>
                  </div>
                </div>

                <!-- Details Log (Hidden by default) -->
                <div id="heirgapr-processing-log">
                  <button type="button" id="heirgapr-toggle-details" class="btn btn-sm btn-outline-secondary"><?php esc_html_e('Show Details', 'heirloom-gallery'); ?></button>
                  <div id="heirgapr-import-log" class="heirgapr-import-log heirgapr-hidden"></div>
                </div>

                <!-- Upload Again / Done Buttons -->
                <div class="heirgapr-upload-actions" id="heirgapr-upload-again-section" style="margin-top: 20px;">
                  <button type="button" id="heirgapr-upload-again" class="btn btn-primary"><?php esc_html_e('↻ Upload Again', 'heirloom-gallery'); ?></button>
                </div>
              </div>
            </div>
          </div>
          
          <div class="heirgapr-admin-card" id="heic-conversion-options">
            <details>
              <summary style="cursor: pointer; font-size: 1.1rem; font-weight: 600; margin-bottom: 1rem;">
                <?php esc_html_e('❓ HEIC Upload Troubleshooting', 'heirloom-gallery'); ?>
              </summary>
              
              <p><?php esc_html_e('If your HEIC conversion failed, try manually converting using one of these methods:', 'heirloom-gallery'); ?></p>
              
              <div class="heirgapr-conversion-grid">
                <div class="heirgapr-conversion-box">
                  <h4><?php esc_html_e('🍎 macOS', 'heirloom-gallery'); ?></h4>
                  <p><?php esc_html_e('Use Preview app: Open HEIC file → File → Export → Choose JPG format', 'heirloom-gallery'); ?></p>
                </div>
                
                <div class="heirgapr-conversion-box">
                  <h4><?php esc_html_e('🪟 Windows', 'heirloom-gallery'); ?></h4>
                  <p><?php esc_html_e('Use built-in Photos app or download free converters like ImageMagick or XnConvert', 'heirloom-gallery'); ?></p>
                </div>
                
                <div class="heirgapr-conversion-box">
                  <h4><?php esc_html_e('📱 iPhone', 'heirloom-gallery'); ?></h4>
                  <p><strong><?php esc_html_e('iPhone users:', 'heirloom-gallery'); ?></strong> <?php esc_html_e('Use Settings → Camera → Formats → "Most Compatible" to save new photos as JPG. To convert existing HEIC photos, use your iPhone\'s Shortcuts app or Files app.', 'heirloom-gallery'); ?></p>
                </div>
                
                <div class="heirgapr-conversion-box">
                  <h4><?php esc_html_e('🌐 Online Services', 'heirloom-gallery'); ?></h4>
                  <p><?php esc_html_e('Free web-based converters (Note: Files are processed by third-party services):', 'heirloom-gallery'); ?><br />
                    <a href="https://heic.online/" target="_blank" rel="noopener noreferrer">BestHEIC</a> • 
                    <a href="https://www.easyheic.com/" target="_blank" rel="noopener noreferrer">EasyHEICtoJPG</a> • 
                    <a href="https://heic.app/" target="_blank" rel="noopener noreferrer">HEICdrop</a>
                  </p>
                </div>
              </div>
            </details>
          </div>

        </div><!-- End Upload Tab -->

        <!-- ALBUMS & PEOPLE TAB -->
        <?php 
        $can_manage_albums = HEIRGAPR_Auth::user_can('can_manage_albums', $current_user_id);
        if ($can_manage_albums): 
        ?>
        <div class="tab-pane fade<?php echo esc_attr($first_accessible_section === 'manage' ? ' show active' : ''); ?>" id="manage-panel" role="tabpanel" data-heirloom-pane>
          <div class="heirgapr-admin-card">
            <h2><?php esc_html_e('Organize Gallery', 'heirloom-gallery'); ?></h2>
            <p><?php esc_html_e('Rename or delete albums and people tags, and organize your gallery', 'heirloom-gallery'); ?></p>
            
            <!-- Collections Section (CTA or List) -->
            <?php if ($can_manage_albums): ?>
              <div id="heirgapr-collections-cta-area" style="margin-bottom: 24px;">
                <!-- This will be populated by JavaScript -->
              </div>
              
              <!-- Manage People Button -->
              <div class="heirgapr-manage-people-btn-wrapper">
                <button id="heirgapr-manage-collection-people-btn" class="btn btn-secondary">
                  <?php esc_html_e('Manage People', 'heirloom-gallery'); ?>
                </button>
              </div>
            <?php endif; ?>
            
            <div class="heirgapr-manage-container">
              <!-- Albums Column -->
              <div class="heirgapr-manage-column heirgapr-manage-albums-column">
                <?php if ($can_manage_albums): ?>
                  <div class="heirgapr-manage-header">
                    <h3 class="heirgapr-manage-column-title">Albums <span class="heirgapr-manage-count" id="heirgapr-albums-header-count"></span></h3>
                    <button id="heirgapr-add-album-btn" class="btn btn-primary">+ Add Album</button>
                  </div>
                  <p class="heirgapr-manage-desc">Manage albums used to organize your gallery</p>
                  <div class="heirgapr-manage-list" id="heirgapr-albums-list">
                    <p class="heirgapr-manage-list-loading">Loading albums...</p>
                  </div>
                <?php else: ?>
                  <div class="heirgapr-manage-access-denied">
                    <p>You don't have permission to manage albums.</p>
                  </div>
                <?php endif; ?>
              </div>
              
              <!-- People Column -->
              <div class="heirgapr-manage-column heirgapr-manage-people-column">
                <?php if ($can_manage_albums): ?>
                  <div class="heirgapr-manage-header">
                    <h3 class="heirgapr-manage-column-title">People <span class="heirgapr-manage-count" id="heirgapr-people-header-count"></span></h3>
                    <button id="heirgapr-add-person-btn" class="btn btn-primary">+ Add Person</button>
                  </div>
                  <p class="heirgapr-manage-desc">Manage people that can be tagged throughout your gallery</p>
                  <div class="heirgapr-manage-list" id="heirgapr-people-list">
                    <p class="heirgapr-manage-list-loading">Loading people...</p>
                  </div>
                <?php else: ?>
                  <div class="heirgapr-manage-access-denied">
                    <p>You don't have permission to manage people for tagging.</p>
                  </div>
                <?php endif; ?>
              </div>
            </div>
          </div>
        </div><!-- End Manage Tab -->
        <?php endif; ?>

        <!-- SHARING TAB -->
        <?php if (self::can_view_section('sharing', $current_user_id)): ?>
        <div class="tab-pane fade<?php echo esc_attr($first_accessible_section === 'sharing' ? ' show active' : ''); ?>" id="sharing-panel" role="tabpanel" data-heirloom-pane>
          <div class="heirgapr-admin-card">
            <h2><?php esc_html_e('Manage Shares', 'heirloom-gallery'); ?></h2>
            <p><?php esc_html_e('View and manage shared links to your photos and albums', 'heirloom-gallery'); ?></p>
            
            <!-- Sharing Status Banner -->
            <div id="heirgapr-sharing-disabled-banner" class="heirgapr-sharing-status-banner">
              <!-- Disabled state -->
              <div class="heirgapr-sharing-state-content heirgapr-sharing-disabled-content">
                <strong><?php esc_html_e('⚠️ Sharing is Disabled', 'heirloom-gallery'); ?></strong>
                <p><?php esc_html_e('Sharing is currently disabled. Enable it below to allow share links to be created and accessed.', 'heirloom-gallery'); ?></p>
              </div>
              <!-- Enabled state -->
              <div class="heirgapr-sharing-state-content heirgapr-sharing-enabled-content">
                <strong><?php esc_html_e('✓ Sharing is Enabled', 'heirloom-gallery'); ?></strong>
                <p><?php esc_html_e('Sharing is active. Create and manage share links to provide secure view-only access to your photos and albums. You can revoke shares at any time.', 'heirloom-gallery'); ?></p>
              </div>
              <!-- Toggle control -->
              <div class="heirgapr-sharing-toggle-group">
                <label for="heirgapr-sharing-toggle" class="heirgapr-sharing-toggle-label">
                  <input type="checkbox" id="heirgapr-sharing-toggle" class="heirgapr-sharing-toggle-input">
                  <span class="heirgapr-sharing-toggle-text" id="heirgapr-sharing-toggle-text">Enable Sharing</span>
                </label>
              </div>
            </div>
            
            <div class="heirgapr-button-group">
              <button id="heirgapr-remove-all-shares-btn" class="btn btn-danger" class="heirgapr-table-cell">
                <?php esc_html_e('Remove All Shares', 'heirloom-gallery'); ?>
              </button>
            </div>
            
            <div class="heirgapr-bottom-margin-sm">
              <p class="heirgapr-text-color">
                <?php esc_html_e('Active shares are displayed below. You can revoke individual shares or use the buttons above to manage all shares at once. Share links provide secure view-only access to your gallery.', 'heirloom-gallery'); ?>
              </p>
            </div>
            
            <div id="heirgapr-shares-container" class="heirgapr-hidden">
              <div>
                <table class="table table-striped table-hover heirgapr-shares-table">
                  <thead>
                    <tr>
                      <th class="heirgapr-shares-th-icon" colspan="2"><?php esc_html_e('Share Info', 'heirloom-gallery'); ?></th>
                      <th class="heirgapr-shares-th-creator"><?php esc_html_e('Created By', 'heirloom-gallery'); ?></th>
                      <th class="heirgapr-shares-th-valid"><?php esc_html_e('Valid', 'heirloom-gallery'); ?></th>
                      <th class="heirgapr-shares-th-views"><?php esc_html_e('Views', 'heirloom-gallery'); ?></th>
                      <th class="heirgapr-shares-th-status"><?php esc_html_e('Status', 'heirloom-gallery'); ?></th>
                      <th class="heirgapr-shares-th-actions"><?php esc_html_e('Actions', 'heirloom-gallery'); ?></th>
                    </tr>
                  </thead>
                  <tbody id="heirgapr-shares-list">
                    <!-- Populated by JavaScript -->
                  </tbody>
                </table>
              </div>
              
              <!-- Pagination -->
              <div class="heirgapr-shares-pagination" id="heirgapr-shares-pagination">
                <button class="heirgapr-shares-pagination-btn" id="heirgapr-shares-prev-page"><?php esc_html_e('← Previous', 'heirloom-gallery'); ?></button>
                <span class="heirgapr-pagination-label" id="heirgapr-shares-page-info"><?php esc_html_e('Page 1', 'heirloom-gallery'); ?></span>
                <button class="heirgapr-shares-pagination-btn" id="heirgapr-shares-next-page"><?php esc_html_e('Next →', 'heirloom-gallery'); ?></button>
              </div>
            </div>
            
            <div id="heirgapr-no-shares" class="heirgapr-placeholder-message">
              <p><?php esc_html_e('No active shares yet', 'heirloom-gallery'); ?></p>
              <p class="heirgapr-font-sm"><?php esc_html_e('Open an image or album and click the Share button to create a share link', 'heirloom-gallery'); ?></p>
            </div>
          </div>
        </div><!-- End Sharing Tab -->
        <?php endif; ?>

        <!-- IMAGE FIELDS TAB -->
        <?php if (self::can_view_section('custom_metadata', $current_user_id)): ?>
        <div class="tab-pane fade<?php echo esc_attr($first_accessible_section === 'custom_metadata' ? ' show active' : ''); ?>" id="custom-metadata-panel" role="tabpanel" data-heirloom-pane>
          <div class="heirgapr-admin-card">
            <h2><?php esc_html_e('Image Fields', 'heirloom-gallery'); ?></h2>
            <p><?php esc_html_e('Manage standard fields visibility and extend with custom metadata', 'heirloom-gallery'); ?></p>
            
            <!-- Two-column layout: Standard Fields (left) and Custom Fields (right) -->
            <div class="heirgapr-metadata-container">
              
              <!-- LEFT SIDE: Standard Fields Toggle Section -->
              <?php self::render_standard_fields_section(); ?>
              
              <!-- RIGHT SIDE: Custom Fields Section (controlled by hook) -->
              <div class="heirgapr-metadata-column heirgapr-custom-fields-column" id="heirgapr-custom-fields-column">
                <?php 
                // Allow add-on to inject custom fields UI
                // If no add-on is active, shows a CTA
                do_action('heirloom_render_custom_fields_section'); 
                ?>
              </div>
              
            </div>
          </div>
        </div><!-- End Image Fields Tab -->
        <?php endif; ?>

      <!-- USERS TAB -->
      <?php if (self::can_view_section('users', $current_user_id)): ?>
      <div class="tab-pane fade<?php echo esc_attr($first_accessible_section === 'users' ? ' show active' : ''); ?>" id="users-panel" role="tabpanel" data-heirloom-pane>
        <div class="heirgapr-admin-card">
          <h2><?php esc_html_e('Manage Users', 'heirloom-gallery'); ?></h2>
          <p><?php esc_html_e('Control who can access and contribute to your Heirloom archive', 'heirloom-gallery'); ?></p>
          
          <!-- Access Requests Section -->
          <div id="heirgapr-access-requests-section" class="heirgapr-users-section">
            <h3 class="heirgapr-users-section-title"><?php esc_html_e('📨 Access Requests', 'heirloom-gallery'); ?></h3>
            <div id="heirgapr-access-requests-container" class="heirgapr-users-section-content">
              <p class="heirgapr-users-section-loading"><?php esc_html_e('Loading access requests...', 'heirloom-gallery'); ?></p>
            </div>
          </div>
          
          <!-- Current Users Section -->
          <div id="heirgapr-current-users-section" class="heirgapr-users-section">
            <h3 class="heirgapr-users-section-title"><?php esc_html_e('👥 Current Users', 'heirloom-gallery'); ?></h3>
            <div id="heirgapr-users-container" class="heirgapr-users-section-content">
              <p class="heirgapr-users-section-loading"><?php esc_html_e('Loading users...', 'heirloom-gallery'); ?></p>
            </div>
          </div>
          
          <div class="heirgapr-top-margin-md">
            <button id="heirgapr-add-user-btn" class="btn btn-primary"><?php esc_html_e('+ Add User', 'heirloom-gallery'); ?></button>
          </div>
        </div>
      </div><!-- End Users Tab -->
      <?php endif; ?>

      <!-- SETTINGS TAB -->
      <?php if (self::can_view_section('settings', $current_user_id)): ?>
      <div class="tab-pane fade<?php echo esc_attr($first_accessible_section === 'settings' ? ' show active' : ''); ?>" id="settings-panel" role="tabpanel" data-heirloom-pane>
        <div class="heirgapr-admin-card">
          <h2><?php esc_html_e('Settings', 'heirloom-gallery'); ?></h2>
          <p><?php esc_html_e('Configure how your family archive works', 'heirloom-gallery'); ?></p>
          
          <!-- Settings Group Tabs -->
          <div class="heirgapr-settings-tabs">
            <ul class="nav heirgapr-nav-tabs heirgapr-settings-tab-nav" role="tablist">
              <?php 
                $group_index = 0;
                $settings_subnav = HEIRGAPR_Core::get_settings_subnav();
                foreach ($settings_subnav as $group_id => $subnav): 
                  $is_first = ($group_index === 0);
                  $is_external = !empty($subnav['external_url']);
              ?>
              <li class="heirgapr-settings-nav-item" role="presentation">
                <?php if ($is_external): ?>
                  <!-- External link tab - styled as button -->
                  <button type="button" class="heirgapr-settings-nav-link heirgapr-settings-tab-btn" 
                          onclick="window.open('<?php echo esc_attr($subnav['external_url']); ?>', '_blank', 'noopener,noreferrer');"
                          title="Opens documentation in new tab">
                    <span class="nav-label-full"><?php echo esc_html($subnav['label']); ?></span>
                    <span class="nav-label-short"><?php echo esc_html($subnav['short_label']); ?></span>
                  </button>
                <?php else: ?>
                  <!-- Regular tab button -->
                  <button type="button" class="heirgapr-settings-nav-link heirgapr-settings-tab-btn<?php echo esc_attr($is_first ? ' active' : ''); ?>" 
                          id="<?php echo esc_attr($subnav['tab_id']); ?>"
                          data-heirloom-toggle="settings-tab"
                          data-heirloom-target="#<?php echo esc_attr($subnav['panel_id']); ?>"
                          data-settings-group="<?php echo esc_attr($group_id); ?>">
                    <span class="nav-label-full"><?php echo esc_html($subnav['label']); ?></span>
                    <span class="nav-label-short"><?php echo esc_html($subnav['short_label']); ?></span>
                  </button>
                <?php endif; ?>
              </li>
              <?php $group_index++; endforeach; ?>
            </ul>
            
            <!-- Settings Group Content -->
            <div class="heirgapr-settings-tab-content">
              <?php 
                $group_index = 0;
                $settings_groups = HEIRGAPR_Core::get_settings_groups();
                $settings_subnav = HEIRGAPR_Core::get_settings_subnav();
                foreach ($settings_groups as $group_id => $group): 
                  $is_first = ($group_index === 0);
                  // Skip rendering content for external URL tabs
                  if (!empty($settings_subnav[$group_id]['external_url'])) {
                    continue;
                  }
                  // Settings available to all users now
                  if ($group_id === 'import_export') {
                    continue;
                  }
              ?>
              <div class="heirgapr-settings-group<?php echo esc_attr($is_first ? ' active' : ''); ?>" 
                   id="<?php echo isset($settings_subnav[$group_id]) ? esc_attr($settings_subnav[$group_id]['panel_id']) : 'settings-' . esc_attr($group_id) . '-panel'; ?>"
                   data-settings-group="<?php echo esc_attr($group_id); ?>">
                <p class="heirgapr-settings-group-description"><?php echo esc_html($group['description']); ?></p>
                
                <?php if ($group_id === 'status'): ?>
                  <!-- STATUS & INFO SECTION -->
                  <div class="heirgapr-admin-card heirgapr-status-card">
                    <h2>Your Gallery Stats</h2>
                    <p class="heirgapr-status-card-description">
                      Current usage information for your gallery
                    </p>
                    
                    <div class="heirgapr-status-grid">
                      <!-- Albums -->
                      <div class="heirgapr-limit-item">
                        <div class="heirgapr-limit-header">
                          <span class="heirgapr-limit-label">📁 Albums</span>
                          <span class="heirgapr-limit-count" id="heirgapr-limit-albums-count">
                            <?php echo esc_html($current_albums); ?>
                          </span>
                        </div>
                        <small class="heirgapr-limit-description">Unlimited albums</small>
                      </div>

                      <!-- People -->
                      <div class="heirgapr-limit-item">
                        <div class="heirgapr-limit-header">
                          <span class="heirgapr-limit-label">👥 People Tags</span>
                          <span class="heirgapr-limit-count" id="heirgapr-limit-people-count">
                            <?php echo esc_html($current_people); ?>
                          </span>
                        </div>
                        <small class="heirgapr-limit-description">Unlimited people to tag</small>
                      </div>

                      <!-- Upload Batch -->
                      <div class="heirgapr-limit-item">
                        <div class="heirgapr-limit-header">
                          <span class="heirgapr-limit-label">📤 Upload Batch</span>
                          <span class="heirgapr-limit-count" id="heirgapr-limit-batch-count">
                            <?php echo esc_html($max_batch == 0 ? 'Unlimited' : $max_batch); ?>
                          </span>
                        </div>
                        <small class="heirgapr-limit-description">images per batch</small>
                      </div>
                    </div>
                    
                  </div>

                  <div class="heirgapr-admin-card">
                    <h2>Server Info</h2>
                    <p class="heirgapr-status-card-description">Your server configuration and upload limits</p>
                    
                    <div class="heirgapr-server-info-grid">
                      <?php
                      // PHP Version
                      $php_version = phpversion();
                      
                      // Upload limits
                      $upload_max = wp_convert_hr_to_bytes(ini_get('upload_max_filesize'));
                      $post_max = wp_convert_hr_to_bytes(ini_get('post_max_size'));
                      $max_file_size = min($upload_max, $post_max);
                      $max_file_size_readable = size_format($max_file_size);
                      
                      // Memory limit
                      $memory_limit = wp_convert_hr_to_bytes(ini_get('memory_limit'));
                      $memory_limit_readable = size_format($memory_limit);
                      
                      // Execution time
                      $max_execution = ini_get('max_execution_time');
                      ?>
                      
                      <div class="heirgapr-server-info-card heirgapr-server-info-card--php">
                        <div class="heirgapr-server-info-label">PHP Version</div>
                        <div class="heirgapr-server-info-value heirgapr-server-info-value--php"><?php echo esc_html($php_version); ?></div>
                        <small class="heirgapr-server-info-description">Current PHP runtime version</small>
                      </div>
                      
                      <div class="heirgapr-server-info-card heirgapr-server-info-card--upload">
                        <div class="heirgapr-server-info-label">Upload & Memory Limits</div>
                        <div class="heirgapr-grid-two-col">
                          <div>
                            <div class="heirgapr-metric-label">File Upload</div>
                            <div class="heirgapr-server-info-value heirgapr-server-info-value--upload"><?php echo esc_html($max_file_size_readable); ?></div>
                            <small class="heirgapr-server-info-description">Max file size</small>
                          </div>
                          <div>
                            <div class="heirgapr-metric-label">Memory</div>
                            <div class="heirgapr-server-info-value heirgapr-server-info-value--memory"><?php echo esc_html($memory_limit_readable); ?></div>
                            <small class="heirgapr-server-info-description">Limit available</small>
                          </div>
                        </div>
                      </div>
                      
                      <div class="heirgapr-server-info-card heirgapr-server-info-card--timeout">
                        <div class="heirgapr-server-info-label">Script Timeout</div>
                        <div class="heirgapr-server-info-value heirgapr-server-info-value--timeout"><?php echo esc_html($max_execution); ?>s</div>
                        <small class="heirgapr-server-info-description">Max time for upload processing</small>
                      </div>
                      
                      <div class="heirgapr-server-info-card heirgapr-server-info-card--exif">
                        <div class="heirgapr-server-info-label">EXIF Support</div>
                        <div class="heirgapr-server-info-value heirgapr-server-info-value--exif">
                          <?php 
                          $exif_available = function_exists('exif_read_data');
                          echo esc_html($exif_available ? '✓ Available' : '✗ Not Available');
                          ?>
                        </div>
                        <small class="heirgapr-server-info-description"><?php echo esc_html($exif_available ? 'Camera & date auto-population enabled' : 'Manual entry required for camera info'); ?></small>
                      </div>
                    </div>
                  </div>
                
                <?php else: ?>
                
                <?php 
                  // Build settings array from SETTINGS_CONFIG based on group
                  $group_settings = [];
                  $setting_index = 0;
                  $settings_config = HEIRGAPR_Core::get_settings_config();
                  foreach ($settings_config as $setting_key => $config) {
                    if (isset($config['group']) && $config['group'] === $group_id) {
                      $group_settings[$setting_index] = [$setting_key => $config];
                      $setting_index++;
                    }
                  }
                  
                  // Organize settings: parents with their dependents grouped together
                  $organized_settings = [];
                  $rendered_keys = [];
                  
                  foreach ($group_settings as $idx => $setting_pair):
                    $setting_key = array_key_first($setting_pair);
                    $config = $setting_pair[$setting_key];
                    
                    // Skip pro-only settings for free users
                    if (isset($config['pro_only']) && $config['pro_only']) {
                      // Pro-only fields always shown now (no pro/free distinction)
                      // continue;
                    }
                    
                    // Skip if already rendered as dependent
                    if (isset($rendered_keys[$setting_key])) {
                      continue;
                    }
                    
                    // Add parent setting
                    if (!isset($config['depends_on'])) {
                      $organized_settings[] = [$idx, $setting_pair, false];
                      $rendered_keys[$setting_key] = true;
                      
                      // Now find and add all dependents of this parent
                      foreach ($group_settings as $dep_idx => $dep_setting_pair):
                        $dep_setting_key = array_key_first($dep_setting_pair);
                        $dep_config = $dep_setting_pair[$dep_setting_key];
                        
                        // Skip pro-only settings for free users
                        if (isset($dep_config['pro_only']) && $dep_config['pro_only']) {
                          // Pro-only dependencies always shown now
                          // continue;
                        }
                        
                        // If this dependent depends on current parent, add it
                        if (isset($dep_config['depends_on']) && $dep_config['depends_on'] === $setting_key) {
                          $organized_settings[] = [$dep_idx, $dep_setting_pair, true];
                          $rendered_keys[$dep_setting_key] = true;
                        }
                      endforeach;
                    }
                  endforeach;
                  
                  foreach ($organized_settings as $item):
                    [$idx, $setting_pair, $is_dependent] = $item;
                    $setting_key = array_key_first($setting_pair);
                    $config = $setting_pair[$setting_key];
                    
                    $option_key = str_replace('_', '-', $setting_key);
                    $current_value = get_option($config['key'], $config['default']);
                    $setting_class = 'heirgapr-setting-' . $option_key;
                    $scheme_names = array_keys(self::COLOR_SCHEMES);
                    $style_scheme = $scheme_names[$idx % count($scheme_names)];
                    $setting_class .= ' heirgapr-setting-' . $style_scheme;
                    
                    // Add dependent class if this is a dependent setting
                    if ($is_dependent) {
                      $setting_class .= ' heirgapr-setting-dependent';
                    }
                    
                    // Handle wizard type specially
                    if ($config['type'] === 'wizard'):
                ?>
                
                <!-- <?php echo esc_html(ucwords(str_replace('_', ' ', $setting_key))); ?> Setting -->
                <div class="heirgapr-setting-box <?php echo esc_attr($setting_class); ?>">
                  <label class="heirgapr-setting-label">
                    <?php echo esc_html($config['label']); ?>
                  </label>
                  <?php if (!empty($config['description'])): ?>
                    <p class="heirgapr-setting-description">
                      <?php echo wp_kses_post($config['description']); ?>
                    </p>
                  <?php endif; ?>
                  <?php if (!empty($config['tip'])): ?>
                    <p class="heirgapr-setting-tip"><?php echo esc_html($config['tip']); ?></p>
                  <?php endif; ?>
                  <div class="heirgapr-wizard-setup-actions">
                    <a href="<?php echo esc_url(admin_url('admin.php?page=heirgapr-setup-wizard')); ?>" class="heirgapr-wizard-setup-link">Start Setup Wizard</a>
                    <button id="heirgapr-reset-wizard-btn" class="heirgapr-wizard-reset-btn">Reset Wizard</button>
                  </div>
                </div>
                
                <?php else: ?>
                
                <!-- <?php echo esc_html(ucwords(str_replace('_', ' ', $setting_key))); ?> Setting -->
                <div class="heirgapr-setting-box <?php echo esc_attr($setting_class); ?>">
                  <?php if ($config['type'] === 'boolean'): ?>
                    <div class="heirgapr-setting-box-header">
                      <label for="heirgapr-<?php echo esc_attr($option_key); ?>" class="heirgapr-setting-label heirgapr-checkbox-label">
                        <input type="checkbox" id="heirgapr-<?php echo esc_attr($option_key); ?>" class="heirgapr-setting-checkbox"
                               data-setting-key="<?php echo esc_attr($setting_key); ?>"
                               <?php if (isset($config['depends_on'])): ?>data-depends-on="<?php echo esc_attr($config['depends_on']); ?>"<?php endif; ?>
                               <?php checked($current_value, true); ?>>
                        <span class="heirgapr-checkbox-text"><?php echo esc_html($config['label']); ?></span>
                      </label>
                    </div>
                  <?php else: ?>
                    <label for="heirgapr-<?php echo esc_attr($option_key); ?>" class="heirgapr-setting-label">
                      <?php echo esc_html($config['label']); ?>
                    </label>
                  <?php endif; ?>
                  
                  <?php if (!empty($config['description'])): ?>
                    <p class="heirgapr-setting-description">
                      <?php echo wp_kses_post($config['description']); ?>
                    </p>
                  <?php endif; ?>
                  
                  <?php if (isset($config['depends_on'])): ?>
                    <?php 
                      // Get the parent setting's label for the hint
                      $parent_label = '';
                      if (isset($settings_config[$config['depends_on']])) {
                        $parent_label = $settings_config[$config['depends_on']]['label'];
                      }
                    ?>
                    <p class="heirgapr-setting-dependency-hint">
                      💡 Only applies when '<strong><?php echo esc_html($parent_label); ?></strong>' is enabled
                    </p>
                  <?php endif; ?>
                  
                  <?php if ($config['type'] !== 'boolean'): ?>
                    <?php if ($config['type'] === 'string' && $setting_key === 'gallery_visibility' && isset($config['options'])): ?>
                      <div class="heirgapr-visibility-buttons">
                        <?php foreach ($config['options'] as $idx => $opt_value): 
                          $opt_label = isset($config['option_labels'][$idx]) ? $config['option_labels'][$idx] : esc_html($opt_value);
                          $btn_id = 'heirgapr-visibility-' . sanitize_html_class($opt_value) . '-btn';
                        ?>
                          <button type="button" id="<?php echo esc_attr($btn_id); ?>" class="visibility-btn" data-value="<?php echo esc_attr($opt_value); ?>"
                                  <?php echo ($current_value === $opt_value) ? 'style="opacity:1;background:#8b5cf6;color:#fff;"' : ''; ?>>
                            <?php echo esc_html($opt_label); ?>
                          </button>
                        <?php endforeach; ?>
                      </div>
                    <?php endif; ?>

                    <?php if (isset($config['options']) && is_array($config['options']) && $setting_key !== 'gallery_visibility'): ?>
                      <select id="heirgapr-<?php echo esc_attr($option_key); ?>" class="heirgapr-form-input">
                        <?php foreach ($config['options'] as $idx => $opt_value): 
                          $opt_label = isset($config['option_labels'][$idx]) ? $config['option_labels'][$idx] : 
                                       ($opt_value . (isset($config['suffix']) ? ' ' . $config['suffix'] : ''));
                        ?>
                          <option value="<?php echo esc_attr($opt_value); ?>" 
                                  <?php selected($current_value, $opt_value); ?>>
                            <?php echo esc_html($opt_label); ?>
                          </option>
                        <?php endforeach; ?>
                      </select>
                      
                      <!-- Server Max File Size Info -->
                      <?php if ($setting_key === 'max_file_size'): ?>
                        <?php
                          $upload_max = wp_convert_hr_to_bytes(ini_get('upload_max_filesize'));
                          $post_max = wp_convert_hr_to_bytes(ini_get('post_max_size'));
                          $server_max_file_size = min($upload_max, $post_max);
                          $server_max_readable = size_format($server_max_file_size);
                          $server_max_mb = round($server_max_file_size / (1024 * 1024));
                        ?>
                        <p class="heirgapr-setting-tip">
                          <strong>🔒 Server Limit:</strong> Your server allows uploads up to <strong><?php echo esc_html($server_max_readable); ?></strong> (<?php echo esc_html($server_max_mb); ?> MB). Choose a limit at or below this value.
                        </p>
                      <?php endif; ?>
                    <?php endif; ?>
                  <?php endif; ?>
                  
                  <?php if (!empty($config['tip'])): ?>
                    <p class="heirgapr-setting-tip" class="heirgapr-top-margin-sm">
                      <?php echo wp_kses_post(str_replace('{admin_url}', admin_url(), $config['tip'])); ?>
                    </p>
                  <?php endif; ?>
                </div>
                <?php endif; ?>
                <?php endforeach; // End group_settings loop ?>
                
                <?php endif; ?>
                
                <!-- Import / Export Content (DISABLED - Planned for future release) -->
                <?php if (false && $group_id === 'import_export'): ?>
                
                <!-- Export Section -->
                <div class="heirgapr-setting-box heirgapr-setting-export-metadata">
                  <div class="heirgapr-setting-box-header">
                    <label for="heirgapr-export-metadata-btn" class="heirgapr-setting-label">
                      📤 Export Metadata
                    </label>
                  </div>
                  <p class="heirgapr-setting-description">
                    Download a JSON file containing all your photo metadata (dates, captions, locations, albums, and people tags) and your plugin settings.
                  </p>
                  <button type="button" id="heirgapr-export-metadata-btn" class="btn btn-primary" class="heirgapr-gradient-button">
                    ⬇️ Download JSON
                  </button>
                  <span id="heirgapr-export-status" class="heirgapr-left-margin"></span>
                  
                  <div class="heirgapr-alert-purple">
                    <p><strong>⚙️ Settings Included:</strong></p>
                    <p>
                      This export includes your plugin configuration (file size limits, images per load, analytics pagination, date handling, gallery visibility, and image recovery settings). Review these after import as they may need adjustment for your new server environment.
                    </p>
                  </div>
                  
                  <div class="heirgapr-alert-purple">
                    <p><strong>📁 Media Folder Location:</strong></p>
                    <p class="heirgapr-code-text">
                      <?php echo esc_html('wp-content/uploads/heirloom-gallery/'); ?>
                    </p>
                    <p>
                      To migrate your gallery, download this folder via SFTP/SSH and upload to the same location on your new server, then import the JSON file.
                    </p>
                  </div>
                </div>
                
                <!-- Import Section -->
                <div class="heirgapr-setting-box heirgapr-setting-import-metadata">
                  <div class="heirgapr-setting-box-header">
                    <label for="heirgapr-import-metadata-input" class="heirgapr-setting-label">
                      📥 Import Metadata
                    </label>
                  </div>
                  <p class="heirgapr-setting-description">
                    Import gallery data from a previous Heirloom installation. <strong>Requires an empty gallery</strong> (no images, albums, or people tags).
                  </p>
                  
                  <div class="heirgapr-alert-yellow">
                    <p><strong>⚠️ Important:</strong></p>
                    <ul>
                      <li>Gallery must be completely empty to import (0 images, albums, and people)</li>
                      <li>Image files must already be in <code class="heirgapr-icon-input">wp-content/uploads/heirloom-gallery/</code> folder</li>
                      <li>Upload the JSON export file from your previous Heirloom installation</li>
                    </ul>
                  </div>
                  
                  <div id="heirgapr-import-file-input-wrapper">
                    <input type="file" id="heirgapr-import-metadata-input" accept=".json">
                    <button type="button" id="heirgapr-import-metadata-btn" class="btn btn-primary btn-gradient-purple">
                      ↗️ Import JSON
                    </button>
                  </div>
                  
                  <span id="heirgapr-import-status" class="heirgapr-status-message"></span>
                </div>
                
                <!-- Clear All Data (Testing Utility) -->
                <?php if ($user_role === 'admin' && defined('HEIRLOOM_TESTING_MODE') && HEIRLOOM_TESTING_MODE): ?>
                <div class="heirgapr-setting-box heirgapr-setting-clear-data">
                  <div class="heirgapr-setting-box-header">
                    <label for="heirgapr-clear-all-data-btn" class="heirgapr-setting-label">
                      🗑️ Testing Utilities
                    </label>
                  </div>
                  <p class="heirgapr-setting-description">
                    Testing & debugging tools for clearing data between import tests.
                  </p>
                  
                  <div class="heirgapr-alert-box heirgapr-alert-error">
                    <p><strong>⚠️ Destructive Action:</strong></p>
                    <p>
                      This will permanently delete ALL images, albums, people tags, and associated files. This cannot be undone.
                    </p>
                  </div>
                  
                  <button type="button" id="heirgapr-clear-all-data-btn" class="btn btn-danger btn-gradient-red">
                    🗑️ CLEAR ALL DATA (Testing Only)
                  </button>
                  <span id="heirgapr-clear-data-status" class="heirgapr-status-message"></span>
                </div>
                <?php endif; ?>
                
                <?php endif; ?>
                
                <!-- Help & Support Content -->
                <?php if ($group_id === 'help_support'): ?>
                <div class="heirgapr-setting-box heirgapr-setting-help-support">
                  <div class="heirgapr-setting-box-header">
                    <label class="heirgapr-setting-label">
                      📚 Get Help
                    </label>
                  </div>
                  <p class="heirgapr-setting-description" class="heirgapr-bottom-margin-sm">
                    Can't find what you need? Check our knowledge base or contact support.
                  </p>
                  
                  <!-- Two-column layout for KB and Support -->
                  <div class="heirgapr-help-support-grid">
                    
                    <!-- Knowledge Base Option -->
                    <div class="heirgapr-help-card heirgapr-help-card-kb">
                      <p class="heirgapr-help-card-title">📖 Knowledge Base</p>
                      <p class="heirgapr-help-card-description">Browse our guides for setup, workflows, and troubleshooting.</p>
                      <a href="https://wpheirloom.com/gallery/docs/" target="_blank" class="btn btn-secondary btn-small-link">
                        Visit Knowledge Base →
                      </a>
                    </div>
                    
                    <!-- Support Option -->
                    <div class="heirgapr-help-card heirgapr-help-card-support">
                      <p class="heirgapr-help-card-title">📚 Knowledge Base</p>
                      <p class="heirgapr-help-card-description">
                        Browse comprehensive guides, troubleshooting tips, and frequently asked questions.
                      </p>
                      <a href="https://wpheirloom.com/gallery/docs/" target="_blank" class="btn btn-primary btn-small-link blue">
                        Visit Docs →
                      </a>
                    </div>
                    
                  </div>
                </div>
                <?php endif; ?>
              </div>
            <?php $group_index++; endforeach; ?>
            </div><!-- End heirgapr-settings-tab-content -->
          </div><!-- End heirgapr-settings-tabs -->
        </div>
      </div><!-- End Settings Tab -->
      <?php endif; ?>

      <!-- ANALYTICS TAB -->
      <div class="tab-pane fade<?php echo esc_attr($first_accessible_section === 'analytics' ? ' show active' : ''); ?>" id="analytics-panel" role="tabpanel" data-heirloom-pane>
      
      <div class="heirgapr-admin-card">
        <h2>Analytics</h2>
        <p class="heirgapr-status-card-description">Track views and performance across your gallery</p>
      </div>
      
      <!-- Analytics Tabs -->
      <div class="heirgapr-admin-card">
        <ul class="nav heirgapr-nav-tabs heirgapr-analytics-tab-nav" role="tablist">
          <li class="heirgapr-nav-item" role="presentation">
            <button type="button" class="heirgapr-nav-link active" id="analytics-images-tab" 
                    data-heirloom-toggle="analytics-tab" 
                    data-heirloom-target="#analytics-images-panel">
              🖼️ Top Images
            </button>
          </li>
          <li class="heirgapr-nav-item" role="presentation">
            <button type="button" class="heirgapr-nav-link" id="analytics-albums-tab" 
                    data-heirloom-toggle="analytics-tab" 
                    data-heirloom-target="#analytics-albums-panel">
              📚 Top Albums
            </button>
          </li>
          <li class="heirgapr-nav-item" role="presentation">
            <button type="button" class="heirgapr-nav-link" id="analytics-users-tab" 
                    data-heirloom-toggle="analytics-tab" 
                    data-heirloom-target="#analytics-users-panel">
              👥 Top Users
            </button>
          </li>
        </ul>
        
        <!-- Tab Content -->
        <div class="heirgapr-analytics-tab-content">
          <!-- Top Performing Images -->
          <div id="analytics-images-panel" class="heirgapr-analytics-tab-pane active" role="tabpanel">
            <h3 class="heirgapr-analytics-tab-title" id="heirgapr-analytics-images-heading">Top Performing Images</h3>
            
            <!-- Last Updated Info -->
            <div data-analytics-last-updated-container="images" class="heirgapr-last-updated"></div>
            
            <!-- Top Images Table -->
            <div id="heirgapr-analytics-table-section">
              <div id="heirgapr-analytics-top-images" class="heirgapr-analytics-top-images">
                <p class="heirgapr-loading-text">Loading image analytics...</p>
              </div>
              
              <!-- Pagination -->
              <div class="heirgapr-analytics-pagination" id="heirgapr-analytics-pagination">
                <button class="heirgapr-analytics-pagination-btn" id="heirgapr-analytics-prev-page">← Previous</button>
                <span class="heirgapr-analytics-page-info heirgapr-pagination-label" id="heirgapr-analytics-page-info">Page 1</span>
                <button class="heirgapr-analytics-pagination-btn" id="heirgapr-analytics-next-page">Next →</button>
                <select id="heirgapr-analytics-page-size">
                  <option value="5">Show 5</option>
                  <option value="10">Show 10</option>
                  <option value="25" selected>Show 25</option>
                  <option value="50">Show 50</option>
                  <option value="100">Show 100</option>
                </select>
              </div>
            </div>
          </div>
          
          <!-- Top Performing Albums -->
          <div id="analytics-albums-panel" class="heirgapr-analytics-tab-pane" role="tabpanel">
            <h3 class="heirgapr-analytics-tab-title" id="heirgapr-analytics-albums-heading">Top Performing Albums</h3>
            
            <!-- Last Updated Info -->
            <div data-analytics-last-updated-container="albums" class="heirgapr-last-updated"></div>
            
            <!-- Top Albums Table -->
            <div id="heirgapr-analytics-albums-table-section">
              <div id="heirgapr-analytics-top-albums" class="heirgapr-analytics-top-albums">
                <p class="heirgapr-loading-text">Loading album analytics...</p>
              </div>
              
              <!-- Pagination -->
              <div class="heirgapr-analytics-pagination" id="heirgapr-analytics-albums-pagination">
                <button class="heirgapr-analytics-albums-pagination-btn" id="heirgapr-analytics-albums-prev-page">← Previous</button>
                <span class="heirgapr-analytics-albums-page-info heirgapr-pagination-label" id="heirgapr-analytics-albums-page-info">Page 1</span>
                <button class="heirgapr-analytics-albums-pagination-btn" id="heirgapr-analytics-albums-next-page">Next →</button>
                <select id="heirgapr-analytics-albums-page-size">
                  <option value="5">Show 5</option>
                  <option value="10">Show 10</option>
                  <option value="25" selected>Show 25</option>
                  <option value="50">Show 50</option>
                  <option value="100">Show 100</option>
                </select>
              </div>
            </div>
          </div>
          
          <!-- Top Contributing Users -->
          <div id="analytics-users-panel" class="heirgapr-analytics-tab-pane" role="tabpanel">
            <h3 class="heirgapr-analytics-tab-title" id="heirgapr-analytics-users-heading">Top Contributing Users</h3>
            
            <!-- Last Updated Info -->
            <div data-analytics-last-updated-container="users" class="heirgapr-last-updated"></div>
            
            <!-- Top Users Table -->
            <div id="heirgapr-analytics-users-table-section">
              <div id="heirgapr-analytics-top-users" class="heirgapr-analytics-top-users">
                <p class="heirgapr-loading-text">Loading user analytics...</p>
              </div>
              
              <!-- Pagination -->
              <div class="heirgapr-analytics-pagination" id="heirgapr-analytics-users-pagination">
                <button class="heirgapr-analytics-users-pagination-btn" id="heirgapr-analytics-users-prev-page">← Previous</button>
                <span class="heirgapr-analytics-users-page-info heirgapr-pagination-label" id="heirgapr-analytics-users-page-info">Page 1</span>
                <button class="heirgapr-analytics-users-pagination-btn" id="heirgapr-analytics-users-next-page">Next →</button>
                <select id="heirgapr-analytics-users-page-size">
                  <option value="5">Show 5</option>
                  <option value="10">Show 10</option>
                  <option value="25" selected>Show 25</option>
                  <option value="50">Show 50</option>
                  <option value="100">Show 100</option>
                </select>
              </div>
            </div>
          </div>
        </div>
      </div>
      
      </div><!-- End Analytics Tab -->

      <!-- ADD-ONS TAB -->
      <div class="tab-pane fade<?php echo esc_attr($first_accessible_section === 'addons' ? ' show active' : ''); ?>" id="addons-panel" role="tabpanel" data-heirloom-pane>
        
        <div class="heirgapr-admin-card">
          <h2><?php esc_html_e('Add-ons', 'heirloom-gallery'); ?></h2>
          <p><?php esc_html_e('Enhance your gallery with powerful add-ons. Manage your installed add-ons and discover new features.', 'heirloom-gallery'); ?></p>
        </div>

        <?php
        $addons = HEIRGAPR_Addons::get_available_addons();
        $current_user_id = get_current_user_id();
        
        foreach ($addons as $addon_slug => $addon):
          $status = HEIRGAPR_Addons::get_addon_status($addon_slug);
          $has_license = HEIRGAPR_Addons::addon_has_valid_license($addon_slug);
          $features = HEIRGAPR_Addons::get_addon_features($addon_slug);
          $is_active = $status === 'active';
          $is_installed = $status === 'installed' || $is_active;
        ?>
        
        <div class="heirgapr-addon-card-frontend">
          <div class="heirgapr-addon-card-header">
            <div>
              <h3 class="heirgapr-addon-title">
                <span class="heirgapr-addon-icon"><?php echo esc_html($addon['icon']); ?></span>
                <?php echo esc_html($addon['name']); ?>
              </h3>
              <?php if (!empty($addon['price'])): ?>
                <p class="heirgapr-addon-price" style="font-size: 14px; font-weight: 600; color: #16a34a; margin: 4px 0 0 28px;">
                  <?php echo esc_html($addon['price']); ?>
                </p>
              <?php endif; ?>
            </div>
            <div class="heirgapr-addon-status-badge <?php echo esc_attr('status-' . $status . ($has_license ? '-licensed' : '')); ?>">
              <?php
              if ($is_active && $has_license):
                echo '✓ Active & Licensed';
              elseif ($is_active):
                echo '⚠️ License Required';
              elseif ($is_installed):
                echo 'ℹ️ Ready to Activate';
              else:
                echo '🎯 Available';
              endif;
              ?>
            </div>
          </div>

          <p class="heirgapr-addon-description"><?php echo esc_html($addon['description']); ?></p>

          <div class="heirgapr-addon-features-frontend">
            <strong><?php esc_html_e('Features:', 'heirloom-gallery'); ?></strong>
            <ul>
              <?php foreach ($features as $feature): ?>
                <li><?php echo esc_html($feature); ?></li>
              <?php endforeach; ?>
            </ul>
          </div>

          <div class="heirgapr-addon-actions-frontend">
            <?php
            if ($is_active && $has_license):
              // Active with license
              echo '<button class="btn btn-success" disabled>';
              esc_html_e('✓ Active & Licensed', 'heirloom-gallery');
              echo '</button>';
            elseif ($is_active && !$has_license):
              // Active but no license
              echo '<a href="' . esc_url(admin_url('plugins.php')) . '" class="btn btn-warning">';
              esc_html_e('⚠️ Activate License', 'heirloom-gallery');
              echo '</a>';
            elseif ($is_installed):
              // Installed but not active
              echo '<a href="' . esc_url(admin_url('plugins.php')) . '" class="btn btn-info">';
              esc_html_e('Go to Plugins & Activate', 'heirloom-gallery');
              echo '</a>';
            else:
              // Not installed - show purchase button
              $checkout_url = HEIRGAPR_Addons::get_addon_checkout_url($addon['product_id'], $addon_slug);
              echo '<a href="' . esc_url($checkout_url) . '" class="btn btn-primary" target="_blank" rel="noopener noreferrer">';
              esc_html_e('🚀 Get Add-on', 'heirloom-gallery');
              echo '</a>';
            endif;
            ?>
          </div>
        </div>

        <?php endforeach; ?>

      </div><!-- End Add-ons Tab -->
      
      </div><!-- End tab-content -->
    </div><!-- End heirgapr-admin-dashboard -->

    <?php
      return ob_get_clean();

    } catch (Throwable $e) {
      
      // ALSO write to WordPress uploads directory for visibility
      $debug_file = HEIRGAPR_Core::logs_abs() . '/dashboard-error.log';
      @file_put_contents($debug_file, '[' . gmdate('Y-m-d H:i:s') . '] CRITICAL ERROR in sc_admin_dashboard: ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n\n", FILE_APPEND);
      
      if (ob_get_level() > 0) {
        ob_end_clean();
      }
      $error_msg = $e->getMessage();
      if (is_wp_error($error_msg)) {
        $error_msg = $error_msg->get_error_message();
      }
      return '<div class="heirgapr-error-box"><strong>Dashboard Error:</strong> ' . esc_html($error_msg) . '</div>';
    }
  }

  /**
   * Get user's heirloom role (admin, manager, standard, or none)
   * Delegates to HEIRGAPR_Auth for consistent role handling
   * @param int $user_id Optional user ID, defaults to current user
   * @return string
   */
  private static function get_user_heirloom_role($user_id = null) {
    return HEIRGAPR_Auth::get_user_role($user_id);
  }



  /**
   * Get limit value based on settings
   * @param string $limit 'albums'|'people'|'upload_batch'
   * @return int Returns 0 for unlimited
   */
  private static function get_limit($limit) {
    if (false) { // No pro version
      // Old pro-only code removed
      // Pro limits
      return 999999; // unlimited for all
    } else {
      // Free limits - reference from HEIRGAPR_Core to stay in sync
      switch($limit) {
        case 'albums': return HEIRGAPR_Core::FREE_ALBUM_LIMIT;
        case 'people': return HEIRGAPR_Core::FREE_PEOPLE_LIMIT;
        default: return 0;
      }
    }
  }

  /**
   * Check if user has a capability
   */
  private static function user_can($capability, $user_id = null) {
    if (!$user_id) {
      $user_id = get_current_user_id();
    }

    if (!$user_id) {
      return false;
    }

    // Fallback to role-based defaults
    $user_role = self::get_user_heirloom_role($user_id);
    $default_value = self::ROLE_CAPABILITY_DEFAULTS[$user_role][$capability] ?? '0';
    
    return (bool)$default_value;
  }

  /**
   * Check if Heirloom Gallery: Engagement add-on is active
   * This determines which analytics view to show (basic vs advanced)
   * 
   * @return bool True if Engagement add-on is active
   */

  /**
   * Render Standard Fields toggle section
   * Extracted to function for reuse between core and add-on
   */
  public static function render_standard_fields_section() {
    ?>
    <div class="heirgapr-metadata-column" id="heirgapr-standard-fields-column">
      <div class="heirgapr-metadata-column-header">
        <h3><?php esc_html_e('Show/Hide Standard Fields', 'heirloom-gallery'); ?></h3>
        <div id="heirgapr-reset-button-container"></div>
      </div>
      <div id="heirgapr-standard-fields-toggles" class="heirgapr-standard-fields-toggles">
        <div class="heirgapr-fields-section-label"><?php esc_html_e('Standard Fields', 'heirloom-gallery'); ?></div>
        <!-- Populated by JavaScript -->
      </div>
    </div>
    <?php
  }

  /**
   * Default CTA when Custom Fields Add-on is not installed
   * Shown if no add-on hooks into heirloom_render_custom_fields_section
   */
  public static function render_custom_fields_addon_cta() {
    // Only show if add-on is NOT active
    // If it's active (licensed or unlicensed), let the Add-ons section show the appropriate status
    $status = HEIRGAPR_Addons::get_addon_status('heirloom-gallery-custom-fields-addon');
    if ($status === 'active') {
      return; // Add-on is active, don't show upsell CTA
    }
    
    // Direct Freemius checkout URL for Custom Fields add-on (Product ID: 35405)
    $checkout_url = 'https://checkout.freemius.com/checkout/product/35405/';
    ?>
    <div class="heirgapr-metadata-column-header">
      <h3><?php esc_html_e('Custom Metadata Fields', 'heirloom-gallery'); ?></h3>
    </div>
    
    <div class="heirgapr-custom-fields-cta-container">
      <div class="heirgapr-custom-fields-cta-box">
        <h4 class="heirgapr-cta-title"><?php esc_html_e('Create Custom Fields for Your Collection', 'heirloom-gallery'); ?></h4>
        <p class="heirgapr-cta-description">
          <?php esc_html_e('Custom fields let you organize photos exactly how you think about them, tailoring every detail to match your collection\'s unique story. Whether it\'s by event, photographer, location, meaning, or any other category that matters to you—you\'re in complete control of how your archive is structured and searchable.', 'heirloom-gallery'); ?>
        </p>
        <p class="heirgapr-cta-features">
          <strong><?php esc_html_e('Custom Fields Add-on includes:', 'heirloom-gallery'); ?></strong>
        </p>
        <ul class="heirgapr-cta-features-list">
          <li>✓ <?php esc_html_e('Unlimited custom fields', 'heirloom-gallery'); ?></li>
          <li>✓ <?php esc_html_e('Full control—reorder and position anywhere', 'heirloom-gallery'); ?></li>
          <li>✓ <?php esc_html_e('Multiple field types—text, number, dropdown, and more', 'heirloom-gallery'); ?></li>
        </ul>
        
        <a href="<?php echo esc_url($checkout_url); ?>" class="btn btn-primary heirgapr-cta-upgrade-btn" target="_blank" rel="noopener noreferrer">
          🚀 <?php esc_html_e('Get Custom Fields Add-on', 'heirloom-gallery'); ?>
        </a>
        <p class="heirgapr-cta-subtext" style="font-size: 16px; font-weight: bold;"><?php esc_html_e('$29 USD/year • Includes updates', 'heirloom-gallery'); ?></p>
        <p class="heirgapr-cta-existing-license">
          <?php esc_html_e('Already purchased? Make sure the plugin is activated on your Plugins page and enter your license key.', 'heirloom-gallery'); ?>
        </p>
      </div>
    </div>
    <?php
  }

  /**
   * Check if user can access the gallery manager (has any management capability)
   * This is the centralized logic for determining dashboard access
   * 
   * @param int|null $user_id User ID. If null, uses current user
   * @return bool True if user has access to at least one dashboard section
   */
  public static function user_can_access_dashboard($user_id = null) {
    if ($user_id === null) {
      $user_id = get_current_user_id();
    }

    if (!$user_id) {
      return false;
    }

    // Check if user has any management capability
    $management_capabilities = [
      'can_upload_images',
      'can_manage_albums',
      'can_manage_users',
      'can_manage_settings'
    ];

    foreach ($management_capabilities as $cap) {
      if (HEIRGAPR_Auth::user_can($cap, $user_id)) {
        return true;
      }
    }

    return false;
  }

  /**
   * Get the first accessible dashboard section for a user
   * Used to determine which tab should be active when dashboard loads
   * 
   * @param int|null $user_id User ID. If null, uses current user
   * @return string|false Section ID of first accessible section, or false if none accessible
   */
  public static function get_first_accessible_dashboard_section($user_id = null) {
    if ($user_id === null) {
      $user_id = get_current_user_id();
    }

    if (!$user_id) {
      return false;
    }

    // Loop through DASHBOARD_SECTIONS in order
    foreach (HEIRGAPR_Core::get_dashboard_sections() as $section_id => $section) {
      if (self::can_view_section($section_id, $user_id)) {
        return $section_id;
      }
    }

    return false;
  }

  /**
   * Check if user can view a dashboard section
   */
  private static function can_view_section($section_id, $user_id = null) {
    $dashboard_sections = HEIRGAPR_Core::get_dashboard_sections();
    if (!isset($dashboard_sections[$section_id])) {
      return false;
    }

    $section = $dashboard_sections[$section_id];

    // No capability requirement
    if (!isset($section['capabilities']) || $section['capabilities'] === null) {
      return true;
    }

    // Single capability (string)
    if (is_string($section['capabilities'])) {
      return HEIRGAPR_Auth::user_can($section['capabilities'], $user_id);
    }

    // Multiple capabilities (array)
    if (is_array($section['capabilities'])) {
      $operator = isset($section['operator']) ? strtoupper($section['operator']) : 'OR';
      $has_any = false;
      $has_all = true;

      foreach ($section['capabilities'] as $cap) {
        $user_has_cap = HEIRGAPR_Auth::user_can($cap, $user_id);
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
   * Safely get term count with fallback
   */
  private static function get_term_count($taxonomy) {
    $count = wp_count_terms(['taxonomy' => $taxonomy, 'hide_empty' => false]);
    if (is_wp_error($count)) {
      return 0;
    }
    return (int)$count;
  }

  /**
   * Get the default value for a setting from SETTINGS_CONFIG
   * Returns the value from database, or the default from config if not set
   */
  public static function get_setting_default($setting_key) {
    $settings_config = HEIRGAPR_Core::get_settings_config();
    if (!isset($settings_config[$setting_key])) {
      return null;
    }
    $config = $settings_config[$setting_key];
    return $config['default'] ?? null;
  }
}
