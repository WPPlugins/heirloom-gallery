<?php
/**
 * Heirloom Gallery: Database Initialization (CPT)
 * 
 * Handles:
 * - CPT registration (heirloom_album, heirloom_person, heirloom_collection)
 * - Junction table creation
 * - Permissions table creation
 * - Database versioning & migrations
 */

if (!defined('ABSPATH')) exit;

class HEIRGAPR_Database_Init {

    /**
     * Current database version (bump on schema changes)
     */
    const DB_VERSION = '2.1.0';
    
    /**
     * Option key for storing database version
     */
    const DB_VERSION_OPTION = 'heirgapr_db_version';

    /**
     * Initialize database on plugin activation
     */
    public static function on_activation() {
        self::init_database();
    }

    /**
     * Register CPTs on every page load (required for WordPress to recognize them)
     */
    public static function on_init() {
        self::register_custom_post_types();
    }

    /**
     * Check database version on admin_init and migrate if needed
     */
    public static function on_admin_init() {
        $current_version = get_option(self::DB_VERSION_OPTION, '1.0.0');
        
        if (version_compare($current_version, self::DB_VERSION, '<')) {
            self::init_database();
            update_option(self::DB_VERSION_OPTION, self::DB_VERSION);
        }
    }

    /**
     * Main initialization routine
     * NOTE: Only creates database tables. CPT registration happens on init hook via on_init()
     */
    public static function init_database() {
        self::create_junction_tables();
    }

    /**
     * Register Custom Post Types (Albums, People)
     * Replaces WordPress taxonomy system
     * Hidden from WordPress admin (show_ui => false) - all management through Heirloom dashboard
     */
    public static function register_custom_post_types() {
        // Album CPT
        register_post_type('heirloom_album', [
            'label' => 'Albums',
            'description' => 'Photo albums',
            'public' => false,
            'publicly_queryable' => false,
            'show_ui' => false,
            'show_in_menu' => false,
            'show_in_admin_bar' => false,
            'show_in_rest' => true,
            'rest_base' => 'heirloom-albums',
            'rest_controller_class' => 'WP_REST_Posts_Controller',
            'supports' => ['title', 'editor', 'thumbnail', 'custom-fields'],
            'has_archive' => false,
            'delete_with_user' => false,
            'capability_type' => 'post',
            'capabilities' => [
                'create_posts' => 'create_heirloom_albums',
                'edit_posts' => 'edit_heirloom_albums',
                'edit_others_posts' => 'edit_others_heirloom_albums',
                'delete_posts' => 'delete_heirloom_albums',
                'read_private_posts' => 'read_private_heirloom_albums',
            ],
            'map_meta_cap' => true,
        ]);

        // Person CPT
        register_post_type('heirloom_person', [
            'label' => 'People',
            'description' => 'People tags for photos',
            'public' => false,
            'publicly_queryable' => false,
            'show_ui' => false,
            'show_in_menu' => false,
            'show_in_admin_bar' => false,
            'show_in_rest' => true,
            'rest_base' => 'heirloom-people',
            'rest_controller_class' => 'WP_REST_Posts_Controller',
            'supports' => ['title', 'editor', 'thumbnail', 'custom-fields'],
            'has_archive' => false,
            'delete_with_user' => false,
            'capability_type' => 'post',
            'capabilities' => [
                'create_posts' => 'create_heirloom_people',
                'edit_posts' => 'edit_heirloom_people',
                'edit_others_posts' => 'edit_others_heirloom_people',
                'delete_posts' => 'delete_heirloom_people',
                'read_private_posts' => 'read_private_heirloom_people',
            ],
            'map_meta_cap' => true,
        ]);

        // Gallery Image CPT
        register_post_type('heirloom_image', [
            'label' => 'Gallery Images',
            'description' => 'Gallery images',
            'public' => false,
            'publicly_queryable' => false,
            'show_ui' => false,
            'show_in_menu' => false,
            'show_in_admin_bar' => false,
            'show_in_rest' => true,
            'rest_base' => 'gallery-images',
            'rest_controller_class' => 'WP_REST_Posts_Controller',
            'supports' => ['title', 'editor', 'thumbnail', 'custom-fields'],
            'has_archive' => false,
            'delete_with_user' => false,
            'capability_type' => 'post',
            'capabilities' => [
                'create_posts' => 'upload_files',
                'edit_posts' => 'edit_posts',
                'delete_posts' => 'delete_posts',
                'read_private_posts' => 'read_private_posts',
            ],
            'map_meta_cap' => true,
        ]);

        // Collection CPT (Pro feature)
        register_post_type('heirloom_collection', [
            'label' => 'Collections',
            'description' => 'Album collections for organizing galleries',
            'public' => false,
            'publicly_queryable' => false,
            'show_ui' => false,
            'show_in_menu' => false,
            'show_in_admin_bar' => false,
            'show_in_rest' => true,
            'rest_base' => 'heirloom-collections',
            'rest_controller_class' => 'WP_REST_Posts_Controller',
            'supports' => ['title', 'custom-fields'],
            'has_archive' => false,
            'delete_with_user' => false,
            'capability_type' => 'post',
            'capabilities' => [
                'create_posts' => 'create_heirloom_collections',
                'edit_posts' => 'edit_heirloom_collections',
                'edit_others_posts' => 'edit_others_heirloom_collections',
                'delete_posts' => 'delete_heirloom_collections',
                'read_private_posts' => 'read_private_heirloom_collections',
            ],
            'map_meta_cap' => true,
        ]);
    }

