<?php
/**
 * The change log: what every database write made through this cluster changed,
 * kept so it can be undone.
 *
 * One tool call is one change (change_id); a change has one or more entries,
 * each holding what one statement or batch replaced. Undo works from the newest
 * entry back and only restores what is still in the state the change left it
 * in — a row someone has edited since is reported as a conflict and left alone
 * unless force is given. Entries are kept for 30 days.
 *
 * @package atarim-visual-collaboration
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class AVCF_DB_Changes {

    const TABLE = 'avcf_db_changes';

    const RETENTION_SECONDS = 2592000;

    /** Largest before-image one entry keeps; anything bigger is refused unless the caller gives up undo. */
    const MAX_SNAPSHOT_BYTES = 8388608;

    const KIND_ROWS_UPDATE    = 'rows_update';
    const KIND_ROWS_DELETE    = 'rows_delete';
    const KIND_ROWS_INSERT    = 'rows_insert';
    const KIND_ROWS_RESTORE   = 'rows_restore';
    const KIND_TABLE_SNAPSHOT = 'table_snapshot';
    const KIND_TABLE_CREATED  = 'table_created';
    const KIND_INVERSE        = 'inverse';
    const KIND_AUTOLOAD       = 'autoload';
    const KIND_NONE           = 'none';

    public static function table() {
        global $wpdb;

        return $wpdb->base_prefix . self::TABLE;
    }

    public static function ensure_table() {
        global $wpdb;

        return AVCF_DB::execute(
            'CREATE TABLE IF NOT EXISTS ' . AVCF_DB::ident( self::table() ) . ' (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                change_id CHAR(32) NOT NULL,
                tool VARCHAR(64) NOT NULL,
                kind VARCHAR(32) NOT NULL,
                table_name VARCHAR(191) NULL,
                statement LONGTEXT NULL,
                reason TEXT NULL,
                affected INT UNSIGNED NOT NULL DEFAULT 0,
                payload LONGTEXT NULL,
                user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
                created_at DATETIME NOT NULL,
                reverted_at DATETIME NULL,
                reverted_by BIGINT UNSIGNED NULL,
                undo_report LONGTEXT NULL,
                KEY change_id (change_id),
                KEY created_at (created_at)
            ) ' . $wpdb->get_charset_collate(),
            AVCF_DB::WRITE_TIMEOUT
        )['ok'];
    }

    public static function new_change_id() {
        return bin2hex( random_bytes( 16 ) );
    }

    /**
     * @return int|null Entry id.
     */
    public static function record( $change_id, $tool, $kind, $table, $statement, $reason, $affected, $payload ) {
        global $wpdb;

        if ( ! self::ensure_table() ) {
            return null;
        }

        AVCF_DB::execute( $wpdb->prepare( 'DELETE FROM ' . AVCF_DB::ident( self::table() ) . ' WHERE created_at < %s', gmdate( 'Y-m-d H:i:s', time() - self::RETENTION_SECONDS ) ) );

        $result = AVCF_DB::execute( $wpdb->prepare(
            'INSERT INTO ' . AVCF_DB::ident( self::table() ) . ' (change_id, tool, kind, table_name, statement, reason, affected, payload, user_id, created_at)
            VALUES (%s, %s, %s, %s, %s, %s, %d, %s, %d, %s)',
            $change_id, $tool, $kind, (string) $table, (string) $statement, (string) $reason, (int) $affected,
            self::pack( $payload ), get_current_user_id(), gmdate( 'Y-m-d H:i:s' )
        ) );

        return $result['ok'] ? (int) AVCF_DB::scalar( 'SELECT LAST_INSERT_ID()' ) : null;
    }

    /** Recent changes, newest first, one row per change. */
    public static function recent( $limit, $table = null ) {
        global $wpdb;

        if ( ! self::ensure_table() ) {
            return null;
        }

        $where = null === $table ? '' : $wpdb->prepare( ' WHERE table_name = %s', $table );

        return AVCF_DB::select(
            'SELECT change_id, MIN(tool) AS tool, GROUP_CONCAT(DISTINCT kind) AS kinds, GROUP_CONCAT(DISTINCT table_name) AS tables,
                MIN(statement) AS statement, MIN(reason) AS reason, SUM(affected) AS affected, COUNT(*) AS entries,
                MIN(created_at) AS created_at, MAX(reverted_at) AS reverted_at,
                SUM(kind = \'' . self::KIND_NONE . '\') AS without_undo
            FROM ' . AVCF_DB::ident( self::table() ) . $where . '
            GROUP BY change_id ORDER BY MIN(id) DESC LIMIT ' . max( 1, min( 200, (int) $limit ) )
        );
    }

    /**
     * Undo one change.
     *
     * @return array{success: bool, message: string, data: array}
     */
    public static function undo( $change_id, $force ) {
        global $wpdb;

        $entries = self::ensure_table() ? AVCF_DB::select( $wpdb->prepare( 'SELECT * FROM ' . AVCF_DB::ident( self::table() ) . ' WHERE change_id = %s ORDER BY id DESC', (string) $change_id ) ) : null;

        if ( empty( $entries ) ) {
            return [ 'success' => false, 'message' => 'No change with that id. List changes with list-changes.', 'data' => [] ];
        }
        if ( null !== $entries[0]['reverted_at'] ) {
            return [ 'success' => false, 'message' => 'This change was already undone at ' . $entries[0]['reverted_at'] . ' UTC.', 'data' => [] ];
        }

        $reports = [];
        foreach ( $entries as $entry ) {
            $report    = self::undo_entry( $entry, (bool) $force );
            $reports[] = [ 'entry' => (int) $entry['id'], 'kind' => $entry['kind'], 'table' => $entry['table_name'] ] + $report;

            if ( ! empty( $report['error'] ) ) {
                break;
            }
        }

        $failed    = (bool) array_filter( array_column( $reports, 'error' ) );
        $conflicts = array_sum( array_column( $reports, 'conflicts' ) );

        if ( ! $failed ) {
            AVCF_DB::execute( $wpdb->prepare(
                'UPDATE ' . AVCF_DB::ident( self::table() ) . ' SET reverted_at = %s, reverted_by = %d, undo_report = %s WHERE change_id = %s',
                gmdate( 'Y-m-d H:i:s' ), get_current_user_id(), wp_json_encode( $reports ), (string) $change_id
            ) );
        }

        self::flush_caches();

        return [
            'success' => ! $failed,
            'message' => $failed
                ? 'Undo stopped: ' . implode( ' ', array_filter( array_column( $reports, 'error' ) ) )
                : sprintf( 'Change undone%s.', $conflicts ? sprintf( '; %d row(s) changed since were left as they are', $conflicts ) : '' ),
            'data'    => [ 'change_id' => $change_id, 'entries' => $reports ],
        ];
    }

    /** Clear WordPress's object cache after a direct write, so cached options and posts are not served stale. */
    public static function flush_caches() {
        if ( function_exists( 'wp_cache_flush' ) ) {
            wp_cache_flush();
        }
    }

    public static function pack( $payload ) {
        if ( null === $payload ) {
            return null;
        }

        $json = (string) wp_json_encode( $payload );

        return function_exists( 'gzcompress' ) ? 'z:' . base64_encode( gzcompress( $json, 6 ) ) : $json;
    }

    public static function unpack( $stored ) {
        if ( null === $stored || '' === $stored ) {
            return null;
        }

        $json = 0 === strpos( $stored, 'z:' ) ? gzuncompress( base64_decode( substr( $stored, 2 ) ) ) : $stored;

        return json_decode( (string) $json, true );
    }

    /* ------------------------------- undo ---------------------------------- */

    private static function undo_entry( array $entry, $force ) {
        $payload = self::unpack( $entry['payload'] );

        switch ( $entry['kind'] ) {
            case self::KIND_ROWS_UPDATE:
                return self::undo_update( $payload, $force );
            case self::KIND_ROWS_DELETE:
            case self::KIND_ROWS_RESTORE:
                return self::undo_delete( $payload );
            case self::KIND_ROWS_INSERT:
                return self::undo_insert( $payload, $force );
            case self::KIND_TABLE_SNAPSHOT:
                return self::undo_table_snapshot( $payload, $force );
            case self::KIND_TABLE_CREATED:
                return self::undo_table_created( $payload, $force );
            case self::KIND_INVERSE:
                return self::undo_inverse( $payload, $force );
            case self::KIND_AUTOLOAD:
                return self::undo_autoload( $payload, $force );
        }

        return [ 'restored' => 0, 'conflicts' => 0, 'error' => 'This change kept nothing to undo it with.' ];
    }

    /** Put updated rows back, skipping any that changed again since. */
    private static function undo_update( array $p, $force ) {
        $current  = AVCF_DB_Snapshot::rows_by_keys( $p['table'], $p['columns'], $p['pk'], array_map( function ( $row ) use ( $p ) { return AVCF_DB_Snapshot::key_of( $row, $p['pk'] ); }, $p['before'] ) );
        $restored = 0;
        $conflict = 0;

        AVCF_DB::begin();
        foreach ( $p['before'] as $row ) {
            $key = wp_json_encode( AVCF_DB_Snapshot::key_of( $row, $p['pk'] ) );
            $now = isset( $current[ $key ] ) ? AVCF_DB_Snapshot::row_fingerprint( $current[ $key ] ) : null;

            if ( ! $force && $now !== ( $p['after'][ $key ] ?? null ) ) {
                $conflict++;
                continue;
            }

            $set    = implode( ', ', array_map( function ( $c ) use ( $row ) { return AVCF_DB::ident( $c ) . ' = ' . AVCF_DB::literal( $row[ $c ] ); }, $p['columns'] ) );
            $result = AVCF_DB::execute( 'UPDATE ' . AVCF_DB::ident( $p['table'] ) . ' SET ' . $set . ' WHERE ' . AVCF_DB::key_condition( $p['pk'], [ AVCF_DB_Snapshot::key_of( $row, $p['pk'] ) ] ), AVCF_DB::WRITE_TIMEOUT );

            if ( ! $result['ok'] ) {
                AVCF_DB::rollback();
                return [ 'restored' => 0, 'conflicts' => $conflict, 'error' => $result['error'] ];
            }
            $restored++;
        }
        AVCF_DB::commit();

        return [ 'restored' => $restored, 'conflicts' => $conflict, 'error' => '' ];
    }

    /** Put deleted rows back, table by table; rows whose key is in use again are conflicts. */
    private static function undo_delete( array $p ) {
        $restored = 0;
        $conflict = 0;
        $terms    = [];

        foreach ( isset( $p['sets'] ) ? $p['sets'] : [ $p ] as $set ) {
            $result = AVCF_DB_Snapshot::insert_missing( $set['table'], $set['columns'], $set['pk'], $set['rows'] );
            if ( '' !== $result['error'] ) {
                return [ 'restored' => $restored, 'conflicts' => $conflict, 'error' => $result['error'] ];
            }
            $restored += $result['inserted'];
            $conflict += $result['present'];

            if ( isset( $set['term_taxonomy_ids'] ) ) {
                $terms = array_merge( $terms, $set['term_taxonomy_ids'] );
            }
        }

        self::recount_terms( $terms );

        return [ 'restored' => $restored, 'conflicts' => $conflict, 'error' => '' ];
    }

    /** Remove inserted rows, leaving any that have been edited since. */
    private static function undo_insert( array $p, $force ) {
        $current = AVCF_DB_Snapshot::rows_by_keys( $p['table'], $p['columns'], $p['pk'], $p['keys'] );
        $remove  = [];
        $conflict = 0;

        foreach ( $p['keys'] as $key ) {
            $k = wp_json_encode( $key );
            if ( ! isset( $current[ $k ] ) ) {
                continue;
            }
            if ( ! $force && AVCF_DB_Snapshot::row_fingerprint( $current[ $k ] ) !== ( $p['after'][ $k ] ?? null ) ) {
                $conflict++;
                continue;
            }
            $remove[] = $key;
        }

        if ( empty( $remove ) ) {
            return [ 'restored' => 0, 'conflicts' => $conflict, 'error' => '' ];
        }

        $result = AVCF_DB::execute( 'DELETE FROM ' . AVCF_DB::ident( $p['table'] ) . ' WHERE ' . AVCF_DB::key_condition( $p['pk'], $remove ), AVCF_DB::WRITE_TIMEOUT );

        return [ 'restored' => $result['affected'], 'conflicts' => $conflict, 'error' => $result['ok'] ? '' : $result['error'] ];
    }

    /** Recreate a table from its saved definition and rows, if nothing has touched it since. */
    private static function undo_table_snapshot( array $p, $force ) {
        $state = self::table_state( $p['table'] );

        if ( ! $force && $state !== $p['after_state'] ) {
            return [ 'restored' => 0, 'conflicts' => 1, 'error' => sprintf( '%s has changed since; undoing would lose that. Pass force:true to restore it anyway.', $p['table'] ) ];
        }

        $drop = AVCF_DB::execute( 'DROP TABLE IF EXISTS ' . AVCF_DB::ident( $p['table'] ), AVCF_DB::WRITE_TIMEOUT );
        $make = $drop['ok'] ? AVCF_DB::execute( $p['create'], AVCF_DB::WRITE_TIMEOUT ) : $drop;

        if ( ! $make['ok'] ) {
            return [ 'restored' => 0, 'conflicts' => 0, 'error' => 'Could not recreate ' . $p['table'] . ': ' . $make['error'] ];
        }

        $result = AVCF_DB_Snapshot::insert_missing( $p['table'], $p['columns'], [], $p['rows'] );

        return [ 'restored' => $result['inserted'], 'conflicts' => 0, 'error' => $result['error'] ];
    }

    private static function undo_table_created( array $p, $force ) {
        $state = self::table_state( $p['table'] );

        if ( 'absent' === $state ) {
            return [ 'restored' => 0, 'conflicts' => 0, 'error' => '' ];
        }
        if ( ! $force && $state !== $p['after_state'] ) {
            return [ 'restored' => 0, 'conflicts' => 1, 'error' => sprintf( '%s has rows or changes since it was created. Pass force:true to drop it anyway.', $p['table'] ) ];
        }

        $result = AVCF_DB::execute( 'DROP TABLE ' . AVCF_DB::ident( $p['table'] ), AVCF_DB::WRITE_TIMEOUT );

        return [ 'restored' => 1, 'conflicts' => 0, 'error' => $result['ok'] ? '' : $result['error'] ];
    }

    /** Run the statements that reverse an index change, a rename or a setting. */
    private static function undo_inverse( array $p, $force ) {
        if ( ! $force && isset( $p['check'] ) && ! self::inverse_still_applies( $p['check'] ) ) {
            return [ 'restored' => 0, 'conflicts' => 1, 'error' => 'What this change did has since been changed again. Pass force:true to reverse it anyway.' ];
        }

        foreach ( $p['statements'] as $statement ) {
            $result = AVCF_DB::execute( $statement, 0 === stripos( $statement, 'SET ' ) ? null : AVCF_DB::WRITE_TIMEOUT );
            if ( ! $result['ok'] ) {
                return [ 'restored' => 0, 'conflicts' => 0, 'error' => $result['error'] ];
            }
        }

        return [ 'restored' => count( $p['statements'] ), 'conflicts' => 0, 'error' => '' ];
    }

    private static function undo_autoload( array $p, $force ) {
        global $wpdb;

        $restored = 0;
        $conflict = 0;

        foreach ( $p['options'] as $name => $values ) {
            $now = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", $name ) );
            if ( ! $force && $now !== $values['after'] ) {
                $conflict++;
                continue;
            }
            $wpdb->update( $wpdb->options, [ 'autoload' => $values['before'] ], [ 'option_name' => $name ] );
            $restored++;
        }

        return [ 'restored' => $restored, 'conflicts' => $conflict, 'error' => '' ];
    }

    /* ------------------------------ helpers -------------------------------- */

    /** A table's definition and contents as one value: "absent", or a hash of both. */
    public static function table_state( $table ) {
        $create = AVCF_DB::create_statement( $table );

        if ( null === $create ) {
            return 'absent';
        }

        $checksum = AVCF_DB::select( 'CHECKSUM TABLE ' . AVCF_DB::ident( $table ), AVCF_DB::WRITE_TIMEOUT );

        return hash( 'sha256', $create . '|' . ( isset( $checksum[0]['Checksum'] ) ? $checksum[0]['Checksum'] : '' ) );
    }

    private static function inverse_still_applies( array $check ) {
        if ( isset( $check['index_exists'] ) ) {
            return isset( AVCF_DB::indexes( $check['table'] )[ $check['index_exists'] ] );
        }
        if ( isset( $check['index_absent'] ) ) {
            return ! isset( AVCF_DB::indexes( $check['table'] )[ $check['index_absent'] ] );
        }
        if ( isset( $check['table_exists'] ) ) {
            return null !== AVCF_DB::table( $check['table_exists'] ) && null === AVCF_DB::table( $check['table_absent'] );
        }
        if ( isset( $check['globals'] ) ) {
            foreach ( $check['globals'] as $name => $value ) {
                if ( (string) AVCF_DB::scalar( 'SELECT @@GLOBAL.' . $name ) !== (string) $value ) {
                    return false;
                }
            }
        }

        return true;
    }

    private static function recount_terms( array $term_taxonomy_ids ) {
        global $wpdb;

        $ids = array_values( array_unique( array_map( 'intval', $term_taxonomy_ids ) ) );

        if ( empty( $ids ) || ! function_exists( 'wp_update_term_count_now' ) ) {
            return;
        }

        $rows = $wpdb->get_results( "SELECT term_taxonomy_id, taxonomy FROM {$wpdb->term_taxonomy} WHERE term_taxonomy_id IN (" . implode( ',', $ids ) . ')', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL

        $by_taxonomy = [];
        foreach ( (array) $rows as $row ) {
            $by_taxonomy[ $row['taxonomy'] ][] = (int) $row['term_taxonomy_id'];
        }
        foreach ( $by_taxonomy as $taxonomy => $tt_ids ) {
            wp_update_term_count_now( $tt_ids, $taxonomy );
        }
    }
}
