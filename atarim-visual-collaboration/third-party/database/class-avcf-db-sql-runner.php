<?php
/**
 * Previews and runs one SQL write, enforcing read-before-write and keeping undo.
 *
 * preview() reads exactly what the statement would touch and issues a read
 * token for it. run() needs that token: it re-reads under a lock, refuses if the
 * rows (or table, or settings) differ in any way from what was read, then runs
 * the statement restricted to the keys that were read, so a WHERE that would
 * now match more rows still cannot reach them. What it replaces is written to
 * the change log first, so the change can be undone.
 *
 * Only tables carrying the site's WordPress prefix, inside the site's own
 * database, can be written; the cluster's own bookkeeping tables cannot.
 *
 * @package atarim-visual-collaboration
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class AVCF_DB_SQL_Runner {

    const TOOL = 'run-sql';

    /** Rows one UPDATE or DELETE may touch; split larger changes with LIMIT or narrower WHERE clauses. */
    const MAX_ROWS = 5000;

    /** Rows a preview shows. */
    const SAMPLE_ROWS = 20;

    /** Longest value a preview shows before truncating it. */
    const SAMPLE_VALUE_CHARS = 300;

    /** Rebuilding a table above this size needs allow_large:true. */
    const LARGE_TABLE_BYTES = 268435456;

    /* ------------------------------ preview -------------------------------- */

    /**
     * @return array{success: bool, applied: bool, message: string, data: array}
     */
    public static function preview( $sql ) {
        $statement = new AVCF_DB_SQL_Statement( $sql );
        $checked   = self::validate( $statement );

        if ( isset( $checked['error'] ) ) {
            return self::fail( $checked['error'] );
        }

        $read = self::read( $statement, false );

        if ( isset( $read['error'] ) ) {
            return self::fail( $read['error'] );
        }

        if ( $statement->is_row_write() && 0 === $read['row_count'] ) {
            return self::fail( 'The statement matches no rows, so there is nothing to change.' );
        }

        $token = AVCF_DB_Reads::issue( self::TOOL, $statement->sql, $statement->table, $read['keys'], $read['fingerprint'], (int) $read['row_count'] );

        if ( null === $token ) {
            return self::fail( 'Could not record the read: ' . AVCF_DB::last_error() );
        }

        $call = [ 'sql' => $statement->sql, 'read_token' => $token ];
        if ( $statement->is_row_write() ) {
            $call['expected_rows'] = $read['row_count'];
        }
        if ( ! $read['undo'] ) {
            $call['allow_no_undo'] = true;
        }
        if ( self::needs_large( $statement, $checked ) ) {
            $call['allow_large'] = true;
        }

        return [
            'success' => true,
            'applied' => false,
            'message' => self::describe( $statement, $read ) . ' Nothing changed.',
            'data'    => [
                'kind'       => $statement->kind,
                'table'      => $statement->table,
                'rows'       => $read['row_count'],
                'sample'     => self::sample( $read ),
                'undo'       => $read['undo'] ? $read['undo_how'] : null,
                'warnings'   => $read['notes'],
                'plan'       => self::plan( $statement ),
                'read_token' => $token,
                'call'       => $call,
            ],
        ];
    }

    /* -------------------------------- run ---------------------------------- */

    /**
     * @return array{success: bool, applied: bool, message: string, data: array}
     */
    public static function run( array $input ) {
        $statement = new AVCF_DB_SQL_Statement( isset( $input['sql'] ) ? $input['sql'] : '' );
        $checked   = self::validate( $statement );

        if ( isset( $checked['error'] ) ) {
            return self::fail( $checked['error'] );
        }

        $claim = AVCF_DB_Reads::claim( isset( $input['read_token'] ) ? $input['read_token'] : null, self::TOOL, $statement->sql );

        if ( isset( $claim['error'] ) ) {
            return self::fail( $claim['error'] );
        }

        $refusal = self::refusal( $statement, $checked, $claim['read'], $input );

        if ( null !== $refusal ) {
            return self::fail( $refusal );
        }

        if ( ! AVCF_DB_Changes::ensure_table() ) {
            return self::fail( 'Could not create the change log: ' . AVCF_DB::last_error() );
        }

        $change_id = AVCF_DB_Changes::new_change_id();
        $reason    = isset( $input['reason'] ) ? (string) $input['reason'] : '';
        $result    = $statement->is_row_write() || AVCF_DB_SQL_Statement::KIND_INSERT === $statement->kind
            ? self::run_rows( $statement, $claim['read'], $change_id, $reason, ! empty( $input['allow_no_undo'] ) )
            : self::run_schema( $statement, $claim['read'], $change_id, $reason, ! empty( $input['allow_no_undo'] ) );

        if ( $result['success'] ) {
            AVCF_DB_Reads::consume( $input['read_token'] );
            AVCF_DB_Changes::flush_caches();
            $result['data']['change_id'] = $change_id;
        }

        return $result;
    }

    /* ------------------------------ checks --------------------------------- */

    /**
     * Everything that can be checked without reading rows.
     *
     * @return array{error?: string, table?: array|null}
     */
    private static function validate( AVCF_DB_SQL_Statement $statement ) {
        if ( ! $statement->ok() ) {
            return [ 'error' => $statement->error ];
        }

        $dbms = AVCF_DB::dbms();
        if ( null === $dbms ) {
            return [ 'error' => 'The database system behind this site is not supported.' ];
        }

        $database = AVCF_DB::database();
        foreach ( $statement->qualified_schemas() as $schema ) {
            if ( $schema !== $database ) {
                return [ 'error' => sprintf( 'The statement refers to the "%s" database. run-sql only works inside this site\'s own database.', $schema ) ];
            }
        }

        if ( AVCF_DB_SQL_Statement::KIND_SET_GLOBAL === $statement->kind ) {
            $refused = array_diff( array_keys( $statement->globals ), $dbms->settable_globals() );
            return $refused ? [ 'error' => 'These settings cannot be changed through run-sql: ' . implode( ', ', $refused ) . '. Allowed: ' . implode( ', ', $dbms->settable_globals() ) . '.' ] : [ 'table' => null ];
        }

        $sensitive = $statement->sensitive_write_match();
        if ( null !== $sensitive ) {
            return [ 'error' => sprintf( 'run-sql will not write "%s": passwords, security keys and role/capability values are protected. Use the dedicated user and settings tools for those.', $sensitive ) ];
        }

        return self::validate_tables( $statement );
    }

    private static function validate_tables( AVCF_DB_SQL_Statement $statement ) {
        foreach ( array_filter( [ $statement->table, $statement->new_table ] ) as $name ) {
            if ( ! AVCF_DB::is_wordpress_table( $name ) ) {
                return [ 'error' => sprintf( '"%s" does not carry this site\'s WordPress table prefix. run-sql only changes the site\'s own tables.', $name ) ];
            }
            if ( AVCF_DB::is_own_table( $name ) ) {
                return [ 'error' => sprintf( '"%s" is the database tools\' own record and cannot be changed through run-sql.', $name ) ];
            }
        }

        $table   = AVCF_DB::table( $statement->table );
        $creates = AVCF_DB_SQL_Statement::KIND_CREATE_TABLE === $statement->kind;

        if ( $creates && null !== $table ) {
            return [ 'error' => sprintf( '%s already exists.', $statement->table ) ];
        }
        if ( ! $creates && null === $table ) {
            return [ 'error' => sprintf( 'No table named "%s" in this database.', $statement->table ) ];
        }
        if ( AVCF_DB_SQL_Statement::KIND_RENAME === $statement->kind && null !== AVCF_DB::table( $statement->new_table ) ) {
            return [ 'error' => sprintf( '%s already exists.', $statement->new_table ) ];
        }

        return self::validate_keys( $statement, $table );
    }

    private static function validate_keys( AVCF_DB_SQL_Statement $statement, $table ) {
        if ( ! $statement->is_row_write() ) {
            return [ 'table' => $table ];
        }

        $pk = AVCF_DB::primary_key( $statement->table );

        if ( empty( $pk ) ) {
            return [ 'error' => sprintf( '%s has no primary key, so the rows a change touches cannot be pinned down or put back. Give it one first.', $statement->table ) ];
        }

        $changed = array_intersect( array_map( 'strtolower', $statement->assigned ), array_map( 'strtolower', $pk ) );

        return $changed ? [ 'error' => 'run-sql does not change primary key values; insert new rows and delete the old ones instead.' ] : [ 'table' => $table ];
    }

    private static function refusal( AVCF_DB_SQL_Statement $statement, array $checked, array $read, array $input ) {
        if ( $statement->is_row_write() && ( ! isset( $input['expected_rows'] ) || (int) $input['expected_rows'] !== $read['row_count'] ) ) {
            return sprintf( 'expected_rows must be %d, the number of rows the preview read.', $read['row_count'] );
        }

        if ( self::needs_large( $statement, $checked ) && empty( $input['allow_large'] ) ) {
            return sprintf( '%s is %s. Rebuilding it can take minutes and blocks writes to it; pass allow_large:true to proceed.', $statement->table, size_format( AVCF_DB::table_bytes( $checked['table'] ) ) );
        }

        return null;
    }

    private static function needs_large( AVCF_DB_SQL_Statement $statement, array $checked ) {
        $rebuilds = [ AVCF_DB_SQL_Statement::KIND_ALTER, AVCF_DB_SQL_Statement::KIND_CREATE_INDEX, AVCF_DB_SQL_Statement::KIND_DROP_INDEX, AVCF_DB_SQL_Statement::KIND_MAINTENANCE ];

        return in_array( $statement->kind, $rebuilds, true ) && ! empty( $checked['table'] ) && AVCF_DB::table_bytes( $checked['table'] ) > self::LARGE_TABLE_BYTES;
    }

    /* ------------------------------- reads --------------------------------- */

    /**
     * Read what the statement targets.
     *
     * @return array{error?: string, keys?: array, fingerprint?: string, row_count?: int|null, snapshot?: array|null, undo?: bool, undo_how?: string, notes?: string[]}
     */
    private static function read( AVCF_DB_SQL_Statement $statement, $lock ) {
        switch ( $statement->kind ) {
            case AVCF_DB_SQL_Statement::KIND_UPDATE:
            case AVCF_DB_SQL_Statement::KIND_DELETE:
                return self::read_rows( $statement, $lock );
            case AVCF_DB_SQL_Statement::KIND_INSERT:
                return self::read_insert( $statement );
            case AVCF_DB_SQL_Statement::KIND_SET_GLOBAL:
                return self::read_globals( $statement );
        }

        return self::read_table( $statement );
    }

    private static function read_rows( AVCF_DB_SQL_Statement $statement, $lock ) {
        $snapshot = AVCF_DB_Snapshot::rows( $statement->table, $statement->where, $statement->tail, $lock );

        if ( null === $snapshot ) {
            return [ 'error' => 'Could not read the rows the statement targets: ' . AVCF_DB::last_error() ];
        }
        if ( count( $snapshot['rows'] ) > self::MAX_ROWS ) {
            return [ 'error' => sprintf( 'The statement matches %d rows; one run-sql call changes at most %d. Narrow the WHERE or add LIMIT and repeat.', count( $snapshot['rows'] ), self::MAX_ROWS ) ];
        }

        $fits = AVCF_DB_Snapshot::bytes( $snapshot['rows'] ) <= AVCF_DB_Changes::MAX_SNAPSHOT_BYTES;

        return [
            'keys'        => array_map( function ( $row ) use ( $snapshot ) { return AVCF_DB_Snapshot::key_of( $row, $snapshot['pk'] ); }, $snapshot['rows'] ),
            'fingerprint' => AVCF_DB_Snapshot::fingerprint( $snapshot['rows'] ),
            'row_count'   => count( $snapshot['rows'] ),
            'snapshot'    => $snapshot,
            'undo'        => $fits,
            'undo_how'    => 'The rows are saved before the change; undo puts them back.',
            'notes'       => $fits ? [] : [ 'These rows are too large to keep a copy of, so this change cannot be undone.' ],
        ];
    }

    private static function read_insert( AVCF_DB_SQL_Statement $statement ) {
        $pk   = AVCF_DB::primary_key( $statement->table );
        $undo = 1 === count( $pk ) && AVCF_DB::dbms()->insert_returning_supported();

        return [
            'keys'        => [],
            'fingerprint' => hash( 'sha256', (string) AVCF_DB::create_statement( $statement->table ) ),
            'row_count'   => null,
            'snapshot'    => null,
            'undo'        => $undo,
            'undo_how'    => 'The keys of the inserted rows are recorded; undo deletes those rows if they are unchanged.',
            'notes'       => $undo ? [] : [ 'The inserted rows cannot be tracked on this table (it needs a single-column primary key), so this change cannot be undone.' ],
        ];
    }

    private static function read_globals( AVCF_DB_SQL_Statement $statement ) {
        $values = self::global_values( array_keys( $statement->globals ) );

        return [
            'keys'        => array_keys( $values ),
            'fingerprint' => hash( 'sha256', (string) wp_json_encode( $values ) ),
            'row_count'   => null,
            'snapshot'    => [ 'globals' => $values ],
            'undo'        => true,
            'undo_how'    => 'The current values are saved; undo sets them back.',
            'notes'       => [ 'Server settings apply to every database on this server until it restarts, and need a privilege many hosts withhold.' ],
        ];
    }

    private static function read_table( AVCF_DB_SQL_Statement $statement ) {
        $kind  = $statement->kind;
        $table = AVCF_DB::table( $statement->table );
        $state = AVCF_DB_Changes::table_state( $statement->table ) . ( AVCF_DB_SQL_Statement::KIND_RENAME === $kind ? '|' . AVCF_DB_Changes::table_state( $statement->new_table ) : '' );
        $copy  = in_array( $kind, [ AVCF_DB_SQL_Statement::KIND_ALTER, AVCF_DB_SQL_Statement::KIND_TRUNCATE, AVCF_DB_SQL_Statement::KIND_DROP_TABLE ], true );
        $fits  = ! $copy || ( null !== $table && AVCF_DB::table_bytes( $table ) <= AVCF_DB_Changes::MAX_SNAPSHOT_BYTES );
        $hows  = [
            AVCF_DB_SQL_Statement::KIND_CREATE_TABLE => 'Undo drops the new table if nothing has been written to it.',
            AVCF_DB_SQL_Statement::KIND_CREATE_INDEX => 'Undo drops the new index.',
            AVCF_DB_SQL_Statement::KIND_DROP_INDEX   => 'The index definition is saved; undo adds it back.',
            AVCF_DB_SQL_Statement::KIND_RENAME       => 'Undo renames it back.',
            AVCF_DB_SQL_Statement::KIND_MAINTENANCE  => 'Nothing to undo: it does not change data or structure.',
        ];

        return [
            'keys'        => array_values( array_filter( [ $statement->table, $statement->new_table ] ) ),
            'fingerprint' => hash( 'sha256', $state ),
            'row_count'   => null === $table ? 0 : (int) $table['row_estimate'],
            'snapshot'    => null,
            'undo'        => $fits,
            'undo_how'    => $copy ? 'The table\'s definition and rows are saved; undo recreates it as it was if nothing has changed it since.' : $hows[ $kind ],
            'notes'       => $fits ? [] : [ sprintf( '%s is too large to keep a copy of, so this change cannot be undone.', $statement->table ) ],
        ];
    }

    private static function global_values( array $names ) {
        $values = [];
        foreach ( $names as $name ) {
            $values[ $name ] = AVCF_DB::scalar( 'SELECT @@GLOBAL.' . $name );
        }

        return $values;
    }

    /* ----------------------------- execution ------------------------------- */

    private static function run_rows( AVCF_DB_SQL_Statement $statement, array $read, $change_id, $reason, $allow_no_undo ) {
        $table         = AVCF_DB::table( $statement->table );
        $transactional = 'InnoDB' === $table['engine'];

        if ( $transactional ) {
            AVCF_DB::begin();
        }

        $result = AVCF_DB_SQL_Statement::KIND_INSERT === $statement->kind
            ? self::apply_insert( $statement, $read, $change_id, $reason, $allow_no_undo )
            : self::apply_row_write( $statement, $read, $change_id, $reason, $allow_no_undo );

        if ( $transactional ) {
            if ( $result['success'] ) {
                AVCF_DB::commit();
            } else {
                AVCF_DB::rollback();
            }
        }

        return $result;
    }

    private static function apply_row_write( AVCF_DB_SQL_Statement $statement, array $read, $change_id, $reason, $allow_no_undo ) {
        $now = self::read_rows( $statement, true );

        if ( isset( $now['error'] ) ) {
            return self::fail( $now['error'] );
        }
        if ( $now['fingerprint'] !== $read['fingerprint'] || $now['keys'] !== $read['row_keys'] ) {
            return self::fail( 'The rows this statement targets have changed since they were read (different rows, or different values). Nothing was changed; preview it again.' );
        }
        if ( ! $now['undo'] && ! $allow_no_undo ) {
            return self::fail( 'These rows are too large to keep a copy of. Pass allow_no_undo:true to change them without undo.' );
        }

        $snapshot = $now['snapshot'];
        $pinned   = $statement->head . ' WHERE ' . ( null === $statement->where ? '' : '(' . $statement->where . ') AND ' )
            . AVCF_DB::key_condition( $snapshot['pk'], $now['keys'] ) . ( '' === $statement->tail ? '' : ' ' . $statement->tail );
        $result   = AVCF_DB::execute( $pinned, AVCF_DB::WRITE_TIMEOUT );

        if ( ! $result['ok'] ) {
            return self::fail( 'The database refused the statement: ' . $result['error'] );
        }
        if ( $result['affected'] > $read['row_count'] ) {
            return self::fail( 'The statement changed more rows than were read, so it was rolled back.' );
        }

        $payload = $now['undo'] ? self::row_payload( $statement, $snapshot, $now['keys'] ) : null;
        $kind    = null === $payload ? AVCF_DB_Changes::KIND_NONE : ( AVCF_DB_SQL_Statement::KIND_UPDATE === $statement->kind ? AVCF_DB_Changes::KIND_ROWS_UPDATE : AVCF_DB_Changes::KIND_ROWS_DELETE );

        if ( null === AVCF_DB_Changes::record( $change_id, self::TOOL, $kind, $statement->table, $statement->sql, $reason, $result['affected'], $payload ) ) {
            return self::fail( 'Could not record the change, so it was rolled back: ' . AVCF_DB::last_error() );
        }

        return self::done( sprintf( '%d row(s) %s in %s.', $result['affected'], AVCF_DB_SQL_Statement::KIND_UPDATE === $statement->kind ? 'updated' : 'deleted', $statement->table ), [ 'affected' => $result['affected'], 'undo' => null !== $payload ] );
    }

    private static function row_payload( AVCF_DB_SQL_Statement $statement, array $snapshot, array $keys ) {
        $payload = [ 'table' => $statement->table, 'pk' => $snapshot['pk'], 'columns' => $snapshot['columns'] ];

        if ( AVCF_DB_SQL_Statement::KIND_DELETE === $statement->kind ) {
            return $payload + [ 'rows' => $snapshot['rows'] ];
        }

        $after = [];
        foreach ( AVCF_DB_Snapshot::rows_by_keys( $statement->table, $snapshot['columns'], $snapshot['pk'], $keys ) as $key => $row ) {
            $after[ $key ] = AVCF_DB_Snapshot::row_fingerprint( $row );
        }

        return $payload + [ 'before' => $snapshot['rows'], 'after' => $after ];
    }

    private static function apply_insert( AVCF_DB_SQL_Statement $statement, array $read, $change_id, $reason, $allow_no_undo ) {
        $now = self::read_insert( $statement );

        if ( $now['fingerprint'] !== $read['fingerprint'] ) {
            return self::fail( sprintf( 'The structure of %s has changed since it was read. Preview the statement again.', $statement->table ) );
        }
        if ( ! $now['undo'] && ! $allow_no_undo ) {
            return self::fail( 'Inserted rows cannot be tracked on this table. Pass allow_no_undo:true to insert without undo.' );
        }

        $pk = AVCF_DB::primary_key( $statement->table );

        if ( ! $now['undo'] ) {
            $result = AVCF_DB::execute( $statement->sql, AVCF_DB::WRITE_TIMEOUT );
            if ( ! $result['ok'] ) {
                return self::fail( 'The database refused the statement: ' . $result['error'] );
            }
            AVCF_DB_Changes::record( $change_id, self::TOOL, AVCF_DB_Changes::KIND_NONE, $statement->table, $statement->sql, $reason, $result['affected'], null );

            return self::done( sprintf( '%d row(s) inserted into %s.', $result['affected'], $statement->table ), [ 'affected' => $result['affected'], 'undo' => false ] );
        }

        $returned = AVCF_DB::select( $statement->sql . ' RETURNING ' . AVCF_DB::ident( $pk[0] ), AVCF_DB::WRITE_TIMEOUT );

        if ( null === $returned ) {
            return self::fail( 'The database refused the statement: ' . AVCF_DB::last_error() );
        }
        if ( count( $returned ) > self::MAX_ROWS ) {
            return self::fail( sprintf( 'The statement inserted %d rows; one run-sql call adds at most %d. It was rolled back.', count( $returned ), self::MAX_ROWS ) );
        }

        $keys    = array_map( function ( $row ) { return array_values( AVCF_DB_Snapshot::encode_row( $row ) ); }, $returned );
        $columns = AVCF_DB::stored_columns( $statement->table );
        $after   = [];
        foreach ( AVCF_DB_Snapshot::rows_by_keys( $statement->table, $columns, $pk, $keys ) as $key => $row ) {
            $after[ $key ] = AVCF_DB_Snapshot::row_fingerprint( $row );
        }

        $payload = [ 'table' => $statement->table, 'pk' => $pk, 'columns' => $columns, 'keys' => $keys, 'after' => $after ];

        if ( null === AVCF_DB_Changes::record( $change_id, self::TOOL, AVCF_DB_Changes::KIND_ROWS_INSERT, $statement->table, $statement->sql, $reason, count( $keys ), $payload ) ) {
            return self::fail( 'Could not record the change, so it was rolled back: ' . AVCF_DB::last_error() );
        }

        return self::done( sprintf( '%d row(s) inserted into %s.', count( $keys ), $statement->table ), [ 'affected' => count( $keys ), 'undo' => true ] );
    }

    private static function run_schema( AVCF_DB_SQL_Statement $statement, array $read, $change_id, $reason, $allow_no_undo ) {
        $now = self::read( $statement, false );

        if ( isset( $now['error'] ) ) {
            return self::fail( $now['error'] );
        }
        if ( $now['fingerprint'] !== $read['fingerprint'] ) {
            return self::fail( sprintf( '%s has changed since it was read. Nothing was changed; preview it again.', AVCF_DB_SQL_Statement::KIND_SET_GLOBAL === $statement->kind ? 'The setting' : $statement->table ) );
        }
        if ( ! $now['undo'] && ! $allow_no_undo ) {
            return self::fail( sprintf( '%s is too large to keep a copy of. Pass allow_no_undo:true to change it without undo.', $statement->table ) );
        }

        $before = self::schema_before( $statement, $now['undo'] );

        if ( isset( $before['rows'] ) && AVCF_DB_Snapshot::bytes( $before['rows'] ) > AVCF_DB_Changes::MAX_SNAPSHOT_BYTES ) {
            if ( ! $allow_no_undo ) {
                return self::fail( sprintf( '%s turned out too large to keep a copy of (its size estimate was low). Pass allow_no_undo:true to change it without undo.', $statement->table ) );
            }
            $before = [];
        }

        $result = AVCF_DB::execute( $statement->sql, AVCF_DB_SQL_Statement::KIND_SET_GLOBAL === $statement->kind ? null : AVCF_DB::WRITE_TIMEOUT );

        if ( ! $result['ok'] ) {
            return self::fail( self::refused_message( $result['error'] ) );
        }

        $entry = self::schema_entry( $statement, $before );

        AVCF_DB_Changes::record( $change_id, self::TOOL, $entry['kind'], $statement->table, $statement->sql, $reason, $result['affected'], $entry['payload'] );

        return self::done( self::done_message( $statement ), [ 'affected' => $result['affected'], 'undo' => AVCF_DB_Changes::KIND_NONE !== $entry['kind'] ] );
    }

    /** What has to be saved before a schema statement runs. */
    private static function schema_before( AVCF_DB_SQL_Statement $statement, $undo ) {
        $kind = $statement->kind;

        if ( AVCF_DB_SQL_Statement::KIND_SET_GLOBAL === $kind ) {
            return [ 'globals' => self::global_values( array_keys( $statement->globals ) ) ];
        }
        if ( AVCF_DB_SQL_Statement::KIND_DROP_INDEX === $kind ) {
            return [ 'index_line' => self::index_definition( $statement->table, $statement->index ) ];
        }
        if ( $undo && in_array( $kind, [ AVCF_DB_SQL_Statement::KIND_ALTER, AVCF_DB_SQL_Statement::KIND_TRUNCATE, AVCF_DB_SQL_Statement::KIND_DROP_TABLE ], true ) ) {
            $snapshot = AVCF_DB_Snapshot::rows( $statement->table, null );
            return [ 'create' => AVCF_DB::create_statement( $statement->table ), 'columns' => $snapshot['columns'], 'rows' => $snapshot['rows'] ];
        }

        return [];
    }

    private static function schema_entry( AVCF_DB_SQL_Statement $statement, array $before ) {
        $t = $statement->table;

        switch ( $statement->kind ) {
            case AVCF_DB_SQL_Statement::KIND_ALTER:
            case AVCF_DB_SQL_Statement::KIND_TRUNCATE:
            case AVCF_DB_SQL_Statement::KIND_DROP_TABLE:
                return empty( $before ) ? self::entry( AVCF_DB_Changes::KIND_NONE, null ) : self::entry( AVCF_DB_Changes::KIND_TABLE_SNAPSHOT, $before + [ 'table' => $t, 'after_state' => AVCF_DB_Changes::table_state( $t ) ] );
            case AVCF_DB_SQL_Statement::KIND_CREATE_TABLE:
                return self::entry( AVCF_DB_Changes::KIND_TABLE_CREATED, [ 'table' => $t, 'after_state' => AVCF_DB_Changes::table_state( $t ) ] );
            case AVCF_DB_SQL_Statement::KIND_CREATE_INDEX:
                return self::entry( AVCF_DB_Changes::KIND_INVERSE, [ 'statements' => [ 'DROP INDEX ' . AVCF_DB::ident( $statement->index ) . ' ON ' . AVCF_DB::ident( $t ) ], 'check' => [ 'table' => $t, 'index_exists' => $statement->index ] ] );
            case AVCF_DB_SQL_Statement::KIND_DROP_INDEX:
                return null === $before['index_line'] ? self::entry( AVCF_DB_Changes::KIND_NONE, null ) : self::entry( AVCF_DB_Changes::KIND_INVERSE, [ 'statements' => [ 'ALTER TABLE ' . AVCF_DB::ident( $t ) . ' ADD ' . $before['index_line'] ], 'check' => [ 'table' => $t, 'index_absent' => $statement->index ] ] );
            case AVCF_DB_SQL_Statement::KIND_RENAME:
                return self::entry( AVCF_DB_Changes::KIND_INVERSE, [ 'statements' => [ 'RENAME TABLE ' . AVCF_DB::ident( $statement->new_table ) . ' TO ' . AVCF_DB::ident( $t ) ], 'check' => [ 'table_exists' => $statement->new_table, 'table_absent' => $t ] ] );
            case AVCF_DB_SQL_Statement::KIND_SET_GLOBAL:
                return self::entry( AVCF_DB_Changes::KIND_INVERSE, self::globals_inverse( $statement, $before['globals'] ) );
        }

        return self::entry( AVCF_DB_Changes::KIND_NONE, null );
    }

    private static function entry( $kind, $payload ) {
        return [ 'kind' => $kind, 'payload' => $payload ];
    }

    private static function globals_inverse( AVCF_DB_SQL_Statement $statement, array $before ) {
        $after      = self::global_values( array_keys( $statement->globals ) );
        $statements = [];
        foreach ( $before as $name => $value ) {
            $statements[] = 'SET GLOBAL ' . $name . ' = ' . ( is_numeric( $value ) ? $value : AVCF_DB::literal( $value ) );
        }

        return [ 'statements' => $statements, 'check' => [ 'globals' => $after ] ];
    }

    /** The KEY line for an index from SHOW CREATE TABLE, which ALTER TABLE … ADD accepts as-is. */
    private static function index_definition( $table, $index ) {
        $create = (string) AVCF_DB::create_statement( $table );
        $quoted = preg_quote( AVCF_DB::ident( $index ), '/' );

        return preg_match( '/^\s*((?:UNIQUE |FULLTEXT |SPATIAL |VECTOR )?KEY ' . $quoted . ' .*?),?$/m', $create, $m ) ? $m[1] : null;
    }

    /* ------------------------------ output --------------------------------- */

    private static function describe( AVCF_DB_SQL_Statement $statement, array $read ) {
        switch ( $statement->kind ) {
            case AVCF_DB_SQL_Statement::KIND_UPDATE:
                return sprintf( 'Would update %d row(s) in %s.', $read['row_count'], $statement->table );
            case AVCF_DB_SQL_Statement::KIND_DELETE:
                return sprintf( 'Would delete %d row(s) from %s.', $read['row_count'], $statement->table );
            case AVCF_DB_SQL_Statement::KIND_INSERT:
                return sprintf( 'Would insert into %s.', $statement->table );
            case AVCF_DB_SQL_Statement::KIND_SET_GLOBAL:
                return 'Would change server settings: ' . implode( ', ', array_keys( $statement->globals ) ) . '.';
        }

        return sprintf( 'Would run %s on %s (about %d rows).', str_replace( '_', ' ', $statement->kind ), $statement->table, (int) $read['row_count'] );
    }

    private static function done_message( AVCF_DB_SQL_Statement $statement ) {
        return AVCF_DB_SQL_Statement::KIND_SET_GLOBAL === $statement->kind
            ? 'Server settings changed: ' . implode( ', ', array_keys( $statement->globals ) ) . '.'
            : sprintf( 'Ran %s on %s.', str_replace( '_', ' ', $statement->kind ), $statement->table );
    }

    private static function refused_message( $error ) {
        $denied = false !== stripos( $error, 'denied' ) || false !== stripos( $error, 'privilege' );

        return $denied ? 'This database user is not allowed to make that change: ' . $error . ' The host would have to make it.' : 'The database refused the statement: ' . $error;
    }

    private static function sample( array $read ) {
        if ( empty( $read['snapshot']['rows'] ) ) {
            return [];
        }

        $rows = array_slice( $read['snapshot']['rows'], 0, self::SAMPLE_ROWS );
        $rows = array_map( function ( $row ) {
            return array_map( function ( $value ) {
                if ( is_array( $value ) ) {
                    return sprintf( '[%d bytes of binary]', strlen( $value['hex'] ) / 2 );
                }
                return is_string( $value ) && mb_strlen( $value ) > self::SAMPLE_VALUE_CHARS ? mb_substr( $value, 0, self::SAMPLE_VALUE_CHARS ) . '…' : $value;
            }, $row );
        }, $rows );

        return class_exists( 'AVCF_Abilities_ReadOnly' ) ? ( new AVCF_Abilities_ReadOnly() )->redact_rows( $rows ) : $rows;
    }

    private static function plan( AVCF_DB_SQL_Statement $statement ) {
        if ( ! in_array( $statement->kind, [ AVCF_DB_SQL_Statement::KIND_UPDATE, AVCF_DB_SQL_Statement::KIND_DELETE, AVCF_DB_SQL_Statement::KIND_INSERT ], true ) ) {
            return null;
        }

        $plan = AVCF_DB::explain( $statement->sql, false );

        return is_array( $plan ) ? AVCF_DB::dbms()->plan_tables( $plan ) : null;
    }

    private static function done( $message, array $data ) {
        return [ 'success' => true, 'applied' => true, 'message' => $message, 'data' => $data ];
    }

    private static function fail( $message ) {
        return [ 'success' => false, 'applied' => false, 'message' => $message, 'data' => [] ];
    }
}
