<?php
/**
 * Admin settings page.
 *
 * @package Ausha_Podcast
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Ausha_Settings {

	const OPTION = 'ausha_podcast_settings';
	const PAGE   = 'ausha-podcast';

	/**
	 * Hook everything up.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_admin_assets' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_post_ausha_sync_now', array( __CLASS__, 'handle_sync_now' ) );
		add_action( 'admin_post_ausha_save_show', array( __CLASS__, 'handle_save_show' ) );
		add_action( 'update_option_' . self::OPTION, array( __CLASS__, 'on_settings_saved' ), 10, 2 );
		add_filter( 'plugin_action_links_' . plugin_basename( AUSHA_PODCAST_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * "Settings" link on the plugins list screen.
	 *
	 * @param array $links Existing links.
	 * @return array
	 */
	public static function action_links( $links ) {
		array_unshift(
			$links,
			'<a href="' . esc_url( admin_url( 'admin.php?page=' . self::PAGE . '-settings' ) ) . '">' . esc_html__( 'Settings', 'ausha-podcast' ) . '</a>'
		);
		return $links;
	}

	/**
	 * Top-level "Ausha" admin menu.
	 */
	public static function add_menu() {
		add_menu_page(
			__( 'Ausha Podcast', 'ausha-podcast' ),
			__( 'Ausha', 'ausha-podcast' ),
			'manage_options',
			self::PAGE,
			array( __CLASS__, 'render_shows_page' ),
			self::menu_icon()
		);
		add_submenu_page(
			self::PAGE,
			__( 'Shows', 'ausha-podcast' ),
			__( 'Shows', 'ausha-podcast' ),
			'manage_options',
			self::PAGE,
			array( __CLASS__, 'render_shows_page' )
		);
		add_submenu_page(
			self::PAGE,
			__( 'Settings', 'ausha-podcast' ),
			__( 'Settings', 'ausha-podcast' ),
			'manage_options',
			self::PAGE . '-settings',
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * Styles (and, while an import runs, the auto-refresh script) for the
	 * plugin's own admin screens.
	 *
	 * @param string $hook_suffix Current admin page hook.
	 */
	public static function enqueue_admin_assets( $hook_suffix ) {
		if ( ! in_array( $hook_suffix, array( 'toplevel_page_' . self::PAGE, 'ausha_page_' . self::PAGE . '-settings' ), true ) ) {
			return;
		}

		wp_register_style( 'ausha-podcast-admin', false, array(), AUSHA_PODCAST_VERSION );
		wp_enqueue_style( 'ausha-podcast-admin' );
		wp_add_inline_style(
			'ausha-podcast-admin',
			'.ausha-btn { background: #751CBF; border: 1px solid #751CBF; color: #fff; border-radius: 8px; padding: 7px 20px; font-weight: 600; font-size: 13px; text-decoration: none; display: inline-block; cursor: pointer; line-height: 1.6; }
			.ausha-btn:hover, .ausha-btn:focus { background: #3A25A5; border-color: #3A25A5; color: #fff; }
			.ausha-welcome { position: relative; overflow: hidden; border-radius: 32px; background-image: linear-gradient(93.85deg, #751CBF .93%, #3A25A5 76.72%); color: #fff; padding: 56px 130px; margin-top: 20px; box-sizing: border-box; }
			.ausha-welcome__img { position: absolute; pointer-events: none; height: auto; }
			.ausha-welcome__content { position: relative; max-width: 100%; }
			@media ( max-width: 900px ) {
				.ausha-welcome { padding: 32px 28px; border-radius: 20px; }
				.ausha-welcome__img { display: none; }
				.ausha-welcome__content { max-width: 100%; }
			}'
		);

		if ( 'toplevel_page_' . self::PAGE === $hook_suffix && Ausha_Importer::is_importing() ) {
			wp_register_script( 'ausha-podcast-admin', false, array(), AUSHA_PODCAST_VERSION, true );
			wp_enqueue_script( 'ausha-podcast-admin' );
			wp_add_inline_script( 'ausha-podcast-admin', 'setTimeout( function() { window.location.reload(); }, 8000 );' );
		}
	}

	/**
	 * Ausha ball logo as a data URI for the admin menu.
	 *
	 * @return string
	 */
	protected static function menu_icon() {
		$svg = file_get_contents( AUSHA_PODCAST_DIR . 'assets/ausha-ball.svg' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( ! $svg ) {
			return 'dashicons-microphone';
		}
		return 'data:image/svg+xml;base64,' . base64_encode( $svg ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Register the option and its sanitizer.
	 */
	public static function register_settings() {
		register_setting(
			'ausha_podcast',
			self::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
				'default'           => array(),
			)
		);
	}

	/**
	 * Sanitize and validate submitted settings.
	 *
	 * @param array $input Raw input.
	 * @return array
	 */
	public static function sanitize( $input ) {
		$current = ausha_podcast_get_settings();
		$input   = is_array( $input ) ? $input : array();

		$output = $current;

		if ( isset( $input['shows'] ) && is_array( $input['shows'] ) ) {
			$shows   = array();
			$seen    = array();
			$invalid = false;
			foreach ( $input['shows'] as $row ) {
				if ( ! is_array( $row ) || ! empty( $row['remove'] ) ) {
					continue;
				}
				$feed_url = esc_url_raw( trim( isset( $row['feed_url'] ) && is_string( $row['feed_url'] ) ? $row['feed_url'] : '' ) );
				if ( '' === $feed_url ) {
					continue;
				}
				$show_id = ausha_podcast_show_id_from_url( $feed_url );
				if ( ! $show_id ) {
					$invalid = true;
					continue;
				}
				if ( isset( $seen[ $show_id ] ) ) {
					continue;
				}
				$seen[ $show_id ] = true;
				$shows[]          = array(
					'feed_url'      => 'https://feed.ausha.co/' . $show_id,
					'language'      => isset( $row['language'] ) && is_string( $row['language'] ) ? sanitize_key( $row['language'] ) : '',
					'category'      => isset( $row['category'] ) && is_scalar( $row['category'] ) ? absint( $row['category'] ) : 0,
					// Per-show overrides ('' = use the global setting).
					'auto_import'   => isset( $row['auto_import'] ) ? (int) (bool) $row['auto_import'] : 1,
					'content_type'  => ( isset( $row['content_type'] ) && is_string( $row['content_type'] ) && in_array( $row['content_type'], array( 'post', 'ausha_episode' ), true ) ) ? $row['content_type'] : '',
					'import_status' => ( isset( $row['import_status'] ) && is_string( $row['import_status'] ) && in_array( $row['import_status'], array( 'publish', 'draft' ), true ) ) ? $row['import_status'] : '',
					'player_color'  => ( isset( $row['player_color'] ) && is_string( $row['player_color'] ) && sanitize_hex_color( $row['player_color'] ) ) ? $row['player_color'] : '',
					'player_dark'   => ( isset( $row['player_dark'] ) && is_scalar( $row['player_dark'] ) && in_array( (string) $row['player_dark'], array( '0', '1' ), true ) ) ? (string) $row['player_dark'] : '',
				);
			}
			if ( $invalid ) {
				add_settings_error(
					self::OPTION,
					'ausha_invalid_feed',
					__( 'This is not a valid Ausha feed URL. It must look like https://feed.ausha.co/xxxxxxx. Only Ausha feeds are supported.', 'ausha-podcast' )
				);
			}
			$output['shows']    = $shows;
			$output['feed_url'] = ''; // Legacy setting, superseded by 'shows'.
			if ( $shows !== ( is_array( $current['shows'] ) ? $current['shows'] : array() ) ) {
				Ausha_Feed::clear_cache();
			}
		}

		$output['content_type']   = ( isset( $input['content_type'] ) && Ausha_Cpt::POST_TYPE === $input['content_type'] ) ? Ausha_Cpt::POST_TYPE : 'post';
		$output['post_category']  = isset( $input['post_category'] ) ? absint( $input['post_category'] ) : 0;
		$output['auto_import']    = empty( $input['auto_import'] ) ? 0 : 1;
		$output['import_status']  = ( isset( $input['import_status'] ) && 'draft' === $input['import_status'] ) ? 'draft' : 'publish';
		$output['import_images']  = empty( $input['import_images'] ) ? 0 : 1;
		$output['import_excerpt'] = empty( $input['import_excerpt'] ) ? 0 : 1;

		$cover                   = isset( $input['episode_cover'] ) ? $input['episode_cover'] : 'small';
		$output['episode_cover'] = in_array( $cover, array( 'theme', 'small', 'hidden' ), true ) ? $cover : 'small';
		$output['player_dark']    = empty( $input['player_dark'] ) ? 0 : 1;
		$output['show_transcript'] = empty( $input['show_transcript'] ) ? 0 : 1;

		$frequency                = isset( $input['sync_frequency'] ) ? $input['sync_frequency'] : 'hourly';
		$output['sync_frequency'] = in_array( $frequency, array( 'ausha_15min', 'hourly', 'twicedaily', 'daily' ), true ) ? $frequency : 'hourly';

		$color                  = isset( $input['player_color'] ) ? sanitize_hex_color( $input['player_color'] ) : '';
		$output['player_color'] = $color ? $color : '#751cbf';

		return $output;
	}

	/**
	 * After saving: reschedule the cron with the new frequency/state.
	 */
	public static function on_settings_saved() {
		Ausha_Importer::reschedule();
	}

	/**
	 * Add, update or remove one show (Shows page forms).
	 */
	public static function handle_save_show() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'ausha-podcast' ) );
		}
		check_admin_referer( 'ausha_save_show' );

		$settings = ausha_podcast_get_settings();
		$shows    = ausha_podcast_get_shows();

		// $_REQUEST: saving uses POST forms, the "Remove" row action is a nonced GET link.
		// Every read is constrained to a scalar first: array-shaped input
		// (e.g. show_id[]=x) must never reach the stored configuration.
		$feed_url = isset( $_REQUEST['feed_url'] ) && is_string( $_REQUEST['feed_url'] ) ? esc_url_raw( wp_unslash( $_REQUEST['feed_url'] ) ) : '';
		$show_id  = isset( $_REQUEST['show_id'] ) && is_string( $_REQUEST['show_id'] ) ? preg_replace( '/[^A-Za-z0-9]/', '', wp_unslash( $_REQUEST['show_id'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- scalar-checked then validated against [A-Za-z0-9] (Ausha IDs are case-sensitive).
		$language = isset( $_REQUEST['language'] ) && is_string( $_REQUEST['language'] ) ? sanitize_key( wp_unslash( $_REQUEST['language'] ) ) : '';
		$category = isset( $_REQUEST['category'] ) && is_scalar( $_REQUEST['category'] ) ? absint( $_REQUEST['category'] ) : 0;
		$remove   = ! empty( $_REQUEST['remove_show'] );

		// Per-show overrides ('' = use the global setting).
		$overrides = array(
			'auto_import'   => empty( $_REQUEST['show_auto_import'] ) ? 0 : 1,
			'content_type'  => ( isset( $_REQUEST['content_type'] ) && is_string( $_REQUEST['content_type'] ) && in_array( sanitize_key( wp_unslash( $_REQUEST['content_type'] ) ), array( 'post', 'ausha_episode' ), true ) ) ? sanitize_key( wp_unslash( $_REQUEST['content_type'] ) ) : '',
			'import_status' => ( isset( $_REQUEST['import_status'] ) && is_string( $_REQUEST['import_status'] ) && in_array( sanitize_key( wp_unslash( $_REQUEST['import_status'] ) ), array( 'publish', 'draft' ), true ) ) ? sanitize_key( wp_unslash( $_REQUEST['import_status'] ) ) : '',
			'player_dark'   => ( isset( $_REQUEST['player_dark'] ) && is_string( $_REQUEST['player_dark'] ) && in_array( sanitize_key( wp_unslash( $_REQUEST['player_dark'] ) ), array( '0', '1' ), true ) ) ? sanitize_key( wp_unslash( $_REQUEST['player_dark'] ) ) : '',
			'player_color'  => '',
		);
		if ( ! empty( $_REQUEST['use_custom_color'] ) && isset( $_REQUEST['player_color'] ) && is_string( $_REQUEST['player_color'] ) ) {
			$hex                       = sanitize_hex_color( wp_unslash( $_REQUEST['player_color'] ) );
			$overrides['player_color'] = $hex ? $hex : '';
		}

		$feedback  = 'updated';
		$target_id = '' === $show_id ? ausha_podcast_show_id_from_url( $feed_url ) : $show_id;

		if ( ! $target_id ) {
			$feedback = 'invalid';
		} elseif ( $remove ) {
			$shows    = array_values(
				array_filter(
					$shows,
					function ( $s ) use ( $target_id ) {
						return $s['show_id'] !== $target_id;
					}
				)
			);
			$feedback = 'removed';
		} else {
			$found = false;
			foreach ( $shows as &$s ) {
				if ( $s['show_id'] === $target_id ) {
					$s['language'] = $language;
					$s['category'] = $category;
					$s             = array_merge( $s, $overrides );
					$found         = true;
				}
			}
			unset( $s );
			if ( ! $found ) {
				$shows[]  = array_merge(
					array(
						'show_id'  => $target_id,
						'feed_url' => 'https://feed.ausha.co/' . $target_id,
						'language' => $language,
						'category' => $category,
					),
					$overrides
				);
				$feedback = 'added';
			}
		}

		if ( 'invalid' !== $feedback ) {
			$settings['shows']    = array_map(
				function ( $s ) {
					return array(
						'feed_url'      => $s['feed_url'],
						'language'      => $s['language'],
						'category'      => $s['category'],
						'auto_import'   => isset( $s['auto_import'] ) ? (int) $s['auto_import'] : 1,
						'content_type'  => isset( $s['content_type'] ) ? $s['content_type'] : '',
						'import_status' => isset( $s['import_status'] ) ? $s['import_status'] : '',
						'player_color'  => isset( $s['player_color'] ) ? $s['player_color'] : '',
						'player_dark'   => isset( $s['player_dark'] ) ? $s['player_dark'] : '',
					);
				},
				$shows
			);
			$settings['feed_url'] = '';
			update_option( 'ausha_podcast_settings', $settings );
			Ausha_Feed::clear_cache();
			Ausha_Importer::reschedule();

			// A newly added show is imported right away in the background.
			if ( 'added' === $feedback && ! empty( $settings['auto_import'] ) && ! empty( $overrides['auto_import'] ) ) {
				Ausha_Importer::queue_now();
			}
		}

		wp_safe_redirect( add_query_arg( array( 'page' => self::PAGE, 'ausha_show' => $feedback ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Shows page: one card per configured show, an "add" form and the
	 * synchronization button.
	 */
	public static function render_shows_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		require_once AUSHA_PODCAST_DIR . 'includes/class-ausha-shows-table.php';

		$shows     = ausha_podcast_get_shows();
		$languages = ausha_podcast_active_languages();
		$last_sync = get_option( 'ausha_podcast_last_sync' );

		// Rows for the list table.
		$rows = array();
		foreach ( $shows as $show ) {
			$feed = Ausha_Feed::fetch( $show['feed_url'], true );
			$term = Ausha_Cpt::get_show_term( $show['show_id'] );
			$cat  = $show['category'] ? get_term( (int) $show['category'], 'category' ) : null;

			$rows[] = array(
				'auto_import'   => (int) $show['auto_import'],
				'show_id'       => $show['show_id'],
				'title'         => is_wp_error( $feed ) ? '' : $feed['title'],
				'image'         => is_wp_error( $feed ) ? '' : $feed['image'],
				'error'         => is_wp_error( $feed ) ? $feed->get_error_message() : '',
				'imported'      => $term ? (int) $term->count : 0,
				'feed_count'    => is_wp_error( $feed ) ? 0 : count( $feed['episodes'] ),
				'language'      => $show['language'],
				'language_name' => isset( $languages[ $show['language'] ] ) ? $languages[ $show['language'] ] : '',
				'category'      => (int) $show['category'],
				'category_name' => ( $cat && ! is_wp_error( $cat ) ) ? $cat->name : '',
			);
		}

		// Add/edit happen on their own screen: ?view=add or ?edit=<showId>.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display-only state.
		$editing = null;
		if ( isset( $_GET['edit'] ) && is_string( $_GET['edit'] ) ) {
			$edit_id = preg_replace( '/[^A-Za-z0-9]/', '', wp_unslash( $_GET['edit'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- scalar-checked then validated against [A-Za-z0-9] (Ausha IDs are case-sensitive).
			foreach ( $shows as $show ) {
				if ( $show['show_id'] === $edit_id ) {
					$editing = $show;
					break;
				}
			}
		}
		if ( $editing || ( isset( $_GET['view'] ) && 'add' === $_GET['view'] ) ) {
			self::render_show_form( $editing, $languages );
			return;
		}
		if ( isset( $_GET['ausha_show'] ) ) {
			$messages = array(
				'added'   => array( 'success', __( 'Show added. Its episodes are being imported in the background.', 'ausha-podcast' ) ),
				'updated' => array( 'success', __( 'Show updated.', 'ausha-podcast' ) ),
				'removed' => array( 'success', __( 'Show removed. Its already-imported episodes were kept.', 'ausha-podcast' ) ),
				'invalid' => array( 'error', __( 'This is not a valid Ausha feed URL. It must look like https://feed.ausha.co/xxxxxxx. Only Ausha feeds are supported.', 'ausha-podcast' ) ),
			);
			$key      = is_string( $_GET['ausha_show'] ) ? sanitize_key( wp_unslash( $_GET['ausha_show'] ) ) : '';
			if ( isset( $messages[ $key ] ) ) {
				$extra = '';
				if ( 'invalid' === $key ) {
					$extra = ' <a href="' . esc_url( ausha_podcast_cta_url( 'wp-plugin-invalid-feed' ) ) . '" target="_blank" rel="noopener">'
						. esc_html__( 'Not hosted on Ausha yet? Create your show or migrate it for free — Ausha imports your existing RSS feed automatically.', 'ausha-podcast' )
						. '</a>';
				}
				printf(
					'<div class="notice notice-%s is-dismissible"><p>%s%s</p></div>',
					esc_attr( $messages[ $key ][0] ),
					esc_html( $messages[ $key ][1] ),
					$extra // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built and escaped above.
				);
			}
		}
		if ( isset( $_GET['ausha_sync'] ) && 'queued' === $_GET['ausha_sync'] ) {
			printf(
				'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
				esc_html__( 'Import started. It runs in the background, batch after batch — you can leave this page.', 'ausha-podcast' )
			);
		}
		// phpcs:enable

		if ( Ausha_Importer::is_importing() ) {
			printf(
				'<div class="notice notice-info"><p><span class="spinner is-active" style="float:none;margin:0 8px 0 0;"></span>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: 1: number of imported episodes, 2: number of episodes left to import. */
						__( 'Import in progress: %1$d episodes imported, %2$d left. This page refreshes automatically.', 'ausha-podcast' ),
						Ausha_Importer::imported_count(),
						is_array( $last_sync ) && isset( $last_sync['remaining'] ) ? (int) $last_sync['remaining'] : 0
					)
				)
			);
		}
		?>
		<div class="wrap ausha-settings">
			<h1 class="wp-heading-inline" style="display:flex;align-items:center;gap:12px;">
				<img src="<?php echo esc_url( AUSHA_PODCAST_URL . 'assets/ausha-logo.svg' ); ?>" alt="Ausha" style="height:36px;width:auto;" />
				<span style="font-weight:400;color:#50575e;font-size:18px;"><?php esc_html_e( 'Shows', 'ausha-podcast' ); ?></span>
			</h1>
			<hr class="wp-header-end" />

			<div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin:16px 0 4px;">
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::PAGE . '&view=add' ) ); ?>" class="ausha-btn"><?php esc_html_e( 'Add a show', 'ausha-podcast' ); ?></a>
			</div>

			<?php // Preview the welcome panel anytime with &ausha_preview_welcome=1. ?>
			<?php if ( ! $shows || isset( $_GET['ausha_preview_welcome'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
				<div class="ausha-welcome">
					<img src="<?php echo esc_url( AUSHA_PODCAST_URL . 'assets/violet-planet.png' ); ?>" alt="" class="ausha-welcome__img" style="top:-70px;left:-50px;width:200px;" />
					<img src="<?php echo esc_url( AUSHA_PODCAST_URL . 'assets/floating-astronaut.png' ); ?>" alt="" class="ausha-welcome__img" style="right:-30px;bottom:-40px;width:280px;" />
					<div class="ausha-welcome__content">
						<h2 style="color:#fff;font-size:30px;line-height:1.2;margin:0 0 14px;"><?php esc_html_e( 'Welcome! Connect your first show', 'ausha-podcast' ); ?></h2>
						<p style="font-size:15px;line-height:1.6;margin:0 0 10px;color:rgba(255,255,255,.92);">
							<?php esc_html_e( 'Paste your Ausha RSS feed below: your episodes will be imported automatically, and the Ausha player will be available everywhere on your site.', 'ausha-podcast' ); ?>
						</p>
						<p style="font-size:15px;line-height:1.6;margin:0 0 22px;color:rgba(255,255,255,.92);">
							<?php esc_html_e( 'Podcast hosted elsewhere, or no podcast yet? Ausha hosts and distributes your show everywhere, with powerful marketing tools — migrating is free and automatic from your existing RSS feed.', 'ausha-podcast' ); ?>
						</p>
						<div style="display:flex;gap:14px;flex-wrap:wrap;align-items:center;">
							<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::PAGE . '&view=add' ) ); ?>" style="display:inline-block;background:#fff;color:#751CBF;font-weight:600;font-size:15px;padding:13px 30px;border-radius:10px;text-decoration:none;">
								<?php esc_html_e( 'Add my show', 'ausha-podcast' ); ?>
							</a>
							<a href="<?php echo esc_url( ausha_podcast_cta_url( 'wp-plugin-welcome', 'https://app.ausha.co/login/register' ) ); ?>" target="_blank" rel="noopener" style="display:inline-block;background:transparent;color:#fff;border:2px solid rgba(255,255,255,.85);font-weight:600;font-size:15px;padding:11px 28px;border-radius:10px;text-decoration:none;">
								<?php esc_html_e( 'Try Ausha for free', 'ausha-podcast' ); ?>
							</a>
						</div>
						<p style="margin:12px 0 0;font-size:12px;color:rgba(255,255,255,.75);"><?php esc_html_e( 'No credit card needed', 'ausha-podcast' ); ?></p>
					</div>
				</div>
			<?php endif; ?>

			<?php if ( $shows && is_array( $last_sync ) && ! empty( $last_sync['time'] ) ) : ?>
				<p style="opacity:.75;">
					<?php
					printf(
						/* translators: %s: human-readable time difference. */
						esc_html__( 'Last synchronization: %s ago.', 'ausha-podcast' ),
						esc_html( human_time_diff( $last_sync['time'] ) )
					);
					if ( ! empty( $last_sync['error'] ) ) {
						echo ' <span style="color:#b32d2e;">' . esc_html( $last_sync['error'] ) . '</span>';
					}
					?>
				</p>
			<?php endif; ?>

			<?php
			$table = new Ausha_Shows_Table( $rows, (bool) $languages );
			$table->prepare_items();
			$table->display();
			?>
		</div>
		<?php
	}

	/**
	 * Dedicated add / edit screen for one show.
	 *
	 * @param array|null $editing   The show being edited, or null when adding.
	 * @param array      $languages Active languages (slug => name).
	 */
	protected static function render_show_form( $editing, $languages ) {
		$back = admin_url( 'admin.php?page=' . self::PAGE );
		?>
		<div class="wrap ausha-settings">
			<h1><?php echo $editing ? esc_html__( 'Edit show', 'ausha-podcast' ) : esc_html__( 'Add a show', 'ausha-podcast' ); ?></h1>
			<p><a href="<?php echo esc_url( $back ); ?>">&larr; <?php esc_html_e( 'Back to the shows list', 'ausha-podcast' ); ?></a></p>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="max-width:680px;">
				<input type="hidden" name="action" value="ausha_save_show" />
				<?php wp_nonce_field( 'ausha_save_show' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="ausha-feed-url"><?php esc_html_e( 'Ausha RSS feed URL', 'ausha-podcast' ); ?></label></th>
						<td>
							<?php if ( $editing ) : ?>
								<input type="hidden" name="show_id" value="<?php echo esc_attr( $editing['show_id'] ); ?>" />
								<input type="url" id="ausha-feed-url" class="regular-text" value="<?php echo esc_attr( $editing['feed_url'] ); ?>" readonly />
							<?php else : ?>
								<input name="feed_url" type="url" id="ausha-feed-url" class="regular-text" required placeholder="https://feed.ausha.co/xxxxxxx" />
								<p class="description"><?php esc_html_e( 'You can find each RSS feed URL in your Ausha dashboard, under Settings → Distribution. Only Ausha feeds (feed.ausha.co) are supported. Add several shows to import and display all of them on this site.', 'ausha-podcast' ); ?></p>
							<?php endif; ?>
						</td>
					</tr>
					<?php if ( $languages ) : ?>
						<tr>
							<th scope="row"><label for="ausha-show-language"><?php esc_html_e( 'Language', 'ausha-podcast' ); ?></label></th>
							<td>
								<select name="language" id="ausha-show-language">
									<option value=""><?php esc_html_e( '— Default —', 'ausha-podcast' ); ?></option>
									<?php foreach ( $languages as $slug => $name ) : ?>
										<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $editing && $slug === $editing['language'] ); ?>><?php echo esc_html( $name ); ?></option>
									<?php endforeach; ?>
								</select>
								<p class="description"><?php esc_html_e( 'Imported episodes get this language.', 'ausha-podcast' ); ?></p>
							</td>
						</tr>
					<?php endif; ?>
					<tr>
						<th scope="row"><label for="ausha-show-category"><?php esc_html_e( 'Blog post category', 'ausha-podcast' ); ?></label></th>
						<td>
							<?php
							wp_dropdown_categories(
								array(
									'name'              => 'category',
									'id'                => 'ausha-show-category',
									'selected'          => $editing ? (int) $editing['category'] : 0,
									'show_option_none'  => __( '— No category —', 'ausha-podcast' ),
									'option_none_value' => 0,
									'hide_empty'        => false,
								)
							);
							?>
							<p class="description"><?php esc_html_e( 'Only used when episodes are imported as blog posts.', 'ausha-podcast' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Episode import', 'ausha-podcast' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="show_auto_import" value="1" <?php checked( ! $editing || ! empty( $editing['auto_import'] ) ); ?> />
								<?php esc_html_e( 'Import the episodes of this show', 'ausha-podcast' ); ?>
							</label>
							<p class="description"><?php esc_html_e( 'Uncheck to use this show only in players and lists, without creating content.', 'ausha-podcast' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ausha-show-content-type"><?php esc_html_e( 'Import episodes as', 'ausha-podcast' ); ?></label></th>
						<td>
							<select name="content_type" id="ausha-show-content-type">
								<option value=""><?php esc_html_e( '— Default (global setting) —', 'ausha-podcast' ); ?></option>
								<option value="post" <?php selected( $editing && 'post' === $editing['content_type'] ); ?>><?php esc_html_e( 'Blog posts', 'ausha-podcast' ); ?></option>
								<option value="ausha_episode" <?php selected( $editing && 'ausha_episode' === $editing['content_type'] ); ?>><?php esc_html_e( 'Episodes (dedicated content type, with its own /episodes/ archive page)', 'ausha-podcast' ); ?></option>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ausha-show-status"><?php esc_html_e( 'Status of imported episodes', 'ausha-podcast' ); ?></label></th>
						<td>
							<select name="import_status" id="ausha-show-status">
								<option value=""><?php esc_html_e( '— Default (global setting) —', 'ausha-podcast' ); ?></option>
								<option value="publish" <?php selected( $editing && 'publish' === $editing['import_status'] ); ?>><?php esc_html_e( 'Publish immediately', 'ausha-podcast' ); ?></option>
								<option value="draft" <?php selected( $editing && 'draft' === $editing['import_status'] ); ?>><?php esc_html_e( 'Save as draft', 'ausha-podcast' ); ?></option>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Player color', 'ausha-podcast' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="use_custom_color" value="1" <?php checked( $editing && ! empty( $editing['player_color'] ) ); ?> />
								<?php esc_html_e( 'Use a specific color for this show', 'ausha-podcast' ); ?>
							</label>
							<input type="color" name="player_color" value="<?php echo esc_attr( $editing && $editing['player_color'] ? $editing['player_color'] : ausha_podcast_get_settings()['player_color'] ); ?>" style="vertical-align:middle;margin-left:8px;" />
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ausha-show-dark"><?php esc_html_e( 'Dark mode', 'ausha-podcast' ); ?></label></th>
						<td>
							<select name="player_dark" id="ausha-show-dark">
								<option value=""><?php esc_html_e( '— Default (global setting) —', 'ausha-podcast' ); ?></option>
								<option value="0" <?php selected( $editing && '0' === $editing['player_dark'] ); ?>><?php esc_html_e( 'Light player', 'ausha-podcast' ); ?></option>
								<option value="1" <?php selected( $editing && '1' === $editing['player_dark'] ); ?>><?php esc_html_e( 'Dark player', 'ausha-podcast' ); ?></option>
							</select>
						</td>
					</tr>
				</table>
				<p class="submit">
					<button type="submit" class="button button-primary"><?php echo $editing ? esc_html__( 'Save', 'ausha-podcast' ) : esc_html__( 'Add', 'ausha-podcast' ); ?></button>
					<a class="button" href="<?php echo esc_url( $back ); ?>"><?php esc_html_e( 'Cancel', 'ausha-podcast' ); ?></a>
				</p>
			</form>
		</div>
		<?php
	}

	/**
	 * "Sync now" button handler.
	 */
	public static function handle_sync_now() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'ausha-podcast' ) );
		}
		check_admin_referer( 'ausha_sync_now' );

		// Schedule the import in the background and return immediately:
		// running it inline here can exceed the gateway timeout (504) on
		// shows with a large back catalog. An optional show_id restricts
		// the run to one show (per-row "Sync now" action).
		$only = isset( $_REQUEST['show_id'] ) && is_string( $_REQUEST['show_id'] ) ? preg_replace( '/[^A-Za-z0-9]/', '', wp_unslash( $_REQUEST['show_id'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- scalar-checked then validated against [A-Za-z0-9] (Ausha IDs are case-sensitive).
		Ausha_Importer::queue_now( $only );

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'       => self::PAGE,
					'ausha_sync' => 'queued',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Render the settings page.
	 */
	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$settings = ausha_podcast_get_settings();
		$shows    = ausha_podcast_get_shows();

		settings_errors( self::OPTION );
		?>
		<div class="wrap ausha-settings">
			<h1 style="display:flex;align-items:center;gap:12px;">
				<img src="<?php echo esc_url( AUSHA_PODCAST_URL . 'assets/ausha-logo.svg' ); ?>" alt="Ausha" style="height:36px;width:auto;" />
				<span style="font-weight:400;color:#50575e;font-size:18px;"><?php esc_html_e( 'Settings', 'ausha-podcast' ); ?></span>
			</h1>

			<form method="post" action="options.php">
				<?php settings_fields( 'ausha_podcast' ); ?>

				<h2><?php esc_html_e( 'Automatic episode import', 'ausha-podcast' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Automatic import', 'ausha-podcast' ); ?></th>
						<td>
							<label>
								<input name="<?php echo esc_attr( self::OPTION ); ?>[auto_import]" type="checkbox" value="1" <?php checked( $settings['auto_import'] ); ?> />
								<?php esc_html_e( 'Automatically create content for existing episodes and each new episode', 'ausha-podcast' ); ?>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Import episodes as', 'ausha-podcast' ); ?></th>
						<td>
							<label style="display:block;margin-bottom:4px;">
								<input name="<?php echo esc_attr( self::OPTION ); ?>[content_type]" type="radio" value="post" <?php checked( 'post', $settings['content_type'] ); ?> />
								<?php esc_html_e( 'Blog posts', 'ausha-podcast' ); ?>
							</label>
							<label style="display:block;">
								<input name="<?php echo esc_attr( self::OPTION ); ?>[content_type]" type="radio" value="<?php echo esc_attr( Ausha_Cpt::POST_TYPE ); ?>" <?php checked( Ausha_Cpt::POST_TYPE, $settings['content_type'] ); ?> />
								<?php esc_html_e( 'Episodes (dedicated content type, with its own /episodes/ archive page)', 'ausha-podcast' ); ?>
							</label>
						</td>
					</tr>

					<tr>
						<th scope="row"><?php esc_html_e( 'Status of imported episodes', 'ausha-podcast' ); ?></th>
						<td>
							<label style="margin-right:16px;">
								<input name="<?php echo esc_attr( self::OPTION ); ?>[import_status]" type="radio" value="publish" <?php checked( 'publish', $settings['import_status'] ); ?> />
								<?php esc_html_e( 'Publish immediately', 'ausha-podcast' ); ?>
							</label>
							<label>
								<input name="<?php echo esc_attr( self::OPTION ); ?>[import_status]" type="radio" value="draft" <?php checked( 'draft', $settings['import_status'] ); ?> />
								<?php esc_html_e( 'Save as draft', 'ausha-podcast' ); ?>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ausha-frequency"><?php esc_html_e( 'Check for new episodes', 'ausha-podcast' ); ?></label></th>
						<td>
							<select name="<?php echo esc_attr( self::OPTION ); ?>[sync_frequency]" id="ausha-frequency">
								<option value="ausha_15min" <?php selected( 'ausha_15min', $settings['sync_frequency'] ); ?>><?php esc_html_e( 'Every 15 minutes', 'ausha-podcast' ); ?></option>
								<option value="hourly" <?php selected( 'hourly', $settings['sync_frequency'] ); ?>><?php esc_html_e( 'Every hour', 'ausha-podcast' ); ?></option>
								<option value="twicedaily" <?php selected( 'twicedaily', $settings['sync_frequency'] ); ?>><?php esc_html_e( 'Twice a day', 'ausha-podcast' ); ?></option>
								<option value="daily" <?php selected( 'daily', $settings['sync_frequency'] ); ?>><?php esc_html_e( 'Once a day', 'ausha-podcast' ); ?></option>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Featured images', 'ausha-podcast' ); ?></th>
						<td>
							<label>
								<input name="<?php echo esc_attr( self::OPTION ); ?>[import_images]" type="checkbox" value="1" <?php checked( $settings['import_images'] ); ?> />
								<?php esc_html_e( 'Use the episode cover as featured image', 'ausha-podcast' ); ?>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Cover on the episode page', 'ausha-podcast' ); ?></th>
						<td>
							<label style="display:block;margin-bottom:4px;">
								<input name="<?php echo esc_attr( self::OPTION ); ?>[episode_cover]" type="radio" value="small" <?php checked( 'small', $settings['episode_cover'] ); ?> />
								<?php esc_html_e( 'Reduced and centered (recommended: the cover is square)', 'ausha-podcast' ); ?>
							</label>
							<label style="display:block;margin-bottom:4px;">
								<input name="<?php echo esc_attr( self::OPTION ); ?>[episode_cover]" type="radio" value="theme" <?php checked( 'theme', $settings['episode_cover'] ); ?> />
								<?php esc_html_e( 'Theme default (often full width)', 'ausha-podcast' ); ?>
							</label>
							<label style="display:block;">
								<input name="<?php echo esc_attr( self::OPTION ); ?>[episode_cover]" type="radio" value="hidden" <?php checked( 'hidden', $settings['episode_cover'] ); ?> />
								<?php esc_html_e( 'Hidden (the player already shows the artwork)', 'ausha-podcast' ); ?>
							</label>
							<p class="description"><?php esc_html_e( 'Only affects the single episode page. Episode lists keep their thumbnails.', 'ausha-podcast' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Excerpts', 'ausha-podcast' ); ?></th>
						<td>
							<label>
								<input name="<?php echo esc_attr( self::OPTION ); ?>[import_excerpt]" type="checkbox" value="1" <?php checked( $settings['import_excerpt'] ); ?> />
								<?php esc_html_e( 'Generate a clean excerpt for each episode (links removed)', 'ausha-podcast' ); ?>
							</label>
							<p class="description"><?php esc_html_e( 'Uncheck to display no excerpt at all for episodes, even if the theme usually shows one.', 'ausha-podcast' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Transcript', 'ausha-podcast' ); ?></th>
						<td>
							<label>
								<input name="<?php echo esc_attr( self::OPTION ); ?>[show_transcript]" type="checkbox" value="1" <?php checked( $settings['show_transcript'] ); ?> />
								<?php esc_html_e( 'Display the episode transcript on the page, when available in the RSS feed', 'ausha-podcast' ); ?>
							</label>
							<p class="description"><?php esc_html_e( 'Shown as a collapsible “Episode transcript” section below the episode notes. Turning this off hides all transcripts without editing the posts.', 'ausha-podcast' ); ?></p>
						</td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Player appearance', 'ausha-podcast' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="ausha-color"><?php esc_html_e( 'Player color', 'ausha-podcast' ); ?></label></th>
						<td><input name="<?php echo esc_attr( self::OPTION ); ?>[player_color]" type="color" id="ausha-color" value="<?php echo esc_attr( $settings['player_color'] ); ?>" /></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Dark mode', 'ausha-podcast' ); ?></th>
						<td>
							<label>
								<input name="<?php echo esc_attr( self::OPTION ); ?>[player_dark]" type="checkbox" value="1" <?php checked( $settings['player_dark'] ); ?> />
								<?php esc_html_e( 'Use the dark version of the player', 'ausha-podcast' ); ?>
							</label>
						</td>
					</tr>
				</table>

				<?php submit_button(); ?>
			</form>

			<?php if ( $shows ) : ?>
				<hr />
				<h2><?php esc_html_e( 'How to embed the player', 'ausha-podcast' ); ?></h2>
				<p><?php esc_html_e( 'In the block editor (Gutenberg), add the “Ausha Player” block: it can play your latest episode, a specific episode, or your whole show as a playlist.', 'ausha-podcast' ); ?></p>
				<p>
					<?php esc_html_e( 'You can also use the shortcode anywhere:', 'ausha-podcast' ); ?>
					<code>[ausha_player]</code>,
					<code>[ausha_player mode="playlist"]</code>,
					<code>[ausha_player episode="y88MlhGLM64a"]</code>
				</p>
			<?php endif; ?>
		</div>
		<?php
	}
}
