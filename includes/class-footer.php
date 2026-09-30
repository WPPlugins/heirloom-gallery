<?php
/**
 * Heirloom Gallery Footer (HEIRGAPR_Footer)
 * 
 * Handles rendering of the gallery footer navigation bar with links and branding
 * 
 * @package Heirloom_Gallery
 */

if (!defined('ABSPATH')) exit;

class HEIRGAPR_Footer {

  /**
   * Initialize footer rendering
   */
  public static function init() {
    // Register AJAX handler
    add_action('wp_ajax_heirgapr_get_footer', [__CLASS__, 'ajax_get_footer']);
    add_action('wp_ajax_nopriv_heirgapr_get_footer', [__CLASS__, 'ajax_get_footer']);
  }

  /**
   * AJAX: Get footer HTML
   * 
   * Returns the footer HTML to be injected into the gallery page
   * Public endpoint - accessible to all users (logged in, share URL, public galleries)
   */
  public static function ajax_get_footer() {
    $verify = HEIRGAPR_Auth::verify_ajax_request('heirgapr_get_footer');
    if (!$verify['allowed']) {
      wp_send_json_error(['message' => $verify['error']], 403);
    }
    
    $footer_html = self::get_footer_html();
    
    wp_send_json_success([
      'html' => $footer_html,
    ]);
  }

  /**
   * Get footer HTML for gallery display
   * Called from gallery.js or gallery initialization
   */
  public static function get_footer_html() {
    // Check if footer display is enabled
    $show_footer = get_option(HEIRGAPR_Core::OPT_SHOW_GALLERY_FOOTER, true);
    
    // All users get footer display enabled
    if (!$show_footer) {
      return '';
    }

    // Show Heirloom credit
    $show_credit = get_option(HEIRGAPR_Core::OPT_SHOW_HEIRLOOM_CREDIT, true);
    // All users get credit link

    // Check gallery visibility
    $gallery_visibility = get_option('HEIRGAPR_Gallery_visibility', 'private');
    $is_gallery_public = $gallery_visibility === 'public';

    $links = [];

    // LOGGED-IN USER: Show Gallery Manager and conditionally show Upgrade link
    if (is_user_logged_in() && current_user_can('read')) {
      $manager_page_id = get_option('HEIRGAPR_Gallery_dashboard_page_id', 0);
      $manager_url = $manager_page_id ? get_permalink((int)$manager_page_id) : false;

      if ($manager_url) {
        $user_id = get_current_user_id();
        
        // Show manager link if user has access to Gallery Manager
        if (HEIRGAPR_Auth::user_can_access_gallery_manager($user_id)) {
          $links[] = [
            'url' => $manager_url,
            'label' => 'Gallery Manager',
            'type' => 'link'
          ];
        }
      }
    }
    // PUBLIC GALLERY + LOGGED OUT: Show Gallery Manager link as login CTA
    else if ($is_gallery_public && !is_user_logged_in()) {
      $manager_page_id = get_option('HEIRGAPR_Gallery_dashboard_page_id', 0);
      $manager_url = $manager_page_id ? get_permalink((int)$manager_page_id) : false;

      if ($manager_url) {
        $links[] = [
          'url' => $manager_url,
          'label' => 'Gallery Manager',
          'type' => 'link'
        ];
      }
    }

    return self::get_footer_html_markup($links, $show_credit, is_user_logged_in() ? 'logged-in' : 'guest');
  }


  /**
   * Get footer HTML markup as string
   * 
   * @param array $links Array of link definitions
   * @param bool $show_credit Whether to show Heirloom credit
   * @param string $user_type 'logged-in' or 'guest'
   */
  private static function get_footer_html_markup($links, $show_credit, $user_type = 'guest') {
    $html = '<footer id="heirgapr-footer-bar" class="heirgapr-footer-bar">';
    $html .= '<div class="heirgapr-footer-container">';
    
    // Navigation links row (only render if there are links)
    if (!empty($links)) {
      $html .= '<div class="heirgapr-footer-nav">';
      foreach ($links as $index => $link) {
        $link_class = isset($link['class']) ? ' ' . $link['class'] : '';
        
        if ($link['type'] === 'modal') {
          // Modal trigger link (for Request Access, etc.)
          $html .= '<a href="#" data-modal-trigger="request-access" class="heirgapr-footer-link heirgapr-footer-modal-trigger' . $link_class . '" onclick="return false;">' . esc_html($link['label']) . '</a>';
        } else {
          // Regular link
          $html .= '<a href="' . esc_url($link['url']) . '" class="heirgapr-footer-link' . $link_class . '">' . esc_html($link['label']) . '</a>';
        }
        // Add separator between links (but not after the last one)
        if ($index < count($links) - 1) {
          $html .= '<span class="heirgapr-footer-separator">|</span>';
        }
      }
      $html .= '</div>';
    }
    
    // Credit link (on separate row if enabled)
    if ($show_credit) {
      $html .= '<div class="heirgapr-footer-credit">';
      $html .= '<a href="https://wpheirloom.com" target="_blank" rel="noopener noreferrer" class="heirgapr-footer-credit-link">Built with Heirloom Gallery</a>';
      $html .= '</div>';
    }
    
    $html .= '</div>';
    $html .= '</footer>';
    
    return $html;
  }
}

// Initialize on plugins_loaded
add_action('plugins_loaded', ['HEIRGAPR_Footer', 'init']);
