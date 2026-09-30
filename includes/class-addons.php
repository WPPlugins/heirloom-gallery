<?php
/**
 * Add-ons Management
 * 
 * Displays available add-ons for purchase and installation
 * 
 * @package Heirloom Gallery
 */

if (!defined('ABSPATH')) exit;

class HEIRGAPR_Addons {
  
  /**
   * Initialize add-ons management
   */
  public static function init() {
    add_action('admin_enqueue_scripts', [__CLASS__, 'enqueue_admin_styles']);
  }
  
  /**
   * Enqueue admin styles for the add-ons page
   */
  public static function enqueue_admin_styles() {
    // Only enqueue on the add-ons admin page
    $screen = get_current_screen();
    if (!$screen || $screen->base !== 'heirloom-gallery_page_heirloom-addons') {
      return;
    }
    
    // Create a parent style if it doesn't exist
    wp_register_style('heirgapr-addons', false);
    wp_enqueue_style('heirgapr-addons');
    
    // Add inline styles using WordPress function
    wp_add_inline_style('heirgapr-addons', self::get_addons_page_styles());
  }
  
  /**
   * Get CSS for the add-ons page
   */
  public static function get_addons_page_styles() {
    return '
      .heirgapr-addons-page {
        padding: 20px;
      }

      .heirgapr-page-title {
        margin-bottom: 12px;
        font-size: 2em;
      }

      .heirgapr-page-description {
        color: #666;
        font-size: 1.1em;
        margin-bottom: 30px;
      }

      .heirgapr-addons-grid {
        display: grid;
        grid-template-columns: repeat(auto-fill, minmax(300px, 1fr));
        gap: 20px;
      }

      .heirgapr-addon-card {
        border: 1px solid #ddd;
        border-radius: 8px;
        padding: 16px;
        background: #fff;
        box-shadow: 0 1px 3px rgba(0,0,0,0.1);
      }

      .heirgapr-addon-card:hover {
        box-shadow: 0 2px 8px rgba(0,0,0,0.15);
      }

      .heirgapr-addon-header {
        display: flex;
        gap: 12px;
        margin-bottom: 12px;
        align-items: flex-start;
      }

      .heirgapr-addon-icon {
        font-size: 2em;
        flex-shrink: 0;
      }

      .heirgapr-addon-title {
        font-size: 1.3em;
        margin: 0;
        font-weight: 600;
      }

      .heirgapr-addon-description {
        color: #555;
        line-height: 1.5;
        margin: 12px 0;
      }

      .heirgapr-addon-features {
        margin: 16px 0;
      }

      .heirgapr-addon-features h4 {
        margin: 0 0 8px 0;
        font-weight: 600;
      }

      .heirgapr-addon-features ul {
        margin: 0;
        padding-left: 20px;
        font-size: 0.9em;
      }

      .heirgapr-addon-features li {
        margin: 4px 0;
        color: #666;
      }

      .heirgapr-addon-actions {
        display: flex;
        gap: 8px;
        margin-top: 16px;
      }

      .heirgapr-addon-activate-btn {
        flex: 1;
      }

      .button-disabled {
        opacity: 0.6;
        cursor: not-allowed;
      }
    ';
  }
  
  /**
   * Available add-ons and their details
   * 
   * @return array
   */
  public static function get_available_addons() {
    return [
      'heirloom-gallery-engagement-addon' => [
        'name' => 'Engagement Add-on',
        'slug' => 'heirloom-gallery-engagement-addon',
        'product_id' => 36370,
        'price' => '$29 USD/year • Includes updates',
        'description' => 'Add likes, comments, and social engagement features to your gallery.',
        'icon' => '💬',
        'status' => self::get_addon_status('heirloom-gallery-engagement-addon'),
        'features' => HEIRGAPR_Core::$addon_features['heirloom-gallery-engagement-addon'] ?? [],
      ],
      'heirloom-gallery-custom-fields-addon' => [
        'name' => 'Custom Fields Add-on',
        'slug' => 'heirloom-gallery-custom-fields-addon',
        'product_id' => 35405,
        'price' => '$29 USD/year • Includes updates',
        'description' => 'Create custom metadata fields to organize and describe your photos.',
        'icon' => '📋',
        'status' => self::get_addon_status('heirloom-gallery-custom-fields-addon'),
        'features' => HEIRGAPR_Core::$addon_features['heirloom-gallery-custom-fields-addon'] ?? [],
      ],
      // 'heirloom-gallery-ai-tagging' => [
      //   'name' => 'AI Tagging Add-on',
      //   'slug' => 'heirloom-gallery-ai-tagging',
      //   'description' => 'Automatically tag people and objects in photos using AI.',
      //   'icon' => '🤖',
      //   'status' => self::get_addon_status('heirloom-gallery-ai-tagging'),
      //   'price' => 'Coming soon',
      //   'features' => [
      //     'Automatic face detection',
      //     'AI-powered object recognition',
      //     'Bulk tagging',
      //     'Integration with people tags',
      //   ],
      // ],
      // 'heirloom-gallery-advanced-sharing' => [
      //   'name' => 'Advanced Sharing Add-on',
      //   'slug' => 'heirloom-gallery-advanced-sharing',
      //   'description' => 'Advanced sharing options with password protection and download controls.',
      //   'icon' => '🔐',
      //   'status' => self::get_addon_status('heirloom-gallery-advanced-sharing'),
      //   'price' => 'Coming soon',
      //   'features' => [
      //     'Password-protected shares',
      //     'Download limits and controls',
      //     'Share analytics',
      //     'Expiring links',
      //     'Watermarking',
      //   ],
      // ],
      // 'heirloom-gallery-premium-support' => [
      //   'name' => 'Premium Support',
      //   'slug' => 'heirloom-gallery-premium-support',
      //   'description' => 'Priority email support with faster response times.',
      //   'icon' => '⭐',
      //   'status' => self::get_addon_status('heirloom-gallery-premium-support'),
      //   'price' => 'Coming soon',
      //   'features' => [
      //     'Priority email support',
      //     '24-48 hour response time',
      //     'Phone consultations',
      //     'Custom feature development',
      //   ],
      // ],
    ];
  }
  
