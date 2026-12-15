<?php
/**
 * HTTP Purge for Nginx Cache Purge Preload
 * Description: Optimistic HTTP fast-path using the Nginx ngx_cache_purge module.
 *              Supports single URL purge and full cache purge (purge all) via
 *              dedicated nginx location blocks, and falls back to the filesystem
 *              workflow whenever HTTP cannot prove the work is finished.
 *
 * Version: 2.1.8
 * Author: Hasan CALISIR
 * Author Email: hasan.calisir@psauxit.com
 * Author URI: https://www.psauxit.com
 * License: GPL-2.0+
 *
 * Module Credit:
 *   This plugin utilizes the denji's ngx_cache_purge module fork.
 *   Official GitHub Repository: https://github.com/nginx-modules/ngx_cache_purge
 *
 * -------------------------------------------------------------------------------
 * Filters
 * -------------------------------------------------------------------------------
 *   nppp_http_purge_timeout            ( int $seconds, string $type )
 *   nppp_http_purge_url                ( string $purge_url, string $original_url )
 *   nppp_http_purge_all_url            ( string $url )
 *   nppp_http_purge_connect_timeout    ( float $seconds )              default 3.0
 *   nppp_http_purge_host_header        ( string $host )                default home host[:non-default port]
 *   nppp_http_purge_trust_miss         ( bool $trust, string $url, string $reason )
 *   nppp_http_purge_trust_purged       ( bool $trust, string $url, string $reason )
 *   nppp_http_purge_lock_ttl           ( int $ttl, string $outcome, string $scope )
 *   nppp_http_purge_retry_methods      ( array $methods )              default [ 'PURGE' ]
 *   nppp_http_purge_verify_legacy_body ( bool $verify )                default true
 *   nppp_http_purge_verify_queue       ( bool $enabled )               default true (false = old behaviour:
 *                                                                      202 / timeout -> immediate filesystem
 *                                                                      fallback)
 *   nppp_http_purge_queue_status_url   ( string $url )                 default origin + "/" + setting
 *                                                                      nginx_cache_settings
 *                                                                      [nppp_http_purge_queue_status_path]
 *                                                                      ('' = no status endpoint)
 *   nppp_http_purge_queue_wait         ( int $seconds )                default 15, capped by the Purge All lock TTL
 *   nppp_http_purge_async_settle_ms    ( int $ms )                     default 1500 (best effort mode only)
 *   nppp_http_purge_verify_empty       ( bool $enabled )               default true
 *   nppp_http_purge_sweep_legacy_keys  ( bool $enabled )               default true (false = never delete files
 *                                                                      with a pre-generation KEY: after the move
 *                                                                      to generation mode)
 * Action:
 *   nppp_http_purge_result ( string $scope, string $outcome, string $url,
 *                            int $http_status, string $module_code )
 * -------------------------------------------------------------------------------
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * LEGACY transient name of the endpoint state. Since 2.1.9 the state lives in the
 * option nppp_st_http_purge_endpoint (includes/state.php) so an object-cache flush
 * cannot erase it; this name is only the read fallback while an old transient is
 * still around, and is deleted by the state helpers, status.php and uninstall.php.
 *
 * Value: array{ locks: array<scope, {reason:string, until:int}>, methods: array<scope, string> }
 * Older plugin versions stored a plain string; it is still honoured as a
 * connection-level ("*") lock until that transient expires.
 */
if ( ! defined( 'NPPP_HTTP_PURGE_BROKEN_KEY' ) ) {
    define( 'NPPP_HTTP_PURGE_BROKEN_KEY', 'nppp_http_purge_endpoint_broken' );
}

/** Response bodies larger than this are never read (module replies are tiny). */
if ( ! defined( 'NPPP_HTTP_PURGE_BODY_LIMIT' ) ) {
    define( 'NPPP_HTTP_PURGE_BODY_LIMIT', 16384 );
}

/**
 * Marker that remembers a Purge All whose nginx queue was still working when NPP stopped
 * waiting (nppp_http_purge_all() $pending). The in-request hand-off of the preload gate dies
 * with the request; this marker lets a LATER request (manual Preload All, REST, WP-CLI, cron,
 * the Mobile phase) learn that a crawl started now would still race the queue.
 *
 * It is only a hint: the queue status endpoint decides (nppp_http_purge_gate_pending()), and it
 * expires with the gate's own maximum wait (armed_at + max wait).
 *
 * Value: array{ status_url:string, host:string, since:int, armed_at:int }
 */
if ( ! defined( 'NPPP_HTTP_PURGE_PENDING_KEY' ) ) {
    define( 'NPPP_HTTP_PURGE_PENDING_KEY', 'nppp_http_purge_pending' );
}

/* ============================================================================
 * 1. Settings and URLs
 * ========================================================================= */

/**
 * Returns true when the HTTP Purge is enabled in settings.
 */
function nppp_http_purge_enabled(): bool {
    $s = get_option( 'nginx_cache_settings', [] );
    return is_array( $s )
        && isset( $s['nppp_http_purge_enabled'] )
        && $s['nppp_http_purge_enabled'] === 'yes';
}

/**
 * scheme://host[:port] of the purge endpoints: the Custom Base URL when set,
 * otherwise the site URL.
 */
function nppp_http_purge_origin(): string {
    $s      = get_option( 'nginx_cache_settings', [] );
    $custom = ( is_array( $s ) && ! empty( $s['nppp_http_purge_custom_url'] ) )
              ? trim( (string) $s['nppp_http_purge_custom_url'] ) : '';

    $parse = wp_parse_url( $custom !== '' ? $custom : home_url() );
    if ( $custom !== '' && empty( $parse['host'] ) ) {
        $parse = wp_parse_url( home_url() );
    }

    $origin = ( $parse['scheme'] ?? 'https' ) . '://' . ( $parse['host'] ?? '' );
    if ( $custom !== '' && ! empty( $parse['port'] ) ) {
        $origin .= ':' . (int) $parse['port'];
    }

    return $origin;
}

/**
 * Builds the purge base URL for single purges from settings.
 */
function nppp_http_purge_base_url(): string {
    $s      = get_option( 'nginx_cache_settings', [] );
    $suffix = ( is_array( $s ) && isset( $s['nppp_http_purge_suffix'] ) && $s['nppp_http_purge_suffix'] !== '' )
              ? (string) $s['nppp_http_purge_suffix']
              : 'npp_purge_single';

    return nppp_http_purge_origin() . '/' . trim( $suffix, '/' );
}

/**
 * Sanitized URL path segment for the dedicated Purge All nginx endpoint
 * (e.g. "npp_purge_all" in `location = /npp_purge_all`). Independent of the
 * Single Purge Path, they hit two different nginx locations.
 */
function nppp_http_purge_all_path(): string {
    $s    = get_option( 'nginx_cache_settings', [] );
    $path = ( is_array( $s ) && isset( $s['nppp_http_purge_all_path'] ) && $s['nppp_http_purge_all_path'] !== '' )
            ? (string) $s['nppp_http_purge_all_path']
            : 'npp_purge_all';

    return trim( $path, '/' );
}

/**
 * Builds the HTTP endpoint URL for the dedicated Purge All nginx block.
 * Reuses Custom Base URL for scheme+host(+port) when set.
 */
function nppp_http_purge_all_url(): string {
    return nppp_http_purge_origin() . '/' . nppp_http_purge_all_path();
}

/**
 * URL of the ngx_cache_purge v4 "cache_purge_queue_status" location ('' = none).
 *
 * Path source: nginx_cache_settings[nppp_http_purge_queue_status_path] (Settings > HTTP
 * Purge > Cache Status Path; the key keeps its historical "queue_status" name). The legacy
 * standalone option of the same name is still honoured while the setting is empty.
 *
 * One endpoint, three independent consumers (each works without the others):
 *  - Dashboard "Traffic hit ratio" card (nppp_http_purge_traffic_stats());
 *  - background queue: the plugin can PROVE that a 202 background purge has finished;
 *  - generation mode: Status/Advanced hide files Nginx has already invalidated.
 * An empty path switches all three off.
 */
function nppp_http_purge_queue_status_url(): string {
    $s   = get_option( 'nginx_cache_settings', [] );
    $raw = ( is_array( $s ) && isset( $s['nppp_http_purge_queue_status_path'] ) && is_string( $s['nppp_http_purge_queue_status_path'] ) )
           ? $s['nppp_http_purge_queue_status_path'] : '';
    if ( trim( $raw, " \t\n\r/" ) === '' ) {
        $raw = (string) get_option( 'nppp_http_purge_queue_status_path', '' );
    }
    $path = trim( $raw, " \t\n\r/" );
    $path = preg_match( '#^[A-Za-z0-9_\-/]+$#', $path ) ? $path : '';

    return (string) apply_filters(
        'nppp_http_purge_queue_status_url',
        $path !== '' ? nppp_http_purge_origin() . '/' . $path : ''
    );
}

/**
 * Reads the cumulative HIT/MISS counters of the ngx_cache_purge v4 status endpoint.
 *
 * Source: "cache.responses.hit" / "cache.responses.miss" of the `cache_purge_queue_status`
 * location. The module's own "hit_ratio" is ignored on purpose: the ratio is recomputed from
 * the raw counters so that it can be windowed (see nppp_http_purge_traffic_summarize()).
 *
 * Returns null for anything that is not a well-formed v4 reply (module v2/v3, no status
 * path, endpoint denied or unreachable, missing "responses" object, non-numeric or negative
 * values). Never throws, makes one GET.
 *
 * @param string      $url
 * @param string|null $why Optional, out: why null was returned ('' on success), see
 *                         nppp_http_purge_traffic_failure() plus no_counters | bad_reply. Costs no extra request.
 * @return array{hit:float,miss:float,ts:int,ns:array<string,string>}|null
 */
function nppp_http_purge_traffic_fetch( string $url, ?string &$why = null ): ?array {
    $why = '';
    $res = nppp_http_purge_fetch( 'GET', $url, 2 );
    if ( $res['error'] !== '' || $res['status'] !== 200 || $res['code'] !== 'status' ) {
        $why = nppp_http_purge_traffic_failure( $res );
        return null;
    }

    $json = json_decode( $res['body'], true );
    $r    = ( is_array( $json ) && isset( $json['cache']['responses'] ) && is_array( $json['cache']['responses'] ) )
          ? $json['cache']['responses'] : null;
    if ( $r === null || ! isset( $r['hit'], $r['miss'] ) ) {
        $why = is_array( $json ) ? 'no_counters' : 'bad_reply';
        return null;
    }

    // uint64 counters beyond PHP_INT_MAX decode as float: accept both, reject the rest.
    foreach ( [ 'hit', 'miss' ] as $k ) {
        if ( ( ! is_int( $r[ $k ] ) && ! is_float( $r[ $k ] ) ) || $r[ $k ] < 0 || ! is_finite( (float) $r[ $k ] ) ) {
            $why = 'bad_reply';
            return null;
        }
    }

    return [ 'hit' => (float) $r['hit'], 'miss' => (float) $r['miss'], 'ts' => time(), 'ns' => nppp_http_purge_traffic_epochs( $json ) ];
}

/**
 * Pure: one sample in its canonical shape, or null when it is malformed.
 *
 * Besides the counters a sample can carry two optional markers:
 *  - "pl": start time of the Preload All cycle that was running when the sample was taken
 *          (0 or absent = none). An interval that touches such a sample is not organic traffic.
 *  - "ns": ngx_cache_purge namespace name => epoch (10 digits). The epoch of a namespace changes
 *          on a full Nginx restart and survives a reload, exactly like the counters, so it is a
 *          restart marker that does not depend on the counters moving backwards. Equality only.
 *
 * @param mixed $s Stored or live sample.
 * @return array{ts:int,hit:float,miss:float,pl:int,ns:array<string,string>}|null
 */
function nppp_http_purge_traffic_point( $s ): ?array {
    if ( ! is_array( $s ) || ! isset( $s['ts'], $s['hit'], $s['miss'] )
        || ! is_numeric( $s['ts'] ) || ! is_numeric( $s['hit'] ) || ! is_numeric( $s['miss'] ) ) {
        return null;
    }

    $ns = [];
    if ( isset( $s['ns'] ) && is_array( $s['ns'] ) ) {
        foreach ( $s['ns'] as $name => $epoch ) {
            $name = (string) $name; // a namespace called "123" becomes an int array key.
            if ( count( $ns ) < 16 && is_string( $epoch )
                && preg_match( '/^[A-Za-z0-9_-]{1,32}$/', $name ) && preg_match( '/^[0-9]{10}$/', $epoch ) ) {
                $ns[ $name ] = $epoch;
            }
        }
    }

    return [
        'ts'   => (int) $s['ts'],
        'hit'  => (float) $s['hit'],
        'miss' => (float) $s['miss'],
        'pl'   => ( isset( $s['pl'] ) && is_numeric( $s['pl'] ) ) ? max( 0, (int) $s['pl'] ) : 0,
        'ns'   => $ns,
    ];
}

/**
 * Pure: namespace name => epoch map out of a decoded status reply.
 *
 * Only present in generation mode (cache_purge_namespace). Anything malformed is skipped, at most
 * 16 namespaces are kept. An empty map simply means "no epoch marker available".
 *
 * @param array $json Decoded status reply.
 * @return array<string,string>
 */
function nppp_http_purge_traffic_epochs( array $json ): array {
    $out = [];
    if ( ! isset( $json['namespaces'] ) || ! is_array( $json['namespaces'] ) ) {
        return $out;
    }
    foreach ( $json['namespaces'] as $n ) {
        if ( count( $out ) >= 16 ) {
            break;
        }
        if ( is_array( $n ) && isset( $n['name'], $n['epoch'] ) && is_string( $n['name'] ) && is_string( $n['epoch'] )
            && preg_match( '/^[A-Za-z0-9_-]{1,32}$/', $n['name'] ) && preg_match( '/^[0-9]{10}$/', $n['epoch'] ) ) {
            $out[ $n['name'] ] = $n['epoch'];
        }
    }

    return $out;
}

/**
 * Pure: did Nginx restart between two samples, according to the namespace epochs?
 *
 * Only namespaces present in both maps are compared, so a reload that adds or removes a namespace
 * is not mistaken for a restart. Without any common namespace there is no verdict (false): the
 * "counter went down" test remains the only signal.
 *
 * @param array<string,string> $a Older sample "ns".
 * @param array<string,string> $b Newer sample "ns".
 */
function nppp_http_purge_traffic_epoch_changed( array $a, array $b ): bool {
    foreach ( $b as $name => $epoch ) {
        if ( isset( $a[ $name ] ) && $a[ $name ] !== $epoch ) {
            return true;
        }
    }

    return false;
}

/**
 * Pure: is the interval a -> b polluted by a Preload All crawl?
 *
 * Polluted when either end was taken while a preload cycle was running ("pl"), or when a finished
 * cycle (from nppp_http_purge_traffic_gaps()) overlaps the interval. The second rule catches a
 * preload that started and ended between two samples.
 *
 * @param array $a    Older point.
 * @param array $b    Newer point.
 * @param array $gaps List of [from,to] unix timestamps of finished preload cycles.
 */
function nppp_http_purge_traffic_interval_dirty( array $a, array $b, array $gaps ): bool {
    if ( ! empty( $a['pl'] ) || ! empty( $b['pl'] ) ) {
        return true;
    }
    foreach ( $gaps as $g ) {
        if ( $g[0] < $b['ts'] && $g[1] > $a['ts'] ) {
            return true;
        }
    }

    return false;
}

/**
 * Finished Preload All cycles of the last ~25h as a list of [from,to] unix timestamps.
 *
 * @return array<int,array{0:int,1:int}>
 */
function nppp_http_purge_traffic_gaps(): array {
    $raw = get_option( 'nppp_traffic_gaps', [] );
    $out = [];
    if ( is_array( $raw ) ) {
        foreach ( $raw as $g ) {
            if ( is_array( $g ) && isset( $g[0], $g[1] ) && is_numeric( $g[0] ) && is_numeric( $g[1] ) && (int) $g[1] >= (int) $g[0] ) {
                $out[] = [ (int) $g[0], (int) $g[1] ];
            }
        }
    }

    return $out;
}

/**
 * Remember that a Preload All cycle ran from $from to $to, so the traffic it generated is left
 * out of the hit ratio. Called by nppp_preload_cycle_start_delete() (every way a cycle ends).
 * A no-op while HTTP Purge is off, so installs without the status endpoint store nothing.
 *
 * @param int $from Cycle start (unix time).
 * @param int $to   Cycle end (unix time).
 */
function nppp_http_purge_traffic_mark_preload( int $from, int $to ): void {
    if ( $from <= 0 || $to < $from || ! nppp_http_purge_enabled() ) {
        return;
    }

    $cut  = time() - DAY_IN_SECONDS - HOUR_IN_SECONDS;
    $gaps = array_values( array_filter(
        nppp_http_purge_traffic_gaps(),
        static fn( $g ) => $g[1] >= $cut && $g[0] !== $from // same cycle reported twice: keep the newest end.
    ) );
    $gaps[] = [ $from, $to ];

    update_option( 'nppp_traffic_gaps', array_slice( $gaps, -24 ), false );
}

/**
 * Start time of the Preload All cycle running right now, 0 when there is none.
 * A cycle spans the desktop and the mobile crawl, see nppp_create_scheduled_event_preload_status().
 */
function nppp_http_purge_traffic_preload_flag(): int {
    return function_exists( 'nppp_preload_cycle_start_get' ) ? max( 0, (int) nppp_preload_cycle_start_get( true ) ) : 0;
}

/**
 * Pure: oldest-first list of canonical points, the current counters last.
 *
 * @param array $now     Live {hit,miss,ts[,pl,ns]}.
 * @param array $samples Stored samples, oldest first; malformed entries are skipped.
 * @return array<int,array{ts:int,hit:float,miss:float,pl:int,ns:array<string,string>}>
 */
function nppp_http_purge_traffic_points( array $now, array $samples ): array {
    $points = [];
    foreach ( $samples as $s ) {
        $p = nppp_http_purge_traffic_point( $s );
        if ( $p !== null ) {
            $points[] = $p;
        }
    }

    $cur  = nppp_http_purge_traffic_point( $now );
    $last = end( $points );
    if ( $cur !== null && ( $last === false || $cur['ts'] > $last['ts'] ) ) {
        $points[] = $cur;
    }

    return $points;
}

/**
 * Pure: next sample list for the rolling 24h window.
 *
 * The module counters are cumulative since the last full Nginx restart (a reload keeps them),
 * so a lifetime ratio says nothing about the present. Samples are kept at most every 9 min
 * (WP-Cron takes one every 10 min, a dashboard load adds one in between only when it is due),
 * for 24h, max 170 entries. History is dropped when Nginx restarted: a counter that went DOWN,
 * or a namespace epoch that changed (the only signal that also works when the new counters
 * already passed the old ones).
 *
 * @param array $samples Stored list of {ts,hit,miss[,pl,ns]}; anything malformed is discarded.
 * @param array $now     {hit,miss,ts[,pl,ns]} from nppp_http_purge_traffic_fetch().
 * @param bool  $force   Keep $now even when the last sample is younger than 9 min. Used for the
 *                       Preload All start/end boundary samples (see nppp_http_purge_traffic_boundary()).
 * @return array<int,array{ts:int,hit:float,miss:float,pl?:int,ns?:array<string,string>}>
 */
function nppp_http_purge_traffic_next_samples( array $samples, array $now, bool $force = false ): array {
    $clean = [];
    foreach ( $samples as $s ) {
        $p = nppp_http_purge_traffic_point( $s );
        if ( $p !== null ) {
            $clean[] = $p;
        }
    }
    usort( $clean, static fn( $a, $b ) => $a['ts'] <=> $b['ts'] );

    $cur = nppp_http_purge_traffic_point( $now );
    if ( $cur !== null ) {
        $last = end( $clean );
        if ( $last !== false && ( $cur['hit'] < $last['hit'] || $cur['miss'] < $last['miss'] || $cur['ts'] < $last['ts']
            || nppp_http_purge_traffic_epoch_changed( $last['ns'], $cur['ns'] ) ) ) {
            $clean = []; // restart (or clock jump): older samples are not comparable.
            $last  = false;
        }

        if ( $last === false || $force || $cur['ts'] - $last['ts'] >= 540 ) {
            $clean[] = $cur;
        }
    }

    $cut   = ( $cur !== null ? $cur['ts'] : time() ) - DAY_IN_SECONDS;
    $clean = array_values( array_filter( $clean, static fn( $s ) => $s['ts'] >= $cut ) );

    // Store the optional markers only when they carry something.
    return array_map(
        static function ( array $p ): array {
            if ( $p['pl'] === 0 ) {
                unset( $p['pl'] );
            }
            if ( $p['ns'] === [] ) {
                unset( $p['ns'] );
            }
            return $p;
        },
        array_slice( $clean, -170 )
    );
}

