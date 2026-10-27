<?php
/**
 * Plugin Name:       Ausha Podcast
 * Description:       The official Ausha plugin. Embed your podcast player and publish your episodes automatically — always in sync with your show.
 * Version:           1.2.15
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Ausha
 * Author URI:        https://www.ausha.co/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       ausha-podcast
 * Domain Path:       /languages
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'AUSHA_PODCAST_VERSION', '1.2.15' );
define( 'AUSHA_PODCAST_FILE', __FILE__ );
define( 'AUSHA_PODCAST_DIR', plugin_dir_path( __FILE__ ) );
define( 'AUSHA_PODCAST_URL', plugin_dir_url( __FILE__ ) );

require_once AUSHA_PODCAST_DIR . 'includes/class-ausha-feed.php';
require_once AUSHA_PODCAST_DIR . 'includes/class-ausha-player.php';
require_once AUSHA_PODCAST_DIR . 'includes/class-ausha-transcript.php';
require_once AUSHA_PODCAST_DIR . 'includes/class-ausha-cpt.php';
require_once AUSHA_PODCAST_DIR . 'includes/class-ausha-importer.php';
require_once AUSHA_PODCAST_DIR . 'includes/class-ausha-rest.php';
require_once AUSHA_PODCAST_DIR . 'includes/class-ausha-episodes.php';
require_once AUSHA_PODCAST_DIR . 'includes/class-ausha-display.php';
require_once AUSHA_PODCAST_DIR . 'includes/class-ausha-settings.php';

/**
 * Default plugin settings.
 *
 * @return array
 */
function ausha_podcast_default_settings() {
	return array(
		'feed_url'       => '',           // Legacy (pre-1.1) single feed; migrated into 'shows'.
		'shows'          => array(),      // Each: array( 'feed_url', 'language', 'category' ).
		'content_type'   => 'post',           // 'post' or 'ausha_episode'.
		'post_category'  => 0,
		'auto_import'    => 1,
		'import_status'  => 'publish',        // 'publish' or 'draft'.
		'sync_frequency' => 'hourly',         // 'ausha_15min', 'hourly', 'twicedaily', 'daily'.
		'player_color'   => '#751cbf',
		'player_dark'    => 0,
		'import_images'  => 1,
		'import_excerpt' => 1,
		'episode_cover'  => 'small',      // 'theme', 'small' or 'hidden'.
		'show_transcript' => 0,
	);
}

/**
 * Get plugin settings merged with defaults.
 *
 * @return array
 */
function ausha_podcast_get_settings() {
	$settings = get_option( 'ausha_podcast_settings', array() );
	if ( ! is_array( $settings ) ) {
		$settings = array();
	}
	return wp_parse_args( $settings, ausha_podcast_default_settings() );
}

/**
 * Extract the Ausha show ID from a feed URL, or false if the URL is not a valid Ausha feed URL.
 *
 * @param string $url Feed URL.
 * @return string|false
 */
function ausha_podcast_show_id_from_url( $url ) {
	if ( preg_match( '#^https://feed\.ausha\.co/([A-Za-z0-9]+)/?$#', trim( (string) $url ), $m ) ) {
		return $m[1];
	}
	return false;
}

/**
 * The configured shows, normalized: array of
 * array( 'show_id', 'feed_url', 'language', 'category' ), invalid feeds dropped.
 * The legacy single 'feed_url' setting is folded in transparently.
 *
 * @return array[]
 */
