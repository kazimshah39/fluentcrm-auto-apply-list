<?php

/**
 * Plugin Name: WPR FluentCRM List Assignment System
 * Description: Adds subscribers to a specific list with natural distribution
 * Version: 1.1
 * Author: WebPlover
 * Author URI: https://webplover.com
 */

// Prevent direct access
if (!defined('ABSPATH')) {
  exit;
}

// Configuration
define('WPR_FLUENTCRM_TARGET_LIST_ID', 12); // Change to your list ID
define('WPR_FLUENTCRM_MAX_BATCH_SIZE', 5); // Max contacts per batch
define('WPR_FLUENTCRM_BATCH_INTERVAL', 900); // Wait between batches (in seconds)

// Option names (simplified - no more processed contacts tracking)
define('WPR_FLUENTCRM_LAST_BATCH_TIME', 'wpr_fluentcrm_last_batch_time');
define('WPR_FLUENTCRM_DEBUG_LOG', 'wpr_fluentcrm_debug_log');

/**
 * Debug logging function
 */
function wpr_fluentcrm_debug_log($message)
{
  $timestamp = current_time('mysql');
  $log_entry = "[{$timestamp}] {$message}\n";

  // Get current log
  $current_log = get_option(WPR_FLUENTCRM_DEBUG_LOG, '');
  $log_lines = explode("\n", $current_log);

  // Keep only last 50 lines
  if (count($log_lines) > 50) {
    $log_lines = array_slice($log_lines, -49);
  }

  $log_lines[] = $log_entry;
  update_option(WPR_FLUENTCRM_DEBUG_LOG, implode("\n", $log_lines));

  // Also log to error_log if WP_DEBUG is on
  if (defined('WP_DEBUG') && WP_DEBUG) {
    error_log("WPR FluentCRM: {$message}");
  }
}

/**
 * Check if FluentCRM is available
 */
function wpr_fluentcrm_is_available()
{
  return class_exists('FluentCrm\\App\\Models\\Subscriber') &&
    class_exists('FluentCrm\\App\\Models\\Lists');
}

/**
 * Get subscribers not in the target list
 */
function wpr_fluentcrm_get_unprocessed_subscribers($limit = 20)
{
  if (!wpr_fluentcrm_is_available()) {
    wpr_fluentcrm_debug_log('FluentCRM not available');
    return [];
  }

  try {
    $target_list_id = WPR_FLUENTCRM_TARGET_LIST_ID;

    // Get all subscribed users who are NOT in the target list
    $subscribers = \FluentCrm\App\Models\Subscriber::where('status', 'subscribed')
      ->whereDoesntHave('lists', function ($query) use ($target_list_id) {
        $query->where('object_id', $target_list_id);
      })
      ->limit($limit)
      ->get(['id', 'email']);

    wpr_fluentcrm_debug_log('Found ' . count($subscribers) . ' subscribers not in target list (ID: ' . $target_list_id . ')');
    return $subscribers->toArray();
  } catch (Exception $e) {
    wpr_fluentcrm_debug_log('Error getting unprocessed subscribers: ' . $e->getMessage());
    return [];
  }
}

/**
 * Add subscriber to list
 */
function wpr_fluentcrm_add_to_list($subscriber_id, $list_id)
{
  if (!wpr_fluentcrm_is_available()) {
    return false;
  }

  try {
    $subscriber = \FluentCrm\App\Models\Subscriber::find($subscriber_id);
    if (!$subscriber) {
      wpr_fluentcrm_debug_log("Subscriber not found: {$subscriber_id}");
      return false;
    }

    // Check if list exists
    $list = \FluentCrm\App\Models\Lists::find($list_id);
    if (!$list) {
      wpr_fluentcrm_debug_log("List not found: {$list_id}");
      return false;
    }

    // Double-check if already in list (shouldn't happen with our query, but safety first)
    $already_in_list = $subscriber->lists()->where('object_id', $list_id)->exists();
    if ($already_in_list) {
      wpr_fluentcrm_debug_log("Subscriber {$subscriber_id} already in list {$list_id} - skipping");
      return true;
    }

    // Add to list
    $subscriber->attachLists([$list_id]);

    // Verify it worked
    $success = $subscriber->lists()->where('object_id', $list_id)->exists();

    if ($success) {
      wpr_fluentcrm_debug_log("Successfully added subscriber {$subscriber_id} ({$subscriber->email}) to list {$list_id}");
    } else {
      wpr_fluentcrm_debug_log("Failed to add subscriber {$subscriber_id} to list {$list_id}");
    }

    return $success;
  } catch (Exception $e) {
    wpr_fluentcrm_debug_log("Error adding subscriber {$subscriber_id} to list: " . $e->getMessage());
    return false;
  }
}