/**
 * Pure: lifetime and windowed traffic hit ratio.
 *
 * "window" is the sum of every interval of the last 24h that was NOT polluted by a Preload All
 * crawl (see nppp_http_purge_traffic_interval_dirty()), and is reported only with >= 5 min of such
 * intervals and >= 50 decided requests (HIT+MISS): below that a percentage is noise. Without any
 * preload in the period this is exactly "now minus the oldest sample of the last 24h".
 * "excluded" is the number of seconds inside the window that were left out because of a preload.
 * The module counts only main requests with a native HIT or MISS decision. BYPASS, EXPIRED,
 * STALE, UPDATING and REVALIDATED are not in either counter, so this ratio is a "fresh HIT vs
 * cold MISS" figure, not an origin-offload figure. Preload All crawls are excluded, the very few
 * requests of a single-URL preload are not.
 *
 * "paused" is true when there is no window yet and preload traffic is the reason (a cycle is
 * running now, or intervals were left out): the lifetime counters are then polluted by the crawl
 * and must not be shown as the traffic ratio.
 *
 * "series" is the per-interval ratio history for the dashboard trend chart, see
 * nppp_http_purge_traffic_series().
 *
 * @param array $now     {hit,miss,ts[,pl,ns]} from nppp_http_purge_traffic_fetch().
 * @param array $samples Stored samples, oldest first.
 * @param array $gaps    Finished preload cycles, see nppp_http_purge_traffic_gaps().
 * @return array{hit:float,miss:float,ratio:?float,window:?array{ratio:float,hits:float,misses:float,seconds:int,excluded:int},paused:bool,series:array<int,array{from:int,to:int,ratio:?float,preload?:bool}>}
 */
function nppp_http_purge_traffic_summarize( array $now, array $samples, array $gaps = [] ): array {
    $total = $now['hit'] + $now['miss'];
    $out   = [
        'hit'    => $now['hit'],
        'miss'   => $now['miss'],
        'ratio'  => $total > 0 ? $now['hit'] / $total : null,
        'window' => null,
    ];

    $points  = nppp_http_purge_traffic_points( $now, $samples );
    $cut     = (int) $now['ts'] - DAY_IN_SECONDS;
    $dh      = 0.0;
    $dm      = 0.0;
    $organic = 0; // seconds of intervals that were counted.
    $first   = 0; // start of the first counted interval.
    $left    = 0; // seconds left out because of preload, whole 24h.
    $left_in = 0; // ... of which after the first counted interval (inside the window).

    for ( $i = 1, $n = count( $points ); $i < $n; $i++ ) {
        $a = $points[ $i - 1 ];
        $b = $points[ $i ];
        if ( $b['ts'] <= $a['ts'] || $b['ts'] <= $cut ) {
            continue; // zero/negative length, or entirely older than 24h.
        }
        $from = max( $a['ts'], $cut );

        if ( nppp_http_purge_traffic_interval_dirty( $a, $b, $gaps ) ) {
            $left += $b['ts'] - $from;
            if ( $first > 0 ) {
                $left_in += $b['ts'] - $from;
            }
            continue;
        }

        $h = $b['hit'] - $a['hit'];
        $m = $b['miss'] - $a['miss'];
        if ( $h < 0 || $m < 0 || nppp_http_purge_traffic_epoch_changed( $a['ns'], $b['ns'] ) ) {
            continue; // Nginx restarted: the two ends are not comparable.
        }

        $dh      += $h;
        $dm      += $m;
        $organic += $b['ts'] - $from;
        if ( $first === 0 ) {
            $first = $from;
        }
    }

    if ( $organic >= 300 && ( $dh + $dm ) >= 50 ) {
        $out['window'] = [
            'ratio'    => $dh / ( $dh + $dm ),
            'hits'     => $dh,
            'misses'   => $dm,
            'seconds'  => (int) $now['ts'] - $first,
            'excluded' => $left_in,
        ];
    }

    $out['paused'] = $out['window'] === null && ( $left > 0 || ! empty( $now['pl'] ) );
    $out['series'] = nppp_http_purge_traffic_series_merged( $now, $samples, 5, $gaps );

    return $out;
}

/**
 * Pure: per-interval hit ratio history for the dashboard trend chart.
 *
 * Every pair of consecutive points (stored samples, then the current counters) is one interval.
 * Samples come from WP-Cron every 10 min and from dashboard loads when one is due, so intervals
 * can differ in length: each entry carries its own from/to timestamps and must be drawn on a
 * time axis, not by index. An interval is "decided" only with >= $min HIT+MISS; a counter that
 * went DOWN or a changed namespace epoch (Nginx restart), a quiet interval, or an interval
 * polluted by a Preload All crawl gives ratio null, so the chart shows a gap instead of noise
 * (the polluted ones also carry "preload" => true). Only the last 24h are returned.
 *
 * @param array $now     {hit,miss,ts[,pl,ns]} from nppp_http_purge_traffic_fetch().
 * @param array $samples Stored list of {ts,hit,miss[,pl,ns]}, oldest first; malformed entries are skipped.
 * @param int   $min     Minimum decided requests for an interval to get a ratio.
 * @param array $gaps    Finished preload cycles, see nppp_http_purge_traffic_gaps().
 * @return array<int,array{from:int,to:int,ratio:?float,preload?:bool}>
 */
function nppp_http_purge_traffic_series( array $now, array $samples, int $min = 10, array $gaps = [] ): array {
    $points = nppp_http_purge_traffic_points( $now, $samples );
    $cut    = (int) $now['ts'] - DAY_IN_SECONDS;
    $min    = max( 1, $min );
    $series = [];
    for ( $i = 1, $n = count( $points ); $i < $n; $i++ ) {
        $a = $points[ $i - 1 ];
        $b = $points[ $i ];
        if ( $b['ts'] <= $a['ts'] || $b['ts'] <= $cut ) {
            continue; // zero/negative length, or entirely older than 24h.
        }

        $row = [ 'from' => max( $a['ts'], $cut ), 'to' => $b['ts'], 'ratio' => null ];
        if ( nppp_http_purge_traffic_interval_dirty( $a, $b, $gaps ) ) {
            $row['preload'] = true;
        } else {
            $dh = $b['hit'] - $a['hit'];
            $dm = $b['miss'] - $a['miss'];
            if ( $dh >= 0 && $dm >= 0 && ( $dh + $dm ) >= $min && ! nppp_http_purge_traffic_epoch_changed( $a['ns'], $b['ns'] ) ) {
                $row['ratio'] = $dh / ( $dh + $dm );
            }
        }
        $series[] = $row;
    }

    return $series;
}

/**
 * Like nppp_http_purge_traffic_series(), but quiet stretches are merged instead of dropped.
 *
 * On a low-traffic site a single 10 min interval rarely reaches $min HIT+MISS, so the strict
 * series stays empty and the chart waits (nearly) forever. Here consecutive clean intervals are
 * accumulated from an anchor sample until the combined delta reaches $min, then emitted as ONE
 * point spanning the whole stretch. A Preload All interval, a counter that went down or a
 * changed namespace epoch (Nginx restart) still ends the stretch with a gap row. A trailing
 * stretch that has not reached $min yet is emitted as a gap (ratio null) so the axis reaches
 * "now"; it becomes a point once it reaches $min.
 *
 * @param array $now     {hit,miss,ts[,pl,ns]} from nppp_http_purge_traffic_fetch().
 * @param array $samples Stored list of {ts,hit,miss[,pl,ns]}, oldest first.
 * @param int   $min     Minimum decided requests per emitted point.
 * @param array $gaps    Finished preload cycles, see nppp_http_purge_traffic_gaps().
 * @return array<int,array{from:int,to:int,ratio:?float,preload?:bool,hits?:float,misses?:float}>
 */
function nppp_http_purge_traffic_series_merged( array $now, array $samples, int $min = 5, array $gaps = [] ): array {
    $points = nppp_http_purge_traffic_points( $now, $samples );
    $cut    = (int) $now['ts'] - DAY_IN_SECONDS;
    $min    = max( 1, $min );
    $series = [];
    $anchor = null;
    for ( $i = 1, $n = count( $points ); $i < $n; $i++ ) {
        $a = $points[ $i - 1 ];
        $b = $points[ $i ];
        if ( $b['ts'] <= $a['ts'] || $b['ts'] <= $cut ) {
            $anchor = null; // zero/negative length, or entirely older than 24h.
            continue;
        }
        if ( $anchor === null ) {
            $anchor = $a;
        }

        $row = [ 'from' => max( $anchor['ts'], $cut ), 'to' => $b['ts'], 'ratio' => null ];
        if ( nppp_http_purge_traffic_interval_dirty( $a, $b, $gaps ) ) {
            $row['preload'] = true;
            $series[]       = $row;
            $anchor         = null;
            continue;
        }

        $dh = $b['hit'] - $anchor['hit'];
        $dm = $b['miss'] - $anchor['miss'];
        if ( $dh < 0 || $dm < 0 || nppp_http_purge_traffic_epoch_changed( $anchor['ns'], $b['ns'] ) ) {
            $series[] = $row; // restart inside the stretch: show a gap.
            $anchor   = null;
            continue;
        }
        if ( ( $dh + $dm ) >= $min ) {
            $row['ratio']  = $dh / ( $dh + $dm );
            $row['hits']   = $dh;
            $row['misses'] = $dm;
            $series[]      = $row;
            $anchor        = null;
        }
    }

    // A stretch still below $min: keep it as a gap so the time axis still ends at "now".
    if ( $anchor !== null && ! empty( $points ) ) {
        $end = end( $points );
        if ( $end['ts'] > $anchor['ts'] ) {
            $series[] = [ 'from' => max( $anchor['ts'], $cut ), 'to' => $end['ts'], 'ratio' => null ];
        }
    }

    return $series;
}

/**
 * Pure: why a status endpoint request did not return a status document, from a
 * nppp_http_purge_fetch() result. Same vocabulary as nppp_http_purge_queue_snapshot(), plus
 * "timeout" and "server_error" (HTTP 5xx), which are passing trouble and never raise the
 * Settings advisory.
 *
 * @param array $res nppp_http_purge_fetch() result.
 * @return string unreachable | timeout | not_found | denied | server_error | not_status | bad_reply
 */
function nppp_http_purge_traffic_failure( array $res ): string {
    $error = (string) ( $res['error'] ?? '' );
    if ( $error === 'timeout' ) {
        return 'timeout';
    }
    if ( $error !== '' ) {
        return 'unreachable';
    }

    $status = (int) ( $res['status'] ?? 0 );
    if ( $status === 404 ) {
        return 'not_found';
    }
    if ( $status === 401 || $status === 403 ) {
        return 'denied';
    }
    if ( $status >= 500 ) {
        return 'server_error';
    }

    return $status === 200 ? 'not_status' : 'bad_reply';
}

/**
 * Remembers that the Dashboard "Traffic hit ratio" could not be read from the configured Cache
 * Status Path, so the Settings page can say why the card is missing (otherwise it just never
 * appears). Own state row (nppp_st_traffic_hint, swept on uninstall), independent of the Purge All
 * advisory of nppp_http_purge_hint_set(). Only reasons that point at the setting or at Nginx's
 * configuration are kept; a slow answer or an HTTP 5xx is passing trouble and leaves the stored
 * state alone. An unchanged advisory younger than 6 hours causes no write.
 *
 * @param string $why Reason from nppp_http_purge_traffic_fetch().
 * @param string $url The status URL that failed (binds the advisory to that path).
 */
function nppp_http_purge_traffic_hint_set( string $why, string $url ): void {
    if ( ! in_array( $why, [ 'unreachable', 'not_found', 'denied', 'not_status', 'bad_reply', 'no_counters' ], true ) ) {
        return;
    }

    $u   = substr( md5( $url ), 0, 8 );
    $cur = nppp_state_get( 'traffic_hint' );
    if ( is_array( $cur )
        && ( $cur['why'] ?? '' ) === $why
        && ( $cur['u'] ?? '' ) === $u
        && ( time() - (int) ( $cur['at'] ?? 0 ) ) < 6 * HOUR_IN_SECONDS ) {
        return;
    }

    nppp_state_set( 'traffic_hint', [ 'why' => $why, 'u' => $u, 'at' => time() ], DAY_IN_SECONDS );
}

/**
 * Forgets the traffic advisory (the status endpoint answered). Writes only when one is stored.
 */
function nppp_http_purge_traffic_hint_clear(): void {
    if ( nppp_state_get( 'traffic_hint' ) !== null ) {
        nppp_state_delete( 'traffic_hint' );
    }
}

/**
 * Advisory for the Settings page, shown under the Cache Status Path field: the path is set but the
 * last live read of it failed, so the Dashboard "Traffic hit ratio" card stays hidden. Info level:
 * nothing is lost, and on a host that does not run ngx_cache_purge v4 an unanswered path is the
 * whole explanation. Hidden while HTTP Purge is off, the path is empty, or the stored failure belongs
 * to another path (the next read re-checks it).
 *
 * @return array{level:string,text:string}|null
 */
function nppp_http_purge_traffic_status_hint(): ?array {
    if ( ! nppp_http_purge_enabled() ) {
        return null;
    }

    $url = nppp_http_purge_queue_status_url();
    if ( $url === '' ) {
        return null;
    }

    $hint = nppp_state_get( 'traffic_hint' );
    if ( ! is_array( $hint )
        || ( $hint['u'] ?? '' ) !== substr( md5( $url ), 0, 8 )
        || (int) ( $hint['at'] ?? 0 ) <= time() - DAY_IN_SECONDS ) {
        return null;
    }

    $reasons = [
        'unreachable' => __( 'the endpoint could not be reached', 'fastcgi-cache-purge-and-preload-nginx' ),
        'not_found'   => __( 'HTTP 404, the location does not exist in Nginx (or ngx_cache_purge is older than v4)', 'fastcgi-cache-purge-and-preload-nginx' ),
        'denied'      => __( 'access was denied (HTTP 401/403), check allow/deny of that location', 'fastcgi-cache-purge-and-preload-nginx' ),
        'not_status'  => __( 'the path is served by something other than a cache_purge_queue_status location', 'fastcgi-cache-purge-and-preload-nginx' ),
        'bad_reply'   => __( 'the reply was not a queue status document', 'fastcgi-cache-purge-and-preload-nginx' ),
        'no_counters' => __( 'the reply is a JSON document without HIT/MISS counters, so it does not come from a cache_purge_queue_status location', 'fastcgi-cache-purge-and-preload-nginx' ),
    ];
    $why = is_string( $hint['why'] ?? null ) ? $hint['why'] : '';
    if ( ! isset( $reasons[ $why ] ) ) {
        return null;
    }

    return [
        'level' => 'info',
        'text'  => sprintf(
            /* translators: %s: why the status endpoint failed */
            __( 'Dashboard "Traffic hit ratio": the configured Cache Status Path did not answer like a cache_purge_queue_status endpoint: %s. The card stays hidden until it does. Purge All is not affected. Fix the location or the path; NPP checks again automatically.', 'fastcgi-cache-purge-and-preload-nginx' ),
            $reasons[ $why ]
        ),
    ];
}

/**
 * Does Nginx's own traffic counter say anything about this site? Not in Varnish-only mode: Nginx has no cache of its
 * own there, so a HTTP Purge setting left ON from before must not make the dashboard report HIT/MISS figures of a
 * cache that is not in use (and must not keep a sampler running against it).
 */
function nppp_http_purge_traffic_applicable(): bool {
    return ! ( function_exists( 'nppp_varnish_only_mode' ) && nppp_varnish_only_mode() );
}

/**
 * Traffic hit ratio of Nginx itself (ngx_cache_purge v4 status endpoint), or null when it
 * is not available. Complements, never replaces, the disk based Cache Coverage:
 * coverage = how much of the site is warm; this = how much real traffic was served warm.
 *
 * Cached 20 s (a dashboard reload costs no request); a failure is cached 60 s so a dead
 * endpoint cannot add its 2 s timeout to every admin page. $fresh bypasses both.
 * Every successful fetch also feeds the 24h sample list (see nppp_http_purge_traffic_next_samples()).
 *
 * @param bool $fresh        Bypass the 20 s / 60 s caches.
 * @param bool $force_sample Store the fetched counters even inside the 9 min sample spacing.
 * @return array|null See nppp_http_purge_traffic_summarize().
 */
function nppp_http_purge_traffic_stats( bool $fresh = false, bool $force_sample = false ): ?array {
    if ( ! nppp_http_purge_enabled() || ! nppp_http_purge_traffic_applicable() ) {
        return null;
    }
    $url = nppp_http_purge_queue_status_url();
    if ( $url === '' ) {
        return null;
    }

    $key = 'nppp_traffic_raw';
    if ( $fresh ) {
        delete_transient( $key );
    }

    $raw = get_transient( $key );
    if ( $raw === 'fail' ) {
        return null;
    }

    if ( ! is_array( $raw ) ) {
        $why = '';
        $raw = nppp_http_purge_traffic_fetch( $url, $why );
        if ( $raw === null ) {
            set_transient( $key, 'fail', 60 );
            nppp_http_purge_traffic_hint_set( $why, $url ); // the Settings page tells the administrator why the card is missing
            return null;
        }
        nppp_http_purge_traffic_hint_clear();
        $raw['pl'] = nppp_http_purge_traffic_preload_flag();
        set_transient( $key, $raw, 20 );

        // Lost updates between two simultaneous samplers only skip one sample: harmless.
        $stored  = get_option( 'nppp_traffic_samples', [] );
        $samples = nppp_http_purge_traffic_next_samples( is_array( $stored ) ? $stored : [], $raw, $force_sample );
        update_option( 'nppp_traffic_samples', $samples, false );
    } else {
        $stored  = get_option( 'nppp_traffic_samples', [] );
        $samples = is_array( $stored ) ? $stored : [];
    }

    return nppp_http_purge_traffic_summarize( $raw, $samples, nppp_http_purge_traffic_gaps() );
}

/**
 * Take one sample right now, whatever the sampler cadence. Called when a Preload All cycle starts
 * (before the cycle record exists, so the sample is clean) and when it ends (after the record is
 * gone, so the sample is clean too). The interval sample -> cycle start is then organic and the
 * cycle itself is exactly the left-out period. Without these two samples the cycle edges fall
 * somewhere inside a sampler interval and the whole interval is discarded as "preload": with a
 * sampler slower than the pause between two cycles (WP-Cron starved, dashboard-only sampling)
 * no interval would ever stay clean and the card would wait for regular traffic forever.
 * One GET with a 2 s timeout; a no-op while HTTP Purge or its status path is not configured.
 *
 * @return int A time at or after the stored sample's timestamp, 0 when no sample was taken. A cycle
 *             start must not be earlier than it: the interval that ends in the start sample is
 *             organic only while the cycle (the left-out period) begins at or after that sample.
 */
function nppp_http_purge_traffic_boundary(): int {
    if ( ! nppp_http_purge_traffic_sampling_wanted() ) {
        return 0;
    }

    return nppp_http_purge_traffic_stats( true, true ) === null ? 0 : time();
}

/**
 * Same figures as nppp_http_purge_traffic_stats() but from the stored samples only: no request
 * to Nginx, so the dashboard can render without waiting for the status endpoint. The newest
 * sample stands in for "now". Null when HTTP Purge/the status path is not configured, nothing was
 * sampled yet, or the newest sample is older than 30 min (the live fetch fills the card then).
 *
 * @return array|null See nppp_http_purge_traffic_summarize().
 */
function nppp_http_purge_traffic_stats_stored(): ?array {
    if ( ! nppp_http_purge_enabled() || ! nppp_http_purge_traffic_applicable() || nppp_http_purge_queue_status_url() === '' ) {
        return null;
    }

    $stored = get_option( 'nppp_traffic_samples', [] );
    $points = [];
    foreach ( ( is_array( $stored ) ? $stored : [] ) as $s ) {
        $p = nppp_http_purge_traffic_point( $s );
        if ( $p !== null ) {
            $points[] = $p;
        }
    }

    $now = array_pop( $points );
    if ( $now === null || time() - $now['ts'] > 1800 ) {
        return null;
    }

    return nppp_http_purge_traffic_summarize( $now, $points, nppp_http_purge_traffic_gaps() );
}

/**
 * Should the background sampler run? Same conditions as nppp_http_purge_traffic_stats().
 */
function nppp_http_purge_traffic_sampling_wanted(): bool {
    return nppp_http_purge_enabled() && nppp_http_purge_traffic_applicable() && nppp_http_purge_queue_status_url() !== '';
}

/**
 * Keep the 10 minute sampler scheduled while the status endpoint is configured (admin_init,
 * self-healing like nppp_schedule_index_updater()). The tick unschedules itself once HTTP Purge
 * is switched off, so this only ever has to add the event.
 */
function nppp_http_purge_traffic_schedule(): void {
    if ( wp_doing_ajax() ) {
        return;
    }

    global $pagenow;
    if ( isset( $pagenow ) && $pagenow === 'admin-post.php' ) {
        return;
    }

    $hook = 'nppp_traffic_sample_event';
    if ( wp_next_scheduled( $hook ) ) {
        if ( wp_get_schedule( $hook ) === 'every_10min_npp' ) {
            return;
        }
        wp_clear_scheduled_hook( $hook );
    }

    if ( nppp_http_purge_traffic_sampling_wanted() ) {
        wp_schedule_event( time() + MINUTE_IN_SECONDS, 'every_10min_npp', $hook );
    }
}

