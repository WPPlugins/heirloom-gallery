<?php
/**
 * HEIRGAPR_Analytics - Handles view tracking and analytics data
 * 
 * Handles:
 * - Logging view events
 * - Calculating analytics (engagement score, time-decay metrics, trending)
 * - Providing analytics data for dashboard
 * 
 * NOTE: Cron job is Pro-gated at registration level in HEIRGAPR_Core::init()
 */

if (!defined('ABSPATH')) exit;

class HEIRGAPR_Analytics {

  /**
   * Initialize analytics - register hooks (call on every page load)
   */
  public static function init() {
    self::register_hooks();
  }

  /**
   * Check if engagement tables (likes, comments) exist
   * Returns true only if both tables are present (requires engagement add-on)
   */
  private static function has_engagement_tables() {
    global $wpdb;
    
    $likes_table = $wpdb->prefix . 'heirloom_likes';
    $comments_table = $wpdb->prefix . 'heirloom_comments';
    
    $likes_exists = $wpdb->get_var("SHOW TABLES LIKE '$likes_table'") === $likes_table;
    $comments_exists = $wpdb->get_var("SHOW TABLES LIKE '$comments_table'") === $comments_table;
    
    return $likes_exists && $comments_exists;
  }

  
  /**
   * Ensure analytics table has all required columns
   * Call during plugin init or update
   */
  public static function ensure_analytics_columns() {
    global $wpdb;
    
    try {
      $table_name = $wpdb->prefix . 'heirloom_image_analytics';
      $columns = $wpdb->get_col("DESC $table_name", 0);
      
      $required_columns = [
        // Timestamp columns
        'created_at' => "ALTER TABLE $table_name ADD COLUMN created_at datetime DEFAULT CURRENT_TIMESTAMP AFTER id",
        'updated_at' => "ALTER TABLE $table_name ADD COLUMN updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP AFTER created_at",
        // Views time-window columns
        'views_today' => "ALTER TABLE $table_name ADD COLUMN views_today INT DEFAULT 0 AFTER view_count",
        'views_this_week' => "ALTER TABLE $table_name ADD COLUMN views_this_week INT DEFAULT 0 AFTER views_today",
        'views_this_month' => "ALTER TABLE $table_name ADD COLUMN views_this_month INT DEFAULT 0 AFTER views_this_week",
        'views_this_year' => "ALTER TABLE $table_name ADD COLUMN views_this_year INT DEFAULT 0 AFTER views_this_month",
        // Likes time-window columns
        'likes_today' => "ALTER TABLE $table_name ADD COLUMN likes_today INT DEFAULT 0 AFTER like_count",
        'likes_this_week' => "ALTER TABLE $table_name ADD COLUMN likes_this_week INT DEFAULT 0 AFTER likes_today",
        'likes_this_month' => "ALTER TABLE $table_name ADD COLUMN likes_this_month INT DEFAULT 0 AFTER likes_this_week",
        'likes_this_year' => "ALTER TABLE $table_name ADD COLUMN likes_this_year INT DEFAULT 0 AFTER likes_this_month",
        // Comments time-window columns
        'comments_today' => "ALTER TABLE $table_name ADD COLUMN comments_today INT DEFAULT 0 AFTER comment_count",
        'comments_this_week' => "ALTER TABLE $table_name ADD COLUMN comments_this_week INT DEFAULT 0 AFTER comments_today",
        'comments_this_month' => "ALTER TABLE $table_name ADD COLUMN comments_this_month INT DEFAULT 0 AFTER comments_this_week",
        'comments_this_year' => "ALTER TABLE $table_name ADD COLUMN comments_this_year INT DEFAULT 0 AFTER comments_this_month",
      ];
      
      foreach ($required_columns as $col_name => $sql) {
        if (!in_array($col_name, $columns)) {
          // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Schema alteration columns are predefined, not user-controlled
          $wpdb->query($sql);
          if ($wpdb->last_error) {
            HEIRGAPR_Logger::warning('[HEIRGAPR_Analytics::ensure_album_analytics_columns] Failed to add column ' . $col_name . ': ' . $wpdb->last_error);
          }
        }
      }
    } catch (Exception $e) {
      HEIRGAPR_Logger::error('[HEIRGAPR_Analytics::ensure_album_analytics_columns] Exception: ' . $e->getMessage());
    }
  }
  
  /**
   * Initialize album analytics rows for all albums with images
   * Called during plugin init/update
   * NOTE: Albums are now CPT posts with post_type='heirloom_album'
   */
  public static function ensure_album_analytics() {
    global $wpdb;
    
    $albums_table = $wpdb->prefix . 'heirloom_album_analytics';
    
    // Get all albums (heirloom_album CPT)
    $albums = $wpdb->get_col(
      "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'heirloom_album' AND post_status = 'publish'"
    );
    
    if (empty($albums)) {
      return;
    }
    
    $inserted_count = 0;
    $skipped_count = 0;
    
    foreach ($albums as $album_id) {
      $album_id = (int)$album_id;
      
      // Check if album analytics row exists for this album
      $exists = $wpdb->get_var(
        $wpdb->prepare("SELECT id FROM $albums_table WHERE album_id = %d", $album_id)
      );
      
      if ($exists) {
        $skipped_count++;
      } else {
        $result = $wpdb->insert(
          $albums_table,
          [
            'album_id' => $album_id,
            'created_at' => current_time('mysql', true),
          ],
          ['%d', '%s']
        );
        
        if ($result) {
          $inserted_count++;
        } else {
        }
      }
    }
    
  }
  
