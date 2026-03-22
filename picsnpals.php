<?php
/**
 * Plugin Name: PicsNPals
 * Description: Scanner hjemmesidens frontend og finder alle billeder der faktisk bruges – i HTML, CSS og JavaScript. Viser præcist hvilke sider hvert billede optræder på og understøtter bulk-sletning af ubrugte billeder.
 * Version:     4.6.0
 * Author:      Onkel Simse og Markus
 * License:     GPL2
 * Text Domain: picsnpals
 */

if ( ! defined( 'ABSPATH' ) ) exit;

define( 'PNP_VERSION',   '4.6.0' );
define( 'PNP_URL',       plugin_dir_url( __FILE__ ) );
define( 'PNP_CACHE_KEY', 'picsnpals_v4_cache' );
define( 'PNP_CACHE_TTL', HOUR_IN_SECONDS * 4 );

/* ═══════════════════════════════════════════════════════════
   SCANNER
═══════════════════════════════════════════════════════════ */

class PNP_Scanner {

    /** @var string */
    private $uploads_url;
    /** @var string */
    private $wp_content_url;
    /** @var string */
    private $site_url;

    /** @var array Delt asset-cache på tværs af alle scanner-instanser */
    private static $asset_cache = array();

    /** @var array Filnavn → attachment ID */
    private static $fn_index = array();
    /** @var bool */
    private static $fn_indexed = false;

    public function __construct() {
        $upload               = wp_upload_dir();
        $this->uploads_url    = trailingslashit( $upload['baseurl'] );
        $this->wp_content_url = trailingslashit( WP_CONTENT_URL );
        $this->site_url       = trailingslashit( get_site_url() );
    }

    /* ─────────────────────────────────────────────────────────
       Hent sideliste
    ───────────────────────────────────────────────────────── */
    public function get_pages() {
        $types = get_post_types( array( 'public' => true ), 'names' );
        unset( $types['attachment'] );

        $ids = get_posts( array(
            'post_type'   => array_values( $types ),
            'post_status' => 'publish',
            'numberposts' => -1,
            'fields'      => 'ids',
            'orderby'     => 'menu_order',
            'order'       => 'ASC',
        ) );

        $pages = array();
        foreach ( $ids as $id ) {
            $url = get_permalink( $id );
            if ( ! $url ) continue;
            $t = get_the_title( $id );
            $pages[] = array(
                'id'    => $id,
                'title' => $t ? $t : "(Post #$id)",
                'type'  => get_post_type( $id ),
                'url'   => $url,
            );
        }
        return $pages;
    }

    /* ─────────────────────────────────────────────────────────
       Hent renderet HTML fra URL
    ───────────────────────────────────────────────────────── */
    public function fetch( $url ) {
        $res = wp_remote_get( $url, array(
            'timeout'    => 20,
            'user-agent' => 'PicsNPals/4.3 (+WordPress)',
            'sslverify'  => false,
            'headers'    => array(
                'Accept-Encoding' => 'identity',
                'Cookie'          => $this->auth_cookie_header(),
            ),
        ) );
        if ( is_wp_error( $res ) ) return false;
        $code = wp_remote_retrieve_response_code( $res );
        // Følg én eventuel redirect (adgangskodebeskyttede sider sender 302)
        if ( in_array( $code, array( 301, 302, 303, 307, 308 ), true ) ) {
            $location = wp_remote_retrieve_header( $res, 'location' );
            if ( $location ) {
                $res2 = wp_remote_get( $location, array(
                    'timeout'    => 20,
                    'user-agent' => 'PicsNPals/4.3 (+WordPress)',
                    'sslverify'  => false,
                    'headers'    => array(
                        'Accept-Encoding' => 'identity',
                        'Cookie'          => $this->auth_cookie_header(),
                    ),
                ) );
                if ( ! is_wp_error( $res2 ) && wp_remote_retrieve_response_code( $res2 ) === 200 ) {
                    return wp_remote_retrieve_body( $res2 );
                }
            }
            return false;
        }
        if ( $code !== 200 ) return false;
        return wp_remote_retrieve_body( $res );
    }

    /* ─────────────────────────────────────────────────────────
       Byg Cookie-header med WordPress auth-cookies +
       wp-postpass cookie genereret fra gemt adgangskode
    ───────────────────────────────────────────────────────── */
    private function auth_cookie_header() {
        $cookies = array();

        // WordPress login-cookies
        foreach ( $_COOKIE as $name => $value ) {
            if ( strpos( $name, 'wordpress_' ) === 0 ||
                 strpos( $name, 'wp-settings' ) === 0 ||
                 strpos( $name, 'PHPSESSID' )   === 0 ||
                 strpos( $name, 'wp-postpass_' ) === 0 ) {
                $cookies[] = rawurlencode( $name ) . '=' . rawurlencode( $value );
            }
        }

        // Generer wp-postpass cookie fra gemt adgangskode (hvis sat)
        $saved_password = get_option( 'pnp_post_password', '' );
        if ( $saved_password ) {
            $cookie_name  = 'wp-postpass_' . COOKIEHASH;
            // Tjek om vi allerede har den fra $_COOKIE
            $already_have = false;
            foreach ( $cookies as $c ) {
                if ( strpos( $c, rawurlencode( $cookie_name ) . '=' ) === 0 ) {
                    $already_have = true;
                    break;
                }
            }
            if ( ! $already_have ) {
                // WordPress bruger phpass til at hashe post-passwords i cookien
                require_once ABSPATH . WPINC . '/class-phpass.php';
                $hasher       = new PasswordHash( 8, true );
                $cookie_value = $hasher->HashPassword( wp_unslash( $saved_password ) );
                $cookies[]    = rawurlencode( $cookie_name ) . '=' . rawurlencode( $cookie_value );
            }
        }

        return implode( '; ', $cookies );
    }

    /* ─────────────────────────────────────────────────────────
       Hent ekstern asset (cachet)
    ───────────────────────────────────────────────────────── */
    private function fetch_asset( $url ) {
        if ( array_key_exists( $url, self::$asset_cache ) ) {
            return self::$asset_cache[ $url ];
        }
        $res  = wp_remote_get( $url, array( 'timeout' => 10, 'sslverify' => false ) );
        $body = ( ! is_wp_error( $res ) && wp_remote_retrieve_response_code( $res ) === 200 )
            ? wp_remote_retrieve_body( $res ) : false;
        self::$asset_cache[ $url ] = $body;
        return $body;
    }

    /* ─────────────────────────────────────────────────────────
       Udtræk url() referencer fra CSS
    ───────────────────────────────────────────────────────── */
    private function css_urls( $css ) {
        preg_match_all( '/url\(\s*["\']?([^"\')\s]+)["\']?\s*\)/i', $css, $m );
        return $m[1];
    }

