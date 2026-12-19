<?php
/**
 * Plugin Name:       LP Video
 * Description:       Video's en shorts van het YouTube-kanaal van de Libertaire Partij: haalt ze automatisch op, deelt ze in als video of short en toont ze op de site. Neemt de video-functies van LP Core over (zelfde posttype, links en shortcodes).
 * Version:           1.5.0
 * Update URI:        https://github.com/Libertarische-Partij/lp-video
 * Requires at least: 6.5
 * Requires PHP:      8.1
 * Author:            Libertaire Partij
 * License:           GPL-2.0-or-later
 * Text Domain:       lp-video
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/includes/github-updater.php'; // Updates via GitHub-releases.

const LP_VIDEO_VERSION = '1.5.0';
const LP_VIDEO_HOOK    = 'lp_video_run';
const LP_VIDEO_TYPE    = 'lp_youtube_video';
const LP_VIDEO_PER_RUN = 20; // Maximaal aantal nieuwe video's per ronde (elke video kost een afbeelding downloaden).

define( 'LP_VIDEO_URL', plugin_dir_url( __FILE__ ) );

/* =========================================================================
 * Instellingen
 * ====================================================================== */

function lp_video_settings(): array {
	$s = get_option( 'lp_video_settings', array() );
	return wp_parse_args(
		is_array( $s ) ? $s : array(),
		array(
			'kanaal'    => '@LPvideokanaal',
			'kanaal_id' => '',
			'status'    => 'publish',
			'shorts'    => 1,
			'home'      => 'video',
		)
	);
}

function lp_video_api_key(): string {
	return trim( (string) get_option( 'lp_integrations_youtube_api_key', '' ) );
}

/* =========================================================================
 * Posttype (zelfde naam, URL en velden als in LP Core en het oude thema)
 * ====================================================================== */

add_action( 'init', 'lp_video_register', 10 );

function lp_video_register(): void {
	if ( ! post_type_exists( LP_VIDEO_TYPE ) ) {
		register_post_type(
			LP_VIDEO_TYPE,
			array(
				'labels'        => array(
					'name'               => "Youtube video's",
					'singular_name'      => 'Youtube video',
					'menu_name'          => 'Youtube videos',
					'all_items'          => 'Alle Youtube videos',
					'add_new_item'       => 'Nieuwe Youtube video toevoegen',
					'edit_item'          => 'Youtube video bewerken',
					'search_items'       => "Video's zoeken",
					'not_found'          => "Geen video's gevonden",
				),
				'public'        => true,
				'show_in_rest'  => true,
				'has_archive'   => false,
				'menu_icon'     => 'dashicons-video-alt3',
				'menu_position' => 26,
				'supports'      => array( 'title', 'editor', 'thumbnail', 'autosave', 'custom-fields' ),
				'rewrite'       => array( 'slug' => 'youtube-videos', 'with_front' => false ),
			)
		);
	}
	$meta = array(
		'single'        => true,
		'show_in_rest'  => true,
		'auth_callback' => static fn() => current_user_can( 'edit_posts' ),
	);
	register_post_meta( LP_VIDEO_TYPE, '_youtube_video_id', $meta + array( 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ) );
	register_post_meta( LP_VIDEO_TYPE, '_youtube_video_publish_timestamp', $meta + array( 'type' => 'integer' ) );
	register_post_meta( LP_VIDEO_TYPE, '_youtube_video_soort', $meta + array( 'type' => 'string', 'sanitize_callback' => 'lp_video_sanitize_soort' ) );
}

function lp_video_sanitize_soort( $v ): string {
	return in_array( $v, array( 'video', 'short' ), true ) ? $v : '';
}

function lp_video_id( int $post_id ): string {
	return (string) get_post_meta( $post_id, '_youtube_video_id', true );
}

function lp_video_soort( int $post_id ): string {
	return 'short' === get_post_meta( $post_id, '_youtube_video_soort', true ) ? 'short' : 'video';
}

function lp_video_timestamp( int $post_id ): int {
	$raw = get_post_meta( $post_id, '_youtube_video_publish_timestamp', true );
	if ( is_numeric( $raw ) ) {
		return (int) $raw;
	}
	if ( is_string( $raw ) && '' !== $raw && false !== strtotime( $raw ) ) {
		return (int) strtotime( $raw );
	}
	return (int) get_post_time( 'U', true, $post_id );
}

/* =========================================================================
 * Ophalen bij YouTube
 * ====================================================================== */

function lp_video_http_args(): array {
	// SOCS-cookie: anders stuurt YouTube servers in de EU naar een toestemmingspagina.
	return array(
		'timeout'    => 20,
		'user-agent' => 'Mozilla/5.0 (compatible; stemlp.nl LP Video/' . LP_VIDEO_VERSION . ')',
		'cookies'    => array( new WP_Http_Cookie( array( 'name' => 'SOCS', 'value' => 'CAI', 'domain' => '.youtube.com' ) ) ),
	);
}

/**
 * Kanaal-ID (UC…) bij een @naam, kanaallink of ID. Wordt bewaard in de instellingen.
 */