  /**
   * Check if user has license for a Freemius product
   * 
   * @param int $product_id Freemius product ID
   * @return bool True if user has active license
   */
  public static function user_has_license($product_id) {
    // Check in WordPress options if user has purchased this product
    // Freemius stores this info that we can access
    $fs_account = get_option('fs_accounts', []);
    
    if (empty($fs_account) || !is_array($fs_account)) {
      return false;
    }
    
    // Check if this product_id exists in user's purchased products
    foreach ($fs_account as $account) {
      if (isset($account['licenses']) && is_array($account['licenses'])) {
        foreach ($account['licenses'] as $license) {
          if (isset($license['product_id']) && $license['product_id'] == $product_id) {
            return true;
          }
        }
      }
    }
    
    return false;
  }
  
  /**
   * Get Freemius checkout URL for a product
   * 
   * @param int $product_id Freemius product ID
   * @param string $product_slug Product slug
   * @return string Freemius product page URL
   */
  public static function get_addon_checkout_url($product_id, $product_slug) {
    // Direct link to Freemius checkout for this product
    // Format: https://wpheirloom.com/checkout/?product_id=XXXXX
    return 'https://checkout.freemius.com/checkout/product/' . $product_id . '/';
  }

  /**
   * Get the Freemius account/license page URL for an addon
   * This is where users manage and activate their licenses
   * 
   * @param string $slug Add-on slug (e.g., 'heirloom-gallery-custom-fields')
   * @return string URL to license activation page
   */
  public static function get_addon_license_url($slug) {
    // For Custom Fields addon
    if ($slug === 'heirloom-gallery-custom-fields') {
      if (function_exists('hgcf_fs')) {
        return hgcf_fs()->get_account_url();
      }
    }
    
    // For Engagement addon
    if ($slug === 'heirloom-gallery-engagement') {
      if (function_exists('hgea_fs')) {
        return hgea_fs()->get_account_url();
      }
    }
    
    // Fallback to checkout
    return '#';
  }
  
  /**
   * Get status of an add-on (installed, active, available, license_required)
   * 
   * @param string $slug Add-on slug
   * @return string Status (active, installed, available, license_required)
   */
  public static function get_addon_status($slug) {
    // Check if add-on is active
    $active_plugins = get_option('active_plugins', []);
    foreach ($active_plugins as $plugin_file) {
      if (strpos($plugin_file, $slug) !== false) {
        // Plugin is activated - but does it have a valid license?
        // For now, we check this in the rendering logic, so return 'active'
        return 'active';
      }
    }
    
    // Check if add-on is installed but not active
    $plugins_dir = plugin_dir_path(HEIRLOOM_PLUGIN_FILE);
    $addon_dir = dirname($plugins_dir) . '/' . $slug;
    if (is_dir($addon_dir)) {
      return 'installed';
    }
    
    return 'available';
  }
  
  /**
   * Check if an addon has a valid Freemius license
   * 
   * @param string $slug Add-on slug (e.g., 'heirloom-gallery-custom-fields')
   * @return bool True if addon has valid license
   */
  public static function addon_has_valid_license($slug) {
    // Check if addon is active first
    $active_plugins = get_option('active_plugins', []);
    $is_active = false;
    foreach ($active_plugins as $plugin_file) {
      if (strpos($plugin_file, $slug) !== false) {
        $is_active = true;
        break;
      }
    }
    
    if (!$is_active) {
      return false;
    }
    
    // For Custom Fields addon, use its Freemius function
    if (strpos($slug, 'heirloom-gallery-custom-fields') !== false) {
      if (function_exists('hgcf_fs')) {
        return hgcf_fs()->has_active_valid_license();
      }
    }
    
    // For Engagement addon
    if (strpos($slug, 'heirloom-gallery-engagement') !== false) {
      if (function_exists('hgea_fs')) {
        return hgea_fs()->has_active_valid_license();
      }
    }
    
    return false;
  }