    /* ─────────────────────────────────────────────────────────
       Udtræk billedstier fra JavaScript
    ───────────────────────────────────────────────────────── */
    private function js_urls( $js ) {
        $q = preg_quote( $this->wp_content_url, '/' );
        preg_match_all(
            '/["\`](' . $q . '[^"\'`<>\s\\\\]*\.(?:jpe?g|png|gif|webp|avif|svg|bmp|ico)[^"\'`<>\s\\\\]*)["\`]/i',
            $js, $m
        );
        return $m[1];
    }

    /* ─────────────────────────────────────────────────────────
       Gør URL absolut
       $context_url bruges til at resolve relative stier fra CSS-filer
    ───────────────────────────────────────────────────────── */
    private function abs_url( $url, $page_url, $context_url = '' ) {
        $url = trim( $url );
        if ( ! $url ) return false;
        if ( strpos( $url, 'data:' ) === 0 ) return false;
        if ( preg_match( '#^https?://#', $url ) ) return $url;
        if ( strpos( $url, '//' ) === 0 ) return 'https:' . $url;
        if ( strpos( $url, '/' ) === 0 ) {
            $p = parse_url( $this->site_url );
            return $p['scheme'] . '://' . $p['host'] . $url;
        }
        $base = $context_url ? $context_url : $page_url;
        return rtrim( dirname( $base ), '/' ) . '/' . $url;
    }

    /* ─────────────────────────────────────────────────────────
       Byg filnavn-index én gang (alle attachments)
    ───────────────────────────────────────────────────────── */
    private function build_fn_index() {
        if ( self::$fn_indexed ) return;
        global $wpdb;
        $rows = $wpdb->get_results(
            "SELECT p.ID, pm.meta_value AS file
             FROM {$wpdb->posts} p
             INNER JOIN {$wpdb->postmeta} pm
               ON pm.post_id = p.ID AND pm.meta_key = '_wp_attached_file'
             WHERE p.post_type = 'attachment'
               AND p.post_status = 'inherit'"
        );
        foreach ( $rows as $r ) {
            if ( ! $r->file ) continue;
            $fn = strtolower( basename( $r->file ) );
            self::$fn_index[ $fn ] = (int) $r->ID;
            $base = preg_replace( '/-\d+x\d+(\.[a-z]{2,5})$/i', '$1', $fn );
            if ( $base !== $fn ) self::$fn_index[ $base ] = (int) $r->ID;
        }
        self::$fn_indexed = true;
    }

    /* ─────────────────────────────────────────────────────────
       URL → Attachment ID (4 fallback-lag)
    ───────────────────────────────────────────────────────── */
    public function url_to_id( $url ) {
        $clean = preg_replace( '/[?#].*$/', '', trim( $url ) );
        if ( ! $clean ) return 0;

        // 1. WordPress native
        $id = (int) attachment_url_to_postid( $clean );
        if ( $id ) return $id;

        // 2. http ↔ https swap
        if ( strpos( $clean, 'https://' ) === 0 ) {
            $id = (int) attachment_url_to_postid( 'http://' . substr( $clean, 8 ) );
        } else {
            $id = (int) attachment_url_to_postid( 'https://' . substr( $clean, 7 ) );
        }
        if ( $id ) return $id;

        // 3. Uden resize-suffix (-800x600.jpg → .jpg)
        $no_size = preg_replace( '/-\d+x\d+(\.[a-zA-Z]{2,5})$/i', '$1', $clean );
        if ( $no_size !== $clean ) {
            $id = (int) attachment_url_to_postid( $no_size );
            if ( $id ) return $id;
        }

        // 4. Filnavn-index (fanger CDN, port-varianter m.m.)
        $this->build_fn_index();
        $fn = strtolower( basename( $clean ) );
        if ( isset( self::$fn_index[ $fn ] ) ) return self::$fn_index[ $fn ];
        $fn_base = preg_replace( '/-\d+x\d+(\.[a-z]{2,5})$/i', '$1', $fn );
        if ( $fn_base !== $fn && isset( self::$fn_index[ $fn_base ] ) ) {
            return self::$fn_index[ $fn_base ];
        }

        return 0;
    }

    /* ─────────────────────────────────────────────────────────
       Scan Elementor CSS-filer for billedstier
    ───────────────────────────────────────────────────────── */
    private function scan_elementor_css( $page_url, &$raw ) {
        $upload  = wp_upload_dir();
        $post_id = url_to_postid( $page_url );

        // Side-specifik CSS
        if ( $post_id ) {
            $path = $upload['basedir'] . '/elementor/css/post-' . $post_id . '.css';
            $curl = $upload['baseurl'] . '/elementor/css/post-' . $post_id . '.css';
            $css  = file_exists( $path ) ? file_get_contents( $path ) : $this->fetch_asset( $curl );
            if ( $css ) {
                foreach ( $this->css_urls( $css ) as $u ) {
                    $a = $this->abs_url( $u, $page_url, $curl );
                    if ( $a ) $raw[] = $a;
                }
            }
        }

        // Global CSS (cachet)
        $ckey = '__elglobal__';
        if ( ! isset( self::$asset_cache[ $ckey ] ) ) {
            $gpath = $upload['basedir'] . '/elementor/css/global.css';
            $gurl  = $upload['baseurl'] . '/elementor/css/global.css';
            if ( file_exists( $gpath ) ) {
                self::$asset_cache[ $ckey ] = array( 'css' => file_get_contents( $gpath ), 'url' => $gurl );
            } else {
                $gc = $this->fetch_asset( $gurl );
                self::$asset_cache[ $ckey ] = $gc ? array( 'css' => $gc, 'url' => $gurl ) : false;
            }
        }
        $g = self::$asset_cache[ $ckey ];
        if ( $g ) {
            foreach ( $this->css_urls( $g['css'] ) as $u ) {
                $a = $this->abs_url( $u, $page_url, $g['url'] );
                if ( $a ) $raw[] = $a;
            }
        }
    }

