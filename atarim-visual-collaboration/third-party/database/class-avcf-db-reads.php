<?php
/**
 * Read tokens: proof that a write was previewed, and of exactly what it will touch.
 *
 * A preview reads the rows (or table, or settings) a write targets and issues a
 * token recording the write it was for, the keys it read and a fingerprint of
 * their state. The write must present the token; it re-reads under a lock,
 * refuses if anything differs, and only ever touches the keys the token lists.
 * Tokens are single-use, except that a cleanup token stays open until every
 * key it lists has been dealt with, and expire after seven days so an approval
 * can wait without going stale on the clock alone.
 *
 * @package atarim-visual-collaboration
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class AVCF_DB_Reads {

    const TABLE = 'avcf_db_reads';

    const TTL_SECONDS = 604800;

    public static function table() {
        global $wpdb;

        return $wpdb->base_prefix . self::TABLE;
    }

    public static function ensure_table() {
        global $wpdb;

        return AVCF_DB::execute(
            'CREATE TABLE IF NOT EXISTS ' . AVCF_DB::ident( self::table() ) . ' (
                token CHAR(32) NOT NULL PRIMARY KEY,
                tool VARCHAR(64) NOT NULL,
                subject LONGTEXT NOT NULL,
                table_name VARCHAR(191) NULL,
                row_keys LONGTEXT NOT NULL,
                fingerprint CHAR(64) NOT NULL,
                row_count INT UNSIGNED NOT NULL DEFAULT 0,
                user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
                created_at DATETIME NOT NULL,
                expires_at DATETIME NOT NULL,
                used_at DATETIME NULL,
                KEY expires_at (expires_at)
            ) ' . $wpdb->get_charset_collate(),
            AVCF_DB::WRITE_TIMEOUT
        )['ok'];
    }

    /**
     * Record a read and return its token, or null if it could not be stored.
     *
     * @param string $tool      Tool the token is for, e.g. "run-sql".
     * @param string $subject   What the write will be: the statement, or the tool's arguments as JSON.
     * @param array  $keys      Keys read, in order.
     */
    public static function issue( $tool, $subject, $table, array $keys, $fingerprint, $row_count ) {
        global $wpdb;

        if ( ! self::ensure_table() ) {
            return null;
        }

        $now   = time();
        $token = bin2hex( random_bytes( 16 ) );

        AVCF_DB::execute( $wpdb->prepare( 'DELETE FROM ' . AVCF_DB::ident( self::table() ) . ' WHERE expires_at < %s', gmdate( 'Y-m-d H:i:s', $now ) ) );

        $result = AVCF_DB::execute( $wpdb->prepare(
            'INSERT INTO ' . AVCF_DB::ident( self::table() ) . ' (token, tool, subject, table_name, row_keys, fingerprint, row_count, user_id, created_at, expires_at)
            VALUES (%s, %s, %s, %s, %s, %s, %d, %d, %s, %s)',
            $token, $tool, $subject, (string) $table, wp_json_encode( array_values( $keys ) ), $fingerprint, (int) $row_count,
            get_current_user_id(), gmdate( 'Y-m-d H:i:s', $now ), gmdate( 'Y-m-d H:i:s', $now + self::TTL_SECONDS )
        ) );

        return $result['ok'] ? $token : null;
    }

    /**
     * The read a token records, if it is valid for this tool and subject.
     *
     * @return array{read?: array, error?: string}
     */
    public static function claim( $token, $tool, $subject ) {
        global $wpdb;

        if ( ! is_string( $token ) || ! preg_match( '/^[a-f0-9]{32}$/', $token ) ) {
            return [ 'error' => 'read_token is missing or malformed. Preview the change first; the preview returns the token.' ];
        }

        $rows = AVCF_DB::select( $wpdb->prepare( 'SELECT * FROM ' . AVCF_DB::ident( self::table() ) . ' WHERE token = %s', $token ) );
        $read = $rows ? $rows[0] : null;

        if ( null === $read ) {
            return [ 'error' => 'Unknown or expired read_token. Preview the change again.' ];
        }
        if ( null !== $read['used_at'] ) {
            return [ 'error' => 'This read_token has already been used. Preview the change again for a new one.' ];
        }
        if ( gmdate( 'Y-m-d H:i:s' ) > $read['expires_at'] ) {
            return [ 'error' => 'This read_token has expired. Preview the change again.' ];
        }
        if ( $read['tool'] !== $tool || $read['subject'] !== $subject ) {
            return [ 'error' => 'This read_token was issued for a different change. A token only authorises the exact change it previewed.' ];
        }

        $read['row_keys']  = (array) json_decode( $read['row_keys'], true );
        $read['row_count'] = (int) $read['row_count'];

        return [ 'read' => $read ];
    }

    public static function consume( $token ) {
        global $wpdb;

        AVCF_DB::execute( $wpdb->prepare( 'UPDATE ' . AVCF_DB::ident( self::table() ) . ' SET used_at = %s WHERE token = %s', gmdate( 'Y-m-d H:i:s' ), $token ) );
    }
}
