<?php
/**
 * Heirloom - Family Photo Archive
 * Uninstall Hook
 *
 * Handles complete plugin cleanup when deleted from WordPress
 */

// Exit if uninstall.php is directly accessed
if (!defined('WP_UNINSTALL_PLUGIN')) {
  exit;
}

global $wpdb;

// Temporarily disable foreign key checks to allow table deletion
$wpdb->query("SET FOREIGN_KEY_CHECKS = 0");

// === DELETE CUSTOM TABLES ===
$tables_to_delete = [
  'heirloom_custom_metadata_fields',
  'heirloom_custom_metadata_options',
  'heirloom_image_analytics',
  'heirloom_album_analytics',
  'heirloom_user_analytics',
  'heirloom_image_views',
  'heirloom_access_requests',
  'heirgapr_access_requests', // Legacy table name
  'heirloom_image_likes', // Legacy table (engagement addon creates heirloom_likes)
  'heirloom_image_comments', // Legacy table (engagement addon creates heirloom_comments)
];

foreach ($tables_to_delete as $table_name) {
  $full_table_name = $wpdb->prefix . $table_name;
  $wpdb->query("DROP TABLE IF EXISTS `$full_table_name`");
}

// Re-enable foreign key checks
$wpdb->query("SET FOREIGN_KEY_CHECKS = 1");

// === DELETE OPTIONS ===
$options_to_delete = [
  'heirgapr_enable_full_dates',
  'heirgapr_exif_auto_populate',
  'heirgapr_enable_image_recovery',
  'heirgapr_approval_workflow_enabled',
  'heirgapr_audit_log_enabled',
  'heirgapr_enable_sharing',
  'heirgapr_enable_likes',
  'heirgapr_enable_comments',
  'heirgapr_max_file_size',
  'heirgapr_images_per_load',
  'heirgapr_analytics_items_per_load',
  'HEIRGAPR_Gallery_visibility',
  'HEIRGAPR_Share_expiration_days',
  'heirgapr_empty_field_display',
  'heirgapr_field_hint_layout',
  'heirgapr_show_breadcrumbs',
  'heirgapr_show_gallery_filters',
  'heirgapr_show_gallery_footer',
  'heirgapr_show_heirloom_credit',
  'heirgapr_gallery_sort_order',
  'heirgapr_redirect_users_on_login',
  'HEIRGAPR_Gallery_slider_position',
  'heirgapr_setup_wizard_config',
  'heirloom_setup_wizard_completed',
];

foreach ($options_to_delete as $option_name) {
  delete_option($option_name);
}

// === DELETE TRANSIENTS ===
// Delete all transients that start with our plugin prefix
global $wpdb;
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

// Delete specific known transients
delete_transient('heirgapr_setup_wizard_needed');
delete_transient('heirgapr_wizard_redirect');

// Delete dynamic public share transients (heirgapr_public_share_data_{page_id})
$wpdb->query(
  "DELETE FROM `{$wpdb->options}` 
   WHERE `option_name` LIKE '_transient_heirgapr_public_share_data_%'"
);
$wpdb->query(
  "DELETE FROM `{$wpdb->options}` 
   WHERE `option_name` LIKE '_transient_timeout_heirgapr_public_share_data_%'"
);

// === DELETE USER META ===
// Delete wizard dismissal meta for all users
$wpdb->query(
  "DELETE FROM `{$wpdb->usermeta}` 
   WHERE `meta_key` = 'heirgapr_wizard_dismissed'"
);

// === DELETE POST META ===
// Delete all post meta related to image attachments
$meta_keys_to_delete = [
  'heirgapr_year',
  'heirgapr_location',
  'heirgapr_caption',
  'heirgapr_certainty',
  'heirgapr_is_deleted',
  'heirgapr_priv_orig_path',
  'heirgapr_sha1',
  'heirgapr_rotation',
  'heirgapr_camera_info',
  'heirgapr_exif_date',
  'heirgapr_user_date',
  'heirgapr_last_modified_by',
];

foreach ($meta_keys_to_delete as $meta_key) {
  delete_post_meta_by_key($meta_key);
}

// Delete custom metadata post meta (heirloom_custom_* keys)
$wpdb->query(
  "DELETE FROM `{$wpdb->postmeta}` 
   WHERE `meta_key` LIKE 'heirloom_custom_%'"
);

// === DELETE UPLOADED FILES ===
// Get the uploads directory
$upload_dir = wp_upload_dir();
$heirloom_dir = $upload_dir['basedir'] . '/heirloom';

// Recursively delete heirloom uploads if it exists
if (is_dir($heirloom_dir)) {
  self::delete_directory_recursive($heirloom_dir);
}

/**
 * Recursively delete a directory and all its contents
 * 
 * @param string $dir Directory path to delete
 * @return bool True if successful
 */
function delete_directory_recursive($dir) {
  if (!is_dir($dir)) {
    return false;
  }

  $files = array_diff(scandir($dir), ['.', '..']);
  
  foreach ($files as $file) {
    $path = $dir . DIRECTORY_SEPARATOR . $file;
    
    if (is_dir($path)) {
      delete_directory_recursive($path);
    } else {
      // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Plugin uninstallation requires direct file deletion
      wp_delete_file($path);
    }
  }
  
  // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Complete directory removal during uninstall requires native rmdir after content deletion
  return @rmdir($dir);
}

// NOTE: We intentionally do NOT strip shortcodes from pages
// Pages are user content and should survive plugin deletion
// If user reactivates the plugin, those pages will be reused
?>