  /**
   * Get features for an addon
   * 
   * @param string $slug Add-on slug
   * @return array Array of feature strings
   */
  public static function get_addon_features($slug) {
    return HEIRGAPR_Core::$addon_features[$slug] ?? [];
  }
  
  /**
   * Render add-ons page
   */
  public static function render_addons_page() {
    if (!current_user_can('manage_options')) {
      wp_die(esc_html__('You do not have permission to access this page.', 'heirloom-gallery'));
    }
    
    $addons = self::get_available_addons();
    ?>
    <div class="wrap heirgapr-addons-page">
      <h1 class="heirgapr-page-title">Add-ons</h1>
      <p class="heirgapr-page-description">
        Extend Heirloom Gallery with optional add-ons. Install and activate to add powerful new features.
      </p>
      
      <div class="heirgapr-addons-grid">
        <?php foreach ($addons as $addon): ?>
          <?php
            $status = $addon['status'];
            $status_class = 'heirgapr-addon-status--' . $status;
            $status_label = ucfirst($status);
            $is_active = $status === 'active';
          ?>
          <div class="heirgapr-addon-card <?php echo esc_attr($status_class); ?>">
            <div class="heirgapr-addon-header">
              <div class="heirgapr-addon-icon"><?php echo esc_html($addon['icon']); ?></div>
              <h2 class="heirgapr-addon-title"><?php echo esc_html($addon['name']); ?></h2>
            </div>
            
            <p class="heirgapr-addon-description"><?php echo esc_html($addon['description']); ?></p>
            
            <div class="heirgapr-addon-features">
              <h4>Features:</h4>
              <ul>
                <?php foreach ($addon['features'] as $feature): ?>
                  <li><?php echo esc_html($feature); ?></li>
                <?php endforeach; ?>
              </ul>
            </div>
            
            <div class="heirgapr-addon-actions">
              <?php if ($is_active): ?>
                <?php 
                  // Check if the active addon has a valid Freemius license
                  $addon_slug = $addon['slug'];
                  $has_valid_license = self::addon_has_valid_license($addon_slug);
                ?>
                <?php if ($has_valid_license): ?>
                  <button class="button button-secondary" disabled>
                    ✓ Active with License
                  </button>
                <?php else: ?>
                  <div class="heirgapr-license-warning" style="background: #fff8e5; border: 1px solid #ffb81c; padding: 12px; border-radius: 4px; display: block; width: 100%; box-sizing: border-box;">
                    <p style="margin: 0; color: #333; font-weight: 600;">⚠️ License Required</p>
                    <p style="margin: 8px 0 0 0; font-size: 0.9em; color: #666;">
                      This add-on is installed but needs an active license to function.
                    </p>
                    <p style="margin: 8px 0 0 0; font-size: 0.85em; color: #666;">
                      <strong>To activate your license:</strong> Go to the <a href="<?php echo esc_url(admin_url('plugins.php')); ?>" style="color: #0073aa; text-decoration: none;"><strong>Plugins</strong></a> page, find the Custom Fields add-on, and click <strong>"Activate License"</strong>.
                    </p>
                  </div>
                <?php endif; ?>
              <?php elseif ($status === 'installed'): ?>
                <div class="heirgapr-addon-activate-notice" style="background: #e8f4f8; border: 1px solid #0073aa; padding: 12px; border-radius: 4px; display: block; width: 100%; box-sizing: border-box;">
                  <p style="margin: 0; color: #333; font-weight: 600;">ℹ️ Ready to Activate</p>
                  <p style="margin: 8px 0 0 0; font-size: 0.9em; color: #666;">
                    This add-on is installed. Go to the <a href="<?php echo esc_url(admin_url('plugins.php')); ?>" style="color: #0073aa; text-decoration: none;"><strong>Plugins</strong></a> page and click <strong>"Activate"</strong> to enable it.
                  </p>
                </div>
              <?php else: ?>
                <?php 
                  $has_license = isset($addon['product_id']) ? self::user_has_license($addon['product_id']) : false;
                  $checkout_url = isset($addon['product_id']) ? self::get_addon_checkout_url($addon['product_id'], $addon['slug']) : '#';
                ?>
                <?php if ($has_license): ?>
                  <button class="button button-secondary" disabled>
                    ✓ Purchased
                  </button>
                  <p style="font-size: 0.9em; color: #666; margin-top: 8px;">
                    Install the add-on to get started
                  </p>
                <?php else: ?>
                  <a href="<?php echo esc_url($checkout_url); ?>" class="button button-primary" target="_blank">
                    Get Add-on
                  </a>
                <?php endif; ?>
              <?php endif; ?>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    </div>
    <?php
  }
}