  /**
   * Ensure album analytics table has all required columns
   * Call during plugin init or update
   */
  public static function ensure_album_analytics_columns() {
    global $wpdb;
    
    try {
      $table_name = $wpdb->prefix . 'heirloom_album_analytics';
      $columns = $wpdb->get_col("DESC $table_name", 0);
      
      $required_columns = [
        // Timestamp columns
        'created_at' => "ALTER TABLE $table_name ADD COLUMN created_at datetime DEFAULT CURRENT_TIMESTAMP AFTER id",
        'updated_at' => "ALTER TABLE $table_name ADD COLUMN updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP AFTER created_at",
        // Views time-window columns
        'views_today' => "ALTER TABLE $table_name ADD COLUMN views_today INT DEFAULT 0 AFTER view_count",
        'views_this_week' => "ALTER TABLE $table_name ADD COLUMN views_this_week INT DEFAULT 0 AFTER views_today",
        'views_this_month' => "ALTER TABLE $table_name ADD COLUMN views_this_month INT DEFAULT 0 AFTER views_this_week",
        'views_this_year' => "ALTER TABLE $table_name ADD COLUMN views_this_year INT DEFAULT 0 AFTER views_this_month",
        // Likes time-window columns
        'likes_today' => "ALTER TABLE $table_name ADD COLUMN likes_today INT DEFAULT 0 AFTER like_count",
        'likes_this_week' => "ALTER TABLE $table_name ADD COLUMN likes_this_week INT DEFAULT 0 AFTER likes_today",
        'likes_this_month' => "ALTER TABLE $table_name ADD COLUMN likes_this_month INT DEFAULT 0 AFTER likes_this_week",
        'likes_this_year' => "ALTER TABLE $table_name ADD COLUMN likes_this_year INT DEFAULT 0 AFTER likes_this_month",
        // Comments time-window columns
        'comments_today' => "ALTER TABLE $table_name ADD COLUMN comments_today INT DEFAULT 0 AFTER comment_count",
        'comments_this_week' => "ALTER TABLE $table_name ADD COLUMN comments_this_week INT DEFAULT 0 AFTER comments_today",
        'comments_this_month' => "ALTER TABLE $table_name ADD COLUMN comments_this_month INT DEFAULT 0 AFTER comments_this_week",
        'comments_this_year' => "ALTER TABLE $table_name ADD COLUMN comments_this_year INT DEFAULT 0 AFTER comments_this_month",
      ];
      
      foreach ($required_columns as $col_name => $sql) {
        if (!in_array($col_name, $columns)) {
          // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Schema column queries from predefined array
          $wpdb->query($sql);
          if ($wpdb->last_error) {
            HEIRGAPR_Logger::warning('[HEIRGAPR_Analytics::ensure_album_analytics_columns] Failed to add column ' . $col_name . ': ' . $wpdb->last_error);
          }
        }
      }
    } catch (Exception $e) {
      HEIRGAPR_Logger::error('[HEIRGAPR_Analytics::ensure_album_analytics_columns] Exception: ' . $e->getMessage());
    }
  }
  
  /**
   * Clean up album analytics when an album (CPT) is deleted
   * Hooked to: delete_post or before_delete_post for heirloom_album
   */
  public static function on_album_deleted($post_id) {
    // Verify this is an album CPT
    $post = get_post($post_id);
    if (!$post || $post->post_type !== 'heirloom_album') {
      return;
    }
    
    global $wpdb;
    
    $wpdb->delete(
      $wpdb->prefix . 'heirloom_album_analytics',
      ['album_id' => (int)$post_id],
      ['%d']
    );
  }
  
  /**
   * Register hooks
   * Called during plugin initialization
   */
  public static function register_hooks() {
    // Hook to CPT deletion instead of taxonomy deletion
    add_action('delete_post', [__CLASS__, 'on_album_deleted'], 10, 1);
    // Populate album analytics after initialization
    add_action('init', [__CLASS__, 'populate_album_analytics'], 20);
  }

  /**
   * Populate album analytics after initialization
   * Hooked to: init (priority 20)
   */
  public static function populate_album_analytics() {
    global $wpdb;
    
    // Get all albums (heirloom_album CPT)
    $albums = $wpdb->get_col(
      "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'heirloom_album' AND post_status = 'publish'"
    );
    
    if (empty($albums)) {
      return;
    }
    
    self::ensure_album_analytics();
    
    // Check if we need to refresh metrics (if table has rows but all zeros, calculate them)
    $album_analytics_table = $wpdb->prefix . 'heirloom_album_analytics';
    $total_rows = (int)$wpdb->get_var("SELECT COUNT(*) FROM {$album_analytics_table}");
    $rows_with_metrics = (int)$wpdb->get_var("SELECT COUNT(*) FROM {$album_analytics_table} WHERE view_count > 0 OR like_count > 0 OR comment_count > 0");
    
    if ($total_rows > 0 && $rows_with_metrics == 0) {
      // Table has rows but no metrics yet - refresh to calculate them
      self::refresh_all_analytics();
    }
  }



  /**
   * Ensure user analytics table has all required columns
   * Call during plugin init or update
   */
  public static function ensure_user_analytics_columns() {
    global $wpdb;
    
    try {
      $table_name = $wpdb->prefix . 'heirloom_user_analytics';
      $columns = $wpdb->get_col("DESC $table_name", 0);
      
      $required_columns = [
        // Timestamp columns
        'created_at' => "ALTER TABLE $table_name ADD COLUMN created_at datetime DEFAULT CURRENT_TIMESTAMP AFTER id",
        'updated_at' => "ALTER TABLE $table_name ADD COLUMN updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP AFTER created_at",
        // Views time-window columns
        'views_today' => "ALTER TABLE $table_name ADD COLUMN views_today INT DEFAULT 0 AFTER view_count",
        'views_this_week' => "ALTER TABLE $table_name ADD COLUMN views_this_week INT DEFAULT 0 AFTER views_today",
        'views_this_month' => "ALTER TABLE $table_name ADD COLUMN views_this_month INT DEFAULT 0 AFTER views_this_week",
        'views_this_year' => "ALTER TABLE $table_name ADD COLUMN views_this_year INT DEFAULT 0 AFTER views_this_month",
        // Likes time-window columns
        'likes_today' => "ALTER TABLE $table_name ADD COLUMN likes_today INT DEFAULT 0 AFTER like_count",
        'likes_this_week' => "ALTER TABLE $table_name ADD COLUMN likes_this_week INT DEFAULT 0 AFTER likes_today",
        'likes_this_month' => "ALTER TABLE $table_name ADD COLUMN likes_this_month INT DEFAULT 0 AFTER likes_this_week",
        'likes_this_year' => "ALTER TABLE $table_name ADD COLUMN likes_this_year INT DEFAULT 0 AFTER likes_this_month",
        // Comments time-window columns
        'comments_today' => "ALTER TABLE $table_name ADD COLUMN comments_today INT DEFAULT 0 AFTER comment_count",
        'comments_this_week' => "ALTER TABLE $table_name ADD COLUMN comments_this_week INT DEFAULT 0 AFTER comments_today",
        'comments_this_month' => "ALTER TABLE $table_name ADD COLUMN comments_this_month INT DEFAULT 0 AFTER comments_this_week",
        'comments_this_year' => "ALTER TABLE $table_name ADD COLUMN comments_this_year INT DEFAULT 0 AFTER comments_this_month",
      ];
      
      foreach ($required_columns as $col_name => $sql) {
        if (!in_array($col_name, $columns)) {
          // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Query built from predefined column definitions
          $wpdb->query($sql);
          if ($wpdb->last_error) {
            HEIRGAPR_Logger::warning('[HEIRGAPR_Analytics::ensure_user_analytics_columns] Failed to add column ' . $col_name . ': ' . $wpdb->last_error);
          }
        }
      }
    } catch (Exception $e) {
      HEIRGAPR_Logger::error('[HEIRGAPR_Analytics::ensure_user_analytics_columns] Exception: ' . $e->getMessage());
    }
  }
  
