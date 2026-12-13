<?php
/**
 * Gallery Display Class
 * Handles rendering of the [HEIRGAPR_Gallery] shortcode
 * 
 * This class extracts all gallery display logic from the monolithic heirloom.php file
 * Responsible for:
 * - Access control and permission checking
 * - Gallery grid display with filters
 * - Image modal for editing metadata
 * - Request access modal for public galleries
 * 
 * @package Heirloom
 * @since 1.0.0
 */

if (!defined('ABSPATH')) exit;

class HEIRGAPR_Gallery {
  
  /**
   * Render a single shared image view
   * Called when viewing a shared image via public share link
   * 
   * @param int $image_id The post ID of the heirloom_image
   * @param string $share_hash The share hash for public access validation
   * @return string HTML for single image view
   */
  public static function render_shared_image($image_id, $share_hash = '') {
    // Force cache clear - v2
    $image_id = intval($image_id);
    
    // Increment view count for shared image
    if (!empty($share_hash)) {
      global $wpdb;
      
      
      $share = $wpdb->get_row($wpdb->prepare(
        "SELECT id FROM {$wpdb->prefix}heirloom_shares WHERE share_hash = %s AND is_active = 1",
        $share_hash
      ));
      
      if ($share) {
        
        // Increment view counter
        $result = $wpdb->query($wpdb->prepare(
          "UPDATE {$wpdb->prefix}heirloom_shares SET view_count = view_count + 1 WHERE id = %d",
          $share->id
        ));
        
        
        if ($wpdb->last_error) {
        }
      } else {
      }
    } else {
    }
    
    // Fetch image post
    $image = get_post($image_id);
    if (!$image || $image->post_type !== 'heirloom_image') {
      return '<div class="heirgapr-placeholder-message">Image not found</div>';
    }
    
    // Get image metadata
    $title = get_post_meta($image_id, 'heirgapr_title', true); // Use user-defined title if exists (now from heirgapr_title postmeta)
    $caption = $image->post_excerpt ? wp_kses_post($image->post_excerpt) : '';
    $date_taken = get_post_meta($image_id, HEIRGAPR_Core::META_EXIF_DATE, true); // EXIF date string
    $location = get_post_meta($image_id, HEIRGAPR_Core::META_LOC, true);
    
    // Get image file URL using existing AJAX image serving endpoint
    // This uses the same mechanism as regular gallery image loading
    $image_url = admin_url('admin-ajax.php?action=heirgapr_serve_image&id=' . $image_id . '&size=full');
    if (!empty($share_hash)) {
      $image_url .= '&hash=' . urlencode($share_hash);
    }
    
    // Output data marker for auto-open, then return empty string
    // The gallery markup will be rendered by the outer shortcode_gallery() function
    ob_start(); ?>
<!-- Auto-open this image in the gallery modal -->
<div id="heirgapr-shared-image-auto-open" data-image-id="<?php echo esc_attr($image_id); ?>"></div>
<?php
    $output = ob_get_clean();
    
    // Store output in global for shortcode_gallery to prepend
    global $heirloom_auto_open_marker;
    $heirloom_auto_open_marker = $output;
    
    return ''; // Return empty - let shortcode_gallery handle the gallery rendering
  }
  
  /**
   * Render the gallery shortcode [HEIRGAPR_Gallery]
   * 
   * Called automatically by WordPress when [HEIRGAPR_Gallery] is encountered in page/post content
   * Displays the family photo gallery interface with access control, filters, and metadata editing
   * 
   * @param array $atts Shortcode attributes (currently unused)
   * @return string HTML for gallery shortcode output
   */
  private static function render_standard_fields_section($is_public_access = false) {
    
    try {
      // Get standard fields configuration
      $fields = HEIRGAPR_Core::get_standard_fields();
      
      $visibility = get_option('heirloom_standard_fields_visibility', []);
      $order = get_option('heirloom_standard_fields_order', []);
      
    
    // Apply defaults for visibility and order
    foreach ($fields as $field_key => $field_config) {
      if (!isset($visibility[$field_key])) {
        $visibility[$field_key] = in_array($field_key, HEIRGAPR_Core::DEFAULT_VISIBLE_FIELDS);
      }
      if (!isset($order[$field_key])) {
        $order[$field_key] = $field_config['order'] ?? 999;
      }
    }
    
    
    // Create sortable array with visibility and order info
    $sortable = [];
    foreach ($fields as $field_key => $field_config) {
      if ($visibility[$field_key] !== false) {
        $sortable[$field_key] = [
          'config' => $field_config,
          'order' => $order[$field_key]
        ];
      }
    }
    
    
    // Sort by order
    uasort($sortable, function($a, $b) {
      return $a['order'] <=> $b['order'];
    });
    
    
    // Generate HTML for each visible field
    ob_start();
    foreach ($sortable as $field_key => $field_data) {
      $field_config = $field_data['config'];
      
      // In public_access mode, all fields render as static text divs
      if ($is_public_access) {
        switch ($field_key) {
          case 'title':
            ?>
            <div id="heirgapr-field-title-status" class="heirgapr-field">
              <label><?php echo esc_html($field_config['label']); ?></label>
              <div id="heirgapr-modal-title" class="heirgapr-field-static-inline"></div>
            </div>
            <?php
            break;
            
          case 'caption':
            ?>
            <div id="heirgapr-field-caption-status" class="heirgapr-field">
              <label><?php echo esc_html($field_config['label']); ?></label>
              <div id="heirgapr-cap-display" class="heirgapr-field-static-inline"></div>
            </div>
            <?php
            break;
            
          case 'date':
            ?>
            <div id="heirgapr-field-date-status" class="heirgapr-field">
              <label><?php echo esc_html($field_config['label']); ?></label>
              <div id="heirgapr-date-edit" class="heirgapr-field-static-inline"></div>
            </div>
            <?php
            break;
            
          case 'upload_date':
            ?>
            <div id="heirgapr-field-upload-date-status" class="heirgapr-field">
              <label><?php echo esc_html($field_config['label']); ?></label>
              <div id="heirgapr-upload-date" class="heirgapr-field-static-inline"></div>
            </div>
            <?php
            break;
            
          case 'uploaded_by':
            ?>
            <div id="heirgapr-field-uploaded-by-status" class="heirgapr-field">
              <label><?php echo esc_html($field_config['label']); ?></label>
              <div id="heirgapr-uploaded-by" class="heirgapr-field-static-inline"></div>
            </div>
            <?php
            break;
            
          case 'location':
            ?>
            <div id="heirgapr-field-location-status" class="heirgapr-field">
              <label><?php echo esc_html($field_config['label']); ?></label>
              <div id="heirgapr-loc-edit" class="heirgapr-field-static-inline"></div>
            </div>
            <?php
            break;
            
          case 'certainty':
            ?>
            <div id="heirgapr-field-certainty-status" class="heirgapr-field">
              <label><?php echo esc_html($field_config['label']); ?></label>
              <div id="heirgapr-cert" class="heirgapr-field-static-inline"></div>
            </div>
            <?php
            break;
            
          case 'albums':
            ?>
            <div id="heirgapr-field-albums-status" class="heirgapr-field">
              <label><?php echo esc_html($field_config['label']); ?></label>
              <div id="heirgapr-album-tags" class="heirgapr-field-static-inline"></div>
            </div>
            <?php
            break;
            
          case 'people':
            ?>
            <div id="heirgapr-field-people-status" class="heirgapr-field">
              <label><?php echo esc_html($field_config['label']); ?></label>
              <div id="heirgapr-people-tags" class="heirgapr-field-static-inline"></div>
            </div>
            <?php
            break;
        }
      } else {
        // Normal editable mode
        switch ($field_key) {
          case 'title':
            ?>
            <div id="heirgapr-field-title" class="heirgapr-field">
              <label id="heirgapr-modal-title-label" class="heirgapr-hidden">Title</label>
              <a href="#" id="heirgapr-add-title-link" class="heirgapr-add-title-link">Add an image title?</a>
              <input id="heirgapr-modal-title" type="text" class="heirgapr-input" />
              <h4 id="heirgapr-modal-title-display" class="heirgapr-hidden heirgapr-modal-title-display"></h4>
            </div>
            <?php
            break;
            
          case 'caption':
            ?>
            <div id="heirgapr-field-caption" class="heirgapr-field">
              <label><?php echo esc_html($field_config['label']); ?></label>
              <textarea id="heirgapr-cap" rows="3" class="heirgapr-textarea"></textarea>
            </div>
            <?php
            break;
            
          case 'date':
            ?>
            <div id="heirgapr-field-date" class="heirgapr-field">
              <label><?php echo esc_html($field_config['label']); ?></label>
              
              <!-- Date mode selector (Segmented Control) -->
              <div class="heirgapr-date-tabs">
                <button id="heirgapr-date-tab-year" class="heirgapr-date-tab heirgapr-date-tab-active" data-mode="year">📅 Year Only</button>
                <button id="heirgapr-date-tab-full" class="heirgapr-date-tab" data-mode="full">📅 Full Date</button>
              </div>
              
              <!-- Year-only mode content -->
              <div id="heirgapr-date-year-section" class="heirgapr-date-section heirgapr-visible">
                <input id="heirgapr-year-edit" type="number" inputmode="numeric" placeholder="Year" class="heirgapr-input" />
                <small id="heirgapr-date-helper-year" class="heirgapr-helper-text">💡 Year only. Enable "Specific Dates" in settings for full date picker.</small>
              </div>
              
              <!-- Full date mode content -->
              <div id="heirgapr-date-full-section" class="heirgapr-date-section">
                <input id="heirgapr-date-edit" type="date" class="heirgapr-input" />
                <small id="heirgapr-date-helper-full" class="heirgapr-helper-text full-date">💡 Specify a complete date. Sets year automatically.</small>
              </div>
            </div>
            <?php
            break;
            
          case 'upload_date':
            ?>
            <div id="heirgapr-field-upload-date" class="heirgapr-field">
              <label><?php echo esc_html($field_config['label']); ?></label>
              <div id="heirgapr-upload-date" class="heirgapr-field-static-inline"></div>
            </div>
            <?php
            break;
            
          case 'uploaded_by':
            ?>
            <div id="heirgapr-field-uploaded-by" class="heirgapr-field">
              <label><?php echo esc_html($field_config['label']); ?></label>
              <div id="heirgapr-uploaded-by" class="heirgapr-field-static-inline"></div>
            </div>
            <?php
            break;
            
          case 'location':
            ?>
            <div id="heirgapr-field-location" class="heirgapr-field">
              <label><?php echo esc_html($field_config['label']); ?></label>
              <input id="heirgapr-loc-edit" type="text" class="heirgapr-input" list="heirgapr-location-list" autocomplete="off" />
              <datalist id="heirgapr-location-list"></datalist>
            </div>
            <?php
            break;
            
          case 'certainty':
            $options = $field_config['options'] ?? [];
            ?>
            <div id="heirgapr-field-certainty" class="heirgapr-field">
              <label><?php echo esc_html($field_config['label']); ?></label>
              <select id="heirgapr-cert" class="heirgapr-select">
                <?php foreach ($options as $value => $label): ?>
                <option value="<?php echo esc_attr($value); ?>"><?php echo esc_html($label); ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <?php
            break;
            
          case 'albums':
            ?>
            <div id="heirgapr-field-albums" class="heirgapr-field">
              <label><?php echo esc_html($field_config['label']); ?></label>
              <div class="heirgapr-album-tag-wrapper">
                <div class="heirgapr-album-tag-input">
                  <div id="heirgapr-album-tags" class="heirgapr-album-tags"></div>
                  <input id="heirgapr-albums-edit" type="text" class="heirgapr-album-input" autocomplete="off" placeholder="Type to search or add new..." />
                </div>
                <div id="heirgapr-albums-autocomplete" class="heirgapr-albums-autocomplete heirgapr-hidden"></div>
              </div>
              <small class="heirgapr-help-text">💡 Click suggestion to add existing, or Enter to create new</small>
            </div>
            <?php
            break;
            
          case 'people':
            ?>
            <div id="heirgapr-field-people" class="heirgapr-field">
              <label><?php echo esc_html($field_config['label']); ?></label>
              <div class="heirgapr-people-tag-wrapper">
                <div class="heirgapr-people-tag-input">
                  <div id="heirgapr-people-tags" class="heirgapr-people-tags"></div>
                  <input id="heirgapr-people-edit" type="text" class="heirgapr-people-input" autocomplete="off" placeholder="Type to search or add new..." />
                </div>
                <div id="heirgapr-people-autocomplete" class="heirgapr-people-autocomplete heirgapr-hidden"></div>
              </div>
              <small class="heirgapr-help-text">💡 Click suggestion to add existing, or Enter to create new</small>
            </div>
            <?php
            break;
        }
      }
    }
    
    $output = ob_get_clean();
    return $output;
    } catch (Exception $e) {
      return '<!-- Error rendering fields -->';
    }
  }