/**
 * WP-Cron tick: take one sample, so the trend chart and the 24h window do not depend on someone
 * opening the dashboard. One GET with a 2 s timeout (same as the dashboard fetch).
 */
function nppp_http_purge_traffic_sample_event(): void {
    if ( ! nppp_http_purge_traffic_sampling_wanted() ) {
        wp_clear_scheduled_hook( 'nppp_traffic_sample_event' );
        return;
    }

    nppp_http_purge_traffic_stats( true );
}

/**
 * Resolves the response timeout (seconds) for a HTTP Purge type.
 *
 * Purge All, and a single purge with cache_purge_vary_aware on, walk the cache
 * directory inside nginx: O(file count) on a medium whose per-file cost ranges
 * from sub-millisecond (tmpfs) to tens of milliseconds (FUSE, network storage).
 * Purge All: default 30 seconds. Purge Single: default 8 seconds.
 *
 * @param string $type 'single' | 'all'
 */
function nppp_http_purge_timeout( string $type ): int {
    $s       = get_option( 'nginx_cache_settings', [] );
    $key     = 'nppp_http_purge_timeout_' . $type;
    $default = ( $type === 'all' ) ? 30 : 8;
    $value   = ( is_array( $s ) && isset( $s[ $key ] ) ) ? absint( $s[ $key ] ) : $default;
    $value   = $value > 0 ? $value : $default;

    /**
     * Filters the HTTP Purge timeout in seconds.
     *
     * @param int    $value Timeout in seconds.
     * @param string $type  'single' or 'all'.
     */
    return max( 1, (int) apply_filters( 'nppp_http_purge_timeout', $value, $type ) );
}

/**
 * Connection timeout in milliseconds, never above the overall timeout.
 * Loopback connects take microseconds; anything slower means the packets are
 * being dropped, and waiting the full response timeout would only delay the
 * filesystem fallback.
 */
function nppp_http_purge_connect_timeout_ms( int $overall_seconds ): int {
    $seconds = (float) apply_filters( 'nppp_http_purge_connect_timeout', 3.0 );
    $seconds = min( max( $seconds, 0.5 ), (float) max( 1, $overall_seconds ) );

    return (int) round( $seconds * 1000 );
}

/**
 * Raises PHP's execution limit to at least $seconds; never lowers it.
 * purge.php runs with set_time_limit(0) so the filesystem fallback can finish;
 * shrinking that to "timeout + 5" would cut the fallback short.
 */
