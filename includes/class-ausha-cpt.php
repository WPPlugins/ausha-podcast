<?php
/**
 * "Episode" custom post type.
 *
 * @package Ausha_Podcast
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Ausha_Cpt {

	const POST_TYPE = 'ausha_episode';
	const TAXONOMY  = 'ausha_show';

	/**
	 * Register the custom post type.
	 *
	 * The post type is always registered (so existing episodes keep working
	 * if the user switches the import target back to regular posts).
	 */
	public static function register() {
		// Registered first: the CPT permastruct below uses its %ausha_show% tag.
		register_taxonomy(
			self::TAXONOMY,
			array( 'post', self::POST_TYPE ),
			array(
				'labels'            => array(
					'name'          => __( 'Shows', 'ausha-podcast' ),
					'singular_name' => __( 'Show', 'ausha-podcast' ),
				),
				'public'            => true,
				'hierarchical'      => false,
				'show_admin_column' => true,
				'show_in_rest'      => true,
				'rewrite'           => array( 'slug' => 'show', 'with_front' => false ),
			)
		);

		add_filter( 'post_type_link', array( __CLASS__, 'episode_permalink' ), 10, 2 );

		register_post_type(
			self::POST_TYPE,
			array(
				'labels'       => array(
					'name'               => __( 'Episodes', 'ausha-podcast' ),
					'singular_name'      => __( 'Episode', 'ausha-podcast' ),
					'add_new_item'       => __( 'Add New Episode', 'ausha-podcast' ),
					'edit_item'          => __( 'Edit Episode', 'ausha-podcast' ),
					'new_item'           => __( 'New Episode', 'ausha-podcast' ),
					'view_item'          => __( 'View Episode', 'ausha-podcast' ),
					'search_items'       => __( 'Search Episodes', 'ausha-podcast' ),
					'not_found'          => __( 'No episodes found.', 'ausha-podcast' ),
					'not_found_in_trash' => __( 'No episodes found in Trash.', 'ausha-podcast' ),
					'all_items'          => __( 'All Episodes', 'ausha-podcast' ),
				),
				'description'  => __( 'Podcast episodes imported from Ausha.', 'ausha-podcast' ),
				'public'       => true,
				'menu_icon'    => 'dashicons-microphone',
				'menu_position' => 21,
				'has_archive'  => 'episodes',
				'rewrite'      => array( 'slug' => 'show/%ausha_show%/episode', 'with_front' => false ),
				'show_in_rest' => true,
				'supports'     => array( 'title', 'editor', 'thumbnail', 'excerpt', 'custom-fields', 'comments' ),
			)
		);

	}

	/**
	 * Fill the %ausha_show% token of episode permalinks with the show slug.
	 *
	 * @param string  $post_link Permalink.
	 * @param WP_Post $post      Post.
	 * @return string
	 */
	public static function episode_permalink( $post_link, $post ) {
		if ( self::POST_TYPE !== $post->post_type || false === strpos( $post_link, '%ausha_show%' ) ) {
			return $post_link;
		}
		$terms = get_the_terms( $post, self::TAXONOMY );
		if ( $terms && ! is_wp_error( $terms ) ) {
			$slug = $terms[0]->slug;
		} else {
			// Episode without a show (edge case): borrow the first configured
			// show's slug so the permalink still resolves.
			$shows = ausha_podcast_get_shows();
			$term  = $shows ? self::get_show_term( $shows[0]['show_id'] ) : null;
			$slug  = $term ? $term->slug : 'episodes';
		}
		return str_replace( '%ausha_show%', $slug, $post_link );
	}

	/**
	 * "Filter by show" dropdown on the Episodes and Posts admin lists.
	 *
	 * @param string $post_type Current screen post type.
	 */
	public static function admin_filter_dropdown( $post_type ) {
		if ( ! in_array( $post_type, array( 'post', self::POST_TYPE ), true ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only filter state.
		$selected = isset( $_GET[ self::TAXONOMY ] ) && is_string( $_GET[ self::TAXONOMY ] ) ? sanitize_key( wp_unslash( $_GET[ self::TAXONOMY ] ) ) : '';
		wp_dropdown_categories(
			array(
				'taxonomy'        => self::TAXONOMY,
				'name'            => self::TAXONOMY,
				'value_field'     => 'slug',
				'selected'        => $selected,
				'show_option_all' => __( 'All shows', 'ausha-podcast' ),
				'hide_empty'      => true,
				'hide_if_empty'   => true,
			)
		);
	}

	/**
	 * Make sure WPML treats episodes as translatable ("display as
	 * translated") even when it missed or cached wpml-config.xml.
	 * Only fills the settings when the admin has not chosen a mode yet.
	 */
	public static function wpml_register_types() {
		if ( ! defined( 'ICL_SITEPRESS_VERSION' ) ) {
			return;
		}
		global $sitepress;
		if ( ! $sitepress || ! method_exists( $sitepress, 'get_setting' ) ) {
			return;
		}
		$sync = (array) $sitepress->get_setting( 'custom_posts_sync_option', array() );
		if ( ! isset( $sync[ self::POST_TYPE ] ) ) {
			$sync[ self::POST_TYPE ] = 2; // 2 = translatable, display as translated.
			$sitepress->set_setting( 'custom_posts_sync_option', $sync, true );
		}
		$tax = (array) $sitepress->get_setting( 'taxonomies_sync_option', array() );
		if ( ! isset( $tax[ self::TAXONOMY ] ) ) {
			$tax[ self::TAXONOMY ] = 0; // Shows are not translated.
			$sitepress->set_setting( 'taxonomies_sync_option', $tax, true );
		}

		// One-time backfill: episodes imported before WPML knew the type
		// have no language and are invisible in language-filtered lists.
		if ( get_option( 'ausha_podcast_wpml_backfill' ) ) {
			return;
		}
		global $wpdb;
		// Direct SQL: WPML filters WP_Query by language, which would hide the
		// very posts we are trying to backfill (they have no language yet).
		$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time migration, language-filter-proof.
			$wpdb->prepare(
				"SELECT pm.post_id FROM {$wpdb->postmeta} pm
				 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				 WHERE pm.meta_key = '_ausha_guid' AND p.post_type IN ( %s, %s )",
				'post',
				self::POST_TYPE
			)
		);
		$shows = ausha_podcast_get_shows();
		$langs = wp_list_pluck( $shows, 'language', 'show_id' );
		foreach ( $ids as $post_id ) {
			$current = apply_filters(
				'wpml_element_language_code', // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- official WPML API hook.
				null,
				array(
					'element_id'   => $post_id,
					'element_type' => 'post_' . get_post_type( $post_id ),
				)
			);
			if ( $current ) {
				continue;
			}
			$show_id = get_post_meta( $post_id, '_ausha_show_id', true );
			Ausha_Importer::set_post_language(
				$post_id,
				isset( $langs[ $show_id ] ) ? $langs[ $show_id ] : '',
				get_post_type( $post_id )
			);
		}
		update_option( 'ausha_podcast_wpml_backfill', 1, false );
	}

	/**
	 * Declare the episode post type as translatable to Polylang.
	 * (WPML reads wpml-config.xml instead.)
	 *
	 * @param array $post_types Translatable post types.
	 * @return array
	 */
	public static function pll_post_types( $post_types ) {
		$post_types[ self::POST_TYPE ] = self::POST_TYPE;
		return $post_types;
	}

	/**
	 * Pretty term slug from a show title: the part before the first
	 * separator ("Tips - Conseils…" => "tips"), sanitized.
	 *
	 * @param string $title   Show title.
	 * @param string $show_id Fallback.
	 * @return string
	 */
	public static function pretty_slug( $title, $show_id ) {
		$parts = preg_split( '/\s+[\-\x{2013}|:\x{2022}]\s+/u', (string) $title );
		$short = trim( $parts ? $parts[0] : '' );
		if ( '' === $short ) {
			$short = (string) $title;
		}
		$slug = sanitize_title( wp_trim_words( $short, 8, '' ) );
		return $slug ? $slug : strtolower( $show_id );
	}

	/**
	 * The taxonomy term of a show, found by its Ausha show ID (term meta),
	 * with a fallback on the legacy ID-based slug.
	 *
	 * @param string $show_id Ausha show ID.
	 * @return WP_Term|null
	 */
	public static function get_show_term( $show_id ) {
		$terms = get_terms(
			array(
				'taxonomy'   => self::TAXONOMY,
				'hide_empty' => false,
				'number'     => 1,
				'meta_key'   => 'ausha_show_id', // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value' => $show_id, // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);
		if ( $terms && ! is_wp_error( $terms ) ) {
			return $terms[0];
		}
		$legacy = get_term_by( 'slug', strtolower( $show_id ), self::TAXONOMY );
		return $legacy ? $legacy : null;
	}

	/**
	 * Get (or create) the taxonomy term of a show.
	 *
	 * @param string $show_id    Ausha show ID (stored as term meta).
	 * @param string $show_title Show title from the feed.
	 * @return int Term ID, or 0.
	 */
	public static function show_term( $show_id, $show_title ) {
		$term = self::get_show_term( $show_id );
		if ( $term ) {
			update_term_meta( $term->term_id, 'ausha_show_id', $show_id );
			return (int) $term->term_id;
		}
		// Two shows can share a title: a slug already taken gets a "-2" suffix,
		// otherwise wp_insert_term() refuses the duplicate name (term_exists).
		$slug    = wp_unique_term_slug(
			self::pretty_slug( $show_title, $show_id ),
			(object) array(
				'taxonomy' => self::TAXONOMY,
				'parent'   => 0,
			)
		);
		$created = wp_insert_term(
			$show_title ? $show_title : $show_id,
			self::TAXONOMY,
			array( 'slug' => $slug )
		);
		if ( is_wp_error( $created ) ) {
			return 0;
		}
		update_term_meta( $created['term_id'], 'ausha_show_id', $show_id );
		return (int) $created['term_id'];
	}
}
