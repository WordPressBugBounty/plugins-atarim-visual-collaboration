<?php
/**
 * Finds the site's slow queries without needing the server's slow query log,
 * which most hosts do not let a site's database user turn on or read.
 *
 * While a capture window is open, sampled requests turn on WordPress's own query
 * timing (SAVEQUERIES). At the end of each sampled request the queries that ran
 * longer than the threshold are reduced to a fingerprint (literals replaced by
 * ?) and added to a small table: how often each ran, total and worst time, the
 * slowest example and the code that issued it. Only reads keep a real example;
 * writes, and anything touching credentials, keep just the fingerprint. Outside a window the cost is one
 * autoloaded option read per request.
 *
 * Queries WordPress runs before plugins load are not timed. Captured examples
 * contain real values from the site, so they are kept only for the window plus
 * 14 days and are cleared when a new capture starts with reset.
 *
 * @package atarim-visual-collaboration
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class AVCF_DB_Slow_Queries {

    const OPTION = 'avcf_db_slow_capture';

    const TABLE = 'avcf_db_slow_queries';

    const MAX_FINGERPRINTS = 500;

    const RETENTION_SECONDS = 1209600;

    const SAMPLE_CHARS = 4000;

    /** Queries mentioning any of these keep only their fingerprint: their values are credentials. */
    const SENSITIVE = '/\\b(user_pass|user_activation_key|session_tokens|_application_passwords|auth_key|secure_auth|logged_in_key|nonce_key)\\b/i';

    /** @var bool Whether this request is being sampled. */
    private static $sampling = false;

    public static function table() {
        global $wpdb;

        return $wpdb->base_prefix . self::TABLE;
    }

    /** Called once at plugin load. Does nothing unless a capture window is open. */
    public static function bootstrap() {
        $config = get_option( self::OPTION );

        if ( ! is_array( $config ) || empty( $config['until'] ) || time() > (int) $config['until'] ) {
            return;
        }

        if ( defined( 'SAVEQUERIES' ) && ! SAVEQUERIES ) {
            return;
        }

        if ( mt_rand() / mt_getrandmax() > (float) $config['sample_rate'] ) {
            return;
        }

        if ( ! defined( 'SAVEQUERIES' ) ) {
            define( 'SAVEQUERIES', true );
        }

        self::$sampling = true;
        add_action( 'shutdown', [ __CLASS__, 'collect' ], PHP_INT_MAX );
    }

    /** Fold this request's slow queries into the table. */
    public static function collect() {
        global $wpdb;

        $config = get_option( self::OPTION );

        if ( ! self::$sampling || empty( $wpdb->queries ) || ! is_array( $config ) || time() > (int) $config['until'] ) {
            return;
        }

        $threshold = (float) $config['threshold_ms'];
        $request   = isset( $_SERVER['REQUEST_URI'] ) ? substr( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ), 0, 255 ) : ( wp_doing_cron() ? 'cron' : 'cli' );
        $slow      = [];

        foreach ( $wpdb->queries as $query ) {
            $ms = isset( $query[1] ) ? (float) $query[1] * 1000 : 0;
            if ( $ms < $threshold || self::is_own_query( (string) $query[0] ) ) {
                continue;
            }

            $fingerprint = self::fingerprint( (string) $query[0] );
            $hash        = md5( $fingerprint );

            if ( ! isset( $slow[ $hash ] ) ) {
                $slow[ $hash ] = [ 'fingerprint' => $fingerprint, 'calls' => 0, 'total' => 0.0, 'max' => 0.0, 'sample' => '', 'caller' => '' ];
            }
            $slow[ $hash ]['calls']++;
            $slow[ $hash ]['total'] += $ms;
            if ( $ms >= $slow[ $hash ]['max'] ) {
                $slow[ $hash ]['max']    = $ms;
                $slow[ $hash ]['sample'] = self::sample( (string) $query[0], $fingerprint );
                $slow[ $hash ]['caller'] = substr( isset( $query[2] ) ? (string) $query[2] : '', 0, 1000 );
            }
        }

        foreach ( $slow as $hash => $entry ) {
            self::store( $hash, $entry, $request );
        }

        if ( $slow && 1 === mt_rand( 1, 50 ) ) {
            self::trim();
        }
    }

    /**
     * Open a capture window.
     *
     * @return array{success: bool, message: string, data: array}
     */
    public static function start( $minutes, $threshold_ms, $sample_rate, $reset ) {
        if ( ! self::ensure_table() ) {
            return [ 'success' => false, 'message' => 'Could not create the capture table: ' . AVCF_DB::last_error(), 'data' => [] ];
        }

        if ( $reset ) {
            AVCF_DB::execute( 'DELETE FROM ' . AVCF_DB::ident( self::table() ), AVCF_DB::WRITE_TIMEOUT );
        }

        $config = [
            'until'        => time() + 60 * max( 1, min( 1440, (int) $minutes ) ),
            'threshold_ms' => max( 1, min( 60000, (float) $threshold_ms ) ),
            'sample_rate'  => max( 0.01, min( 1, (float) $sample_rate ) ),
            'started'      => time(),
        ];
        update_option( self::OPTION, $config, true );

        $blocked = defined( 'SAVEQUERIES' ) && ! SAVEQUERIES;

        return [
            'success' => ! $blocked,
            'message' => $blocked
                ? 'wp-config.php sets SAVEQUERIES to false, which stops query timing; nothing can be captured until that line is removed.'
                : sprintf( 'Capturing queries slower than %sms on %d%% of requests until %s UTC.', $config['threshold_ms'], round( $config['sample_rate'] * 100 ), gmdate( 'Y-m-d H:i', $config['until'] ) ),
            'data'    => self::status(),
        ];
    }

    public static function stop() {
        $config = get_option( self::OPTION );

        if ( is_array( $config ) ) {
            $config['until'] = time() - 1;
            update_option( self::OPTION, $config, true );
        }

        return [ 'success' => true, 'message' => 'Capture stopped. Captured queries are kept for 14 days.', 'data' => self::status() ];
    }

    public static function status() {
        $config = get_option( self::OPTION );
        $active = is_array( $config ) && ! empty( $config['until'] ) && time() <= (int) $config['until'];

        return [
            'active'       => $active,
            'until'        => $active ? gmdate( 'c', (int) $config['until'] ) : null,
            'threshold_ms' => is_array( $config ) ? $config['threshold_ms'] : null,
            'sample_rate'  => is_array( $config ) ? $config['sample_rate'] : null,
            'blocked'      => defined( 'SAVEQUERIES' ) && ! SAVEQUERIES,
        ];
    }

    /**
     * Captured fingerprints, worst first.
     *
     * @return array|null
     */
    public static function top( $order_by, $limit ) {
        global $wpdb;

        if ( ! self::ensure_table() ) {
            return null;
        }

        AVCF_DB::execute( $wpdb->prepare( 'DELETE FROM ' . AVCF_DB::ident( self::table() ) . ' WHERE last_seen < %s', gmdate( 'Y-m-d H:i:s', time() - self::RETENTION_SECONDS ) ) );

        $orders = [ 'total' => 'total_ms', 'max' => 'max_ms', 'calls' => 'calls', 'average' => 'total_ms / calls' ];
        $order  = isset( $orders[ $order_by ] ) ? $orders[ $order_by ] : 'total_ms';

        return AVCF_DB::select(
            'SELECT fingerprint, sample, caller, request, calls, ROUND(total_ms, 1) AS total_ms, ROUND(max_ms, 1) AS max_ms,
                ROUND(total_ms / calls, 1) AS average_ms, first_seen, last_seen
            FROM ' . AVCF_DB::ident( self::table() ) . ' ORDER BY ' . $order . ' DESC LIMIT ' . max( 1, min( 100, (int) $limit ) )
        );
    }

    /**
     * The example kept for a query shape: the real query for reads (EXPLAIN needs
     * real values to pick the same plan), the fingerprint for writes and for
     * anything touching credentials, so captured samples never carry them.
     */
    public static function sample( $sql, $fingerprint ) {
        $readable = preg_match( '/^\s*\(?\s*(SELECT|WITH)\b/i', $sql ) && ! preg_match( self::SENSITIVE, $sql );

        return substr( $readable ? $sql : $fingerprint, 0, self::SAMPLE_CHARS );
    }

    /** A query with its literals replaced, so the same query with different values counts as one. */
    public static function fingerprint( $sql ) {
        $sql = preg_replace( "/'(?:[^'\\\\]|\\\\.|'')*'/s", '?', $sql );
        $sql = preg_replace( '/"(?:[^"\\\\]|\\\\.|"")*"/s', '?', $sql );
        $sql = preg_replace( '/\b-?\d+(?:\.\d+)?\b/', '?', $sql );
        $sql = preg_replace( '/\(\s*\?(?:\s*,\s*\?)*\s*\)/', '(?)', $sql );
        $sql = preg_replace( '/\s+/', ' ', trim( $sql ) );

        return substr( $sql, 0, 2000 );
    }

    public static function ensure_table() {
        global $wpdb;

        return AVCF_DB::execute(
            'CREATE TABLE IF NOT EXISTS ' . AVCF_DB::ident( self::table() ) . ' (
                hash CHAR(32) NOT NULL PRIMARY KEY,
                fingerprint TEXT NOT NULL,
                sample TEXT NOT NULL,
                caller TEXT NULL,
                request VARCHAR(255) NULL,
                calls INT UNSIGNED NOT NULL DEFAULT 0,
                total_ms DOUBLE NOT NULL DEFAULT 0,
                max_ms DOUBLE NOT NULL DEFAULT 0,
                first_seen DATETIME NOT NULL,
                last_seen DATETIME NOT NULL,
                KEY total_ms (total_ms)
            ) ' . $wpdb->get_charset_collate(),
            AVCF_DB::WRITE_TIMEOUT
        )['ok'];
    }

    private static function store( $hash, array $entry, $request ) {
        global $wpdb;

        $now = gmdate( 'Y-m-d H:i:s' );

        AVCF_DB::execute( $wpdb->prepare(
            'INSERT INTO ' . AVCF_DB::ident( self::table() ) . ' (hash, fingerprint, sample, caller, request, calls, total_ms, max_ms, first_seen, last_seen)
            VALUES (%s, %s, %s, %s, %s, %d, %f, %f, %s, %s)
            ON DUPLICATE KEY UPDATE
                sample = IF(VALUES(max_ms) > max_ms, VALUES(sample), sample),
                caller = IF(VALUES(max_ms) > max_ms, VALUES(caller), caller),
                request = IF(VALUES(max_ms) > max_ms, VALUES(request), request),
                max_ms = GREATEST(max_ms, VALUES(max_ms)),
                calls = calls + VALUES(calls),
                total_ms = total_ms + VALUES(total_ms),
                last_seen = VALUES(last_seen)',
            $hash, $entry['fingerprint'], $entry['sample'], $entry['caller'], $request, $entry['calls'], $entry['total'], $entry['max'], $now, $now
        ) );
    }

    private static function trim() {
        $table = AVCF_DB::ident( self::table() );

        AVCF_DB::execute( "DELETE FROM {$table} WHERE hash NOT IN (SELECT hash FROM (SELECT hash FROM {$table} ORDER BY total_ms DESC LIMIT " . self::MAX_FINGERPRINTS . ') keep_rows)', AVCF_DB::WRITE_TIMEOUT );
    }

    private static function is_own_query( $sql ) {
        foreach ( AVCF_DB::OWN_TABLES as $own ) {
            if ( false !== stripos( $sql, $own ) ) {
                return true;
            }
        }

        return false;
    }
}
