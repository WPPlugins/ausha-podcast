<?php
/**
 * Classic WordPress list table for the connected Ausha shows.
 *
 * @package Ausha_Podcast
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

class Ausha_Shows_Table extends WP_List_Table {

	/**
	 * Prepared rows.
	 *
	 * @var array[]
	 */
	protected $rows;

	/**
	 * Whether a multilingual plugin is active.
	 *
	 * @var bool
	 */
	protected $has_languages;

	/**
	 * @param array[] $rows          Prepared show rows.
	 * @param bool    $has_languages Whether to display the language column.
	 */
	public function __construct( $rows, $has_languages ) {
		parent::__construct(
			array(
				'singular' => 'show',
				'plural'   => 'shows',
				'ajax'     => false,
			)
		);
		$this->rows          = $rows;
		$this->has_languages = $has_languages;
	}

	public function get_columns() {
		$columns = array(
			'cover'    => '',
			'title'    => __( 'Show', 'ausha-podcast' ),
			'show_id'  => __( 'Show ID', 'ausha-podcast' ),
			'episodes' => __( 'Episodes', 'ausha-podcast' ),
		);
		if ( $this->has_languages ) {
			$columns['language'] = __( 'Language', 'ausha-podcast' );
		}
		$columns['category'] = __( 'Blog post category', 'ausha-podcast' );
		return $columns;
	}

	public function prepare_items() {
		$this->_column_headers = array( $this->get_columns(), array(), array() );
		$this->items           = $this->rows;
	}

	public function column_cover( $item ) {
		if ( ! $item['image'] ) {
			return '';
		}
		return sprintf( '<img src="%s" alt="" width="40" height="40" style="border-radius:6px;display:block;" />', esc_url( $item['image'] ) );
	}

	public function column_title( $item ) {
		$edit_url = add_query_arg(
			array(
				'page' => Ausha_Settings::PAGE,
				'edit' => $item['show_id'],
			),
			admin_url( 'admin.php' )
		);

		$remove_url = wp_nonce_url(
			add_query_arg(
				array(
					'action'      => 'ausha_save_show',
					'show_id'     => $item['show_id'],
					'remove_show' => 1,
				),
				admin_url( 'admin-post.php' )
			),
			'ausha_save_show'
		);

		$term = Ausha_Cpt::get_show_term( $item['show_id'] );

		$actions = array(
			'edit'   => sprintf( '<a href="%s">%s</a>', esc_url( $edit_url ), esc_html__( 'Edit', 'ausha-podcast' ) ),
			'sync'   => sprintf(
				'<a href="%s">%s</a>',
				esc_url(
					wp_nonce_url(
						add_query_arg(
							array(
								'action'  => 'ausha_sync_now',
								'show_id' => $item['show_id'],
							),
							admin_url( 'admin-post.php' )
						),
						'ausha_sync_now'
					)
				),
				esc_html__( 'Sync now', 'ausha-podcast' )
			),
			'view'   => ( $term && $term->count ) ? sprintf( '<a href="%s">%s</a>', esc_url( self::show_archive_url( $term, $item['language'] ) ), esc_html__( 'View episodes', 'ausha-podcast' ) ) : '',
			// The native term screen edits the slug used in /show/<slug>/.
			'slug'   => ( $term && get_edit_term_link( $term, Ausha_Cpt::TAXONOMY, Ausha_Cpt::POST_TYPE ) ) ? sprintf( '<a href="%s">%s</a>', esc_url( get_edit_term_link( $term, Ausha_Cpt::TAXONOMY, Ausha_Cpt::POST_TYPE ) ), esc_html__( 'Edit URL', 'ausha-podcast' ) ) : '',
			'delete' => sprintf(
				'<a href="%s" class="submitdelete" onclick="return confirm(\'%s\');">%s</a>',
				esc_url( $remove_url ),
				esc_js( __( 'Remove this show? Its already-imported episodes will be kept.', 'ausha-podcast' ) ),
				esc_html__( 'Remove', 'ausha-podcast' )
			),
		);

		$title = $item['error']
			? '<strong>' . esc_html( $item['show_id'] ) . '</strong> <span style="color:#b32d2e;">' . esc_html( $item['error'] ) . '</span>'
			: sprintf( '<strong><a href="%s">%s</a></strong>', esc_url( $edit_url ), esc_html( $item['title'] ) );

		return $title . $this->row_actions( array_filter( $actions ) );
	}

	/**
	 * Public URL of a show archive, in the language of the show
	 * (adds the /fr/ or /en/ prefix on WPML/Polylang sites).
	 *
	 * @param WP_Term $term Show term.
	 * @param string  $lang Show language slug ('' = site default).
	 * @return string
	 */
	protected static function show_archive_url( $term, $lang ) {
		$url = get_term_link( $term );
		if ( is_wp_error( $url ) ) {
			return '';
		}
		if ( $lang ) {
			// WPML: no-op without WPML.
			$url = apply_filters( 'wpml_permalink', $url, $lang, true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- official WPML API hook.
			// Polylang.
			if ( function_exists( 'PLL' ) && isset( PLL()->links_model ) && method_exists( PLL()->links_model, 'switch_language_in_link' ) ) {
				$language = PLL()->model->get_language( $lang );
				if ( $language ) {
					$url = PLL()->links_model->switch_language_in_link( $url, $language );
				}
			}
		}
		return $url;
	}

	public function column_default( $item, $column_name ) {
		switch ( $column_name ) {
			case 'show_id':
				return '<code>' . esc_html( $item['show_id'] ) . '</code>';
			case 'episodes':
				if ( $item['error'] ) {
					return '—';
				}
				if ( empty( $item['auto_import'] ) ) {
					return '<em>' . esc_html__( 'Import disabled (player only)', 'ausha-podcast' ) . '</em>';
				}
				/* translators: 1: imported episodes, 2: episodes in the feed. */
				return esc_html( sprintf( __( '%1$d imported / %2$d in the feed', 'ausha-podcast' ), $item['imported'], $item['feed_count'] ) );
			case 'language':
				return esc_html( $item['language_name'] ? $item['language_name'] : '—' );
			case 'category':
				return esc_html( $item['category_name'] ? $item['category_name'] : '—' );
		}
		return '';
	}
}
