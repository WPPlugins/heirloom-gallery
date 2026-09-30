<?php
/**
 * HEIRGAPR_Logger - Unified Logging Utility
 * 
 * Direct file-based logging system that bypasses PHP's error_log() unreliability.
 * Guaranteed to work on all servers including shared hosting with logging restrictions.
 * 
 * Log Levels:
 *   - error/warning: Always logged (visible in production)
 *   - info/debug: Only logged if HEIRLOOM_GALLERY_DEBUG = true
 * 
 * Usage:
 *   HEIRGAPR_Logger::error('[TAG] Critical failure');        // Always logs
 *   HEIRGAPR_Logger::warning('[TAG] Potential issue');       // Always logs
 *   HEIRGAPR_Logger::log('[TAG] Info message');              // Only if DEBUG enabled
 *   HEIRGAPR_Logger::debug('[TAG] Query result: ' . $sql);   // Only if DEBUG enabled
 *   HEIRGAPR_Logger::log_array('[TAG] Data:', $array);       // Respects level
 *   HEIRGAPR_Logger::clear();                                // Clear log file
 * 
 * All logs go to /uploads.log in plugin root with automatic timestamps.
 * 
 * Enable debugging in wp-config.php:
 *   define('HEIRLOOM_GALLERY_DEBUG', true);
 * 
 * @package Heirloom
 * @since 1.0.1
 */

if (!defined('ABSPATH')) exit;

class HEIRGAPR_Logger {
  
  const LOG_FILE = 'uploads.log';
  const MAX_LOG_SIZE = 10485760; // 10MB - auto-rotate when exceeded
  
  /**
   * Write message to log file
   * 
   * @param string $message Message to log
   * @param string $level Optional log level: 'info', 'warning', 'error'
   *                       Errors/warnings always log. Info/debug only if HEIRLOOM_GALLERY_DEBUG enabled.
   * @return bool True on success
   */
  public static function log($message, $level = 'info') {
    // Error/warning messages always log
    // Debug/info messages only log if HEIRLOOM_GALLERY_DEBUG enabled
    $is_error_level = in_array($level, ['error', 'warning']);
    
    if (!$is_error_level && (!defined('HEIRLOOM_GALLERY_DEBUG') || !HEIRLOOM_GALLERY_DEBUG)) {
      return false;
    }
    
    $log_file = self::get_log_path();
    $timestamp = '[' . gmdate('Y-m-d H:i:s') . ']';
    // Defensive: ensure $level is a string before strtoupper
    if (!is_string($level)) {
      $level = is_array($level) ? json_encode($level) : (string)$level;
    }
    $level_str = strtoupper($level);
    $formatted = $timestamp . ' [' . $level_str . '] ' . $message . "\n";
    
    // Check if rotation needed
    if (file_exists($log_file) && filesize($log_file) > self::MAX_LOG_SIZE) {
      self::rotate_log();
    }
    
    @file_put_contents($log_file, $formatted, FILE_APPEND | LOCK_EX);
    return true;
  }
  
  /**
   * Log an array or object as JSON
   * 
   * @param string $label Label/prefix for the array
   * @param mixed $data Array or object to log
   * @param string $level Optional log level
   * @return bool True on success
   */
  public static function log_array($label, $data, $level = 'info') {
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    return self::log($label . ' ' . $json, $level);
  }
  
  /**
   * Debug log - only writes if WP_DEBUG enabled
   * 
   * @param string $message Message to log
   * @param mixed $data Optional data to include
   * @return bool True on success
   */
  public static function debug($message, $data = null) {
    if (!defined('WP_DEBUG') || !WP_DEBUG) {
      return true; // Silently skip
    }
    
    if ($data !== null) {
      return self::log_array($message, $data, 'debug');
    }
    return self::log($message, 'debug');
  }
  
  /**
   * Log warning
   * 
   * @param string $message Warning message
   * @return bool True on success
   */
  public static function warning($message) {
    return self::log($message, 'warning');
  }
  
  /**
   * Log error
   * 
   * @param string $message Error message
   * @return bool True on success
   */
  public static function error($message) {
    return self::log($message, 'error');
  }
  
  /**
   * Get full path to log file
   * 
   * @return string Absolute path to log file (in uploads directory)
   */
  private static function get_log_path() {
    // Only write to WordPress uploads directory (WordPress.org compliance)
    // No fallback to plugin directory - if uploads unavailable, logging fails silently
    $upload_dir = wp_upload_dir();
    $log_dir = $upload_dir['basedir'] . '/heirloom-gallery';
    
    // Ensure directory exists
    if (!file_exists($log_dir)) {
      wp_mkdir_p($log_dir);
    }
    
    return $log_dir . '/' . self::LOG_FILE;
  }
  
  /**
   * Rotate log when it exceeds max size
   * Renames current log to .1, .2, etc and keeps last 3 rotations
   * 
   * @return bool True on success
   */
  private static function rotate_log() {
    $log_file = self::get_log_path();
    
    // Remove oldest backup if exists
    $old_backup = $log_file . '.3';
    if (file_exists($old_backup)) {
      wp_delete_file($old_backup);
    }
    
    // Rotate existing backups
    for ($i = 2; $i >= 1; $i--) {
      $from = $log_file . '.' . $i;
      $to = $log_file . '.' . ($i + 1);
      if (file_exists($from)) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Log rotation requires native rename for atomic operations
        @rename($from, $to);
      }
    }
    
    // Rotate current log
    if (file_exists($log_file)) {
      // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Log rotation requires native rename for atomic operations
      @rename($log_file, $log_file . '.1');
    }
    
    return true;
  }
  
  /**
   * Clear log file
   * 
   * @return bool True on success
   */
  public static function clear() {
    $log_file = self::get_log_path();
    if (file_exists($log_file)) {
      wp_delete_file($log_file);
    }
    return true;
  }
  
  /**
   * Get last N lines from log file
   * Useful for debugging without downloading entire file
   * 
   * @param int $lines Number of lines to retrieve (default 50)
   * @return array Array of log lines
   */
  public static function get_last_lines($lines = 50) {
    $log_file = self::get_log_path();
    if (!file_exists($log_file)) {
      return [];
    }
    
    $contents = file_get_contents($log_file);
    $all_lines = explode("\n", trim($contents));
    return array_slice($all_lines, -$lines);
  }
  
  /**
   * Search log file for matching lines
   * 
   * @param string $pattern Text or regex pattern to search for
   * @param bool $is_regex Whether $pattern is a regex (default false)
   * @return array Matching log lines
   */
  public static function search($pattern, $is_regex = false) {
    $log_file = self::get_log_path();
    if (!file_exists($log_file)) {
      return [];
    }
    
    $contents = file_get_contents($log_file);
    $lines = explode("\n", trim($contents));
    $matches = [];
    
    foreach ($lines as $line) {
      if ($is_regex) {
        if (@preg_match($pattern, $line)) {
          $matches[] = $line;
        }
      } else {
        if (stripos($line, $pattern) !== false) {
          $matches[] = $line;
        }
      }
    }
    
    return $matches;
  }
}