  public static function ensure_user_analytics() {
    global $wpdb;
    
    $user_analytics_table = $wpdb->prefix . 'heirloom_user_analytics';
    $likes_table = $wpdb->prefix . 'heirloom_likes';
    $comments_table = $wpdb->prefix . 'heirloom_comments';
    
    // Check if engagement tables exist (only created when add-on is installed)
    $likes_exists = $wpdb->get_var("SHOW TABLES LIKE '$likes_table'") === $likes_table;
    $comments_exists = $wpdb->get_var("SHOW TABLES LIKE '$comments_table'") === $comments_table;
    
    // Only query engagement tables if they exist
    if (!$likes_exists && !$comments_exists) {
      return; // No engagement data, nothing to sync
    }
    
    // Build UNION query only for tables that exist
    $queries = [];
    if ($likes_exists) {
      $queries[] = "SELECT DISTINCT user_id FROM $likes_table WHERE user_id IS NOT NULL";
    }
    if ($comments_exists) {
      $queries[] = "SELECT DISTINCT user_id FROM $comments_table WHERE user_id IS NOT NULL";
    }
    
    // Get all unique users who have liked or commented
    $sql = implode(" UNION ", $queries);
    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Query built from known table names, no user input
    $users = $wpdb->get_col($sql);
    
    if (empty($users)) {
      return; // No users to sync
    }
    
    foreach ($users as $user_id) {
      $user_id = (int)$user_id;
      
      // Check if user already has analytics row
      $exists = $wpdb->get_var(
        $wpdb->prepare("SELECT id FROM $user_analytics_table WHERE user_id = %d", $user_id)
      );
      
      if (!$exists) {
        $wpdb->insert(
          $user_analytics_table,
          [
            'user_id' => $user_id,
            'created_at' => current_time('mysql', true),
          ],
          ['%d', '%s']
        );
      }
    }
    
  }
  
  /**
   * Track an image view
   * Called when image is accessed (authenticated user or share link viewer)
   */
  public static function track_view($image_id, $user_id = null, $viewer_type = 'user', $share_id = null) {
    global $wpdb;
    
    $image_id = (int)$image_id;
    $user_id = $user_id ? (int)$user_id : null;
    $share_id = $share_id ? (int)$share_id : null;
    
    if ($image_id < 1) {
      return false;
    }
    
    // Validate viewer_type
    if (!in_array($viewer_type, ['user', 'share_link'])) {
      $viewer_type = 'user';
    }
    
    // Insert view event
    $data = [
      'image_id' => $image_id,
      'user_id' => $user_id,
      'viewer_type' => $viewer_type,
      'share_id' => $share_id,
      'created_at' => current_time('mysql', true),
    ];
    
    $formats = ['%d', '%d', '%s', '%d', '%s'];
    
    
    $result = $wpdb->insert(
      $wpdb->prefix . 'heirloom_image_views',
      $data,
      $formats
    );
    
    if ($result === false) {
      return false;
    }
    
    return true;
  }
  
  /**
   * Refresh analytics for ALL images
   * Called hourly via WP-Cron (only if Pro)
   */
  public static function refresh_all_analytics() {
    global $wpdb;
    
    // Get all images that have engagement data (views, likes, or comments)
    // Query actual tables where frontend writes data
    $images = $wpdb->get_col(
      "SELECT DISTINCT image_id FROM {$wpdb->prefix}heirloom_image_views
       UNION
       SELECT DISTINCT image_id FROM {$wpdb->prefix}heirloom_likes
       UNION
       SELECT DISTINCT image_id FROM {$wpdb->prefix}heirloom_comments"
    );
    
    foreach ($images as $image_id) {
        self::refresh_image_analytics((int)$image_id);
      }
    // After image refresh, aggregate to albums and users
    self::refresh_album_analytics();
    self::refresh_user_analytics();
    
    // Save the last refresh timestamp
    update_option('heirgapr_analytics_last_updated', time());
  }
  

  
  /**
   * Bootstrap analytics from existing engagement data
   * Call this once to backfill analytics table from likes/comments that existed before analytics was added
   * Safe to call multiple times - only creates/updates what's needed
   */
  public static function bootstrap_analytics_from_engagement() {
    global $wpdb;
    
    // Get all images that have likes or comments (from the main engagement tables where frontend writes)
    $images_with_engagement = $wpdb->get_col(
      "SELECT DISTINCT image_id FROM {$wpdb->prefix}heirloom_likes
       UNION
       SELECT DISTINCT image_id FROM {$wpdb->prefix}heirloom_comments"
    );
    
    if (empty($images_with_engagement)) {
      return;
    }
    
    $created_count = 0;
    
    // For each image with engagement, ensure it has an analytics row
    foreach ($images_with_engagement as $image_id) {
      $image_id = (int)$image_id;
      
      // Check if analytics row exists
      $exists = $wpdb->get_var($wpdb->prepare(
        "SELECT id FROM {$wpdb->prefix}heirloom_image_analytics WHERE image_id = %d",
        $image_id
      ));
      
      if (!$exists) {
        // Get counts
        $like_count = (int)$wpdb->get_var($wpdb->prepare(
          "SELECT COUNT(*) FROM {$wpdb->prefix}heirloom_likes WHERE image_id = %d",
          $image_id
        ));
        
        $comment_count = (int)$wpdb->get_var($wpdb->prepare(
          "SELECT COUNT(*) FROM {$wpdb->prefix}heirloom_comments WHERE image_id = %d",
          $image_id
        ));
        
        $view_count = 0;
        $engagement_score = ($view_count * 0.1) + ($like_count * 3) + ($comment_count * 8);
        
        // Create initial analytics row (don't insert created_at/updated_at - they have defaults)
        $result = $wpdb->insert(
          $wpdb->prefix . 'heirloom_image_analytics',
          [
            'image_id' => $image_id,
            'view_count' => $view_count,
            'unique_viewer_count' => 0,
            'like_count' => $like_count,
            'comment_count' => $comment_count,
            'views_today' => 0,
            'views_this_week' => 0,
            'views_this_month' => 0,
            'engagement_score' => $engagement_score,
            'engagement_trend' => 'stable',
          ],
          ['%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%f', '%s']
        );
        
        if ($result) {
          $created_count++;
        } else {
        }
      }
    }
    
    // Now run full refresh to get views/trends/timestamps
    self::refresh_all_analytics();
    
  }
  
