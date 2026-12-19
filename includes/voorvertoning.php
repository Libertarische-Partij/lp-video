<?php
/**
 * YouTube-voorvertoning ("facade").
 *
 * In plaats van de YouTube-speler staat er eerst een knop met de miniatuur en een afspeelicoon.
 * Pas na een klik (of Enter/spatie) wordt de speler geladen, via youtube-nocookie en meteen afspelend.
 *
 * Waarom:
 * - Toegankelijkheid: de speler van YouTube bevat zelf ARIA-fouten (aria-level op een link, tabindex="" op
 *   #movie_player) die wij niet kunnen aanpassen. Zolang niemand afspeelt, staat die code niet op de pagina.
 * - Snelheid en privacy: YouTube laadt pas als iemand de video echt wil zien.
 *
 * Geldt voor de speler van LP Video ([lp_youtube_embed]) en voor YouTube-blokken (core/embed) in pagina's en berichten.
 */

defined( 'ABSPATH' ) || exit;

/** YouTube-id uit een adres (watch, youtu.be, shorts, embed). */
function lp_video_id_from_url( string $url ): string {
	if ( preg_match( '~(?:youtube(?:-nocookie)?\.com/(?:watch\?(?:.*&)?v=|embed/|shorts/|live/)|youtu\.be/)([A-Za-z0-9_-]{11})~', $url, $m ) ) {
		return $m[1];
	}
	return '';
}

/**
 * HTML van de voorvertoning.
 *
 * @param string $vid        YouTube-id.
 * @param string $title      Titel van de video (voor de knop en de iframe).
 * @param bool   $short      Staande short (9:16).
 * @param string $image_html Eigen miniatuur (bijv. de uitgelichte afbeelding); leeg = miniatuur van YouTube.
 */
function lp_video_facade( string $vid, string $title, bool $short = false, string $image_html = '' ): string {
	lp_video_enqueue();
	wp_enqueue_script( 'lp-video-voorvertoning' );
	$title = '' !== trim( $title ) ? trim( $title ) : 'YouTube-video';
	if ( '' === $image_html ) {
		$image_html = '<img src="' . esc_url( 'https://i.ytimg.com/vi/' . rawurlencode( $vid ) . '/hqdefault.jpg' ) . '" alt="" loading="lazy" decoding="async">';
	}
	return '<div class="lp-embed lp-embed--facade' . ( $short ? ' lp-embed--short' : '' ) . '" data-lp-yt="' . esc_attr( $vid ) . '" data-lp-yt-title="' . esc_attr( $title ) . '">'
		. '<button type="button" class="lp-embed__play" aria-label="' . esc_attr( 'Video afspelen: ' . $title ) . '">'
		. $image_html
		. '<span class="lp-play" aria-hidden="true"></span>'
		. '</button>'
		. '<noscript><a class="lp-embed__fallback" href="' . esc_url( 'https://www.youtube.com/watch?v=' . rawurlencode( $vid ) ) . '">' . esc_html( 'Bekijk "' . $title . '" op YouTube' ) . '</a></noscript>'
		. '</div>';
}

add_action(
	'init',
	static function (): void {
		wp_register_script( 'lp-video-voorvertoning', false, array(), LP_VIDEO_VERSION, array( 'in_footer' => true ) );
		wp_add_inline_script(
			'lp-video-voorvertoning',
			<<<'JS'
document.addEventListener('click', function (e) {
	var btn = e.target.closest && e.target.closest('.lp-embed--facade .lp-embed__play');
	if (!btn) { return; }
	var box = btn.closest('.lp-embed--facade');
	var id = box.getAttribute('data-lp-yt');
	if (!/^[A-Za-z0-9_-]{11}$/.test(id)) { return; }
	var f = document.createElement('iframe');
	var short = box.classList.contains('lp-embed--short');
	f.width = short ? 720 : 1280;
	f.height = short ? 1280 : 720;
	f.src = 'https://www.youtube-nocookie.com/embed/' + id + '?autoplay=1&playsinline=1&rel=0';
	f.title = box.getAttribute('data-lp-yt-title') || 'YouTube-video';
	f.allow = 'accelerometer; autoplay; encrypted-media; gyroscope; picture-in-picture; fullscreen';
	f.allowFullscreen = true;
	box.classList.remove('lp-embed--facade');
	box.replaceChildren(f);
	f.focus();
});
JS
		);
	},
	16
);

/* YouTube-blokken in pagina's en berichten: de iframe vervangen door de voorvertoning (bijschrift blijft staan). */
add_filter(
	'render_block_core/embed',
	static function ( string $html, array $block ): string {
		if ( is_admin() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || is_feed() ) {
			return $html;
		}
		$attrs = $block['attrs'] ?? array();
		if ( 'youtube' !== ( $attrs['providerNameSlug'] ?? '' ) ) {
			return $html;
		}
		$vid = lp_video_id_from_url( (string) ( $attrs['url'] ?? '' ) );
		if ( '' === $vid || ! preg_match( '~<iframe\b[^>]*>.*?</iframe>~is', $html, $m ) ) {
			return $html;
		}
		$title = preg_match( '~\stitle=(["\'])(.*?)\1~is', $m[0], $t ) ? html_entity_decode( $t[2], ENT_QUOTES ) : '';
		$short = str_contains( (string) ( $attrs['url'] ?? '' ), '/shorts/' );
		return str_replace( $m[0], lp_video_facade( $vid, $title, $short ), $html );
	},
	10,
	2
);