/**
 * Process a batch of subscribers
 */
function wpr_fluentcrm_process_batch()
{
  // Check if enough time has passed since last batch
  $last_batch_time = get_option(WPR_FLUENTCRM_LAST_BATCH_TIME, 0);
  $current_time = time();

  if (($current_time - $last_batch_time) < WPR_FLUENTCRM_BATCH_INTERVAL) {
    $wait_time = WPR_FLUENTCRM_BATCH_INTERVAL - ($current_time - $last_batch_time);
    wpr_fluentcrm_debug_log("Too soon for next batch. Wait {$wait_time} more seconds");
    return ['success' => false, 'message' => "Wait {$wait_time} more seconds"];
  }

  // Get subscribers not in target list
  $subscribers = wpr_fluentcrm_get_unprocessed_subscribers(WPR_FLUENTCRM_MAX_BATCH_SIZE);

  if (empty($subscribers)) {
    wpr_fluentcrm_debug_log('No subscribers found that need to be added to target list');
    return ['success' => false, 'message' => 'No subscribers to process'];
  }

  $processed_count = 0;
  $list_id = WPR_FLUENTCRM_TARGET_LIST_ID;

  foreach ($subscribers as $subscriber) {
    if (wpr_fluentcrm_add_to_list($subscriber['id'], $list_id)) {
      $processed_count++;
    }

    // Small delay between additions to avoid overwhelming the system
    usleep(100000); // 0.1 seconds
  }

  // Update last batch time
  update_option(WPR_FLUENTCRM_LAST_BATCH_TIME, $current_time);

  wpr_fluentcrm_debug_log("Batch processed: {$processed_count} out of " . count($subscribers) . " subscribers added to list {$list_id}");

  return [
    'success' => true,
    'processed' => $processed_count,
    'total_in_batch' => count($subscribers),
    'next_batch_in' => WPR_FLUENTCRM_BATCH_INTERVAL
  ];
}

/**
 * Get system status
 */
function wpr_fluentcrm_get_status()
{
  $last_batch_time = get_option(WPR_FLUENTCRM_LAST_BATCH_TIME, 0);
  $current_time = time();

  // Get subscriber counts
  $total_subscribers = 0;
  $subscribers_in_list = 0;
  $remaining_count = 0;

  if (wpr_fluentcrm_is_available()) {
    try {
      $target_list_id = WPR_FLUENTCRM_TARGET_LIST_ID;

      // Total subscribed users
      $total_subscribers = \FluentCrm\App\Models\Subscriber::where('status', 'subscribed')->count();

      // Users already in target list
      $subscribers_in_list = \FluentCrm\App\Models\Subscriber::where('status', 'subscribed')
        ->whereHas('lists', function ($query) use ($target_list_id) {
          $query->where('object_id', $target_list_id);
        })->count();

      // Remaining to process
      $remaining_count = $total_subscribers - $subscribers_in_list;
    } catch (Exception $e) {
      wpr_fluentcrm_debug_log('Error getting status counts: ' . $e->getMessage());
    }
  }

  $time_since_last = $current_time - $last_batch_time;
  $next_batch_in = max(0, WPR_FLUENTCRM_BATCH_INTERVAL - $time_since_last);

  return [
    'fluentcrm_available' => wpr_fluentcrm_is_available(),
    'target_list_id' => WPR_FLUENTCRM_TARGET_LIST_ID,
    'total_subscribers' => $total_subscribers,
    'processed_count' => $subscribers_in_list,
    'remaining_count' => max(0, $remaining_count),
    'last_batch_time' => $last_batch_time ? date('Y-m-d H:i:s', $last_batch_time) : 'Never',
    'next_batch_in_seconds' => $next_batch_in,
    'next_batch_in_minutes' => round($next_batch_in / 60, 1),
    'can_process_now' => $next_batch_in <= 0,
    'batch_size' => WPR_FLUENTCRM_MAX_BATCH_SIZE,
    'batch_interval_minutes' => WPR_FLUENTCRM_BATCH_INTERVAL / 60
  ];
}