  /**
   * Refresh analytics for a single image
   */
  public static function refresh_image_analytics($image_id) {
    global $wpdb;
    
    $image_id = (int)$image_id;
    if ($image_id < 1) return false;
    
    // Check if engagement add-on tables exist (only check once for performance)
    static $tables_exist = null;
    if ($tables_exist === null) {
      $tables_exist = [
        'likes' => $wpdb->get_var("SHOW TABLES LIKE '{$wpdb->prefix}heirloom_likes'") ? true : false,
        'comments' => $wpdb->get_var("SHOW TABLES LIKE '{$wpdb->prefix}heirloom_comments'") ? true : false,
      ];
    }
    
    // Get view counts
    $view_count = (int)$wpdb->get_var($wpdb->prepare(
      "SELECT COUNT(*) FROM {$wpdb->prefix}heirloom_image_views WHERE image_id = %d",
      $image_id
    ));
    
    $unique_viewer_count = (int)$wpdb->get_var($wpdb->prepare(
      "SELECT COUNT(DISTINCT user_id) FROM {$wpdb->prefix}heirloom_image_views WHERE image_id = %d AND user_id IS NOT NULL",
      $image_id
    ));
    
    // Get like/comment counts (from tables where frontend writes)
    // Only query if engagement add-on tables exist
    $like_count = 0;
    $likes_table = $wpdb->prefix . 'heirloom_likes';
    if ($wpdb->get_var("SHOW TABLES LIKE '{$likes_table}'")) {
      $like_count = (int)$wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->prefix}heirloom_likes WHERE image_id = %d",
        $image_id
      ));
    }
    
    $comment_count = 0;
    $comments_table = $wpdb->prefix . 'heirloom_comments';
    if ($wpdb->get_var("SHOW TABLES LIKE '{$comments_table}'")) {
      $comment_count = (int)$wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->prefix}heirloom_comments WHERE image_id = %d",
        $image_id
      ));
    }
    
    // Time-decay metrics - use PHP date functions with WordPress timezone
    $today_start = current_time('Y-m-d 00:00:00', false);
    $today_end = current_time('Y-m-d 23:59:59', false);
    
    $week_start = wp_date('Y-m-d 00:00:00', strtotime('Monday this week', current_time('timestamp')));
    $month_start = current_time('Y-m-01 00:00:00', false);
    $year_start = current_time('Y-01-01 00:00:00', false);
    
    $views_today = (int)$wpdb->get_var($wpdb->prepare(
      "SELECT COUNT(*) FROM {$wpdb->prefix}heirloom_image_views WHERE image_id = %d AND created_at >= %s AND created_at <= %s",
      $image_id,
      $today_start,
      $today_end
    ));
    
    $views_this_week = (int)$wpdb->get_var($wpdb->prepare(
      "SELECT COUNT(*) FROM {$wpdb->prefix}heirloom_image_views WHERE image_id = %d AND created_at >= %s",
      $image_id,
      $week_start
    ));
    
    $views_this_month = (int)$wpdb->get_var($wpdb->prepare(
      "SELECT COUNT(*) FROM {$wpdb->prefix}heirloom_image_views WHERE image_id = %d AND created_at >= %s",
      $image_id,
      $month_start
    ));
    
    $views_this_year = (int)$wpdb->get_var($wpdb->prepare(
      "SELECT COUNT(*) FROM {$wpdb->prefix}heirloom_image_views WHERE image_id = %d AND created_at >= %s",
      $image_id,
      $year_start
    ));

    // Time-windowed likes - TODAY, THIS WEEK, THIS MONTH, THIS YEAR (from actual engagement table)
    $likes_today = 0;
    $likes_this_week = 0;
    $likes_this_month = 0;
    $likes_this_year = 0;
    
    if ($tables_exist['likes']) {
      $likes_today = (int)$wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->prefix}heirloom_likes WHERE image_id = %d AND created_at >= %s AND created_at <= %s",
        $image_id,
        $today_start,
        $today_end
      ));

      $likes_this_week = (int)$wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->prefix}heirloom_likes WHERE image_id = %d AND created_at >= %s",
        $image_id,
        $week_start
      ));
      
      $likes_this_month = (int)$wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->prefix}heirloom_likes WHERE image_id = %d AND created_at >= %s",
        $image_id,
        $month_start
      ));
      
      $likes_this_year = (int)$wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->prefix}heirloom_likes WHERE image_id = %d AND created_at >= %s",
        $image_id,
        $year_start
      ));
    }

    // Time-windowed comments - TODAY, THIS WEEK, THIS MONTH, THIS YEAR
    $comments_today = 0;
    $comments_this_week = 0;
    $comments_this_month = 0;
    $comments_this_year = 0;
    
    if ($tables_exist['comments']) {
      $comments_today = (int)$wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->prefix}heirloom_comments WHERE image_id = %d AND created_at >= %s AND created_at <= %s",
        $image_id,
        $today_start,
        $today_end
      ));

      $comments_this_week = (int)$wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->prefix}heirloom_comments WHERE image_id = %d AND created_at >= %s",
        $image_id,
        $week_start
      ));
      
      $comments_this_month = (int)$wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->prefix}heirloom_comments WHERE image_id = %d AND created_at >= %s",
        $image_id,
        $month_start
      ));
      
      $comments_this_year = (int)$wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->prefix}heirloom_comments WHERE image_id = %d AND created_at >= %s",
        $image_id,
        $year_start
      ));
    }
    
    // Debug logging
    
    // Engagement score: weighted formula using HEIRGAPR_Core constants
    $engagement_score = ($view_count * HEIRGAPR_Core::ENGAGEMENT_WEIGHT_VIEW) + 
                       ($like_count * HEIRGAPR_Core::ENGAGEMENT_WEIGHT_LIKE) + 
                       ($comment_count * HEIRGAPR_Core::ENGAGEMENT_WEIGHT_COMMENT);
    
    // Engagement trend: compare current month vs previous month using PHP dates with WordPress timezone
    $prev_month_start = wp_date('Y-m-d 00:00:00', strtotime('-1 month', strtotime(current_time('Y-m-01', false))));
    $prev_month_engagement = (int)$wpdb->get_var($wpdb->prepare(
      "SELECT COUNT(*) FROM {$wpdb->prefix}heirloom_image_views 
       WHERE image_id = %d AND created_at >= %s AND created_at < %s",
      $image_id,
      $prev_month_start,
      $month_start
    ));
    $prev_engagement_score = ($prev_month_engagement * HEIRGAPR_Core::ENGAGEMENT_WEIGHT_VIEW) + 
                            ($like_count * HEIRGAPR_Core::ENGAGEMENT_WEIGHT_LIKE) + 
                            ($comment_count * HEIRGAPR_Core::ENGAGEMENT_WEIGHT_COMMENT);
    
    $engagement_trend = 'stable';
    if ($engagement_score > $prev_engagement_score * 1.1) {
      $engagement_trend = 'increasing';
    } elseif ($engagement_score < $prev_engagement_score * 0.9) {
      $engagement_trend = 'decreasing';
    }
    
    // Get first/last view and like times
    $first_view = $wpdb->get_var($wpdb->prepare(
      "SELECT MIN(created_at) FROM {$wpdb->prefix}heirloom_image_views WHERE image_id = %d",
      $image_id
    ));
    
    $last_viewed = $wpdb->get_var($wpdb->prepare(
      "SELECT MAX(created_at) FROM {$wpdb->prefix}heirloom_image_views WHERE image_id = %d",
      $image_id
    ));
    
    // Get first/last like times (only if engagement add-on is active)
    $first_like = null;
    $last_like = null;
    $likes_table = $wpdb->prefix . 'heirloom_likes';
    if ($wpdb->get_var("SHOW TABLES LIKE '$likes_table'") === $likes_table) {
      $first_like = $wpdb->get_var($wpdb->prepare(
        "SELECT MIN(created_at) FROM {$wpdb->prefix}heirloom_likes WHERE image_id = %d",
        $image_id
      ));
      
      $last_like = $wpdb->get_var($wpdb->prepare(
        "SELECT MAX(created_at) FROM {$wpdb->prefix}heirloom_likes WHERE image_id = %d",
        $image_id
      ));
    }
    
    // Use INSERT...ON DUPLICATE KEY UPDATE to safely handle both insert and update atomically.
    // This prevents duplicate key errors that can occur during plugin activation when the check-then-insert
    // pattern is vulnerable to timing issues or if data was pre-populated from other sources.
    $query = $wpdb->prepare(
      "INSERT INTO {$wpdb->prefix}heirloom_image_analytics 
       (image_id, view_count, like_count, likes_today, likes_this_week, likes_this_month, likes_this_year, 
        comment_count, comments_today, comments_this_week, comments_this_month, comments_this_year,
        views_today, views_this_week, views_this_month, views_this_year, engagement_score, engagement_trend, created_at, updated_at)
       VALUES (%d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %f, %s, %s, %s)
       ON DUPLICATE KEY UPDATE
       view_count = VALUES(view_count),
       like_count = VALUES(like_count),
       likes_today = VALUES(likes_today),
       likes_this_week = VALUES(likes_this_week),
       likes_this_month = VALUES(likes_this_month),
       likes_this_year = VALUES(likes_this_year),
       comment_count = VALUES(comment_count),
       comments_today = VALUES(comments_today),
       comments_this_week = VALUES(comments_this_week),
       comments_this_month = VALUES(comments_this_month),
       comments_this_year = VALUES(comments_this_year),
       views_today = VALUES(views_today),
       views_this_week = VALUES(views_this_week),
       views_this_month = VALUES(views_this_month),
       views_this_year = VALUES(views_this_year),
       engagement_score = VALUES(engagement_score),
       engagement_trend = VALUES(engagement_trend),
       updated_at = VALUES(updated_at)",
      $image_id, $view_count, $like_count, $likes_today, $likes_this_week, $likes_this_month, $likes_this_year,
      $comment_count, $comments_today, $comments_this_week, $comments_this_month, $comments_this_year,
      $views_today, $views_this_week, $views_this_month, $views_this_year, $engagement_score, $engagement_trend,
      current_time('mysql', true), current_time('mysql', true)
    );
    
    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query is already prepared via wpdb->prepare() above
    $result = $wpdb->query($query);
    
    if ($result === false) {
      HEIRGAPR_Logger::error('[HEIRGAPR_Analytics::refresh_image] Failed to refresh analytics for image ' . $image_id . ': ' . $wpdb->last_error);
    }
    
    return true;
  }
  
  /**
   * Refresh analytics for ALL albums
   * Aggregates engagement from constituent images via wp_heirloom_album_images junction table
   * Called during hourly cron refresh
   */
  public static function refresh_album_analytics($album_id = null) {
    global $wpdb;
    
    if ($album_id !== null) {
      // Refresh specific album (CPT)
      $album_ids = [(int)$album_id];
    } else {
      // Get all albums (heirloom_album CPT posts)
      $albums = $wpdb->get_col(
        "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'heirloom_album' AND post_status = 'publish'"
      );
      
      if (empty($albums)) {
        return;
      }
      
      $album_ids = array_map('intval', $albums);
    }
    
    foreach ($album_ids as $album_id) {
      $album_id = (int)$album_id;
      if ($album_id < 1) continue;
      
      
      // Get all image_ids associated with this album via the junction table
      $image_ids = $wpdb->get_col($wpdb->prepare(
        "SELECT DISTINCT image_id 
         FROM {$wpdb->prefix}heirloom_album_images 
         WHERE album_id = %d",
        $album_id
      ));
      
      
      // Start with zeros if no images
      $totals = (object)[
        'view_count' => 0,
        'like_count' => 0,
        'comment_count' => 0,
        'views_today' => 0,
        'likes_today' => 0,
        'comments_today' => 0,
        'views_this_week' => 0,
        'likes_this_week' => 0,
        'comments_this_week' => 0,
        'views_this_month' => 0,
        'likes_this_month' => 0,
        'comments_this_month' => 0,
        'views_this_year' => 0,
        'likes_this_year' => 0,
        'comments_this_year' => 0,
      ];
      
      $image_count = count($image_ids);
      
      // If there are images, aggregate their analytics
      if (!empty($image_ids)) {
        $placeholders = implode(',', array_fill(0, count($image_ids), '%d'));
        
        // Get aggregated metrics from image_analytics table
        // Note: Use ... spread operator to properly unpack array for prepare()
        $totals = $wpdb->get_row($wpdb->prepare(
          "SELECT 
            COALESCE(SUM(ia.view_count), 0) as view_count,
            COALESCE(SUM(ia.like_count), 0) as like_count,
            COALESCE(SUM(ia.comment_count), 0) as comment_count,
            COALESCE(SUM(ia.views_today), 0) as views_today,
            COALESCE(SUM(ia.likes_today), 0) as likes_today,
            COALESCE(SUM(ia.comments_today), 0) as comments_today,
            COALESCE(SUM(ia.views_this_week), 0) as views_this_week,
            COALESCE(SUM(ia.likes_this_week), 0) as likes_this_week,
            COALESCE(SUM(ia.comments_this_week), 0) as comments_this_week,
            COALESCE(SUM(ia.views_this_month), 0) as views_this_month,
            COALESCE(SUM(ia.likes_this_month), 0) as likes_this_month,
            COALESCE(SUM(ia.comments_this_month), 0) as comments_this_month,
            COALESCE(SUM(ia.views_this_year), 0) as views_this_year,
            COALESCE(SUM(ia.likes_this_year), 0) as likes_this_year,
            COALESCE(SUM(ia.comments_this_year), 0) as comments_this_year
          FROM {$wpdb->prefix}heirloom_image_analytics ia
          WHERE ia.image_id IN ($placeholders)",
          ...$image_ids
        ));
      }
      
      // Calculate engagement score using the same formula as images: (views × 0.1) + (likes × 3) + (comments × 8)
      $engagement_score = ($totals->view_count * HEIRGAPR_Core::ENGAGEMENT_WEIGHT_VIEW) + 
                         ($totals->like_count * HEIRGAPR_Core::ENGAGEMENT_WEIGHT_LIKE) + 
                         ($totals->comment_count * HEIRGAPR_Core::ENGAGEMENT_WEIGHT_COMMENT);
      
      // Engagement trend: compare with previous data if available
      $prev_engagement_score = ($totals->views_this_month * HEIRGAPR_Core::ENGAGEMENT_WEIGHT_VIEW) + 
                              ($totals->likes_this_month * HEIRGAPR_Core::ENGAGEMENT_WEIGHT_LIKE) + 
                              ($totals->comments_this_month * HEIRGAPR_Core::ENGAGEMENT_WEIGHT_COMMENT);
      
      $engagement_trend = 'stable';
      if ($engagement_score > $prev_engagement_score * 1.1) {
        $engagement_trend = 'increasing';
      } elseif ($engagement_score < $prev_engagement_score * 0.9) {
        $engagement_trend = 'decreasing';
      }
      
      // Check if album analytics row exists
      $exists = $wpdb->get_var($wpdb->prepare(
        "SELECT id FROM {$wpdb->prefix}heirloom_album_analytics WHERE album_id = %d",
        $album_id
      ));
      
      if ($exists) {
        // Update existing row
        $wpdb->update(
          $wpdb->prefix . 'heirloom_album_analytics',
          [
            'view_count' => (int)$totals->view_count,
            'like_count' => (int)$totals->like_count,
            'comment_count' => (int)$totals->comment_count,
            'views_today' => (int)$totals->views_today,
            'likes_today' => (int)$totals->likes_today,
            'comments_today' => (int)$totals->comments_today,
            'views_this_week' => (int)$totals->views_this_week,
            'likes_this_week' => (int)$totals->likes_this_week,
            'comments_this_week' => (int)$totals->comments_this_week,
            'views_this_month' => (int)$totals->views_this_month,
            'likes_this_month' => (int)$totals->likes_this_month,
            'comments_this_month' => (int)$totals->comments_this_month,
            'views_this_year' => (int)$totals->views_this_year,
            'likes_this_year' => (int)$totals->likes_this_year,
            'comments_this_year' => (int)$totals->comments_this_year,
            'engagement_score' => $engagement_score,
            'engagement_trend' => $engagement_trend,
            'image_count' => $image_count,
            'updated_at' => current_time('mysql', true),
          ],
          ['album_id' => $album_id],
          ['%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%f', '%s', '%d', '%s'],
          ['%d']
        );
      } else {
        // Insert new row
        $wpdb->insert(
          $wpdb->prefix . 'heirloom_album_analytics',
          [
            'album_id' => $album_id,
            'view_count' => (int)$totals->view_count,
            'like_count' => (int)$totals->like_count,
            'comment_count' => (int)$totals->comment_count,
            'views_today' => (int)$totals->views_today,
            'likes_today' => (int)$totals->likes_today,
            'comments_today' => (int)$totals->comments_today,
            'views_this_week' => (int)$totals->views_this_week,
            'likes_this_week' => (int)$totals->likes_this_week,
            'comments_this_week' => (int)$totals->comments_this_week,
            'views_this_month' => (int)$totals->views_this_month,
            'likes_this_month' => (int)$totals->likes_this_month,
            'comments_this_month' => (int)$totals->comments_this_month,
            'views_this_year' => (int)$totals->views_this_year,
            'likes_this_year' => (int)$totals->likes_this_year,
            'comments_this_year' => (int)$totals->comments_this_year,
            'engagement_score' => $engagement_score,
            'engagement_trend' => $engagement_trend,
            'image_count' => $image_count,
            'created_at' => current_time('mysql', true),
            'updated_at' => current_time('mysql', true),
          ],
          ['%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%f', '%s', '%d', '%s', '%s']
        );
      }
    }
    
  }
  
  /**
   * Refresh analytics for ALL users
   * Aggregates likes, comments, and engagement
   * Called during hourly cron refresh
   */
  public static function refresh_user_analytics($user_id = null) {
    global $wpdb;
    
    // Check if engagement add-on tables exist (only check once for performance)
    static $tables_exist = null;
    if ($tables_exist === null) {
      $tables_exist = [
        'likes' => $wpdb->get_var("SHOW TABLES LIKE '{$wpdb->prefix}heirloom_likes'") ? true : false,
        'comments' => $wpdb->get_var("SHOW TABLES LIKE '{$wpdb->prefix}heirloom_comments'") ? true : false,
      ];
    }
    
    if ($user_id !== null) {
      // Refresh specific user
      $user_ids = [(int)$user_id];
    } else {
      // Get all users with engagement (views, likes, or comments)
      // Build query only for tables that exist
      $query_parts = [];
      
      // Views table always exists (core plugin)
      $query_parts[] = "SELECT DISTINCT user_id FROM {$wpdb->prefix}heirloom_image_views WHERE user_id IS NOT NULL";
      
      // Check if engagement add-on tables exist before querying them
      $likes_table = $wpdb->prefix . 'heirloom_likes';
      $likes_exists = $wpdb->get_var("SHOW TABLES LIKE '{$likes_table}'");
      if ($likes_exists) {
        $query_parts[] = "SELECT DISTINCT user_id FROM {$wpdb->prefix}heirloom_likes WHERE user_id IS NOT NULL";
      }
      
      $comments_table = $wpdb->prefix . 'heirloom_comments';
      $comments_exists = $wpdb->get_var("SHOW TABLES LIKE '{$comments_table}'");
      if ($comments_exists) {
        $query_parts[] = "SELECT DISTINCT user_id FROM {$wpdb->prefix}heirloom_comments WHERE user_id IS NOT NULL";
      }
      
      // Build UNION query
      $query = implode(' UNION ', $query_parts);
      // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query built from known table names and prepared statements, no user input
      $user_ids = $wpdb->get_col($query);
    }
    
    foreach ($user_ids as $user_id) {
      $user_id = (int)$user_id;
      if ($user_id < 1) continue;
      
      // Time-windowed counts - TODAY (using PHP date functions with WordPress timezone)
      $view_count = (int)$wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->prefix}heirloom_image_views WHERE user_id = %d",
        $user_id
      ));
      
      // Only query engagement tables if they exist
      $like_count = 0;
      if ($tables_exist['likes']) {
        $like_count = (int)$wpdb->get_var($wpdb->prepare(
          "SELECT COUNT(*) FROM {$wpdb->prefix}heirloom_likes WHERE user_id = %d",
          $user_id
        ));
      }
      
      $comment_count = 0;
      if ($tables_exist['comments']) {
        $comment_count = (int)$wpdb->get_var($wpdb->prepare(
          "SELECT COUNT(*) FROM {$wpdb->prefix}heirloom_comments WHERE user_id = %d",
          $user_id
        ));
      }
      
      // Time boundaries
      $today_start = current_time('Y-m-d 00:00:00', false);
      $today_end = current_time('Y-m-d 23:59:59', false);
      $week_start = wp_date('Y-m-d 00:00:00', strtotime('Monday this week', current_time('timestamp')));
      $month_start = current_time('Y-m-01 00:00:00', false);
      $year_start = current_time('Y-01-01 00:00:00', false);
      
      // Initialize all engagement counts to 0 (will update if engagement tables exist)
      $likes_today = 0;
      $likes_this_week = 0;
      $likes_this_month = 0;
      $likes_this_year = 0;
      $comments_today = 0;
      $comments_this_week = 0;
      $comments_this_month = 0;
      $comments_this_year = 0;
      
      $views_today = (int)$wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->prefix}heirloom_image_views WHERE user_id = %d AND created_at >= %s AND created_at <= %s",
        $user_id,
        $today_start,
        $today_end
      ));
      
      // Query likes only if table exists
      if ($tables_exist['likes']) {
        $likes_today = (int)$wpdb->get_var($wpdb->prepare(
          "SELECT COUNT(*) FROM {$wpdb->prefix}heirloom_likes WHERE user_id = %d AND created_at >= %s AND created_at <= %s",
          $user_id,
          $today_start,
          $today_end
        ));
      }
      
      // Query comments only if table exists
      if ($tables_exist['comments']) {
        $comments_today = (int)$wpdb->get_var($wpdb->prepare(
          "SELECT COUNT(*) FROM {$wpdb->prefix}heirloom_comments WHERE user_id = %d AND created_at >= %s AND created_at <= %s",
          $user_id,
          $today_start,
          $today_end
        ));
      }
      
      // Time-windowed counts - THIS WEEK
      $views_this_week = (int)$wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->prefix}heirloom_image_views WHERE user_id = %d AND created_at >= %s",
        $user_id,
        $week_start
      ));
      
      if ($tables_exist['likes']) {
        $likes_this_week = (int)$wpdb->get_var($wpdb->prepare(
          "SELECT COUNT(*) FROM {$wpdb->prefix}heirloom_likes WHERE user_id = %d AND created_at >= %s",
          $user_id,
          $week_start
        ));
      }
      
      if ($tables_exist['comments']) {
        $comments_this_week = (int)$wpdb->get_var($wpdb->prepare(
          "SELECT COUNT(*) FROM {$wpdb->prefix}heirloom_comments WHERE user_id = %d AND created_at >= %s",
          $user_id,
          $week_start
        ));
      }
      
      // Time-windowed counts - THIS MONTH
      $views_this_month = (int)$wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->prefix}heirloom_image_views WHERE user_id = %d AND created_at >= %s",
        $user_id,
        $month_start
      ));
      
      if ($tables_exist['likes']) {
        $likes_this_month = (int)$wpdb->get_var($wpdb->prepare(
          "SELECT COUNT(*) FROM {$wpdb->prefix}heirloom_likes WHERE user_id = %d AND created_at >= %s",
          $user_id,
          $month_start
        ));
      }
      
      if ($tables_exist['comments']) {
        $comments_this_month = (int)$wpdb->get_var($wpdb->prepare(
          "SELECT COUNT(*) FROM {$wpdb->prefix}heirloom_comments WHERE user_id = %d AND created_at >= %s",
          $user_id,
          $month_start
        ));
      }
      
      // Time-windowed counts - THIS YEAR
      $views_this_year = (int)$wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->prefix}heirloom_image_views WHERE user_id = %d AND created_at >= %s",
        $user_id,
        $year_start
      ));
      
      if ($tables_exist['likes']) {
        $likes_this_year = (int)$wpdb->get_var($wpdb->prepare(
          "SELECT COUNT(*) FROM {$wpdb->prefix}heirloom_likes WHERE user_id = %d AND created_at >= %s",
          $user_id,
          $year_start
        ));
      }
      
      if ($tables_exist['comments']) {
        $comments_this_year = (int)$wpdb->get_var($wpdb->prepare(
          "SELECT COUNT(*) FROM {$wpdb->prefix}heirloom_comments WHERE user_id = %d AND created_at >= %s",
          $user_id,
          $year_start
        ));
      }
      
      // Calculate engagement score (views, likes, and comments)
      $engagement_score = ($view_count * HEIRGAPR_Core::ENGAGEMENT_WEIGHT_VIEW) + 
                         ($like_count * HEIRGAPR_Core::ENGAGEMENT_WEIGHT_LIKE) + 
                         ($comment_count * HEIRGAPR_Core::ENGAGEMENT_WEIGHT_COMMENT);
      
      // Engagement trend: compare current month vs previous month
      $prev_month_start = wp_date('Y-m-d 00:00:00', strtotime('-1 month', strtotime(current_time('Y-m-01', false))));
      
      $prev_month_likes = 0;
      if ($tables_exist['likes']) {
        $prev_month_likes = (int)$wpdb->get_var($wpdb->prepare(
          "SELECT COUNT(*) FROM {$wpdb->prefix}heirloom_likes WHERE user_id = %d AND created_at >= %s AND created_at < %s",
          $user_id,
          $prev_month_start,
          $month_start
        ));
      }
      
      $prev_month_comments = 0;
      if ($tables_exist['comments']) {
        $prev_month_comments = (int)$wpdb->get_var($wpdb->prepare(
          "SELECT COUNT(*) FROM {$wpdb->prefix}heirloom_comments WHERE user_id = %d AND created_at >= %s AND created_at < %s",
          $user_id,
          $prev_month_start,
          $month_start
        ));
      }
      
      $prev_engagement_score = ($prev_month_likes * HEIRGAPR_Core::ENGAGEMENT_WEIGHT_LIKE) + 
                              ($prev_month_comments * HEIRGAPR_Core::ENGAGEMENT_WEIGHT_COMMENT);
      
      $engagement_trend = 'stable';
      if ($engagement_score > $prev_engagement_score * 1.1) {
        $engagement_trend = 'increasing';
      } elseif ($engagement_score < $prev_engagement_score * 0.9) {
        $engagement_trend = 'decreasing';
      }
      
      // Check if user analytics row exists
      $exists = $wpdb->get_var($wpdb->prepare(
        "SELECT id FROM {$wpdb->prefix}heirloom_user_analytics WHERE user_id = %d",
        $user_id
      ));
      
      if ($exists) {
        // Update existing row
        $update_result = $wpdb->update(
          $wpdb->prefix . 'heirloom_user_analytics',
          [
            'view_count' => $view_count,
            'like_count' => $like_count,
            'comment_count' => $comment_count,
            'views_today' => $views_today,
            'likes_today' => $likes_today,
            'comments_today' => $comments_today,
            'views_this_week' => $views_this_week,
            'likes_this_week' => $likes_this_week,
            'comments_this_week' => $comments_this_week,
            'views_this_month' => $views_this_month,
            'likes_this_month' => $likes_this_month,
            'comments_this_month' => $comments_this_month,
            'views_this_year' => $views_this_year,
            'likes_this_year' => $likes_this_year,
            'comments_this_year' => $comments_this_year,
            'engagement_score' => $engagement_score,
            'engagement_trend' => $engagement_trend,
            'updated_at' => current_time('mysql', true),
          ],
          ['user_id' => $user_id],
          ['%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%f', '%s', '%s'],
          ['%d']
        );
        if ($update_result === false) {
          HEIRGAPR_Logger::debug('[HEIRGAPR_Analytics::refresh_user] UPDATE FAILED for user ' . $user_id . ': ' . $wpdb->last_error);
        }
      } else {
        // Insert new row
        $insert_result = $wpdb->insert(
          $wpdb->prefix . 'heirloom_user_analytics',
          [
            'user_id' => $user_id,
            'view_count' => $view_count,
            'like_count' => $like_count,
            'comment_count' => $comment_count,
            'views_today' => $views_today,
            'likes_today' => $likes_today,
            'comments_today' => $comments_today,
            'views_this_week' => $views_this_week,
            'likes_this_week' => $likes_this_week,
            'comments_this_week' => $comments_this_week,
            'views_this_month' => $views_this_month,
            'likes_this_month' => $likes_this_month,
            'comments_this_month' => $comments_this_month,
            'views_this_year' => $views_this_year,
            'likes_this_year' => $likes_this_year,
            'comments_this_year' => $comments_this_year,
            'engagement_score' => $engagement_score,
            'engagement_trend' => $engagement_trend,
            'created_at' => current_time('mysql', true),
            'updated_at' => current_time('mysql', true),
          ],
          ['%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%f', '%s', '%s', '%s']
        );
        if ($insert_result === false) {
          HEIRGAPR_Logger::error('[HEIRGAPR_Analytics::refresh_user] INSERT FAILED for user ' . $user_id . ': ' . $wpdb->last_error);
        }
      }
    }
  }
  
  /**
   * Get analytics for a single image
   */
  public static function get_image_analytics($image_id) {
    global $wpdb;
    
    $image_id = (int)$image_id;
    if ($image_id < 1) return null;
    
    $analytics = $wpdb->get_row($wpdb->prepare(
      "SELECT * FROM {$wpdb->prefix}heirloom_image_analytics WHERE image_id = %d",
      $image_id
    ));
    
    // Convert timestamps to ISO 8601 UTC format for proper client-side parsing
    if ($analytics) {
      $timestamp_fields = ['created_at', 'updated_at', 'first_view', 'last_viewed', 'first_like', 'last_like'];
      foreach ($timestamp_fields as $field) {
        if (isset($analytics->$field) && $analytics->$field) {
          try {
            $dt = DateTime::createFromFormat(
              'Y-m-d H:i:s',
              $analytics->$field,
              new DateTimeZone('UTC')
            );
            if ($dt) {
              $analytics->$field = $dt->format('Y-m-d\TH:i:s\Z');
            }
          } catch (Exception $e) {
            // If conversion fails, leave as-is
          }
        }
      }
    }
    
    return $analytics;
  }
  
  /**
   * Get trending images (sorted by engagement score)
   */
  public static function get_trending_images($limit = 10, $time_period = 'month') {
    global $wpdb;
    
    $limit = (int)$limit;
    if ($limit < 1 || $limit > 100) $limit = 10;
    
    $sort_column = 'engagement_score'; // Default
    switch ($time_period) {
      case 'today':
        $sort_column = 'views_today';
        break;
      case 'week':
        $sort_column = 'views_this_week';
        break;
      case 'month':
      default:
        $sort_column = 'engagement_score';
        break;
    }
    
    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- sort_column is validated against whitelist
    $trending = $wpdb->get_results($wpdb->prepare(
      "SELECT ia.*, p.post_title as image_title
       FROM {$wpdb->prefix}heirloom_image_analytics ia
       LEFT JOIN {$wpdb->posts} p ON ia.image_id = p.ID
       ORDER BY ia.$sort_column DESC, p.post_date DESC
       LIMIT %d",
      $limit
    ));
    
    return $trending ?: [];
  }
}
?>
