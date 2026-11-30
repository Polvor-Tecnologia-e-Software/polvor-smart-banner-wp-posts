<?php
/**
 * Removes the plugin options when the plugin is deleted from the admin.
 * Shortcodes already written into posts are kept and simply render nothing.
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

delete_option('polvor_wp_posts_settings');
delete_option('polvor_wp_posts_version');
delete_option('polvor_wp_posts_autoload_optimized');
