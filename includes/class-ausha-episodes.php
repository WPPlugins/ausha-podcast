<?php
/**
 * Episodes list: block, shortcode and /episodes/ archive template.
 *
 * @package Ausha_Podcast
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Ausha_Episodes {

	/**
	 * Register the list block, the shortcode and the archive template.
	 */
	public static function register() {
		register_block_type(
			'ausha/episodes',
			array(
				'api_version'     => 3,
				'title'           => __( 'Ausha Episodes List', 'ausha-podcast' ),
				'description'     => __( 'A list of your imported podcast episodes, with players.', 'ausha-podcast' ),
				'category'        => 'widgets',
				'editor_script'   => 'ausha-player-editor-script',
				'render_callback' => array( __CLASS__, 'render_block' ),
				'supports'        => array( 'html' => false, 'align' => array( 'wide', 'full' ) ),
				'attributes'      => array(
					'show'    => array( 'type' => 'string', 'default' => '' ),
					'count'   => array( 'type' => 'number', 'default' => 10 ),
					'players' => array( 'type' => 'boolean', 'default' => true ),
					'archive' => array( 'type' => 'boolean', 'default' => false ),
				),
			)
		);

		register_block_type(
			'ausha/shows',
			array(
				'api_version'     => 3,
				'title'           => __( 'Ausha Shows List', 'ausha-podcast' ),
				'description'     => __( 'All your connected shows, with links to their episode pages.', 'ausha-podcast' ),
				'category'        => 'widgets',
				'editor_script'   => 'ausha-player-editor-script',
				'render_callback' => array( __CLASS__, 'render_shows_block' ),
				'supports'        => array( 'html' => false, 'align' => array( 'wide', 'full' ) ),
			)
		);

		add_shortcode( 'ausha_episodes', array( __CLASS__, 'render_shortcode' ) );
		add_shortcode( 'ausha_shows', array( __CLASS__, 'render_shows_block' ) );

		// A show archive lists the episodes of that show whatever the current
		// language: the show itself has a single language, and multilingual
		// plugins would otherwise render the page empty.
		add_action( 'parse_query', array( __CLASS__, 'show_archive_all_languages' ), 1 );

		// Plugin-provided /episodes/ archive template (block themes, WP 6.7+).
		if ( function_exists( 'register_block_template' ) ) {
			register_block_template(
				'ausha-podcast//taxonomy-' . Ausha_Cpt::TAXONOMY,
				array(
					'title'       => __( 'Show episodes archive (Ausha)', 'ausha-podcast' ),
					'description' => __( 'The episodes of one show, provided by the Ausha Podcast plugin.', 'ausha-podcast' ),
					'content'     => '<!-- wp:template-part {"slug":"header"} /-->'
						. '<!-- wp:group {"tagName":"main","layout":{"type":"constrained"}} -->'
						. '<main class="wp-block-group" style="padding-top:var(--wp--preset--spacing--50);padding-bottom:var(--wp--preset--spacing--50)">'
						. '<!-- wp:query-title {"type":"archive","showPrefix":false} /-->'
						. '<!-- wp:ausha/episodes {"archive":true} /-->'
						. '</main><!-- /wp:group -->'
						. '<!-- wp:template-part {"slug":"footer"} /-->',
				)
			);
			register_block_template(
				'ausha-podcast//archive-' . Ausha_Cpt::POST_TYPE,
				array(
					'title'       => __( 'Episodes archive (Ausha)', 'ausha-podcast' ),
					'description' => __( 'The episode list provided by the Ausha Podcast plugin.', 'ausha-podcast' ),
					'content'     => '<!-- wp:template-part {"slug":"header"} /-->'
						. '<!-- wp:group {"tagName":"main","layout":{"type":"constrained"}} -->'
						. '<main class="wp-block-group" style="padding-top:var(--wp--preset--spacing--50);padding-bottom:var(--wp--preset--spacing--50)">'
						. '<!-- wp:query-title {"type":"archive","showPrefix":false} /-->'
						. '<!-- wp:ausha/episodes {"archive":true} /-->'
						. '</main><!-- /wp:group -->'
						. '<!-- wp:template-part {"slug":"footer"} /-->',
				)
			);
		}
	}

	/**
	 * Public list of all connected shows (block + [ausha_shows] shortcode).
	 *
	 * @return string
	 */
	public static function render_shows_block() {
		$shows = ausha_podcast_get_shows();
		if ( ! $shows ) {
			return current_user_can( 'manage_options' )
				? '<p><em>' . esc_html__( 'No Ausha feed configured. Please set your Ausha RSS feed URL in the plugin settings.', 'ausha-podcast' ) . '</em></p>'
				: '';
		}

		self::enqueue_styles();

		$cards = '';
		foreach ( $shows as $show ) {
			$feed = Ausha_Feed::fetch( $show['feed_url'], true );
			if ( is_wp_error( $feed ) ) {
				continue;
			}
			$term = Ausha_Cpt::get_show_term( $show['show_id'] );
			$url  = '';
			if ( $term && $term->count ) {
				$url = get_term_link( $term );
				$url = is_wp_error( $url ) ? '' : apply_filters( 'wpml_permalink', $url, $show['language'], true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- official WPML API hook.
				if ( $url && $show['language'] && function_exists( 'PLL' ) && isset( PLL()->links_model ) && method_exists( PLL()->links_model, 'switch_language_in_link' ) ) {
					$pll_lang = PLL()->model->get_language( $show['language'] );
					if ( $pll_lang ) {
						$url = PLL()->links_model->switch_language_in_link( $url, $pll_lang );
					}
				}
			}

			$excerpt = wp_trim_words( wp_strip_all_tags( $feed['description'] ), 32, '…' );
			$count   = count( $feed['episodes'] );

			$cards .= sprintf(
				'<article class="ausha-show-card">
					%1$s
					<div>
						<h3 class="ausha-episode-card__title">%2$s</h3>
						<p class="ausha-episode-card__meta">%3$s</p>
						<p class="ausha-show-card__desc">%4$s</p>
						%5$s
					</div>
				</article>',
				$feed['image'] ? '<img class="ausha-show-card__cover" loading="lazy" src="' . esc_url( $feed['image'] ) . '" alt="" />' : '',
				$url ? '<a href="' . esc_url( $url ) . '">' . esc_html( $feed['title'] ) . '</a>' : esc_html( $feed['title'] ),
				/* translators: %d: number of episodes. */
				esc_html( sprintf( _n( '%d episode', '%d episodes', $count, 'ausha-podcast' ), $count ) ),
				esc_html( $excerpt ),
				$url ? '<a class="ausha-show-card__link" href="' . esc_url( $url ) . '">' . esc_html__( 'View episodes', 'ausha-podcast' ) . ' →</a>' : ''
			);
		}

		return '<div class="ausha-shows-list">' . $cards . '</div>';
	}

	/**
	 * Disable the language filter on the main query of a show archive.
	 *
	 * @param WP_Query $query Main query.
	 */
	public static function show_archive_all_languages( $query ) {
		if ( ! is_admin() && $query->is_main_query() && $query->is_tax( Ausha_Cpt::TAXONOMY ) ) {
			$query->set( 'lang', '' );
		}
	}

	/**
	 * [ausha_episodes show="xxxx" count="10" players="1"]
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string
	 */
	public static function render_shortcode( $atts ) {
		$atts = shortcode_atts(
			array(
				'show'    => '',
				'count'   => 10,
				'players' => '1',
			),
			$atts,
			'ausha_episodes'
		);

		return self::render_block(
			array(
				'show'    => $atts['show'],
				'count'   => (int) $atts['count'],
				'players' => filter_var( $atts['players'], FILTER_VALIDATE_BOOLEAN ),
			)
		);
	}

	/**
	 * Render the episodes list.
	 *
	 * @param array $attributes Block attributes.
	 * @return string
	 */
	public static function render_block( $attributes ) {
		$attributes = wp_parse_args(
			is_array( $attributes ) ? $attributes : array(),
			array(
				'show'    => '',
				'count'   => 10,
				'players' => true,
				'archive' => false,
			)
		);

		$pagination = '';

		if ( $attributes['archive'] && ( is_post_type_archive( Ausha_Cpt::POST_TYPE ) || is_tax( Ausha_Cpt::TAXONOMY ) ) ) {
			// Inside our archive template: reuse the main query (keeps paging,
			// language filtering by Polylang/WPML, etc.).
			global $wp_query;
			$posts      = $wp_query->posts;
			$pagination = paginate_links( array( 'type' => 'list' ) );
		} else {
			$query_args = array(
				'post_type'      => array( 'post', Ausha_Cpt::POST_TYPE ),
				'post_status'    => 'publish',
				'posts_per_page' => max( 1, min( 50, (int) $attributes['count'] ) ),
				'meta_key'       => '_ausha_guid', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- restricts the list to imported episodes.
				'no_found_rows'  => true,
			);
			$show_ref = preg_replace( '/[^A-Za-z0-9\-_]/', '', (string) $attributes['show'] );
			if ( $show_ref ) {
				// Accepts an Ausha show ID (blocks, REST) or a term slug (hand-written shortcode).
				$term = Ausha_Cpt::get_show_term( $show_ref );
				if ( ! $term ) {
					$term = get_term_by( 'slug', strtolower( $show_ref ), Ausha_Cpt::TAXONOMY );
				}
				$query_args['tax_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery
					array(
						'taxonomy' => Ausha_Cpt::TAXONOMY,
						'field'    => 'term_id',
						'terms'    => $term ? (int) $term->term_id : 0,
					),
				);
			}
			$query = new WP_Query( $query_args );
			$posts = $query->posts;
		}

		if ( ! $posts ) {
			return current_user_can( 'manage_options' )
				? '<p><em>' . esc_html__( 'No episodes found. Check the Ausha plugin settings and run a synchronization.', 'ausha-podcast' ) . '</em></p>'
				: '';
		}

		self::enqueue_styles();

		$cards = '';
		foreach ( $posts as $post ) {
			$cards .= self::render_card( $post, ! empty( $attributes['players'] ) );
		}

		$html = '<div class="ausha-episodes-list">' . $cards . '</div>';
		if ( $pagination ) {
			$html .= '<nav class="ausha-episodes-pagination">' . $pagination . '</nav>';
		}

		return $html;
	}

	/**
	 * One episode card.
	 *
	 * @param WP_Post $post        Episode post.
	 * @param bool    $with_player Whether to embed the player.
	 * @return string
	 */
	protected static function render_card( $post, $with_player ) {
		$podcast_id = get_post_meta( $post->ID, '_ausha_podcast_id', true );
		$duration   = get_post_meta( $post->ID, '_ausha_duration', true );
		$permalink  = get_permalink( $post );

		$thumb = get_the_post_thumbnail(
			$post,
			array( 96, 96 ),
			array( 'class' => 'ausha-episode-card__cover', 'loading' => 'lazy' )
		);

		$meta_bits = array( get_the_date( '', $post ) );
		if ( $duration ) {
			$meta_bits[] = esc_html( $duration );
		}

		$player = '';
		if ( $with_player && $podcast_id ) {
			$player = Ausha_Player::render(
				array(
					'mode'       => 'episode',
					'podcast_id' => $podcast_id,
					'show_id'    => get_post_meta( $post->ID, '_ausha_show_id', true ),
				)
			);
		}

		return sprintf(
			'<article class="ausha-episode-card">
				<div class="ausha-episode-card__head">
					%1$s
					<div>
						<h3 class="ausha-episode-card__title"><a href="%2$s">%3$s</a></h3>
						<p class="ausha-episode-card__meta">%4$s</p>
					</div>
				</div>
				%5$s
			</article>',
			$thumb ? '<a href="' . esc_url( $permalink ) . '">' . $thumb . '</a>' : '',
			esc_url( $permalink ),
			esc_html( get_the_title( $post ) ),
			esc_html( implode( ' · ', $meta_bits ) ),
			$player
		);
	}

	/**
	 * List styles, inlined once.
	 */
	protected static function enqueue_styles() {
		if ( wp_style_is( 'ausha-podcast-episodes', 'enqueued' ) ) {
			return;
		}
		wp_register_style( 'ausha-podcast-episodes', false, array(), AUSHA_PODCAST_VERSION );
		wp_enqueue_style( 'ausha-podcast-episodes' );
		wp_add_inline_style(
			'ausha-podcast-episodes',
			'.ausha-episodes-list { display: grid; gap: 24px; margin: 1em 0; }
			.ausha-episode-card { border: 1px solid rgba(128,128,128,.25); border-radius: 12px; padding: 16px; }
			.ausha-episode-card__head { display: flex; gap: 14px; align-items: center; margin-bottom: 10px; }
			.ausha-episode-card__cover { border-radius: 8px; width: 72px; height: 72px; object-fit: cover; display: block; }
			.ausha-episode-card__title { margin: 0 0 2px; font-size: 1.05em; line-height: 1.3; }
			.ausha-episode-card__title a { text-decoration: none; }
			.ausha-episode-card__meta { margin: 0; opacity: .7; font-size: .85em; }
			.ausha-episode-card .ausha-podcast-player { margin: 0; }
			.ausha-episodes-pagination ul { display: flex; gap: 8px; list-style: none; padding: 0; justify-content: center; }
			.ausha-shows-list { display: grid; gap: 24px; margin: 1em 0; }
			.ausha-show-card { border: 1px solid rgba(128,128,128,.25); border-radius: 12px; padding: 20px; display: flex; gap: 18px; align-items: flex-start; }
			.ausha-show-card__cover { border-radius: 10px; width: 110px; height: 110px; object-fit: cover; flex-shrink: 0; }
			.ausha-show-card__desc { margin: 8px 0; font-size: .92em; line-height: 1.55; }
			.ausha-show-card__link { font-weight: 600; text-decoration: none; }'
		);
	}
}