    /**
     * Create junction tables for relationships
     * Replaces WordPress taxonomy term_relationships with direct album/person-to-image links
     */
    public static function create_junction_tables() {
        global $wpdb;
        
        // Load WordPress database functions (required for dbDelta)
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        
        $charset_collate = $wpdb->get_charset_collate();

        // Image Views (engagement tracking)
        $table_views = $wpdb->prefix . 'heirloom_image_views';
        if ($wpdb->get_var("SHOW TABLES LIKE '$table_views'") !== $table_views) {
            $sql = "CREATE TABLE $table_views (
                id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                image_id BIGINT(20) UNSIGNED NOT NULL,
                user_id BIGINT(20) UNSIGNED NULL,
                viewer_type VARCHAR(50) DEFAULT 'user',
                share_id BIGINT(20) UNSIGNED NULL,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                
                KEY idx_image_id (image_id),
                KEY idx_user_id (user_id),
                KEY idx_viewer_type (viewer_type),
                KEY idx_created_at (created_at),
                
                CONSTRAINT fk_image_views_image 
                    FOREIGN KEY (image_id) REFERENCES {$wpdb->posts}(ID) ON DELETE CASCADE
            ) $charset_collate;";
            
            dbDelta($sql);
        }

        // Image Likes (engagement tracking)
        $table_likes = $wpdb->prefix . 'heirloom_likes';
        if ($wpdb->get_var("SHOW TABLES LIKE '$table_likes'") !== $table_likes) {
            $sql = "CREATE TABLE $table_likes (
                id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                image_id BIGINT(20) UNSIGNED NOT NULL,
                user_id BIGINT(20) UNSIGNED NOT NULL,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                
                UNIQUE KEY unique_user_image_like (image_id, user_id),
                KEY idx_image_id (image_id),
                KEY idx_user_id (user_id),
                KEY idx_created_at (created_at),
                
                CONSTRAINT fk_likes_image 
                    FOREIGN KEY (image_id) REFERENCES {$wpdb->posts}(ID) ON DELETE CASCADE,
                CONSTRAINT fk_likes_user 
                    FOREIGN KEY (user_id) REFERENCES {$wpdb->users}(ID) ON DELETE CASCADE
            ) $charset_collate;";
            
