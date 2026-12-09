<?php
/**
 * MySQL (and MySQL-compatible builds such as Percona Server), as the database
 * cluster sees it.
 *
 * Differences from MariaDB that the cluster has to work around:
 *   - Only SELECT can be given a time limit (the MAX_EXECUTION_TIME hint), so
 *     writes and schema changes run until they finish.
 *   - No INSERT … RETURNING, so inserts made through run-sql cannot record the
 *     keys they created and need allow_no_undo.
 *   - EXPLAIN ANALYZE reports JSON only from 8.3, in a different plan shape,
 *     switched on per connection.
 *   - Window functions from 8.0, INVISIBLE columns from 8.0.23.
 *   - No vector search in the community server.
 *
 * @package atarim-visual-collaboration
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class AVCF_MySQL_DBMS implements AVCF_DBMS {

    const ANALYZE_JSON_MIN_VERSION = '8.3.0';

    const WINDOW_FUNCTIONS_MIN_VERSION = '8.0.0';

    const INVISIBLE_MIN_VERSION = '8.0.23';

    /** Series whose support has ended, with the date it ended. */
    const ENDED = [
        '5.5' => '2018-12-03',
        '5.6' => '2021-02-05',
        '5.7' => '2023-10-31',
        '8.0' => '2026-04-30',
    ];

    /** Long-term support series still supported. */
    const LTS = [ '8.4' ];

    /** Settings that tune performance or diagnostics; nothing that writes files or changes who may connect. */
    const SETTABLE_GLOBALS = [
        'slow_query_log', 'long_query_time', 'log_queries_not_using_indexes', 'min_examined_row_limit',
        'innodb_buffer_pool_size', 'innodb_io_capacity', 'innodb_io_capacity_max', 'innodb_flush_log_at_trx_commit',
        'max_connections', 'wait_timeout', 'interactive_timeout', 'max_execution_time',
        'tmp_table_size', 'max_heap_table_size', 'table_open_cache', 'table_definition_cache',
        'sort_buffer_size', 'join_buffer_size', 'read_rnd_buffer_size',
    ];

    /** @var string */
    private $server_info;

    public function __construct( $server_info ) {
        $this->server_info = (string) $server_info;
    }

    /** Any server reporting a plain version number that is not MariaDB. */
    public static function matches( $server_info ) {
        return false === stripos( (string) $server_info, 'mariadb' ) && 1 === preg_match( '/^\d+\.\d+\.\d+/', (string) $server_info );
    }

    public function name() {
        return 'MySQL';
    }

    public function slug() {
        return 'mysql';
    }

    public function version() {
        return preg_match( '/^(\d+\.\d+\.\d+)/', $this->server_info, $m ) ? $m[1] : null;
    }

    /** The optimizer hint goes straight after the statement's leading SELECT. */
    public function bounded( $sql, $timeout ) {
        if ( null === $timeout ) {
            return $sql;
        }

        return preg_replace( '/^\s*SELECT\b/i', 'SELECT /*+ MAX_EXECUTION_TIME(' . ( (int) $timeout * 1000 ) . ') */', $sql, 1 );
    }

    public function can_bound( $verb ) {
        return 'SELECT' === strtoupper( (string) $verb );
    }

    public function explain_statements( $sql, $analyze ) {
        if ( $analyze && $this->analyze_supported() ) {
            return [ 'SET SESSION explain_json_format_version = 2', 'EXPLAIN ANALYZE FORMAT=JSON ' . $sql ];
        }

        return [ 'EXPLAIN FORMAT=JSON ' . $sql ];
    }

    public function analyze_supported() {
        return $this->at_least( self::ANALYZE_JSON_MIN_VERSION );
    }

    public function window_functions_supported() {
        return $this->at_least( self::WINDOW_FUNCTIONS_MIN_VERSION );
    }

    /**
     * Reads both plan shapes: the classic one (query_block / table) and the
     * iterator one EXPLAIN ANALYZE produces (inputs / operation), which a
     * connection keeps using for plain EXPLAINs once switched on.
     */
    public function plan_tables( array $plan ) {
        $out = [];
        $this->collect( $plan, $out );

        return $out;
    }

    public function affected_rows_sql() {
        return 'SELECT ROW_COUNT()';
    }

    public function support_status() {
        $series = $this->series();

        if ( isset( self::ENDED[ $series ] ) ) {
            return [ 'series' => $series, 'lts' => true, 'end_of_life' => self::ENDED[ $series ], 'past_end_of_life' => gmdate( 'Y-m-d' ) > self::ENDED[ $series ] ];
        }

        return [ 'series' => $series, 'lts' => in_array( $series, self::LTS, true ), 'end_of_life' => null, 'past_end_of_life' => in_array( $series, self::LTS, true ) ? false : null ];
    }

    public function release_finding() {
        $support = $this->support_status();
        $upgrade = 'Upgrade to a supported long-term release: MySQL 8.4 LTS, or MariaDB 11.8 LTS, which also adds vector search.';

        if ( $support['past_end_of_life'] ) {
            return [
                'status'         => 'critical',
                'detail'         => sprintf( 'MySQL %s support ended on %s; it no longer gets security fixes.', $support['series'], $support['end_of_life'] ),
                'recommendation' => $upgrade,
                'support'        => $support,
            ];
        }

        if ( $support['lts'] ) {
            return [ 'status' => 'ok', 'detail' => sprintf( 'MySQL %s is a supported long-term release.', $support['series'] ), 'recommendation' => null, 'support' => $support ];
        }

        return [
            'status'         => 'info',
            'detail'         => sprintf( 'MySQL %s is not a release series this check has support dates for.', $support['series'] ),
            'recommendation' => 'Check Oracle\'s MySQL lifecycle page. Innovation releases are supported only until the next one ships; ' . lcfirst( $upgrade ),
            'support'        => $support,
        ];
    }

    public function vector_supported() {
        return false;
    }

    public function vector_finding() {
        return [
            'status'         => 'info',
            'detail'         => 'MySQL\'s community server has no vector search: no distance function and no vector index.',
            'recommendation' => 'MariaDB 11.8 LTS has native vector search, which semantic site search and related-content features can use in the site\'s own database.',
        ];
    }

    public function invisible_columns_supported() {
        return $this->at_least( self::INVISIBLE_MIN_VERSION );
    }

    public function insert_returning_supported() {
        return false;
    }

    public function settable_globals() {
        return self::SETTABLE_GLOBALS;
    }

    private function series() {
        return implode( '.', array_slice( explode( '.', (string) $this->version() ), 0, 2 ) );
    }

    private function at_least( $version ) {
        return null !== $this->version() && version_compare( $this->version(), $version, '>=' );
    }

    private function collect( $node, array &$out ) {
        if ( ! is_array( $node ) ) {
            return;
        }

        if ( isset( $node['table_name'], $node['access_type'] ) ) {
            $out[] = isset( $node['operation'] ) ? $this->iterator_access( $node ) : $this->classic_access( $node );
        }

        foreach ( $node as $child ) {
            $this->collect( $child, $out );
        }
    }

    private function classic_access( array $node ) {
        return [
            'table'         => $node['table_name'],
            'access_type'   => $node['access_type'],
            'key'           => isset( $node['key'] ) ? $node['key'] : null,
            'possible_keys' => isset( $node['possible_keys'] ) ? $node['possible_keys'] : [],
            'rows'          => isset( $node['rows_examined_per_scan'] ) ? (int) $node['rows_examined_per_scan'] : null,
            'actual_rows'   => null,
            'filtered'      => isset( $node['filtered'] ) ? (float) $node['filtered'] : null,
            'condition'     => isset( $node['attached_condition'] ) ? $node['attached_condition'] : null,
        ];
    }

    /** Iterator plans name the access by operation; map it onto the classic access types. */
    private function iterator_access( array $node ) {
        $operation = (string) $node['operation'];
        $types     = [ 'Table scan' => 'ALL', 'Covering index scan' => 'index', 'Index scan' => 'index', 'Index range scan' => 'range', 'Covering index range scan' => 'range', 'Single-row index lookup' => 'eq_ref', 'Single-row covering index lookup' => 'eq_ref', 'Covering index lookup' => 'ref', 'Index lookup' => 'ref', 'Constant row' => 'const' ];
        $type      = $node['access_type'];

        foreach ( $types as $prefix => $classic ) {
            if ( 0 === strpos( $operation, $prefix ) ) {
                $type = $classic;
                break;
            }
        }

        return [
            'table'         => $node['table_name'],
            'access_type'   => $type,
            'key'           => isset( $node['index_name'] ) ? $node['index_name'] : null,
            'possible_keys' => [],
            'rows'          => isset( $node['estimated_rows'] ) ? (int) round( $node['estimated_rows'] ) : null,
            'actual_rows'   => isset( $node['actual_rows'] ) ? (float) $node['actual_rows'] * ( isset( $node['actual_loops'] ) ? (int) $node['actual_loops'] : 1 ) : null,
            'filtered'      => null,
            'condition'     => isset( $node['lookup_condition'] ) ? $node['lookup_condition'] : null,
        ];
    }
}
