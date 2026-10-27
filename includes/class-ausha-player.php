<?php
/**
 * Ausha player rendering: Gutenberg block + shortcode.
 *
 * @package Ausha_Podcast
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Ausha_Player {

	/**
	 * Register the block, the shortcode and the player script.
	 */
	public static function register() {
		wp_register_script(
			'ausha-player',
			'https://player.ausha.co/ausha-player.js',
			array(),
			AUSHA_PODCAST_VERSION,
			true
		);

		$block_type = register_block_type(
			AUSHA_PODCAST_DIR . 'blocks/player',
			array(
				'render_callback' => array( __CLASS__, 'render_block' ),
			)
		);

		if ( $block_type && ! empty( $block_type->editor_script_handles ) ) {
			foreach ( $block_type->editor_script_handles as $handle ) {
				wp_set_script_translations( $handle, 'ausha-podcast', AUSHA_PODCAST_DIR . 'languages' );
			}
		}

		add_shortcode( 'ausha_player', array( __CLASS__, 'render_shortcode' ) );
	}

	/**
	 * Render callback for the ausha/player block.
	 *
	 * @param array $attributes Block attributes.
	 * @return string
	 */
	public static function render_block( $attributes ) {
		$attributes = is_array( $attributes ) ? $attributes : array();
		$attributes = wp_parse_args(
			$attributes,
			array(
				'mode'      => 'latest',
				'podcastId' => '',
				'color'     => '',
			)
		);

		return self::render(
			array(
				'mode'       => $attributes['mode'],
				'podcast_id' => $attributes['podcastId'],
				'show_id'    => isset( $attributes['showId'] ) ? $attributes['showId'] : '',
				'color'      => $attributes['color'],
				// When the block does not define "dark", fall back to the global setting.
				'dark'       => array_key_exists( 'dark', $attributes ) ? (bool) $attributes['dark'] : null,
			)
		);
	}

	/**
	 * [ausha_player] shortcode.
	 * Usage: [ausha_player], [ausha_player mode="playlist"], [ausha_player episode="y88MlhGLM64a" color="#ff0000" dark="1"]
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string
	 */
	public static function render_shortcode( $atts ) {
		$atts = shortcode_atts(
			array(
				'mode'    => '',
				'episode' => '',
				'show'    => '',
				'color'   => '',
				'dark'    => '',
			),
			$atts,
			'ausha_player'
		);

		$mode = $atts['mode'];
		if ( '' === $mode ) {
			$mode = $atts['episode'] ? 'episode' : 'latest';
		}

		return self::render(
			array(
				'mode'       => $mode,
				'podcast_id' => $atts['episode'],
				'show_id'    => $atts['show'],
				'color'      => $atts['color'],
				'dark'       => '' === $atts['dark'] ? null : filter_var( $atts['dark'], FILTER_VALIDATE_BOOLEAN ),
			)
		);
	}

	/**
	 * Build the player iframe markup.
	 *
	 * @param array $args {
	 *     @type string    $mode       'latest' (latest episode), 'episode' (a given episode) or 'playlist' (whole show).
	 *     @type string    $podcast_id Ausha episode ID (mode 'episode').
	 *     @type string    $color      Hex color, falls back to the plugin setting.
	 *     @type bool|null $dark       Dark mode, falls back to the plugin setting.
	 * }
	 * @return string
	 */
	public static function render( $args = array() ) {
		$settings = ausha_podcast_get_settings();
		$show     = ausha_podcast_get_show( isset( $args['show_id'] ) ? preg_replace( '/[^A-Za-z0-9]/', '', (string) $args['show_id'] ) : '' );
		$show_id  = $show ? $show['show_id'] : false;

		if ( ! $show_id ) {
			if ( current_user_can( 'manage_options' ) ) {
				return '<p><em>' . esc_html__( 'Ausha Podcast: please set your Ausha RSS feed URL in the plugin settings.', 'ausha-podcast' ) . '</em></p>';
			}
			return '';
		}

		$args = wp_parse_args(
			$args,
			array(
				'mode'       => 'latest',
				'podcast_id' => '',
				'show_id'    => '',
				'color'      => '',
				'dark'       => null,
			)
		);

		$mode       = in_array( $args['mode'], array( 'latest', 'episode', 'playlist' ), true ) ? $args['mode'] : 'latest';
		$podcast_id = preg_replace( '/[^A-Za-z0-9]/', '', (string) $args['podcast_id'] );

		if ( 'episode' === $mode && '' === $podcast_id ) {
			$mode = 'latest';
		}

		// Precedence: explicit block/shortcode value > per-show override > global setting.
		$color = sanitize_hex_color( $args['color'] );
		if ( ! $color && ! empty( $show['player_color'] ) ) {
			$color = sanitize_hex_color( $show['player_color'] );
		}
		if ( ! $color ) {
			$color = sanitize_hex_color( $settings['player_color'] );
		}
		if ( ! $color ) {
			$color = '#751cbf';
		}

		if ( null !== $args['dark'] ) {
			$dark = (bool) $args['dark'];
		} elseif ( isset( $show['player_dark'] ) && '' !== $show['player_dark'] ) {
			$dark = (bool) (int) $show['player_dark'];
		} else {
			$dark = (bool) $settings['player_dark'];
		}

		$player_id = wp_unique_id( 'ausha-wp-' );
		$playlist  = ( 'playlist' === $mode );
		$height    = $playlist ? 420 : 220;

		$query = array(
			'color'     => $color,
			'dark'      => $dark ? 'true' : 'false',
			'multishow' => 'true',
			'playerId'  => $player_id,
			'playlist'  => $playlist ? 'true' : 'false',
			'showId'    => $show_id,
			't'         => 0,
			'v'         => 3,
		);

		if ( 'episode' === $mode ) {
			$query['podcastId'] = $podcast_id;
		}

		ksort( $query );
		$src = 'https://player.ausha.co/?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );

		wp_enqueue_script( 'ausha-player' );

		return sprintf(
			'<div class="ausha-podcast-player"><iframe title="%1$s" loading="lazy" id="%2$s" height="%3$d" style="border: none; width:100%%; height:%3$dpx" src="%4$s"></iframe></div>',
			esc_attr__( 'Ausha Podcast Player', 'ausha-podcast' ),
			esc_attr( $player_id ),
			(int) $height,
			esc_url( $src )
		);
	}
}
