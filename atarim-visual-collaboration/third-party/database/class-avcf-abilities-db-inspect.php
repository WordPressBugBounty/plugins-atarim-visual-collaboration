<?php
/**
 * Database cluster — the read-only tools.
 *
 *   server-info, list-tables, describe-table, explain-query, health-check,
 *   plan-fixes, preview-sql, preview-cleanup, list-changes, list-slow-queries,
 *   and list-vector-indexes where the database supports vectors.
 *
 * Nothing here changes the site's data. The previews record what they read, so
 * the matching write can prove it touches only that (see AVCF_DB_Reads).
 * Arbitrary SELECTs stay with atarim/run-select-query, which owns the
 * credential redaction.
 *
 * @package atarim-visual-collaboration
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class AVCF_Abilities_DB_Inspect extends AVCF_Abilities_DB_Base {

    /** Autoloaded options above this many bytes slow every request (WordPress Site Health uses the same figure). */
    const AUTOLOAD_WARN_BYTES = 800000;

    /** Tools whose calls Atarim queues for human approval. */
    const GATED = [ 'run-sql', 'cleanup', 'undo-change' ];

    public function register() {
        if ( ! $this->available() ) {
            return;
        }

        $this->register_server_info();
        $this->register_list_tables();
        $this->register_describe_table();
        $this->register_explain_query();
        $this->register_health_check();
        $this->register_plan_fixes();
        $this->register_previews();
        $this->register_list_changes();
        $this->register_list_slow_queries();

        if ( $this->dbms->vector_supported() ) {
            $this->register_list_vector_indexes();
        }
    }

    /* ---------------------------- server-info --------------------------- */

    private function register_server_info() {
        $this->add(
            'server-info',
            'Server Info',
            sprintf( 'Report the %s server behind this WordPress site: version, release support, whether it supports vector search, uptime, key settings (InnoDB buffer pool, max connections, slow query log, character set, SQL mode) and the size of this database. Read-only.', $this->dbms->name() ),
            [],
            [],
            [ $this, 'server_info' ],
            $this->read_meta()
        );
    }

    public function server_info() {
        $settings = AVCF_DB::select(
            'SELECT @@innodb_buffer_pool_size AS innodb_buffer_pool_size, @@max_connections AS max_connections,
                @@slow_query_log AS slow_query_log, @@long_query_time AS long_query_time,
                @@character_set_server AS character_set_server, @@collation_server AS collation_server,
                @@sql_mode AS sql_mode, DATABASE() AS database_name'
        );
        $uptime = AVCF_DB::select( "SHOW GLOBAL STATUS LIKE 'Uptime'" );
        $size   = AVCF_DB::select( 'SELECT COUNT(*) AS tables, COALESCE(SUM(DATA_LENGTH + INDEX_LENGTH), 0) AS bytes FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()' );

        if ( null === $settings ) {
            return $this->fail( 'Could not read the server settings.' );
        }

        return $this->ok( sprintf( '%s %s.', $this->dbms->name(), $this->dbms->version() ), [
            'system'           => $this->dbms->name(),
            'version'          => $this->dbms->version(),
            'support'          => $this->dbms->support_status(),
            'vector_supported' => $this->dbms->vector_supported(),
            'uptime_seconds'   => isset( $uptime[0]['Value'] ) ? (int) $uptime[0]['Value'] : null,
            'settings'         => [
                'innodb_buffer_pool_size' => (int) $settings[0]['innodb_buffer_pool_size'],
                'max_connections'         => (int) $settings[0]['max_connections'],
                'slow_query_log'          => (bool) $settings[0]['slow_query_log'],
                'long_query_time'         => (float) $settings[0]['long_query_time'],
                'character_set_server'    => $settings[0]['character_set_server'],
                'collation_server'        => $settings[0]['collation_server'],
                'sql_mode'                => $settings[0]['sql_mode'],
                'database_name'           => $settings[0]['database_name'],
            ],
            'database'         => [
                'tables' => isset( $size[0]['tables'] ) ? (int) $size[0]['tables'] : null,
                'bytes'  => isset( $size[0]['bytes'] ) ? (int) $size[0]['bytes'] : null,
            ],
        ] );
    }

    /* ---------------------------- list-tables --------------------------- */

    private function register_list_tables() {
        $this->add(
            'list-tables',
            'List Tables',
            'List the tables in this WordPress database with engine, estimated rows, data/index/free bytes, collation and whether each carries the WordPress table prefix. Sorted largest first by default. Use it to find what is taking up space or which plugin tables exist. Read-only; returns no row data.',
            [
                'wordpress_only' => [ 'type' => 'boolean', 'description' => 'Only tables with the WordPress table prefix. Default false.' ],
                'order_by'       => [ 'type' => 'string', 'enum' => [ 'size', 'name', 'rows' ], 'description' => 'Sort order. Default size.' ],
                'limit'          => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 500, 'description' => 'Maximum tables to return. Default 100.' ],
            ],
            [],
            [ $this, 'list_tables' ],
            $this->read_meta()
        );
    }

    public function list_tables( array $input ) {
        $tables = $this->tables( ! empty( $input['wordpress_only'] ) );

        if ( null === $tables ) {
            return $this->fail( 'Could not read the table list.' );
        }

        $order = isset( $input['order_by'] ) ? (string) $input['order_by'] : 'size';
        $limit = isset( $input['limit'] ) ? max( 1, min( 500, (int) $input['limit'] ) ) : 100;

        usort( $tables, function ( $a, $b ) use ( $order ) {
            if ( 'name' === $order ) {
                return strcmp( $a['name'], $b['name'] );
            }
            $key = 'rows' === $order ? 'row_estimate' : 'total_bytes';
            return $b[ $key ] <=> $a[ $key ];
        } );

        $total = count( $tables );

        return $this->ok( sprintf( '%d table(s)%s.', $total, $total > $limit ? sprintf( ', showing %d', $limit ) : '' ), [
            'total'     => $total,
            'truncated' => $total > $limit,
            'tables'    => array_slice( $tables, 0, $limit ),
        ] );
    }

    /** Tables in this database, optionally only those with the WordPress prefix. */
    public function tables( $wp_only ) {
        global $wpdb;

        $sql = 'SELECT TABLE_NAME AS name, ENGINE AS engine, TABLE_ROWS AS row_estimate, DATA_LENGTH AS data_bytes,
                    INDEX_LENGTH AS index_bytes, DATA_FREE AS free_bytes, TABLE_COLLATION AS collation
                FROM information_schema.TABLES
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = \'BASE TABLE\'';

        if ( $wp_only ) {
            $sql .= $wpdb->prepare( ' AND TABLE_NAME LIKE %s', $wpdb->esc_like( $wpdb->base_prefix ) . '%' );
        }

        $rows = AVCF_DB::select( $sql );

        return null === $rows ? null : array_map( [ $this, 'normalise_table' ], $rows );
    }

    public function normalise_table( array $row ) {
        return [
            'name'         => $row['name'],
            'engine'       => $row['engine'],
            'row_estimate' => (int) $row['row_estimate'],
            'data_bytes'   => (int) $row['data_bytes'],
            'index_bytes'  => (int) $row['index_bytes'],
            'total_bytes'  => (int) $row['data_bytes'] + (int) $row['index_bytes'],
            'free_bytes'   => (int) $row['free_bytes'],
            'collation'    => $row['collation'],
            'is_wordpress' => AVCF_DB::is_wordpress_table( $row['name'] ),
        ];
    }

    /* --------------------------- describe-table ------------------------- */

    private function register_describe_table() {
        $this->add(
            'describe-table',
            'Describe Table',
            'Describe one table in this WordPress database: its columns (type, nullability, default, key), its indexes, size and engine, and the CREATE TABLE statement. Use the exact table name including the prefix, e.g. "wp_postmeta". Read-only; returns no row data.',
            [ 'table' => [ 'type' => 'string', 'description' => 'Exact table name, e.g. "wp_options".' ] ],
            [ 'table' ],
            [ $this, 'describe_table' ],
            $this->read_meta()
        );
    }

    public function describe_table( array $input ) {
        global $wpdb;

        $table = AVCF_DB::table( isset( $input['table'] ) ? (string) $input['table'] : '' );

        if ( null === $table ) {
            return $this->fail( sprintf( 'No table named "%s" in this database. Use %s to see the names.', isset( $input['table'] ) ? $input['table'] : '', self::tool( 'list-tables' ) ) );
        }

        $name    = $table['name'];
        $columns = AVCF_DB::select( $wpdb->prepare(
            'SELECT COLUMN_NAME AS name, COLUMN_TYPE AS type, IS_NULLABLE = \'YES\' AS nullable, COLUMN_DEFAULT AS `default`,
                COLUMN_KEY AS `key`, EXTRA AS extra, COLLATION_NAME AS collation
            FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s ORDER BY ORDINAL_POSITION',
            $name
        ) );
        $indexes = AVCF_DB::select( $wpdb->prepare(
            'SELECT INDEX_NAME AS name, NON_UNIQUE = 0 AS is_unique, INDEX_TYPE AS type,
                GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS columns, MAX(CARDINALITY) AS cardinality
            FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s
            GROUP BY INDEX_NAME, NON_UNIQUE, INDEX_TYPE ORDER BY INDEX_NAME = \'PRIMARY\' DESC, INDEX_NAME',
            $name
        ) );

        return $this->ok( sprintf( 'Table %s.', $name ), [
            'table'   => $this->normalise_table( $table ),
            'columns' => array_map( function ( $c ) { $c['nullable'] = (bool) $c['nullable']; return $c; }, (array) $columns ),
            'indexes' => array_map( function ( $i ) {
                return [ 'name' => $i['name'], 'unique' => (bool) $i['is_unique'], 'type' => $i['type'], 'columns' => explode( ',', (string) $i['columns'] ), 'cardinality' => null === $i['cardinality'] ? null : (int) $i['cardinality'] ];
            }, (array) $indexes ),
            'create'  => AVCF_DB::create_statement( $name ),
        ] );
    }

    /* --------------------------- explain-query -------------------------- */

    private function register_explain_query() {
        $this->add(
            'explain-query',
            'Explain Query',
            sprintf( 'Show how %s executes one SELECT (or WITH … SELECT) against this WordPress database: the full JSON plan plus a per-table summary of access type, chosen index and estimated rows, with full scans of large tables flagged. With analyze:true the query is actually run (read-only, 30-second limit) and, where the database supports it, the plan reports the rows really read, which shows where an estimate is wrong. Use it on the samples from %s to work out which index would help, then add it with %s.', $this->dbms->name(), self::tool( 'list-slow-queries' ), self::tool( 'run-sql' ) ),
            [
                'query'   => [ 'type' => 'string', 'description' => 'A single SELECT or WITH statement. Use the site table prefix as-is (e.g. wp_posts).' ],
                'analyze' => [ 'type' => 'boolean', 'description' => 'Run the query and report actual row counts. Default false.' ],
            ],
            [ 'query' ],
            [ $this, 'explain_query' ],
            $this->read_meta()
        );
    }

    public function explain_query( array $input ) {
        $guard = ( new AVCF_Abilities_ReadOnly() )->validate_select( isset( $input['query'] ) ? (string) $input['query'] : '' );

        if ( isset( $guard['error'] ) ) {
            return $this->fail( $guard['error'] );
        }
        if ( ! preg_match( '/^\s*\(?\s*(SELECT|WITH)\b/i', $guard['sql'] ) ) {
            return $this->fail( 'Only SELECT and WITH statements can be explained.' );
        }

        $analyze = ! empty( $input['analyze'] ) && $this->dbms->analyze_supported();
        $plan    = AVCF_DB::explain( $guard['sql'], $analyze, $analyze ? 30 : AVCF_DB::READ_TIMEOUT );

        if ( ! is_array( $plan ) ) {
            return $this->fail( 'The query could not be explained: ' . ( '' !== AVCF_DB::last_error() ? AVCF_DB::last_error() : 'no plan returned.' ) );
        }

        $tables = array_map( [ $this, 'flag_access' ], $this->dbms->plan_tables( $plan ) );
        $flags  = count( array_filter( array_column( $tables, 'flag' ) ) );

        $note = ! empty( $input['analyze'] ) && ! $analyze ? sprintf( ' %s %s cannot report actual rows, so this is the estimated plan.', $this->dbms->name(), $this->dbms->version() ) : '';

        return $this->ok( sprintf( 'Plan covers %d table access(es)%s.%s', count( $tables ), $flags ? sprintf( ', %d flagged', $flags ) : '', $note ), [ 'summary' => $tables, 'plan' => $plan ] );
    }

    public function flag_access( array $access ) {
        $full = in_array( $access['access_type'], [ 'ALL', 'index' ], true );
        $rows = null !== $access['actual_rows'] ? $access['actual_rows'] : $access['rows'];

        $access['flag'] = $full && null !== $rows && $rows >= 1000
            ? 'Full scan of ~' . (int) $rows . ' rows. An index on the filtered or joined columns would help, unless the condition cannot use one (a leading-wildcard LIKE, a function on the column).'
            : null;

        return $access;
    }

    /* ---------------------------- health-check -------------------------- */

    private function register_health_check() {
        $this->add(
            'health-check',
            'Database Health Check',
            sprintf( 'Audit this WordPress database and return findings, each with a status (ok, info, warning, critical, skipped), the measured value and a recommendation. Checks: autoloaded options, expired transients, post revisions, auto-drafts and trash, orphaned post and comment meta, spam and trashed comments, non-InnoDB tables, tables without a primary key, mixed or non-utf8mb4 collations, InnoDB buffer pool versus data size, captured slow queries, release support and vector search. Read-only. A finding that can be fixed lists the tool calls that fix it under fixes; %s previews them all and returns them ready to run. Buffer pool size and server upgrades are host-level and have no fix.', self::tool( 'plan-fixes' ) ),
            [],
            [],
            [ $this, 'health_check' ],
            $this->read_meta()
        );
    }

    public function health_check() {
        $checks = [
            'check_autoload', 'check_expired_transients', 'check_revisions', 'check_post_clutter',
            'check_orphaned_postmeta', 'check_orphaned_commentmeta', 'check_comment_clutter',
            'check_engines', 'check_primary_keys', 'check_collations', 'check_buffer_pool',
            'check_slow_queries', 'check_release_support', 'check_vector_support',
        ];

        $findings = [];
        foreach ( $checks as $check ) {
            $finding = $this->$check();
            if ( null !== $finding ) {
                $findings[] = $finding;
            }
        }

        $counts = array_count_values( array_column( $findings, 'status' ) );
        ksort( $counts );
        $attention = ( isset( $counts['critical'] ) ? $counts['critical'] : 0 ) + ( isset( $counts['warning'] ) ? $counts['warning'] : 0 );

        return $this->ok( sprintf( '%d check(s), %d need attention.', count( $findings ), $attention ), [
            'system'   => $this->dbms->name(),
            'version'  => $this->dbms->version(),
            'counts'   => $counts,
            'findings' => $findings,
        ] );
    }

    private function fix( $tool, array $arguments ) {
        return [ 'tool' => self::tool( $tool ), 'arguments' => $arguments ];
    }

    private function sql_fix( $sql, $reason ) {
        return $this->fix( 'run-sql', [ 'sql' => $sql, 'reason' => $reason ] );
    }

    private function finding( $check, $status, $value, $detail, $recommendation = null, array $extra = [] ) {
        return array_merge( [ 'check' => $check, 'status' => $status, 'value' => $value, 'detail' => $detail, 'recommendation' => $recommendation ], $extra );
    }

    private function skipped( $check ) {
        return $this->finding( $check, 'skipped', null, 'The query failed or exceeded the ' . AVCF_DB::READ_TIMEOUT . 's limit.' );
    }

    private function autoload_values_sql() {
        $values = function_exists( 'wp_autoload_values_to_autoload' ) ? wp_autoload_values_to_autoload() : [ 'yes' ];

        return "'" . implode( "','", array_map( 'esc_sql', $values ) ) . "'";
    }

    private function check_autoload() {
        global $wpdb;

        $in    = $this->autoload_values_sql();
        $bytes = AVCF_DB::scalar( "SELECT COALESCE(SUM(LENGTH(option_value)), 0) FROM {$wpdb->options} WHERE autoload IN ({$in})" );
        $top   = AVCF_DB::select( "SELECT option_name AS name, LENGTH(option_value) AS bytes FROM {$wpdb->options} WHERE autoload IN ({$in}) ORDER BY bytes DESC LIMIT 10" );

        if ( null === $bytes || null === $top ) {
            return $this->skipped( 'autoloaded_options' );
        }

        $bytes  = (int) $bytes;
        $status = $bytes >= 3 * self::AUTOLOAD_WARN_BYTES ? 'critical' : ( $bytes >= self::AUTOLOAD_WARN_BYTES ? 'warning' : 'ok' );
        $names  = [];
        foreach ( $top as $row ) {
            if ( (int) $row['bytes'] >= 10000 && ! in_array( $row['name'], AVCF_DB_Autoload::ALWAYS_AUTOLOAD, true ) ) {
                $names[] = $row['name'];
            }
        }

        return $this->finding(
            'autoloaded_options',
            $status,
            $bytes,
            sprintf( 'Autoloaded options total %s, loaded on every request.', size_format( $bytes ) ),
            'ok' === $status ? null : 'Set autoload to off for large options that are not needed on every page, starting with the largest listed. Check which plugin owns each before changing it.',
            [
                'largest' => array_map( function ( $row ) { return [ 'name' => $row['name'], 'bytes' => (int) $row['bytes'] ]; }, $top ),
                'fixes'   => 'ok' === $status || ! $names ? [] : [ $this->fix( 'set-autoload', [ 'options' => $names, 'autoload' => false ] ) ],
            ]
        );
    }

    private function counted( $check, $count, $levels, $detail, $recommendation, array $fixes ) {
        if ( null === $count ) {
            return $this->skipped( $check );
        }

        $count  = (int) $count;
        $status = $count > $levels[1] ? 'warning' : ( $count > $levels[0] ? 'info' : 'ok' );

        return $this->finding( $check, $status, $count, sprintf( $detail, $count ), 'ok' === $status ? null : $recommendation, [ 'fixes' => 'ok' === $status ? [] : $fixes ] );
    }

    private function check_expired_transients() {
        global $wpdb;

        $count = AVCF_DB::scalar( "SELECT COUNT(*) FROM {$wpdb->options} WHERE (option_name LIKE '\\_transient\\_timeout\\_%' OR option_name LIKE '\\_site\\_transient\\_timeout\\_%') AND CAST(option_value AS UNSIGNED) < UNIX_TIMESTAMP()" );

        return $this->counted( 'expired_transients', $count, [ 0, 500 ], '%d expired transient(s) still stored.', 'Delete expired transients. A large, growing number usually means WP-Cron is not running.', [ $this->fix( 'cleanup', [ 'target' => 'expired_transients' ] ) ] );
    }

    private function check_revisions() {
        global $wpdb;

        $count = AVCF_DB::scalar( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'revision'" );

        return $this->counted( 'post_revisions', $count, [ 1000, 5000 ], '%d post revision(s) stored.', 'Prune old revisions (keeping the newest few per post), and cap them with WP_POST_REVISIONS in wp-config.php.', [ $this->fix( 'cleanup', [ 'target' => 'revisions', 'keep_per_post' => 5 ] ) ] );
    }

    private function check_post_clutter() {
        global $wpdb;

        $rows = AVCF_DB::select(
            "SELECT post_status AS status, COUNT(*) AS n FROM {$wpdb->posts}
            WHERE (post_status = 'auto-draft' AND post_date < NOW() - INTERVAL 7 DAY) OR (post_status = 'trash' AND post_type <> 'revision')
            GROUP BY post_status"
        );

        if ( null === $rows ) {
            return $this->skipped( 'drafts_and_trash' );
        }

        $counts = [ 'auto-draft' => 0, 'trash' => 0 ];
        foreach ( $rows as $row ) {
            $counts[ $row['status'] ] = (int) $row['n'];
        }
        $total = array_sum( $counts );

        return $this->finding(
            'drafts_and_trash',
            $total > 1000 ? 'warning' : ( $total > 0 ? 'info' : 'ok' ),
            $counts,
            sprintf( '%d auto-draft(s) older than 7 days and %d trashed post(s).', $counts['auto-draft'], $counts['trash'] ),
            $total > 0 ? 'Empty the trash and remove stale auto-drafts; WordPress only purges them on its own schedule (EMPTY_TRASH_DAYS).' : null,
            [ 'fixes' => array_values( array_filter( [
                $counts['auto-draft'] > 0 ? $this->fix( 'cleanup', [ 'target' => 'auto_drafts' ] ) : null,
                $counts['trash'] > 0 ? $this->fix( 'cleanup', [ 'target' => 'trashed_posts' ] ) : null,
            ] ) ) ]
        );
    }

    private function check_orphaned_postmeta() {
        global $wpdb;

        $count = AVCF_DB::scalar( "SELECT COUNT(*) FROM {$wpdb->postmeta} pm LEFT JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE p.ID IS NULL" );

        return $this->counted( 'orphaned_postmeta', $count, [ 0, 10000 ], '%d post meta row(s) belong to posts that no longer exist.', 'Safe to delete; they are never read. Usually left behind by plugins that delete rows directly.', [ $this->fix( 'cleanup', [ 'target' => 'orphaned_postmeta' ] ) ] );
    }

    private function check_orphaned_commentmeta() {
        global $wpdb;

        $count = AVCF_DB::scalar( "SELECT COUNT(*) FROM {$wpdb->commentmeta} cm LEFT JOIN {$wpdb->comments} c ON c.comment_ID = cm.comment_id WHERE c.comment_ID IS NULL" );

        return $this->counted( 'orphaned_commentmeta', $count, [ 0, 10000 ], '%d comment meta row(s) belong to comments that no longer exist.', 'Safe to delete; they are never read.', [ $this->fix( 'cleanup', [ 'target' => 'orphaned_commentmeta' ] ) ] );
    }

    private function check_comment_clutter() {
        global $wpdb;

        $rows = AVCF_DB::select( "SELECT comment_approved AS status, COUNT(*) AS n FROM {$wpdb->comments} WHERE comment_approved IN ('spam', 'trash') GROUP BY comment_approved" );

        if ( null === $rows ) {
            return $this->skipped( 'spam_and_trashed_comments' );
        }

        $counts = [ 'spam' => 0, 'trash' => 0 ];
        foreach ( $rows as $row ) {
            $counts[ $row['status'] ] = (int) $row['n'];
        }
        $total = array_sum( $counts );

        return $this->finding(
            'spam_and_trashed_comments',
            $total > 10000 ? 'warning' : ( $total > 0 ? 'info' : 'ok' ),
            $counts,
            sprintf( '%d spam and %d trashed comment(s).', $counts['spam'], $counts['trash'] ),
            $total > 0 ? 'Delete spam and trashed comments.' : null,
            [ 'fixes' => array_values( array_filter( [
                $counts['spam'] > 0 ? $this->fix( 'cleanup', [ 'target' => 'spam_comments' ] ) : null,
                $counts['trash'] > 0 ? $this->fix( 'cleanup', [ 'target' => 'trashed_comments' ] ) : null,
            ] ) ) ]
        );
    }

    private function check_engines() {
        $tables = $this->tables( true );

        if ( null === $tables ) {
            return $this->skipped( 'non_innodb_tables' );
        }

        $other = array_values( array_filter( $tables, function ( $t ) { return 'InnoDB' !== $t['engine'] && ! AVCF_DB::is_own_table( $t['name'] ); } ) );

        return $this->finding(
            'non_innodb_tables',
            $other ? 'warning' : 'ok',
            count( $other ),
            $other ? sprintf( '%d WordPress table(s) not on InnoDB.', count( $other ) ) : 'All WordPress tables use InnoDB.',
            $other ? 'Convert them to InnoDB: MyISAM and Aria lock whole tables on write and are not crash-safe.' : null,
            [
                'tables' => array_map( function ( $t ) { return [ 'name' => $t['name'], 'engine' => $t['engine'] ]; }, $other ),
                'fixes'  => array_map( function ( $t ) { return $this->sql_fix( 'ALTER TABLE ' . AVCF_DB::ident( $t['name'] ) . ' ENGINE=InnoDB', sprintf( 'Move %s from %s to InnoDB.', $t['name'], $t['engine'] ) ); }, $other ),
            ]
        );
    }

    private function check_primary_keys() {
        global $wpdb;

        $rows = AVCF_DB::select( $wpdb->prepare(
            "SELECT t.TABLE_NAME AS name FROM information_schema.TABLES t
                LEFT JOIN information_schema.TABLE_CONSTRAINTS c
                    ON c.TABLE_SCHEMA = t.TABLE_SCHEMA AND c.TABLE_NAME = t.TABLE_NAME AND c.CONSTRAINT_TYPE = 'PRIMARY KEY'
                WHERE t.TABLE_SCHEMA = DATABASE() AND t.TABLE_TYPE = 'BASE TABLE' AND t.TABLE_NAME LIKE %s AND c.CONSTRAINT_NAME IS NULL",
            $wpdb->esc_like( $wpdb->base_prefix ) . '%'
        ) );

        if ( null === $rows ) {
            return $this->skipped( 'tables_without_primary_key' );
        }

        $names     = array_column( $rows, 'name' );
        $fixes     = [];
        $unfixable = [];
        foreach ( $names as $name ) {
            $fix = $this->primary_key_fix( $name );
            if ( null === $fix ) {
                $unfixable[] = $name;
            } else {
                $fixes[] = $fix;
            }
        }

        $recommendation = $names ? 'Add a primary key: without one, rows cannot be pinned down for safe edits or undo, and replication and many backup tools need one.' : null;
        if ( $unfixable ) {
            $recommendation .= sprintf(
                ' No automatic fix for %s: %s has no unique index to promote, and %s %s cannot add a hidden key column, while a visible one could break the plugin that writes to it. Ask that plugin\'s developer, or upgrade the database.',
                implode( ', ', $unfixable ),
                1 === count( $unfixable ) ? 'it' : 'they each',
                $this->dbms->name(),
                $this->dbms->version()
            );
        }

        return $this->finding(
            'tables_without_primary_key',
            $names ? 'warning' : 'ok',
            count( $names ),
            $names ? sprintf( '%d table(s) have no primary key.', count( $names ) ) : 'Every WordPress table has a primary key.',
            $recommendation,
            [ 'tables' => $names, 'unfixable' => $unfixable, 'fixes' => $fixes ]
        );
    }

    /**
     * Promote a unique index over NOT NULL columns if there is one; otherwise add
     * an invisible auto-increment column, which SELECT * and INSERTs without a
     * column list do not see, so the owning plugin is unaffected.
     */
    public function primary_key_fix( $table ) {
        $columns = AVCF_DB::columns( $table );

        foreach ( AVCF_DB::indexes( $table ) as $name => $index ) {
            $not_null = ! array_filter( $index['columns'], function ( $c ) use ( $columns ) { return ! isset( $columns[ $c ] ) || $columns[ $c ]['nullable']; } );
            if ( $index['unique'] && 'BTREE' === $index['type'] && $not_null ) {
                return $this->sql_fix(
                    'ALTER TABLE ' . AVCF_DB::ident( $table ) . ' DROP INDEX ' . AVCF_DB::ident( $name ) . ', ADD PRIMARY KEY (' . implode( ', ', array_map( [ 'AVCF_DB', 'ident' ], $index['columns'] ) ) . ')',
                    sprintf( 'Make the unique index %s the primary key of %s.', $name, $table )
                );
            }
        }

        if ( ! $this->dbms->invisible_columns_supported() || isset( $columns['avcf_row_id'] ) ) {
            return null;
        }

        return $this->sql_fix(
            'ALTER TABLE ' . AVCF_DB::ident( $table ) . ' ADD COLUMN avcf_row_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT INVISIBLE, ADD PRIMARY KEY (avcf_row_id)',
            sprintf( 'Give %s a primary key through an invisible column, so its plugin does not see a change.', $table )
        );
    }

    private function check_collations() {
        $tables = $this->tables( true );

        if ( null === $tables ) {
            return $this->skipped( 'table_collations' );
        }

        $by_collation = [];
        foreach ( $tables as $table ) {
            if ( null !== $table['collation'] && ! AVCF_DB::is_own_table( $table['name'] ) ) {
                $by_collation[ $table['collation'] ][] = $table['name'];
            }
        }
        arsort( $by_collation );

        $collations = array_keys( $by_collation );
        $legacy     = array_filter( $collations, function ( $c ) { return 0 !== strpos( $c, 'utf8mb4' ); } );
        $status     = $legacy ? 'warning' : ( count( $collations ) > 1 ? 'info' : 'ok' );
        $target     = AVCF_DB::main_collation();
        $outliers   = [];
        $fixes      = [];

        foreach ( $by_collation as $collation => $names ) {
            if ( $collation === $target ) {
                continue;
            }
            $outliers[] = [ 'collation' => $collation, 'tables' => $names ];
            foreach ( $names as $name ) {
                $fixes[] = $this->sql_fix( 'ALTER TABLE ' . AVCF_DB::ident( $name ) . ' CONVERT TO CHARACTER SET utf8mb4 COLLATE ' . $target, sprintf( 'Convert %s from %s to %s. TEXT columns widen to MEDIUMTEXT so existing values still fit.', $name, $collation, $target ) );
            }
        }

        return $this->finding(
            'table_collations',
            $status,
            $collations,
            sprintf( 'WordPress tables use %d collation(s): %s.', count( $collations ), implode( ', ', $collations ) ),
            'ok' === $status ? null : sprintf( 'Convert the listed tables to %s. Non-utf8mb4 tables cannot store emoji, and mixed collations cause "Illegal mix of collations" errors in joins.', $target ),
            [ 'tables' => $outliers, 'fixes' => 'ok' === $status ? [] : $fixes ]
        );
    }

    private function check_buffer_pool() {
        $pool = AVCF_DB::scalar( 'SELECT @@innodb_buffer_pool_size' );
        $data = AVCF_DB::scalar( "SELECT COALESCE(SUM(DATA_LENGTH + INDEX_LENGTH), 0) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND ENGINE = 'InnoDB'" );

        if ( null === $pool || null === $data ) {
            return $this->skipped( 'innodb_buffer_pool' );
        }

        $pool = (int) $pool;
        $data = (int) $data;

        return $this->finding(
            'innodb_buffer_pool',
            $data > $pool ? 'warning' : 'ok',
            [ 'buffer_pool_bytes' => $pool, 'innodb_data_bytes' => $data ],
            sprintf( 'Buffer pool %s for %s of InnoDB data in this database.', size_format( $pool ), size_format( $data ) ),
            $data > $pool ? 'The data does not fit in memory, so reads go to disk. Raise innodb_buffer_pool_size (ask the host on managed hosting) or reduce the data.' : null
        );
    }

    private function check_slow_queries() {
        $status = AVCF_DB_Slow_Queries::status();
        $top    = AVCF_DB_Slow_Queries::top( 'total', 3 );

        if ( empty( $top ) ) {
            return $this->finding(
                'slow_queries',
                'info',
                $status,
                $status['active'] ? 'Slow-query capture is running; nothing slower than the threshold has been seen yet.' : 'No slow-query capture has run, so the slowest queries are unknown.',
                $status['active'] ? null : 'Capture slow queries for an hour of normal traffic, then explain the worst ones.',
                [ 'fixes' => $status['active'] ? [] : [ $this->fix( 'start-slow-query-capture', [ 'minutes' => 60, 'threshold_ms' => 50 ] ) ] ]
            );
        }

        $slowest = array_map( function ( $q ) { return [ 'fingerprint' => $q['fingerprint'], 'calls' => (int) $q['calls'], 'total_ms' => (float) $q['total_ms'], 'max_ms' => (float) $q['max_ms'] ]; }, $top );
        $fixes   = [];
        foreach ( $top as $q ) {
            if ( preg_match( '/^\s*(SELECT|WITH)\b/i', $q['sample'] ) ) {
                $fixes[] = $this->fix( 'explain-query', [ 'query' => $q['sample'], 'analyze' => true ] );
            }
        }

        return $this->finding(
            'slow_queries',
            (float) $top[0]['max_ms'] >= 1000 ? 'warning' : 'info',
            $slowest,
            sprintf( 'The slowest captured query took %sms at worst and %sms in total over %d call(s).', $top[0]['max_ms'], $top[0]['total_ms'], $top[0]['calls'] ),
            'Explain the slowest queries to see whether an index would help.',
            [ 'slowest' => $slowest, 'fixes' => $fixes ]
        );
    }

    private function check_release_support() {
        $finding = $this->dbms->release_finding();

        return null === $finding ? null : $this->finding( 'release_support', $finding['status'], $this->dbms->version(), $finding['detail'], $finding['recommendation'], [ 'support' => $finding['support'] ] );
    }

    private function check_vector_support() {
        $finding = $this->dbms->vector_finding();

        return null === $finding ? null : $this->finding( 'vector_search', $finding['status'], $this->dbms->vector_supported(), $finding['detail'], $finding['recommendation'] );
    }

    /* ----------------------------- plan-fixes --------------------------- */

    private function register_plan_fixes() {
        $this->add(
            'plan-fixes',
            'Plan Fixes',
            'Run the health check and preview every fix it offers, without changing anything. For each fix: what it would do (rows it would delete, the exact SQL, options and bytes), whether it needs human approval, whether it can be undone, and call — the arguments to pass, including the read_token that proves what was read. Show the previews to the user, then make each call exactly as given; a call whose rows have changed since will be refused and must be planned again. Pass checks to limit it to some findings, e.g. ["expired_transients", "table_collations"].',
            [ 'checks' => [ 'type' => 'array', 'items' => [ 'type' => 'string' ], 'description' => 'Health-check names to plan for. Default all.' ] ],
            [],
            [ $this, 'plan_fixes' ],
            $this->read_meta()
        );
    }

    public function plan_fixes( array $input ) {
        $checks = isset( $input['checks'] ) ? (array) $input['checks'] : [];
        $fixes  = [];

        foreach ( $this->health_check()['data']['findings'] as $finding ) {
            if ( ( $checks && ! in_array( $finding['check'], $checks, true ) ) || empty( $finding['fixes'] ) ) {
                continue;
            }
            foreach ( $finding['fixes'] as $fix ) {
                $fixes[] = [ 'check' => $finding['check'], 'status' => $finding['status'], 'fix' => $fix ];
            }
        }

        $plans = [];
        foreach ( $this->merge_table_alters( $fixes ) as $item ) {
            $plans[] = [ 'check' => $item['check'], 'status' => $item['status'] ] + $this->plan_fix( $item['fix'] );
        }

        $gated = count( array_filter( array_column( $plans, 'needs_approval' ) ) );

        return $this->ok( sprintf( '%d fix(es) planned, %d of them need human approval. Nothing changed.', count( $plans ), $gated ), [ 'fixes' => $plans ] );
    }

    /**
     * Several findings can each want an ALTER TABLE on the same table (engine,
     * collation, primary key). Each preview reads the table as it is now, so
     * once one ran the others would be refused as stale; they are combined into
     * one statement per table instead, so the table is rebuilt once.
     */
    private function merge_table_alters( array $fixes ) {
        $prefix = self::tool( 'run-sql' );
        $merged = [];
        $out    = [];

        foreach ( $fixes as $item ) {
            $sql = $item['fix']['tool'] === $prefix ? $item['fix']['arguments']['sql'] : '';
            if ( ! preg_match( '/^ALTER TABLE (`(?:[^`]|``)+`) (.+)$/s', $sql, $m ) ) {
                $out[] = $item;
                continue;
            }
            if ( ! isset( $merged[ $m[1] ] ) ) {
                $merged[ $m[1] ] = [ 'checks' => [], 'status' => $item['status'], 'clauses' => [], 'reasons' => [] ];
                $out[]           = $m[1];
            }
            $merged[ $m[1] ]['checks'][]  = $item['check'];
            $merged[ $m[1] ]['clauses'][] = $m[2];
            $merged[ $m[1] ]['reasons'][] = $item['fix']['arguments']['reason'];
        }

        return array_map( function ( $item ) use ( $merged, $prefix ) {
            if ( is_array( $item ) ) {
                return $item;
            }
            $group = $merged[ $item ];
            return [
                'check'  => implode( ', ', array_unique( $group['checks'] ) ),
                'status' => $group['status'],
                'fix'    => [ 'tool' => $prefix, 'arguments' => [ 'sql' => 'ALTER TABLE ' . $item . ' ' . implode( ', ', $group['clauses'] ), 'reason' => implode( ' ', $group['reasons'] ) ] ],
            ];
        }, $out );
    }

    private function plan_fix( array $fix ) {
        $name    = substr( $fix['tool'], strlen( self::tool( '' ) ) );
        $args    = $fix['arguments'];
        $preview = null;

        if ( 'run-sql' === $name ) {
            $preview = AVCF_DB_SQL_Runner::preview( $args['sql'] );
            if ( $preview['success'] ) {
                $preview['data']['call']['reason'] = $args['reason'];
            }
        } elseif ( 'cleanup' === $name ) {
            $preview = AVCF_DB_Cleanup::preview( $args['target'], AVCF_DB_Cleanup::keep( $args ) );
        } elseif ( 'set-autoload' === $name ) {
            $preview = AVCF_DB_Autoload::handle( $args );
        }

        $call = null === $preview ? $args : ( isset( $preview['data']['call'] ) ? $preview['data']['call'] : null );

        return [
            'tool'           => $fix['tool'],
            'needs_approval' => in_array( $name, self::GATED, true ),
            'ready'          => null === $preview || ( $preview['success'] && null !== $call ),
            'preview'        => null === $preview ? 'Read-only or reversible; runs without approval.' : $preview['message'],
            'undo'           => isset( $preview['data']['undo'] ) ? $preview['data']['undo'] : ( in_array( $name, [ 'cleanup', 'set-autoload' ], true ) ? 'Saved to the change log; undo with ' . self::tool( 'undo-change' ) . '.' : null ),
            'detail'         => null === $preview ? null : array_diff_key( $preview['data'], [ 'call' => 1, 'read_token' => 1 ] ),
            'call'           => $call,
        ];
    }

    /* ------------------------------ previews ---------------------------- */

    private function register_previews() {
        $this->add(
            'preview-sql',
            'Preview SQL Change',
            sprintf( 'Read exactly what one write statement would change, without changing it, and return the read_token that %s requires. For UPDATE and DELETE it reads every targeted row (up to 5,000; a sample of 20 is shown, credentials redacted) and returns the count to pass as expected_rows. For schema changes it records the table\'s current definition and contents. Also reports whether the change can be undone and the query plan. The token is single-use, valid for seven days, and only for this exact statement; if the rows change before the write runs, the write is refused.', self::tool( 'run-sql' ) ),
            [ 'sql' => [ 'type' => 'string', 'description' => 'The statement to preview, exactly as it will be run.' ] ],
            [ 'sql' ],
            function ( $input ) { return AVCF_DB_SQL_Runner::preview( isset( $input['sql'] ) ? (string) $input['sql'] : '' ); },
            $this->read_meta()
        );

        $this->add(
            'preview-cleanup',
            'Preview Cleanup',
            sprintf( 'Read the rows %s would delete for one target, without deleting them, and return the read_token it requires. The cleanup then deletes only these rows, skipping any that no longer match (a post restored from the trash, a transient that was refreshed). Targets: %s.', self::tool( 'cleanup' ), implode( ', ', AVCF_DB_Cleanup::TARGETS ) ),
            [
                'target'        => [ 'type' => 'string', 'enum' => AVCF_DB_Cleanup::TARGETS ],
                'keep_per_post' => [ 'type' => 'integer', 'minimum' => 0, 'maximum' => 100, 'description' => 'revisions only: newest revisions to keep per post. Default 5.' ],
            ],
            [ 'target' ],
            function ( $input ) { return AVCF_DB_Cleanup::preview( isset( $input['target'] ) ? (string) $input['target'] : '', AVCF_DB_Cleanup::keep( $input ) ); },
            $this->read_meta()
        );
    }

    /* ---------------------------- list-changes -------------------------- */

    private function register_list_changes() {
        $this->add(
            'list-changes',
            'List Changes',
            sprintf( 'List the database changes made through these tools in the last 30 days, newest first: what ran, why, how many rows, whether it can be undone and whether it already was. Pass a change_id to %s to reverse one.', self::tool( 'undo-change' ) ),
            [
                'limit' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'description' => 'Default 20.' ],
                'table' => [ 'type' => 'string', 'description' => 'Only changes to this table.' ],
            ],
            [],
            [ $this, 'list_changes' ],
            $this->read_meta()
        );
    }

    public function list_changes( array $input ) {
        $rows = AVCF_DB_Changes::recent( isset( $input['limit'] ) ? (int) $input['limit'] : 20, isset( $input['table'] ) ? (string) $input['table'] : null );

        if ( null === $rows ) {
            return $this->fail( 'Could not read the change log: ' . AVCF_DB::last_error() );
        }

        $changes = array_map( function ( $row ) {
            return [
                'change_id'  => $row['change_id'],
                'tool'       => self::tool( $row['tool'] ),
                'tables'     => $row['tables'],
                'statement'  => $row['statement'],
                'reason'     => $row['reason'],
                'rows'       => (int) $row['affected'],
                'created_at' => $row['created_at'],
                'undoable'   => null === $row['reverted_at'] && 0 === (int) $row['without_undo'] && false === strpos( (string) $row['kinds'], AVCF_DB_Changes::KIND_NONE ),
                'undone_at'  => $row['reverted_at'],
            ];
        }, $rows );

        return $this->ok( sprintf( '%d change(s).', count( $changes ) ), [ 'changes' => $changes ] );
    }

    /* ------------------------- list-slow-queries ------------------------ */

    private function register_list_slow_queries() {
        $this->add(
            'list-slow-queries',
            'List Slow Queries',
            sprintf( 'List the slow queries captured by %s, grouped by shape (literals replaced with ?): how often each ran, total, average and worst time, the slowest example with its real values, the code that issued it and the page it ran on. Pass a sample to %s to see why it is slow.', self::tool( 'start-slow-query-capture' ), self::tool( 'explain-query' ) ),
            [
                'order_by' => [ 'type' => 'string', 'enum' => [ 'total', 'max', 'average', 'calls' ], 'description' => 'Default total (where the time actually goes).' ],
                'limit'    => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'description' => 'Default 20.' ],
            ],
            [],
            [ $this, 'list_slow_queries' ],
            $this->read_meta()
        );
    }

    public function list_slow_queries( array $input ) {
        $rows = AVCF_DB_Slow_Queries::top( isset( $input['order_by'] ) ? (string) $input['order_by'] : 'total', isset( $input['limit'] ) ? (int) $input['limit'] : 20 );

        if ( null === $rows ) {
            return $this->fail( 'Could not read the captured queries: ' . AVCF_DB::last_error() );
        }

        return $this->ok( sprintf( '%d query shape(s) captured.', count( $rows ) ), [ 'capture' => AVCF_DB_Slow_Queries::status(), 'queries' => $rows ] );
    }

    /* ------------------------- list-vector-indexes ---------------------- */

    private function register_list_vector_indexes() {
        $this->add(
            'list-vector-indexes',
            'List Vector Columns',
            'List every VECTOR column in this WordPress database with its dimension, whether it has a vector index, and the index distance metric. Shows what semantic-search data plugins on this site already keep in the database. Read-only.',
            [],
            [],
            [ $this, 'list_vector_indexes' ],
            $this->read_meta()
        );
    }

    public function list_vector_indexes() {
        $columns = AVCF_DB::select(
            "SELECT c.TABLE_NAME AS table_name, c.COLUMN_NAME AS column_name, c.COLUMN_TYPE AS type, s.INDEX_NAME AS index_name
            FROM information_schema.COLUMNS c
            LEFT JOIN information_schema.STATISTICS s
                ON s.TABLE_SCHEMA = c.TABLE_SCHEMA AND s.TABLE_NAME = c.TABLE_NAME AND s.COLUMN_NAME = c.COLUMN_NAME AND s.INDEX_TYPE = 'VECTOR'
            WHERE c.TABLE_SCHEMA = DATABASE() AND c.DATA_TYPE = 'vector'
            ORDER BY c.TABLE_NAME, c.COLUMN_NAME"
        );

        if ( null === $columns ) {
            return $this->fail( 'Could not read the vector columns.' );
        }

        $out = [];
        foreach ( $columns as $column ) {
            $out[] = [
                'table'     => $column['table_name'],
                'column'    => $column['column_name'],
                'dimension' => preg_match( '/\((\d+)\)/', $column['type'], $m ) ? (int) $m[1] : null,
                'indexed'   => null !== $column['index_name'],
                'index'     => $column['index_name'],
                'distance'  => null !== $column['index_name'] ? $this->index_distance( $column['table_name'], $column['index_name'] ) : null,
            ];
        }

        return $this->ok( sprintf( '%d vector column(s).', count( $out ) ), [ 'columns' => $out ] );
    }

    private function index_distance( $table, $index ) {
        $ddl    = (string) AVCF_DB::create_statement( $table );
        $quoted = preg_quote( AVCF_DB::ident( $index ), '/' );

        if ( preg_match( '/VECTOR KEY ' . $quoted . '[^\n]*`?DISTANCE`?\s*=\s*\'?(\w+)/i', $ddl, $m ) ) {
            return strtolower( $m[1] );
        }

        return preg_match( '/VECTOR KEY ' . $quoted . '/i', $ddl ) ? 'euclidean' : null;
    }
}