    /* ─────────────────────────────────────────────────────────
       Scan Elementor widget-data i DB for SVG-ikoner
       Elementor gemmer SVG-ikoner som attachment IDs i JSON:
         - icon_list widget:  items[].selected_icon.value.id
         - icon_box widget:   selected_icon.value.id
         - heading/button:    selected_icon.value.id
         - custom_svg:        svg.value.id
         - alle widgets med  "library":"svg" i icon-felter
       Vi parser _elementor_data JSON direkte fra DB for den
       aktuelle side og henter URL'er fra attachment ID'erne.
    ───────────────────────────────────────────────────────── */
    private function scan_elementor_svg_db( $page_url, &$raw ) {
        $post_id = url_to_postid( $page_url );
        if ( ! $post_id ) return;

        // Hent også Elementor global templates der bruges på siden
        $post_ids = array( $post_id );

        // Find globale Elementor templates knyttet til siden
        global $wpdb;
        $template_ids = $wpdb->get_col( $wpdb->prepare(
            "SELECT DISTINCT p.ID
             FROM {$wpdb->posts} p
             WHERE p.post_type IN ('elementor_library','e-floating-bars','e-landing-page')
               AND p.post_status = 'publish'",
        ) );
        if ( $template_ids ) {
            $post_ids = array_merge( $post_ids, array_map( 'intval', $template_ids ) );
        }

        foreach ( $post_ids as $pid ) {
            $data = get_post_meta( $pid, '_elementor_data', true );
            if ( ! $data ) continue;

            // Decode JSON (kan være stor - brug associative array)
            $decoded = json_decode( $data, true );
            if ( ! is_array( $decoded ) ) continue;

            // Rekursiv gennemgang af hele widget-træet
            $this->walk_elementor_tree( $decoded, $raw );
        }
    }

    /* ─────────────────────────────────────────────────────────
       Rekursiv walker af Elementor JSON-struktur
    ───────────────────────────────────────────────────────── */
    private function walk_elementor_tree( $nodes, &$raw ) {
        if ( ! is_array( $nodes ) ) return;

        foreach ( $nodes as $node ) {
            if ( ! is_array( $node ) ) continue;

            // Tjek settings for SVG-referencer
            if ( isset( $node['settings'] ) && is_array( $node['settings'] ) ) {
                $this->extract_svg_from_settings( $node['settings'], $raw );
            }

            // Rekursivt ned i children og elements
            if ( isset( $node['elements'] ) && is_array( $node['elements'] ) ) {
                $this->walk_elementor_tree( $node['elements'], $raw );
            }
        }
    }

    /* ─────────────────────────────────────────────────────────
       Udtræk SVG attachment URLs fra et Elementor settings-array
    ───────────────────────────────────────────────────────── */
    private function extract_svg_from_settings( $settings, &$raw ) {
        // Gennemgå alle settings-felter rekursivt
        array_walk_recursive( $settings, function( $value, $key ) use ( &$raw ) {
            // Numeriske ID'er i felter der hedder "id" — potentielt attachment
            if ( $key === 'id' && is_numeric( $value ) && $value > 0 ) {
                $att_id = (int) $value;
                $mime   = get_post_mime_type( $att_id );
                // Kun SVG attachments
                if ( $mime && strpos( $mime, 'svg' ) !== false ) {
                    $url = wp_get_attachment_url( $att_id );
                    if ( $url ) $raw[] = $url;
                }
            }

            // URL-strenge der peger på SVG-filer
            if ( is_string( $value ) && strpos( $value, '.svg' ) !== false &&
                 strpos( $value, $this->wp_content_url ) !== false ) {
                $raw[] = $value;
            }
        } );

        // Specifikke Elementor icon-strukturer:
        // { "library": "svg", "value": { "id": 123, "url": "..." } }
        $this->find_elementor_icon_fields( $settings, $raw );
    }

    /* ─────────────────────────────────────────────────────────
       Find Elementor icon-felter med library=svg
    ───────────────────────────────────────────────────────── */
    private function find_elementor_icon_fields( $data, &$raw ) {
        if ( ! is_array( $data ) ) return;

        foreach ( $data as $key => $value ) {
            if ( ! is_array( $value ) ) continue;

            // Elementor icon-felt: { library: "svg", value: { id: X, url: "..." } }
            if ( isset( $value['library'] ) && $value['library'] === 'svg' &&
                 isset( $value['value'] ) && is_array( $value['value'] ) ) {
                $v = $value['value'];
                if ( isset( $v['url'] ) && $v['url'] ) $raw[] = $v['url'];
                if ( isset( $v['id'] )  && $v['id'] )  {
                    $url = wp_get_attachment_url( (int) $v['id'] );
                    if ( $url ) $raw[] = $url;
                }
            }

            // Icon list items array
            if ( $key === 'icon_list' && is_array( $value ) ) {
                foreach ( $value as $item ) {
                    if ( isset( $item['selected_icon'] ) ) {
                        $this->find_elementor_icon_fields( array( $item['selected_icon'] ), $raw );
                    }
                }
            }

            // Rekursivt ned
            $this->find_elementor_icon_fields( $value, $raw );
        }
    }

