<?php
/**
 * Removes plugin settings and bookkeeping. Generated alt text is kept.
 */
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'aialt_settings' );
delete_post_meta_by_key( '_aialt_error' );
delete_post_meta_by_key( '_aialt_generated' );
wp_clear_scheduled_hook( 'aialt_generate_event' );