  /**
   * ============================================================
   * NEW REFACTORED RENDERING SYSTEM (April 2026)
   * ============================================================
   * 
   * This is the new state-based rendering system that moves field
   * visibility logic from scattered JS to centralized PHP decision-making.
   * Each function handles one specific responsibility:
   * 
   * - is_edit_mode(): Determines if we're in edit or read-only mode
   * - render_edit_field(): Outputs an editable field
   * - render_static_field(): Outputs a read-only field
   * - render_fields(): Queries and renders all fields in a location
   * - render_metadata_section(): Orchestrator that calls the three locations
   */

  /**
   * Determine if we should display fields in edit mode or read-only mode
   * 
   * Returns false if:
   * - Viewing via public share URL (heirloom_view=pa)
   * - In trash mode (viewing soft-deleted images)
   * - User lacks can_edit_photo_metadata capability
   * 
   * @param bool $is_trash_mode Whether viewing in trash mode
   * @return bool True if user can edit, false if read-only
   */
  private static function is_edit_mode($is_trash_mode = false) {
    // Check if in trash mode (user is viewing deleted images)
    // This is passed from AJAX or GET parameter
    $heirloom_view = isset($_GET['heirloom_view']) ? sanitize_key(wp_unslash($_GET['heirloom_view'])) : '';
    if ($is_trash_mode || $heirloom_view === 'trash') {
      return false;
    }

    // Check if viewing via public share URL
    if ($heirloom_view === 'pa') {
      return false;
    }

    // Check if user has capability to edit photo metadata
    if (!is_user_logged_in()) {
      return false;
    }

    // WordPress admins always have full edit capabilities
    if (current_user_can('manage_options')) {
      return true;
    }

    // Get user's Heirloom capabilities from correct metadata key
    $user_id = get_current_user_id();
    $capabilities = get_user_meta($user_id, HEIRGAPR_Core::META_USER_CAPABILITIES, true);
    
    if (!is_array($capabilities)) {
      $capabilities = [];
    }

    // Check for capability - stored as string '1', not integer 1
    $can_edit = isset($capabilities['can_edit_photo_metadata']) && $capabilities['can_edit_photo_metadata'] === '1';
    
    heirloom_debug_log('[is_edit_mode] User ' . $user_id . ', can_edit_photo_metadata=' . ($capabilities['can_edit_photo_metadata'] ?? 'NOT SET') . ', result=' . ($can_edit ? 'TRUE' : 'FALSE'));
    
    return $can_edit;
  }

  /**
   * Render a single field in edit mode (with input/textarea/select)
   * 
   * @param string $field_key The field identifier (e.g., 'title', 'caption', 'location')
   * @param string|array $field_value The current value of the field
   * @param array $field_config The field configuration (type, options, etc.)
   * @return string HTML for editable field
   */
  private static function render_edit_field($post_id, $field_key, $field_value, $field_config, $location = 'standard') {
    $is_edit = true;
    $label = $field_config['label'] ?? ucwords(str_replace('_', ' ', $field_key));
    $type = $field_config['type'] ?? 'text';
    $placeholder = $field_config['placeholder'] ?? '';
    
    ob_start();
    ?>
    <div id="heirgapr-field-<?php echo esc_attr($field_key); ?>" class="heirgapr-field heirgapr-field-edit">
      <label><?php echo esc_html($label); ?></label>
      <?php
      switch ($type) {
        case 'text':
          ?>
          <input type="text" class="heirgapr-input" id="heirgapr-<?php echo esc_attr($field_key); ?>" 
                 value="<?php echo esc_attr($field_value); ?>" 
                 placeholder="<?php echo esc_attr($placeholder); ?>"
                 data-field-key="<?php echo esc_attr($field_key); ?>" />
          <?php
          break;
        
        case 'textarea':
          ?>
          <textarea rows="3" class="heirgapr-textarea" id="heirgapr-<?php echo esc_attr($field_key); ?>"
                    placeholder="<?php echo esc_attr($placeholder); ?>"
                    data-field-key="<?php echo esc_attr($field_key); ?>"><?php echo esc_textarea($field_value); ?></textarea>
          <?php
          break;
        
        case 'date':
          // Special handling for date field in standard fields during edit
          if ($location === 'standard' && $is_edit) {
            // This is the editable date field with toggle support
            $heirgapr_date = get_post_meta($post_id, 'heirgapr_date', true);
            $heirgapr_year = get_post_meta($post_id, 'heirgapr_year', true);
            $heirgapr_full_date = (bool)get_post_meta($post_id, 'heirgapr_full_date', true);
            ?>
            <!-- Date mode selector (Segmented Control) -->
            <div class="heirgapr-date-tabs">
              <button type="button" class="heirgapr-date-tab <?php echo esc_attr(!$heirgapr_full_date ? 'heirgapr-date-tab-active' : ''); ?>" data-mode="year">📅 Year Only</button>
              <button type="button" class="heirgapr-date-tab <?php echo esc_attr($heirgapr_full_date ? 'heirgapr-date-tab-active' : ''); ?>" data-mode="full">📅 Full Date</button>
            </div>
            
            <!-- Year-only mode content -->
            <div id="heirgapr-date-year-section" class="heirgapr-date-section <?php echo esc_attr(!$heirgapr_full_date ? 'heirgapr-visible' : ''); ?>" data-date-mode="year">
              <input type="number" inputmode="numeric" placeholder="Year" id="heirgapr-year-edit" class="heirgapr-input heirgapr-date-year-input" value="<?php echo esc_attr($heirgapr_year ?: ''); ?>" min="1900" max="<?php echo (int)gmdate('Y') + 1; ?>" data-field-key="date" />
              <small class="heirgapr-helper-text">💡 Year only. Use the toggle to enable full dates.</small>
            </div>
            
            <!-- Full date mode content -->
            <div id="heirgapr-date-full-section" class="heirgapr-date-section <?php echo esc_attr($heirgapr_full_date ? 'heirgapr-visible' : ''); ?>" data-date-mode="full">
              <input type="date" id="heirgapr-date-edit" class="heirgapr-input heirgapr-date-full-input" value="<?php echo esc_attr($heirgapr_date ?: ''); ?>" data-field-key="date" />
              <small class="heirgapr-helper-text">💡 Specify a complete date. Year will auto-populate.</small>
            </div>
            <?php
          } else {
            // Fallback simple rendering for read-only or custom fields
            ?>
            <input type="date" class="heirgapr-input" id="heirgapr-<?php echo esc_attr($field_key); ?>" 
                   value="<?php echo esc_attr($field_value); ?>" 
                   data-field-key="<?php echo esc_attr($field_key); ?>" />
            <?php
          }
          break;
        
        case 'dropdown':
          $options = $field_config['options'] ?? [];
          ?>
          <select class="heirgapr-select" id="heirgapr-<?php echo esc_attr($field_key); ?>"
                  data-field-key="<?php echo esc_attr($field_key); ?>">
            <?php foreach ($options as $option_value => $option_label): ?>
              <option value="<?php echo esc_attr($option_value); ?>" 
                      <?php selected($field_value, $option_value); ?>>
                <?php echo esc_html($option_label); ?>
              </option>
            <?php endforeach; ?>
          </select>
          <?php
          break;

        case 'taxonomy':
          // Taxonomies (albums, people) - simplified text display with Edit button
          ?>
          <div class="heirgapr-taxonomy-display">
            <span id="heirgapr-<?php echo esc_attr($field_key); ?>-text" class="heirgapr-taxonomy-text">
              <?php 
                if (is_array($field_value) && !empty($field_value)) {
                  echo esc_html(implode(', ', $field_value));
                } else {
                  echo '<em class="heirgapr-empty-text">None</em>';
                }
              ?>
            </span>
            <button type="button" class="heirgapr-btn-secondary heirgapr-btn-small" id="heirgapr-edit-<?php echo esc_attr($field_key); ?>-btn">
              Edit
            </button>
          </div>
          <?php
          break;
      }
      ?>
    </div>
    <?php
    return ob_get_clean();
  }