    /* ═══════════════════════════════════════════════════════════
       HOVED-PARSER — finder alle billedstier i en side
    ═══════════════════════════════════════════════════════════ */
    public function extract( $html, $page_url ) {
        if ( ! $html ) return array();

        $raw = array();

        // ── A) <noscript> blokke (lazy-load fallbacks)
        preg_match_all( '/<noscript[^>]*>(.*?)<\/noscript>/si', $html, $ns );
        foreach ( $ns[1] as $block ) {
            preg_match_all( '/\bsrc=["\']([^"\']+)["\']/', $block, $m );
            $raw = array_merge( $raw, $m[1] );
            preg_match_all( '/\bsrcset=["\']([^"\']+)["\']/', $block, $m );
            foreach ( $m[1] as $ss ) {
                foreach ( explode( ',', $ss ) as $part ) {
                    $p = preg_split( '/\s+/', trim( $part ) );
                    if ( ! empty( $p[0] ) ) $raw[] = $p[0];
                }
            }
        }

        // ── B) JSON i data-attributter (Elementor, Sliders, WPBakery m.fl.)
        preg_match_all( '/\bdata-[a-z_-]+=["\'](\{[^"\']{10,}\}|\[[^\'"]{10,}\])["\']/', $html, $ja );
        foreach ( $ja[1] as $json_str ) {
            preg_match_all( '/"url"\s*:\s*"([^"]+)"/', $json_str, $jm );
            $raw = array_merge( $raw, $jm[1] );
            preg_match_all( '/"id"\s*:\s*(\d+)/', $json_str, $jm );
            foreach ( $jm[1] as $att_id ) {
                $u = wp_get_attachment_url( (int) $att_id );
                if ( $u ) $raw[] = $u;
            }
        }

        // ── C) DOMDocument / XPath
        $dom = new DOMDocument();
        libxml_use_internal_errors( true );
        $dom->loadHTML( '<?xml encoding="UTF-8">' . $html, LIBXML_NOWARNING | LIBXML_NOERROR );
        libxml_clear_errors();
        $xp = new DOMXPath( $dom );

        $img_attrs = array(
            'src', 'srcset', 'data-src', 'data-lazy-src', 'data-lazy', 'data-original',
            'data-bg', 'data-background', 'data-background-image', 'data-lazy-background',
            'data-image', 'data-img', 'data-url', 'data-full-url',
            'data-large-file', 'data-medium-file', 'data-thumb',
            'data-poster', 'data-retina', 'data-hi-res',
            'data-full', 'data-normal', 'data-small', 'data-noscript', 'data-no-lazy',
            'data-bgset', 'data-flickity-lazyload', 'data-zoom-image',
            'data-large-img-src', 'data-srcset',
            'data-vc-parallax-image', 'data-thumbnail', 'data-slideshow-image',
        );
        $attrs_map = array_flip( $img_attrs );

        foreach ( $xp->query( '//*' ) as $el ) {
            $tag = strtolower( $el->nodeName );

            foreach ( $img_attrs as $a ) {
                $v = $el->getAttribute( $a );
                if ( ! $v ) continue;
                if ( $a === 'srcset' || $a === 'data-srcset' ) {
                    foreach ( explode( ',', $v ) as $part ) {
                        $p = preg_split( '/\s+/', trim( $part ) );
                        if ( ! empty( $p[0] ) ) $raw[] = $p[0];
                    }
                } else {
                    $raw[] = $v;
                }
            }

            if ( $tag === 'a' ) {
                $h = $el->getAttribute( 'href' );
                if ( $h && preg_match( '/\.(jpe?g|png|gif|webp|avif|svg|bmp|ico)(\?|$)/i', $h ) ) $raw[] = $h;
            }
            if ( $tag === 'video' )  { $v = $el->getAttribute( 'poster' ); if ( $v ) $raw[] = $v; }
            if ( $tag === 'object' ) { $v = $el->getAttribute( 'data' );   if ( $v ) $raw[] = $v; }
            if ( $tag === 'embed' )  { $v = $el->getAttribute( 'src' );    if ( $v ) $raw[] = $v; }
            if ( $tag === 'use' ) {
                foreach ( array( 'href', 'xlink:href' ) as $a ) {
                    $v = $el->getAttribute( $a );
                    if ( $v && strpos( $v, '.svg' ) !== false && $v[0] !== '#' )
                        $raw[] = preg_replace( '/#.*$/', '', $v );
                }
            }
            if ( $tag === 'image' ) {
                foreach ( array( 'href', 'xlink:href', 'src' ) as $a ) {
                    $v = $el->getAttribute( $a );
                    if ( $v && $v[0] !== '#' ) $raw[] = $v;
                }
            }

            $st = $el->getAttribute( 'style' );
            if ( $st && strpos( $st, 'url(' ) !== false ) {
                $raw = array_merge( $raw, $this->css_urls( $st ) );
            }

            if ( $el->hasAttributes() ) {
                foreach ( $el->attributes as $an ) {
                    if ( strpos( $an->nodeName, 'data-' ) === 0 && ! isset( $attrs_map[ $an->nodeName ] ) ) {
                        $v = $an->nodeValue;
                        if ( $v && ( strpos( $v, '/uploads/' ) !== false ||
                             preg_match( '/\.(jpe?g|png|gif|webp|avif|svg)(\?|$)/i', $v ) ) ) {
                            $raw[] = $v;
                        }
                    }
                }
            }
        }

        // ── D) Inline <style>
        foreach ( $xp->query( '//style' ) as $s ) {
            $raw = array_merge( $raw, $this->css_urls( $s->textContent ) );
        }

        // ── E) Inline <script>
        foreach ( $xp->query( '//script[not(@src)]' ) as $s ) {
            $raw = array_merge( $raw, $this->js_urls( $s->textContent ) );
        }

        // ── F) Eksterne CSS-filer (med korrekt relative sti-resolution)
        $css_hrefs = array();
        foreach ( $xp->query( '//link[@rel="stylesheet"][@href]' ) as $l ) {
            $css_hrefs[] = $l->getAttribute( 'href' );
        }
        foreach ( array_unique( $css_hrefs ) as $href ) {
            $css_abs = $this->abs_url( $href, $page_url );
            if ( $css_abs && strpos( $css_abs, $this->site_url ) === 0 ) {
                $c = $this->fetch_asset( $css_abs );
                if ( $c ) {
                    foreach ( $this->css_urls( $c ) as $ru ) {
                        $resolved = $this->abs_url( $ru, $page_url, $css_abs );
                        if ( $resolved ) $raw[] = $resolved;
                    }
                }
            }
        }

        // ── G) Elementor CSS fra disk
        $this->scan_elementor_css( $page_url, $raw );

        // ── G2) Elementor SVG-ikoner fra database
        //    Ikonliste, ikonboks m.fl. injecter SVG inline via JS —
        //    de vises aldrig i statisk HTML, så vi scanner DB direkte.
        $this->scan_elementor_svg_db( $page_url, $raw );

        // ── H) Eksterne JS-filer
        $js_srcs = array();
        foreach ( $xp->query( '//script[@src]' ) as $s ) {
            $js_srcs[] = $s->getAttribute( 'src' );
        }
        foreach ( array_unique( $js_srcs ) as $src ) {
            $a = $this->abs_url( $src, $page_url );
            if ( $a && strpos( $a, $this->site_url ) === 0 ) {
                $c = $this->fetch_asset( $a );
                if ( $c ) $raw = array_merge( $raw, $this->js_urls( $c ) );
            }
        }

        // ── I) SVG sprite-filer
        $svg_checked = array();
        foreach ( $raw as $u ) {
            if ( $u && preg_match( '/\.svg(\?|$)/i', trim( $u ) ) ) $svg_checked[] = $u;
        }
        foreach ( array_unique( $svg_checked ) as $svg_url ) {
            $a = $this->abs_url( trim( $svg_url ), $page_url );
            if ( ! $a || strpos( $a, $this->site_url ) !== 0 ) continue;
            $svg = $this->fetch_asset( preg_replace( '/[?#].*$/', '', $a ) );
            if ( ! $svg ) continue;
            $sd = new DOMDocument();
            libxml_use_internal_errors( true );
            $sd->loadXML( $svg );
            libxml_clear_errors();
            $sx = new DOMXPath( $sd );
            foreach ( $sx->query( '//*[local-name()="image"]' ) as $img ) {
                foreach ( array( 'href', 'xlink:href', 'src' ) as $a2 ) {
                    $v = $img->getAttribute( $a2 );
                    if ( $v && $v[0] !== '#' ) $raw[] = $v;
                }
            }
            foreach ( $sx->query( '//*[local-name()="style"]' ) as $s ) {
                $raw = array_merge( $raw, $this->css_urls( $s->textContent ) );
            }
        }

        // ── Normaliser: kun billedfiler under /wp-content/ på dette site
        $found = array();
        foreach ( array_unique( $raw ) as $url ) {
            if ( ! $url || strlen( $url ) < 6 ) continue;
            if ( strpos( $url, 'data:' ) === 0 ) continue;

            $a = preg_match( '#^https?://#', $url ) ? $url : $this->abs_url( $url, $page_url );
            if ( ! $a ) continue;
            $a = preg_replace( '/[?#].*$/', '', $a );

            if ( strpos( $a, $this->wp_content_url ) === 0 &&
                 preg_match( '/\.(jpe?g|png|gif|webp|avif|svg|bmp|ico|tiff?)$/i', $a ) ) {
                $found[] = $a;
            }
        }
        return array_unique( $found );
    }
}

