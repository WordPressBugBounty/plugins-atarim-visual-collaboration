<?php
/**
 * Database helpers shared by the database cluster.
 *
 * Every statement is bounded by the system's time limit, so one call can never
 * hold a connection open indefinitely. Errors are returned, not echoed: wpdb's
 * own error output is suppressed for the duration of each call. Nothing in here
 * is specific to one database system; that lives in the AVCF_DBMS implementations.
 *
 * @package atarim-visual-collaboration
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class AVCF_DB {

    /** Database systems tried in order against the server's version string. */
    const SYSTEMS = [ 'AVCF_MariaDB_DBMS', 'AVCF_MySQL_DBMS' ];

    /** Seconds a read may run. */
    const READ_TIMEOUT = 5;

    /** Seconds a write or schema change may run; an interrupted statement is rolled back by the server. */
    const WRITE_TIMEOUT = 300;

    /** Names of the tables this cluster keeps for itself, without the prefix. */
    const OWN_TABLES = [ 'avcf_db_changes', 'avcf_db_reads', 'avcf_db_slow_queries' ];

    /** @var AVCF_DBMS|null|false False until resolved. */
    private static $dbms = false;

    /** @var string */
    private static $last_error = '';

    /**
     * The database system behind this site, or null when it is not one the cluster supports.
     *
     * @return AVCF_DBMS|null
     */
    public static function dbms() {
        if ( false === self::$dbms ) {
            self::$dbms = self::detect();
        }

        return self::$dbms;
    }

    /** Forget the resolved system, for callers that swap the connection. */
    public static function reset() {
        self::$dbms = false;
    }

    public static function last_error() {
        return self::$last_error;
    }

    /**
     * Run a read query. Returns rows, or null when the server rejected or timed out the query.
     *
     * Also the way to run a write that returns rows (INSERT … RETURNING): wpdb
     * only collects a result set for statements it does not recognise as writes,
     * and the bounded form of a statement never starts with the write verb.
     *
     * @return array|null
     */
    public static function select( $sql, $timeout = self::READ_TIMEOUT ) {
        global $wpdb;

        $suppress         = $wpdb->suppress_errors( true );
        $rows             = $wpdb->get_results( self::bound( $sql, $timeout ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
        self::$last_error = $wpdb->last_error;
        $wpdb->suppress_errors( $suppress );

        return '' === self::$last_error && is_array( $rows ) ? $rows : null;
    }

    /** First column of the first row, or null on failure. */
    public static function scalar( $sql, $timeout = self::READ_TIMEOUT ) {
        $rows = self::select( $sql, $timeout );

        if ( empty( $rows ) ) {
            return null;
        }

        $first = reset( $rows );

        return reset( $first );
    }

    /**
     * Run a write or schema statement.
     *
     * @return array{ok: bool, error: string, affected: int}
     */
    public static function execute( $sql, $timeout = self::READ_TIMEOUT ) {
        global $wpdb;

        $suppress         = $wpdb->suppress_errors( true );
        $result           = $wpdb->query( self::bound( $sql, $timeout ) ); // phpcs:ignore WordPress.DB.PreparedSQL
        self::$last_error = $wpdb->last_error;
        $affected         = '' === self::$last_error && self::dbms() ? $wpdb->get_var( self::dbms()->affected_rows_sql() ) : null;
        $wpdb->suppress_errors( $suppress );

        return [
            'ok'       => false !== $result && '' === self::$last_error,
            'error'    => self::$last_error,
            'affected' => max( 0, (int) $affected ),
        ];
    }

    public static function begin() {
        return self::execute( 'START TRANSACTION', null )['ok'];
    }

    public static function commit() {
        return self::execute( 'COMMIT', null )['ok'];
    }

    public static function rollback() {
        self::execute( 'ROLLBACK', null );
    }

    /**
     * The JSON plan for a query, or null.
     *
     * @return array|null
     */
    public static function explain( $sql, $analyze, $timeout = self::READ_TIMEOUT ) {
        $statements = self::dbms()->explain_statements( $sql, $analyze );
        $last       = array_pop( $statements );

        foreach ( $statements as $setup ) {
            if ( ! self::execute( $setup, null )['ok'] ) {
                return null;
            }
        }

        $json = self::scalar( $last, $timeout );
        $plan = is_string( $json ) ? json_decode( $json, true ) : null;

        return is_array( $plan ) ? $plan : null;
    }

    /** Backtick-quote an identifier that has already been matched against information_schema. */
    public static function ident( $name ) {
        return '`' . str_replace( '`', '``', (string) $name ) . '`';
    }

    /** A SQL literal for a value read back from the database: NULL, a quoted string, or hex for bytes. */
    public static function literal( $value ) {
        if ( null === $value ) {
            return 'NULL';
        }

        if ( is_array( $value ) && isset( $value['hex'] ) ) {
            return '' === $value['hex'] ? "''" : '0x' . $value['hex'];
        }

        return "'" . esc_sql( (string) $value ) . "'";
    }

    /**
     * One table in this database, or null. Exact name match, so the returned
     * name is safe to quote and use in DDL.
     *
     * @return array|null
     */
    public static function table( $name ) {
        global $wpdb;

        if ( ! is_string( $name ) || '' === $name ) {
            return null;
        }

        $rows = self::select( $wpdb->prepare(
            'SELECT TABLE_NAME AS name, ENGINE AS engine, TABLE_ROWS AS row_estimate, DATA_LENGTH AS data_bytes,
                INDEX_LENGTH AS index_bytes, DATA_FREE AS free_bytes, TABLE_COLLATION AS collation
            FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = \'BASE TABLE\' AND TABLE_NAME = %s',
            $name
        ) );

        return empty( $rows ) ? null : $rows[0];
    }

    public static function table_bytes( array $table ) {
        return (int) $table['data_bytes'] + (int) $table['index_bytes'];
    }

    /** Whether a table name carries this site's WordPress prefix. */
    public static function is_wordpress_table( $name ) {
        global $wpdb;

        return 0 === strpos( (string) $name, $wpdb->base_prefix );
    }

    /** Whether a table is one this cluster keeps for itself. */
    public static function is_own_table( $name ) {
        global $wpdb;

        foreach ( self::OWN_TABLES as $own ) {
            if ( 0 === strcasecmp( (string) $name, $wpdb->base_prefix . $own ) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Columns of a table keyed by name, including invisible ones.
     *
     * @return array<string, array>
     */
    public static function columns( $table ) {
        global $wpdb;

        $rows = self::select( $wpdb->prepare(
            'SELECT COLUMN_NAME AS name, DATA_TYPE AS data_type, COLUMN_TYPE AS type, IS_NULLABLE = \'YES\' AS nullable, EXTRA AS extra
            FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s ORDER BY ORDINAL_POSITION',
            $table
        ) );

        $out = [];
        foreach ( (array) $rows as $row ) {
            $row['nullable']    = (bool) $row['nullable'];
            $row['generated']   = false !== stripos( (string) $row['extra'], 'GENERATED' ) || false !== stripos( (string) $row['extra'], 'PERSISTENT' );
            $out[ $row['name'] ] = $row;
        }

        return $out;
    }

    /** Columns that hold stored values, which a snapshot keeps and a restore writes back. */
    public static function stored_columns( $table ) {
        return array_keys( array_filter( self::columns( $table ), function ( $c ) { return ! $c['generated']; } ) );
    }

    /**
     * Indexes of a table keyed by name, each with its ordered columns.
     *
     * @return array<string, array{unique: bool, type: string, columns: string[]}>
     */
    public static function indexes( $table ) {
        global $wpdb;

        $rows = self::select( $wpdb->prepare(
            'SELECT INDEX_NAME AS name, NON_UNIQUE = 0 AS is_unique, INDEX_TYPE AS type, COLUMN_NAME AS column_name
            FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s
            ORDER BY INDEX_NAME, SEQ_IN_INDEX',
            $table
        ) );

        $out = [];
        foreach ( (array) $rows as $row ) {
            if ( ! isset( $out[ $row['name'] ] ) ) {
                $out[ $row['name'] ] = [ 'unique' => (bool) $row['is_unique'], 'type' => $row['type'], 'columns' => [] ];
            }
            $out[ $row['name'] ]['columns'][] = $row['column_name'];
        }

        return $out;
    }

    /** Primary key columns of a table, or an empty array. */
    public static function primary_key( $table ) {
        $indexes = self::indexes( $table );

        return isset( $indexes['PRIMARY'] ) ? $indexes['PRIMARY']['columns'] : [];
    }

    /** The CREATE TABLE statement for a table, or null. */
    public static function create_statement( $table ) {
        $rows = self::select( 'SHOW CREATE TABLE ' . self::ident( $table ) );

        return isset( $rows[0]['Create Table'] ) ? $rows[0]['Create Table'] : null;
    }

    /** Current database name, lower-cased. */
    public static function database() {
        return strtolower( (string) self::scalar( 'SELECT DATABASE()' ) );
    }

    /** The collation most WordPress tables use; the target when evening collations out. */
    public static function main_collation() {
        global $wpdb;

        $collation = self::scalar( $wpdb->prepare(
            "SELECT TABLE_COLLATION FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' AND TABLE_NAME LIKE %s AND TABLE_COLLATION LIKE 'utf8mb4%%'
            GROUP BY TABLE_COLLATION ORDER BY COUNT(*) DESC LIMIT 1",
            $wpdb->esc_like( $wpdb->base_prefix ) . '%'
        ) );

        if ( is_string( $collation ) && '' !== $collation ) {
            return $collation;
        }

        return ! empty( $wpdb->collate ) ? $wpdb->collate : 'utf8mb4_unicode_ci';
    }

    /**
     * A WHERE condition matching exactly these primary-key tuples.
     *
     * @param string[] $pk
     * @param array[]  $keys Each an ordered list of key values.
     */
    public static function key_condition( array $pk, array $keys ) {
        if ( empty( $keys ) ) {
            return '0 = 1';
        }

        $columns = implode( ', ', array_map( [ __CLASS__, 'ident' ], $pk ) );
        $tuples  = [];
        foreach ( $keys as $key ) {
            $tuples[] = '(' . implode( ', ', array_map( [ __CLASS__, 'literal' ], $key ) ) . ')';
        }

        return 1 === count( $pk )
            ? self::ident( $pk[0] ) . ' IN (' . implode( ', ', array_map( function ( $t ) { return substr( $t, 1, -1 ); }, $tuples ) ) . ')'
            : '(' . $columns . ') IN (' . implode( ', ', $tuples ) . ')';
    }

    private static function bound( $sql, $timeout ) {
        $dbms = self::dbms();
        $verb = strtoupper( (string) strtok( ltrim( (string) $sql ), " \t\r\n(" ) );

        if ( null === $dbms || null === $timeout || ! $dbms->can_bound( $verb ) ) {
            return $sql;
        }

        return $dbms->bounded( $sql, $timeout );
    }

    private static function detect() {
        global $wpdb;

        if ( ! isset( $wpdb ) || ! method_exists( $wpdb, 'db_server_info' ) ) {
            return null;
        }

        $info = (string) $wpdb->db_server_info();

        foreach ( self::SYSTEMS as $class ) {
            if ( class_exists( $class ) && $class::matches( $info ) ) {
                return new $class( $info );
            }
        }

        return null;
    }
}
