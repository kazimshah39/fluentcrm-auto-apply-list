<?php

/**
 * WPR FluentCRM Admin Page
 * Simple admin interface for the list assignment system
 */

// Prevent direct access
if (!defined('ABSPATH')) {
  exit;
}

/**
 * Add admin menu
 */
function wpr_fluentcrm_add_admin_menu()
{
  add_management_page(
    'WPR FluentCRM Manager',
    'WPR FluentCRM',
    'manage_options',
    'wpr-fluentcrm',
    'wpr_fluentcrm_admin_page'
  );
}
add_action('admin_menu', 'wpr_fluentcrm_add_admin_menu');

/**
 * Handle admin actions
 */
function wpr_fluentcrm_handle_admin_actions()
{
  if (!current_user_can('manage_options')) {
    return;
  }

  if (!isset($_POST['wpr_fluentcrm_nonce']) || !wp_verify_nonce($_POST['wpr_fluentcrm_nonce'], 'wpr_fluentcrm_action')) {
    return;
  }

  $action = sanitize_text_field($_POST['action']);
  $message = '';
  $type = 'success';

  switch ($action) {
    case 'process_batch':
      $result = wpr_fluentcrm_process_batch();
      if ($result['success']) {
        $message = "Batch processed successfully! {$result['processed']} out of {$result['total_in_batch']} subscribers added to the target list.";
      } else {
        $message = $result['message'];
        $type = 'error';
      }
      break;

    case 'start_system':
      $result = wpr_fluentcrm_start_system();
      if ($result['success']) {
        $message = "System started successfully!";
      } else {
        $message = $result['message'];
        $type = 'error';
      }
      break;

    case 'reset_system':
      $result = wpr_fluentcrm_reset_system();
      if ($result['success']) {
        $message = "System reset successfully! Processing can now restart from the beginning.";
      } else {
        $message = $result['message'];
        $type = 'error';
      }
      break;

    case 'clear_logs':
      delete_option(WPR_FLUENTCRM_DEBUG_LOG);
      $message = "Debug logs cleared successfully!";
      break;
  }

  if ($message) {
    add_settings_error('wpr_fluentcrm_messages', 'wpr_fluentcrm_message', $message, $type);
  }
}
add_action('admin_init', 'wpr_fluentcrm_handle_admin_actions');

/**
 * Admin page content
 */
