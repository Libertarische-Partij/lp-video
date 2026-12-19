# LP Video

Haalt de video's en shorts van het YouTube-kanaal @LPvideokanaal automatisch op, deelt ze in als video of short en toont ze op de site (posttype *Youtube videos*, shortcodes `[lp_youtube_videos]`, `[lp_youtube_shorts]`, `[lp_youtube_embed]`, `[lp_youtube_date]`, `[lp_video_home]`, `[lp_video_meer]`). Instellingen: *Youtube videos → Instellingen*. De YouTube API-sleutel staat in de database, niet in de code.

Onderdeel van de website [stemlp.nl](https://stemlp.nl) van de Libertaire Partij.

## Installeren

Download `lp-video.zip` bij de [nieuwste release](https://github.com/Libertarische-Partij/lp-video/releases/latest) en upload die in WordPress via **Plugins → Nieuwe toevoegen → Uploaden**.

## Updates

De plugin haalt updates zelf van GitHub (kop `Update URI` in `lp-video.php`, code in `includes/github-updater.php`). Staat er een nieuwe release op GitHub, dan toont WordPress binnen zes uur "update beschikbaar"; via **Dashboard → Updates → Opnieuw controleren** meteen. Bijwerken gaat met één klik, zoals bij elke andere plugin-update.

## Nieuwe versie uitbrengen

1. Pas de code aan en verhoog het versienummer in `lp-video.php` (kop *Version* én de versieconstante).
2. Commit en push naar `main`. Zet in de commitboodschap wat er is veranderd; dat wordt de toelichting bij de release.
3. De workflow *Release* ziet het nieuwe versienummer, maakt `lp-video.zip` en zet die in een GitHub-release (`v` + versie). Daarna biedt WordPress de update aan.

Pushes zonder nieuw versienummer maken geen release.

## Licentie

GPL-2.0-or-later
