<?php
/**
 * Fetching and parsing of Ausha RSS feeds.
 *
 * @package Ausha_Podcast
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Ausha_Feed {

	const CACHE_KEY = 'ausha_podcast_feed_cache';

	/**
	 * Fetch and parse an Ausha feed.
	 *
	 * @param string $feed_url  Ausha feed URL (https://feed.ausha.co/xxxx).
	 * @param bool   $use_cache Whether a cached copy (15 min) may be returned.
	 * @return array|WP_Error {
	 *     @type string $show_id     Ausha show ID.
	 *     @type string $title       Show title.
	 *     @type string $description Show description.
	 *     @type string $image       Show cover URL.
	 *     @type string $link        Show public page.
	 *     @type array  $episodes    List of episodes, newest first.
	 * }
	 */
	public static function fetch( $feed_url, $use_cache = true ) {
		$show_id = ausha_podcast_show_id_from_url( $feed_url );
		if ( ! $show_id ) {
			return new WP_Error(
				'ausha_invalid_feed',
				__( 'This is not a valid Ausha feed URL. It must look like https://feed.ausha.co/xxxxxxx.', 'ausha-podcast' )
			);
		}

		if ( $use_cache ) {
			$cached = get_transient( self::CACHE_KEY . '_' . $show_id );
			if ( is_array( $cached ) && isset( $cached['show_id'] ) && $cached['show_id'] === $show_id ) {
				return $cached;
			}
		}

		$response = wp_remote_get(
			'https://feed.ausha.co/' . rawurlencode( $show_id ),
			array(
				'timeout'    => 20,
				'user-agent' => 'AushaPodcastWordPressPlugin/' . AUSHA_PODCAST_VERSION . '; ' . home_url( '/' ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			return new WP_Error(
				'ausha_feed_http_error',
				sprintf(
					/* translators: %d: HTTP status code. */
					__( 'The Ausha feed could not be fetched (HTTP %d). Please check the feed URL.', 'ausha-podcast' ),
					$code
				)
			);
		}

		$body = wp_remote_retrieve_body( $response );
		$data = self::parse( $body, $show_id );
		if ( is_wp_error( $data ) ) {
			return $data;
		}

		set_transient( self::CACHE_KEY . '_' . $show_id, $data, 15 * MINUTE_IN_SECONDS );

		return $data;
	}

	/**
	 * Parse a raw RSS document.
	 *
	 * @param string $xml_string Raw XML.
	 * @param string $show_id    Ausha show ID.
	 * @return array|WP_Error
	 */
	public static function parse( $xml_string, $show_id ) {
		$previous = libxml_use_internal_errors( true );
		$xml      = simplexml_load_string( $xml_string );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		if ( false === $xml || ! isset( $xml->channel ) ) {
			return new WP_Error( 'ausha_feed_parse_error', __( 'The Ausha feed could not be parsed.', 'ausha-podcast' ) );
		}

		$channel = $xml->channel;
		$itunes  = $channel->children( 'http://www.itunes.com/dtds/podcast-1.0.dtd' );

		$show_image = '';
		if ( isset( $itunes->image ) ) {
			$show_image = (string) $itunes->image->attributes()->href;
		} elseif ( isset( $channel->image->url ) ) {
			$show_image = (string) $channel->image->url;
		}

		$data = array(
			'show_id'     => $show_id,
			'title'       => trim( (string) $channel->title ),
			'description' => trim( (string) $channel->description ),
			'image'       => $show_image,
			'link'        => trim( (string) $channel->link ),
			'episodes'    => array(),
		);

		foreach ( $channel->item as $item ) {
			$episode = self::parse_item( $item );
			if ( $episode ) {
				$data['episodes'][] = $episode;
			}
		}

		return $data;
	}

	/**
	 * Parse a single feed <item>.
	 *
	 * @param SimpleXMLElement $item Feed item.
	 * @return array|null
	 */
	protected static function parse_item( $item ) {
		$itunes  = $item->children( 'http://www.itunes.com/dtds/podcast-1.0.dtd' );
		$content = $item->children( 'http://purl.org/rss/1.0/modules/content/' );
		$podcast = $item->children( 'https://podcastindex.org/namespace/1.0' );

		$audio_url  = isset( $item->enclosure ) ? (string) $item->enclosure->attributes()->url : '';
		$podcast_id = self::podcast_id_from_audio_url( $audio_url );

		// Without an enclosure we cannot build a player: skip the item.
		if ( ! $podcast_id ) {
			return null;
		}

		$guid = trim( (string) $item->guid );
		if ( '' === $guid ) {
			$guid = $podcast_id;
		}

		$description = isset( $content->encoded ) ? trim( (string) $content->encoded ) : trim( (string) $item->description );

		$image = '';
		if ( isset( $itunes->image ) ) {
			$image = (string) $itunes->image->attributes()->href;
		}

		$timestamp = strtotime( (string) $item->pubDate );

		$transcript_url  = '';
		$transcript_type = '';
		if ( isset( $podcast->transcript ) ) {
			$transcript_url  = trim( (string) $podcast->transcript->attributes()->url );
			$transcript_type = trim( (string) $podcast->transcript->attributes()->type );
		}

		return array(
			'guid'        => $guid,
			'podcast_id'  => $podcast_id,
			'title'       => trim( (string) $item->title ),
			'description' => $description,
			'subtitle'    => isset( $itunes->subtitle ) ? trim( (string) $itunes->subtitle ) : '',
			'link'        => trim( (string) $item->link ),
			'audio_url'   => $audio_url,
			'image'       => $image,
			'duration'    => isset( $itunes->duration ) ? trim( (string) $itunes->duration ) : '',
			'season'      => isset( $itunes->season ) ? (int) $itunes->season : 0,
			'episode'     => isset( $itunes->episode ) ? (int) $itunes->episode : 0,
			'timestamp'   => $timestamp ? $timestamp : 0,
			'transcript_url'  => $transcript_url,
			'transcript_type' => $transcript_type,
		);
	}

	/**
	 * Extract the Ausha episode ID ("podcastId" in the player) from the audio enclosure URL.
	 * Example: https://audio.ausha.co/y88MlhGLM64a.mp3?t=123 => y88MlhGLM64a
	 *
	 * @param string $audio_url Enclosure URL.
	 * @return string
	 */
	public static function podcast_id_from_audio_url( $audio_url ) {
		$path = (string) wp_parse_url( $audio_url, PHP_URL_PATH );
		if ( '' === $path ) {
			return '';
		}
		$name = pathinfo( $path, PATHINFO_FILENAME );
		return preg_match( '/^[A-Za-z0-9]+$/', $name ) ? $name : '';
	}

	/**
	 * Clear the feed cache (all configured shows). Uses delete_transient()
	 * so it also works with persistent object caches (Redis, Memcached).
	 */
	public static function clear_cache() {
		delete_transient( self::CACHE_KEY );
		foreach ( ausha_podcast_get_shows() as $show ) {
			delete_transient( self::CACHE_KEY . '_' . $show['show_id'] );
		}
	}
}