/* ═══════════════════════════════════════════════════════════
   ADMIN MENU + ASSETS
═══════════════════════════════════════════════════════════ */

add_action( 'admin_menu', function() {
    add_media_page( 'PicsNPals', 'PicsNPals', 'upload_files', 'picsnpals', 'pnp_page' );
} );

add_action( 'admin_enqueue_scripts', function( $hook ) {
    if ( $hook !== 'media_page_picsnpals' ) return;
    wp_enqueue_style(  'pnp', PNP_URL . 'assets/style.css',  array(), PNP_VERSION );
    wp_enqueue_script( 'pnp', PNP_URL . 'assets/script.js', array( 'jquery' ), PNP_VERSION, true );
    wp_localize_script( 'pnp', 'PNP', array(
        'ajax'  => admin_url( 'admin-ajax.php' ),
        'nonce' => wp_create_nonce( 'pnp' ),
    ) );
} );

/* ═══════════════════════════════════════════════════════════
   ADMIN SIDE
═══════════════════════════════════════════════════════════ */

function pnp_page() {
    $cache    = get_transient( PNP_CACHE_KEY );
    $has_data = is_array( $cache );

    $all_ids = get_posts( array(
        'post_type'      => 'attachment',
        'post_mime_type' => array( 'image', 'image/svg+xml' ),
        'post_status'    => 'inherit',
        'numberposts'    => -1,
        'fields'         => 'ids',
    ) );

    $usage   = ( $has_data && isset( $cache['usage'] ) )   ? $cache['usage']   : array();
    $unknown = ( $has_data && isset( $cache['unknown'] ) ) ? $cache['unknown'] : array();
    $ts      = ( $has_data && isset( $cache['ts'] ) )      ? $cache['ts']      : 0;
    $scanned = ( $has_data && isset( $cache['scanned'] ) ) ? $cache['scanned'] : 0;

    $used_ids   = array_map( 'intval', array_keys( $usage ) );
    $unused_ids = array_values( array_diff( $all_ids, $used_ids ) );

    $filter = sanitize_text_field( isset( $_GET['pnp_filter'] ) ? $_GET['pnp_filter'] : 'all' );
    $search = sanitize_text_field( isset( $_GET['pnp_search'] ) ? $_GET['pnp_search'] : '' );

    if ( $filter === 'used' ) {
        $display = $used_ids;
    } elseif ( $filter === 'unused' ) {
        $display = $unused_ids;
    } else {
        $display = $all_ids;
    }

    if ( $search ) {
        $display = array_values( array_filter( $display, function( $id ) use ( $search ) {
            $t = get_the_title( $id );
            $f = get_attached_file( $id );
            return ( $t && stripos( $t, $search ) !== false ) ||
                   ( $f && stripos( basename( $f ), $search ) !== false );
        } ) );
    }

    $base_url = admin_url( 'upload.php?page=picsnpals' );
    $saved_pw = get_option( 'pnp_post_password', '' );
    ?>
    <div class="wrap pnp-wrap">

    <div class="pnp-header">
        <div class="pnp-brand">
            <svg class="pnp-brand__icon" viewBox="0 0 36 36" fill="none" xmlns="http://www.w3.org/2000/svg">
                <rect width="36" height="36" rx="10" fill="#6366f1"/>
                <path d="M8 26l7-9 5 6 4-4 4 7H8z" fill="white" opacity=".9"/>
                <circle cx="24" cy="13" r="3" fill="white" opacity=".9"/>
                <rect x="5" y="8" width="26" height="20" rx="3" stroke="white" stroke-width="1.5" fill="none"/>
            </svg>
            <div>
                <h1 class="pnp-brand__name">PicsNPals</h1>
                <p class="pnp-brand__sub">Frontend-scanner &middot; Finder alle billeder der faktisk vises i browseren</p>
            </div>
        </div>
        <?php if ( $has_data ) : ?>
        <div class="pnp-last-scan">
            <span class="pnp-last-scan__icon">&#128336;</span>
            <div>
                <div class="pnp-last-scan__time"><?php echo esc_html( human_time_diff( $ts ) ); ?> siden</div>
                <div class="pnp-last-scan__detail"><?php echo (int) $scanned; ?> sider scannet</div>
            </div>
        </div>
        <?php endif; ?>
        <button id="pnp-scan-btn" class="pnp-btn pnp-btn--primary pnp-btn--lg">
            <svg viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M8 4a4 4 0 100 8 4 4 0 000-8zM2 8a6 6 0 1110.89 3.476l4.817 4.817a1 1 0 01-1.414 1.414l-4.816-4.816A6 6 0 012 8z" clip-rule="evenodd"/></svg>
            <?php echo $has_data ? 'Scan igen' : 'Start scanning'; ?>
        </button>
    </div>

    <!-- ADGANGSKODE-BAR -->
    <div class="pnp-pwbar">
        <svg class="pnp-pwbar__icon" viewBox="0 0 20 20" fill="currentColor">
            <path fill-rule="evenodd" d="M5 9V7a5 5 0 0110 0v2a2 2 0 012 2v5a2 2 0 01-2 2H5a2 2 0 01-2-2v-5a2 2 0 012-2zm8-2v2H7V7a3 3 0 016 0z" clip-rule="evenodd"/>
        </svg>
        <span class="pnp-pwbar__label">Adgangskode til beskyttede sider:</span>
        <input type="password" id="pnp-pw-input" class="pnp-pwbar__input"
               value="<?php echo esc_attr( $saved_pw ); ?>"
               placeholder="Ingen adgangskode gemt&hellip;">
        <button id="pnp-pw-save" class="pnp-btn pnp-btn--sm">Gem</button>
        <span class="pnp-pwbar__status" id="pnp-pw-status">
            <?php if ( $saved_pw ) : ?>
            <span class="pnp-pwbar__ok">&#10003; Gemt &mdash; bruges automatisk ved scanning</span>
            <?php endif; ?>
        </span>
    </div>

    <div id="pnp-scan-overlay" class="pnp-overlay" style="display:none">
        <div class="pnp-scan-modal">
            <div class="pnp-scan-modal__header">
                <div class="pnp-scan-modal__title">
                    <span class="pnp-spinner"></span>
                    Scanner hjemmesiden&hellip;
                </div>
                <div class="pnp-scan-modal__stats">
                    <span id="pnp-stat-scanned">0</span> / <span id="pnp-stat-total">-</span> sider
                    &nbsp;&middot;&nbsp;
                    <span id="pnp-stat-found">0</span> billeder fundet
                </div>
            </div>
            <div class="pnp-progress-track"><div class="pnp-progress-bar" id="pnp-bar"></div></div>
            <div class="pnp-timeline" id="pnp-timeline"></div>
        </div>
    </div>

    <?php if ( ! $has_data ) : ?>

    <div class="pnp-empty">
        <div class="pnp-empty__illustration">
            <svg viewBox="0 0 120 80" fill="none" xmlns="http://www.w3.org/2000/svg">
                <rect x="10" y="15" width="100" height="55" rx="6" fill="#f1f5f9" stroke="#e2e8f0" stroke-width="1.5"/>
                <circle cx="28" cy="32" r="7" fill="#e2e8f0"/>
                <path d="M16 60l15-18 10 12 8-8 16 14H16z" fill="#e2e8f0"/>
                <circle cx="85" cy="35" r="12" fill="#6366f1" opacity=".15" stroke="#6366f1" stroke-width="1.5" stroke-dasharray="3 2"/>
                <path d="M82 35h6M85 32v6" stroke="#6366f1" stroke-width="1.5" stroke-linecap="round"/>
            </svg>
        </div>
        <h2 class="pnp-empty__title">Klar til at scanne</h2>
        <p class="pnp-empty__text">Tryk p&aring; <strong>Start scanning</strong> for at gennemg&aring; alle sider.<br>
        PicsNPals henter det renderede HTML fra hver side og finder alle billeder der faktisk vises.</p>
    </div>

    <?php else : ?>

    <div class="pnp-stats">
        <div class="pnp-stat">
            <div class="pnp-stat__value"><?php echo count( $all_ids ); ?></div>
            <div class="pnp-stat__label">Billeder i alt</div>
        </div>
        <div class="pnp-stat pnp-stat--used">
            <div class="pnp-stat__value"><?php echo count( $used_ids ); ?></div>
            <div class="pnp-stat__label">I brug</div>
            <div class="pnp-stat__bar" style="--pct:<?php echo count( $all_ids ) ? round( count( $used_ids ) / count( $all_ids ) * 100 ) : 0; ?>%"></div>
        </div>
        <div class="pnp-stat pnp-stat--unused">
            <div class="pnp-stat__value"><?php echo count( $unused_ids ); ?></div>
            <div class="pnp-stat__label">Ikke i brug</div>
            <div class="pnp-stat__bar" style="--pct:<?php echo count( $all_ids ) ? round( count( $unused_ids ) / count( $all_ids ) * 100 ) : 0; ?>%"></div>
        </div>
        <?php
        $wasted = 0;
        foreach ( $unused_ids as $uid ) {
            $f = get_attached_file( $uid );
            if ( $f && file_exists( $f ) ) $wasted += filesize( $f );
        }
        if ( $wasted > 0 ) : ?>
        <div class="pnp-stat pnp-stat--space">
            <div class="pnp-stat__value"><?php echo size_format( $wasted ); ?></div>
            <div class="pnp-stat__label">Kan frigives</div>
        </div>
        <?php endif; ?>
    </div>

    <div class="pnp-toolbar">
        <div class="pnp-filter-tabs">
            <?php
            $tabs = array(
                'all'    => 'Alle',
                'used'   => 'I brug (' . count( $used_ids ) . ')',
                'unused' => 'Ikke i brug (' . count( $unused_ids ) . ')',
            );
            foreach ( $tabs as $k => $l ) : ?>
            <a href="<?php echo esc_url( $base_url . '&pnp_filter=' . $k ); ?>"
               class="pnp-tab <?php echo $filter === $k ? 'is-active' : ''; ?>"><?php echo esc_html( $l ); ?></a>
            <?php endforeach; ?>
        </div>
        <form method="get" class="pnp-search">
            <input type="hidden" name="page" value="picsnpals">
            <input type="hidden" name="pnp_filter" value="<?php echo esc_attr( $filter ); ?>">
            <svg class="pnp-search__icon" viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M8 4a4 4 0 100 8 4 4 0 000-8zM2 8a6 6 0 1110.89 3.476l4.817 4.817a1 1 0 01-1.414 1.414l-4.816-4.816A6 6 0 012 8z"/></svg>
            <input type="search" name="pnp_search" value="<?php echo esc_attr( $search ); ?>" placeholder="S&oslash;g filnavn eller titel&hellip;" class="pnp-search__input">
            <?php if ( $search ) : ?><a href="<?php echo esc_url( $base_url . '&pnp_filter=' . $filter ); ?>" class="pnp-search__clear">&#x2715;</a><?php endif; ?>
        </form>
    </div>

    <?php if ( $filter === 'unused' && ! empty( $unused_ids ) ) : ?>
    <div class="pnp-bulk" id="pnp-bulk">
        <label class="pnp-bulk__check">
            <input type="checkbox" id="pnp-select-all"> V&aelig;lg alle
        </label>
        <span class="pnp-bulk__count" id="pnp-count">0 valgt</span>
        <button class="pnp-btn pnp-btn--danger" id="pnp-bulk-delete" disabled="disabled">
            <svg viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M9 2a1 1 0 00-.894.553L7.382 4H4a1 1 0 000 2v10a2 2 0 002 2h8a2 2 0 002-2V6a1 1 0 100-2h-3.382l-.724-1.447A1 1 0 0011 2H9zM7 8a1 1 0 012 0v6a1 1 0 11-2 0V8zm5-1a1 1 0 00-1 1v6a1 1 0 102 0V8a1 1 0 00-1-1z" clip-rule="evenodd"/></svg>
            Slet valgte
        </button>
        <span class="pnp-bulk__status" id="pnp-status"></span>
    </div>
    <?php endif; ?>

    <?php if ( empty( $display ) ) : ?>
    <p class="pnp-no-results">Ingen billeder matcher din s&oslash;gning.</p>
    <?php else : ?>
    <div class="pnp-grid" id="pnp-grid">
        <?php foreach ( $display as $id ) :
            $thumb   = wp_get_attachment_image_src( $id, 'thumbnail' );
            $file    = get_attached_file( $id );
            $fname   = $file ? basename( $file ) : '-';
            $fsize   = ( $file && file_exists( $file ) ) ? size_format( filesize( $file ) ) : '-';
            $mime    = get_post_mime_type( $id );
            $mime    = $mime ? $mime : '';
            $is_svg  = ( strpos( $mime, 'svg' ) !== false ) || ( strtolower( substr( $fname, -4 ) ) === '.svg' );
            $is_used = isset( $usage[ $id ] );
            $usages  = isset( $usage[ $id ] ) ? $usage[ $id ] : array();
            $att_url = wp_get_attachment_url( $id );
            $title   = get_the_title( $id );
            $title   = $title ? $title : $fname;
        ?>
        <div class="pnp-card <?php echo $is_used ? 'is-used' : 'is-unused'; ?>" data-id="<?php echo (int) $id; ?>">

            <?php if ( $filter === 'unused' ) : ?>
            <label class="pnp-card__select">
                <input type="checkbox" class="pnp-cb" value="<?php echo (int) $id; ?>">
            </label>
            <?php endif; ?>

            <div class="pnp-card__thumb">
                <?php if ( $is_svg && $att_url ) : ?>
                    <img src="<?php echo esc_url( $att_url ); ?>" alt="" class="pnp-card__thumb-svg">
                <?php elseif ( $thumb ) : ?>
                    <img src="<?php echo esc_url( $thumb[0] ); ?>" alt="" loading="lazy">
                <?php else : ?>
                    <div class="pnp-card__no-thumb">&#128444;</div>
                <?php endif; ?>
                <span class="pnp-card__badge <?php echo $is_used ? 'is-used' : 'is-unused'; ?>">
                    <?php echo $is_used ? '&#10003;' : '&#10005;'; ?>
                </span>
            </div>

            <div class="pnp-card__body">
                <div class="pnp-card__name" title="<?php echo esc_attr( $title ); ?>">
                    <?php echo esc_html( mb_strimwidth( $title, 0, 32, '...' ) ); ?>
                </div>
                <div class="pnp-card__meta">
                    <span class="pnp-card__fname" title="<?php echo esc_attr( $fname ); ?>"><?php echo esc_html( mb_strimwidth( $fname, 0, 22, '...' ) ); ?></span>
                    <span class="pnp-card__size"><?php echo esc_html( $fsize ); ?></span>
                </div>
                <div class="pnp-card__type"><?php echo esc_html( $mime ); ?></div>

                <?php if ( $is_used ) :
                    $page_ids = array();
                    foreach ( $usages as $pids ) {
                        foreach ( (array) $pids as $pid ) {
                            if ( $pid ) $page_ids[] = (int) $pid;
                        }
                    }
                    $page_ids = array_unique( $page_ids );
                    $pg_count = count( $page_ids );
                ?>
                <details class="pnp-card__pages">
                    <summary><?php echo $pg_count; ?> side<?php echo $pg_count !== 1 ? 'r' : ''; ?></summary>
                    <ul>
                    <?php foreach ( $page_ids as $pid ) :
                        $ptitle = get_the_title( $pid );
                        $ptitle = $ptitle ? $ptitle : "Post #$pid";
                        $plink  = get_edit_post_link( $pid, 'raw' );
                        $purl   = get_permalink( $pid );
                    ?>
                        <li>
                            <?php if ( $plink ) : ?>
                            <a href="<?php echo esc_url( $plink ); ?>" target="_blank"><?php echo esc_html( mb_strimwidth( $ptitle, 0, 28, '...' ) ); ?></a>
                            <?php else : ?>
                            <?php echo esc_html( $ptitle ); ?>
                            <?php endif; ?>
                            <span class="pnp-card__ptype">[<?php echo esc_html( get_post_type( $pid ) ); ?>]</span>
                            <?php if ( $purl ) : ?><a href="<?php echo esc_url( $purl ); ?>" class="pnp-card__visit" target="_blank">&#x2197;</a><?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                    </ul>
                </details>
                <?php endif; ?>

                <div class="pnp-card__actions">
                    <a href="<?php echo esc_url( get_edit_post_link( $id, 'raw' ) ); ?>" target="_blank" class="pnp-btn pnp-btn--sm">Rediger</a>
                    <a href="<?php echo esc_url( $att_url ); ?>" target="_blank" class="pnp-btn pnp-btn--sm">&#x2197; Se fil</a>
                    <?php if ( ! $is_used ) : ?>
                    <button class="pnp-btn pnp-btn--sm pnp-btn--danger pnp-del" data-id="<?php echo (int) $id; ?>">Slet</button>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <?php if ( ! empty( $unknown ) ) : ?>
    <details class="pnp-unknown">
        <summary>&#9888; <?php echo count( $unknown ); ?> URL'er uden WordPress-medie</summary>
        <p>Disse URL'er peger p&aring; wp-content-mappen men matcher ikke et medie-element.</p>
        <table class="wp-list-table widefat fixed striped">
            <thead><tr><th>URL</th><th>Fundet p&aring;</th></tr></thead>
            <tbody>
            <?php foreach ( $unknown as $url => $pids ) :
                $titles = array_map( function( $p ) {
                    $t = get_the_title( $p );
                    return $t ? $t : "Post #$p";
                }, (array) $pids );
            ?>
            <tr>
                <td><a href="<?php echo esc_url( $url ); ?>" target="_blank"><?php echo esc_html( mb_strimwidth( $url, 0, 80, '...' ) ); ?></a></td>
                <td><?php echo esc_html( implode( ', ', $titles ) ); ?></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </details>
    <?php endif; ?>

    <?php endif; // has_data ?>

    <p class="pnp-credits">PicsNPals af <strong>Onkel Simse og Markus</strong></p>
    </div>
    <?php
}