function lp_video_channel_id( bool $refresh = false ) {
	$s = lp_video_settings();
	$k = trim( (string) $s['kanaal'] );
	if ( preg_match( '~(UC[\w-]{22})~', $k, $m ) ) {
		return $m[1];
	}
	if ( ! $refresh && str_starts_with( (string) $s['kanaal_id'], 'UC' ) ) {
		return $s['kanaal_id'];
	}
	$handle = '';
	if ( preg_match( '~@([\w.-]+)~', $k, $m ) ) {
		$handle = $m[1];
	} elseif ( preg_match( '~^[\w.-]+$~', $k ) ) {
		$handle = $k;
	}
	if ( '' === $handle ) {
		return new WP_Error( 'lp_video', 'Vul bij Kanaal een @naam, kanaallink of kanaal-ID (UC…) in.' );
	}
	$id  = '';
	$key = lp_video_api_key();
	if ( $key ) {
		$res  = wp_remote_get( add_query_arg( array( 'part' => 'id', 'forHandle' => '@' . $handle, 'key' => $key ), 'https://www.googleapis.com/youtube/v3/channels' ), array( 'timeout' => 20 ) );
		$body = is_wp_error( $res ) ? array() : json_decode( wp_remote_retrieve_body( $res ), true );
		$id   = (string) ( $body['items'][0]['id'] ?? '' );
	}
	if ( '' === $id ) {
		$res = wp_remote_get( 'https://www.youtube.com/@' . rawurlencode( $handle ), lp_video_http_args() );
		if ( ! is_wp_error( $res ) && preg_match( '~(?:"externalId"|"channelId"|channel/)\W*(UC[\w-]{22})~', wp_remote_retrieve_body( $res ), $m ) ) {
			$id = $m[1];
		}
	}
	if ( '' === $id ) {
		// Laatste redmiddel: het kanaal-ID dat LP Core al had.
		$old = (string) get_option( 'lp_integrations_youtube_channel_id', '' );
		if ( str_starts_with( $old, 'UC' ) ) {
			$id = $old;
		}
	}
	if ( '' === $id ) {
		return new WP_Error( 'lp_video', 'Kanaal @' . $handle . ' niet gevonden.' );
	}
	$s['kanaal_id'] = $id;
	update_option( 'lp_video_settings', $s, false );
	return $id;
}

/**
 * Video's uit een afspeellijst van het kanaal, nieuwste eerst.
 * Met API-sleutel: tot $pages × 50 stuks. Zonder: de RSS-feed (15 nieuwste).
 *
 * @return array<int,array{id:string,title:string,description:string,published:string,thumb:string}>|WP_Error
 */
function lp_video_list( string $playlist, int $pages = 1 ) {
	$key = lp_video_api_key();
	$out = array();
	if ( $key ) {
		$token = '';
		for ( $p = 0; $p < max( 1, $pages ); $p++ ) {
			$url  = add_query_arg( array_filter( array( 'part' => 'snippet,contentDetails', 'playlistId' => $playlist, 'maxResults' => 50, 'pageToken' => $token, 'key' => $key ) ), 'https://www.googleapis.com/youtube/v3/playlistItems' );
			$res  = wp_remote_get( $url, array( 'timeout' => 20 ) );
			if ( is_wp_error( $res ) ) {
				return $res;
			}
			$code = (int) wp_remote_retrieve_response_code( $res );
			$body = json_decode( wp_remote_retrieve_body( $res ), true );
			if ( 404 === $code ) {
				return $out; // Lijst bestaat niet: het kanaal heeft (nog) niets van deze soort.
			}
			if ( 200 !== $code || ! is_array( $body ) ) {
				return new WP_Error( 'lp_video', 'YouTube API: ' . ( $body['error']['message'] ?? 'HTTP ' . $code ) );
			}
			foreach ( (array) ( $body['items'] ?? array() ) as $it ) {
				$vid = (string) ( $it['contentDetails']['videoId'] ?? '' );
				$pub = (string) ( $it['contentDetails']['videoPublishedAt'] ?? '' );
				if ( '' === $vid || '' === $pub ) {
					continue; // Privé of verwijderd.
				}
				$t     = $it['snippet']['thumbnails'] ?? array();
				$out[] = array(
					'id'          => $vid,
					'title'       => (string) ( $it['snippet']['title'] ?? $vid ),
					'description' => (string) ( $it['snippet']['description'] ?? '' ),
					'published'   => $pub,
					'thumb'       => (string) ( $t['maxres']['url'] ?? $t['standard']['url'] ?? $t['high']['url'] ?? '' ),
				);
			}
			$token = (string) ( $body['nextPageToken'] ?? '' );
			if ( '' === $token ) {
				break;
			}
		}
		return $out;
	}

	$res = wp_remote_get( 'https://www.youtube.com/feeds/videos.xml?playlist_id=' . rawurlencode( $playlist ), lp_video_http_args() );
	if ( is_wp_error( $res ) ) {
		return $res;
	}
	$code = (int) wp_remote_retrieve_response_code( $res );
	if ( 404 === $code ) {
		return $out;
	}
	if ( 200 !== $code ) {
		return new WP_Error( 'lp_video', 'YouTube-feed: HTTP ' . $code );
	}
	$prev = libxml_use_internal_errors( true );
	$xml  = simplexml_load_string( wp_remote_retrieve_body( $res ) );
	libxml_use_internal_errors( $prev );
	if ( ! $xml ) {
		return new WP_Error( 'lp_video', 'YouTube-feed kon niet worden gelezen.' );
	}
	foreach ( $xml->entry as $e ) {
		$yt    = $e->children( 'http://www.youtube.com/xml/schemas/2015' );
		$media = $e->children( 'http://search.yahoo.com/mrss/' )->group;
		$vid   = (string) $yt->videoId;
		if ( '' === $vid ) {
			continue;
		}
		$out[] = array(
			'id'          => $vid,
			'title'       => (string) $e->title,
			'description' => $media ? (string) $media->description : '',
			'published'   => (string) $e->published,
			'thumb'       => 'https://i.ytimg.com/vi/' . $vid . '/maxresdefault.jpg',
		);
	}
	return $out;
}

/**
 * Short of gewone video? YouTube geeft /shorts/{id} alleen voor shorts zonder doorsturen.
 */
function lp_video_detect_soort( string $vid ): string {
	$res = wp_remote_head( 'https://www.youtube.com/shorts/' . rawurlencode( $vid ), array( 'redirection' => 0 ) + lp_video_http_args() );
	if ( is_wp_error( $res ) ) {
		return '';
	}
	$code = (int) wp_remote_retrieve_response_code( $res );
	$loc  = (string) wp_remote_retrieve_header( $res, 'location' );
	if ( 200 === $code ) {
		return 'short';
	}
	if ( $code >= 300 && $code < 400 && str_contains( $loc, 'watch' ) ) {
		return 'video';
	}
	return '';
}