/**
 * Get recent logs
 */
function wpr_fluentcrm_get_logs()
{
  $log_content = get_option(WPR_FLUENTCRM_DEBUG_LOG, '');
  return array_filter(explode("\n", $log_content));
}

/**
 * Reset system (clear processed data and logs)
 */
function wpr_fluentcrm_reset_system()
{
  // Only clear timing and logs - no more processed contacts tracking
  delete_option(WPR_FLUENTCRM_LAST_BATCH_TIME);
  delete_option(WPR_FLUENTCRM_DEBUG_LOG);

  // Clear WordPress cron
  wp_clear_scheduled_hook('wpr_fluentcrm_process_batch_cron');

  wpr_fluentcrm_debug_log('System reset completed - timing and logs cleared');

  return ['success' => true, 'message' => 'System reset successfully'];
}

/**
 * Setup WordPress cron for automatic processing
 */
function wpr_fluentcrm_setup_cron()
{
  if (!wp_next_scheduled('wpr_fluentcrm_process_batch_cron')) {
    // Schedule to run every 5 minutes
    wp_schedule_event(time(), 'wpr_fluentcrm_5min', 'wpr_fluentcrm_process_batch_cron');
    wpr_fluentcrm_debug_log('Cron scheduled for automatic processing');
  }
}

/**
 * Add custom cron interval
 */
function wpr_fluentcrm_add_cron_interval($schedules)
{
  $schedules['wpr_fluentcrm_5min'] = [
    'interval' => 300, // 5 minutes
    'display' => 'WPR FluentCRM Every 5 Minutes'
  ];
  return $schedules;
}
add_filter('cron_schedules', 'wpr_fluentcrm_add_cron_interval');

/**
 * Hook cron to processing function
 */
add_action('wpr_fluentcrm_process_batch_cron', 'wpr_fluentcrm_process_batch');

/**
 * Start the system
 */
function wpr_fluentcrm_start_system($list_id = null)
{
  if ($list_id && $list_id != WPR_FLUENTCRM_TARGET_LIST_ID) {
    wpr_fluentcrm_debug_log("Warning: Requested list ID {$list_id} differs from configured " . WPR_FLUENTCRM_TARGET_LIST_ID);
  }

  if (!wpr_fluentcrm_is_available()) {
    return ['success' => false, 'message' => 'FluentCRM not available'];
  }

  // Setup cron
  wpr_fluentcrm_setup_cron();

  wpr_fluentcrm_debug_log('System started successfully - using FluentCRM native list queries');

  return [
    'success' => true,
    'message' => 'System started successfully',
    'status' => wpr_fluentcrm_get_status()
  ];
}

/**
 * Get all available lists for dropdown
 */
function wpr_fluentcrm_get_available_lists()
{
  if (!wpr_fluentcrm_is_available()) {
    return [];
  }

  try {
    $lists = \FluentCrm\App\Models\Lists::select(['id', 'title'])->get();
    return $lists->toArray();
  } catch (Exception $e) {
    wpr_fluentcrm_debug_log('Error getting lists: ' . $e->getMessage());
    return [];
  }
}

/**
 * Initialize the system on plugin load
 */
function wpr_fluentcrm_init()
{
  // Auto-start the system
  wpr_fluentcrm_start_system();
}

// Hook to initialize when WordPress loads
add_action('init', 'wpr_fluentcrm_init');

// Include admin page if in admin area
if (is_admin()) {
  require_once plugin_dir_path(__FILE__) . 'wpr-fluentcrm-admin.php';
}