            dbDelta($sql);
        }

        // Image Comments (engagement tracking)
        $table_comments = $wpdb->prefix . 'heirloom_comments';
        if ($wpdb->get_var("SHOW TABLES LIKE '$table_comments'") !== $table_comments) {
            $sql = "CREATE TABLE $table_comments (
                id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                image_id BIGINT(20) UNSIGNED NOT NULL,
                user_id BIGINT(20) UNSIGNED NOT NULL,
                comment_text LONGTEXT NOT NULL,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                
                KEY idx_image_id (image_id),
                KEY idx_user_id (user_id),
                KEY idx_created_at (created_at),
                
                CONSTRAINT fk_comments_image 
                    FOREIGN KEY (image_id) REFERENCES {$wpdb->posts}(ID) ON DELETE CASCADE,
                CONSTRAINT fk_comments_user 
                    FOREIGN KEY (user_id) REFERENCES {$wpdb->users}(ID) ON DELETE CASCADE
            ) $charset_collate;";
            
            dbDelta($sql);
        }

        // Image Analytics Cache Table
        $table_analytics = $wpdb->prefix . 'heirloom_image_analytics';
        if ($wpdb->get_var("SHOW TABLES LIKE '$table_analytics'") !== $table_analytics) {
            $sql = "CREATE TABLE $table_analytics (
                id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                image_id BIGINT(20) UNSIGNED NOT NULL UNIQUE,
                view_count INT UNSIGNED DEFAULT 0,
                like_count INT UNSIGNED DEFAULT 0,
                comment_count INT UNSIGNED DEFAULT 0,
                engagement_score FLOAT DEFAULT 0,
                engagement_trend VARCHAR(50) DEFAULT 'stable',
                views_today INT UNSIGNED DEFAULT 0,
                views_this_week INT UNSIGNED DEFAULT 0,
                views_this_month INT UNSIGNED DEFAULT 0,
                views_this_year INT UNSIGNED DEFAULT 0,
                likes_today INT UNSIGNED DEFAULT 0,
                likes_this_week INT UNSIGNED DEFAULT 0,
                likes_this_month INT UNSIGNED DEFAULT 0,
                likes_this_year INT UNSIGNED DEFAULT 0,
                comments_today INT UNSIGNED DEFAULT 0,
                comments_this_week INT UNSIGNED DEFAULT 0,
                comments_this_month INT UNSIGNED DEFAULT 0,
                comments_this_year INT UNSIGNED DEFAULT 0,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                
                KEY idx_image_id (image_id),
                KEY idx_engagement_score (engagement_score),
                KEY idx_updated_at (updated_at),
                
                CONSTRAINT fk_analytics_image 
                    FOREIGN KEY (image_id) REFERENCES {$wpdb->posts}(ID) ON DELETE CASCADE
            ) $charset_collate;";
            
            dbDelta($sql);
        }

        // Album-Image Relationships
        $table_album_images = $wpdb->prefix . 'heirloom_album_images';
        if ($wpdb->get_var("SHOW TABLES LIKE '$table_album_images'") !== $table_album_images) {
            $sql = "CREATE TABLE $table_album_images (
                id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                image_id BIGINT(20) UNSIGNED NOT NULL,
                album_id BIGINT(20) UNSIGNED NOT NULL,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                
                UNIQUE KEY unique_album_image (image_id, album_id),
                KEY idx_album_id (album_id),
                KEY idx_image_id (image_id),
                
                CONSTRAINT fk_album_images_image 
                    FOREIGN KEY (image_id) REFERENCES {$wpdb->posts}(ID) ON DELETE CASCADE,
                CONSTRAINT fk_album_images_album 
                    FOREIGN KEY (album_id) REFERENCES {$wpdb->posts}(ID) ON DELETE CASCADE
            ) $charset_collate;";
            
            dbDelta($sql);
        }

        // Person-Image Relationships
        $table_person_images = $wpdb->prefix . 'heirloom_person_images';
        if ($wpdb->get_var("SHOW TABLES LIKE '$table_person_images'") !== $table_person_images) {
            $sql = "CREATE TABLE $table_person_images (
                id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                image_id BIGINT(20) UNSIGNED NOT NULL,
                person_id BIGINT(20) UNSIGNED NOT NULL,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                
                UNIQUE KEY unique_person_image (image_id, person_id),
                KEY idx_person_id (person_id),
                KEY idx_image_id (image_id),
                
                CONSTRAINT fk_person_images_image 
                    FOREIGN KEY (image_id) REFERENCES {$wpdb->posts}(ID) ON DELETE CASCADE,
                CONSTRAINT fk_person_images_person 
                    FOREIGN KEY (person_id) REFERENCES {$wpdb->posts}(ID) ON DELETE CASCADE
            ) $charset_collate;";
            
            dbDelta($sql);
        }

        // Collection-Album Relationships
        $table_collection_albums = $wpdb->prefix . 'heirloom_collection_albums';
        if ($wpdb->get_var("SHOW TABLES LIKE '$table_collection_albums'") !== $table_collection_albums) {
            $sql = "CREATE TABLE $table_collection_albums (
                id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                collection_id BIGINT(20) UNSIGNED NOT NULL,
                album_id BIGINT(20) UNSIGNED NOT NULL,
                
                UNIQUE KEY unique_collection_album (collection_id, album_id),
                KEY idx_collection_id (collection_id),
                KEY idx_album_id (album_id),
                
                CONSTRAINT fk_collection_albums_collection 
                    FOREIGN KEY (collection_id) REFERENCES {$wpdb->posts}(ID) ON DELETE CASCADE,
                CONSTRAINT fk_collection_albums_album 
                    FOREIGN KEY (album_id) REFERENCES {$wpdb->posts}(ID) ON DELETE CASCADE
            ) $charset_collate;";
            
            dbDelta($sql);
        }

        // Create collection_people junction table (restricts which people are visible in each collection)
        $table_collection_people = $wpdb->prefix . 'heirloom_collection_people';
        if ($wpdb->get_var("SHOW TABLES LIKE '$table_collection_people'") !== $table_collection_people) {
            $sql = "CREATE TABLE $table_collection_people (
                id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                collection_id BIGINT(20) UNSIGNED NOT NULL,
                person_id BIGINT(20) UNSIGNED NOT NULL,
                
                UNIQUE KEY unique_collection_person (collection_id, person_id),
                KEY idx_collection_id (collection_id),
                KEY idx_person_id (person_id),
                
                CONSTRAINT fk_collection_people_collection 
                    FOREIGN KEY (collection_id) REFERENCES {$wpdb->posts}(ID) ON DELETE CASCADE,
                CONSTRAINT fk_collection_people_person 
                    FOREIGN KEY (person_id) REFERENCES {$wpdb->posts}(ID) ON DELETE CASCADE
            ) $charset_collate;";
            
            dbDelta($sql);
        }
    }

    /**
     * Get database version
     */
    public static function get_version() {
        return get_option(self::DB_VERSION_OPTION, '1.0.0');
    }

    /**
     * Check if CPT exists (useful for conditionals)
     */
    public static function cpt_exists($post_type) {
        return post_type_exists($post_type);
    }

    /**
     * Check if junction table exists
     */
    public static function table_exists($table_name) {
        global $wpdb;
        $table = $wpdb->prefix . $table_name;
        return $wpdb->get_var("SHOW TABLES LIKE '$table'") === $table;
    }
}

// Hook into plugin activation
register_activation_hook(HEIRLOOM_PLUGIN_FILE, ['HEIRGAPR_Database_Init', 'on_activation']);

// Hook into init to register CPTs on every page load
add_action('init', ['HEIRGAPR_Database_Init', 'on_init'], 0);

// Hook into admin_init for version checking
add_action('admin_init', ['HEIRGAPR_Database_Init', 'on_admin_init'], 1);