function ausha_podcast_get_shows() {
	$settings = ausha_podcast_get_settings();
	$raw      = is_array( $settings['shows'] ) ? $settings['shows'] : array();

	// Legacy single-feed setting (pre-1.1) becomes the first show.
	if ( empty( $raw ) && ! empty( $settings['feed_url'] ) ) {
		$raw = array(
			array(
				'feed_url' => $settings['feed_url'],
				'language' => '',
				'category' => (int) $settings['post_category'],
			),
		);
	}

	$shows = array();
	$seen  = array();
	foreach ( $raw as $show ) {
		if ( ! is_array( $show ) ) {
			continue;
		}
		$feed_url = isset( $show['feed_url'] ) ? $show['feed_url'] : '';
		$show_id  = ausha_podcast_show_id_from_url( $feed_url );
		if ( ! $show_id || isset( $seen[ $show_id ] ) ) {
			continue;
		}
		$seen[ $show_id ] = true;
		$shows[]          = array(
			'show_id'       => $show_id,
			'feed_url'      => 'https://feed.ausha.co/' . $show_id,
			'language'      => isset( $show['language'] ) ? sanitize_key( $show['language'] ) : '',
			'category'      => isset( $show['category'] ) ? (int) $show['category'] : 0,
			// Per-show overrides; '' means "use the global setting".
			'auto_import'   => isset( $show['auto_import'] ) ? (int) $show['auto_import'] : 1,
			'content_type'  => ( isset( $show['content_type'] ) && in_array( $show['content_type'], array( 'post', 'ausha_episode' ), true ) ) ? $show['content_type'] : '',
			'import_status' => ( isset( $show['import_status'] ) && in_array( $show['import_status'], array( 'publish', 'draft' ), true ) ) ? $show['import_status'] : '',
			'player_color'  => isset( $show['player_color'] ) && sanitize_hex_color( $show['player_color'] ) ? $show['player_color'] : '',
			'player_dark'   => ( isset( $show['player_dark'] ) && in_array( (string) $show['player_dark'], array( '0', '1' ), true ) ) ? (string) $show['player_dark'] : '',
		);
	}

	return $shows;
}

/**
 * A configured show by its ID, or the first show when $show_id is empty/unknown.
 *
 * @param string $show_id Ausha show ID.
 * @return array|null
 */
function ausha_podcast_get_show( $show_id = '' ) {
	$shows = ausha_podcast_get_shows();
	foreach ( $shows as $show ) {
		if ( $show['show_id'] === $show_id ) {
			return $show;
		}
	}
	return $shows ? $shows[0] : null;
}

/**
 * Active languages of the multilingual plugin in use (Polylang or WPML),
 * as array( slug => native name ). Empty when the site is monolingual.
 *
 * @return array
 */