/**
 * @param string[] $ids
 * @return array<string,int> video-ID => post-ID
 */
function lp_video_existing( array $ids ): array {
	global $wpdb;
	$ids = array_values( array_unique( array_filter( $ids ) ) );
	if ( ! $ids ) {
		return array();
	}
	$out = array();
	foreach ( array_chunk( $ids, 200 ) as $chunk ) {
		$ph   = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT pm.meta_value v, pm.post_id p FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE p.post_type = %s AND p.post_status <> 'auto-draft' AND pm.meta_key = '_youtube_video_id' AND pm.meta_value IN ($ph)", array_merge( array( LP_VIDEO_TYPE ), $chunk ) ) );
		foreach ( $rows as $r ) {
			$out[ (string) $r->v ] = (int) $r->p;
		}
	}
	return $out;
}

function lp_video_insert( array $item, string $soort, string $status ): int {
	$ts      = strtotime( $item['published'] ) ?: time();
	$post_id = wp_insert_post(
		array(
			'post_type'     => LP_VIDEO_TYPE,
			'post_status'   => $status,
			'post_title'    => sanitize_text_field( $item['title'] ),
			'post_content'  => sanitize_textarea_field( $item['description'] ),
			'post_date_gmt' => gmdate( 'Y-m-d H:i:s', $ts ),
			'post_date'     => wp_date( 'Y-m-d H:i:s', $ts ),
			'meta_input'    => array(
				'_youtube_video_id'                => $item['id'],
				'_youtube_video_publish_timestamp' => $ts,
				'_youtube_video_soort'             => $soort,
			),
		),
		true
	);
	if ( is_wp_error( $post_id ) ) {
		return 0;
	}
	$thumbs = array_filter( array( $item['thumb'], 'https://i.ytimg.com/vi/' . $item['id'] . '/hqdefault.jpg' ) );
	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/media.php';
	require_once ABSPATH . 'wp-admin/includes/image.php';
	foreach ( array_unique( $thumbs ) as $url ) {
		$tmp = download_url( $url, 20 );
		if ( is_wp_error( $tmp ) ) {
			continue;
		}
		$att = media_handle_sideload( array( 'name' => 'youtube_' . $item['id'] . '.jpg', 'tmp_name' => $tmp ), $post_id, sanitize_text_field( $item['title'] ) );
		if ( is_wp_error( $att ) ) {
			wp_delete_file( $tmp );
			continue;
		}
		set_post_thumbnail( $post_id, $att );
		break;
	}
	return (int) $post_id;
}

/**
 * Eén ronde: nieuwe video's en shorts ophalen en bestaande indelen.
 *
 * @param bool $deep Hele kanaal doorlopen (alle pagina's) in plaats van alleen het nieuwste.
 */
