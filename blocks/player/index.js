/**
 * Ausha Player block — editor script (no build step).
 */
( function ( wp ) {
	'use strict';

	var el = wp.element.createElement;
	var useState = wp.element.useState;
	var useEffect = wp.element.useEffect;
	var registerBlockType = wp.blocks.registerBlockType;
	var InspectorControls = wp.blockEditor.InspectorControls;
	var useBlockProps = wp.blockEditor.useBlockProps;
	var PanelBody = wp.components.PanelBody;
	var SelectControl = wp.components.SelectControl;
	var ToggleControl = wp.components.ToggleControl;
	var ColorPalette = wp.components.ColorPalette;
	var BaseControl = wp.components.BaseControl;
	var Notice = wp.components.Notice;
	var Spinner = wp.components.Spinner;
	var ServerSideRender = wp.serverSideRender;
	var apiFetch = wp.apiFetch;
	var __ = wp.i18n.__;

	var BALL_PATH =
		'M209.35,0c-64.51,0-116.73,52.25-116.73,116.8,0,11.46,1.68,22.63,4.75,32.97l18.99-26.83c2.79-3.91,6.7-6.43,11.45-7.26,4.75-.84,9.22,.28,13.13,3.07,3.91,2.79,6.42,6.71,7.26,11.46,.84,4.75-.28,9.22-3.07,13.13l-29.88,42.19c3.35,4.75,7.26,8.94,11.17,13.13l79.03-110.93c5.59-7.82,16.48-9.78,24.58-4.19,3.91,2.79,6.42,6.71,7.26,11.46,.84,4.75-.28,9.22-3.07,13.13l-79.59,111.49c5.31,2.79,10.89,5.31,16.76,7.26l51.66-72.65c5.58-7.82,16.48-9.78,24.57-4.19,3.91,2.79,6.42,6.71,7.26,11.46,.84,4.75-.28,9.22-3.07,13.13l-41.89,58.68c64.51,0,116.45-52.25,116.45-116.8C326.09,52.25,273.86,0,209.35,0Z';

	function aushaBallIcon( size ) {
		return el(
			'svg',
			{
				xmlns: 'http://www.w3.org/2000/svg',
				viewBox: '92.62 0 233.47 233.6',
				width: size || 24,
				height: size || 24,
				'aria-hidden': 'true',
			},
			el(
				'defs',
				{},
				el(
					'linearGradient',
					{
						id: 'ausha-ball-gradient-block',
						x1: '228.46',
						y1: '767.8',
						x2: '408.76',
						y2: '608.31',
						gradientTransform: 'translate(-111 802.94) scale(1 -1)',
						gradientUnits: 'userSpaceOnUse',
					},
					el( 'stop', { offset: '0', stopColor: '#ec2aff' } ),
					el( 'stop', { offset: '0.14', stopColor: '#c925ec' } ),
					el( 'stop', { offset: '0.35', stopColor: '#9b1fd2' } ),
					el( 'stop', { offset: '0.51', stopColor: '#7e1cc2' } ),
					el( 'stop', { offset: '0.61', stopColor: '#741bbd' } ),
					el( 'stop', { offset: '1', stopColor: '#35249e' } )
				)
			),
			el( 'path', {
				d: BALL_PATH,
				fill: 'url(#ausha-ball-gradient-block)',
			} )
		);
	}

	registerBlockType( 'ausha/player', {
		icon: aushaBallIcon(),
		edit: function ( props ) {
			var attributes = props.attributes;
			var setAttributes = props.setAttributes;

			var episodesState = useState( null );
			var episodes = episodesState[ 0 ];
			var setEpisodes = episodesState[ 1 ];

			var showsState = useState( [] );
			var shows = showsState[ 0 ];
			var setShows = showsState[ 1 ];

			var defaultsState = useState( null );
			var defaults = defaultsState[ 0 ];
			var setDefaults = defaultsState[ 1 ];

			var errorState = useState( '' );
			var error = errorState[ 0 ];
			var setError = errorState[ 1 ];

			useEffect(
				function () {
					var cancelled = false;
					setEpisodes( null );
					apiFetch( {
						path:
							'/ausha/v1/episodes' +
							( attributes.showId
								? '?show=' + encodeURIComponent( attributes.showId )
								: '' ),
					} )
						.then( function ( data ) {
							if ( ! cancelled ) {
								setEpisodes( data.episodes || [] );
								setShows( data.shows || [] );
								setDefaults( data.defaults || null );
							}
						} )
						.catch( function ( err ) {
							if ( ! cancelled ) {
								setError(
									( err && err.message ) ||
										__( 'Unable to load the episode list.', 'ausha-podcast' )
								);
								setEpisodes( [] );
							}
						} );
					return function () {
						cancelled = true;
					};
				},
				[ attributes.showId ]
			);

			var episodeOptions = [
				{ value: '', label: __( '— Choose an episode —', 'ausha-podcast' ) },
			];
			( episodes || [] ).forEach( function ( ep ) {
				episodeOptions.push( {
					value: ep.podcastId,
					label: ( ep.date ? ep.date + ' — ' : '' ) + ep.title,
				} );
			} );

			var controls = el(
				InspectorControls,
				{},
				el(
					PanelBody,
					{ title: __( 'Player settings', 'ausha-podcast' ), initialOpen: true },
					shows.length > 1 &&
						el( SelectControl, {
							label: __( 'Show', 'ausha-podcast' ),
							value: attributes.showId || shows[ 0 ].showId,
							options: shows.map( function ( s ) {
								return { value: s.showId, label: s.title };
							} ),
							onChange: function ( value ) {
								setAttributes( { showId: value, podcastId: '' } );
							},
						} ),
					el( SelectControl, {
						label: __( 'What to play', 'ausha-podcast' ),
						value: attributes.mode || 'latest',
						options: [
							{ value: 'latest', label: __( 'Latest episode', 'ausha-podcast' ) },
							{ value: 'episode', label: __( 'A specific episode', 'ausha-podcast' ) },
							{ value: 'playlist', label: __( 'Whole show (playlist)', 'ausha-podcast' ) },
						],
						onChange: function ( value ) {
							setAttributes( { mode: value } );
						},
					} ),
					attributes.mode === 'episode' &&
						( episodes === null
							? el( Spinner, {} )
							: el( SelectControl, {
									label: __( 'Episode', 'ausha-podcast' ),
									value: attributes.podcastId || '',
									options: episodeOptions,
									onChange: function ( value ) {
										setAttributes( { podcastId: value } );
									},
							  } ) ),
					error &&
						el( Notice, { status: 'warning', isDismissible: false }, error ),
					el(
						BaseControl,
						{
							label: __( 'Player color', 'ausha-podcast' ),
							help: attributes.color
								? undefined
								: __( 'Currently following the global plugin setting.', 'ausha-podcast' ),
						},
						el( ColorPalette, {
							value:
								attributes.color ||
								( defaults && defaults.playerColor ) ||
								undefined,
							onChange: function ( value ) {
								setAttributes( { color: value || '' } );
							},
						} )
					),
					el( ToggleControl, {
						label: __( 'Dark mode', 'ausha-podcast' ),
						// Undefined attribute = the block follows the global
						// plugin setting: show that effective value.
						checked:
							attributes.dark === undefined
								? !! ( defaults && defaults.playerDark )
								: !! attributes.dark,
						help:
							attributes.dark === undefined
								? __( 'Currently following the global plugin setting.', 'ausha-podcast' )
								: undefined,
						onChange: function ( value ) {
							setAttributes( { dark: value } );
						},
					} )
				)
			);

			var needsEpisode =
				attributes.mode === 'episode' && ! attributes.podcastId;

			var preview = needsEpisode
				? el(
						'div',
						{
							style: {
								padding: '24px',
								border: '1px dashed #949494',
								borderRadius: '4px',
								textAlign: 'center',
								display: 'flex',
								flexDirection: 'column',
								alignItems: 'center',
								gap: '8px',
							},
						},
						aushaBallIcon( 40 ),
						__(
							'Choose an episode in the block settings on the right.',
							'ausha-podcast'
						)
				  )
				: el( ServerSideRender, {
						block: 'ausha/player',
						attributes: attributes,
				  } );

			return el(
				'div',
				useBlockProps(),
				controls,
				preview
			);
		},

		// Dynamic block: rendered server-side.
		save: function () {
			return null;
		},
	} );

	registerBlockType( 'ausha/episodes', {
		title: __( 'Ausha Episodes List', 'ausha-podcast' ),
		description: __(
			'A list of your imported podcast episodes, with players.',
			'ausha-podcast'
		),
		icon: aushaBallIcon(),
		category: 'widgets',
		attributes: {
			show: { type: 'string', default: '' },
			count: { type: 'number', default: 10 },
			players: { type: 'boolean', default: true },
			archive: { type: 'boolean', default: false },
		},
		edit: function ( props ) {
			var attributes = props.attributes;
			var setAttributes = props.setAttributes;

			var showsState = useState( [] );
			var shows = showsState[ 0 ];
			var setShows = showsState[ 1 ];

			useEffect( function () {
				var cancelled = false;
				apiFetch( { path: '/ausha/v1/episodes' } )
					.then( function ( data ) {
						if ( ! cancelled ) {
							setShows( data.shows || [] );
						}
					} )
					.catch( function () {} );
				return function () {
					cancelled = true;
				};
			}, [] );

			var showOptions = [
				{ value: '', label: __( 'All shows', 'ausha-podcast' ) },
			].concat(
				shows.map( function ( s ) {
					return { value: s.showId, label: s.title };
				} )
			);

			return el(
				'div',
				useBlockProps(),
				el(
					InspectorControls,
					{},
					el(
						PanelBody,
						{ title: __( 'List settings', 'ausha-podcast' ), initialOpen: true },
						shows.length > 1 &&
							el( SelectControl, {
								label: __( 'Show', 'ausha-podcast' ),
								value: attributes.show || '',
								options: showOptions,
								onChange: function ( value ) {
									setAttributes( { show: value } );
								},
							} ),
						el( wp.components.RangeControl, {
							label: __( 'Number of episodes', 'ausha-podcast' ),
							min: 1,
							max: 50,
							value: attributes.count,
							onChange: function ( value ) {
								setAttributes( { count: value } );
							},
						} ),
						el( ToggleControl, {
							label: __( 'Embed a player for each episode', 'ausha-podcast' ),
							checked: !! attributes.players,
							onChange: function ( value ) {
								setAttributes( { players: value } );
							},
						} )
					)
				),
				el( ServerSideRender, {
					block: 'ausha/episodes',
					attributes: attributes,
				} )
			);
		},
		save: function () {
			return null;
		},
	} );
	registerBlockType( 'ausha/shows', {
		title: __( 'Ausha Shows List', 'ausha-podcast' ),
		description: __(
			'All your connected shows, with links to their episode pages.',
			'ausha-podcast'
		),
		icon: aushaBallIcon(),
		category: 'widgets',
		edit: function () {
			return el(
				'div',
				useBlockProps(),
				el( ServerSideRender, { block: 'ausha/shows' } )
			);
		},
		save: function () {
			return null;
		},
	} );
} )( window.wp );