/* ═══════════════════════════════════════════════════════════
   AJAX — GEM ADGANGSKODE
═══════════════════════════════════════════════════════════ */

add_action( 'wp_ajax_pnp_save_password', function() {
    check_ajax_referer( 'pnp', 'nonce' );
    if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Ingen adgang' );
    $pw = isset( $_POST['password'] ) ? sanitize_text_field( wp_unslash( $_POST['password'] ) ) : '';
    if ( $pw === '' ) {
        delete_option( 'pnp_post_password' );
    } else {
        update_option( 'pnp_post_password', $pw, false ); // false = ikke autoload
    }
    wp_send_json_success( array( 'saved' => $pw !== '' ) );
} );

/* ═══════════════════════════════════════════════════════════
   AJAX — INIT
═══════════════════════════════════════════════════════════ */

add_action( 'wp_ajax_pnp_init', function() {
    check_ajax_referer( 'pnp', 'nonce' );
    if ( ! current_user_can( 'upload_files' ) ) wp_send_json_error( 'Ingen adgang' );

    $scanner = new PNP_Scanner();
    $pages   = $scanner->get_pages();

    set_transient( 'pnp_queue', array_column( $pages, 'id' ), HOUR_IN_SECONDS );
    set_transient( 'pnp_work', array(
        'usage'   => array(),
        'unknown' => array(),
        'scanned' => 0,
        'total'   => count( $pages ),
        'ts'      => time(),
    ), HOUR_IN_SECONDS );

    wp_send_json_success( array( 'pages' => $pages, 'total' => count( $pages ) ) );
} );