function wpr_fluentcrm_admin_page()
{
  $status = wpr_fluentcrm_get_status();
  $logs = wpr_fluentcrm_get_logs();
  $recent_logs = array_slice($logs, -10); // Show last 10 logs
  $available_lists = wpr_fluentcrm_get_available_lists();
?>
  <div class="wrap">
    <h1>WPR FluentCRM List Assignment Manager</h1>
    <p><em>Automatically adds subscribers to your target list.</em></p>

    <?php settings_errors('wpr_fluentcrm_messages'); ?>

    <div class="wpr-fluentcrm-admin" style="display: grid; grid-template-columns: 2fr 1fr; gap: 20px; margin-top: 20px;">

      <!-- Main Content -->
      <div class="main-content">

        <!-- System Status -->
        <div class="postbox">
          <h2 class="hndle">System Status</h2>
          <div class="inside">
            <table class="widefat">

              <tr>
                <td><strong>Target List ID:</strong></td>
                <td><?php echo esc_html($status['target_list_id']); ?></td>
              </tr>
              <tr>
                <td><strong>Total Subscribers:</strong></td>
                <td><?php echo number_format($status['total_subscribers']); ?></td>
              </tr>
              <tr>
                <td><strong>In Target List:</strong></td>
                <td><?php echo number_format($status['processed_count']); ?></td>
              </tr>
              <tr>
                <td><strong>Not Yet in List:</strong></td>
                <td>
                  <strong style="color: <?php echo $status['remaining_count'] > 0 ? '#d63638' : '#00a32a'; ?>;">
                    <?php echo number_format($status['remaining_count']); ?>
                  </strong>
                </td>
              </tr>
              <tr>
                <td><strong>Progress:</strong></td>
                <td>
                  <?php
                  $progress = $status['total_subscribers'] > 0 ? ($status['processed_count'] / $status['total_subscribers']) * 100 : 0;
                  ?>
                  <div class="progress-bar" style="background: #f0f0f0; height: 20px; border-radius: 10px; overflow: hidden; margin-bottom: 5px;">
                    <div style="background: #0073aa; height: 100%; width: <?php echo $progress; ?>%; transition: width 0.3s;"></div>
                  </div>
                  <small><?php echo round($progress, 1); ?>% complete (<?php echo number_format($status['processed_count']); ?> of <?php echo number_format($status['total_subscribers']); ?>)</small>
                </td>
              </tr>
              <tr>
                <td><strong>Last Batch:</strong></td>
                <td><?php echo esc_html($status['last_batch_time']); ?></td>
              </tr>
              <tr>
                <td><strong>Next Batch:</strong></td>
                <td>
                  <?php if ($status['can_process_now']): ?>
                    <span style="color: green; font-weight: bold;">✓ Ready to process</span>
                  <?php else: ?>
                    <span style="color: orange;">⏱ In <?php echo $status['next_batch_in_minutes']; ?> minutes</span>
                  <?php endif; ?>
                </td>
              </tr>
            </table>
          </div>
        </div>

        <!-- Actions -->
        <div class="postbox">
          <h2 class="hndle">Actions</h2>
          <div class="inside">
            <form method="post" style="display: inline-block; margin-right: 10px;">
              <?php wp_nonce_field('wpr_fluentcrm_action', 'wpr_fluentcrm_nonce'); ?>
              <input type="hidden" name="action" value="process_batch">
              <button type="submit" class="button button-primary" <?php echo !$status['can_process_now'] ? 'disabled' : ''; ?>>
                <?php if ($status['remaining_count'] > 0): ?>
                  Process Batch Now (<?php echo min($status['remaining_count'], WPR_FLUENTCRM_MAX_BATCH_SIZE); ?> contacts)
                <?php else: ?>
                  All Subscribers Processed
                <?php endif; ?>
              </button>
            </form>

            <form method="post" style="display: inline-block; margin-right: 10px;">
              <?php wp_nonce_field('wpr_fluentcrm_action', 'wpr_fluentcrm_nonce'); ?>
              <input type="hidden" name="action" value="start_system">
              <button type="submit" class="button">
                Restart System
              </button>
            </form>

            <form method="post" style="display: inline-block; margin-right: 10px;" onsubmit="return confirm('Are you sure? This will reset timing and logs (but won\'t remove subscribers from lists).')">
              <?php wp_nonce_field('wpr_fluentcrm_action', 'wpr_fluentcrm_nonce'); ?>
              <input type="hidden" name="action" value="reset_system">
              <button type="submit" class="button button-secondary">
                Reset System
              </button>
            </form>

            <form method="post" style="display: inline-block;">
              <?php wp_nonce_field('wpr_fluentcrm_action', 'wpr_fluentcrm_nonce'); ?>
              <input type="hidden" name="action" value="clear_logs">
              <button type="submit" class="button">
                Clear Logs
              </button>
            </form>
          </div>
        </div>

        <!-- Recent Activity Logs -->
        <div class="postbox">
          <h2 class="hndle">Recent Activity (Last 10 entries)</h2>
          <div class="inside">
            <?php if (empty($recent_logs)): ?>
              <p><em>No activity logs yet.</em></p>
            <?php else: ?>
              <div class="log-container" style="background: #f9f9f9; padding: 10px; border-radius: 5px; max-height: 300px; overflow-y: auto; font-family: monospace; font-size: 12px;">
                <?php foreach (array_reverse($recent_logs) as $log): ?>
                  <div style="margin-bottom: 5px; padding: 3px 0; border-bottom: 1px solid #eee;">
                    <?php echo esc_html($log); ?>
                  </div>
                <?php endforeach; ?>
              </div>
            <?php endif; ?>
          </div>
        </div>
      </div>

      <!-- Sidebar -->
      <div class="sidebar">

        <!-- Configuration -->
        <div class="postbox">
          <h2 class="hndle">Configuration</h2>
          <div class="inside">
            <table class="widefat">
              <tr>
                <td><strong>Batch Size:</strong></td>
                <td><?php echo WPR_FLUENTCRM_MAX_BATCH_SIZE; ?> contacts</td>
              </tr>
              <tr>
                <td><strong>Batch Interval:</strong></td>
                <td><?php echo WPR_FLUENTCRM_BATCH_INTERVAL / 60; ?> minutes</td>
              </tr>

            </table>
            <p><small><em>To change batch size/interval, edit the constants in the main PHP file.</em></small></p>
          </div>
        </div>

        <!-- Available Lists -->
        <?php if (!empty($available_lists)): ?>
          <div class="postbox">
            <h2 class="hndle">Available Lists</h2>
            <div class="inside">
              <ul style="margin: 0;">
                <?php foreach ($available_lists as $list): ?>
                  <li style="padding: 5px 0; border-bottom: 1px solid #eee;">
                    <strong>ID:</strong> <?php echo esc_html($list['id']); ?> -
                    <?php echo esc_html($list['title']); ?>
                    <?php if ($list['id'] == $status['target_list_id']): ?>
                      <span style="color: green; font-weight: bold;"> (🎯 Target)</span>
                    <?php endif; ?>
                  </li>
                <?php endforeach; ?>
              </ul>
            </div>
          </div>
        <?php endif; ?>

      </div>
    </div>
  </div>

  <style>
    .status-indicator.online {
      color: green;
      font-weight: bold;
    }

    .status-indicator.offline {
      color: red;
      font-weight: bold;
    }

    .widefat td {
      padding: 8px;
    }

    .postbox {
      margin-bottom: 20px;
    }

    .postbox .hndle {
      padding: 10px 15px;
      margin: 0;
      border-bottom: 1px solid #ddd;
    }

    .postbox .inside {
      padding: 15px;
    }

    .button:disabled {
      opacity: 0.5;
      cursor: not-allowed;
    }

    @media (max-width: 768px) {
      .wpr-fluentcrm-admin {
        grid-template-columns: 1fr !important;
      }
    }
  </style>

  <script>
    // Auto-refresh every 30 seconds
    setTimeout(function() {
      location.reload();
    }, 30000);
  </script>
  <?php
}

/**
 * Add admin notices for important information
 */
function wpr_fluentcrm_admin_notices()
{
  $screen = get_current_screen();
  if ($screen->id !== 'tools_page_wpr-fluentcrm') {
    return;
  }

  if (!wpr_fluentcrm_is_available()) {
  ?>
    <div class="notice notice-warning">
      <p><strong>WPR FluentCRM:</strong> FluentCRM plugin is not available. Please make sure it's installed and activated.</p>
    </div>
<?php
  }
}
add_action('admin_notices', 'wpr_fluentcrm_admin_notices');
