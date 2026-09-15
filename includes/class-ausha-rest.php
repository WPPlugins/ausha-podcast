<?php
/**
 * REST endpoints used by the block editor.
 *
 * @package Ausha_Podcast
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Ausha_Rest {

	/**
	 * Register the /ausha/v1/episodes route.
	 */
	public static function register_routes() {
		register_rest_route(
			'ausha/v1',
			'/episodes',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'get_episodes' ),
				'permission_callback' => function () {
					return current_user_can( 'edit_posts' );
				},
			)
		);
	}

	/**
	 * List the episodes of the configured feed (for the block editor dropdown).
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public static function get_episodes( $request = null ) {
		$settings = ausha_podcast_get_settings();
		$shows    = ausha_podcast_get_shows();

		if ( ! $shows ) {
			return new WP_Error(
				'ausha_no_feed',
				__( 'No Ausha feed configured. Please set your Ausha RSS feed URL in the plugin settings.', 'ausha-podcast' ),
				array( 'status' => 400 )
			);
		}

		// Show IDs are case-sensitive: do not use sanitize_key() here.
		$requested = '';
		if ( $request instanceof WP_REST_Request && is_string( $request->get_param( 'show' ) ) ) {
			$requested = preg_replace( '/[^A-Za-z0-9]/', '', $request->get_param( 'show' ) );
		}
		$show      = ausha_podcast_get_show( $requested );

		$feed = Ausha_Feed::fetch( $show['feed_url'], true );
		if ( is_wp_error( $feed ) ) {
			$feed->add_data( array( 'status' => 502 ) );
			return $feed;
		}

		// Titles of every configured show, for the editor's show selector.
		$show_list = array();
		foreach ( $shows as $s ) {
			if ( $s['show_id'] === $feed['show_id'] ) {
				$title = $feed['title'];
			} else {
				$other = Ausha_Feed::fetch( $s['feed_url'], true );
				$title = is_wp_error( $other ) ? $s['show_id'] : $other['title'];
			}
			$show_list[] = array(
				'showId' => $s['show_id'],
				'title'  => $title,
			);
		}

		$episodes = array();
		foreach ( $feed['episodes'] as $episode ) {
			$episodes[] = array(
				'podcastId' => $episode['podcast_id'],
				'title'     => $episode['title'],
				'date'      => $episode['timestamp'] ? gmdate( 'Y-m-d', $episode['timestamp'] ) : '',
			);
		}

		return rest_ensure_response(
			array(
				'showId'    => $feed['show_id'],
				'showTitle' => $feed['title'],
				'shows'     => $show_list,
				'episodes'  => $episodes,
				// Global player settings, so the block editor can show the
				// effective values when a block does not override them.
				'defaults'  => array(
					'playerColor' => $settings['player_color'],
					'playerDark'  => (bool) $settings['player_dark'],
				),
			)
		);
	}
}