/* ═══════════════════════════════════════════════════════════
   AJAX — BATCH
═══════════════════════════════════════════════════════════ */

add_action( 'wp_ajax_pnp_batch', function() {
    check_ajax_referer( 'pnp', 'nonce' );
    if ( ! current_user_can( 'upload_files' ) ) wp_send_json_error( 'Ingen adgang' );

    $queue = get_transient( 'pnp_queue' );
    $work  = get_transient( 'pnp_work' );

    if ( ! is_array( $queue ) || ! is_array( $work ) ) {
        wp_send_json_error( 'Session udloebet. Start scanning igen.' );
        return;
    }

    if ( empty( $queue ) ) {
        set_transient( PNP_CACHE_KEY, $work, PNP_CACHE_TTL );
        delete_transient( 'pnp_queue' );
        delete_transient( 'pnp_work' );
        wp_send_json_success( array(
            'done'    => true,
            'scanned' => $work['scanned'],
            'total'   => $work['total'],
        ) );
        return;
    }

    $post_id   = (int) array_shift( $queue );
    $permalink = get_permalink( $post_id );
    $post      = get_post( $post_id );
    $start     = microtime( true );

    $post_title = ( $post && $post->post_title ) ? $post->post_title : "(Post #$post_id)";
    $result = array(
        'post_id' => $post_id,
        'title'   => $post_title,
        'url'     => $permalink,
        'found'   => 0,
        'ms'      => 0,
        'error'   => false,
    );

    if ( $permalink && $post ) {
        $scanner      = new PNP_Scanner();
        $html         = $scanner->fetch( $permalink );
        $result['ms'] = round( ( microtime( true ) - $start ) * 1000 );

        if ( $html === false ) {
            $result['error'] = true;
        } else {
            $urls = $scanner->extract( $html, $permalink );
            $work['scanned']++;

            foreach ( $urls as $img_url ) {
                $att_id = $scanner->url_to_id( $img_url );
                if ( $att_id ) {
                    if ( ! isset( $work['usage'][ $att_id ] ) ) $work['usage'][ $att_id ] = array();
                    if ( ! in_array( $post_id, $work['usage'][ $att_id ], true ) )
                        $work['usage'][ $att_id ][] = $post_id;
                } else {
                    if ( ! isset( $work['unknown'][ $img_url ] ) ) $work['unknown'][ $img_url ] = array();
                    if ( ! in_array( $post_id, $work['unknown'][ $img_url ], true ) )
                        $work['unknown'][ $img_url ][] = $post_id;
                }
            }
            $result['found'] = count( $urls );
        }
    }

    set_transient( 'pnp_queue', $queue, HOUR_IN_SECONDS );
    set_transient( 'pnp_work',  $work,  HOUR_IN_SECONDS );

    $pct = $work['total'] > 0 ? round( $work['scanned'] / $work['total'] * 100 ) : 0;

    wp_send_json_success( array(
        'done'         => false,
        'page'         => $result,
        'scanned'      => $work['scanned'],
        'total'        => $work['total'],
        'pct'          => $pct,
        'images_found' => count( $work['usage'] ),
        'remaining'    => count( $queue ),
    ) );
} );

