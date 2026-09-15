<?php
/**
 * Episode transcript rendering.
 *
 * Ausha exposes the transcript of an episode in the RSS feed via
 * <podcast:transcript url="…" type="text/vtt">. The importer stores that URL
 * in post meta and appends an ausha/transcript dynamic block to the content.
 * Whether transcripts are actually displayed is a global plugin setting, so
 * turning it off hides them everywhere without touching the posts.
 *
 * @package Ausha_Podcast
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Ausha_Transcript {

	const META_URL  = '_ausha_transcript_url';
	const META_TEXT = '_ausha_transcript_text';

	/**
	 * Register the dynamic block and the shortcode.
	 */
	public static function register() {
		register_block_type(
			'ausha/transcript',
			array(
				'api_version'     => 3,
				'title'           => __( 'Ausha Transcript', 'ausha-podcast' ),
				'render_callback' => array( __CLASS__, 'render_block' ),
				'supports'        => array( 'html' => false ),
			)
		);

		add_shortcode( 'ausha_transcript', array( __CLASS__, 'render_block' ) );
	}

	/**
	 * Render the transcript of the current post, if enabled and available.
	 *
	 * @return string
	 */
	public static function render_block() {
		$settings = ausha_podcast_get_settings();
		if ( empty( $settings['show_transcript'] ) ) {
			return '';
		}

		$post_id = get_the_ID();
		if ( ! $post_id ) {
			return '';
		}

		$url = get_post_meta( $post_id, self::META_URL, true );
		if ( ! $url ) {
			return '';
		}

		$text = self::get_transcript_text( $post_id, $url );
		if ( '' === $text ) {
			return '';
		}

		$paragraphs = '';
		foreach ( explode( "\n\n", $text ) as $paragraph ) {
			$paragraph = trim( $paragraph );
			if ( '' !== $paragraph ) {
				$paragraphs .= '<p>' . esc_html( $paragraph ) . '</p>';
			}
		}

		return sprintf(
			'<details class="ausha-podcast-transcript" style="margin:1.5em 0;border:1px solid rgba(128,128,128,.35);border-radius:8px;padding:.75em 1em;">' .
			'<summary style="cursor:pointer;font-weight:600;">%s</summary>' .
			'<div class="ausha-podcast-transcript__content" style="margin-top:.75em;">%s</div>' .
			'</details>',
			esc_html__( 'Episode transcript', 'ausha-podcast' ),
			$paragraphs
		);
	}

	/**
	 * Get the plain-text transcript for a post, fetching and caching it on first use.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $url     Transcript file URL.
	 * @return string
	 */
	public static function get_transcript_text( $post_id, $url ) {
		$cached = get_post_meta( $post_id, self::META_TEXT, true );
		if ( is_string( $cached ) && '' !== $cached ) {
			return 'none' === $cached ? '' : $cached;
		}

		// Only fetch transcripts from Ausha, and remember failures for an
		// hour so a broken URL cannot add a blocking request to every view.
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		if ( ! preg_match( '/(^|\.)ausha\.co$/i', $host ) || get_transient( 'ausha_transcript_fail_' . $post_id ) ) {
			return '';
		}

		$response = wp_remote_get( $url, array( 'timeout' => 15 ) );
		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			set_transient( 'ausha_transcript_fail_' . $post_id, 1, HOUR_IN_SECONDS );
			return '';
		}

		$text = self::vtt_to_text( wp_remote_retrieve_body( $response ) );

		// Cache the result; "none" marks a fetched-but-empty transcript so we do not retry on every view.
		update_post_meta( $post_id, self::META_TEXT, '' === $text ? 'none' : $text );

		return $text;
	}

	/**
	 * Convert a WebVTT (or SRT) document into readable plain text.
	 *
	 * @param string $vtt Raw VTT content.
	 * @return string Paragraphs separated by blank lines.
	 */
	public static function vtt_to_text( $vtt ) {
		$lines     = preg_split( '/\r\n|\r|\n/', (string) $vtt );
		$fragments = array();
		$previous  = '';

		foreach ( $lines as $line ) {
			$line = trim( $line );

			if (
				'' === $line ||
				0 === strpos( $line, 'WEBVTT' ) ||
				0 === strpos( $line, 'NOTE' ) ||
				0 === strpos( $line, 'STYLE' ) ||
				0 === strpos( $line, 'REGION' ) ||
				false !== strpos( $line, '-->' ) ||
				preg_match( '/^\d+$/', $line )
			) {
				continue;
			}

			// Strip inline cue tags such as <v Speaker>, <b> or <00:00:01.000>.
			$line = trim( preg_replace( '/<[^>]*>/', '', $line ) );

			// Rolling captions often repeat the previous line: skip duplicates.
			if ( '' === $line || $line === $previous ) {
				continue;
			}

			$fragments[] = $line;
			$previous    = $line;
		}

		if ( ! $fragments ) {
			return '';
		}

		// Group the cue fragments into paragraphs of a readable length.
		$paragraphs = array();
		$current    = '';
		foreach ( $fragments as $fragment ) {
			$current .= ( '' === $current ? '' : ' ' ) . $fragment;
			if ( strlen( $current ) > 500 && preg_match( '/[.!?…]$/u', $fragment ) ) {
				$paragraphs[] = $current;
				$current      = '';
			}
		}
		if ( '' !== $current ) {
			$paragraphs[] = $current;
		}

		return implode( "\n\n", $paragraphs );
	}
}
