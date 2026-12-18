<?php
/**
 * Uninstall: drops the plugin's storage tables and deletes the records
 * of who wrote what that it saved with revisions.
 *
 * WordPress runs this file when the plugin is DELETED from the plugins
 * screen (never on deactivation, which leaves the tables, every room
 * and every record alone). On multisite every site's tables and records
 * go, because the plugin may have been active on any of them.
 *
 * @package WPRealTimeCollaboration
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/includes/storage/class-wp-rtc-table-schema.php';
require_once __DIR__ . '/includes/server/class-wp-rtc-revision-authorship.php';

if ( is_multisite() ) {
	WP_RTC_Table_Schema::for_each_site( array( 'WP_RTC_Revision_Authorship', 'delete_all' ) );
	WP_RTC_Table_Schema::drop_network();
} else {
	WP_RTC_Revision_Authorship::delete_all();
	WP_RTC_Table_Schema::drop();
}