function lp_video_run( bool $deep = false ): array {
	if ( get_transient( 'lp_video_lock' ) ) {
		return array( 'Er loopt al een ronde; probeer het over een paar minuten opnieuw.' );
	}
	set_transient( 'lp_video_lock', 1, 10 * MINUTE_IN_SECONDS );
	if ( function_exists( 'set_time_limit' ) ) {
		@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
	}
	$deep = $deep || (bool) get_option( 'lp_video_backlog', false );
	$log  = array();
	$s    = lp_video_settings();
	$cid  = lp_video_channel_id();
	if ( is_wp_error( $cid ) ) {
		$log[] = $cid->get_error_message();
		return lp_video_finish( $log, false );
	}
	$base   = substr( $cid, 2 );
	$lists  = array( 'video' => array( 'UULF' . $base, 'UULV' . $base ) );
	$lists['short'] = array( 'UUSH' . $base );
	$pages  = $deep ? 40 : 1;
	$status = 'draft' === $s['status'] ? 'draft' : 'publish';
	$left   = LP_VIDEO_PER_RUN;
	$more   = false;
	$known  = array();
	$ok     = true;

	foreach ( $lists as $soort => $playlists ) {
		$items = array();
		foreach ( $playlists as $pl ) {
			$got = lp_video_list( $pl, $pages );
			if ( is_wp_error( $got ) ) {
				$log[] = $got->get_error_message();
				$ok    = false;
				continue;
			}
			$items = array_merge( $items, $got );
		}
		$existing = lp_video_existing( wp_list_pluck( $items, 'id' ) );
		$new      = 0;
		$ingedeeld = 0;
		foreach ( $items as $it ) {
			$known[ $it['id'] ] = $soort;
			if ( isset( $existing[ $it['id'] ] ) ) {
				$pid = $existing[ $it['id'] ];
				if ( get_post_meta( $pid, '_youtube_video_soort', true ) !== $soort ) {
					update_post_meta( $pid, '_youtube_video_soort', $soort );
					++$ingedeeld;
				}
				continue;
			}
			if ( 'short' === $soort && empty( $s['shorts'] ) ) {
				continue;
			}
			if ( $left <= 0 ) {
				$more = true;
				continue;
			}
			if ( lp_video_insert( $it, $soort, $status ) ) {
				++$new;
				--$left;
			}
		}
		$naam  = 'short' === $soort ? 'shorts' : "video's";
		$log[] = sprintf( '%s: %d gevonden, %d nieuw%s.', ucfirst( $naam ), count( $items ), $new, $ingedeeld ? ', ' . $ingedeeld . ' opnieuw ingedeeld' : '' );
	}

	// Bestaande posts zonder soort die niet in de lijsten stonden: per stuk navragen (maximaal 40 per ronde).
	if ( $deep ) {
		$todo = get_posts(
			array(
				'post_type'   => LP_VIDEO_TYPE,
				'post_status' => 'any',
				'numberposts' => 40,
				'fields'      => 'ids',
				'meta_query'  => array( array( 'key' => '_youtube_video_soort', 'compare' => 'NOT EXISTS' ) ), // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);
		$n = 0;
		foreach ( $todo as $pid ) {
			$vid   = lp_video_id( $pid );
			$soort = $known[ $vid ] ?? lp_video_detect_soort( $vid );
			update_post_meta( $pid, '_youtube_video_soort', $soort ?: 'video' );
			++$n;
		}
		if ( $n ) {
			$log[] = sprintf( '%d oudere video\'s zonder soort ingedeeld.', $n );
		}
		if ( 40 === count( $todo ) ) {
			$more = true;
		}
	}
	if ( $more ) {
		$log[] = 'Er staat nog meer klaar; de volgende ronde gaat verder.';
	}
	update_option( 'lp_video_backlog', $more && $ok, false );
	return lp_video_finish( $log, $ok );
}

function lp_video_finish( array $log, bool $ok ): array {
	update_option( 'lp_video_log', array( 'time' => time(), 'ok' => $ok, 'lines' => $log ), false );
	delete_transient( 'lp_video_lock' );
	return $log;
}

add_action( LP_VIDEO_HOOK, static fn() => lp_video_run() );

add_action(
	'init',
	static function (): void {
		if ( ! wp_next_scheduled( LP_VIDEO_HOOK ) ) {
			wp_schedule_event( time() + 120, 'hourly', LP_VIDEO_HOOK );
		}
	}
);

register_activation_hook(
	__FILE__,
	static function (): void {
		lp_video_register();
		flush_rewrite_rules();
		wp_clear_scheduled_hook( 'lp_core_youtube_import' );
		update_option( 'lp_video_backlog', true, false ); // Eerste rondes: alles indelen.
		if ( ! wp_next_scheduled( LP_VIDEO_HOOK ) ) {
			wp_schedule_event( time() + 60, 'hourly', LP_VIDEO_HOOK );
		}
	}
);

register_deactivation_hook( __FILE__, static fn() => wp_clear_scheduled_hook( LP_VIDEO_HOOK ) );

/* =========================================================================
 * Weergave: shortcodes (zelfde namen als in LP Core)
 * ====================================================================== */

add_action(
	'init',
	static function (): void {
		// Op init (niet pas bij de voorkant), zodat ook de blokeditor de opmaak kan laden.
		wp_register_style( 'lp-video', LP_VIDEO_URL . 'lp-video.css', wp_style_is( 'lp-core', 'registered' ) ? array( 'lp-core' ) : array(), LP_VIDEO_VERSION );
	},
	15
);

/*
 * Blokken voor de video-shortcodes (categorie "Libertaire Partij"), via de blokmodule van LP Core.
 * Zonder LP Core werken de shortcodes gewoon; dan zijn er alleen geen blokken.
 */
add_action(
	'init',
	static function (): void {
		if ( ! function_exists( 'lp_core_register_shortcode_blocks' ) ) {
			return;
		}
		$aantal = static fn( int $default, int $max = 48 ): array => array( 'type' => 'number', 'label' => 'Aantal', 'default' => $default, 'min' => 1, 'max' => $max );
		$pagina = array( 'type' => 'select', 'label' => 'Paginering', 'default' => '0', 'options' => array( '0' => 'Uit', '1' => 'Aan' ) );
		lp_core_register_shortcode_blocks(
			'lp',
			array(
				'videos'       => array(
					'title'        => "LP Video's",
					'icon'         => 'video-alt3',
					'desc'         => "De nieuwste video's van het YouTube-kanaal, als kaarten.",
					'shortcode'    => 'lp_youtube_videos',
					'editor_style' => 'lp-video',
					'fields'       => array( 'count' => $aantal( 3 ), 'paginate' => $pagina ),
				),
				'shorts'       => array(
					'title'        => 'LP Shorts',
					'icon'         => 'smartphone',
					'desc'         => 'De nieuwste shorts van het YouTube-kanaal, staand naast elkaar.',
					'shortcode'    => 'lp_youtube_shorts',
					'editor_style' => 'lp-video',
					'fields'       => array( 'count' => $aantal( 4 ), 'paginate' => $pagina ),
				),
				'video-speler' => array(
					'title'        => 'LP Videospeler',
					'icon'         => 'controls-play',
					'desc'         => 'De YouTube-speler van de video of short.',
					'context'      => 'Wordt gevuld op de pagina van een video of short.',
					'shortcode'    => 'lp_youtube_embed',
					'editor_style' => 'lp-video',
					'fields'       => array(),
				),
				'video-datum'  => array(
					'title'     => 'LP Videodatum',
					'icon'      => 'calendar',
					'desc'      => 'De datum waarop de video op YouTube verscheen.',
					'context'   => 'Wordt gevuld op de pagina van een video of short.',
					'shortcode' => 'lp_youtube_date',
					'fields'    => array(),
				),
				'video-meer'   => array(
					'title'        => 'LP Meer video\'s of shorts',
					'icon'         => 'playlist-video',
					'desc'         => "Onder een video: 3 andere video's, onder een short: 4 andere shorts, met een knop naar het overzicht.",
					'context'      => 'Wordt gevuld op de pagina van een video of short.',
					'shortcode'    => 'lp_video_meer',
					'editor_style' => 'lp-video',
					'fields'       => array(),
				),
				'video-home'   => array(
					'title'        => 'LP Videoblok homepage',
					'icon'         => 'format-video',
					'desc'         => "Video's of shorts, zoals ingesteld bij Youtube videos → Instellingen → Homepage, met kop en knop.",
					'shortcode'    => 'lp_video_home',
					'editor_style' => 'lp-video',
					'fields'       => array(),
				),
			)
		);
	},
	25
);

function lp_video_enqueue(): void {
	if ( wp_style_is( 'lp-core', 'registered' ) ) {
		wp_enqueue_style( 'lp-core' );
	}
	wp_enqueue_style( 'lp-video' );
}

function lp_video_card( WP_Post $post, bool $show_label = false ): string {
	$soort = lp_video_soort( $post->ID );
	$vid   = lp_video_id( $post->ID );
	$size  = 'short' === $soort ? 'large' : 'medium_large';
	$image = get_the_post_thumbnail( $post, $size, array( 'alt' => '', 'loading' => 'lazy' ) );
	if ( ! $image && $vid ) {
		$image = '<img src="' . esc_url( 'https://i.ytimg.com/vi/' . rawurlencode( $vid ) . '/hqdefault.jpg' ) . '" alt="" loading="lazy">';
	}
	$ts    = lp_video_timestamp( $post->ID );
	$badge = $ts ? '<span class="lp-date-badge" aria-hidden="true"><span class="lp-date-badge__day">' . esc_html( wp_date( 'j', $ts ) ) . '</span><span class="lp-date-badge__month">' . esc_html( rtrim( wp_date( 'M', $ts ), '.' ) ) . '</span></span>' : '';
	$url   = get_permalink( $post );
	$label = ( $show_label && 'short' === $soort ) ? '<span class="lp-video-label">Short</span>' : '';
	$after = '';
	if ( 'video' === $soort ) {
		$excerpt = wp_trim_words( wp_strip_all_tags( $post->post_content ), 18 );
		$after   = '' !== $excerpt ? '<p class="lp-card__text lp-card__excerpt">' . esc_html( $excerpt ) . '</p>' : '';
	}
	$html  = '<article class="lp-card lp-card--video lp-card--' . esc_attr( $soort ) . ( 'video' === $soort ? ' lp-card--boxed' : '' ) . '">';
	// De afbeelding linkt naar hetzelfde als de titel: verborgen voor toetsenbord en schermlezer (WCAG 2.4.4).
	$html .= '<a class="lp-card__image" href="' . esc_url( $url ) . '" tabindex="-1" aria-hidden="true">' . $image . $badge . $label . '<span class="lp-play" aria-hidden="true"></span></a>';
	$html .= '<div class="lp-card__body">';
	if ( $ts ) {
		$html .= '<div class="lp-card__meta"><time datetime="' . esc_attr( wp_date( 'Y-m-d', $ts ) ) . '">' . esc_html( wp_date( 'D j F Y', $ts ) ) . '</time></div>';
	}
	$sr    = '' !== $label ? '<span class="screen-reader-text"> (short)</span>' : '';
	$html .= '<h3 class="lp-card__title"><a href="' . esc_url( $url ) . '">' . esc_html( get_the_title( $post ) ) . $sr . '</a></h3>' . $after . '</div></article>';
	return $html;
}

function lp_video_grid( array $atts, string $default_soort ): string {
	lp_video_enqueue();
	$atts  = shortcode_atts( array( 'count' => 3, 'paginate' => 0, 'exclude_current' => 0, 'soort' => $default_soort, 'titel' => '' ), $atts );
	$soort = in_array( $atts['soort'], array( 'video', 'short', 'alle' ), true ) ? $atts['soort'] : $default_soort;
	if ( $atts['exclude_current'] && is_singular( LP_VIDEO_TYPE ) && 'alle' !== $soort ) {
		$soort = lp_video_soort( get_queried_object_id() ); // Bij een short: andere shorts eronder.
	}
	$qv    = 'short' === $soort ? 'spagina' : 'vpagina';
	$paged = $atts['paginate'] ? max( 1, absint( $_GET[ $qv ] ?? 1 ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification

	$args = array(
		'post_type'      => LP_VIDEO_TYPE,
		'post_status'    => 'publish',
		'posts_per_page' => max( 1, absint( $atts['count'] ) ),
		'paged'          => $paged,
		'orderby'        => array( 'lp_ts' => 'DESC', 'date' => 'DESC' ),
		'no_found_rows'  => ! $atts['paginate'],
		'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery
			'relation' => 'AND',
			'lp_ts'    => array( 'key' => '_youtube_video_publish_timestamp', 'type' => 'NUMERIC', 'compare' => 'EXISTS' ),
		),
	);
	if ( 'short' === $soort ) {
		$args['meta_query'][] = array( 'key' => '_youtube_video_soort', 'value' => 'short' );
	} elseif ( 'video' === $soort ) {
		$args['meta_query'][] = array(
			'relation' => 'OR',
			array( 'key' => '_youtube_video_soort', 'value' => 'short', 'compare' => '!=' ),
			array( 'key' => '_youtube_video_soort', 'compare' => 'NOT EXISTS' ),
		);
	}
	if ( $atts['exclude_current'] && is_singular( LP_VIDEO_TYPE ) ) {
		$args['post__not_in'] = array( get_queried_object_id() );
	}
	$q = new WP_Query( $args );
	if ( ! $q->have_posts() ) {
		return '';
	}
	$html = '';
	if ( '' !== $atts['titel'] ) {
		$html .= '<h2 class="lp-video-heading">' . esc_html( $atts['titel'] ) . '</h2>';
	}
	$html .= '<div class="lp-grid ' . ( 'short' === $soort ? 'lp-grid--shorts' : 'lp-grid--videos' ) . '">';
	foreach ( $q->posts as $post ) {
		$html .= lp_video_card( $post, 'alle' === $soort );
	}
	$html .= '</div>';
	if ( $atts['paginate'] && $q->max_num_pages > 1 ) {
		$html .= '<nav class="lp-pagination" aria-label="' . esc_attr( 'short' === $soort ? 'Shorts paginering' : "Video's paginering" ) . '">' . paginate_links(
			array(
				'base'      => esc_url_raw( add_query_arg( $qv, '%#%' ) ),
				'format'    => '',
				'current'   => $paged,
				'total'     => $q->max_num_pages,
				'prev_text' => '‹ Vorige',
				'next_text' => 'Volgende ›',
			)
		) . '</nav>';
	}
	return $html;
}

add_action(
	'init',
	static function (): void {
		// Na LP Core registreren, zodat deze versies gelden.
		add_shortcode( 'lp_youtube_videos', static fn( $atts ) => lp_video_grid( (array) $atts, 'video' ) );
		add_shortcode( 'lp_video_home', 'lp_video_home' );
		add_shortcode( 'lp_video_meer', 'lp_video_meer' );
		add_shortcode( 'lp_youtube_shorts', static fn( $atts ) => lp_video_grid( (array) $atts + array( 'count' => 8 ), 'short' ) );
		add_shortcode(
			'lp_youtube_embed',
			static function (): string {
				$pid = get_the_ID();
				$vid = $pid ? lp_video_id( $pid ) : '';
				if ( '' === $vid ) {
					return '';
				}
				lp_video_enqueue();
				$short = 'short' === lp_video_soort( $pid );
				// youtube-nocookie + Complianz blokkeert de iframe tot er toestemming is.
				// Vaste breedte/hoogte als startmaat: zonder die attributen begint een iframe op 300×150
				// en tekent de YouTube-speler zich soms op die kleine maat in de linkerbovenhoek.
				$wh = $short ? ' width="720" height="1280"' : ' width="1280" height="720"';
				return '<div class="lp-embed' . ( $short ? ' lp-embed--short' : '' ) . '"><iframe' . $wh . ' src="' . esc_url( 'https://www.youtube-nocookie.com/embed/' . rawurlencode( $vid ) . '?playsinline=1&rel=0' ) . '" title="' . esc_attr( get_the_title( $pid ) ) . '" allow="accelerometer; encrypted-media; gyroscope; picture-in-picture; fullscreen" allowfullscreen></iframe></div>';
			}
		);
		add_shortcode(
			'lp_youtube_date',
			static function (): string {
				$pid = get_the_ID();
				$ts  = $pid ? lp_video_timestamp( $pid ) : 0;
				return $ts ? '<time datetime="' . esc_attr( wp_date( 'Y-m-d', $ts ) ) . '">' . esc_html( wp_date( get_option( 'date_format' ), $ts ) ) . '</time>' : '';
			}
		);
	},
	30
);

/**
 * Pagina met alle shorts (de pagina met slug "shorts"), of anders de video'spagina.
 */
function lp_video_shorts_url(): string {
	$page = get_page_by_path( 'shorts' );
	if ( $page && 'publish' === $page->post_status ) {
		return (string) get_permalink( $page );
	}
	return home_url( '/videos/' );
}

/**
 * Overzichtspagina met video's én shorts (slug "video-en-shorts"), of anders de video'spagina.
 */
function lp_video_overview_url(): string {
	$page = get_page_by_path( 'video-en-shorts' );
	if ( $page && 'publish' === $page->post_status ) {
		return (string) get_permalink( $page );
	}
	return home_url( '/videos/' );
}

/**
 * [lp_video_home] — het videoblok op de homepage: video's of shorts, zoals ingesteld bij LP Video.
 */
function lp_video_home(): string {
	$short = 'short' === lp_video_settings()['home'];
	$grid  = $short ? lp_video_grid( array( 'count' => 4 ), 'short' ) : lp_video_grid( array( 'count' => 3 ), 'video' );
	if ( '' === $grid ) {
		return '';
	}
	$title = $short ? 'Shorts' : "Video's";
	$label = $short ? 'Meer shorts' : "Meer video's";
	$url   = lp_video_overview_url();
	return '<h2 class="wp-block-heading has-text-align-center">' . esc_html( $title ) . '</h2>' . $grid
		. '<div class="wp-block-buttons is-content-justification-center is-layout-flex" style="display:flex;justify-content:center"><div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a></div></div>';
}

/**
 * [lp_video_meer] — onder een losse video of short: "Meer video's" (3) of "Meer shorts" (4), met een knop naar het overzicht.
 */
function lp_video_meer(): string {
	$pid   = is_singular( LP_VIDEO_TYPE ) ? get_queried_object_id() : (int) get_the_ID();
	$short = $pid && 'short' === lp_video_soort( $pid );
	$grid  = lp_video_grid( array( 'count' => $short ? 4 : 3, 'exclude_current' => 1 ), $short ? 'short' : 'video' );
	if ( '' === $grid ) {
		return '';
	}
	$title = $short ? 'Meer shorts' : "Meer video's";
	$label = $short ? 'Alle shorts' : "Alle video's";
	$url   = $short ? lp_video_shorts_url() : home_url( '/videos/' );
	return '<h2 class="wp-block-heading">' . esc_html( $title ) . '</h2>' . $grid
		. '<div class="wp-block-buttons is-content-justification-center is-layout-flex" style="display:flex;justify-content:center"><div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a></div></div>';
}

/* =========================================================================
 * Beheer: veld in de editor, kolom en filter in de lijst
 * ====================================================================== */

add_action(
	'add_meta_boxes_' . LP_VIDEO_TYPE,
	static fn() => add_meta_box( 'lp-video', 'Video-gegevens', 'lp_video_metabox', LP_VIDEO_TYPE, 'side', 'high' )
);

function lp_video_metabox( WP_Post $post ): void {
	wp_nonce_field( 'lp_video_save', 'lp_video_nonce' );
	$id    = lp_video_id( $post->ID );
	$ts    = lp_video_timestamp( $post->ID );
	$soort = lp_video_soort( $post->ID );
	?>
	<p><label for="lp-video-id"><strong>YouTube video-ID</strong></label><br>
	<input type="text" id="lp-video-id" name="lp_video_id" value="<?php echo esc_attr( $id ); ?>" class="widefat" placeholder="bijv. KmYes_8h2w4"></p>
	<p><label for="lp-video-date"><strong>Gepubliceerd op YouTube</strong></label><br>
	<input type="datetime-local" id="lp-video-date" name="lp_video_date" value="<?php echo esc_attr( $ts ? wp_date( 'Y-m-d\TH:i', $ts ) : '' ); ?>" class="widefat"></p>
	<p><label for="lp-video-soort"><strong>Soort</strong></label><br>
	<select id="lp-video-soort" name="lp_video_soort" class="widefat">
		<option value="video" <?php selected( $soort, 'video' ); ?>>Video</option>
		<option value="short" <?php selected( $soort, 'short' ); ?>>Short</option>
	</select></p>
	<?php if ( $id ) : ?>
		<p><a href="<?php echo esc_url( 'short' === $soort ? 'https://www.youtube.com/shorts/' . rawurlencode( $id ) : 'https://www.youtube.com/watch?v=' . rawurlencode( $id ) ); ?>" target="_blank" rel="noopener">Bekijk op YouTube</a></p>
		<?php
	endif;
}

add_action(
	'save_post_' . LP_VIDEO_TYPE,
	static function ( int $post_id ): void {
		if ( ! isset( $_POST['lp_video_nonce'] ) || ! wp_verify_nonce( sanitize_key( $_POST['lp_video_nonce'] ), 'lp_video_save' ) ) {
			return;
		}
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		if ( isset( $_POST['lp_video_id'] ) ) {
			update_post_meta( $post_id, '_youtube_video_id', sanitize_text_field( wp_unslash( $_POST['lp_video_id'] ) ) );
		}
		if ( ! empty( $_POST['lp_video_date'] ) ) {
			$d = date_create_immutable( sanitize_text_field( wp_unslash( $_POST['lp_video_date'] ) ), wp_timezone() );
			if ( $d ) {
				update_post_meta( $post_id, '_youtube_video_publish_timestamp', $d->getTimestamp() );
			}
		}
		if ( isset( $_POST['lp_video_soort'] ) ) {
			update_post_meta( $post_id, '_youtube_video_soort', lp_video_sanitize_soort( sanitize_key( $_POST['lp_video_soort'] ) ) ?: 'video' );
		}
	}
);

add_filter(
	'manage_' . LP_VIDEO_TYPE . '_posts_columns',
	static function ( array $cols ): array {
		$new = array();
		foreach ( $cols as $k => $v ) {
			$new[ $k ] = $v;
			if ( 'title' === $k ) {
				$new['lp_soort'] = 'Soort';
			}
		}
		return $new;
	}
);

add_action(
	'manage_' . LP_VIDEO_TYPE . '_posts_custom_column',
	static function ( string $col, int $post_id ): void {
		if ( 'lp_soort' === $col ) {
			$raw = get_post_meta( $post_id, '_youtube_video_soort', true );
			echo esc_html( 'short' === $raw ? 'Short' : ( 'video' === $raw ? 'Video' : '—' ) );
		}
	},
	10,
	2
);

add_action(
	'restrict_manage_posts',
	static function ( string $type ): void {
		if ( LP_VIDEO_TYPE !== $type ) {
			return;
		}
		$cur = sanitize_key( $_GET['lp_soort'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification
		echo '<select name="lp_soort"><option value="">Video\'s en shorts</option><option value="video"' . selected( $cur, 'video', false ) . '>Alleen video\'s</option><option value="short"' . selected( $cur, 'short', false ) . '>Alleen shorts</option></select>';
	}
);

add_action(
	'pre_get_posts',
	static function ( WP_Query $q ): void {
		if ( ! is_admin() || ! $q->is_main_query() || LP_VIDEO_TYPE !== $q->get( 'post_type' ) ) {
			return;
		}
		$cur = sanitize_key( $_GET['lp_soort'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( 'short' === $cur ) {
			$q->set( 'meta_query', array( array( 'key' => '_youtube_video_soort', 'value' => 'short' ) ) );
		} elseif ( 'video' === $cur ) {
			$q->set( 'meta_query', array( 'relation' => 'OR', array( 'key' => '_youtube_video_soort', 'value' => 'short', 'compare' => '!=' ), array( 'key' => '_youtube_video_soort', 'compare' => 'NOT EXISTS' ) ) );
		}
	}
);

/* =========================================================================
 * Beheer: instellingenpagina onder "Youtube videos"
 * ====================================================================== */

add_action(
	'admin_menu',
	static fn() => add_submenu_page( 'edit.php?post_type=' . LP_VIDEO_TYPE, 'LP Video instellingen', 'Instellingen', 'manage_options', 'lp-video', 'lp_video_admin_page' )
);

function lp_video_count( string $soort ): int {
	global $wpdb;
	$base = "FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_youtube_video_soort' WHERE p.post_type = %s AND p.post_status IN ('publish','draft','pending','future','private')";
	if ( 'short' === $soort ) {
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) $base AND m.meta_value = 'short'", LP_VIDEO_TYPE ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
	if ( 'video' === $soort ) {
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) $base AND m.meta_value = 'video'", LP_VIDEO_TYPE ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) $base AND m.meta_value IS NULL", LP_VIDEO_TYPE ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
}

function lp_video_admin_page(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$s    = lp_video_settings();
	$log  = get_option( 'lp_video_log' );
	$next = wp_next_scheduled( LP_VIDEO_HOOK );
	$key  = lp_video_api_key();
	?>
	<div class="wrap">
		<h1>LP Video</h1>
		<?php if ( isset( $_GET['lp_msg'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification ?>
			<div class="notice notice-success is-dismissible"><p>Opgeslagen<?php echo 'run' === $_GET['lp_msg'] ? ' en opgehaald' : ''; // phpcs:ignore ?>.</p></div>
		<?php endif; ?>
		<p>Nieuwe video's en shorts van het YouTube-kanaal verschijnen automatisch op de site. Elk uur wordt gekeken of er iets nieuws is. Shorts staan apart van gewone video's: <code>[lp_youtube_videos]</code> toont video's, <code>[lp_youtube_shorts]</code> toont shorts. Op de homepage staat <code>[lp_video_home]</code>; wat dat toont kies je hieronder.</p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="lp_video_save">
			<?php wp_nonce_field( 'lp_video_save' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="lp-kanaal">Kanaal</label></th>
					<td>
						<input type="text" id="lp-kanaal" name="kanaal" class="regular-text" value="<?php echo esc_attr( $s['kanaal'] ); ?>">
						<p class="description">@naam, kanaallink of kanaal-ID. <?php echo $s['kanaal_id'] ? 'Kanaal-ID: <code>' . esc_html( $s['kanaal_id'] ) . '</code>' : ''; ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="lp-key">YouTube API-sleutel</label></th>
					<td>
						<input type="password" id="lp-key" name="api_key" class="regular-text" value="" autocomplete="new-password" placeholder="<?php echo $key ? esc_attr( 'Ingesteld (…' . substr( $key, -4 ) . ')' ) : ''; ?>">
						<p class="description">Leeg laten om de huidige te houden. Met een sleutel worden alle video's van het kanaal opgehaald; zonder sleutel alleen de 15 nieuwste via de openbare feed.</p>
					</td>
				</tr>
				<tr>
					<th scope="row">Shorts</th>
					<td><label><input type="checkbox" name="shorts" value="1" <?php checked( ! empty( $s['shorts'] ) ); ?>> Shorts ook ophalen</label></td>
				</tr>
				<tr>
					<th scope="row">Homepage</th>
					<td>
						<label><input type="radio" name="home" value="video" <?php checked( $s['home'], 'video' ); ?>> Toon de 3 nieuwste video's</label><br>
						<label><input type="radio" name="home" value="short" <?php checked( $s['home'], 'short' ); ?>> Toon de 4 nieuwste shorts</label>
						<p class="description">Alle shorts staan op <a href="<?php echo esc_url( lp_video_shorts_url() ); ?>" target="_blank"><?php echo esc_html( wp_parse_url( lp_video_shorts_url(), PHP_URL_PATH ) ); ?></a>.</p>
					</td>
				</tr>
				<tr>
					<th scope="row">Nieuwe video's</th>
					<td>
						<label><input type="radio" name="status" value="publish" <?php checked( $s['status'], 'publish' ); ?>> Meteen publiceren</label><br>
						<label><input type="radio" name="status" value="draft" <?php checked( $s['status'], 'draft' ); ?>> Als concept, ik publiceer zelf</label>
					</td>
				</tr>
			</table>
			<p>
				<?php submit_button( 'Opslaan', 'primary', 'opslaan', false ); ?>
				<?php submit_button( 'Opslaan en nu ophalen', 'secondary', 'ophalen', false ); ?>
				<?php submit_button( 'Hele kanaal doorlopen en indelen', 'secondary', 'alles', false ); ?>
			</p>
		</form>
		<h2>Stand</h2>
		<p>
			<?php echo esc_html( sprintf( "%d video's, %d shorts", lp_video_count( 'video' ), lp_video_count( 'short' ) ) ); ?>
			<?php $none = lp_video_count( '' ); echo $none ? esc_html( sprintf( ', %d nog niet ingedeeld (die tellen voorlopig als video)', $none ) ) : ''; ?>.
		</p>
		<?php if ( is_array( $log ) ) : ?>
			<h2>Laatste ronde</h2>
			<p><?php echo esc_html( wp_date( 'j F Y H:i', (int) $log['time'] ) ); ?></p>
			<ul style="list-style:disc;padding-left:1.5em">
				<?php foreach ( (array) $log['lines'] as $line ) : ?>
					<li><?php echo esc_html( $line ); ?></li>
				<?php endforeach; ?>
			</ul>
		<?php endif; ?>
		<?php if ( $next ) : ?>
			<p>Volgende automatische ronde: <?php echo esc_html( wp_date( 'j F Y H:i', $next ) ); ?>.</p>
		<?php endif; ?>
	</div>
	<?php
}

add_action(
	'admin_post_lp_video_save',
	static function (): void {
		check_admin_referer( 'lp_video_save' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Geen toegang.' );
		}
		$s         = lp_video_settings();
		$kanaal    = sanitize_text_field( wp_unslash( $_POST['kanaal'] ?? '' ) );
		if ( $kanaal !== $s['kanaal'] ) {
			$s['kanaal_id'] = '';
		}
		$s['kanaal'] = $kanaal;
		$s['shorts'] = empty( $_POST['shorts'] ) ? 0 : 1;
		$s['status'] = 'draft' === ( $_POST['status'] ?? '' ) ? 'draft' : 'publish';
		$s['home']   = 'short' === ( $_POST['home'] ?? '' ) ? 'short' : 'video';
		update_option( 'lp_video_settings', $s, false );
		$key = trim( sanitize_text_field( wp_unslash( $_POST['api_key'] ?? '' ) ) );
		if ( '' !== $key ) {
			update_option( 'lp_integrations_youtube_api_key', $key );
		}
		if ( function_exists( 'wpfc_clear_all_cache' ) ) {
			wpfc_clear_all_cache( true ); // Homepage meteen bijwerken.
		}
		$msg = 'ok';
		if ( isset( $_POST['ophalen'] ) || isset( $_POST['alles'] ) ) {
			lp_video_channel_id( true );
			lp_video_run( isset( $_POST['alles'] ) );
			$msg = 'run';
		}
		wp_safe_redirect( admin_url( 'edit.php?post_type=' . LP_VIDEO_TYPE . '&page=lp-video&lp_msg=' . $msg ) );
		exit;
	}
);

add_filter(
	'plugin_action_links_' . plugin_basename( __FILE__ ),
	static function ( array $links ): array {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'edit.php?post_type=' . LP_VIDEO_TYPE . '&page=lp-video' ) ) . '">Instellingen</a>' );
		return $links;
	}
);
