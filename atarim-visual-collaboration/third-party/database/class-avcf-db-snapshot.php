<?php
/**
 * Reads rows exactly as stored, so they can be fingerprinted (to prove a write
 * touches only what was read) and written back (to undo it).
 *
 * Columns are listed explicitly rather than with *, so invisible columns are
 * kept and generated ones (which cannot be written) are skipped. Values that
 * are not valid UTF-8 are kept as hex.
 *
 * @package atarim-visual-collaboration
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class AVCF_DB_Snapshot {

    /**
     * Rows of $table matching $condition, ordered by primary key.
     *
     * @param string      $table      Table name, already matched against information_schema.
     * @param string|null $condition  SQL condition, or null for every row.
     * @param string      $tail       ORDER BY / LIMIT to apply instead of the key order.
     * @param bool        $lock       Lock the rows for the rest of the transaction.
     * @return array{columns: string[], pk: string[], rows: array[]}|null
     */
    public static function rows( $table, $condition, $tail = '', $lock = false, $timeout = AVCF_DB::WRITE_TIMEOUT ) {
        $columns = AVCF_DB::stored_columns( $table );
        $pk      = AVCF_DB::primary_key( $table );

        if ( empty( $columns ) ) {
            return null;
        }

        $order = '' !== $tail ? ' ' . $tail : ( $pk ? ' ORDER BY ' . implode( ', ', array_map( [ 'AVCF_DB', 'ident' ], $pk ) ) : '' );
        $sql   = 'SELECT ' . self::column_list( $columns ) . ' FROM ' . AVCF_DB::ident( $table )
            . ( null === $condition ? '' : ' WHERE ' . $condition ) . $order . ( $lock ? ' FOR UPDATE' : '' );
        $rows  = AVCF_DB::select( $sql, $timeout );

        if ( null === $rows ) {
            return null;
        }

        return [ 'columns' => $columns, 'pk' => $pk, 'rows' => array_map( [ __CLASS__, 'encode_row' ], $rows ) ];
    }

    /**
     * Current rows for a list of keys, keyed by the JSON of each key.
     *
     * @return array<string, array>
     */
    public static function rows_by_keys( $table, array $columns, array $pk, array $keys ) {
        $out = [];

        foreach ( array_chunk( $keys, 500 ) as $chunk ) {
            $rows = AVCF_DB::select( 'SELECT ' . self::column_list( $columns ) . ' FROM ' . AVCF_DB::ident( $table ) . ' WHERE ' . AVCF_DB::key_condition( $pk, $chunk ), AVCF_DB::WRITE_TIMEOUT );
            foreach ( (array) $rows as $row ) {
                $row = self::encode_row( $row );
                $out[ wp_json_encode( self::key_of( $row, $pk ) ) ] = $row;
            }
        }

        return $out;
    }

    /** Explicit, quoted column list. */
    public static function column_list( array $columns ) {
        return implode( ', ', array_map( [ 'AVCF_DB', 'ident' ], $columns ) );
    }

    public static function encode_row( array $row ) {
        $out = [];
        foreach ( $row as $column => $value ) {
            $out[ $column ] = null === $value || mb_check_encoding( (string) $value, 'UTF-8' ) ? $value : [ 'hex' => bin2hex( (string) $value ) ];
        }

        return $out;
    }

    /** The primary-key values of a row, in key order. */
    public static function key_of( array $row, array $pk ) {
        return array_map( function ( $column ) use ( $row ) { return array_key_exists( $column, $row ) ? $row[ $column ] : null; }, $pk );
    }

    /** One fingerprint for a set of rows; the same rows in the same state give the same value. */
    public static function fingerprint( array $rows ) {
        return hash( 'sha256', (string) wp_json_encode( array_values( $rows ) ) );
    }

    public static function row_fingerprint( array $row ) {
        return hash( 'sha256', (string) wp_json_encode( $row ) );
    }

    /** Approximate stored size of a snapshot. */
    public static function bytes( array $rows ) {
        return strlen( (string) wp_json_encode( $rows ) );
    }

    /**
     * Write rows back, skipping any whose key is already present.
     *
     * @return array{inserted: int, present: int, error: string}
     */
    public static function insert_missing( $table, array $columns, array $pk, array $rows ) {
        $inserted = 0;
        $present  = 0;

        foreach ( array_chunk( $rows, 200 ) as $chunk ) {
            $missing = self::missing_rows( $table, $pk, $chunk );
            $present += count( $chunk ) - count( $missing );

            if ( empty( $missing ) ) {
                continue;
            }

            $values = array_map( function ( $row ) use ( $columns ) {
                return '(' . implode( ', ', array_map( function ( $c ) use ( $row ) { return AVCF_DB::literal( array_key_exists( $c, $row ) ? $row[ $c ] : null ); }, $columns ) ) . ')';
            }, $missing );

            $result = AVCF_DB::execute( 'INSERT INTO ' . AVCF_DB::ident( $table ) . ' (' . self::column_list( $columns ) . ') VALUES ' . implode( ', ', $values ), AVCF_DB::WRITE_TIMEOUT );

            if ( ! $result['ok'] ) {
                return [ 'inserted' => $inserted, 'present' => $present, 'error' => $result['error'] ];
            }
            $inserted += $result['affected'];
        }

        return [ 'inserted' => $inserted, 'present' => $present, 'error' => '' ];
    }

    private static function missing_rows( $table, array $pk, array $rows ) {
        if ( empty( $pk ) ) {
            return $rows;
        }

        $keys     = array_map( function ( $row ) use ( $pk ) { return self::key_of( $row, $pk ); }, $rows );
        $existing = AVCF_DB::select( 'SELECT ' . self::column_list( $pk ) . ' FROM ' . AVCF_DB::ident( $table ) . ' WHERE ' . AVCF_DB::key_condition( $pk, $keys ) );
        $found    = [];

        foreach ( (array) $existing as $row ) {
            $found[ wp_json_encode( array_values( self::encode_row( $row ) ) ) ] = true;
        }

        return array_values( array_filter( $rows, function ( $row ) use ( $pk, $found ) {
            return ! isset( $found[ wp_json_encode( self::key_of( $row, $pk ) ) ] );
        } ) );
    }
}