  /**
   * Render a single field in read-only mode (static display)
   * 
   * @param string $field_key The field identifier
   * @param string|array $field_value The current value of the field  
   * @param array $field_config The field configuration
   * @return string HTML for static/read-only field
   */
  private static function render_static_field($field_key, $field_value, $field_config) {
    $label = $field_config['label'] ?? ucwords(str_replace('_', ' ', $field_key));
    $type = $field_config['type'] ?? 'text';
    
    // Check if field is empty for CSS class
    $is_empty = false;
    $display_value = $field_value;
    
    if (empty($field_value)) {
      $is_empty = true;
      if (is_array($field_value)) {
        $display_value = [];
      } else {
        $display_value = '—';
      }
    }
    
    // Check if this field is marked as static (locked/non-editable)
    $is_locked_static = $field_config['is_static'] ?? false;
    
    // Build CSS classes
    $field_classes = 'heirgapr-field heirgapr-field-static';
    if ($is_empty) {
      $field_classes .= ' heirgapr-field-empty';
    }
    if ($is_locked_static) {
      $field_classes .= ' heirgapr-field-locked-static';
    }
    
    ob_start();
    ?>
    <div id="heirgapr-field-<?php echo esc_attr($field_key); ?>" class="<?php echo esc_attr($field_classes); ?>">
      <label><?php echo esc_html($label); ?></label>
      <div class="heirgapr-field-value"><?php
        switch ($type) {
          case 'textarea':
            // Treat as text with line breaks preserved
            echo wp_kses_post(nl2br($display_value));
            break;
          
          case 'taxonomy':
            // Display taxonomy terms as a comma-separated list
            if (is_array($display_value) && !empty($display_value)) {
              echo esc_html(implode(', ', $display_value));
            } else {
              echo '—';
            }
            break;
          
          default:
            // Text, date, dropdown
            echo esc_html($display_value);
            break;
        }
      ?></div>
    </div>
    <?php
    return ob_get_clean();
  }

  /**
   * Query and render all fields in a specific location
   * 
   * @param int $post_id The image post ID
   * @param string $location 'above', 'standard', or 'below'
   * @param bool $is_edit Whether to render in edit mode
   * @param bool $hide_empty Whether to hide empty fields in read-only mode
   * @return string HTML for all fields in the location
   */
  private static function render_fields($post_id, $location, $is_edit, $hide_empty) {
    global $wpdb;
    
    if ($location === 'standard') {
      // Standard fields - get from plugin configuration
      $fields = HEIRGAPR_Core::get_standard_fields();
      $visibility = get_option('heirloom_standard_fields_visibility', []);
      $order = get_option('heirloom_standard_fields_order', []);
      
      // Apply defaults
      foreach ($fields as $field_key => $field_config) {
        if (!isset($visibility[$field_key])) {
          $visibility[$field_key] = $field_config['default_visible'] ?? false;
        }
        if (!isset($order[$field_key])) {
          $order[$field_key] = $field_config['order'] ?? 999;
        }
      }
      
      // Sort by visibility and order
      $sortable = [];
      foreach ($fields as $field_key => $field_config) {
        if ($visibility[$field_key] !== false) {
          $sortable[$field_key] = [
            'config' => $field_config,
            'order' => $order[$field_key]
          ];
        }
      }
      
      uasort($sortable, function($a, $b) {
        return $a['order'] <=> $b['order'];
      });
      
      $fields_to_render = $sortable;
    } else {
      // Custom fields - query from custom metadata table for specific location
      $table_name = $wpdb->prefix . 'heirloom_custom_metadata';
      $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT * FROM $table_name WHERE position = %s ORDER BY position_order ASC",
        $location
      ));
      
