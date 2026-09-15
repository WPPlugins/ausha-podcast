<?php
/**
 * Front-end display tweaks for imported episode pages.
 *
 * @package Ausha_Podcast
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Ausha_Display {

	/**
	 * Hook everything up.
	 */
	public static function register() {
		add_filter( 'body_class', array( __CLASS__, 'body_class' ) );
		add_filter( 'post_thumbnail_html', array( __CLASS__, 'filter_thumbnail' ), 10, 2 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_styles' ) );
	}

	/**
	 * Whether the current main query is a single imported episode.
	 *
	 * @return bool
	 */
	public static function is_single_episode() {
		return is_singular() && (bool) get_post_meta( get_queried_object_id(), '_ausha_guid', true );
	}

	/**
	 * Scope our CSS with a body class on single episode pages.
	 *
	 * @param array $classes Body classes.
	 * @return array
	 */
	public static function body_class( $classes ) {
		if ( self::is_single_episode() ) {
			$classes[] = 'ausha-single-episode';
		}
		return $classes;
	}

	/**
	 * Remove the featured image on single episode pages when the cover
	 * setting is "hidden". Lists and archives keep their thumbnails.
	 *
	 * @param string $html    Thumbnail HTML.
	 * @param int    $post_id Post the thumbnail belongs to.
	 * @return string
	 */
	public static function filter_thumbnail( $html, $post_id ) {
		if ( ! self::is_single_episode() || get_queried_object_id() !== (int) $post_id ) {
			return $html;
		}
		$settings = ausha_podcast_get_settings();
		return ( 'hidden' === $settings['episode_cover'] ) ? '' : $html;
	}

	/**
	 * Reduced, centered, uncropped cover on single episode pages when the
	 * cover setting is "small".
	 */
	public static function enqueue_styles() {
		if ( ! self::is_single_episode() ) {
			return;
		}
		$settings = ausha_podcast_get_settings();
		if ( 'small' !== $settings['episode_cover'] ) {
			return;
		}

		wp_register_style( 'ausha-podcast-episode', false, array(), AUSHA_PODCAST_VERSION );
		wp_enqueue_style( 'ausha-podcast-episode' );
		// aspect-ratio must win over the inline style some block themes set
		// (e.g. Twenty Twenty-Five forces 3/2, which crops square artwork).
		wp_add_inline_style(
			'ausha-podcast-episode',
			'.ausha-single-episode .wp-block-post-featured-image,
			.ausha-single-episode .post-thumbnail {
				max-width: min(320px, 100%);
				margin-left: auto;
				margin-right: auto;
				aspect-ratio: auto !important;
			}
			.ausha-single-episode .wp-block-post-featured-image img,
			.ausha-single-episode .post-thumbnail img {
				width: 100%;
				height: auto;
				aspect-ratio: auto !important;
				object-fit: contain;
				border-radius: 12px;
			}'
		);
	}
}
