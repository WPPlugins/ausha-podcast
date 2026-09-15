<?php
/**
 * Automatic import of Ausha episodes as WordPress content.
 *
 * @package Ausha_Podcast
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Ausha_Importer {

	const CRON_HOOK = 'ausha_podcast_sync';

	/**
	 * Hard cap of episodes created in a single run. Combined with the time
	 * budget below; when more episodes are pending, a follow-up run is
	 * scheduled right away.
	 */
	const BATCH_SIZE = 50;

	/**
	 * Maximum seconds a single run may spend creating posts. Runs happen in
	 * the background (WP-Cron), so each batch stays well under gateway/PHP
	 * timeouts even on slow hosting, and the import continues in follow-up
	 * runs until done.
	 */
	const TIME_BUDGET = 20;

	const LOCK_KEY = 'ausha_podcast_sync_lock';

	/**
	 * Hook everything up.
	 */
	public static function init() {
		add_action( self::CRON_HOOK, array( __CLASS__, 'sync' ), 10, 2 );
		// After wp_trim_excerpt (10), so the theme cannot auto-generate an
		// excerpt from the content when excerpts are disabled in settings.
		add_filter( 'get_the_excerpt', array( __CLASS__, 'maybe_hide_excerpt' ), 20, 2 );
	}

	/**
	 * Hide excerpts of imported episodes when the "excerpt" setting is off.
	 *
	 * @param string       $excerpt Excerpt (possibly theme-generated).
	 * @param WP_Post|null $post    Post.
	 * @return string
	 */
	public static function maybe_hide_excerpt( $excerpt, $post = null ) {
		if ( $post instanceof WP_Post && get_post_meta( $post->ID, '_ausha_guid', true ) ) {
			$settings = ausha_podcast_get_settings();
			if ( empty( $settings['import_excerpt'] ) ) {
				return '';
			}
		}
		return $excerpt;
	}

	/**
	 * Queue a full import to run in the background as soon as possible.
	 *
	 * Used by the "Sync now" button: the HTTP request only schedules the
	 * job and returns immediately, so it can never hit a gateway timeout.
	 *
	 * @return void
	 */
	public static function queue_now( $only_show = '' ) {
		$args = array( true, (string) $only_show );
		if ( ! wp_next_scheduled( self::CRON_HOOK, $args ) ) {
			wp_schedule_single_event( time(), self::CRON_HOOK, $args );
		}
		spawn_cron();
	}

	/**
	 * Whether an import is currently pending or mid-back-catalog.
	 *
	 * @return bool
	 */
	public static function is_importing() {
		// Any forced event (whatever its args), or any event already due,
		// means an import is running or about to run.
		foreach ( (array) _get_cron_array() as $timestamp => $hooks ) {
			if ( empty( $hooks[ self::CRON_HOOK ] ) ) {
				continue;
			}
			foreach ( $hooks[ self::CRON_HOOK ] as $event ) {
				if ( ! empty( $event['args'][0] ) || $timestamp <= time() ) {
					return true;
				}
			}
		}
		$last = get_option( 'ausha_podcast_last_sync' );
		return is_array( $last ) && ! empty( $last['remaining'] );
	}

	/**
	 * (Re)schedule the recurring sync according to the current settings.
	 */
	public static function reschedule() {
		wp_clear_scheduled_hook( self::CRON_HOOK );

		$settings = ausha_podcast_get_settings();
		if ( empty( $settings['auto_import'] ) || ! ausha_podcast_get_shows() ) {
			return;
		}

		$frequency = in_array( $settings['sync_frequency'], array( 'ausha_15min', 'hourly', 'twicedaily', 'daily' ), true )
			? $settings['sync_frequency']
			: 'hourly';

		wp_schedule_event( time() + MINUTE_IN_SECONDS, $frequency, self::CRON_HOOK );
	}

	/**
	 * Import new episodes from the configured feed.
	 *
	 * @param bool $force Run even if automatic import is disabled (used by the "Sync now" button).
	 * @return array|WP_Error Summary: array( 'created' => int, 'skipped' => int, 'remaining' => int ).
	 */
	public static function sync( $force = false, $only_show = '' ) {
		$settings = ausha_podcast_get_settings();

		if ( ! $force && empty( $settings['auto_import'] ) ) {
			return new WP_Error( 'ausha_sync_disabled', __( 'Automatic import is disabled.', 'ausha-podcast' ) );
		}

		// One run at a time: a concurrent run could duplicate episodes.
		// add_option() is atomic (fails if the row exists); a stale lock
		// left by a crashed run expires after two minutes.
		if ( ! add_option( self::LOCK_KEY, time(), '', false ) ) {
			$locked_at = (int) get_option( self::LOCK_KEY );
			if ( $locked_at > time() - 2 * MINUTE_IN_SECONDS ) {
				return new WP_Error( 'ausha_sync_locked', __( 'An import is already running.', 'ausha-podcast' ) );
			}
			update_option( self::LOCK_KEY, time(), false );
		}

		$shows = ausha_podcast_get_shows();
		if ( $only_show ) {
			$shows = array_values(
				array_filter(
					$shows,
					function ( $s ) use ( $only_show ) {
						return $s['show_id'] === $only_show;
					}
				)
			);
		}
		if ( ! $shows ) {
			delete_option( self::LOCK_KEY );
			return new WP_Error( 'ausha_no_show', __( 'No Ausha feed configured. Please set your Ausha RSS feed URL in the plugin settings.', 'ausha-podcast' ) );
		}

		$created    = 0;
		$updated    = 0;
		$skipped    = 0;
		$pending    = array();
		$to_update  = array();
		$feed_error = '';
		$feeds      = array();

		foreach ( $shows as $show ) {
			// Shows with import disabled are only used for players/lists.
			if ( empty( $show['auto_import'] ) ) {
				continue;
			}
			$feed = Ausha_Feed::fetch( $show['feed_url'], false );
			if ( is_wp_error( $feed ) ) {
				$feed_error = $feed->get_error_message();
				continue;
			}
			$feeds[ $show['show_id'] ] = $feed;

			// Oldest first, so that a large back catalog is imported in chronological order.
			foreach ( array_reverse( $feed['episodes'] ) as $episode ) {
				$episode['_show'] = $show;
				$existing_id      = self::find_existing( $episode['guid'] );
				if ( $existing_id ) {
					$skipped++;
					$to_update[] = array( $existing_id, $episode, $show['show_id'] );
					continue;
				}
				$pending[] = $episode;
			}
		}

		if ( ! $feeds ) {
			update_option(
				'ausha_podcast_last_sync',
				array(
					'time'    => time(),
					'error'   => $feed_error,
					'created' => 0,
				),
				false
			);
			delete_option( self::LOCK_KEY );
			return new WP_Error( 'ausha_feed_error', $feed_error );
		}

		/**
		 * Filters the time budget (seconds) of a single import run.
		 *
		 * @param int $budget Default 20.
		 */
		$budget    = (int) apply_filters( 'ausha_podcast_sync_time_budget', self::TIME_BUDGET );
		$deadline  = time() + max( 5, $budget );
		$processed = 0;

		foreach ( $pending as $episode ) {
			if ( $processed >= self::BATCH_SIZE || time() >= $deadline ) {
				break;
			}
			$processed++;
			$post_id = self::create_post( $episode, $feeds[ $episode['_show']['show_id'] ], $settings );
			if ( $post_id && ! is_wp_error( $post_id ) ) {
				$created++;
			}
		}

		$updates_done = 0;
		foreach ( $to_update as $u ) {
			if ( time() >= $deadline ) {
				break; // Remaining updates are picked up by the follow-up run (hash still stale).
			}
			$updates_done++;
			if ( self::maybe_update_post( $u[0], $u[1], $feeds[ $u[2] ], $settings ) ) {
				$updated++;
			}
		}

		$remaining = count( $pending ) - $processed;
		if ( $remaining > 0 || $updates_done < count( $to_update ) ) {
			// Continue importing the back catalog shortly, keeping the forced
			// flag so a manual import finishes even when auto-import is off.
			wp_schedule_single_event( time() + 30, self::CRON_HOOK, array( (bool) $force, (string) $only_show ) );
		}

		update_option(
			'ausha_podcast_last_sync',
			array(
				'time'       => time(),
				'error'      => $feed_error,
				'created'    => $created,
				'updated'    => $updated,
				'skipped'    => $skipped,
				'remaining'  => $remaining,
				'feed_title' => implode( ' / ', wp_list_pluck( $feeds, 'title' ) ),
			),
			false
		);

		delete_option( self::LOCK_KEY );

		return array(
			'created'   => $created,
			'updated'   => $updated,
			'skipped'   => $skipped,
			'remaining' => $remaining,
		);
	}

	/**
	 * Number of episodes already imported on this site.
	 *
	 * @return int
	 */
	public static function imported_count() {
		global $wpdb;
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_ausha_guid'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- lightweight count for an admin progress notice.
	}

	/**
	 * Find an already-imported episode by its feed GUID.
	 *
	 * @param string $guid Episode GUID.
	 * @return int Post ID, or 0.
	 */
	public static function find_existing( $guid ) {
		global $wpdb;

		// Direct SQL on purpose: multilingual plugins (Polylang, WPML) filter
		// WP_Query by the current language, which would hide episodes imported
		// in another language and cause duplicates on the next run.
		$post_id = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- de-duplication key lookup, must bypass multilingual query filters.
			$wpdb->prepare(
				"SELECT pm.post_id FROM {$wpdb->postmeta} pm
				 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				 WHERE pm.meta_key = '_ausha_guid' AND pm.meta_value = %s
				 LIMIT 1",
				$guid
			)
		);

		return (int) $post_id;
	}

	/**
	 * Create the WordPress post for an episode.
	 *
	 * @param array $episode  Parsed episode.
	 * @param array $feed     Parsed feed.
	 * @param array $settings Plugin settings.
	 * @return int|WP_Error Post ID.
	 */
	protected static function create_post( $episode, $feed, $settings ) {
		$show_cfg = isset( $episode['_show'] ) ? $episode['_show'] : array();

		// Per-show overrides fall back to the global settings.
		$content_type = ! empty( $show_cfg['content_type'] ) ? $show_cfg['content_type'] : $settings['content_type'];
		$status_cfg   = ! empty( $show_cfg['import_status'] ) ? $show_cfg['import_status'] : $settings['import_status'];

		$post_type = ( Ausha_Cpt::POST_TYPE === $content_type ) ? Ausha_Cpt::POST_TYPE : 'post';
		$status    = ( 'draft' === $status_cfg ) ? 'draft' : 'publish';

		$content = self::build_content( $episode );

		$postarr = array(
			'post_type'    => $post_type,
			'post_status'  => $status,
			'post_title'   => wp_strip_all_tags( $episode['title'] ),
			'post_content' => $content,
			'post_excerpt' => empty( $settings['import_excerpt'] ) ? '' : self::clean_excerpt( $episode ),
		);

		if ( $episode['timestamp'] ) {
			$postarr['post_date_gmt'] = gmdate( 'Y-m-d H:i:s', $episode['timestamp'] );
			$postarr['post_date']     = get_date_from_gmt( $postarr['post_date_gmt'] );
		}

		$show     = isset( $episode['_show'] ) ? $episode['_show'] : array( 'show_id' => $feed['show_id'], 'language' => '', 'category' => (int) $settings['post_category'] );
		$category = ! empty( $show['category'] ) ? (int) $show['category'] : (int) $settings['post_category'];
		if ( 'post' === $post_type && $category ) {
			$postarr['post_category'] = array( $category );
		}

		$post_id = wp_insert_post( $postarr, true );
		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}

		// Attach the episode to its show (term slug = Ausha show ID).
		$term_id = Ausha_Cpt::show_term( $feed['show_id'], $feed['title'] );
		if ( $term_id ) {
			wp_set_object_terms( $post_id, array( $term_id ), Ausha_Cpt::TAXONOMY );
		}

		self::set_post_language( $post_id, $show['language'], $post_type );

		update_post_meta( $post_id, '_ausha_guid', $episode['guid'] );
		update_post_meta( $post_id, '_ausha_podcast_id', $episode['podcast_id'] );
		update_post_meta( $post_id, '_ausha_show_id', $feed['show_id'] );
		update_post_meta( $post_id, '_ausha_audio_url', esc_url_raw( $episode['audio_url'] ) );
		update_post_meta( $post_id, '_ausha_episode_link', esc_url_raw( $episode['link'] ) );
		if ( $episode['duration'] ) {
			update_post_meta( $post_id, '_ausha_duration', $episode['duration'] );
		}
		if ( $episode['season'] ) {
			update_post_meta( $post_id, '_ausha_season', $episode['season'] );
		}
		if ( $episode['episode'] ) {
			update_post_meta( $post_id, '_ausha_episode_number', $episode['episode'] );
		}
		if ( ! empty( $episode['transcript_url'] ) ) {
			update_post_meta( $post_id, Ausha_Transcript::META_URL, esc_url_raw( $episode['transcript_url'] ) );
		}

		if ( ! empty( $settings['import_images'] ) ) {
			$image = $episode['image'] ? $episode['image'] : $feed['image'];
			if ( $image ) {
				$attachment_id = self::sideload_image( $image, $post_id, $episode['title'] );
				if ( $attachment_id ) {
					set_post_thumbnail( $post_id, $attachment_id );
				}
			}
		}

		update_post_meta( $post_id, '_ausha_hash', self::episode_hash( $episode ) );

		return $post_id;
	}

	/**
	 * Fingerprint of everything we mirror from the feed for one episode.
	 *
	 * @param array $episode Parsed episode.
	 * @return string
	 */
	public static function episode_hash( $episode ) {
		return md5(
			wp_json_encode(
				array(
					$episode['title'],
					$episode['description'],
					$episode['subtitle'],
					$episode['image'],
					$episode['duration'],
					$episode['season'],
					$episode['episode'],
					$episode['podcast_id'],
					isset( $episode['transcript_url'] ) ? $episode['transcript_url'] : '',
				)
			)
		);
	}

	/**
	 * Refresh an already-imported episode when it changed in the feed.
	 *
	 * Title, content, excerpt, metadata and featured image are re-mirrored;
	 * the slug (URL) and the post status are never touched.
	 *
	 * @param int   $post_id  Existing post.
	 * @param array $episode  Parsed episode.
	 * @param array $feed     Parsed feed.
	 * @param array $settings Plugin settings.
	 * @return bool Whether the post was updated.
	 */
	protected static function maybe_update_post( $post_id, $episode, $feed, $settings ) {
		$new_hash = self::episode_hash( $episode );
		$old_hash = get_post_meta( $post_id, '_ausha_hash', true );

		// Episodes imported before hashes existed: adopt the current feed
		// state as the baseline instead of rewriting (possibly hand-edited) posts.
		if ( '' === $old_hash ) {
			update_post_meta( $post_id, '_ausha_hash', $new_hash );
			return false;
		}

		if ( $old_hash === $new_hash ) {
			return false;
		}

		wp_update_post(
			array(
				'ID'           => $post_id,
				'post_title'   => wp_strip_all_tags( $episode['title'] ),
				'post_content' => self::build_content( $episode ),
				'post_excerpt' => empty( $settings['import_excerpt'] ) ? '' : self::clean_excerpt( $episode ),
			)
		);

		update_post_meta( $post_id, '_ausha_podcast_id', $episode['podcast_id'] );
		update_post_meta( $post_id, '_ausha_audio_url', esc_url_raw( $episode['audio_url'] ) );
		update_post_meta( $post_id, '_ausha_duration', $episode['duration'] );
		update_post_meta( $post_id, '_ausha_season', $episode['season'] );
		update_post_meta( $post_id, '_ausha_episode_number', $episode['episode'] );
		if ( ! empty( $episode['transcript_url'] ) ) {
			update_post_meta( $post_id, Ausha_Transcript::META_URL, esc_url_raw( $episode['transcript_url'] ) );
			delete_post_meta( $post_id, Ausha_Transcript::META_TEXT ); // Re-fetched on next view.
		}

		if ( ! empty( $settings['import_images'] ) ) {
			$image = $episode['image'] ? $episode['image'] : $feed['image'];
			if ( $image ) {
				$attachment_id = self::sideload_image( $image, $post_id, $episode['title'] );
				if ( $attachment_id && $attachment_id !== (int) get_post_thumbnail_id( $post_id ) ) {
					set_post_thumbnail( $post_id, $attachment_id );
				}
			}
		}

		update_post_meta( $post_id, '_ausha_hash', $new_hash );

		return true;
	}

	/**
	 * Build the post content: player block + episode description.
	 *
	 * @param array $episode Parsed episode.
	 * @return string
	 */
	protected static function build_content( $episode ) {
		$player_block = sprintf(
			"<!-- wp:ausha/player %s /-->",
			wp_json_encode(
				array(
					'mode'      => 'episode',
					'podcastId' => $episode['podcast_id'],
				)
			)
		);

		$description = trim( (string) $episode['description'] );
		$description = wp_kses_post( $description );

		$content = $player_block;
		if ( '' !== $description ) {
			$content .= "\n\n" . self::html_to_blocks( $description );
		}

		// Rendered only when the "show transcript" setting is enabled.
		if ( ! empty( $episode['transcript_url'] ) ) {
			$content .= "\n\n<!-- wp:ausha/transcript /-->";
		}

		return $content;
	}

	/**
	 * Assign the post's language via whichever multilingual plugin is active.
	 *
	 * @param int    $post_id   Post ID.
	 * @param string $lang      Language slug (e.g. 'fr', 'en').
	 * @param string $post_type Post type.
	 */
	public static function set_post_language( $post_id, $lang, $post_type ) {
		if ( '' === (string) $lang ) {
			// No language on the show: use the site default so multilingual
			// plugins never leave the episode language-less (invisible in
			// language-filtered admin lists and queries).
			if ( function_exists( 'pll_default_language' ) ) {
				$lang = pll_default_language();
			} else {
				$lang = apply_filters( 'wpml_default_language', '' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- official WPML API hook.
			}
			if ( ! $lang ) {
				return;
			}
		}
		if ( function_exists( 'pll_set_post_language' ) ) {
			pll_set_post_language( $post_id, $lang );
			return;
		}

		if ( defined( 'ICL_SITEPRESS_VERSION' ) ) {
			do_action(
				'wpml_set_element_language_details', // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- official WPML API hook.
				array(
					'element_id'    => $post_id,
					'element_type'  => 'post_' . $post_type,
					'trid'          => false,
					'language_code' => $lang,
				)
			);
		}
	}

	/**
	 * Convert the episode notes HTML into editable Gutenberg blocks
	 * (paragraphs, lists, headings). Elements that have no natural block
	 * equivalent fall back to an HTML block, and the whole description
	 * falls back to a single HTML block if DOM parsing is unavailable.
	 *
	 * @param string $html Sanitized episode description HTML.
	 * @return string Block markup.
	 */
	public static function html_to_blocks( $html ) {
		$html = trim( $html );
		if ( '' === $html ) {
			return '';
		}

		if ( ! class_exists( 'DOMDocument' ) ) {
			return "<!-- wp:html -->\n" . $html . "\n<!-- /wp:html -->";
		}

		$dom      = new DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$loaded   = $dom->loadHTML(
			'<html><head><meta http-equiv="Content-Type" content="text/html; charset=UTF-8"></head><body>' . $html . '</body></html>'
		);
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		$body = $loaded ? $dom->getElementsByTagName( 'body' )->item( 0 ) : null;
		if ( ! $body ) {
			return "<!-- wp:html -->\n" . $html . "\n<!-- /wp:html -->";
		}

		$blocks = array();
		foreach ( $body->childNodes as $node ) {
			$block = self::node_to_block( $node, $dom );
			if ( '' !== $block ) {
				$blocks[] = $block;
			}
		}

		return implode( "\n\n", $blocks );
	}

	/**
	 * Convert one top-level DOM node into block markup.
	 *
	 * @param DOMNode     $node Node.
	 * @param DOMDocument $dom  Owner document.
	 * @return string Block markup, or '' to skip the node.
	 */
	protected static function node_to_block( $node, $dom ) {
		if ( XML_TEXT_NODE === $node->nodeType ) {
			$text = trim( $node->textContent );
			return '' === $text
				? ''
				: "<!-- wp:paragraph -->\n<p>" . esc_html( $text ) . "</p>\n<!-- /wp:paragraph -->";
		}

		if ( XML_ELEMENT_NODE !== $node->nodeType ) {
			return '';
		}

		$inner = '';
		foreach ( $node->childNodes as $child ) {
			$inner .= $dom->saveHTML( $child );
		}
		$inner = trim( $inner );

		switch ( strtolower( $node->nodeName ) ) {
			case 'p':
				// Skip the "<p><br></p>" spacers used in podcast show notes.
				if ( '' === trim( wp_strip_all_tags( $inner ) ) && false === stripos( $inner, '<img' ) ) {
					return '';
				}
				return "<!-- wp:paragraph -->\n<p>" . $inner . "</p>\n<!-- /wp:paragraph -->";

			case 'ul':
			case 'ol':
				$ordered = 'ol' === strtolower( $node->nodeName );
				$items   = '';
				foreach ( $node->childNodes as $li ) {
					if ( XML_ELEMENT_NODE !== $li->nodeType || 'li' !== strtolower( $li->nodeName ) ) {
						continue;
					}
					$li_inner = '';
					foreach ( $li->childNodes as $li_child ) {
						$li_inner .= $dom->saveHTML( $li_child );
					}
					// Ausha wraps each bullet in its own <p>: unwrap single paragraphs.
					$li_inner = trim( preg_replace( '~^<p>(.*)</p>$~s', '$1', trim( $li_inner ) ) );
					$items   .= "<!-- wp:list-item -->\n<li>" . $li_inner . "</li>\n<!-- /wp:list-item -->\n";
				}
				if ( '' === $items ) {
					return '';
				}
				$tag = $ordered ? 'ol' : 'ul';
				return sprintf(
					"<!-- wp:list%s -->\n<%s class=\"wp-block-list\">%s</%s>\n<!-- /wp:list -->",
					$ordered ? ' {"ordered":true}' : '',
					$tag,
					"\n" . $items,
					$tag
				);

			case 'h1':
			case 'h2':
			case 'h3':
			case 'h4':
			case 'h5':
			case 'h6':
				$level = max( 2, (int) substr( $node->nodeName, 1 ) );
				return sprintf(
					"<!-- wp:heading%s -->\n<h%d class=\"wp-block-heading\">%s</h%d>\n<!-- /wp:heading -->",
					2 === $level ? '' : ' {"level":' . $level . '}',
					$level,
					$inner,
					$level
				);

			case 'br':
				return '';

			default:
				return "<!-- wp:html -->\n" . $dom->saveHTML( $node ) . "\n<!-- /wp:html -->";
		}
	}

	/**
	 * Build a clean, URL-free excerpt from the episode subtitle or notes.
	 *
	 * Feed subtitles are plain text where links survive as "(https://…)":
	 * strip those so themes can display the excerpt nicely.
	 *
	 * @param array $episode Parsed episode.
	 * @return string
	 */
	public static function clean_excerpt( $episode ) {
		$text = $episode['subtitle'] ? $episode['subtitle'] : $episode['description'];
		$text = wp_strip_all_tags( (string) $text );
		$text = preg_replace( '~\((?:https?://|mailto:)[^)]*\)~i', '', $text );
		$text = preg_replace( '~(?:https?://|mailto:)\S+~i', '', $text );
		$text = preg_replace( '~\s+~u', ' ', $text );
		$text = preg_replace( '~\s+([,.!?;:…])~u', '$1', $text );
		return wp_trim_words( trim( $text ), 40, '…' );
	}

	/**
	 * Download an episode image once, then reuse the attachment for
	 * subsequent episodes sharing the same image URL.
	 *
	 * @param string $url     Image URL.
	 * @param int    $post_id Parent post.
	 * @param string $title   Episode title (used as attachment description).
	 * @return int Attachment ID, or 0 on failure.
	 */
	protected static function sideload_image( $url, $post_id, $title ) {
		$url = esc_url_raw( $url );
		if ( ! $url ) {
			return 0;
		}

		// Reuse an existing attachment for the same source image. The key ignores
		// the query string: Ausha appends a cache-busting ?t=… that varies per
		// episode even when the artwork file is identical.
		$parts      = wp_parse_url( $url );
		$source_key = ( isset( $parts['host'] ) ? $parts['host'] : '' ) . ( isset( $parts['path'] ) ? $parts['path'] : '' );

		$existing = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'meta_key'       => '_ausha_source_url', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- single indexed lookup to reuse an attachment.
				'meta_value'     => $source_key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'posts_per_page' => 1,
				'fields'         => 'ids',
			)
		);
		if ( $existing ) {
			return (int) $existing[0];
		}

		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$attachment_id = media_sideload_image( $url, $post_id, $title, 'id' );
		if ( is_wp_error( $attachment_id ) ) {
			return 0;
		}

		update_post_meta( $attachment_id, '_ausha_source_url', $source_key );

		return (int) $attachment_id;
	}
}
