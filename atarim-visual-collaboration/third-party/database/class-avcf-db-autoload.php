<?php
/**
 * Turning options' autoload off (or back on), with read-before-write and undo.
 *
 * Kept apart from run-sql because WordPress caches every autoloaded option in
 * one object-cache entry; its own API updates the flag and clears that entry.
 *
 * @package atarim-visual-collaboration
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class AVCF_DB_Autoload {

    const TOOL = 'set-autoload';

    /** Options WordPress reads on every request; turning their autoload off only adds queries. */
    const ALWAYS_AUTOLOAD = [
        'siteurl', 'home', 'blogname', 'blogdescription', 'active_plugins', 'template', 'stylesheet',
        'cron', 'rewrite_rules', 'permalink_structure', 'wp_user_roles', 'db_version', 'timezone_string',
        'gmt_offset', 'date_format', 'time_format', 'WPLANG', 'sidebars_widgets', 'widget_block',
        'can_compress_scripts', 'auto_core_update_notified', 'recently_activated', 'uninstall_plugins',
    ];

    /**
     * Preview without a read_token; apply with the token the preview returned.
     *
     * @return array{success: bool, applied: bool, message: string, data: array}
     */
    public static function handle( array $input ) {
        $names    = array_values( array_unique( array_filter( array_map( 'strval', isset( $input['options'] ) ? (array) $input['options'] : [] ) ) ) );
        $autoload = ! empty( $input['autoload'] );
        sort( $names );

        if ( empty( $names ) ) {
            return self::fail( 'options is required.' );
        }

        $refused = $autoload ? [] : array_values( array_intersect( $names, self::ALWAYS_AUTOLOAD ) );
        $state   = self::state( array_values( array_diff( $names, $refused ) ) );
        $missing = array_values( array_diff( $names, $refused, array_keys( $state ) ) );
        $bytes   = array_sum( array_column( $state, 'bytes' ) );
        $subject = (string) wp_json_encode( [ 'options' => $names, 'autoload' => $autoload ] );
        $data    = [ 'options' => array_values( $state ), 'missing' => $missing, 'refused' => $refused, 'bytes' => $bytes ];

        if ( empty( $state ) ) {
            return self::fail( 'None of the options can be changed.', $data );
        }

        $fingerprint = hash( 'sha256', (string) wp_json_encode( array_map( function ( $o ) { return $o['autoload']; }, $state ) ) );

        if ( empty( $input['read_token'] ) ) {
            return self::preview( $names, $autoload, $state, $subject, $fingerprint, $data );
        }

        $claim = AVCF_DB_Reads::claim( $input['read_token'], self::TOOL, $subject );

        if ( isset( $claim['error'] ) ) {
            return self::fail( $claim['error'], $data );
        }
        if ( $claim['read']['fingerprint'] !== $fingerprint ) {
            return self::fail( 'These options have changed since they were read. Nothing was changed; preview again.', $data );
        }

        return self::apply( $input['read_token'], $autoload, $state, $data, $bytes );
    }

    private static function preview( array $names, $autoload, array $state, $subject, $fingerprint, array $data ) {
        $token = AVCF_DB_Reads::issue( self::TOOL, $subject, null, array_keys( $state ), $fingerprint, count( $state ) );

        if ( null === $token ) {
            return self::fail( 'Could not record the read: ' . AVCF_DB::last_error(), $data );
        }

        $data['read_token'] = $token;
        $data['call']       = [ 'options' => $names, 'autoload' => $autoload, 'read_token' => $token ];

        return [
            'success' => true,
            'applied' => false,
            'message' => sprintf( '%d option(s), %s, would be set to autoload %s. Nothing changed; call again with this read_token to apply.', count( $state ), size_format( $data['bytes'] ), $autoload ? 'on' : 'off' ),
            'data'    => $data,
        ];
    }

    private static function apply( $token, $autoload, array $state, array $data, $bytes ) {
        global $wpdb;

        if ( ! AVCF_DB_Changes::ensure_table() ) {
            return self::fail( 'Could not create the change log: ' . AVCF_DB::last_error(), $data );
        }

        if ( function_exists( 'wp_set_option_autoload_values' ) ) {
            wp_set_option_autoload_values( array_fill_keys( array_keys( $state ), $autoload ) );
        } else {
            foreach ( array_keys( $state ) as $name ) {
                $wpdb->update( $wpdb->options, [ 'autoload' => $autoload ? 'yes' : 'no' ], [ 'option_name' => $name ] );
            }
        }
        wp_cache_delete( 'alloptions', 'options' );
        wp_cache_delete( 'notoptions', 'options' );

        $after   = self::state( array_keys( $state ) );
        $changes = [];
        foreach ( $state as $name => $before ) {
            $changes[ $name ] = [ 'before' => $before['autoload'], 'after' => isset( $after[ $name ] ) ? $after[ $name ]['autoload'] : null ];
        }

        $change_id = AVCF_DB_Changes::new_change_id();
        AVCF_DB_Changes::record( $change_id, self::TOOL, AVCF_DB_Changes::KIND_AUTOLOAD, $wpdb->options, null, null, count( $changes ), [ 'options' => $changes ] );
        AVCF_DB_Reads::consume( $token );

        $data['options']   = array_values( $after );
        $data['change_id'] = $change_id;

        return [
            'success' => true,
            'applied' => true,
            'message' => sprintf( 'Set %d option(s), %s, to autoload %s.', count( $state ), size_format( $bytes ), $autoload ? 'on' : 'off' ),
            'data'    => $data,
        ];
    }

    private static function state( array $names ) {
        global $wpdb;

        if ( empty( $names ) ) {
            return [];
        }

        $placeholders = implode( ',', array_fill( 0, count( $names ), '%s' ) );
        $rows         = AVCF_DB::select( $wpdb->prepare( "SELECT option_name AS name, autoload, LENGTH(option_value) AS bytes FROM {$wpdb->options} WHERE option_name IN ({$placeholders}) ORDER BY option_name", $names ) );

        $out = [];
        foreach ( (array) $rows as $row ) {
            $out[ $row['name'] ] = [ 'name' => $row['name'], 'autoload' => $row['autoload'], 'bytes' => (int) $row['bytes'] ];
        }

        return $out;
    }

    private static function fail( $message, array $data = [] ) {
        return [ 'success' => false, 'applied' => false, 'message' => $message, 'data' => $data ];
    }
}