function ausha_podcast_active_languages() {
	if ( function_exists( 'pll_languages_list' ) ) {
		$slugs = pll_languages_list( array( 'fields' => 'slug' ) );
		$names = pll_languages_list( array( 'fields' => 'name' ) );
		return is_array( $slugs ) && $slugs ? array_combine( $slugs, $names ) : array();
	}

	$wpml = apply_filters( 'wpml_active_languages', null ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- official WPML API hook.
	if ( is_array( $wpml ) && $wpml ) {
		$out = array();
		foreach ( $wpml as $code => $lang ) {
			$out[ $code ] = isset( $lang['native_name'] ) ? $lang['native_name'] : $code;
		}
		return $out;
	}

	return array();
}

/**
 * Ausha marketing URL with campaign tagging (filterable).
 *
 * @param string $campaign Campaign identifier.
 * @param string $base     Base URL (defaults to the Ausha site).
 * @return string
 */
function ausha_podcast_cta_url( $campaign, $base = 'https://www.ausha.co/' ) {
	$url = add_query_arg(
		array(
			'utm_source'   => 'wordpress-plugin',
			'utm_medium'   => 'plugin',
			'utm_campaign' => $campaign,
		),
		$base
	);
	/**
	 * Filters the Ausha call-to-action URL used in the plugin.
	 *
	 * @param string $url      Tagged URL.
	 * @param string $campaign Campaign identifier.
	 */
	return apply_filters( 'ausha_podcast_cta_url', $url, $campaign );
}

/**
 * Bootstrap.
 */
function ausha_podcast_init() {
	// Bundled French translation, used until a translate.wordpress.org language
	// pack exists (WordPress then prefers the pack in wp-content/languages).
	load_plugin_textdomain( 'ausha-podcast', false, dirname( plugin_basename( AUSHA_PODCAST_FILE ) ) . '/languages' ); // phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound
	Ausha_Cpt::register();
	Ausha_Player::register();
	Ausha_Episodes::register();
	Ausha_Transcript::register();
	Ausha_Display::register();
}
add_action( 'init', 'ausha_podcast_init' );
// Priority 99: Polylang's own option handler runs at 10 and resets the list
// to what is stored in its settings; we must run after it.
add_filter( 'pll_get_post_types', array( 'Ausha_Cpt', 'pll_post_types' ), 99 );

add_action( 'rest_api_init', array( 'Ausha_Rest', 'register_routes' ) );

if ( is_admin() ) {
	Ausha_Settings::init();
	add_action( 'restrict_manage_posts', array( 'Ausha_Cpt', 'admin_filter_dropdown' ) );
	add_action( 'admin_init', array( 'Ausha_Cpt', 'wpml_register_types' ), 20 );
}

Ausha_Importer::init();

/**
 * One-time upgrade routine: attach pre-1.1 episodes to their show term
 * and refresh rewrite rules for the new taxonomy.
 */
function ausha_podcast_maybe_upgrade() {
	if ( version_compare( get_option( 'ausha_podcast_version', '0' ), AUSHA_PODCAST_VERSION, '>=' ) ) {
		return;
	}

	$ids = get_posts(
		array(
			'post_type'      => array( 'post', Ausha_Cpt::POST_TYPE ),
			'post_status'    => 'any',
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'meta_key'       => '_ausha_guid', // phpcs:ignore WordPress.DB.SlowDBQuery
			'tax_query'      => array( // phpcs:ignore WordPress.DB.SlowDBQuery
				array(
					'taxonomy' => Ausha_Cpt::TAXONOMY,
					'operator' => 'NOT EXISTS',
				),
			),
		)
	);
	foreach ( $ids as $post_id ) {
		$show_id = get_post_meta( $post_id, '_ausha_show_id', true );
		if ( ! $show_id ) {
			continue;
		}
		$feed    = Ausha_Feed::fetch( 'https://feed.ausha.co/' . $show_id, true );
		$title   = is_wp_error( $feed ) ? $show_id : $feed['title'];
		$term_id = Ausha_Cpt::show_term( $show_id, $title );
		if ( $term_id ) {
			wp_set_object_terms( $post_id, array( $term_id ), Ausha_Cpt::TAXONOMY );
		}
	}

	// Shows index page at /show/ (the taxonomy rewrite needs a term segment,
	// so the bare /show/ URL resolves to this page). Created once.
	if ( ! get_option( 'ausha_podcast_shows_page' ) && ! get_page_by_path( 'show' ) ) {
		$page_id = wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_name'    => 'show',
				'post_title'   => __( 'Shows', 'ausha-podcast' ),
				'post_content' => '<!-- wp:ausha/shows /-->',
			)
		);
		if ( $page_id && ! is_wp_error( $page_id ) ) {
			update_option( 'ausha_podcast_shows_page', (int) $page_id, false );
		}
	}

	// Pretty term slugs (1.1.6): legacy terms used the lowercased show ID.
	foreach ( ausha_podcast_get_shows() as $show ) {
		$term = Ausha_Cpt::get_show_term( $show['show_id'] );
		if ( ! $term ) {
			continue;
		}
		update_term_meta( $term->term_id, 'ausha_show_id', $show['show_id'] );
		if ( strtolower( $show['show_id'] ) === $term->slug ) {
			wp_update_term(
				$term->term_id,
				Ausha_Cpt::TAXONOMY,
				array( 'slug' => Ausha_Cpt::pretty_slug( $term->name, $show['show_id'] ) )
			);
		}
	}

	flush_rewrite_rules();
	update_option( 'ausha_podcast_version', AUSHA_PODCAST_VERSION );
}
add_action( 'init', 'ausha_podcast_maybe_upgrade', 20 );

/**
 * Custom cron interval (15 minutes).
 *
 * @param array $schedules Cron schedules.
 * @return array
 */
function ausha_podcast_cron_schedules( $schedules ) {
	$schedules['ausha_15min'] = array(
		'interval' => 15 * MINUTE_IN_SECONDS,
		'display'  => __( 'Every 15 minutes', 'ausha-podcast' ),
	);
	return $schedules;
}
add_filter( 'cron_schedules', 'ausha_podcast_cron_schedules' );

/**
 * Activation: schedule sync if configured.
 */
function ausha_podcast_activate() {
	Ausha_Cpt::register();
	flush_rewrite_rules();
	Ausha_Importer::reschedule();
}
register_activation_hook( __FILE__, 'ausha_podcast_activate' );

/**
 * Deactivation: clear scheduled events.
 */
function ausha_podcast_deactivate() {
	// Clears the recurring event and any pending forced/batched follow-ups.
	wp_unschedule_hook( 'ausha_podcast_sync' );
	flush_rewrite_rules();
}
register_deactivation_hook( __FILE__, 'ausha_podcast_deactivate' );