      $fields_to_render = [];
      foreach ($rows as $row) {
        $fields_to_render[$row->meta_key] = [
          'config' => [
            'label' => $row->field_label,
            'type' => $row->field_type,
            'options' => $row->field_options ? json_decode($row->field_options, true) : []
          ],
          'order' => $row->position_order
        ];
      }
    }
    
    ob_start();
    foreach ($fields_to_render as $field_key => $field_data) {
      $field_config = $field_data['config'];
      
      // Get field meta_key from config (might be null for fields using post data)
      $meta_key = $field_config['meta_key'] ?? null;
      
      // Get field value from post meta or post data
      $field_value = '';
      if ($location === 'standard') {
        // Standard fields may use post data instead of meta
        switch ($field_key) {
          case 'title':
            // Use heirgapr_title postmeta instead of post_title
            $field_value = get_post_meta($post_id, 'heirgapr_title', true);
            break;
          case 'date':
            // Date field: Load both full date and year, plus mode flag
            // JavaScript will use these to populate the form correctly for both modes
            $field_value = get_post_meta($post_id, 'heirgapr_date', true);  // Full date (YYYY-MM-DD) or empty
            $year = get_post_meta($post_id, 'heirgapr_year', true);         // Year only
            $full_date_flag = get_post_meta($post_id, 'heirgapr_full_date', true); // Mode flag (0 or 1)
            
            // Return as object with all three values so JS can decide what to display
            $field_value = [
              'heirgapr_date' => $field_value ?: '',
              'heirgapr_year' => $year ?: '',
              'heirgapr_full_date' => (int)$full_date_flag
            ];
            break;
          case 'uploaded_by':
            $post = get_post($post_id);
            $author_id = $post->post_author ?? 0;
            $field_value = HEIRGAPR_Core::get_user_display_handle($author_id);
            break;
          case 'upload_date':
            $post = get_post($post_id);
            $field_value = $post->post_date ?? '';
            break;
          case 'albums':
          case 'people':
            // Get albums or people from CPT junction tables
            if ($field_key === 'albums') {
              $field_value = HEIRGAPR_Database::get_album_names_for_image_cpt($post_id);
            } else {
              $field_value = HEIRGAPR_Database::get_person_names_for_image_cpt($post_id);
            }
            break;
          default:
            // Regular meta field
            if ($meta_key) {
              $field_value = get_post_meta($post_id, $meta_key, true);
            }
            break;
        }
      } else {
        // Custom fields - get from post meta by field key
        $field_value = get_post_meta($post_id, $field_key, true);
      }
      
      // Determine if we should render this field
      $should_render = false;
      
      if ($is_edit) {
        // Always render in edit mode
        $should_render = true;
      } else {
        // Read-only mode: only render if not empty OR not hiding empty
        if ($hide_empty) {
          $should_render = !empty($field_value);
        } else {
          $should_render = true;
        }
      }
      
      if ($should_render) {
        // Check if field is static (never editable)
        $is_static = $field_config['is_static'] ?? false;
        
        if ($is_edit && !$is_static) {
          echo wp_kses_post(self::render_edit_field($post_id, $field_key, $field_value, $field_config, $location));
        } else {
          echo wp_kses_post(self::render_static_field($field_key, $field_value, $field_config));
        }
      }
    }
    
    return ob_get_clean();
  }

  /**
   * Render the upload info section (tight formatting with upload and last updated info)
   * 
   * @param int $post_id The image post ID
   * @return string HTML for info section
   */
  /**
   * Main orchestrator: Render the complete metadata section
   * 
   * Determines visibility rules and calls render_fields() three times:
   * - Above standard fields (custom fields)
   * - Standard fields
   * - Below standard fields (custom fields)
   * 
   * @param int $post_id The image post ID
   * @param bool $is_trash_mode Whether viewing in trash mode
   * @return string HTML for complete metadata section
   */
  public static function render_metadata_section($post_id, $is_trash_mode = false) {
    $is_edit = self::is_edit_mode($is_trash_mode);
    
    // Determine hide_empty setting
    // Only hide empty fields in read-only mode (when user cannot edit)
    // In edit mode, always show all fields so user can populate them
    $hide_empty = false;
    if (!$is_edit && get_option('heirgapr_empty_field_display') === 'hide') {
      $hide_empty = true;
    }

    // Add state class to modal for CSS visibility control
    // This will be applied to the modal element
    $modal_state_class = $is_edit ? 'heirgapr-modal-state-edit' : 'heirgapr-modal-state-readonly';
    
    // Render all three field sections
    $output = '';
    
    // Custom fields above standard
    $output .= '<div class="heirgapr-metadata-section heirgapr-section-above">';
    $output .= self::render_fields($post_id, 'above', $is_edit, $hide_empty);
    $output .= '</div>';
    
    // Standard fields
    $output .= '<div class="heirgapr-metadata-section heirgapr-section-standard">';
    $output .= self::render_fields($post_id, 'standard', $is_edit, $hide_empty);
    $output .= '</div>';
    
    // Custom fields below standard
    $output .= '<div class="heirgapr-metadata-section heirgapr-section-below">';
    $output .= self::render_fields($post_id, 'below', $is_edit, $hide_empty);
    $output .= '</div>';
    
    // Return the output with the state class that CSS will use
    return '<div id="heirgapr-modal-metadata" class="' . esc_attr($modal_state_class) . '">' . $output . '</div>';
  }

  /**
   * Get field structure for all three sections (Part A logic)
   * 
   * Returns field definitions, visibility, and order for:
   * - Fields above standard fields
   * - Standard fields
   * - Fields below standard fields
   * 
   * This is Part A: field definitions, visibility, and order
   * Does NOT include field values or capabilities/settings
   * 
   * @param int $post_id The image post ID (used for custom field queries)
   * @param bool $is_trash_mode Whether viewing in trash mode
   * @return array ['above' => [...], 'standard' => [...], 'below' => [...]]
   */
  public static function get_modal_field_structure($post_id, $is_trash_mode = false) {
    global $wpdb;
    
    $is_edit = self::is_edit_mode($is_trash_mode);
    
    // Only hide empty fields in read-only mode (when user cannot edit)
    // In edit mode, always show all fields so user can populate them
    $hide_empty = false;
    if (!$is_edit && get_option('heirgapr_empty_field_display') === 'hide') {
      $hide_empty = true;
    }
    
    $structure = [];
    
    // === STANDARD FIELDS ===
    $fields = HEIRGAPR_Core::get_standard_fields();
    $visibility = get_option('heirloom_standard_fields_visibility', []);
    $order = get_option('heirloom_standard_fields_order', []);
    
    // Apply defaults
    foreach ($fields as $field_key => $field_config) {
      if (!isset($visibility[$field_key])) {
        $visibility[$field_key] = $field_config['default_visible'] ?? false;
      }
      if (!isset($order[$field_key])) {
        $order[$field_key] = $field_config['order'] ?? 999;
      }
    }
    
    // Sort by visibility and order
    $sortable = [];
    foreach ($fields as $field_key => $field_config) {
      if ($visibility[$field_key] !== false) {
        $sortable[$field_key] = [
          'config' => $field_config,
          'order' => $order[$field_key]
        ];
      }
    }
    
    uasort($sortable, function($a, $b) {
      return $a['order'] <=> $b['order'];
    });
    
    $structure['standard'] = [];
    foreach ($sortable as $field_key => $field_data) {
      $structure['standard'][] = [
        'field_key' => $field_key,
        'label' => $field_data['config']['label'] ?? ucwords(str_replace('_', ' ', $field_key)),
        'type' => $field_data['config']['type'] ?? 'text',
        'options' => $field_data['config']['options'] ?? [],
        'order' => $field_data['order'],
        'is_static' => $field_data['config']['is_static'] ?? false,
        'description' => $field_data['config']['description'] ?? ''
      ];
    }
    
    // === CUSTOM FIELDS: ONLY LOAD IF ADD-ON IS ACTIVE ===
    $custom_fields_addon_active = get_option('heirgapr_custom_fields_addon_active', false);
    $structure['above'] = [];
    $structure['below'] = [];
    
    if ($custom_fields_addon_active) {
      $fields_table = $wpdb->prefix . 'heirloom_custom_metadata_fields';
      
      // === CUSTOM FIELDS: ABOVE ===
      $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT id, slug, name, type, dropdown_options, hint, position_order, default_value FROM $fields_table WHERE position = %s ORDER BY position_order ASC",
        'above'
      ));
    
      foreach ($rows as $row) {
        // Convert dropdown_options to proper format: numeric ID as key, label as value
      $options = [];
      if ($row->type === 'dropdown' && !empty($row->dropdown_options)) {
        $decoded = json_decode($row->dropdown_options, true);
        if (is_array($decoded)) {
          $index = 1; // For simple string arrays, use 1-based indexing
          foreach ($decoded as $opt) {
            // Handle both array-of-objects format { id, label, sort_order } and legacy key-value format
            if (is_array($opt) && isset($opt['id']) && isset($opt['label'])) {
              // Array of objects format
              $options[(string)$opt['id']] = $opt['label'];
            } elseif (is_string($opt)) {
              // Legacy text format - convert to 1-based numeric key format
              $options[(string)$index] = $opt;
              $index++;
            }
          }
        }
      }
      
      $structure['above'][] = [
        'field_key' => $row->slug,
        'label' => $row->name,
        'type' => $row->type,
        'options' => $options,
        'order' => $row->position_order,
        'is_static' => false,
        'description' => $row->hint ?? '',
        'field_id' => $row->id,
        'default_value' => $row->default_value
      ];
    }
    
      // === CUSTOM FIELDS: BELOW ===
      $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT id, slug, name, type, dropdown_options, hint, position_order, default_value FROM $fields_table WHERE position = %s ORDER BY position_order ASC",
        'below'
      ));
    
      foreach ($rows as $row) {
        // Convert dropdown_options to proper format: numeric ID as key, label as value
        $options = [];
        if ($row->type === 'dropdown' && !empty($row->dropdown_options)) {
          $decoded = json_decode($row->dropdown_options, true);
          if (is_array($decoded)) {
            $index = 1; // For simple string arrays, use 1-based indexing
            foreach ($decoded as $opt) {
              // Handle both array-of-objects format { id, label, sort_order } and legacy key-value format
              if (is_array($opt) && isset($opt['id']) && isset($opt['label'])) {
                // Array of objects format
                $options[(string)$opt['id']] = $opt['label'];
            } elseif (is_string($opt)) {
              // Legacy text format - convert to 1-based numeric key format
              $options[(string)$index] = $opt;
              $index++;
            }
          }
        }
      }
      
      $structure['below'][] = [
        'field_key' => $row->slug,
        'label' => $row->name,
        'type' => $row->type,
        'options' => $options,
        'order' => $row->position_order,
        'is_static' => false,
        'description' => $row->hint ?? '',
        'field_id' => $row->id,
        'default_value' => $row->default_value
      ];
    }
    } // End: if ($custom_fields_addon_active)
    
    return $structure;
  }

  /**
   * Get context data for modal (Part B logic)
   * 
   * Returns capabilities, settings, and state flags that determine:
   * - Whether fields are editable or read-only
   * - Whether features (likes, comments, sharing) are enabled
   * - User's specific permissions
   * 
   * This is Part B: capabilities, settings, and state
   * Does NOT include field definitions or field values
   * 
   * @param int $post_id The image post ID
   * @param bool $is_trash_mode Whether viewing in trash mode
   * @return array Context array with capabilities and settings
   */
  public static function get_modal_context_data($post_id, $is_trash_mode = false) {
    $is_edit = self::is_edit_mode($is_trash_mode);
    $is_public_access = (!empty($_GET['heirloom_view']) && sanitize_key(wp_unslash($_GET['heirloom_view'])) === 'pa');
    
    // Get post for upload/modified dates
    $post = get_post($post_id);
    
    // Get current user capabilities
    $user_id = is_user_logged_in() ? get_current_user_id() : 0;
    $capabilities = [];
    
    if ($user_id > 0) {
      $user_caps = get_user_meta($user_id, HEIRGAPR_Core::META_USER_CAPABILITIES, true);
      if (is_array($user_caps)) {
        $capabilities = $user_caps;
      } else {
        // If custom capabilities meta doesn't exist, fall back to role defaults
        $user_role = HEIRGAPR_Auth::get_user_role($user_id);
        $capabilities = HEIRGAPR_Core::ROLE_CAPABILITY_DEFAULTS[$user_role] ?? [];
      }
    }
    
    // Helper to check capability (handles string '1' stored in DB)
    $has_cap = function($cap_key) use ($capabilities) {
      return isset($capabilities[$cap_key]) && $capabilities[$cap_key] === '1';
    };
    
    // Get upload info
    $upload_date_formatted = '';
    $upload_author_name = '';
    if ($post) {
      $upload_date = new DateTime($post->post_date);
      $upload_date_formatted = $upload_date->format('F j, Y');  // e.g., "April 18, 2026"
      $upload_author_name = HEIRGAPR_Core::get_user_display_handle($post->post_author);
    }
    
    // Get last updated info
    $modified_date_formatted = '';
    $modified_author_name = '';
    if ($post) {
      $modified_date = new DateTime($post->post_modified);
      $modified_date_formatted = $modified_date->format('F j, Y');  // e.g., "April 20, 2026"
      
      // Get the user who last modified the image
      $last_modified_by_id = get_post_meta($post_id, HEIRGAPR_Core::META_LAST_MODIFIED_BY, true);
      if ($last_modified_by_id) {
        $modified_author_name = HEIRGAPR_Core::get_user_display_handle($last_modified_by_id);
      } else {
        // Fallback: if no tracking meta, use original uploader
        $modified_author_name = HEIRGAPR_Core::get_user_display_handle($post->post_author);
      }
    }
    
    // Build context array
    $context = [
      'is_edit' => (bool)$is_edit,
      'is_public_access' => (bool)$is_public_access,
      'is_trash_mode' => (bool)$is_trash_mode,
      'hide_empty' => !$is_edit && get_option('heirgapr_empty_field_display') === 'hide',
      'hint_layout' => get_option('heirgapr_field_hint_layout', 'tooltip'),
      'enable_likes' => (bool)get_option('heirgapr_enable_likes', HEIRGAPR_Dashboard::get_setting_default('enable_likes')),
      'enable_comments' => (bool)get_option('heirgapr_enable_comments', HEIRGAPR_Dashboard::get_setting_default('enable_comments')),
      'enable_sharing' => (bool)get_option('heirgapr_enable_sharing', HEIRGAPR_Dashboard::get_setting_default('enable_sharing')),
      'shares_paused' => (bool)get_option('HEIRGAPR_Shares_paused', false),
      'user_can_like' => $has_cap('can_like'),
      'user_can_comment' => $has_cap('can_comment'),
      'user_can_delete' => $has_cap('can_delete_photos'),
      'user_can_share' => $has_cap('can_share'),
      'user_can_edit_metadata' => $has_cap('can_edit_photo_metadata'),
      'show_share_button' => (bool)get_option('heirgapr_enable_sharing', HEIRGAPR_Dashboard::get_setting_default('enable_sharing')) && $has_cap('can_share'),
      'show_save_button' => $has_cap('can_edit_photo_metadata'),
      'show_rotate_button' => $has_cap('can_edit_photo_metadata'),
      'show_delete_button' => $has_cap('can_delete_photos'),
      'upload_date' => $upload_date_formatted,
      'upload_author' => $upload_author_name,
      'modified_date' => $modified_date_formatted,
      'modified_author' => $modified_author_name
    ];
    
    // Add camera info if available
    $camera_json = get_post_meta($post_id, HEIRGAPR_Core::META_CAMERA, true);
    if ($camera_json) {
      $camera_data = json_decode($camera_json, true);
      if (is_array($camera_data) && !empty($camera_data)) {
        $context['camera'] = $camera_data;
      }
    }
    
    return $context;
  }

  /**
   * Get all metadata values for an image (Part C: values)
   * 
   * Returns the current values of all fields for the given image.
   * Queries both post meta and taxonomy data.
   * 
   * @param int $post_id The image post ID
   * @return array Values keyed by field_key
   */
  public static function get_image_metadata($post_id) {
    $post_id = intval($post_id);
    $values = [];
    
    // Get all standard field values
    $standard_fields = HEIRGAPR_Core::get_standard_fields();
    foreach ($standard_fields as $field_key => $field_config) {
      switch ($field_key) {
        case 'title':
          $values[$field_key] = get_post_meta($post_id, 'heirgapr_title', true);
          break;
        case 'caption':
          $values[$field_key] = get_post_meta($post_id, HEIRGAPR_Core::META_CAP, true);
          break;
        case 'date':
          // Return all three date meta fields so JS can handle both year-only and full-date modes
          $heirgapr_date = get_post_meta($post_id, 'heirgapr_date', true) ?: '';
          $heirgapr_year = get_post_meta($post_id, 'heirgapr_year', true) ?: '';
          $heirgapr_full_date = (int)get_post_meta($post_id, 'heirgapr_full_date', true);
          
          $values[$field_key] = [
            'heirgapr_date' => $heirgapr_date,
            'heirgapr_year' => $heirgapr_year,
            'heirgapr_full_date' => $heirgapr_full_date
          ];
          break;
        case 'location':
          $values[$field_key] = get_post_meta($post_id, HEIRGAPR_Core::META_LOC, true);
          break;
        case 'certainty':
          $values[$field_key] = get_post_meta($post_id, HEIRGAPR_Core::META_CERT, true);
          break;
        case 'albums':
          // NOW USING CPT + JUNCTION TABLE - get album names from junction table
          // For restricted users: only show albums in their allowed collections (hidden preserve model)
          global $wpdb;
          $junction_table = $wpdb->prefix . 'heirloom_album_images';
          $postmeta_table = $wpdb->prefix . 'postmeta';
          $user_id = get_current_user_id();
          $is_restricted = HEIRGAPR_Auth::is_user_restricted($user_id);
          
          if ($is_restricted) {
            // Restricted user: only show albums in their allowed collections
            $user_collections = HEIRGAPR_Auth::get_user_restrictions($user_id);
            
            if (!empty($user_collections)) {
              $collection_ids_sql = implode(',', array_map('intval', $user_collections));
              $collection_albums_table = $wpdb->prefix . 'heirloom_collection_albums';
              
              // Get albums for this image that are also in the user's collections
              // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $collection_ids_sql is properly escaped above
              $album_names = $wpdb->get_col($wpdb->prepare(
                "SELECT DISTINCT p.post_title 
                 FROM $junction_table jt
                 INNER JOIN {$wpdb->posts} p ON jt.album_id = p.ID
                 LEFT JOIN $postmeta_table pm ON p.ID = pm.post_id 
                   AND pm.meta_key = %s
                 INNER JOIN $collection_albums_table ca ON p.ID = ca.album_id
                 WHERE jt.image_id = %d
                 AND p.post_type = 'heirloom_album'
                 AND p.post_status = 'publish'
                 AND (pm.meta_value IS NULL OR pm.meta_value != '1')
                 AND ca.collection_id IN ($collection_ids_sql)
                 ORDER BY jt.created_at DESC",
                HEIRGAPR_Core::META_ALBUM_IS_UNORGANIZED,
                $post_id
              ));
            } else {
              $album_names = [];
            }
          } else {
            // Unrestricted user: show all albums
            $album_names = $wpdb->get_col($wpdb->prepare(
              "SELECT p.post_title 
               FROM $junction_table jt
               INNER JOIN {$wpdb->posts} p ON jt.album_id = p.ID
               LEFT JOIN $postmeta_table pm ON p.ID = pm.post_id 
                 AND pm.meta_key = %s
               WHERE jt.image_id = %d
               AND p.post_type = 'heirloom_album'
               AND p.post_status = 'publish'
               AND (pm.meta_value IS NULL OR pm.meta_value != '1')
               ORDER BY jt.created_at DESC",
              HEIRGAPR_Core::META_ALBUM_IS_UNORGANIZED,
              $post_id
            ));
          }
          $values[$field_key] = $album_names ?: [];
          break;
        case 'people':
          // NOW USING CPT + JUNCTION TABLE - get people names from junction table
          // For restricted users: only show people in their allowed collections (hidden preserve model)
          global $wpdb;
          $junction_table = $wpdb->prefix . 'heirloom_person_images';
          $user_id = get_current_user_id();
          $is_restricted = HEIRGAPR_Auth::is_user_restricted($user_id);
          
          if ($is_restricted) {
            // Restricted user: only show people in their allowed collections
            $user_collections = HEIRGAPR_Auth::get_user_restrictions($user_id);
            
            if (!empty($user_collections)) {
              $collection_ids_sql = implode(',', array_map('intval', $user_collections));
              $collection_people_table = $wpdb->prefix . 'heirloom_collection_people';
              
              // Get people for this image that are also in the user's collections
              // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $collection_ids_sql is properly escaped above
              $people_names = $wpdb->get_col($wpdb->prepare(
                "SELECT DISTINCT p.post_title 
                 FROM $junction_table jt
                 INNER JOIN {$wpdb->posts} p ON jt.person_id = p.ID
                 INNER JOIN $collection_people_table cp ON p.ID = cp.person_id
                 WHERE jt.image_id = %d
                 AND p.post_type = 'heirloom_person'
                 AND p.post_status = 'publish'
                 AND cp.collection_id IN ($collection_ids_sql)
                 ORDER BY jt.created_at DESC",
                $post_id
              ));
            } else {
              $people_names = [];
            }
          } else {
            // Unrestricted user: show all people
            $people_names = $wpdb->get_col($wpdb->prepare(
              "SELECT p.post_title 
               FROM $junction_table jt
               INNER JOIN {$wpdb->posts} p ON jt.person_id = p.ID
               WHERE jt.image_id = %d
               AND p.post_type = 'heirloom_person'
               AND p.post_status = 'publish'
               ORDER BY jt.created_at DESC",
              $post_id
            ));
          }
          $values[$field_key] = $people_names ?: [];
          break;
      }
    }
    
    // Get custom field values (only if Custom Fields add-on is active)
    if (get_option('heirgapr_custom_fields_addon_active', false)) {
      global $wpdb;
      $fields_table = $wpdb->prefix . 'heirloom_custom_metadata_fields';
      
      $custom_rows = $wpdb->get_results(
        "SELECT slug, type, default_value FROM $fields_table"
      );
      
      
      foreach ($custom_rows as $row) {
        // Get saved value using the custom metadata prefix
        // Custom fields are saved with prefix: heirloom_custom_{slug}
        $meta_key = HEIRGAPR_Core::CUSTOM_METADATA_PREFIX . $row->slug;
        $saved_value = get_post_meta($post_id, $meta_key, true);
        
        if (!empty($saved_value)) {
          // Use saved value
          $values[$row->slug] = $saved_value;
        } else {
          // No saved value - return empty (do NOT use default_value)
          // Default values are for form rendering only, not display
          $values[$row->slug] = '';
        }
      }
    }
    
    return $values;
  }

  /**
   * Unified orchestrator: Return complete modal data
   * 
   * Combines field structure (Part A), context (Part B), and values (Part C)
   * This is the endpoint that JavaScript calls to populate the entire modal
   * 
   * @param int $post_id The image post ID
   * @param bool $is_trash_mode Whether viewing in trash mode
   * @return array Complete modal data ready for JS rendering
   */
  public static function get_modal_data($post_id, $is_trash_mode = false) {
    $post_id = intval($post_id);
    
    // Validate post exists and is a heirloom_image
    $post = get_post($post_id);
    if (!$post || $post->post_type !== 'heirloom_image') {
      return [];
    }
    
    return [
      'fields' => self::get_modal_field_structure($post_id, $is_trash_mode),
      'context' => self::get_modal_context_data($post_id, $is_trash_mode),
      'values' => self::get_image_metadata($post_id)
    ];
  }

  /**
   * ===== AJAX HANDLER: Get unified modal data =====
   * 
   * Called by JavaScript when opening/navigating modals.
   * Returns all data needed to render the modal for a single image.
   * 
   * Input parameters (POST):
   * - post_id (int): The post ID of the heirloom_image to load
   * - is_trash (bool): Whether viewing in trash mode
   * 
   * Response: JSON with 'fields', 'context', and 'values'
   */
  public static function ajax_get_modal_data() {
    try {
      // Explicit nonce check for WordPress.org compliance
      $nonce_verified = check_ajax_referer(
        is_user_logged_in() ? 'heirgapr_admin_nonce' : 'heirgapr_public_nonce',
        'security',
        false
      );
      if (!$nonce_verified) {
        wp_send_json_error(['message' => __('Security check failed', 'heirloom-gallery')], 403);
      }
      
      $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_get_modal_data');
      
      if (!$verify['allowed']) {
        wp_send_json_error(['message' => $verify['error']], 403);
      }

      $post_id = absint(wp_unslash($_POST['post_id'] ?? 0));
      $is_trash = isset($_POST['is_trash']) ? rest_sanitize_boolean(wp_unslash($_POST['is_trash'])) : false;

      
      if (!$post_id) {
        wp_send_json_error(['message' => __('Missing post_id parameter', 'heirloom-gallery')], 400);
      }

      // Verify image exists
      $post = get_post($post_id);
      if (!$post || $post->post_type !== 'heirloom_image') {
        wp_send_json_error(['message' => __('Image not found', 'heirloom-gallery')], 404);
      }

      // Get unified modal data
      $data = self::get_modal_data($post_id, $is_trash);
      
      if (empty($data)) {
        wp_send_json_error(['message' => __('Failed to retrieve modal data', 'heirloom-gallery')], 500);
      }
      
      wp_send_json_success($data);
    } catch (Throwable $e) {
      /* translators: %s is the server error message */
      wp_send_json_error(['message' => sprintf(__('Server error: %s', 'heirloom-gallery'), $e->getMessage())], 500);
    } catch (Exception $e) {
      wp_send_json_error(['message' => __('Server error', 'heirloom-gallery')], 500);
    }
  }

  /**
   * Add inline styles and scripts using WordPress enqueue functions.
   * This is called during shortcode initialization to comply with WordPress.org requirements.
   */
  public static function add_gallery_inline_assets() {
    // Inline CSS for read-only mode styling
    $inline_styles = '
      /* Read-only mode styling for public shares */
      #heirgapr-modal-meta input:disabled,
      #heirgapr-modal-meta textarea:disabled,
      #heirgapr-modal-meta select:disabled {
        background-color: #f3f4f6 !important;
        color: #6b7280 !important;
        cursor: not-allowed !important;
        opacity: 0.65 !important;
        border-color: #e5e7eb !important;
      }
      #heirgapr-modal-meta input:disabled::placeholder {
        color: #9ca3af !important;
      }
    ';
    wp_add_inline_style('heirloom-gallery', $inline_styles);
    
    // Inline JavaScript for gallery configuration and appearance settings
    $current_albums = (int) wp_count_posts('heirloom_album')->publish;
    $current_people = (int) wp_count_posts('heirloom_person')->publish;
    $is_pro = false;
    $max_albums = 999999;
    $max_people = 999999;
    
    $appearance_settings = [
      'empty_field_display' => get_option('heirgapr_empty_field_display', 'show_dash'),
      'hint_layout' => get_option('heirgapr_field_hint_layout', 'tooltip'),
      'show_breadcrumbs' => (bool)intval(get_option('heirgapr_show_breadcrumbs', true)),
      'show_gallery_filters' => (bool)intval(get_option('heirgapr_show_gallery_filters', true)),
      'gallery_sort_order' => get_option('heirgapr_gallery_sort_order', 'post_date_desc'),
    ];
    
    // Get field visibility and order
    $field_visibility = get_option('heirloom_standard_fields_visibility', []);
    $appearance_settings['field_visibility'] = [
      'date' => $field_visibility['date'] ?? true,
      'albums' => $field_visibility['albums'] ?? true,
      'people' => $field_visibility['people'] ?? true,
      'location' => $field_visibility['location'] ?? true,
      'caption' => $field_visibility['caption'] ?? true,
    ];
    
    // Build inline script
    $inline_script = "
      window.appearanceSettings = " . wp_json_encode($appearance_settings) . ";
      window.HEIRLOOM_LIMITS = {
        maxAlbums: " . intval($max_albums) . ",
        currentAlbums: " . intval($current_albums) . ",
        maxPeople: " . intval($max_people) . ",
        currentPeople: " . intval($current_people) . ",
        isPro: " . ($is_pro ? 'true' : 'false') . ",
        upgradeUrl: '" . esc_url(HEIRGAPR_Core::get_upgrade_url()) . "'
      };
    ";
    wp_add_inline_script('heirgapr-gallery', $inline_script);
  }

  public static function shortcode_gallery($atts = []) {
    // Safety check: ensure HEIRGAPR_Core is loaded
    if (!class_exists('HEIRGAPR_Core')) {
      return '<div class="heirgapr-error">Error: Heirloom Gallery plugin not properly initialized. Please check error logs.</div>';
    }
    
    // CRITICAL: Enqueue styles and scripts for gallery
    // Enqueue heirgapr-ui first (base dependency)
    $version = HEIRGAPR_Core::get_version();
    wp_enqueue_style('heirgapr-ui', heirgapr_PLUGIN_URL . 'fg-ui/fg-ui.css', [], $version);
    wp_enqueue_script('heirgapr-ui', heirgapr_PLUGIN_URL . 'fg-ui/fg-ui.js', ['jquery'], $version, true);
    
    // Enqueue gallery styles and scripts
    wp_enqueue_style('heirloom-gallery', heirgapr_PLUGIN_URL . 'gallery.css', ['heirgapr-ui'], $version);
    wp_enqueue_style('heirloom-gallery-admin', heirgapr_PLUGIN_URL . 'gallery-admin.css', [], $version);
    wp_enqueue_script('heirgapr-gallery', heirgapr_PLUGIN_URL . 'gallery.js', ['heirgapr-ui', 'jquery'], $version, true);
    wp_enqueue_script('heirgapr-dashboard', heirgapr_PLUGIN_URL . 'dashboard.js', ['heirgapr-gallery', 'jquery'], $version, true);
    
    // Localize gallery script with nonce and globals (dependencies for dashboard.js)
    HEIRGAPR_Core::localize_gallery_script();
    
    // Enqueue Dropzone.js library for file uploads (must come after heirgapr-ui, before dashboard.js)
    wp_enqueue_script('dropzone', heirgapr_PLUGIN_URL . 'assets/js/dropzone.min.js', ['jquery'], '5.9.2', true);
    wp_enqueue_style('dropzone', heirgapr_PLUGIN_URL . 'assets/css/dropzone.min.css', [], '5.9.2');
    
    // Add inline styles and scripts using WordPress enqueue functions
    self::add_gallery_inline_assets();
    
    // DIAGNOSTIC: Dump everything we're receiving
    
    // Get current usage counts and limits
    $current_albums = (int) wp_count_posts('heirloom_album')->publish;
    $current_people = (int) wp_count_posts('heirloom_person')->publish;
    // No pro/free distinction - all features available to all users
    $is_pro = false; // Kept for backwards compatibility with frontend JS
    $max_albums = 999999;
    $max_people = 999999;
    
    // Get field visibility settings for filter rendering
    $field_visibility = get_option('heirloom_standard_fields_visibility', []);
    
    // Initialize shared image ID for auto-open marker
    $shared_image_id = null;
    
    // Check if this is a public access share (heirloom_view=pa&heirloom_hash=...)
    // Parse directly from query string to bypass WordPress query_var system
    $view_param = null;
    $hash_param = null;
    
    if (!empty($_SERVER['QUERY_STRING'])) {
      parse_str(sanitize_text_field(wp_unslash($_SERVER['QUERY_STRING'])), $query_vars);
      $view_param = isset($query_vars['heirloom_view']) ? sanitize_text_field($query_vars['heirloom_view']) : null;
      $hash_param = isset($query_vars['heirloom_hash']) ? sanitize_text_field($query_vars['heirloom_hash']) : null;
    }
    
    // Detect trash mode
    $is_trash_mode = (!empty($view_param) && $view_param === 'trash');
    
    $is_public_access = (!empty($view_param) && $view_param === 'pa' && 
                         !empty($hash_param));
    
    // If no query string detected, check if transient was set by inject_gallery_on_gallery_page()
    if (!$is_public_access) {
      $page_id = get_the_ID();
      $share_data_check = get_transient('heirgapr_public_share_data_' . $page_id);
      if ($share_data_check) {
        $is_public_access = true;
        $share_data = $share_data_check; // CRITICAL: Assign transient to share_data so rest of code can use it
      }
    }
    
    // IMPORTANT: Only treat as public access if user is NOT logged in
    // Logged-in users always see normal edit mode, even when accessing via share URL
    $is_public_access = (!empty($view_param) && $view_param === 'pa' && 
                         !empty($hash_param) && !is_user_logged_in());
    
    HEIRGAPR_Logger::log('[heirgapr Gallery] Public access check: view=' . ($view_param ?? 'NULL') . ', hash=' . (substr($hash_param ?? '', 0, 8) . '...') . ', is_logged_in=' . (is_user_logged_in() ? 'YES' : 'NO') . ', result=' . ($is_public_access ? 'TRUE' : 'FALSE'));
    
    // Initialize share variables
    $share_type = null;
    $share_target_id = null;
    $share_target_name = null;
    $share_data = null;
    
    // If this is a public share, get share details from transient or database
    if ($is_public_access) {
      $page_id = get_the_ID();
      
      // First try transient (set by inject_gallery_on_gallery_page)
      $share_data = get_transient('heirgapr_public_share_data_' . $page_id);
      
      // If no transient but we have hash param, look up share in database directly
      if (!$share_data && !empty($hash_param)) {
        global $wpdb;
        HEIRGAPR_Logger::log('[heirgapr Gallery] Looking up share by hash: ' . substr($hash_param, 0, 8) . '...');
        $share_record = $wpdb->get_row($wpdb->prepare(
          "SELECT * FROM {$wpdb->prefix}heirloom_shares WHERE share_hash = %s AND is_active = 1",
          $hash_param
        ));
        
        if ($share_record) {
          HEIRGAPR_Logger::log('[heirgapr Gallery] Share found! Type: ' . $share_record->type . ', Target: ' . $share_record->target_id);
          $share_data = [
            'hash' => $hash_param,
            'type' => $share_record->type,
            'target_id' => $share_record->target_id,
            'id' => $share_record->id
          ];
        } else {
          HEIRGAPR_Logger::log('[heirgapr Gallery] NO SHARE FOUND for hash: ' . $hash_param);
        }
      }
      
      if ($share_data) {
        $share_type = $share_data['type'];
        $share_target_id = $share_data['target_id'];
        HEIRGAPR_Logger::log('[heirgapr Gallery] Share data assigned - Type: ' . $share_type . ', Target: ' . $share_target_id);
        
        // Fetch the target name (album or person name) based on share type
        if ($share_type === 'album' && $share_target_id > 0) {
          $album_post = get_post($share_target_id);
          if ($album_post && $album_post->post_type === 'heirloom_album') {
            $share_target_name = $album_post->post_title;
          }
        } elseif ($share_type === 'person' && $share_target_id > 0) {
          $person_post = get_post($share_target_id);
          if ($person_post && $person_post->post_type === 'heirloom_person') {
            $share_target_name = $person_post->post_title;
          }
        }
      }
    }
    
    
    // If this is a public share, check if it's a single image (type='image')
    // For single image shares, we need to look up the share record by hash
    if ($is_public_access && $share_type === 'image') {
      // Try to get hash from query string first, or from transient
      $single_image_hash = $hash_param;
      if (empty($single_image_hash) && !empty($share_data)) {
        // If hash not in query string, we can look it up from transient
        $single_image_hash = $share_data['hash'] ?? null;
      }
      
      if (!empty($single_image_hash)) {
        global $wpdb;
        $share = $wpdb->get_row($wpdb->prepare(
          "SELECT * FROM {$wpdb->prefix}heirloom_shares WHERE share_hash = %s AND is_active = 1",
          $single_image_hash
        ));
        
        if ($share && $share->type === 'image') {
          
          // Check if sharing is paused globally
          if (get_option('HEIRGAPR_Shares_paused', false)) {
            return '<div class="heirgapr-placeholder-message">' . esc_html__('Sharing is currently paused', 'heirloom-gallery') . '</div>';
          }
          
          // Validate share is not expired
          if (empty($share->expires_at) || strtotime($share->expires_at) > time()) {
            // Store the shared image ID for the auto-open marker
            // Continue with normal gallery rendering below (don't return early)
            $shared_image_id = $share->target_id;
          } else {
            return '<div class="heirgapr-placeholder-message">' . esc_html__('This share has expired', 'heirloom-gallery') . '</div>';
          }
        }
      }
    }
    
    // Default to private unless explicitly set to public
    $visibility = get_option('HEIRGAPR_Gallery_visibility', 'private');
    
    if ($visibility !== 'public' && !is_user_logged_in() && !$is_public_access) {
      // Show login prompt instead of gallery
      return HEIRGAPR_Core::render_access_denied_prompt(
        __('This gallery is private', 'heirloom-gallery'),
        __('Please log in to view the gallery', 'heirloom-gallery')
      );
    }

    // Check if logged-in user is blocked from gallery access
    if (is_user_logged_in() && get_user_meta(get_current_user_id(), 'heirgapr_user_blocked_access', true)) {
      return HEIRGAPR_Core::render_access_denied_prompt(
        __('Gallery Access Restricted', 'heirloom-gallery'),
        __('Your access to the gallery has been restricted by the administrator.', 'heirloom-gallery'),
        'insufficient_permissions'
      );
    }

    // Build share-specific data and enqueue it as inline script
    $hash_for_js = $hash_param;
    if (empty($hash_for_js) && !empty($share_data)) {
      $hash_for_js = $share_data['hash'] ?? null;
    }
    
    // Build field metadata for public share display
    $visibility = get_option('heirloom_standard_fields_visibility', []);
    $order = get_option('heirloom_standard_fields_order', []);
    $field_metadata = [];
    foreach (HEIRGAPR_Core::get_standard_fields() as $field_key => $field_config) {
      if (!isset($visibility[$field_key])) {
        $visibility[$field_key] = $field_config['default_visible'] ?? false;
      }
      if (!isset($order[$field_key])) {
        $order[$field_key] = $field_config['order'] ?? 999;
      }
      if ($visibility[$field_key]) {
        $field_metadata[$field_key] = [
          'label' => $field_config['label'] ?? ucwords(str_replace('_', ' ', $field_key)),
          'order' => $order[$field_key],
          'visible' => true
        ];
      }
    }
    
    // Build custom field metadata
    $custom_metadata = [];
    if (get_option('heirgapr_custom_fields_addon_active', false)) {
      global $wpdb;
      $custom_fields_table = $wpdb->prefix . 'heirloom_custom_metadata_fields';
      $custom_fields = $wpdb->get_results("SELECT id, name, slug, type, position, position_order FROM $custom_fields_table ORDER BY position_order ASC");
      if (!empty($custom_fields)) {
        foreach ($custom_fields as $field) {
          $custom_metadata[$field->slug] = [
            'label' => $field->name,
            'type' => $field->type,
            'visible' => true,
            'position' => $field->position ?: 'below',
            'order' => (int)$field->position_order
          ];
        }
      }
    }
    
    // Enqueue share-specific inline script
    $share_data_script = "
      // Override HEIRLOOM_LIMITS with share-specific data
      window.HEIRLOOM_LIMITS.isPublicAccess = " . ($is_public_access ? 'true' : 'false') . ";
      window.HEIRLOOM_LIMITS.shareType = " . wp_json_encode($share_type) . ";
      window.HEIRLOOM_LIMITS.shareHash = " . wp_json_encode(!empty($hash_for_js) ? substr($hash_for_js, 0, 16) . '...' : null) . ";
      window.HEIRLOOM_LIMITS.shareHashFull = " . wp_json_encode($hash_for_js) . ";
      window.HEIRLOOM_LIMITS.shareTargetId = " . intval($share_target_id ?: 0) . ";
      window.HEIRLOOM_LIMITS.shareTargetName = " . wp_json_encode($share_target_name) . ";
      window.HEIRLOOM_LIMITS.shareId = " . intval($share_data['id'] ?? 0) . ";
      window.HEIRLOOM_PUBLIC_SHARE_FIELDS = " . wp_json_encode($field_metadata) . ";
      window.HEIRLOOM_PUBLIC_SHARE_CUSTOM_FIELDS = " . wp_json_encode($custom_metadata) . ";
    ";
    wp_add_inline_script('heirgapr-gallery', $share_data_script);
    
    ob_start(); ?>
      <div id="heirgapr-app" class="heirgapr-app heirloom-ui">
        <!-- Auto-open marker for shared images -->
        <?php if (!empty($shared_image_id)): ?>
        <div id="heirgapr-shared-image-auto-open" data-image-id="<?php echo intval($shared_image_id); ?>"></div>
        <?php endif; ?>
        
        <!-- Trash UI - Gated by admin setting 'Enable Image Recovery', available to all users -->
        <!-- Also requires can_manage_settings capability -->
        <?php if (get_option('heirgapr_enable_image_recovery', true) && HEIRGAPR_Auth::user_can('can_manage_settings')): ?>
        <!-- Always-visible bar with trash toggle and mode indicator -->
        <div class="heirgapr-trash-bar" id="heirgapr-trash-bar">
          <div class="spacer"></div>
          <button id="heirgapr-trash-toggle" type="button">
            <span id="heirgapr-deleted-count-text"><?php esc_html_e('Trash (0)', 'heirloom-gallery'); ?></span>
          </button>
        </div>

        <!-- Mode bar (appears when in trash) -->
        <div class="heirgapr-mode-bar heirgapr-hidden" id="heirgapr-mode-bar">
          <div class="heirgapr-mode-bar-text">
            <?php esc_html_e('🗑️ Viewing deleted images', 'heirloom-gallery'); ?>
          </div>
          <button id="heirgapr-mode-toggle-back" type="button" class="btn btn-sm btn-outline-secondary">
            <?php esc_html_e('📁 Back to Gallery', 'heirloom-gallery'); ?>
          </button>
        </div>
        <?php endif; ?>
        
        <!-- Filter Toolbar Title -->
        <div class="heirgapr-toolbar-title"><?php esc_html_e('Refine Results', 'heirloom-gallery'); ?></div>
        
        <div class="heirgapr-toolbar">
          <!-- Filter Row: Year, Collection, Album, People, Location, Caption -->
            <div id="heirgapr-filter-year" class="heirgapr-filter">
              <label><?php esc_html_e('Year', 'heirloom-gallery'); ?></label>
              <select id="heirgapr-year">
                <option value="all"><?php esc_html_e('All', 'heirloom-gallery'); ?></option>
                <option value="-1"><?php esc_html_e('Unknown', 'heirloom-gallery'); ?></option>
              </select>
            </div>

            <?php 
              $collection_count = (int) wp_count_posts('heirloom_collection')->publish;
              if ($collection_count > 0): 
            ?>
            <div id="heirgapr-filter-collection" class="heirgapr-filter">
              <label><?php esc_html_e('Collection', 'heirloom-gallery'); ?></label>
              <select id="heirgapr-collection"><option value="all"><?php esc_html_e('All', 'heirloom-gallery'); ?></option></select>
            </div>
            <?php endif; ?>

            <?php if ($field_visibility['albums'] ?? true): ?>
            <div id="heirgapr-filter-album" class="heirgapr-filter">
              <label><?php esc_html_e('Album', 'heirloom-gallery'); ?></label>
              <select id="heirgapr-album"><option value="all"><?php esc_html_e('All', 'heirloom-gallery'); ?></option></select>
            </div>
            <?php endif; ?>

            <?php if ($field_visibility['people'] ?? true): ?>
            <div id="heirgapr-filter-people" class="heirgapr-filter">
              <label><?php esc_html_e('People', 'heirloom-gallery'); ?></label>
              <select id="heirgapr-person"><option value="all"><?php esc_html_e('All', 'heirloom-gallery'); ?></option></select>
            </div>
            <?php endif; ?>

            <?php if ($field_visibility['location'] ?? true): ?>
            <div id="heirgapr-filter-location" class="heirgapr-filter">
              <label><?php esc_html_e('Location contains', 'heirloom-gallery'); ?></label>
              <input id="heirgapr-loc" type="text" placeholder="<?php esc_attr_e('e.g. Toronto', 'heirloom-gallery'); ?>" />
            </div>
            <?php endif; ?>

            <?php if ($field_visibility['caption'] ?? true): ?>
            <div id="heirgapr-filter-caption" class="heirgapr-filter">
              <label><?php esc_html_e('Caption contains', 'heirloom-gallery'); ?></label>
              <input id="heirgapr-caption-filter" type="text" placeholder="<?php esc_attr_e('e.g. Family trip', 'heirloom-gallery'); ?>" />
            </div>
            <?php endif; ?>
        </div>

        <!-- Filter Breadcrumbs -->
        <div id="heirgapr-filter-breadcrumbs" class="heirgapr-filter-breadcrumbs">
          <div id="heirgapr-breadcrumb-pills" class="heirgapr-breadcrumb-pills"></div>
          <button id="heirgapr-clear-all" type="button" class="btn btn-sm btn-outline-secondary"><?php esc_html_e('Clear all', 'heirloom-gallery'); ?></button>
        </div>

        <!-- Context Heading (for album/person shares) -->
        <div id="heirgapr-context-heading" class="heirgapr-context-heading heirgapr-hidden">
          <h2 id="heirgapr-context-title" class="heirgapr-context-title"></h2>
        </div>

        <!-- Results Section -->
        <div class="heirgapr-results">
          <div class="heirgapr-results-left">
            <div class="heirgapr-counter-display">
              <span id="heirgapr-image-counter" class="heirgapr-image-counter"><?php esc_html_e('No images found. Update your search filters and try again.', 'heirloom-gallery'); ?></span>
            <!-- Bulk selection controls (hidden for free tier) -->
            <div id="heirgapr-bulk-selection-controls" class="heirgapr-bulk-selection-controls">
              <button id="heirgapr-select-all-visible-top" class="heirgapr-select-all-btn" title="<?php esc_attr_e('Select all visible images', 'heirloom-gallery'); ?>"><?php esc_html_e('Select All Visible', 'heirloom-gallery'); ?></button>
              <span id="heirgapr-selection-badge" class="heirgapr-selection-badge"></span>
              <button id="heirgapr-clear-selection-top" class="heirgapr-clear-selection-btn" title="<?php esc_attr_e('Deselect all images', 'heirloom-gallery'); ?>"><?php esc_html_e('Deselect All', 'heirloom-gallery'); ?></button>
            </div>
            </div>
          </div>
          <div class="heirgapr-results-right">
            <select id="heirgapr-sort-by" class="heirgapr-sort-dropdown" title="<?php esc_attr_e('Sort by', 'heirloom-gallery'); ?>">
              <option value="post_date_desc"><?php esc_html_e('Upload Date — Newest', 'heirloom-gallery'); ?></option>
              <option value="post_date_asc"><?php esc_html_e('Upload Date — Oldest', 'heirloom-gallery'); ?></option>
              <option value="photo_date_desc"><?php esc_html_e('Photo Date — Newest', 'heirloom-gallery'); ?></option>
              <option value="photo_date_asc"><?php esc_html_e('Photo Date — Oldest', 'heirloom-gallery'); ?></option>
              <option value="views_desc"><?php esc_html_e('Most Viewed', 'heirloom-gallery'); ?></option>
            </select>
            <div class="heirgapr-size-control">
              <span class="heirgapr-size-icon heirgapr-size-icon-small" title="Smaller thumbnails"></span>
              <input id="heirgapr-grid-size" type="range" min="100" max="300" value="170" step="10" class="heirgapr-grid-size-input" />
              <span class="heirgapr-size-icon heirgapr-size-icon-large" title="Larger thumbnails"></span>
            </div>
          </div>
        </div>

        <div id="heirgapr-show-screen-mode" class="heirgapr-show-screen-mode"><?php esc_html_e('Small Image Mode', 'heirloom-gallery'); ?></div>

        <div id="heirgapr-grid" class="heirgapr-grid"></div>

        <div class="heirgapr-pager">
          <button id="heirgapr-more" type="button" class="btn btn-primary"><?php esc_html_e('Load more', 'heirloom-gallery'); ?></button>
        </div>

        <div id="heirgapr-modal" class="heirgapr-modal" aria-hidden="true">
          <div class="heirgapr-modal-backdrop"></div>
          <div class="heirgapr-modal-card" role="dialog" aria-modal="true">
            <button class="heirgapr-modal-nav heirgapr-modal-nav-prev" id="heirgapr-nav-prev" type="button">‹</button>
            <button class="heirgapr-modal-nav heirgapr-modal-nav-next" id="heirgapr-nav-next" type="button">›</button>
            <div class="heirgapr-modal-body">
              <div class="heirgapr-modal-image">
                <div id="heirgapr-modal-loader" class="heirgapr-modal-loader"></div>
                <img id="heirgapr-modal-img" alt="" />
              </div>
              <form id="heirgapr-modal-meta" class="heirgapr-modal-meta">
                <div id="heirgapr-modal-meta-loader" class="heirgapr-modal-meta-loader"></div>
<!-- Field Sections: Populated by JavaScript from heirgapr_get_modal_data endpoint -->
                <div id="heirgapr-section-above" class="heirgapr-section-above"></div>
                <div id="heirgapr-section-standard" class="heirgapr-section-standard"></div>
                <div id="heirgapr-section-below" class="heirgapr-section-below"></div>
                <div id="heirgapr-status" class="heirgapr-status"></div>

                <div class="heirgapr-actions">
                  <?php if ($is_trash_mode): ?>
                    <!-- Trash Mode: Restore & Permanent Delete buttons -->
                    <div class="heirgapr-actions-group">
                      <button type="button" class="btn btn-primary btn-sm heirgapr-trash-restore" id="heirgapr-trash-restore"><?php esc_html_e('Restore', 'heirloom-gallery'); ?></button>
                      <button type="button" class="btn btn-danger btn-sm heirgapr-trash-delete" id="heirgapr-trash-delete"><?php esc_html_e('Permanently Delete', 'heirloom-gallery'); ?></button>
                    </div>
                  <?php else: ?>
                    <!-- Normal/Edit Mode: Primary actions -->
                    <div class="heirgapr-actions-group heirgapr-actions-primary">
                      <button type="button" class="btn btn-primary heirgapr-save" id="heirgapr-save"><?php esc_html_e('Save', 'heirloom-gallery'); ?></button>
                      <button type="button" class="btn btn-danger heirgapr-delete" id="heirgapr-delete"><?php esc_html_e('Delete', 'heirloom-gallery'); ?></button>
                    </div>
                    <!-- Secondary actions -->
                    <div class="heirgapr-actions-group heirgapr-actions-secondary">
                      <a id="heirgapr-download" class="btn btn-outline-secondary btn-sm heirgapr-download" href="#" title="<?php esc_attr_e('Download full-size image', 'heirloom-gallery'); ?>">
                        <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                          <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path>
                          <polyline points="7 10 12 15 17 10"></polyline>
                          <line x1="12" y1="15" x2="12" y2="3"></line>
                        </svg>
                      </a>
                      <?php if (HEIRGAPR_Auth::user_can('can_share') && !get_option('HEIRGAPR_Shares_paused', false)): ?>
                      <button type="button" class="btn btn-outline-secondary btn-sm heirgapr-share" id="heirgapr-share" title="<?php esc_attr_e('Share this image', 'heirloom-gallery'); ?>">
                        <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                          <circle cx="18" cy="5" r="3"></circle>
                          <circle cx="6" cy="12" r="3"></circle>
                          <circle cx="18" cy="19" r="3"></circle>
                          <line x1="8.59" y1="13.51" x2="15.42" y2="17.49"></line>
                          <line x1="15.41" y1="6.51" x2="8.59" y2="10.49"></line>
                        </svg>
                      </button>
                      <?php endif; ?>
                      <button type="button" class="btn btn-outline-secondary btn-sm heirgapr-rotate" id="heirgapr-rotate" title="Rotate counter-clockwise">
                        <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                          <polyline points="1 4 1 10 7 10"></polyline>
                          <path d="M3.51 15a9 9 0 1 0 2.13-9.36L1 10"></path>
                        </svg>
                      </button>
                    </div>
                  <?php endif; ?>
                </div>
              </form>
            </div>
            <button class="heirgapr-modal-close" id="heirgapr-close" type="button">×</button>
          </div>
        </div>

        <!-- Toast Container for Notifications -->
        <div id="heirgapr-toast-container" aria-live="polite" aria-atomic="true" class="heirgapr-toast-container"></div>

      </div>
    <?php return ob_get_clean();
  }

}
