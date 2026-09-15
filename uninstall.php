<?php
/**
 * Cleanup on uninstall. Imported episodes and their images are kept:
 * removing the plugin must never delete the user's content.
 *
 * @package Ausha_Podcast
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// Per-show feed caches (before the settings are deleted).
$ausha_settings = get_option( 'ausha_podcast_settings' );
if ( is_array( $ausha_settings ) && ! empty( $ausha_settings['shows'] ) && is_array( $ausha_settings['shows'] ) ) {
	foreach ( $ausha_settings['shows'] as $ausha_show ) {
		if ( is_array( $ausha_show ) && ! empty( $ausha_show['feed_url'] ) && preg_match( '#feed\\.ausha\\.co/([A-Za-z0-9]+)#', $ausha_show['feed_url'], $ausha_m ) ) {
			delete_transient( 'ausha_podcast_feed_cache_' . $ausha_m[1] );
		}
	}
}
delete_transient( 'ausha_podcast_feed_cache' );

delete_option( 'ausha_podcast_settings' );
delete_option( 'ausha_podcast_last_sync' );
delete_option( 'ausha_podcast_version' );
delete_option( 'ausha_podcast_wpml_backfill' );
delete_option( 'ausha_podcast_shows_page' );
delete_option( 'ausha_podcast_sync_lock' );

wp_unschedule_hook( 'ausha_podcast_sync' );