/* ═══════════════════════════════════════════════════════════
   AJAX — SLET ENKELT
═══════════════════════════════════════════════════════════ */

add_action( 'wp_ajax_pnp_delete', function() {
    check_ajax_referer( 'pnp', 'nonce' );
    if ( ! current_user_can( 'delete_posts' ) ) wp_send_json_error( 'Ingen adgang' );
    $id = (int) $_POST['id'];
    if ( wp_delete_attachment( $id, true ) ) {
        wp_send_json_success( array( 'id' => $id ) );
    } else {
        wp_send_json_error( 'Fejl ved sletning' );
    }
} );

/* ═══════════════════════════════════════════════════════════
   AJAX — BULK SLET
═══════════════════════════════════════════════════════════ */

add_action( 'wp_ajax_pnp_bulk_delete', function() {
    check_ajax_referer( 'pnp', 'nonce' );
    if ( ! current_user_can( 'delete_posts' ) ) wp_send_json_error( 'Ingen adgang' );

    $ids    = array_map( 'intval', (array) $_POST['ids'] );
    $cache  = get_transient( PNP_CACHE_KEY );
    $in_use = ( is_array( $cache ) && isset( $cache['usage'] ) )
        ? array_map( 'intval', array_keys( $cache['usage'] ) ) : array();

    $done = array();
    $fail = array();

    foreach ( $ids as $id ) {
        if ( in_array( $id, $in_use, true ) ) {
            $fail[] = $id;
            continue;
        }
        if ( wp_delete_attachment( $id, true ) ) {
            $done[] = $id;
        } else {
            $fail[] = $id;
        }
    }

    if ( ! empty( $done ) && $cache ) {
        foreach ( $done as $id ) unset( $cache['usage'][ $id ] );
        set_transient( PNP_CACHE_KEY, $cache, PNP_CACHE_TTL );
    }

    $msg = count( $done ) . ' slettet' . ( ! empty( $fail ) ? ', ' . count( $fail ) . ' fejlede' : '' ) . '.';
    wp_send_json_success( array( 'deleted' => $done, 'failed' => $fail, 'message' => $msg ) );
} );

/* ═══════════════════════════════════════════════════════════
   MEDIEARKIV KOLONNE
═══════════════════════════════════════════════════════════ */

add_filter( 'manage_media_columns', function( $cols ) {
    $cols['pnp'] = 'PicsNPals';
    return $cols;
} );

add_action( 'manage_media_custom_column', function( $col, $id ) {
    if ( $col !== 'pnp' ) return;
    $cache = get_transient( PNP_CACHE_KEY );
    if ( ! $cache ) {
        echo '<span style="color:#94a3b8">-</span>';
        return;
    }
    $n = ( isset( $cache['usage'][ $id ] ) ) ? count( $cache['usage'][ $id ] ) : 0;
    if ( $n > 0 ) {
        echo '<span style="color:#22c55e;font-weight:700">&#10003; ' . $n . ' side' . ( $n !== 1 ? 'r' : '' ) . '</span>';
    } else {
        echo '<span style="color:#ef4444;font-weight:700">&#10005; Ubrugt</span>';
    }
}, 10, 2 );
