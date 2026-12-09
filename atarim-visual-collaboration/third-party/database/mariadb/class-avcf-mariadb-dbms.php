<?php
/**
 * MariaDB, as the database cluster sees it.
 *
 * @package atarim-visual-collaboration
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class AVCF_MariaDB_DBMS implements AVCF_DBMS {

    /** First release where the VECTOR type and vector indexes are GA. */
    const VECTOR_MIN_VERSION = '11.7.0';

    /** First release with INSERT … RETURNING. */
    const RETURNING_MIN_VERSION = '10.5.0';

    /** First release with INVISIBLE columns. */
    const INVISIBLE_MIN_VERSION = '10.3.3';

    /** Long-term support releases and the date community support ends (10.2 and 10.3 predate the label but had the same five years). */
    const LTS_END_OF_LIFE = [
        '10.2'  => '2022-05-23',
        '10.3'  => '2023-05-25',
        '10.4'  => '2024-06-18',
        '10.5'  => '2025-06-24',
        '10.6'  => '2026-07-06',
        '10.11' => '2028-02-16',
        '11.4'  => '2029-05-29',
        '11.8'  => '2030-06-04',
    ];

    /** Settings that tune performance or diagnostics; nothing that writes files or changes who may connect. */
    const SETTABLE_GLOBALS = [
        'slow_query_log', 'long_query_time', 'log_slow_verbosity', 'log_queries_not_using_indexes', 'min_examined_row_limit',
        'innodb_buffer_pool_size', 'innodb_io_capacity', 'innodb_io_capacity_max', 'innodb_flush_log_at_trx_commit',
        'max_connections', 'wait_timeout', 'interactive_timeout', 'max_statement_time',
        'tmp_table_size', 'max_heap_table_size', 'table_open_cache', 'table_definition_cache',
        'sort_buffer_size', 'join_buffer_size', 'read_rnd_buffer_size', 'query_cache_size', 'query_cache_type',
        'mhnsw_max_cache_size', 'mhnsw_default_m', 'mhnsw_ef_search',
    ];

    /** @var bool|null Per-request cache of the vector probe. */
    private static $vector_probe = null;

    /** @var string */
    private $server_info;

    public function __construct( $server_info ) {
        $this->server_info = (string) $server_info;
    }

    public static function matches( $server_info ) {
        return false !== stripos( (string) $server_info, 'mariadb' );
    }

    public function name() {
        return 'MariaDB';
    }

    public function slug() {
        return 'mariadb';
    }

    /**
     * The "5.5.5-" prefix some client libraries add is a replication-compatibility
     * shim, so the version is the one directly before "-MariaDB".
     */
    public function version() {
        if ( preg_match( '/(\d+\.\d+\.\d+)-MariaDB/i', $this->server_info, $m ) ) {
            return $m[1];
        }

        return preg_match( '/(\d+\.\d+\.\d+)/', $this->server_info, $m ) ? $m[1] : null;
    }

    public function bounded( $sql, $timeout ) {
        return null === $timeout ? $sql : 'SET STATEMENT max_statement_time=' . (int) $timeout . ' FOR ' . $sql;
    }

    public function can_bound( $verb ) {
        return ! in_array( strtoupper( (string) $verb ), [ 'SET', 'START', 'COMMIT', 'ROLLBACK' ], true );
    }

    public function explain_statements( $sql, $analyze ) {
        return [ ( $analyze ? 'ANALYZE' : 'EXPLAIN' ) . ' FORMAT=JSON ' . $sql ];
    }

    public function analyze_supported() {
        return true;
    }

    public function window_functions_supported() {
        return true;
    }

    public function plan_tables( array $plan ) {
        $out = [];
        $this->collect( $plan, $out );

        return $out;
    }

    public function affected_rows_sql() {
        return 'SELECT ROW_COUNT()';
    }

    public function support_status() {
        $series = implode( '.', array_slice( explode( '.', (string) $this->version() ), 0, 2 ) );

        if ( ! isset( self::LTS_END_OF_LIFE[ $series ] ) ) {
            return [ 'series' => $series, 'lts' => false, 'end_of_life' => null, 'past_end_of_life' => null ];
        }

        $eol = self::LTS_END_OF_LIFE[ $series ];

        return [ 'series' => $series, 'lts' => true, 'end_of_life' => $eol, 'past_end_of_life' => gmdate( 'Y-m-d' ) > $eol ];
    }

    public function release_finding() {
        $support = $this->support_status();

        if ( ! $support['lts'] ) {
            return [
                'status'         => 'info',
                'detail'         => sprintf( 'MariaDB %s is not a long-term support release.', $support['series'] ),
                'recommendation' => 'Short-term releases get about a year of fixes. Prefer an LTS release such as 11.8 for production.',
                'support'        => $support,
            ];
        }

        return [
            'status'         => $support['past_end_of_life'] ? 'critical' : 'ok',
            'detail'         => sprintf( 'MariaDB %s is LTS; community support %s %s.', $support['series'], $support['past_end_of_life'] ? 'ended' : 'runs to', $support['end_of_life'] ),
            'recommendation' => $support['past_end_of_life'] ? 'Upgrade to a supported LTS release (11.8 is current) — this one no longer gets security fixes.' : null,
            'support'        => $support,
        ];
    }

    public function vector_supported() {
        $version = $this->version();

        if ( null === $version || version_compare( $version, self::VECTOR_MIN_VERSION, '<' ) ) {
            return false;
        }

        if ( null === self::$vector_probe ) {
            self::$vector_probe = null !== AVCF_DB::scalar( "SELECT VEC_ToText(VEC_FromText('[1]'))" );
        }

        return self::$vector_probe;
    }

    public function vector_finding() {
        $supported = $this->vector_supported();

        return [
            'status'         => $supported ? 'ok' : 'info',
            'detail'         => $supported ? 'This server supports the VECTOR type and vector indexes.' : sprintf( 'MariaDB %s has no vector search; it arrived in 11.7.', $this->version() ),
            'recommendation' => $supported ? null : 'Upgrading to MariaDB 11.8 LTS adds native vector search, which semantic site search and related-content features can use.',
        ];
    }

    public function invisible_columns_supported() {
        return null !== $this->version() && version_compare( $this->version(), self::INVISIBLE_MIN_VERSION, '>=' );
    }

    public function insert_returning_supported() {
        return null !== $this->version() && version_compare( $this->version(), self::RETURNING_MIN_VERSION, '>=' );
    }

    public function settable_globals() {
        return self::SETTABLE_GLOBALS;
    }

    /**
     * Walk a FORMAT=JSON plan and collect every table access, wherever the
     * optimizer nested it (subqueries, unions, materialisation). ANALYZE plans
     * add r_rows, the rows actually read.
     */
    private function collect( $node, array &$out ) {
        if ( ! is_array( $node ) ) {
            return;
        }

        if ( isset( $node['table_name'], $node['access_type'] ) ) {
            $out[] = [
                'table'         => $node['table_name'],
                'access_type'   => $node['access_type'],
                'key'           => isset( $node['key'] ) ? $node['key'] : null,
                'possible_keys' => isset( $node['possible_keys'] ) ? $node['possible_keys'] : [],
                'rows'          => isset( $node['rows'] ) ? (int) $node['rows'] : null,
                'actual_rows'   => isset( $node['r_rows'] ) ? (float) $node['r_rows'] : null,
                'filtered'      => isset( $node['filtered'] ) ? (float) $node['filtered'] : null,
                'condition'     => isset( $node['attached_condition'] ) ? $node['attached_condition'] : null,
            ];
        }

        foreach ( $node as $child ) {
            $this->collect( $child, $out );
        }
    }
}
