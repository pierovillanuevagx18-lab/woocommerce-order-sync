<?php
/**
 * Removes the settings. Orders keep the record of when they were sent.
 *
 * @package OrderSync
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'order_sync_url' );
delete_option( 'order_sync_secret' );
if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( 'order_sync_send' );
}
