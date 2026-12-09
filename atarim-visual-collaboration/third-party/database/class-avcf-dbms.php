<?php
/**
 * What the database cluster needs to know about the database system behind the site.
 *
 * Everything specific to one system — how to bound a statement's run time, how
 * to ask for a plan and read it back, which releases are supported, which
 * features exist, which server settings may be changed — lives behind this
 * interface. The abilities and helpers in third-party/database/ talk only to it,
 * so supporting another system means adding one implementation and listing it
 * in AVCF_DB::SYSTEMS.
 *
 * @package atarim-visual-collaboration
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

interface AVCF_DBMS {

    /** Whether a server reporting this version string is this engine. */
    public static function matches( $server_info );

    /** Display name, e.g. "MariaDB". */
    public function name();

    /** Cluster slug and tool-name prefix, e.g. "mariadb" for atarim/mariadb-*. */
    public function slug();

    /** "major.minor.patch", or null when it cannot be read. */
    public function version();

    /** Wrap a statement so the server abandons it after $timeout seconds. Null leaves it unbounded. */
    public function bounded( $sql, $timeout );

    /** Whether bounded() can limit this kind of statement (a SET, for one, cannot be wrapped). */
    public function can_bound( $verb );

    /**
     * Statements that produce a JSON plan for $sql, run in order on one
     * connection; the last returns the plan. $analyze also runs the query and
     * reports real row counts.
     *
     * @return string[]
     */
    public function explain_statements( $sql, $analyze );

    /** Whether explain_statements( …, true ) can run the query and report actual rows. */
    public function analyze_supported();

    /** Whether window functions (ROW_NUMBER() OVER …) are available. */
    public function window_functions_supported();

    /**
     * Every table access in a decoded JSON plan, each as
     * [ table, access_type, key, possible_keys, rows, actual_rows, filtered, condition ].
     */
    public function plan_tables( array $plan );

    /** Rows changed by the previous statement on this connection. */
    public function affected_rows_sql();

    /** Release support: [ series, lts, end_of_life, past_end_of_life ]. */
    public function support_status();

    /** A finding about this release's support, or null when the engine has nothing to say. */
    public function release_finding();

    /** Whether the VECTOR type is available. */
    public function vector_supported();

    /** A finding about vector search, or null when the engine has no such feature. */
    public function vector_finding();

    /** Whether columns can be declared INVISIBLE (hidden from SELECT * and positional INSERT). */
    public function invisible_columns_supported();

    /** Whether INSERT … RETURNING is available, which lets an insert record the keys it created. */
    public function insert_returning_supported();

    /** Server variables SET GLOBAL may change through run-sql. */
    public function settable_globals();
}