function nppp_http_purge_extend_time_limit( int $seconds ): void {
    if ( ! function_exists( 'set_time_limit' ) ) {
        return;
    }

    $current = (int) ini_get( 'max_execution_time' );
    if ( $current === 0 || $current >= $seconds ) {
        return; // unlimited, or already generous enough
    }

    @set_time_limit( $seconds ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
}

/* ============================================================================
 * 2. Lock state (one option row, scoped locks, remembered request method)
 * ========================================================================= */

/**
 * Reads the endpoint state, dropping expired locks.
 *
 * 'page' (present only while set) lists the scopes whose learned non-GET method is sent to the PAGE'S OWN URL
 * instead of the purge endpoint path (inline "xxx_cache_purge PURGE" setup, see nppp_http_purge_exchange()).
 *
 * @return array{locks: array<string,array{reason:string,until:int}>, methods: array<string,string>, page?: array<string,int>}
 */
function nppp_http_purge_state(): array {
    $state = [ 'locks' => [], 'methods' => [], 'ns' => [], 'probe' => [], 'issue' => [], 'hint' => [] ];
    $raw   = nppp_http_purge_state_raw();

    if ( ! $raw ) {
        return $state;
    }

    // Older plugin versions stored a bare string ("403", "wp_error", ...).
    // It blocked everything, so treat it as a connection-level lock that lasts
    // until WordPress expires the transient.
    if ( ! is_array( $raw ) ) {
        $state['locks']['*'] = [ 'reason' => substr( (string) $raw, 0, 32 ), 'until' => PHP_INT_MAX ];
        return $state;
    }

    $now = time();
    foreach ( (array) ( $raw['locks'] ?? [] ) as $scope => $lock ) {
        if ( is_array( $lock ) && (int) ( $lock['until'] ?? 0 ) > $now ) {
            $state['locks'][ (string) $scope ] = [
                'reason' => substr( (string) ( $lock['reason'] ?? '' ), 0, 32 ),
                'until'  => (int) $lock['until'],
            ];
        }
    }
    foreach ( (array) ( $raw['methods'] ?? [] ) as $scope => $method ) {
        if ( is_string( $method ) && preg_match( '/^[A-Z]{3,10}$/', $method ) ) {
            $state['methods'][ (string) $scope ] = $method;
        }
    }

    // Only the single purge has a page URL, and only next to a learned non-GET method.
    foreach ( (array) ( $raw['page'] ?? [] ) as $scope => $flag ) {
        if ( $flag && (string) $scope === 'single' && isset( $state['methods'][ (string) $scope ] ) ) {
            $state['page'][ (string) $scope ] = 1;
        }
    }

    // Generation mode carries the time of the last "invalidated" answer, so a flag that nothing
    // confirms any more expires on its own (the transient TTL alone cannot: every state write
    // renews it). Older plugin versions stored `true`: read as fresh, it ages from its next write.
    foreach ( (array) ( $raw['ns'] ?? [] ) as $scope => $flag ) {
        if ( $flag && in_array( (string) $scope, [ 'single', 'all' ], true ) ) {
            $at = (int) $flag > 1 ? min( (int) $flag, $now ) : $now;
            if ( $at > $now - DAY_IN_SECONDS ) {
                $state['ns'][ (string) $scope ] = $at;
            }
        }
    }

    foreach ( (array) ( $raw['probe'] ?? [] ) as $scope => $until ) {
        if ( (int) $until > $now ) {
            $state['probe'][ (string) $scope ] = (int) $until;
        }
    }

    // Configuration faults the administrator has to fix. Unlike a lock (1 hour) this is
    // remembered for a day, so the settings page can still explain WHY HTTP Purge keeps
    // falling back after the lock expired. A successful purge of that scope clears it.
    foreach ( (array) ( $raw['issue'] ?? [] ) as $scope => $issue ) {
        if ( is_array( $issue )
            && in_array( (string) $scope, [ 'single', 'all' ], true )
            && in_array( $issue['code'] ?? '', nppp_http_purge_config_codes(), true )
            && (int) ( $issue['at'] ?? 0 ) > $now - DAY_IN_SECONDS ) {
            $state['issue'][ (string) $scope ] = [ 'code' => (string) $issue['code'], 'at' => (int) $issue['at'] ];
        }
    }

    // Advisory about the queue status endpoint (Settings > Cache Status Path): what NPP
    // saw at the last Purge All. Remembered for a day, re-raised by the next Purge All.
    $hint = $raw['hint'] ?? null;
    if ( is_array( $hint )
        && in_array( $hint['code'] ?? '', nppp_http_purge_hint_codes(), true )
        && (int) ( $hint['at'] ?? 0 ) > $now - DAY_IN_SECONDS ) {
        $detail        = (string) ( $hint['detail'] ?? '' );
        $state['hint'] = [
            'code'   => (string) $hint['code'],
            'detail' => preg_match( '/^[a-z_]{1,16}$/', $detail ) ? $detail : '',
            'at'     => (int) $hint['at'],
        ];
    }

    return $state;
}

/**
 * Persists the endpoint state. Nothing left to remember removes the stored row.
 */
function nppp_http_purge_state_save( array $state ): void {
    $now = time();
    $ttl = 0;

    foreach ( $state['locks'] as $scope => $lock ) {
        // Clamp: a legacy lock carries PHP_INT_MAX and must never become permanent.
        $state['locks'][ $scope ]['until'] = min( (int) $lock['until'], $now + HOUR_IN_SECONDS );
        $ttl = max( $ttl, $state['locks'][ $scope ]['until'] - $now );
    }
    if ( ! empty( $state['methods'] ) || ! empty( $state['ns'] ) || ! empty( $state['issue'] ) || ! empty( $state['hint'] ) ) {
        $ttl = max( $ttl, DAY_IN_SECONDS );
    }

    foreach ( (array) ( $state['probe'] ?? [] ) as $until ) {
        $ttl = max( $ttl, (int) $until - $now );
    }

    if ( $ttl <= 0 ) {
        nppp_http_purge_state_reset();
        return;
    }

    nppp_http_purge_state_write( $state, $ttl );
}

/**
 * True when HTTP Purge must be skipped for $scope ('single' | 'all').
 * A connection-level ("*") lock blocks both scopes.
 */
function nppp_http_purge_locked( string $scope ): bool {
    $locks = nppp_http_purge_state()['locks'];
    return isset( $locks[ $scope ] ) || isset( $locks['*'] );
}

/**
 * Arms a lock for $scope ('single' | 'all' | '*').
 */
function nppp_http_purge_arm( string $scope, string $reason, int $ttl ): void {
    $state                    = nppp_http_purge_state();
    $state['locks'][ $scope ] = [ 'reason' => substr( $reason, 0, 32 ), 'until' => time() + max( 1, $ttl ) ];
    nppp_http_purge_state_save( $state );
}

/**
 * Module codes that mean "the nginx configuration is wrong" (nothing the plugin can
 * retry its way out of). They get a dedicated, actionable message.
 */
function nppp_http_purge_config_codes(): array {
    return [ 'key_mismatch', 'cache_unavailable' ];
}

/**
 * Remembers a configuration fault for $scope ('single' | 'all') for a day.
 */
function nppp_http_purge_issue_set( string $scope, string $code ): void {
    if ( ! in_array( $scope, [ 'single', 'all' ], true ) || ! in_array( $code, nppp_http_purge_config_codes(), true ) ) {
        return;
    }
    $state                    = nppp_http_purge_state();
    $state['issue'][ $scope ] = [ 'code' => $code, 'at' => time() ];
    nppp_http_purge_state_save( $state );
}

/**
 * Forgets the configuration fault of $scope once the endpoint answered properly.
 */
function nppp_http_purge_issue_clear( string $scope ): void {
    $state = nppp_http_purge_state();
    if ( ! isset( $state['issue'][ $scope ] ) ) {
        return;
    }
    unset( $state['issue'][ $scope ] );
    nppp_http_purge_state_save( $state );
}

/**
 * What to change in nginx for a configuration fault. Plain text on purpose: the notice
 * pipeline runs sanitize_text_field(), which would drop anything in angle brackets.
 *
 * @param string $scope 'single' | 'all'
 * @param string $code  'key_mismatch' | 'cache_unavailable'
 */
function nppp_http_purge_config_fix( string $scope, string $code ): string {
    if ( $code === 'key_mismatch' ) {
        if ( $scope === 'all' ) {
            return __( 'ngx_cache_purge generation keys are active (cache_purge_namespace / cache_purge_key), but the cache key of the Purge All location is not $cache_purge_key (key_mismatch). Fix: in the Purge All location bind the same cache_purge_key as in the cached location and set fastcgi_cache_key $cache_purge_key; then reload nginx.', 'fastcgi-cache-purge-and-preload-nginx' );
        }
        return __( 'ngx_cache_purge generation keys are active (cache_purge_namespace / cache_purge_key), but the cache key of the single purge location is not $cache_purge_key (key_mismatch). Fix: use exactly $cache_purge_key as the cache key everywhere: fastcgi_cache_key $cache_purge_key; in the cached location and fastcgi_cache_purge ZONE_NAME $cache_purge_key; in the purge location (with the same cache_purge_key binding), then reload nginx.', 'fastcgi-cache-purge-and-preload-nginx' );
    }
    if ( $scope === 'all' ) {
        return __( 'ngx_cache_purge found no usable cache zone for the Purge All location (cache_unavailable). Fix: set fastcgi_cache ZONE_NAME; in that location, using the keys_zone name from fastcgi_cache_path, then reload nginx.', 'fastcgi-cache-purge-and-preload-nginx' );
    }
    return __( 'ngx_cache_purge found no usable cache zone for the single purge location (cache_unavailable). Fix: name an existing zone (the keys_zone of fastcgi_cache_path) in the fastcgi_cache_purge directive and reload nginx. The nginx error log names the missing zone.', 'fastcgi-cache-purge-and-preload-nginx' );
}

/**
 * Persistent explanation for the settings page: why HTTP Purge falls back although
 * nobody saw an error. '' when there is nothing to fix.
 */
function nppp_http_purge_config_notice(): string {
    if ( ! nppp_http_purge_enabled() ) {
        return '';
    }
    $issues = nppp_http_purge_state()['issue'];
    $parts  = [];
    foreach ( [ 'single', 'all' ] as $scope ) {
        if ( isset( $issues[ $scope ] ) ) {
            $parts[] = sprintf(
                /* translators: 1: Single or All, 2: what to fix in nginx */
                __( 'HTTP PURGE %1$s: %2$s', 'fastcgi-cache-purge-and-preload-nginx' ),
                $scope === 'all' ? 'ALL' : 'SINGLE',
                nppp_http_purge_config_fix( $scope, $issues[ $scope ]['code'] )
            );
        }
    }
    if ( ! $parts ) {
        return '';
    }
    return implode( ' ', $parts ) . ' ' . __( 'Until fixed, NPP purges through the filesystem (slower).', 'fastcgi-cache-purge-and-preload-nginx' );
}

/**
 * Codes of the advisory about the queue status endpoint (see nppp_http_purge_queue_status_hint()).
 *   queue_blind  Purge All answered 202 (background queue) and no status path is set.
 *   queue_dead   same, a path is set but it does not answer like a status endpoint.
 *   gen_blind    generation mode (200 invalidated) and no status path is set.
 *   gen_dead     generation mode, a path is set but it does not answer.
 */
function nppp_http_purge_hint_codes(): array {
    return [ 'queue_blind', 'queue_dead', 'gen_blind', 'gen_dead' ];
}

/**
 * Remembers the advisory (one for the whole site). An unchanged advisory younger than
 * 6 hours causes no write.
 *
 * @param string $code   One of nppp_http_purge_hint_codes().
 * @param string $detail Failure reason from nppp_http_purge_queue_snapshot() ('' when none).
 */
function nppp_http_purge_hint_set( string $code, string $detail = '' ): void {
    if ( ! in_array( $code, nppp_http_purge_hint_codes(), true ) ) {
        return;
    }
    $detail = preg_match( '/^[a-z_]{1,16}$/', $detail ) ? $detail : '';

    $state = nppp_http_purge_state();
    $cur   = $state['hint'] ?? [];
    if ( ! empty( $cur )
        && $cur['code'] === $code
        && $cur['detail'] === $detail
        && ( time() - (int) $cur['at'] ) < 6 * HOUR_IN_SECONDS ) {
        return;
    }

    $state['hint'] = [ 'code' => $code, 'detail' => $detail, 'at' => time() ];
    nppp_http_purge_state_save( $state );
}

/**
 * Forgets the advisory once Purge All showed the queue / generation state can be observed
 * (or that no background queue is in play any more). Writes only when one is stored.
 */
function nppp_http_purge_hint_clear(): void {
    $state = nppp_http_purge_state();
    if ( empty( $state['hint'] ) ) {
        return;
    }
    $state['hint'] = [];
    nppp_http_purge_state_save( $state );
}

/**
 * Advisory for the Settings page, shown under the Cache Status Path field.
 *
 * Nginx's configuration cannot be read from PHP, but the Purge All answer reveals it: 202 means
 * the background queue is on, "invalidated" means generation mode. When the queue cannot be
 * observed the administrator is told what to set. The advisory is hidden while the field no
 * longer matches the situation it describes (the next Purge All re-checks it).
 *
 * @return array{level:string,text:string}|null level is 'warning' (data-affecting) or 'info'.
 */
function nppp_http_purge_queue_status_hint(): ?array {
    if ( ! nppp_http_purge_enabled() ) {
        return null;
    }

    $hint = nppp_http_purge_state()['hint'] ?? [];
    if ( empty( $hint ) ) {
        return null;
    }

    $has_url = nppp_http_purge_queue_status_url() !== '';
    $dead    = in_array( $hint['code'], [ 'queue_dead', 'gen_dead' ], true );
    if ( $dead !== $has_url ) {
        return null; // *_blind needs an empty field, *_dead a filled one
    }

    $reasons = [
        'unreachable' => __( 'the endpoint could not be reached', 'fastcgi-cache-purge-and-preload-nginx' ),
        'not_found'   => __( 'HTTP 404, the location does not exist in Nginx (or ngx_cache_purge is older than v4)', 'fastcgi-cache-purge-and-preload-nginx' ),
        'denied'      => __( 'access was denied (HTTP 401/403), check allow/deny of that location', 'fastcgi-cache-purge-and-preload-nginx' ),
        'not_status'  => __( 'the path is served by something other than a cache_purge_queue_status location', 'fastcgi-cache-purge-and-preload-nginx' ),
        'bad_reply'   => __( 'the reply was not a queue status document', 'fastcgi-cache-purge-and-preload-nginx' ),
    ];
    $reason = $reasons[ $hint['detail'] ] ?? $reasons['bad_reply'];

    switch ( $hint['code'] ) {
        case 'queue_blind':
            return [ 'level' => 'warning', 'text' => __( 'The last Purge All was accepted by Nginx as a background job (202), but no Cache Status Path is set, so NPP cannot see when the queue has finished. On a large cache the filesystem purge and the preload may start while Nginx is still deleting, and Nginx can then delete the freshly preloaded pages. Fix: add a cache_purge_queue_status location in Nginx (see Help > HTTP Purge) and enter its path here.', 'fastcgi-cache-purge-and-preload-nginx' ) ];
        case 'queue_dead':
            return [ 'level' => 'warning', 'text' => sprintf(
                /* translators: %s: why the status endpoint failed */
                __( 'The last Purge All was accepted by Nginx as a background job (202), but the configured Cache Status Path did not answer like a queue status endpoint: %s. NPP cannot see the queue, so the filesystem purge and the preload may start while Nginx is still deleting and the freshly preloaded pages can be deleted. Fix the location or the path; the next Purge All re-checks it.', 'fastcgi-cache-purge-and-preload-nginx' ),
                $reason
            ) ];
        case 'gen_dead':
            return [ 'level' => 'info', 'text' => sprintf(
                /* translators: %s: why the status endpoint failed */
                __( 'ngx_cache_purge generation mode is active, but the configured Cache Status Path did not answer like a queue status endpoint: %s. Purge All is not affected, but Status and Advanced may list files that Nginx has already invalidated and not yet deleted.', 'fastcgi-cache-purge-and-preload-nginx' ),
                $reason
            ) ];
        default: // gen_blind
            return [ 'level' => 'info', 'text' => __( 'ngx_cache_purge generation mode is active but no Cache Status Path is set. Purge All is not affected, but Status and Advanced may list files that Nginx has already invalidated and not yet deleted. Set the path of your cache_purge_queue_status location to hide them.', 'fastcgi-cache-purge-and-preload-nginx' ) ];
    }
}

/**
 * Methods the plugin may use besides GET (only the module's own PURGE by default).
 */
function nppp_http_purge_method_pool(): array {
    $pool = [ 'GET' ];
    foreach ( (array) apply_filters( 'nppp_http_purge_retry_methods', [ 'PURGE' ] ) as $m ) {
        $m = strtoupper( trim( (string) $m ) );
        if ( preg_match( '/^[A-Z]{3,10}$/', $m ) && ! in_array( $m, $pool, true ) ) {
            $pool[] = $m;
        }
    }
    return $pool;
}

/**
 * Request method learned for $scope (GET until the endpoint proved otherwise).
 */
function nppp_http_purge_method_for( string $scope ): string {
    $learned = nppp_http_purge_state()['methods'][ $scope ] ?? 'GET';
    if ( in_array( $learned, nppp_http_purge_method_pool(), true ) ) {
        return $learned;
    }

    // A method the module itself advertised (v4 405 Allow) is not in the pool; keep it.
    // PURGE stays pool-gated so the nppp_http_purge_retry_methods filter can still drop it.
    return ( $learned !== 'PURGE' && nppp_http_purge_is_custom_method( $learned ) ) ? $learned : 'GET';
}

/**
 * True when the learned method of $scope is sent to the page's own URL (inline PURGE setup)
 * instead of the purge endpoint path.
 */
function nppp_http_purge_page_target( string $scope ): bool {
    return ! empty( nppp_http_purge_state()['page'][ $scope ] );
}

/**
 * Remembers the working method for $scope, or forgets it again for GET. $page = the request went
 * to the page's own URL (inline PURGE setup): that target is remembered with the method.
 */
function nppp_http_purge_remember_method( string $scope, string $method, bool $page = false ): void {
    $state   = nppp_http_purge_state();
    $current = $state['methods'][ $scope ] ?? 'GET';
    $page    = $page && $method !== 'GET';

    if ( $current === $method && ! empty( $state['page'][ $scope ] ) === $page ) {
        return; // nothing changed, no write on the hot path
    }

    if ( $method === 'GET' ) {
        unset( $state['methods'][ $scope ] );
    } else {
        $state['methods'][ $scope ] = $method;
    }
    if ( $page ) {
        $state['page'][ $scope ] = 1;
    } else {
        unset( $state['page'][ $scope ] );
    }
    nppp_http_purge_state_save( $state );
}

/**
 * True when $scope ('single' | 'all') answered "invalidated" the last time it was used:
 * ngx_cache_purge v4 generation mode (cache_purge_key). The cache files carry
 * module-generated keys there, so the index / ripgrep / PHP scan layers cannot find
 * them and cannot finish a purge that HTTP did not complete.
 */
function nppp_http_purge_generation_mode( string $scope ): bool {
    return ! empty( nppp_http_purge_state()['ns'][ $scope ] );
}

/**
 * Remembers (or forgets) generation mode for $scope. Only an "invalidated" answer calls it with
 * $on = true, and it stores the time of that answer: a flag that is not confirmed again within a
 * day expires (see nppp_http_purge_state()). Writes only on change, plus one refresh per 6 hours
 * while the answers keep coming.
 */
function nppp_http_purge_remember_generation( string $scope, bool $on ): void {
    $state = nppp_http_purge_state();
    $now   = time();
    $seen  = (int) ( $state['ns'][ $scope ] ?? 0 );

    if ( $on ) {
        if ( $seen > 0 && ( $now - $seen ) < 6 * HOUR_IN_SECONDS ) {
            return;
        }
        $state['ns'][ $scope ] = $now;
    } else {
        if ( $scope === 'all' ) {
            nppp_state_delete( 'legacy_sweep' ); // leaving generation mode: the next episode cleans up again
        }
        if ( $seen === 0 ) {
            return;
        }
        unset( $state['ns'][ $scope ] );
    }
    nppp_http_purge_state_save( $state );
}

/**
 * Mode an HTTP purge outcome proves, or '' when it proves none.
 *   purged      200 from a synchronous purge                     -> 'sync'
 *   accepted    202 (cache_purge_background_queue on, Purge All) -> 'async'
 *   invalidated 200 from a generation namespace (cache_purge_key) -> 'invalidate'
 * "no_match" / "legacy_miss" are answered the same way in every mode, so they prove nothing.
 */
function nppp_http_purge_mode_from_outcome( string $outcome ): string {
    switch ( $outcome ) {
        case 'purged':
            return 'sync';
        case 'accepted':
            return 'async';
        case 'invalidated':
            return 'invalidate';
    }

    return '';
}

/**
 * Remembers the mode the last successful HTTP purge of $scope ('single' | 'all') ran in, for the
 * dashboard widget. Own option-backed row (nppp_st_http_purge_mode, swept on uninstall) so it is
 * independent of the 24 h endpoint state. Writes only on change, plus one refresh per 6 hours.
 *
 * $page = the request went to the page's own URL (inline "xxx_cache_purge PURGE" setup, see
 * nppp_http_purge_exchange()). Only the single purge can do that; Purge All always has its own location.
 * Rows written before this key existed have no 'page' key: their setup reads as unknown until the next write.
 */
function nppp_http_purge_remember_mode( string $scope, string $outcome, bool $page = false ): void {
    $mode = nppp_http_purge_mode_from_outcome( $outcome );
    if ( $mode === '' || ! in_array( $scope, [ 'single', 'all' ], true ) ) {
        return;
    }

    $page = $page && $scope === 'single';
    $rows = nppp_state_get( 'http_purge_mode' );
    $rows = is_array( $rows ) ? $rows : [];
    $now  = time();
    $cur  = isset( $rows[ $scope ] ) && is_array( $rows[ $scope ] ) ? $rows[ $scope ] : [];

    if ( ( $cur['mode'] ?? '' ) === $mode
        && array_key_exists( 'page', $cur ) && (bool) $cur['page'] === $page
        && abs( $now - (int) ( $cur['at'] ?? 0 ) ) < 6 * HOUR_IN_SECONDS
    ) {
        return;
    }

    $rows[ $scope ] = [ 'mode' => $mode, 'at' => $now, 'page' => $page ];
    nppp_state_set( 'http_purge_mode', $rows, 30 * DAY_IN_SECONDS );
}

/**
 * The HTTP Purge mode NPP last saw Nginx answer in, or null when none was observed yet.
 *
 * A single-URL "sync" proves nothing about Purge All (exact keys are always synchronous, even
 * when Purge All runs in the background queue), so it only counts when nothing else was seen.
 * Otherwise the newest observation wins.
 *
 * @return array{mode:string,scope:string,at:int}|null
 */
function nppp_http_purge_observed_mode(): ?array {
    $rows = nppp_state_get( 'http_purge_mode' );
    if ( ! is_array( $rows ) ) {
        return null;
    }

    $best     = null;
    $fallback = null;
    foreach ( [ 'all', 'single' ] as $scope ) {
        $row = isset( $rows[ $scope ] ) && is_array( $rows[ $scope ] ) ? $rows[ $scope ] : [];
        $m   = (string) ( $row['mode'] ?? '' );
        $at  = (int) ( $row['at'] ?? 0 );
        if ( $at <= 0 || ! in_array( $m, [ 'sync', 'async', 'invalidate' ], true ) ) {
            continue;
        }

        $found = [ 'mode' => $m, 'scope' => $scope, 'at' => $at ];
        if ( $scope === 'single' && $m === 'sync' ) {
            $fallback = $found;
        } elseif ( $best === null || $at > $best['at'] ) {
            $best = $found;
        }
    }

    return $best ?? $fallback;
}

/**
 * How the last successful single URL purge reached the module, for the dashboard widget:
 *   'inline'   "xxx_cache_purge PURGE" inside the cached location, the request went to the page's own URL
 *   'location' a dedicated purge location, the request went to the purge endpoint path
 *   ''         nothing observed yet (or a row from before the setup was recorded)
 * Purge All always has its own location, so only the single purge row can tell.
 */
function nppp_http_purge_observed_setup(): string {
    $rows = nppp_state_get( 'http_purge_mode' );
    $row  = is_array( $rows ) && isset( $rows['single'] ) && is_array( $rows['single'] ) ? $rows['single'] : [];

    if ( (int) ( $row['at'] ?? 0 ) <= 0 || ! array_key_exists( 'page', $row ) ) {
        return '';
    }

    return $row['page'] ? 'inline' : 'location';
}

/**
 * Translated label of a setup from nppp_http_purge_observed_setup() ('' for an unknown one).
 */
function nppp_http_purge_setup_label( string $setup ): string {
    switch ( $setup ) {
        case 'inline':
            return __( 'Inline PURGE', 'fastcgi-cache-purge-and-preload-nginx' );
        case 'location':
            return __( 'Dedicated location', 'fastcgi-cache-purge-and-preload-nginx' );
    }

    return '';
}

/**
 * Translated label of a mode from nppp_http_purge_observed_mode() ('' for an unknown one).
 */
function nppp_http_purge_mode_label( string $mode ): string {
    switch ( $mode ) {
        case 'sync':
            return __( 'Sync', 'fastcgi-cache-purge-and-preload-nginx' );
        case 'async':
            return __( 'Async Background Queue', 'fastcgi-cache-purge-and-preload-nginx' );
        case 'invalidate':
            return __( 'Invalidation (Generation)', 'fastcgi-cache-purge-and-preload-nginx' );
    }

    return '';
}

/**
 * True for a method token that is neither GET nor a standard HTTP verb: the module's
 * own purge method (PURGE, or whatever "xxx_cache_purge <method>" names).
 */
function nppp_http_purge_is_custom_method( string $m ): bool {
    return (bool) preg_match( '/^[A-Z]{3,10}$/', $m )
        && ! in_array( $m, [ 'GET', 'HEAD', 'POST', 'PUT', 'DELETE', 'PATCH', 'OPTIONS', 'TRACE', 'CONNECT', 'REFRESH' ], true );
}

/**
 * Should a GET answer that proves nothing (404 or a redirect) be followed by one probe
 * with the module's purge method? Not while a probe ran recently or GET is known to work.
 */
function nppp_http_purge_probe_due( string $scope, string $outcome, int $status ): bool {
    if ( $outcome !== 'not_found'
        && ! ( $outcome === 'unexpected' && $status >= 300 && $status < 400 )
    ) {
        return false;
    }

    return empty( nppp_http_purge_state()['probe'][ $scope ] );
}

/**
 * Suppresses PURGE probes for $scope for $ttl seconds. Rewrites the state at most once
 * per $ttl / 2, so a working endpoint costs no write on the hot path.
 */
function nppp_http_purge_probe_mark( string $scope, int $ttl ): void {
    $state = nppp_http_purge_state();
    $now   = time();

    if ( (int) ( $state['probe'][ $scope ] ?? 0 ) >= $now + intdiv( $ttl, 2 ) ) {
        return;
    }

    $state['probe'][ $scope ] = $now + $ttl;
    nppp_http_purge_state_save( $state );
}

/* ============================================================================
 * 3. Transport
 * ========================================================================= */

/**
 * host[:port] of $url the way a browser sends it in the Host header: the port is kept
 * only when it is not the default of the scheme. nginx's $host drops the port while
 * $http_host keeps it, so a cache key built from $http_host only matches when the
 * plugin sends the port as well.
 */
function nppp_http_purge_authority( string $url ): string {
    $p    = wp_parse_url( $url );
    $host = strtolower( (string) ( $p['host'] ?? '' ) );
    if ( $host === '' ) {
        return '';
    }

    $port    = isset( $p['port'] ) ? (int) $p['port'] : 0;
    $default = strtolower( (string) ( $p['scheme'] ?? '' ) ) === 'https' ? 443 : 80;

    return ( $port > 0 && $port !== $default ) ? $host . ':' . $port : $host;
}

/**
 * http_api_curl callback: applies the short connection timeout to our own
 * requests only (WordPress sets CONNECTTIMEOUT = overall timeout).
 *
 * @param resource|object $handle
 * @param array           $args
 */
function nppp_http_purge_curl_connect_timeout( $handle, $args = [] ): void {
    if ( ! is_array( $args ) || empty( $args['nppp_http_purge_connect_ms'] ) ) {
        return;
    }
    if ( ! is_resource( $handle ) && ! is_object( $handle ) ) {
        return;
    }
    if ( defined( 'CURLOPT_CONNECTTIMEOUT_MS' ) ) {
        @curl_setopt( $handle, CURLOPT_CONNECTTIMEOUT_MS, (int) $args['nppp_http_purge_connect_ms'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt
    }
}

/**
 * Sends one request and normalizes the outcome. Never throws.
 *
 * @return array{error:string,message:string,status:int,code:string,allow:string,body:string}
 *         error: '' (got a response) | 'timeout' (nginx alive but slow) | 'unreachable'
 */
function nppp_http_purge_fetch( string $method, string $url, int $timeout ): array {
    $out = [ 'error' => '', 'message' => '', 'status' => 0, 'code' => '', 'allow' => '', 'body' => '' ];

    add_action( 'http_api_curl', 'nppp_http_purge_curl_connect_timeout', 10, 3 );
    try {
        $response = wp_remote_request( $url, [
            'method'                     => $method,
            'timeout'                    => $timeout,
            'sslverify'                  => false,
            'redirection'                => 0,
            'limit_response_size'        => NPPP_HTTP_PURGE_BODY_LIMIT,
            'nppp_http_purge_connect_ms' => nppp_http_purge_connect_timeout_ms( $timeout ),
            'headers'                    => [
                'Host' => (string) apply_filters( 'nppp_http_purge_host_header', nppp_http_purge_authority( home_url() ) ),
            ],
        ] );
    } catch ( \Throwable $e ) {
        // "Never throws" is part of this function's contract: a misbehaving
        // http_api_* filter or transport must degrade to the filesystem fallback,
        // not abort a Purge All half way through.
        $response = new WP_Error( 'nppp_http_purge_exception', get_class( $e ) . ': ' . $e->getMessage() );
    } finally {
        remove_action( 'http_api_curl', 'nppp_http_purge_curl_connect_timeout', 10 );
    }

    if ( is_wp_error( $response ) ) {
        $out['message'] = substr( implode( ' | ', (array) $response->get_error_messages() ), 0, 160 );
        $out['error']   = nppp_http_purge_error_kind( $out['message'] );
        return $out;
    }

    $header = static function ( string $name ) use ( $response ): string {
        $v = wp_remote_retrieve_header( $response, $name );
        return is_array( $v ) ? (string) reset( $v ) : (string) $v;
    };

    $out['status'] = (int) wp_remote_retrieve_response_code( $response );
    $out['allow']  = preg_match( '/^[A-Za-z, -]{1,64}$/', $header( 'allow' ) ) ? $header( 'allow' ) : '';
    $out['body']   = substr( (string) wp_remote_retrieve_body( $response ), 0, NPPP_HTTP_PURGE_BODY_LIMIT );

    $code = $header( 'cache-purge-code' );
    if ( $code === '' && isset( $out['body'][0] ) && $out['body'][0] === '{' ) {
        // A proxy may strip unknown headers; the v4 JSON body repeats the code.
        $json = json_decode( $out['body'], true );
        $code = ( is_array( $json ) && isset( $json['code'] ) && is_string( $json['code'] )
                  && in_array( $json['code'], nppp_http_purge_known_codes(), true ) ) ? $json['code'] : '';
    }
    $out['code'] = preg_match( '/^[a-z_]{1,32}$/', $code ) ? $code : ( $code === '' ? '' : 'invalid' );

    return $out;
}

/**
 * Splits a transport failure into "slow but alive" and "cannot connect".
 *
 *   "Operation timed out ..."        nginx accepted the request and is still
 *                                    working (large cache, slow storage): alive.
 *   "Connection timed out ...",
 *   "Resolving timed out ...",
 *   refused / no route / DNS / TLS:  endpoint not reachable: a firewall that
 *                                    drops packets must not be mistaken for a
 *                                    slow healthy server.
 */
function nppp_http_purge_error_kind( string $message ): string {
    $m = strtolower( $message );

    if ( preg_match( '/(connection|connect|resolving|resolve)[a-z ]* tim(ed? ?out|eout)/', $m ) ) {
        return 'unreachable';
    }
    if ( strpos( $m, 'timed out' ) !== false || strpos( $m, 'timeout' ) !== false ) {
        return 'timeout';
    }

    return 'unreachable';
}

/**
 * Result codes defined by the v4 module (docs/HTTP_RESPONSES.md).
 */
function nppp_http_purge_known_codes(): array {
    return [
        'purged', 'no_match', 'accepted', 'invalidated', 'status',
        'refresh_complete', 'refresh_incomplete', 'invalid_selector', 'empty_selector', 'invalid_cursor',
        'access_denied', 'method_not_allowed', 'cache_unavailable', 'key_mismatch',
        'delete_failed', 'scan_failed', 'internal_error',
    ];
}

/* ============================================================================
 * 4. Classification (pure: no I/O, no WordPress calls except the opt-out filter)
 * ========================================================================= */

/**
 * v2/v3 bodies always carry the key: "Key : ..." (v2), "Key: ..." (v3 html/text),
 * {"Key": ...} (v3 json) or <Key> (v3 xml). A 200 without Cache-Purge-Code and
 * without that marker is some other page, not a purge.
 */
function nppp_http_purge_legacy_body_ok( string $body, string $expect = '' ): bool {
    if ( ! apply_filters( 'nppp_http_purge_verify_legacy_body', true ) ) {
        return true;
    }
    if ( trim( $body ) === '' ) {
        return false; // An empty unrelated 200 is not evidence of a purge.
    }
    if ( ! preg_match( '/"Key"\s*:\s*"|<Key>|(?:^|>)Key\s?:/m', $body ) ) {
        return false;
    }

    // The marker alone also matches ordinary pages ("<li>Key: ...", inline JSON with a
    // "Key" property). v2/v3 echo the cache key they built, and that key contains the
    // path of the page, so a genuine module answer for this URL contains the path too.
    // $expect is '' when the key is decode-ambiguous (nginx echoes the decoded form) or
    // when there is no single page path (Purge All).
    return $expect === '' || strpos( $body, $expect ) !== false;
}

/**
 * Maps a response to an outcome.
 *
 * Outcomes: purged, invalidated, no_match, legacy_miss, accepted, bad_selector,
 *           busy, not_found, server_error (no lock) | denied, method, foreign,
 *           wrong_endpoint, config, internal, unexpected (lock).
 *
 * @param string $scope 'single' | 'all'
 * @param array  $res   status:int, code:string (Cache-Purge-Code or ''), body:string,
 *                      expect:string (optional, page path a v2/v3 body must echo; '' = no check)
 */
function nppp_http_purge_classify( string $scope, array $res ): string {
    $status = (int) $res['status'];
    $code   = (string) $res['code'];

    // v4: the module's own result catalog is authoritative.
    switch ( $code ) {
        case 'purged':
            return ( $status === 200 || $status === 204 ) ? 'purged' : 'unexpected';
        case 'no_match':
            return ( $status === 200 || $status === 204 ) ? 'no_match' : 'unexpected';
        case 'invalidated':
            return ( $status === 200 || $status === 204 ) ? 'invalidated' : 'unexpected';
        case 'accepted':
            if ( $status !== 202 ) {
                return 'unexpected';
            }
            // Exact-key purges are always synchronous: a 202 from the SINGLE endpoint
            // means it is bound to a wildcard / purge_all location.
            return $scope === 'single' ? 'wrong_endpoint' : 'accepted';
        case 'status':
        case 'refresh_complete':
        case 'refresh_incomplete':
        case 'invalid_cursor':
            return 'wrong_endpoint'; // the location is bound to the status or REFRESH handler
        case 'invalid_selector':
        case 'empty_selector':   // module >= 4.0.4: an expression that expands to nothing never widens to the namespace
            return 'bad_selector';
        case 'access_denied':
            return 'denied';
        case 'method_not_allowed':
            return 'method';
        case 'cache_unavailable':
        case 'key_mismatch':
            return 'config';
        case 'delete_failed':
        case 'scan_failed':
            return 'server_error';
        case 'internal_error':
            return 'internal';
    }

    // Unknown (future) module code: never claim success on something unrecognised.
    if ( $code !== '' ) {
        return 'unexpected';
    }

    // v2 / v3 (and anything that is not the module): HTTP status table.
    switch ( true ) {
        case $status === 200:
            return nppp_http_purge_legacy_body_ok( (string) $res['body'], (string) ( $res['expect'] ?? '' ) ) ? 'purged' : 'foreign';
        case $status === 202:
            return $scope === 'single' ? 'wrong_endpoint' : 'accepted';   // v3 background queue
        case $status === 204:
            return 'foreign';    // the module only answers 204 together with Cache-Purge-Code
        case $status === 400 || $status === 414 || $status === 431:
            return 'bad_selector';
        case $status === 403:
            return 'denied';
        case $status === 404:
            return 'not_found';  // v2.3 miss, v3 miss with legacy_status off, or no such location
        case $status === 405:
            return 'method';
        case $status === 412:
            // Exact purge: v2.5/v3 miss. A Purge All endpoint never answers a miss,
            // so 412 there means it is wired to a single-key purge location.
            return $scope === 'all' ? 'wrong_endpoint' : 'legacy_miss';
        case $status === 429:
            return 'busy';
        case $status === 500:
            return 'server_error';
        case $status === 502 || $status === 503 || $status === 504:
            return 'internal';
    }

    return 'unexpected';
}

/**
 * Why nginx and the cache file may NOT agree on the key for $url ('' = they do).
 *
 * nginx builds the key from $1 of the location regex, which is the DECODED and
 * normalized uri, while the cache file holds the raw $request_uri. They differ
 * for percent-encoding, merged slashes and dot segments, so an answer there only
 * says something about the key nginx built, not about the page's own entry:
 *   - a "miss" does not mean "the page is not cached";
 *   - a "purged" does not mean "the page is gone" (/p/%41/ deletes /p/A/).
 * A percent sign in the QUERY is ambiguous too: nginx passes $args through raw, but the
 * HTTP API rewrites the query before it is sent (WordPress' bundled Requests upper-cases
 * hex, %d9 -> %D9, and decodes unreserved escapes, %41 -> A), so the key nginx builds is
 * no longer the page's own key.
 */
function nppp_http_purge_key_ambiguity_reason( string $url ): string {
    $path  = (string) wp_parse_url( $url, PHP_URL_PATH );
    $query = (string) wp_parse_url( $url, PHP_URL_QUERY );

    if ( strpos( $path, '%' ) !== false ) {
        return 'percent-encoded path';
    }
    if ( preg_match( '/[^\x20-\x7E]/', $path . $query ) ) {
        return 'non-ASCII characters';
    }
    if ( preg_match( '/[^A-Za-z0-9\-._~!$&\'()*+,;=:@\/?]/', $query ) ) {
        return 'query characters rewritten by the HTTP client';
    }
    if ( strpos( $path, '//' ) !== false ) {
        return 'repeated slashes';
    }
    if ( strpos( $path, '\\' ) !== false ) {
        return 'backslash';
    }
    if ( preg_match( '#(?:^|/)\.{1,2}(?:/|$)#', $path ) ) {
        return 'dot segments';
    }

    return '';
}

/**
 * Why a "miss" cannot be trusted for $url ('' = it can): key ambiguity first,
 * then host and scheme (see below).
 */
function nppp_http_purge_untrusted_miss_reason( string $url, string $purge_url = '' ): string {
    $reason = nppp_http_purge_key_ambiguity_reason( $url );
    if ( $reason !== '' ) {
        return $reason;
    }

    // The key holds $host and (normally) $scheme of the PURGE request. The plugin
    // sends Host: <home_url host> and takes the scheme from the purge origin, not
    // from $url, so another host (multisite, www alias) or scheme (Custom Base URL
    // over http for an https site) builds a key that can never match the page.
    $host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
    $home = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
    if ( $host !== '' && $home !== '' && $host !== $home ) {
        return 'host differs from the Host header sent to nginx';
    }
    if ( $purge_url !== '' ) {
        $from = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
        $to   = strtolower( (string) wp_parse_url( $purge_url, PHP_URL_SCHEME ) );
        if ( $from !== '' && $to !== '' && $from !== $to ) {
            return 'scheme differs from the purge request';
        }
    }

    return '';
}

/**
 * Why a "purged" / "invalidated" answer cannot be trusted for $url ('' = it can).
 *
 * The cache key normally holds $scheme of the PURGE request, and the plugin takes the
 * scheme from the purge origin, not from $url. With a Custom Base URL on another
 * scheme (http://127.0.0.1 for an https site) nginx deleted the OTHER scheme's entry
 * and the page's own entry stays cached.
 */
function nppp_http_purge_scheme_reason( string $url, string $purge_url ): string {
    $from = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
    $to   = strtolower( (string) wp_parse_url( $purge_url, PHP_URL_SCHEME ) );

    return ( $from !== '' && $to !== '' && $from !== $to ) ? 'scheme differs from the purge request' : '';
}

/**
 * The module turns any key ending in "*" into a wildcard purge, and nginx
 * decodes "%2A" before the key is built. Such a URL must never be sent.
 */
function nppp_http_purge_is_wildcard_url( string $url ): bool {
    $path  = (string) wp_parse_url( $url, PHP_URL_PATH );
    $query = (string) wp_parse_url( $url, PHP_URL_QUERY );
    $tail  = $path . ( $query !== '' ? '?' . $query : '' );

    return (bool) preg_match( '/(?:\*|%2a)$/i', $tail );
}

/* ============================================================================
 * 5. Exchange: request, classify, retry with the module's method, lock, log
 * ========================================================================= */

/**
 * Runs one purge exchange for $scope and returns the final result.
 *
 * Flow: send (learned method or GET) -> classify. When the answer shows that the
 * endpoint wants the module's own method (405 with Allow: PURGE, or a "200" that
 * is really the site page because the module is bound to PURGE inline) the
 * request is repeated once with that method and the working method is
 * remembered. Failures arm the matching lock and write one log line.
 *
 * Inline setup. With "fastcgi_cache_purge PURGE" inside the cached location there is no purge endpoint: the
 * module builds the cache key from the URI of the request it receives, so a PURGE sent to
 * <origin>/<single path>/<page> purges the key of THAT path (the junk entry the GET probe created there) and
 * answers "purged" while the page itself stays cached. $page_url is the page's own URL on the purge origin;
 * a non-GET request goes there, and only when the answer to the endpoint path showed that the path falls
 * through to the site (404 / redirect / foreign page). A module that answered with its own 405 keeps getting the
 * endpoint path (dedicated location configured for PURGE). The target is remembered with the method.
 *
 * @param string $page_url The page's own URL on the purge origin ('' = never use it).
 * @return array{outcome:string,status:int,code:string,message:string,allow:string,method:string,page:bool}
 */
function nppp_http_purge_exchange( string $scope, string $url, int $timeout, string $expect = '', string $page_url = '' ): array {
    $pool   = nppp_http_purge_method_pool();
    $method = nppp_http_purge_method_for( $scope );
    $tried  = [];
    $first  = null;
    $page   = $page_url !== '' && $method !== 'GET' && nppp_http_purge_page_target( $scope );
    $own    = false;

    do {
        $tried[] = $method;
        $own     = $page && $method !== 'GET';
        $res     = nppp_http_purge_fetch( $method, $own ? $page_url : $url, $timeout );

        if ( $res['error'] !== '' ) {
            $outcome = $res['error'];
            break;
        }

        $res['expect'] = $expect;
        $outcome = nppp_http_purge_classify( $scope, $res );
        $next    = '';
        $page    = false;

        if ( $first === null ) {
            $first = [ 'outcome' => $outcome, 'res' => $res, 'method' => $method, 'own' => $own ];
        }

        if ( $outcome === 'method' || $outcome === 'foreign' ) {
            $allowed    = $outcome === 'method'
                ? array_map( 'trim', explode( ',', strtoupper( $res['allow'] ) ) )
                : $pool;
            $candidates = $pool;

            // A 405 written by the module itself (Cache-Purge-Code) lists the configured
            // purge method in Allow, possibly a custom name ("xxx_cache_purge MYPURGE").
            // The Allow list of a foreign 405 is arbitrary and never trusted beyond the pool.
            if ( $outcome === 'method' && $res['code'] === 'method_not_allowed' ) {
                foreach ( $allowed as $m ) {
                    if ( nppp_http_purge_is_custom_method( $m ) && ! in_array( $m, $candidates, true ) ) {
                        $candidates[] = $m;
                    }
                }
            }

            foreach ( $candidates as $candidate ) {
                if ( ! in_array( $candidate, $tried, true ) && in_array( $candidate, $allowed, true ) ) {
                    $next = $candidate;
                    break;
                }
            }

            // A foreign page (the endpoint path fell through to the site) means nothing is bound to that path:
            // an inline PURGE location, if any, lives on the page's own URL.
            $page = $outcome === 'foreign' && $next !== '' && $next !== 'GET' && $page_url !== '';
        } elseif ( $method === 'GET' && count( $tried ) === 1
            && nppp_http_purge_probe_due( $scope, $outcome, (int) $res['status'] )
        ) {
            // A GET answer that proves nothing (404, redirect) can come from an inline
            // "xxx_cache_purge PURGE" location: the module only reacts to its own method and
            // hands every GET to the origin (v3 purge-only: bare 404). Try the pool's purge
            // method once, then stay quiet for 6 hours.
            nppp_http_purge_probe_mark( $scope, 6 * HOUR_IN_SECONDS );
            foreach ( $pool as $candidate ) {
                if ( $candidate !== 'GET' ) {
                    $next = $candidate;
                    break;
                }
            }
            $page = $next !== '' && $page_url !== '';
        }

        if ( $next === '' || count( $tried ) >= 2 ) {
            break;
        }
        $method = $next;
    } while ( true );

    // The page's own URL answered like any other page of the site (no module header or body): nothing there is
    // bound to PURGE, so the answer says nothing about the endpoint. Report what the endpoint itself answered
    // (the first attempt) instead of a failure the page caused (a redirect, a 5xx from PHP, a 405 from a WAF).
    // The module's own answers (purged, miss, 403 denied) and transport errors are always kept.
    if ( $own && $first !== null && $res['error'] === '' && $res['code'] === ''
        && ! in_array( $outcome, [ 'purged', 'legacy_miss', 'denied' ], true )
    ) {
        $outcome = $first['outcome'];
        $res     = $first['res'];
        $method  = $first['method'];
        $own     = $first['own'];
    }

    $result = [
        'outcome' => $outcome,
        'status'  => (int) $res['status'],
        'code'    => (string) $res['code'],
        'message' => (string) $res['message'],
        'allow'   => (string) $res['allow'],
        'method'  => $method,
        'page'    => $own,
        'body'    => (string) $res['body'],
    ];

    if ( in_array( $outcome, [ 'purged', 'invalidated', 'no_match', 'legacy_miss', 'accepted' ], true ) ) {
        nppp_http_purge_issue_clear( $scope );
        nppp_http_purge_remember_method( $scope, $method, $own );
        if ( $method === 'GET' ) {
            nppp_http_purge_probe_mark( $scope, DAY_IN_SECONDS ); // GET works: no probe needed for a while
        }
        // Only a location bound to a generation namespace answers "invalidated"; every other
        // outcome, "accepted" (202) included, comes from one that is not, so it ends generation
        // mode for this scope at once (ngx_cache_purge answers 202 only without a namespace).
        nppp_http_purge_remember_generation( $scope, $outcome === 'invalidated' );
        nppp_http_purge_remember_mode( $scope, $outcome, $own );
    } else {
        nppp_http_purge_report_failure( $scope, $url, $timeout, $result );
    }

    /**
     * Fires after every HTTP purge exchange (diagnostics, tests, metrics).
     */
    do_action( 'nppp_http_purge_result', $scope, $outcome, $url, $result['status'], $result['code'] );

    return $result;
}

/**
 * Arms the lock for a failed outcome and writes one log line (log only, never a
 * dashboard notice: the filesystem result is what the admin sees).
 */
function nppp_http_purge_report_failure( string $scope, string $url, int $timeout, array $r ): void {
    $outcome = $r['outcome'];
    $label   = $scope === 'all' ? 'ALL' : 'SINGLE';
    $shown   = nppp_http_purge_log_target( $scope === 'all' ? 'all' : 'single' );
    $status  = $r['status'];

    // Outcomes that are expected module behaviour: no lock, no noise.
    if ( in_array( $outcome, [ 'not_found', 'busy', 'server_error', 'bad_selector' ], true ) ) {
        if ( $outcome === 'bad_selector' ) {
            nppp_display_admin_notice( 'info', sprintf(
                /* translators: 1: Single or All, 2: purge URL */
                __( 'INFO HTTP PURGE %1$s: nginx rejected the request for %2$s as invalid or too long (400). Falling back to filesystem purge for this URL only; HTTP Purge stays enabled.', 'fastcgi-cache-purge-and-preload-nginx' ),
                $label, $shown
            ), true, false );
        } elseif ( $outcome === 'busy' ) {
            nppp_display_admin_notice( 'info', sprintf(
                /* translators: 1: Single or All, 2: purge URL */
                __( 'INFO HTTP PURGE %1$s: %2$s answered 429 (rate limited). Falling back to filesystem purge; HTTP Purge stays enabled.', 'fastcgi-cache-purge-and-preload-nginx' ),
                $label, $shown
            ), true, false );
        } elseif ( $outcome === 'server_error' ) {
            nppp_display_admin_notice( 'info', sprintf(
                /* translators: 1: Single or All, 2: purge URL, 3: HTTP status */
                __( 'INFO HTTP PURGE %1$s: %2$s reported a server-side error (%3$d); some files may already be deleted. Falling back to filesystem purge.', 'fastcgi-cache-purge-and-preload-nginx' ),
                $label, $shown, $status
            ), true, false );
        }
        return;
    }

    if ( $outcome === 'timeout' ) {
        if ( $scope === 'all' ) {
            return; // nppp_http_purge_all() waits for nginx and reports what it saw
        }
        nppp_display_admin_notice( 'error', sprintf(
            /* translators: 1: Single or All, 2: purge URL, 3: timeout in seconds */
            __( 'INFO HTTP PURGE %1$s: The cache purge request to %2$s timed out after %3$d second(s). Nginx is probably still working (large cache or slow storage). Falling back to direct filesystem purge (It may now race with the still-running nginx operation). Raise the timeout via the "nppp_http_purge_timeout" filter for large caches or FUSE/network storage.', 'fastcgi-cache-purge-and-preload-nginx' ),
            $label, $shown, $timeout
        ), true, false );
        return;
    }

    // From here on the endpoint is considered broken: pick scope and duration.
    $lock_scope = $scope;
    $ttl        = HOUR_IN_SECONDS;

    if ( $outcome === 'unreachable' ) {
        $lock_scope = '*';
        $ttl        = 15 * MINUTE_IN_SECONDS;
    } elseif ( $outcome === 'internal' ) {
        $ttl = 5 * MINUTE_IN_SECONDS;
    } elseif ( $outcome === 'unexpected'
        && ( ( $status >= 300 && $status < 400 ) || $status === 401 || $status === 407 ) ) {
        $lock_scope = '*'; // redirect or authentication in front of nginx: affects every endpoint
    }

    $ttl = max( 60, (int) apply_filters( 'nppp_http_purge_lock_ttl', $ttl, $outcome, $scope ) );
    nppp_http_purge_arm( $lock_scope, $outcome === 'unexpected' ? (string) $status : $outcome, $ttl );
    $minutes = (int) ceil( $ttl / 60 );

    switch ( $outcome ) {
        case 'unreachable':
            nppp_display_admin_notice( 'error', sprintf(
                /* translators: 1: Single or All, 2: purge URL, 3: transport error, 4: minutes */
                __( 'ERROR HTTP PURGE %1$s: Connection to %2$s failed (%3$s). HTTP Purge disabled for %4$d minute(s). Falling back to direct filesystem purge. Check that the purge endpoint is reachable (DNS, firewall, proxy).', 'fastcgi-cache-purge-and-preload-nginx' ),
                $label, $shown, nppp_http_purge_log_reason( (string) $r['message'] ), $minutes
            ), true, false );
            break;

        case 'denied':
            nppp_display_admin_notice( 'error', sprintf(
                /* translators: 1: Single or All, 2: purge URL, 3: minutes */
                __( 'ERROR HTTP PURGE %1$s: Access denied (403) to %2$s. Your server IP is not in the Nginx "from" whitelist. HTTP Purge disabled for %3$d minute(s). Check the allow/deny directives in the matching Nginx purge location block.', 'fastcgi-cache-purge-and-preload-nginx' ),
                $label, $shown, $minutes
            ), true, false );
            break;

        case 'method':
            nppp_display_admin_notice( 'error', sprintf(
                /* translators: 1: Single or All, 2: purge URL, 3: Allow header, 4: minutes */
                __( 'ERROR HTTP PURGE %1$s: %2$s rejected the request method (405, Allow: %3$s). Use a dedicated purge location that accepts GET, or allow the PURGE method. HTTP Purge disabled for %4$d minute(s). Falling back to direct filesystem purge.', 'fastcgi-cache-purge-and-preload-nginx' ),
                $label, $shown, $r['allow'] !== '' ? $r['allow'] : '-', $minutes
            ), true, false );
            break;

        case 'foreign':
            nppp_display_admin_notice( 'error', sprintf(
                /* translators: 1: Single or All, 2: purge URL, 3: minutes */
                __( 'ERROR HTTP PURGE %1$s: %2$s answered, but the response does not come from ngx_cache_purge (it looks like a regular page), so nothing was purged. The purge location is missing or falls through to the site. HTTP Purge disabled for %3$d minute(s). Falling back to direct filesystem purge.', 'fastcgi-cache-purge-and-preload-nginx' ),
                $label, $shown, $minutes
            ), true, false );
            break;

        case 'wrong_endpoint':
            nppp_display_admin_notice( 'error', sprintf(
                /* translators: 1: Single or All, 2: purge URL, 3: HTTP status, 4: minutes */
                __( 'ERROR HTTP PURGE %1$s: %2$s answered %3$d but it is wired to a different ngx_cache_purge handler (status, REFRESH, exact-key purge, or a wildcard / purge_all location answering the single endpoint), not to this purge type. HTTP Purge disabled for %4$d minute(s). Check the Purge Path settings and the Nginx location block.', 'fastcgi-cache-purge-and-preload-nginx' ),
                $label, $shown, $status, $minutes
            ), true, false );
            break;

        case 'config':
            nppp_http_purge_issue_set( $scope, (string) $r['code'] );
            nppp_display_admin_notice( 'error', sprintf(
                /* translators: 1: Single or All, 2: purge URL, 3: what to fix in nginx (names the module code), 4: minutes */
                __( 'ERROR HTTP PURGE %1$s: %2$s answered 500. %3$s HTTP Purge is retried in %4$d minute(s); until then the filesystem purge is used.', 'fastcgi-cache-purge-and-preload-nginx' ),
                $label, $shown, nppp_http_purge_config_fix( $scope, (string) $r['code'] ), $minutes
            ), true, false );
            break;

        case 'internal':
            nppp_display_admin_notice( 'error', sprintf(
                /* translators: 1: Single or All, 2: purge URL, 3: HTTP status, 4: minutes */
                __( 'ERROR HTTP PURGE %1$s: %2$s answered %3$d (internal or upstream error). HTTP Purge paused for %4$d minute(s). Falling back to direct filesystem purge. Check the Nginx error log.', 'fastcgi-cache-purge-and-preload-nginx' ),
                $label, $shown, $status, $minutes
            ), true, false );
            break;

        default: // unexpected
            nppp_display_admin_notice( 'error', sprintf(
                /* translators: 1: Single or All, 2: HTTP status, 3: purge URL, 4: minutes */
                __( 'ERROR HTTP PURGE %1$s: Unexpected response %2$d from %3$s. HTTP Purge disabled for %4$d minute(s). Verify your Purge Path or Custom Base URL settings.', 'fastcgi-cache-purge-and-preload-nginx' ),
                $label, $status, $shown, $minutes
            ), true, false );
    }
}

/* ============================================================================
 * 6. Completion proof for Purge All (202 accepted, and a cross-check for 200)
 * ========================================================================= */

/**
 * Cache directory from the plugin settings ('' when unknown).
 */
function nppp_http_purge_cache_path(): string {
    $s = get_option( 'nginx_cache_settings', [] );
    $p = ( is_array( $s ) && ! empty( $s['nginx_cache_path'] ) ) ? (string) $s['nginx_cache_path'] : '';

    return $p !== '' ? rtrim( $p, '/' ) : '';
}

/**
 * Is there a cache file in $path that entered the directory before $since?
 *
 * ctime, never mtime: nginx sets a cache file's mtime to the upstream
 * Last-Modified, so a file written a second ago can look years old, while ctime is
 * the moment the file landed in the directory and cannot be set backwards. Files
 * of the same second as the purge are ignored on purpose (live traffic refills).
 * Only 32-hex file names under 1-2 hex-char level directories are looked at; the
 * plugin's tmp directory is never entered. Stops at the first old file.
 *
 * @return bool|null true: old file present | false: none | null: cannot tell
 *                   (missing / unreadable directory, open_basedir)
 */
function nppp_http_purge_has_entries_before( string $path, int $since ): ?bool {
    if ( $path === '' || ! @is_dir( $path ) ) {
        return null;
    }

    clearstatcache( true );
    $stack = [ $path ];
    $blind = false;

    while ( $stack ) {
        $dir = array_pop( $stack );
        $h   = @opendir( $dir );
        if ( $h === false ) {
            $blind = true;
            continue;
        }
        while ( ( $name = readdir( $h ) ) !== false ) {
            if ( $name === '.' || $name === '..' ) {
                continue;
            }
            $full = $dir . '/' . $name;
            if ( preg_match( '/^[0-9a-f]{32}$/', $name ) ) {
                $ct = @filectime( $full ); // false: vanished meanwhile, which is the goal
                if ( $ct !== false && $ct < $since ) {
                    closedir( $h );
                    return true;
                }
            } elseif ( preg_match( '/^[0-9a-f]{1,2}$/i', $name ) && @is_dir( $full ) && ! is_link( $full ) ) {
                $stack[] = $full;
            }
        }
        closedir( $h );
    }

    return $blind ? null : false;
}

/**
 * True when nginx said "done" but the plugin's own cache still holds files older
 * than the request: another cache zone was purged, or a delete failed silently.
 */
function nppp_http_purge_leftover( int $since ): bool {
    if ( ! apply_filters( 'nppp_http_purge_verify_empty', true ) ) {
        return false;
    }

    return nppp_http_purge_has_entries_before( nppp_http_purge_cache_path(), $since ) === true;
}

/**
 * Deletes the cache files that carry a pre-generation (legacy) KEY: line.
 *
 * ngx_cache_purge v4 leaves them on purpose once a location is bound to cache_purge_key: that location
 * builds p4 keys, never asks for the old file again, and the namespace sweep only removes generation
 * files (module MIGRATION.md: legacy files "remain for core expiry or an explicit legacy cleanup").
 * This is that cleanup. A cache file is named md5(key), so a file at a legacy path can only ever be
 * rewritten with the same legacy key, never with a p4 one: nothing the module still serves is touched.
 *
 * Conservative on purpose: a file is deleted only when its KEY: line was read and does not start with
 * "p4:". No KEY: line, an unreadable file, a symlink, a non 32-hex name (nginx temp files) and anything
 * outside the 1-2 hex-char shard directories are left alone.
 *
 * @return array{deleted:int,failed:int,blind:bool}|null null: the cache directory itself is missing
 */
function nppp_http_purge_sweep_legacy_keys( string $path ): ?array {
    if ( $path === '' || ! @is_dir( $path ) ) {
        return null;
    }

    $stack   = [ $path ];
    $deleted = 0;
    $failed  = 0;
    $blind   = false;

    while ( $stack ) {
        $dir = array_pop( $stack );
        $h   = @opendir( $dir );
        if ( $h === false ) {
            $blind = true;
            continue;
        }
        while ( ( $name = readdir( $h ) ) !== false ) {
            if ( $name === '.' || $name === '..' ) {
                continue;
            }
            $full = $dir . '/' . $name;
            if ( preg_match( '/^[0-9a-f]{32}$/', $name ) ) {
                if ( is_link( $full ) ) {
                    continue;
                }
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Read-only 4 KB header probe of an nginx cache file; WP_Filesystem cannot do a partial read and its uploads-rooted API is not meant for the nginx cache path.
                $f = @fopen( $full, 'rb' );
                if ( $f === false ) {
                    if ( file_exists( $full ) ) {
                        $blind = true; // present but unreadable (other owner / mode): cannot be judged, retried daily
                    }
                    continue; // else it vanished meanwhile (nginx removed it)
                }
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Bounded 4 KB read of the cache file header, see fopen above.
                $head = (string) @fread( $f, 4096 );
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the handle opened above.
                fclose( $f );
                // First KEY: line of the file; "p4:" right after it is the generation envelope.
                if ( ! preg_match( '/^KEY: (p4:)?/m', $head, $m ) || ( $m[1] ?? '' ) !== '' ) {
                    continue;
                }
                // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Return value is needed to count deleted/failed entries; wp_delete_file() has no return value before WP 6.7 and applies a path filter.
                if ( @unlink( $full ) ) {
                    $deleted++;
                } elseif ( file_exists( $full ) ) {
                    $failed++;
                }
            } elseif ( preg_match( '/^[0-9a-f]{1,2}$/i', $name ) && @is_dir( $full ) && ! is_link( $full ) ) {
                $stack[] = $full;
            }
        }
        closedir( $h );
    }

    return [ 'deleted' => $deleted, 'failed' => $failed, 'blind' => $blind ]; // blind: a shard directory was unreadable
}

/**
 * One legacy-key cleanup per generation-mode episode, run by the Purge All that first answers
 * "invalidated". Later ones skip it for free (one option read); the marker is dropped again by
 * nppp_http_purge_remember_generation() when the endpoint answers outside generation mode, so a
 * later move back and forth runs it again. Never changes the Purge All result: it already succeeded.
 */
function nppp_http_purge_legacy_sweep_once(): void {
    if ( ! apply_filters( 'nppp_http_purge_sweep_legacy_keys', true ) || nppp_state_get( 'legacy_sweep' ) !== null ) {
        return;
    }

    $path = nppp_http_purge_cache_path();
    $r    = nppp_http_purge_sweep_legacy_keys( $path );
    if ( $r === null ) {
        return; // no cache directory to look at: try again with the next Purge All
    }

    // A refused delete or an unreadable shard (read-only mount, other owner) is retried at most once a day,
    // not on every Purge All.
    // The marker also keeps the result for the Status card and the Advanced tab notice.
    nppp_state_set(
        'legacy_sweep',
        [ 'at' => time(), 'deleted' => $r['deleted'], 'failed' => $r['failed'], 'blind' => $r['blind'] ],
        ( $r['failed'] > 0 || $r['blind'] ) ? DAY_IN_SECONDS : 0
    );

    if ( $r['deleted'] > 0 || $r['failed'] > 0 ) {
        nppp_display_admin_notice( 'info', sprintf(
            /* translators: 1: number of deleted cache files, 2: number of files that could not be deleted */
            __( 'INFO HTTP PURGE ALL: ngx_cache_purge generation mode left %1$d cache file(s) with a legacy cache key (no generation envelope) that Nginx no longer reads; they were deleted (%2$d could not be deleted).', 'fastcgi-cache-purge-and-preload-nginx' ),
            $r['deleted'], $r['failed']
        ), true, false );
    }
}

/**
 * What the legacy-key cleanup did or will do, from stored state only (no request, no directory read):
 * the Status card and the Advanced tab notice use it.
 *
 *   pending  runs with the next Purge All that answers "invalidated"
 *   done     ran for this generation-mode episode
 *   retry    ran, but a delete was refused or something could not be read: tried again after a day
 *   off      switched off with the nppp_http_purge_sweep_legacy_keys filter
 *
 * @return array{state:string,deleted:int,failed:int,at:int}|null null: HTTP Purge is off, so Purge All
 *         walks the filesystem and removes every file anyway.
 */
function nppp_http_purge_legacy_sweep_info(): ?array {
    if ( ! nppp_http_purge_enabled() ) {
        return null;
    }

    $m = nppp_state_get( 'legacy_sweep' );
    if ( $m === null ) {
        $on = (bool) apply_filters( 'nppp_http_purge_sweep_legacy_keys', true );
        return [ 'state' => $on ? 'pending' : 'off', 'deleted' => 0, 'failed' => 0, 'at' => 0 ];
    }

    if ( ! is_array( $m ) ) {
        $m = [ 'at' => (int) $m ]; // a bare timestamp: stored before the result was kept
    }
    $failed = (int) ( $m['failed'] ?? 0 );

    return [
        'state'   => ( $failed > 0 || ! empty( $m['blind'] ) ) ? 'retry' : 'done',
        'deleted' => (int) ( $m['deleted'] ?? 0 ),
        'failed'  => $failed,
        'at'      => (int) ( $m['at'] ?? 0 ),
    ];
}

/**
 * Reads the aggregate counters of a `cache_purge_queue_status` location.
 *
 * @param string      $status_url
 * @param string|null $why Optional, out: why null was returned ('' on success): unreachable |
 *                         not_found | denied | not_status | bad_reply. Costs no extra request.
 * @return array{pending:int,active:int,exhausted:int,errors:int,scan_errors:int}|null
 */
function nppp_http_purge_queue_snapshot( string $status_url, ?string &$why = null ): ?array {
    $why = '';
    $res = nppp_http_purge_fetch( 'GET', $status_url, 3 );

    if ( $res['error'] !== '' || $res['status'] !== 200 || $res['code'] !== 'status' ) {
        if ( $res['error'] !== '' ) {
            $why = 'unreachable';
        } elseif ( $res['status'] === 404 ) {
            $why = 'not_found';
        } elseif ( $res['status'] === 401 || $res['status'] === 403 ) {
            $why = 'denied';
        } elseif ( $res['status'] === 200 ) {
            $why = 'not_status';
        } else {
            $why = 'bad_reply';
        }
        return null;
    }

    $json  = json_decode( $res['body'], true );
    $cache = is_array( $json ) && isset( $json['cache'] ) && is_array( $json['cache'] ) ? $json['cache'] : null;
    if ( $cache === null
        || ! isset( $cache['pending']['total'], $cache['active'] )
        || ! is_numeric( $cache['pending']['total'] ) || ! is_numeric( $cache['active'] ) ) {
        $why = 'bad_reply';
        return null;
    }

    return [
        'pending'     => (int) $cache['pending']['total'],
        'active'      => (int) $cache['active'],
        'exhausted'   => (int) ( $cache['cleanup']['exhausted'] ?? 0 ),
        'errors'      => (int) ( $cache['files']['errors'] ?? 0 ),
        'scan_errors' => (int) ( $cache['cleanup']['scan_errors'] ?? 0 ),
    ];
}

/**
 * Waits until a "202 accepted" background purge is finished.
 *
 * v4 issues no task id, so completion is read from the aggregate counters. The
 * task is queued BEFORE nginx sends the 202, so "pending + active == 0" on two
 * consecutive samples means it ran to the end.
 *
 *   status endpoint known  -> poll it (authoritative).
 *   otherwise / it died    -> poll the cache directory until no file older than the
 *                             purge is left, then give nginx a grace period to
 *                             finish its pass (best effort, see settle filter).
 *
 * @param int        $since      unix second at which the purge request was sent
 * @param string     $status_url '' when none
 * @param array|null $baseline   snapshot taken before the purge request
* @param float      $budget     seconds
 * @return string 'proven' | 'drained' | 'errors' | 'queued' | 'timeout' | 'blind'
 *   proven  queue idle twice, no new cleanup errors
 *   drained best effort: no old file left and the grace period passed
 *   errors  queue idle but cleanup errors/exhausted retries rose
 *   queued  budget over, the status endpoint still answers and the queue is still
 *           busy: nginx is verifiably working, completion can be awaited by status
 *   timeout budget over, old files still there (directory mode)
 *   blind   no status endpoint and the cache directory cannot be inspected
 */
function nppp_http_purge_await_background( int $since, string $status_url, ?array $baseline, float $budget ): string {
    $deadline   = microtime( true ) + max( 0.5, $budget );
    $use_status = $status_url !== '' && $baseline !== null;
    $path       = nppp_http_purge_cache_path();
    $settle_us  = 1000 * min( 10000, max( 0, (int) apply_filters( 'nppp_http_purge_async_settle_ms', 1500 ) ) );
    $sleep      = 100000; // 100 ms, backing off to 400 ms
    $idle       = 0;

    while ( true ) {
        usleep( $sleep );
        $sleep = min( 400000, (int) ( $sleep * 1.5 ) );

        if ( $use_status ) {
            $snap = nppp_http_purge_queue_snapshot( $status_url );
            if ( $snap === null ) {
                $use_status = false; // endpoint died: inspect the directory instead of guessing
            } else {
                $idle = ( $snap['pending'] === 0 && $snap['active'] === 0 ) ? $idle + 1 : 0;
                if ( $idle >= 2 ) {
                    return ( $snap['exhausted'] <= $baseline['exhausted']
                          && $snap['errors'] <= $baseline['errors']
                          && $snap['scan_errors'] <= $baseline['scan_errors'] ) ? 'proven' : 'errors';
                }
            }
        }

        if ( ! $use_status ) {
            $left = nppp_http_purge_has_entries_before( $path, $since );
            if ( $left === null ) {
                return 'blind';
            }
            if ( $left === false ) {
                usleep( $settle_us );
                if ( nppp_http_purge_has_entries_before( $path, $since ) === false ) {
                    return 'drained';
                }
            }
        }

        if ( microtime( true ) >= $deadline ) {
            return $use_status ? 'queued' : 'timeout';
        }
    }
}

/* ============================================================================
 * 6b. Preload gate: hold the crawl back until nginx's queue is idle
 * ========================================================================= */

/**
 * Request-scoped hand-off between a Purge All that left a live background queue
 * behind and the preload spawn that follows it in the same request.
 *
 *   arm   remember the pending purge (nppp_http_purge_all() -> purge helper)
 *   take  hand it to the spawn once (marks the gate as used)
 *   used  did this request gate a crawl? (the success notices differ)
 *   clear forget everything
 *
 * @param string     $op
 * @param array|null $pending
 * @return array|bool|null
 */
function nppp_http_purge_gate_state( string $op, ?array $pending = null ) {
    static $armed = null;
    static $used  = false;

    switch ( $op ) {
        case 'arm':
            $armed = $pending;
            $used  = false;
            return null;
        case 'take':
            $p     = $armed;
            $armed = null;
            // A stale hand-off (long-running CLI process) must not gate an unrelated crawl.
            if ( $p === null || ( time() - (int) ( $p['armed_at'] ?? 0 ) ) > 300 ) {
                // No hand-off in this request. A Purge All from an EARLIER request may still
                // have a live queue (manual Preload All, REST, WP-CLI, cron, Mobile phase):
                // the persisted marker is confirmed against the queue status first.
                $p = nppp_http_purge_gate_pending();
                if ( $p === null ) {
                    return null;
                }
            }
            $used = true;
            return $p;
        case 'used':
            return $used;
        case 'clear':
        default:
            $armed = null;
            $used  = false;
            return null;
    }
}

function nppp_http_purge_gate_arm( array $pending ): void {
    nppp_http_purge_gate_state( 'arm', $pending );
}

/** True when the crawl spawned by this request was held back behind a still-running purge queue. */
function nppp_http_purge_gate_used(): bool {
    return (bool) nppp_http_purge_gate_state( 'used' );
}

/**
 * Longest the spawned shell waits for the queue (filter nppp_http_purge_gate_max_wait, 30 s
 * floor, 7200 s cap, default 900 s). It is also the lifetime of the persisted marker, so the
 * two can never disagree.
 */
function nppp_http_purge_gate_max_wait(): int {
    return min( 7200, max( 30, (int) apply_filters( 'nppp_http_purge_gate_max_wait', 900 ) ) );
}

/**
 * Persists a pending Purge All for later requests (see NPPP_HTTP_PURGE_PENDING_KEY). Expiry is
 * enforced on read from armed_at, so a leftover row is harmless.
 *
 * @param array $pending ['status_url' => string, 'host' => string, 'since' => int, 'armed_at' => int]
 */
function nppp_http_purge_gate_remember( array $pending ): void {
    if ( empty( $pending['status_url'] ) ) {
        return;
    }
    update_option( NPPP_HTTP_PURGE_PENDING_KEY, $pending, false );
}

/**
 * The pending Purge All a crawl spawned NOW has to wait for, or null.
 *
 * No marker (the normal case) costs nothing: no HTTP request, no delay. With a marker the queue
 * status decides, with the same proof the Purge All wait uses (idle twice in a row): one busy
 * sample gates, two idle samples drop the marker. An unreadable status endpoint gates too: the
 * shell gate then applies its own fail-open (5 failed polls), so a blip cannot unprotect a crawl.
 *
 * Not consumed on purpose: a crawl that was stopped and restarted while the queue is still
 * working must be gated again.
 *
 * @return array|null ['status_url' => string, 'host' => string, 'since' => int, 'armed_at' => int]
 */
function nppp_http_purge_gate_pending(): ?array {
    // Fresh read: a request-local negative ('notoptions') must not hide a marker written by an
    // earlier request (same reasoning as nppp_purge_lock_in_flight()).
    wp_cache_delete( NPPP_HTTP_PURGE_PENDING_KEY, 'options' );
    wp_cache_delete( 'notoptions', 'options' );

    $p = get_option( NPPP_HTTP_PURGE_PENDING_KEY, false );
    if ( $p === false ) {
        return null;
    }

    if ( ! is_array( $p )
        || empty( $p['status_url'] )
        || ( time() - (int) ( $p['armed_at'] ?? 0 ) ) > nppp_http_purge_gate_max_wait() ) {
        delete_option( NPPP_HTTP_PURGE_PENDING_KEY );
        return null;
    }

    for ( $i = 0; $i < 2; $i++ ) {
        $snap = nppp_http_purge_queue_snapshot( (string) $p['status_url'] );
        if ( $snap === null ) {
            // Unknown, not idle: one failed sample proves nothing while the queue may be busy. Keep
            // the marker and let the spawned shell decide, it fails open after 5 failed polls.
            return $p;
        }
        if ( $snap['pending'] > 0 || $snap['active'] > 0 ) {
            return $p;
        }
        if ( $i === 0 ) {
            usleep( 300000 );
        }
    }

    delete_option( NPPP_HTTP_PURGE_PENDING_KEY );
    return null;
}

/**
 * Shell snippet that blocks until the nginx purge queue is idle twice in a row.
 *
 * Runs as the PHP user in front of the crawl (safexec only ever executes wget, so
 * this cannot live inside it). Fail-open on purpose: an unreachable status endpoint
 * (5 failed polls) or the maximum wait (default 900 s) lets the crawl start exactly
 * as it did before this gate existed. Nothing is written to the crawl log, because
 * the preload progress view parses it.
 *
 * With $hold (the crawl gate, never the waiter) the snippet also blocks, after the queue is idle,
 * while a deferred Purge All follow-up is still pending (see nppp_http_purge_hold_file()): the
 * crawl must start AFTER the outer layers (Varnish ban, CDN purge) were cleared, or it is
 * answered by a stale outer object and never reaches nginx. The wait ends when the follow-up
 * released the hold, or at the deadline stored in the hold file (fail-open, never a stuck crawl).
 *
 * @param array $pending ['status_url' => string, 'host' => string]
 * @param bool  $hold    Also wait for the deferred follow-up (crawl gate only).
 */
function nppp_http_purge_gate_snippet( array $pending, bool $hold = false ): string {
    $max = nppp_http_purge_gate_max_wait();

    $poll = ( function_exists( 'nppp_wget_bin' ) ? nppp_wget_bin() : 'wget' ) . ' -q -O- --no-config --no-check-certificate ' . ( function_exists( 'nppp_wget_no_proxy_flag' ) ? nppp_wget_no_proxy_flag() : '-e use_proxy=no' ) . ' -T 3 -t 1'
          . ' --header=' . escapeshellarg( 'Host: ' . (string) ( $pending['host'] ?? '' ) )
          . ' ' . escapeshellarg( (string) $pending['status_url'] ) . ' 2>/dev/null';

    $tpl = <<<'SH'
g_end=$(( $(date +%s) + @MAX@ )); g_idle=0; g_fail=0;
while :; do
  g_j=$(@POLL@ | tr -d ' \t\r\n');
  g_p=$(printf %s "$g_j" | sed -n 's/.*"pending":{[^}]*"total":\([0-9][0-9]*\).*/\1/p');
  g_a=$(printf %s "$g_j" | sed -n 's/.*"active":\([0-9][0-9]*\).*/\1/p');
  if [ -n "$g_p" ] && [ -n "$g_a" ]; then
    g_fail=0;
    if [ "$g_p" = 0 ] && [ "$g_a" = 0 ]; then g_idle=$((g_idle+1)); else g_idle=0; fi;
    [ "$g_idle" -ge 2 ] && break;
  else
    g_fail=$((g_fail+1)); [ "$g_fail" -ge 5 ] && break;
  fi;
  [ "$(date +%s)" -ge "$g_end" ] && break;
  sleep 1;
done;
SH;

    $out = str_replace( [ '@MAX@', '@POLL@' ], [ (string) $max, $poll ], $tpl );

    $hold_file = $hold ? nppp_http_purge_hold_file() : '';
    if ( $hold_file === '' ) {
        return $out;
    }

    // Hold phase. The file holds one epoch (the follow-up's deadline). Missing file = nothing to wait
    // for; unreadable / expired = fail open. Poll once a second, like the queue loop above.
    $hold_tpl = <<<'SH'
g_f=@HOLD@;
while [ -f "$g_f" ]; do
  g_d=$(tr -dc 0-9 < "$g_f" 2>/dev/null);
  [ -n "$g_d" ] && [ "$(date +%s)" -lt "$g_d" ] || break;
  sleep 1;
done;
SH;

    return $out . str_replace( '@HOLD@', escapeshellarg( $hold_file ), $hold_tpl ) . "\n";
}

/**
 * Hold file: "a deferred Purge All follow-up is still pending". It exists from the moment the
 * follow-up is armed until its listeners (Varnish ban, CDN purge, Redis flush) have returned, and
 * holds the follow-up's deadline as one epoch. The only reader is the crawl gate (the shell cannot
 * see WP options); '' (no runtime dir helper) disables the hold phase = the previous behaviour.
 */
function nppp_http_purge_hold_file(): string {
    return function_exists( 'nppp_get_runtime_file' ) ? (string) nppp_get_runtime_file( 'nppp-purged-all-hold' ) : '';
}

/** Writes the hold atomically (the shell must never read a half-written file). Best effort. */
function nppp_http_purge_hold_set( int $deadline ): void {
    $file = nppp_http_purge_hold_file();
    if ( $file === '' ) {
        return;
    }

    $tmp = $file . '.' . getmypid() . '.tmp';
    // phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.WP.AlternativeFunctions.rename_rename, WordPress.WP.AlternativeFunctions.unlink_unlink
    if ( @file_put_contents( $tmp, (string) $deadline ) === false || ! @rename( $tmp, $file ) ) {
        if ( is_file( $tmp ) ) {
            @unlink( $tmp );
        }
    }
    // phpcs:enable
}

/**
 * Drops the hold, unless a newer follow-up was armed meanwhile (its hold must stay). Idempotent.
 * Call it AFTER the listeners returned, never before.
 */
function nppp_http_purge_hold_release(): void {
    $file = nppp_http_purge_hold_file();
    // No hold (the normal case: every Purge All that was not deferred) costs one stat, no DB read.
    if ( $file === '' || ! is_file( $file ) || nppp_http_purge_deferred_read() !== null ) {
        return;
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
    @unlink( $file );
}

/**
 * Builds the complete background command for a crawl: `<crawl> > log 2>&1 < /dev/null & echo $!`.
 *
 * Without a pending purge this is byte-for-byte the command NPP always spawned. With
 * one, the crawl is wrapped as `( trap '' HUP; <gate>; exec <crawl> )`: the subshell
 * keeps its PID across the exec, so the PID file, the kill paths (plain kill while the
 * gate waits, safexec --kill once wget runs), the watchdog and cpulimit all keep
 * working unchanged, and the user's request returns at once.
 *
 * @param string $crawl    the crawl command without redirections
 * @param string $log_path wget log file
 */
function nppp_http_purge_gate_command( string $crawl, string $log_path ): string {
    $tail    = ' > ' . escapeshellarg( $log_path ) . ' 2>&1 < /dev/null & echo $!';
    $pending = nppp_http_purge_gate_state( 'take' );

    if ( ! is_array( $pending ) || empty( $pending['status_url'] ) ) {
        nppp_http_purge_gate_state( 'clear' );
        return $crawl . $tail;
    }

    // wget2 crawl = "cd DIR && exec ..." (already ends in exec); wget1 crawl = plain command.
    $exec = ( ( function_exists( 'nppp_wget_command_has_exec' ) && nppp_wget_command_has_exec( $crawl ) ) ) ? ' ' : ' exec ';
    return "( trap '' HUP; " . nppp_http_purge_gate_snippet( $pending, true ) . $exec . $crawl . ' )' . $tail;
}

/* ============================================================================
 * 6c. Deferred "Purge All finished" follow-up (nppp_purged_all)
 * ========================================================================= */

/**
 * A Purge All that ends with status 7 (nginx's background queue is still deleting) has NOT
 * finished: the origin keeps serving stale files. nppp_purged_all means "the origin cache is
 * purged" and its listeners push that outwards (Cloudflare purge-all, Redis flush, third-party
 * CDN hooks). Fired now, the edge re-fetches stale HTML from nginx and caches it again.
 *
 * Same wake-up design as the preload watchdog (watchdog.php), because WP-Cron is not reliable
 * on low-traffic sites:
 *
 *   waiter   detached shell: the gate snippet (queue idle twice, 5 failed polls = fail-open,
 *            max wait = gate_max_wait()) and then ONE token-gated POST to admin-ajax.php
 *            (action nppp_purged_all_wake, EP8). Independent of Auto Preload and of the
 *            Watchdog toggle: its credential is the one-shot token of the pending state.
 *   cron     one-shot WP-Cron event, FAIL-SAFE only. Always armed: it is the poller when no
 *            waiter could be spawned, and a slow second wake-up path (60 s) while a waiter
 *            runs, so a waiter that died silently cannot hold the follow-up until its deadline.
 *            Both fire at the deadline (gate_max_wait() + 60 s) if the queue was never confirmed idle.
 *   claim    state lives in ONE option. Whoever deletes that row first (atomic DELETE) fires
 *            the hook, so the waiter and cron can never double-fire: at most once.
 *
 * A Purge All that is again status 7 while a follow-up is pending RE-ARMS the same chain: the
 * token stays, so the waiter already running stays valid (a replaced token would turn that
 * waiter's POST into a bogus EP8 strike), and only armed_at / auto_preload / the cron deadline
 * move. A Purge All that really finished fires the hook itself and cancels the pending chain.
 * Fail-open everywhere: if nothing can wake us the hook fires at once, as before.
 *
 * Option value: array{ token:string, auto_preload:bool, armed_at:int, waiter:bool, hooks?:string[] }
 * hooks = what to fire once the queue is idle: nppp_purged_all (default, also for rows written
 * before this key existed) and / or nppp_preload_all_started (a direct Preload All that hit the
 * same busy queue; its listeners are NOT the same as nppp_purged_all's: Redis flushes on both,
 * Cloudflare only on the first, so neither hook can stand in for the other).
 *
 * The crawl behind the same queue (Auto Preload, Preload All) must start AFTER this follow-up ran:
 * Varnish / CDN are cleared first, the crawl warms nginx second (compat-varnish.php "Order rule").
 * The shell gate cannot read the option, so a hold file mirrors "follow-up pending" for it
 * (nppp_http_purge_hold_file()). Armed with the row, released after the listeners returned.
 * The cron hook name must stay in the EP2 whitelist and the action name in the EP8 gate of
 * the main plugin file (both run BEFORE the plugin bootstrap).
 */
if ( ! defined( 'NPPP_PURGED_ALL_DEFERRED_KEY' ) ) {
    define( 'NPPP_PURGED_ALL_DEFERRED_KEY', 'nppp_purged_all_deferred' );
}
if ( ! defined( 'NPPP_PURGED_ALL_DEFERRED_HOOK' ) ) {
    define( 'NPPP_PURGED_ALL_DEFERRED_HOOK', 'nppp_purged_all_deferred_event' );
}
if ( ! defined( 'NPPP_PURGED_ALL_WAKE_ACTION' ) ) {
    define( 'NPPP_PURGED_ALL_WAKE_ACTION', 'nppp_purged_all_wake' );
}

/** Seconds between two cron-side queue polls (WP-Cron itself runs at most about once a minute). */
function nppp_http_purge_defer_interval(): int {
    return min( 120, max( 15, (int) apply_filters( 'nppp_purged_all_defer_interval', 15 ) ) );
}

/**
 * Seconds until the next cron-side check. Without a waiter the cron is the poller (short interval).
 * With a live waiter, which polls every second itself, the cron only covers a waiter that died
 * silently (php-fpm restart killing its process, OOM, a shell_exec that spawned nothing), so it
 * re-checks slowly. The atomic claim keeps both paths at-most-once.
 */
function nppp_http_purge_defer_poll_delay( bool $waiter ): int {
    $interval = nppp_http_purge_defer_interval();
    return $waiter ? max( 60, $interval ) : $interval;
}

/**
 * The follow-up runs headless (WP-Cron or the waiter's admin-ajax POST), no longer inside
 * nppp_purge(), which lifts both limits for the same listeners. The claim has already consumed
 * the one-shot state, so a request killed half way would lose the follow-up for good.
 */
function nppp_http_purge_deferred_lift_limits(): void {
    if ( function_exists( 'set_time_limit' ) ) {
        @set_time_limit( 0 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
    }
    if ( function_exists( 'ignore_user_abort' ) ) {
        ignore_user_abort( true );
    }
}

/** Fresh read of the deferred state (a request-local negative must not hide a row written elsewhere). */
function nppp_http_purge_deferred_read(): ?array {
    wp_cache_delete( NPPP_PURGED_ALL_DEFERRED_KEY, 'options' );
    wp_cache_delete( 'notoptions', 'options' );

    $s = get_option( NPPP_PURGED_ALL_DEFERRED_KEY, false );
    if ( ! is_array( $s ) || empty( $s['token'] ) || ! isset( $s['armed_at'] ) ) {
        return null;
    }
    return $s;
}

/** Drops a pending follow-up (state row + cron). A still-running waiter holds a dead token. */
function nppp_http_purge_deferred_cancel(): void {
    delete_option( NPPP_PURGED_ALL_DEFERRED_KEY );
    wp_unschedule_hook( NPPP_PURGED_ALL_DEFERRED_HOOK );
}

/**
 * Takes the follow-up for firing: exactly one caller gets the state, everybody else null.
 * The DELETE is the lock: it affects one row for the winner and zero for the loser.
 *
 * @param string|null $token When given, it must match the stored one-shot token.
 */
function nppp_http_purge_deferred_claim( ?string $token = null ): ?array {
    $state = nppp_http_purge_deferred_read();
    if ( $state === null ) {
        return null;
    }
    if ( $token !== null && ! hash_equals( (string) $state['token'], $token ) ) {
        return null;
    }

    global $wpdb;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- atomic single-use claim
    $deleted = $wpdb->delete( $wpdb->options, array( 'option_name' => NPPP_PURGED_ALL_DEFERRED_KEY ), array( '%s' ) );

    wp_cache_delete( NPPP_PURGED_ALL_DEFERRED_KEY, 'options' );
    wp_cache_delete( 'notoptions', 'options' );

    return ( (int) $deleted === 1 ) ? $state : null;
}

/**
 * The single call site of nppp_purge(): fire nppp_purged_all now, or defer it while nginx's
 * queue is still deleting.
 *
 * @param mixed $status       Result of nppp_purge_helper() (7 = queue still deleting).
 * @param bool  $auto_preload Runtime auto-preload flag of this Purge All.
 */
function nppp_http_purge_fire_purged_all( $status, bool $auto_preload ): void {
    // Filter: return false to restore the immediate hook.
    if ( $status === 7
        && apply_filters( 'nppp_defer_purged_all_while_queue_busy', true )
        && nppp_http_purge_defer_purged_all( $auto_preload )
    ) {
        return; // armed, or re-armed on the chain that is already pending
    }

    // Firing now covers whatever an earlier Purge All still had pending.
    nppp_http_purge_deferred_cancel();

    try {
        do_action( 'nppp_purged_all', $auto_preload );
    } finally {
        // A crawl an earlier Purge All left waiting may go now: the listeners have returned.
        nppp_http_purge_hold_release();
    }
}

/**
 * Direct Preload All (button, Admin Bar, REST, WP-Cron): fire nppp_preload_all_started now, or defer
 * it while nginx's queue is still deleting. Same reasoning as nppp_http_purge_fire_purged_all(): the
 * hook is what compat-varnish.php maps to "ban everything" (Redis flushes on it too), and fired
 * while nginx still serves the old pages it lets Varnish re-cache them, with nobody banning again
 * once the queue is done.
 *
 * Unlike a finished Purge All this does NOT cancel a pending nppp_purged_all follow-up: its
 * listeners (Cloudflare) are not covered by nppp_preload_all_started.
 *
 * @param mixed $status Result of nppp_purge_helper() (7 = queue still deleting).
 */
function nppp_http_purge_fire_preload_all_started( $status ): void {
    if ( $status === 7
        && apply_filters( 'nppp_defer_purged_all_while_queue_busy', true )
        && nppp_http_purge_defer_purged_all( false, 'nppp_preload_all_started' )
    ) {
        return;
    }

    do_action( 'nppp_preload_all_started' );
}

/**
 * Fires what a claimed follow-up was waiting to fire, then releases the crawl hold. The single place
 * that runs the listeners for the cron callback and the waiter's wake handler (watchdog.php).
 *
 * @param array $state The claimed state (see nppp_http_purge_deferred_claim()).
 */
function nppp_http_purge_deferred_fire( array $state ): void {
    $hooks   = ( isset( $state['hooks'] ) && is_array( $state['hooks'] ) ) ? $state['hooks'] : array();
    $preload = in_array( 'nppp_preload_all_started', $hooks, true );
    // Rows without the key (written before it existed) and anything unreadable mean Purge All.
    $purged  = in_array( 'nppp_purged_all', $hooks, true ) || ! $preload;

    try {
        if ( $purged ) {
            do_action( 'nppp_purged_all', ! empty( $state['auto_preload'] ) );
        }
        if ( $preload ) {
            do_action( 'nppp_preload_all_started' );
        }
    } finally {
        nppp_http_purge_hold_release();
    }
}

/**
 * Arms the follow-up: state row, waiter shell (when allowed) and the cron fail-safe.
 *
 * @param bool   $auto_preload Runtime auto-preload flag (only meaningful for nppp_purged_all).
 * @param string $hook         'nppp_purged_all' (default) or 'nppp_preload_all_started'.
 * @return bool false when nothing could be armed (the caller then fires the hook at once).
 */
function nppp_http_purge_defer_purged_all( bool $auto_preload, string $hook = 'nppp_purged_all' ): bool {
    if ( $hook !== 'nppp_purged_all' && $hook !== 'nppp_preload_all_started' ) {
        return false;
    }

    // gate_remember() wrote the marker before the helper returned 7. No status endpoint means
    // nothing to wait on.
    $marker = get_option( NPPP_HTTP_PURGE_PENDING_KEY, false );
    if ( ! is_array( $marker ) || empty( $marker['status_url'] ) ) {
        return false;
    }

    $armed_at = time();
    $state    = nppp_http_purge_deferred_read();

    if ( $state !== null && ( $armed_at - (int) $state['armed_at'] ) < nppp_http_purge_gate_max_wait() + 60 ) {
        // A chain is still pending: keep its token so its waiter stays valid, move the clock and
        // the flag. Latest Purge All wins; the same queue status serves both. A waiter that
        // could not be spawned for the earlier Purge All is tried again now.
        $cmd = empty( $state['waiter'] )
            ? nppp_http_purge_purged_all_waiter_command( $marker, (string) $state['token'] )
            : null;

        // Hooks accumulate: a Preload All must not drop a pending Purge All's Cloudflare purge, nor
        // the other way round. auto_preload is the Purge All flag, only a Purge All moves it.
        $hooks = ( isset( $state['hooks'] ) && is_array( $state['hooks'] ) ) ? $state['hooks'] : array( 'nppp_purged_all' );

        $state['armed_at'] = $armed_at;
        $state['hooks']    = array_values( array_unique( array_merge( $hooks, array( $hook ) ) ) );
        if ( $hook === 'nppp_purged_all' ) {
            $state['auto_preload'] = $auto_preload;
        }
        $state['waiter'] = ! empty( $state['waiter'] ) || $cmd !== null;

        // update_option() returns false for an unchanged value: that is not a failure here.
        update_option( NPPP_PURGED_ALL_DEFERRED_KEY, $state, false );
    } else {
        try {
            $token = bin2hex( random_bytes( 16 ) );
        } catch ( \Throwable $e ) {
            return false;
        }

        $cmd   = nppp_http_purge_purged_all_waiter_command( $marker, $token );
        $state = array(
            'token'        => $token,
            'auto_preload' => $auto_preload,
            'armed_at'     => $armed_at,
            'waiter'       => $cmd !== null,
            'hooks'        => array( $hook ),
        );
        if ( ! update_option( NPPP_PURGED_ALL_DEFERRED_KEY, $state, false ) ) {
            return false;
        }
    }

    // The crawl hold goes up with the row and BEFORE the waiter exists: the waiter's release (after
    // its listeners returned) must always come after the hold it releases, never before it.
    nppp_http_purge_hold_set( $armed_at + nppp_http_purge_gate_max_wait() + 60 );

    // The state row (and so the token) exists before the waiter can POST.
    if ( $cmd !== null ) {
        shell_exec( $cmd );
    }

    // Cron is always armed. No waiter: it polls the queue itself. Waiter alive: it re-checks
    // slowly as a second wake-up path in case the waiter died (the claim keeps it at-most-once).
    wp_unschedule_hook( NPPP_PURGED_ALL_DEFERRED_HOOK );
    $delay     = nppp_http_purge_defer_poll_delay( ! empty( $state['waiter'] ) );
    $scheduled = wp_schedule_single_event( $armed_at + $delay, NPPP_PURGED_ALL_DEFERRED_HOOK );

    if ( ! $state['waiter'] && $scheduled !== true ) {
        // Nothing can wake us: do not swallow the follow-up.
        delete_option( NPPP_PURGED_ALL_DEFERRED_KEY );
        nppp_http_purge_hold_release();
        return false;
    }

    nppp_display_admin_notice(
        'info',
        __( 'INFO HTTP PURGE ALL: nginx is still deleting the cache in its background queue. The Purge All follow-up (Cloudflare purge-all, Redis flush and other integrations) is deferred until the queue is idle.', 'fastcgi-cache-purge-and-preload-nginx' ),
        true,
        false
    );

    return true;
}

/**
 * Builds the detached waiter command: gate snippet, then one token-gated POST to admin-ajax.php.
 * Runs as the PHP user, like the preload watchdog. Needs shell_exec, a shell and wget. The
 * Watchdog toggle is NOT required: EP8 exempts this action from it, the one-shot token is the
 * credential, so default installs (Watchdog off) get the waiter too instead of relying on
 * WP-Cron alone. Has no side effect besides locating the shell: the caller runs the command
 * once the state row holding the token is written.
 *
 * @param array  $pending ['status_url' => string, 'host' => string, ...] (the persisted marker)
 * @param string $token   One-shot token (32 hex).
 * @return string|null Shell command line, or null when no waiter is possible here.
 */
function nppp_http_purge_purged_all_waiter_command( array $pending, string $token ): ?string {
    if ( ! function_exists( 'shell_exec' ) || ! preg_match( '/^[a-f0-9]{32}$/', $token ) ) {
        return null;
    }

    $shell = trim( (string) shell_exec( 'command -v bash 2>/dev/null' ) );
    if ( $shell === '' ) {
        $shell = trim( (string) shell_exec( 'command -v sh 2>/dev/null' ) );
    }
    if ( $shell === '' ) {
        return null;
    }

    // The gate snippet (queue polling) and the final POST both use wget. Without it the waiter
    // could never fire, yet a spawned waiter pushes the cron fail-safe to its slow interval:
    // report "no waiter" so the cron keeps polling at the short interval instead.
    $wget_bin = function_exists( 'nppp_wget_bin' ) ? nppp_wget_bin() : 'wget';
    if ( trim( (string) shell_exec( 'command -v ' . $wget_bin . ' 2>/dev/null' ) ) === '' ) {
        return null;
    }

    $post   = 'action=' . NPPP_PURGED_ALL_WAKE_ACTION . '&token=' . rawurlencode( $token );
    $script = nppp_http_purge_gate_snippet( $pending ) . "\n"
        . $wget_bin . ' -q -O /dev/null --no-check-certificate --no-config --no-cookies --prefer-family=IPv4 '
        . '--dns-timeout=10 --connect-timeout=5 --read-timeout=60 --tries=3 --waitretry=5 --max-redirect=2 '
        . '--post-data ' . escapeshellarg( $post ) . ' ' . escapeshellarg( admin_url( 'admin-ajax.php' ) );

    return 'nohup ' . escapeshellarg( $shell ) . ' -c ' . escapeshellarg( $script ) . ' > /dev/null 2>&1 &';
}

/**
 * WP-Cron callback of NPPP_PURGED_ALL_DEFERRED_HOOK (fail-safe). Re-arms itself while the queue
 * is busy; fires the hook when the queue is idle or the waiter's deadline has passed.
 */
function nppp_http_purge_run_deferred_purged_all(): void {
    $state = nppp_http_purge_deferred_read();
    if ( $state === null ) {
        return; // the waiter already fired it, or a newer Purge All cancelled it
    }

    $waited    = max( 0, time() - (int) $state['armed_at'] );
    $timed_out = $waited >= nppp_http_purge_gate_max_wait() + 60;

    // A live marker means the queue is working, or its status is unreadable (which gates too).
    if ( ! $timed_out && nppp_http_purge_gate_pending() !== null ) {
        if ( wp_schedule_single_event( time() + nppp_http_purge_defer_poll_delay( ! empty( $state['waiter'] ) ), NPPP_PURGED_ALL_DEFERRED_HOOK ) === true ) {
            return;
        }
        // Could not re-arm: fail open below instead of losing the follow-up.
    }

    $claimed = nppp_http_purge_deferred_claim( (string) $state['token'] );
    if ( $claimed === null ) {
        return; // lost the race against the waiter
    }

    if ( $timed_out ) {
        nppp_display_admin_notice(
            'warning',
            /* translators: %d: seconds since the Purge All */
            sprintf( __( 'WARNING HTTP PURGE ALL: the nginx queue was not confirmed idle after %d second(s). Running the deferred Purge All follow-up anyway.', 'fastcgi-cache-purge-and-preload-nginx' ), $waited ),
            true,
            false
        );
    } else {
        nppp_display_admin_notice(
            'info',
            /* translators: %d: seconds since the Purge All */
            sprintf( __( 'INFO HTTP PURGE ALL: nginx queue is idle. Running the deferred Purge All follow-up (Cloudflare purge-all, Redis flush and other integrations) %d second(s) after the purge.', 'fastcgi-cache-purge-and-preload-nginx' ), $waited ),
            true,
            false
        );
    }

    nppp_http_purge_deferred_lift_limits();

    nppp_http_purge_deferred_fire( $claimed );
}

/* ============================================================================
 * 7. Public API
 * ========================================================================= */

/**
 * Log-safe label for a purge endpoint. The endpoint path, the Custom Base URL and the
 * query string must never reach the log: the file is 0644 and, on Nginx, web-reachable
 * unless a deny rule exists.
 *
 * @param string $kind 'single' or 'all'.
 */
function nppp_http_purge_log_target( string $kind ): string {
    return $kind === 'all'
        ? __( 'the Purge All endpoint', 'fastcgi-cache-purge-and-preload-nginx' )
        : __( 'the Purge Single endpoint', 'fastcgi-cache-purge-and-preload-nginx' );
}

/**
 * Log-safe page URL: scheme://host[:port]/path. The query string and fragment are dropped
 * (order keys, tokens, search terms and e-mail addresses end up there).
 */
function nppp_http_purge_log_page( string $url ): string {
    $p = wp_parse_url( $url );
    if ( empty( $p['host'] ) ) {
        return '';
    }

    $out = ( $p['scheme'] ?? 'https' ) . '://' . $p['host'];
    if ( ! empty( $p['port'] ) ) {
        $out .= ':' . (int) $p['port'];
    }

    return esc_url_raw( $out . ( $p['path'] ?? '/' ) );
}

/**
 * Coarse, log-safe reason for a transport failure. The raw message (cURL text, exception
 * text) can hold internal hosts, IPs, ports and file paths: it is never logged.
 */
function nppp_http_purge_log_reason( string $message ): string {
    $m = strtolower( $message );

    if ( strpos( $m, 'refused' ) !== false ) {
        return 'connection refused';
    }
    if ( preg_match( '/resolv|name or service|getaddrinfo|dns/', $m ) ) {
        return 'DNS failure';
    }
    if ( preg_match( '/ssl|tls|certificate/', $m ) ) {
        return 'TLS failure';
    }
    if ( strpos( $m, 'timed out' ) !== false || strpos( $m, 'timeout' ) !== false ) {
        return 'connection timed out';
    }
    if ( preg_match( '/no route|unreachable|network/', $m ) ) {
        return 'network unreachable';
    }

    return 'transport error';
}

/**
 * The page's own URL on the purge origin (path + query as the page has them): where an inline
 * "xxx_cache_purge PURGE" location takes its key from. '' when the path is one of the plugin's own endpoints
 * (Purge All, Cache Status, Purge Single): a purge-method request must never be aimed at those.
 */
function nppp_http_purge_page_url( string $path, string $query ): string {
    $lower    = strtolower( ltrim( $path, '/' ) );
    $reserved = [
        nppp_http_purge_all_path(),
        trim( (string) wp_parse_url( nppp_http_purge_queue_status_url(), PHP_URL_PATH ), '/' ),
        trim( (string) wp_parse_url( nppp_http_purge_base_url(), PHP_URL_PATH ), '/' ),
    ];

    foreach ( $reserved as $r ) {
        $r = strtolower( $r );
        if ( $r !== '' && ( $lower === $r || strpos( $lower, $r . '/' ) === 0 ) ) {
            return '';
        }
    }

    return nppp_http_purge_origin() . $path . $query;
}

/**
 * Attempts to purge SINGLE $url via HTTP using the ngx_cache_purge module.
 *
 * @param string $url The canonical page URL to purge.
 * @return true|false|'miss'  See the file header.
 */
function nppp_http_purge_try_first( string $url ) {
    $result = nppp_http_purge_try_first_core( $url );

    // Generation mode: HTTP did not finish this purge. The scan layers that run next read
    // the generation KEY line and can still remove the entry; each reports its own result,
    // so this is a log line, not a failure notice.
    if ( $result === false
        && nppp_http_purge_enabled()
        && nppp_http_purge_generation_mode( 'single' )
    ) {
        nppp_display_admin_notice( 'info', sprintf(
            /* translators: %s: page URL */
            __( 'INFO HTTP PURGE SINGLE: %s could not be invalidated over HTTP while ngx_cache_purge generation mode is active. Continuing with the filesystem layers.', 'fastcgi-cache-purge-and-preload-nginx' ),
            nppp_http_purge_log_page( $url )
        ), true, false );
    }

    return $result;
}

/**
 * True when the URL path contains a "." or ".." segment, in any encoding a client or nginx
 * would resolve before location matching.
 *
 * The purge URL is built as <origin>/<single purge path><page path>. libcurl collapses a raw
 * "/../" on the client side, and nginx decodes "%2e%2e" / "..%2f" and normalizes the decoded
 * URI before it picks a location. Either way "<single purge path>/../<other>" ends up in a
 * DIFFERENT nginx location than the one this plugin meant to call (Purge All endpoint,
 * localhost-only status/admin locations), sent from the server itself so IP ACLs pass.
 * Decodes repeatedly and fails closed if the value keeps changing.
 */
function nppp_http_purge_path_has_dot_segment( string $path ): bool {
    $p = $path;
    for ( $i = 0; $i < 4; $i++ ) {
        if ( preg_match( '#(?:^|[/\x5c])\.{1,2}(?:[/\x5c]|$)#', $p ) ) {
            return true;
        }
        $d = rawurldecode( $p );
        if ( $d === $p ) {
            return false;
        }
        $p = $d;
    }
    return true;
}

/**
 * The single purge itself; see nppp_http_purge_try_first() for the contract.
 */
function nppp_http_purge_try_first_core( string $url ) {
    static $ns_logged = false;

    if ( ! nppp_http_purge_enabled() ) {
        return false;
    }

    // Endpoint previously identified as broken/misconfigured: skip until it expires.
    if ( nppp_http_purge_locked( 'single' ) ) {
        return false;
    }

    $parse = wp_parse_url( $url );
    if ( empty( $parse['host'] ) ) {
        return false;
    }

    // The plugin always sends "Host: <home_url host>", so nginx builds the cache key
    // for THAT host. A URL on another host (www alias, multisite domain) would purge
    // the same path of the home host and report success while its own entry stays
    // cached. Leave it to the filesystem layers, which work from the real URL.
    $home_host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
    if ( $home_host !== '' && strtolower( (string) $parse['host'] ) !== $home_host ) {
        return false;
    }

    // Same host, other port (https://example.com:8443 on a site served on 443): the Host
    // header carries the home port, so the key nginx builds is not this page's key.
    $home_authority = nppp_http_purge_authority( home_url() );
    if ( $home_authority !== '' && nppp_http_purge_authority( $url ) !== $home_authority ) {
        return false;
    }

    $path  = $parse['path'] ?? '/';
    $query = ( isset( $parse['query'] ) && $parse['query'] !== '' ) ? '?' . $parse['query'] : '';

    if ( preg_match( '/[\x00-\x20\x7F]/', $path . $query ) ) {
        return false; // control characters or whitespace: never put those on the wire
    }

    // Dot-segments would let the page path climb out of the single purge location and hit
    // another nginx location of the same origin (Purge All endpoint, localhost-only locations).
    if ( nppp_http_purge_path_has_dot_segment( $path ) ) {
        nppp_display_admin_notice( 'info', sprintf(
            /* translators: %s: page URL */
            __( 'INFO HTTP PURGE SINGLE: Skipped %s because its path contains dot-segments (. or ..). Using the filesystem purge instead.', 'fastcgi-cache-purge-and-preload-nginx' ),
            nppp_http_purge_log_page( $url )
        ), true, false );
        return false;
    }

    if ( nppp_http_purge_is_wildcard_url( $url ) ) {
        nppp_display_admin_notice( 'info', sprintf(
            /* translators: %s: page URL */
            __( 'INFO HTTP PURGE SINGLE: Skipped %s because it ends with a wildcard character, which ngx_cache_purge would turn into a prefix purge. Using the filesystem purge instead.', 'fastcgi-cache-purge-and-preload-nginx' ),
            nppp_http_purge_log_page( $url )
        ), true, false );
        return false;
    }

    $default_url = nppp_http_purge_base_url() . $path . $query;
    $purge_url   = (string) apply_filters( 'nppp_http_purge_url', $default_url, $url );
    if ( $purge_url === '' ) {
        return false;
    }

    // Inline setup: a purge-method request goes to the page's own URL (see nppp_http_purge_exchange()).
    // Not when the URL was changed by the filter: whoever rewrote it knows where their location is.
    $page_url = $purge_url === $default_url ? nppp_http_purge_page_url( $path, $query ) : '';

    // Default 8 seconds
    $timeout = nppp_http_purge_timeout( 'single' );
    // Generation mode: nginx answers after the task is ADMITTED and holds the request
    // while its queue is full. Giving up cancels the admission, and no filesystem layer
    // could finish the purge, so wait as long as for Purge All.
    if ( nppp_http_purge_generation_mode( 'single' ) ) {
        $timeout = max( $timeout, nppp_http_purge_timeout( 'all' ) );
    }
    nppp_http_purge_extend_time_limit( $timeout + 5 );

    // v2/v3 answer with the key they built; for an unambiguous URL it contains the page
    // path, which separates a genuine module answer from a page that merely says "Key:".
    $expect = nppp_http_purge_key_ambiguity_reason( $url ) === '' ? $path : '';

    $r = nppp_http_purge_exchange( 'single', $purge_url, $timeout, $expect, $page_url );

    switch ( $r['outcome'] ) {
        case 'purged':
        case 'invalidated':
            // nginx decodes $1, so for a decode-ambiguous URL the key it purged may
            // belong to a DIFFERENT entry (/p/%41/ -> /p/A/) while the real one stays
            // cached. Claim success only when both sides build the same key.
            $reason = nppp_http_purge_key_ambiguity_reason( $url );
            if ( $reason === '' ) {
                $reason = nppp_http_purge_scheme_reason( $url, $purge_url );
            }
            if ( ! (bool) apply_filters( 'nppp_http_purge_trust_purged', $reason === '', $url, $reason ) ) {
                return false;
            }
            if ( $r['outcome'] === 'purged' ) {
                return true;
            }

            // invalidated: v4 generation mode, the old generation is unreachable at
            // once; the physical files are removed later by nginx.
            if ( ! $ns_logged ) {
                $ns_logged = true;
                nppp_display_admin_notice( 'info',
                    __( 'INFO HTTP PURGE SINGLE: ngx_cache_purge v4 generation invalidation is active. Entries are invalidated logically and removed by nginx later.', 'fastcgi-cache-purge-and-preload-nginx' ),
                    true, false
                );
            }
            return true;

        case 'no_match':
        case 'legacy_miss':
            // nginx confirmed the key is not cached. Trust it only when nginx and the
            // cache file are guaranteed to use the same key for this URL.
            $reason = nppp_http_purge_untrusted_miss_reason( $url, $purge_url );
            if ( $reason === '' && $r['method'] !== 'GET' ) {
                // The cache key normally contains $request_method (e.g. "GET" + scheme
                // + host + uri). A request sent as PURGE builds a key with "PURGE" in
                // it, which can never exist on disk: that "miss" says nothing about
                // the page. Only a GET-keyed miss is authoritative.
                $reason = 'non-GET purge request';
            }
            $trust  = (bool) apply_filters( 'nppp_http_purge_trust_miss', $reason === '', $url, $reason );
            return $trust ? 'miss' : false;
    }

    return false;
}

/**
 * Attempts a Purge All via HTTP using the dedicated Purge All endpoint.
 *
 *   200 purged / no_match (v4), 200 (v3)
 *         — nginx deleted the files synchronously. Cross-checked: if files older
 *         than the request are still in the plugin's cache path, nginx purged
 *         another zone or a delete failed silently -> false (filesystem purge).
 *   200 invalidated (v4 namespace)
 *         — logically empty now, physical cleanup runs in nginx: done.
 *   202 accepted — cache_purge_background_queue is on, nginx only ADMITTED the
 *         walk. The plugin cannot know that beforehand and NPP's preload fires
 *         right after a purge is reported complete, so it waits here for proof
 *         that the walk finished (see nppp_http_purge_await_background()). True
 *         when proven; false (filesystem purge) on cleanup errors, timeout or when
 *         completion cannot be observed. The filesystem purge only ever starts
 *         AFTER this wait.
 *   response timeout — nginx accepted the request and is still walking the cache
 *         synchronously. Same race as the 202, so it is waited for too: true when the
 *         cache directory holds no file older than the request any more (plus the
 *         settle period), false (filesystem purge) when it does not within the budget
 *         or the directory cannot be inspected. No lock: nginx is alive.
 *   403 / 405 / wrong handler / foreign page: HTTP Purge All is paused (lock).
 *   404 — location not configured: silent fallback, no lock.
 *
 * Failures are logged only; the admin-facing message comes from the filesystem
 * result in nppp_purge_helper().
 *
 * @return bool true when nginx completed the full purge.
 */
function nppp_http_purge_all( ?array &$pending = null ): bool {
    $can_defer = func_num_args() > 0; // the caller can hold a preload back
    $pending   = null;

    if ( ! nppp_http_purge_enabled() ) {
        return false;
    }

    // Endpoint previously identified as broken/misconfigured: honour backoff.
    if ( nppp_http_purge_locked( 'all' ) ) {
        return false;
    }

    $purge_url = (string) apply_filters( 'nppp_http_purge_all_url', nppp_http_purge_all_url() );
    if ( $purge_url === '' ) {
        return false;
    }

    // Default 30 seconds
    $timeout = nppp_http_purge_timeout( 'all' );

    $verify     = (bool) apply_filters( 'nppp_http_purge_verify_queue', true );
    $status_url = $verify ? nppp_http_purge_queue_status_url() : '';
    $wait       = min( 40, max( 1, (int) apply_filters( 'nppp_http_purge_queue_wait', 15 ) ) );
    $why        = '';
    $baseline   = $status_url !== '' ? nppp_http_purge_queue_snapshot( $status_url, $why ) : null;

    nppp_http_purge_extend_time_limit( $timeout + 5 + ( $verify ? $wait : 0 ) );

    $started = microtime( true );
    $since   = (int) floor( $started );
    $r       = nppp_http_purge_exchange( 'all', $purge_url, $timeout );
    $shown   = nppp_http_purge_log_target( 'all' );

    switch ( $r['outcome'] ) {
        case 'purged':
        case 'no_match':                  // v4: nothing left to delete, the goal is reached
            nppp_http_purge_hint_clear(); // a synchronous answer: no queue / generation advisory applies
            if ( nppp_http_purge_leftover( $since ) ) {
                nppp_display_admin_notice( 'info', sprintf(
                    /* translators: %s: Purge All endpoint URL */
                    __( 'INFO HTTP PURGE ALL: %s reported success, but cache files older than this purge are still in the configured Nginx cache path. The endpoint probably purges a different cache zone, or a deletion failed. Falling back to direct filesystem purge.', 'fastcgi-cache-purge-and-preload-nginx' ),
                    $shown
                ), true, false );
                return false;
            }
            return true;

        case 'invalidated':  // files remain on disk on purpose until nginx sweeps them
            // Purge All itself is safe here (the cleanup only removes stale generations). Without a
            // readable status endpoint Status / Advanced cannot tell invalidated files apart.
            if ( $verify ) {
                if ( $status_url === '' ) {
                    nppp_http_purge_hint_set( 'gen_blind' );
                } elseif ( $baseline === null ) {
                    nppp_http_purge_hint_set( 'gen_dead', $why );
                } else {
                    nppp_http_purge_hint_clear();
                }
            }
            nppp_http_purge_legacy_sweep_once(); // files of the pre-generation key scheme: nginx never removes them
            return true;

        case 'timeout':
            // nginx got the request and is probably still deleting. Falling back at
            // once would start the filesystem sweep and then the preload while that
            // walk runs, and the late walk deletes the freshly preloaded pages. A
            // synchronous walk is not part of the queue status, so only the cache
            // directory can tell.
            if ( ! $verify ) {
                nppp_display_admin_notice( 'info', sprintf(
                    /* translators: 1: Purge All endpoint URL, 2: timeout in seconds */
                    __( 'INFO HTTP PURGE ALL: The request to %1$s timed out after %2$d second(s) and queue verification is disabled, so NPP does not wait for nginx. Falling back to direct filesystem purge (which may race with the still-running nginx operation). Raise the timeout via the "nppp_http_purge_timeout" filter for large caches or FUSE/network storage.', 'fastcgi-cache-purge-and-preload-nginx' ),
                    $shown, $timeout
                ), true, false );
                return false;
            }

            $ttl    = (int) apply_filters( 'nppp_purge_all_lock_ttl', 60 );
            $budget = max( 1.0, min( (float) $wait, $ttl - 10 - ( microtime( true ) - $started ) ) );
            $done   = nppp_http_purge_await_background( $since, '', null, $budget );

            if ( $done === 'drained' ) {
                return true; // nginx finished after our request gave up: no race left
            }

            if ( $done === 'blind' ) {
                nppp_display_admin_notice( 'info', sprintf(
                    /* translators: 1: Purge All endpoint URL, 2: timeout in seconds */
                    __( 'INFO HTTP PURGE ALL: The request to %1$s timed out after %2$d second(s) and nginx cannot be observed (the cache directory is not readable). Falling back to direct filesystem purge (which may race with the still-running nginx operation). Raise the timeout via the "nppp_http_purge_timeout" filter for large caches or FUSE/network storage.', 'fastcgi-cache-purge-and-preload-nginx' ),
                    $shown, $timeout
                ), true, false );
            } else {
                nppp_display_admin_notice( 'info', sprintf(
                    /* translators: 1: Purge All endpoint URL, 2: timeout in seconds, 3: extra seconds waited */
                    __( 'INFO HTTP PURGE ALL: The request to %1$s timed out after %2$d second(s) and nginx had not finished deleting the cache files after %3$d more second(s). Falling back to direct filesystem purge (which may race with the still-running nginx operation). Raise the timeout via the "nppp_http_purge_timeout" filter or the wait via "nppp_http_purge_queue_wait", especially for large caches or FUSE/network storage.', 'fastcgi-cache-purge-and-preload-nginx' ),
                    $shown, $timeout, (int) round( $budget )
                ), true, false );
            }
            return false;

        case 'accepted':
            if ( ! $verify ) {
                nppp_display_admin_notice( 'info', sprintf(
                    /* translators: %s: Purge All endpoint URL */
                    __( 'INFO HTTP PURGE ALL: %s returned 202 (async purge queued) and queue verification is disabled. Falling back to direct filesystem purge (which may race with the queued purge).', 'fastcgi-cache-purge-and-preload-nginx' ),
                    $shown
                ), true, false );
                return false;
            }

            // The queue is on. Tell the administrator when NPP cannot observe it, because then the
            // filesystem purge + preload can race Nginx's walk (Settings > Cache Status Path).
            if ( $status_url === '' ) {
                nppp_http_purge_hint_set( 'queue_blind' );
            } elseif ( $baseline === null ) {
                nppp_http_purge_hint_set( 'queue_dead', $why );
            } else {
                nppp_http_purge_hint_clear();
            }

            // Stay inside the Purge All lock (crash-recovery TTL, default 60 s).
            $ttl    = (int) apply_filters( 'nppp_purge_all_lock_ttl', 60 );
            $budget = max( 1.0, min( (float) $wait, $ttl - 10 - ( microtime( true ) - $started ) ) );
            $done   = nppp_http_purge_await_background( $since, $status_url, $baseline, $budget );

            if ( $done === 'proven' || $done === 'drained' ) {
                if ( $done === 'proven' && nppp_http_purge_leftover( $since ) ) {
                    nppp_display_admin_notice( 'info', sprintf(
                        /* translators: %s: Purge All endpoint URL */
                        __( 'INFO HTTP PURGE ALL: %s finished its queued purge, but cache files older than the purge are still in the configured Nginx cache path (different cache zone, or silent deletion failure). Falling back to direct filesystem purge.', 'fastcgi-cache-purge-and-preload-nginx' ),
                        $shown
                    ), true, false );
                    return false;
                }
                return true;
            }

            if ( $done === 'queued' && $can_defer ) {
                // nginx is verifiably working through its queue. A filesystem purge now would only
                // race it, and a preload started now would be swept by the late walk: report the
                // pending purge and let the caller gate the crawl on the queue status instead.
                $pending = [
                    'status_url' => $status_url,
                    'host'       => nppp_http_purge_authority( home_url() ),
                    'since'      => $since,
                    'armed_at'   => time(),
                ];
                // The hand-off above dies with this request; a crawl started by a later one
                // (manual Preload All, REST, WP-CLI, cron) has to wait for the same queue.
                nppp_http_purge_gate_remember( $pending );
                nppp_display_admin_notice( 'info', sprintf(
                    /* translators: 1: Purge All endpoint URL, 2: seconds waited */
                    __( 'INFO HTTP PURGE ALL: %1$s returned 202 and nginx is still deleting the cache in its background queue after %2$d second(s). The filesystem purge is skipped so it cannot race the queue; a following preload starts when the queue is idle.', 'fastcgi-cache-purge-and-preload-nginx' ),
                    $shown, (int) round( $budget )
                ), true, false );
                return false;
            }

            if ( $done === 'errors' ) {
                nppp_display_admin_notice( 'info', sprintf(
                    /* translators: %s: Purge All endpoint URL */
                    __( 'INFO HTTP PURGE ALL: %s returned 202 (async purge queued) and nginx reported cleanup errors while processing it. Falling back to direct filesystem purge.', 'fastcgi-cache-purge-and-preload-nginx' ),
                    $shown
                ), true, false );
            } elseif ( $done === 'blind' ) {
                nppp_display_admin_notice( 'info', sprintf(
                    /* translators: %s: Purge All endpoint URL */
                    __( 'INFO HTTP PURGE ALL: %s returned 202 (async purge queued) and completion cannot be observed (no queue status endpoint configured and the cache directory is not readable). To ensure stable preloading, disable "cache_purge_background_queue" in Nginx or configure a "cache_purge_queue_status" location. Falling back to direct filesystem purge (which may race with the queued purge).', 'fastcgi-cache-purge-and-preload-nginx' ),
                    $shown
                ), true, false );
            } else {
                nppp_display_admin_notice( 'info', sprintf(
                    /* translators: 1: Purge All endpoint URL, 2: seconds waited */
                    __( 'INFO HTTP PURGE ALL: %1$s returned 202 (async purge queued) and was not finished after %2$d second(s). Falling back to direct filesystem purge (which may race with the still-queued purge). Raise the wait via the "nppp_http_purge_queue_wait" filter or disable "cache_purge_background_queue" in Nginx.', 'fastcgi-cache-purge-and-preload-nginx' ),
                    $shown, (int) round( $budget )
                ), true, false );
            }
            return false;
    }

    return false;
}
