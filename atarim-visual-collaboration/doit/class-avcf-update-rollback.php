<?php
/**
 * Per-update rollback for the update-plugin and update-theme abilities.
 *
 * Before an update the plugin or theme folder is copied to
 * wp-content/atarim-rollback/<type>-<name>; once the update succeeds it is
 * armed with a deadline. The Atarim Update Watchdog must-use plugin (installed
 * from doit/mu-plugins/ by this class) puts the copy back when the new version
 * causes a fatal error, or when the update is not confirmed by the deadline.
 * atarim/confirm-update keeps the update; atarim/revert-update puts it back.
 *
 * A plugin update can also keep a copy of the plugin's own tables and options
 * (snapshot_database), which the watchdog restores when it puts the update
 * back, so an update whose database changes stay within the plugin's own data
 * can be undone without a full-site backup.
 *
 * @package atarim-visual-collaboration
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class AVCF_Update_Rollback {

    const DEFAULT_MINUTES = 10;

    const MAX_MINUTES = 60;

    const WATCHDOG = 'atarim-update-watchdog.php';

    const DATABASE_BYTES = 52428800;

    const EXPORT_ROWS = 1000;

    /**
     * Copies the plugin or theme aside before it is updated.
     *
     * @param string $type 'plugin' or 'theme'.
     * @param string $live Absolute path of the plugin folder (or single-file plugin) or theme folder.
     * @return array|WP_Error { id, live, stash }
     */
    public static function stash( $type, $live ) {
        $watchdog = self::install_watchdog();
        if ( is_wp_error( $watchdog ) ) {
            return $watchdog;
        }

        $name = basename( $live );
        $id   = $type . '/' . preg_replace( '/\.php$/', '', $name );

        if ( isset( Atarim_Update_Watchdog::pending()[ $id ] ) ) {
            return new WP_Error( 'rollback_pending', sprintf( 'An earlier update of %s is still waiting to be confirmed or reverted.', $id ) );
        }

        $dir = Atarim_Update_Watchdog::dir();
        self::protect( $dir );
        // Append an unguessable token: the stash holds the plugin's code and, for
        // plugins that keep their own data, options.json and table dumps that can
        // contain secrets. The directory .htaccess that denies web access is not
        // honoured on every host (e.g. nginx), so a predictable path could be fetched
        // directly; a random suffix removes that. The absolute path is stored in the
        // watchdog state, so confirm/revert still finds the stash by path.
        $stash = $dir . '/' . $type . '-' . $name . '-' . wp_generate_password( 12, false );
        Atarim_Update_Watchdog::remove_tree( $stash );

        if ( ! Atarim_Update_Watchdog::copy_tree( $live, $stash ) ) {
            Atarim_Update_Watchdog::remove_tree( $stash );

            return new WP_Error( 'rollback_stash_failed', sprintf( 'Could not keep a copy of %s to roll back to.', $id ) );
        }

        return [ 'id' => $id, 'live' => $live, 'stash' => $stash ];
    }

    /**
     * Copies the plugin's own tables and options next to its stashed files.
     * Tables are named without the site's table prefix; tables WordPress itself
     * uses and options that decide which plugins and theme run are left out.
     * A table that does not exist yet is recorded as absent, so putting the
     * update back drops it.
     *
     * @param array $stash    From stash().
     * @param array $database { tables: string[], options: string[], option_prefixes: string[] }
     * @return array|WP_Error The stash with the copy's path, and what it holds, under 'database'.
     */
    public static function snapshot_database( array $stash, array $database ) {
        global $wpdb;

        if ( ! method_exists( 'Atarim_Update_Watchdog', 'is_own_table' ) ) {
            return new WP_Error( 'rollback_database_failed', 'The update watchdog loaded for this request is too old to restore the plugin\'s data; it is updated for the next request.' );
        }

        $tables = [];
        foreach ( (array) ( isset( $database['tables'] ) ? $database['tables'] : [] ) as $name ) {
            $table = is_string( $name ) ? $wpdb->prefix . $name : '';
            if ( Atarim_Update_Watchdog::is_own_table( $table ) ) {
                $tables[ $table ] = true;
            }
        }
        $options  = array_values( array_unique( array_filter( (array) ( isset( $database['options'] ) ? $database['options'] : [] ), [ 'Atarim_Update_Watchdog', 'is_own_option' ] ) ) );
        $prefixes = array_values( array_unique( array_filter( (array) ( isset( $database['option_prefixes'] ) ? $database['option_prefixes'] : [] ), [ 'Atarim_Update_Watchdog', 'is_option_prefix' ] ) ) );

        if ( $tables === [] && $options === [] && $prefixes === [] ) {
            return $stash;
        }

        $path = $stash['stash'] . '.database';
        Atarim_Update_Watchdog::remove_tree( $path );
        if ( ! wp_mkdir_p( $path ) ) {
            return new WP_Error( 'rollback_database_failed', 'Could not keep a copy of the plugin\'s data to roll back to.' );
        }

        $bytes    = 0;
        $manifest = [ 'tables' => [], 'options' => $options, 'option_prefixes' => $prefixes ];
        $rows     = [];
        foreach ( array_keys( $tables ) as $table ) {
            $create = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table
                ? $wpdb->get_row( "SHOW CREATE TABLE `{$table}`", ARRAY_N )
                : null;
            $manifest['tables'][ $table ] = is_array( $create ) ? $create[1] : null;
            $rows[ $table ]               = is_array( $create ) ? self::export_rows( $table, $path . '/' . $table . '.jsonl', $bytes ) : 0;
            if ( $rows[ $table ] === false ) {
                Atarim_Update_Watchdog::remove_tree( $path );

                return new WP_Error( 'rollback_database_failed', sprintf( 'Could not keep a copy of %s to roll back to: it is larger than %d MB, or could not be written.', $table, self::DATABASE_BYTES / 1048576 ) );
            }
        }

        $option_rows = self::option_rows( $options, $prefixes );
        $written     = file_put_contents( $path . '/options.json', wp_json_encode( $option_rows ) );
        if ( $written === false || file_put_contents( $path . '/manifest.json', wp_json_encode( $manifest ) ) === false ) {
            Atarim_Update_Watchdog::remove_tree( $path );

            return new WP_Error( 'rollback_database_failed', 'Could not keep a copy of the plugin\'s data to roll back to.' );
        }

        $stash['database'] = [
            'path'    => $path,
            'tables'  => $rows,
            'options' => count( $option_rows ),
            'bytes'   => $bytes + $written,
        ];

        return $stash;
    }

    /**
     * Starts the watch once the update has succeeded.
     *
     * @return array { id, deadline } for the caller to confirm or revert by.
     */
    public static function arm( array $stash, $previous_version, $new_version, $minutes ) {
        $minutes  = max( 1, min( self::MAX_MINUTES, (int) $minutes ) );
        $deadline = time() + $minutes * MINUTE_IN_SECONDS;

        Atarim_Update_Watchdog::add( $stash['id'], [
            'live'             => $stash['live'],
            'stash'            => $stash['stash'],
            'previous_version' => (string) $previous_version,
            'new_version'      => (string) $new_version,
            'deadline'         => $deadline,
            'database'         => isset( $stash['database'] ) ? $stash['database']['path'] : '',
        ] );

        $armed = [ 'id' => $stash['id'], 'deadline' => $deadline ];
        if ( isset( $stash['database'] ) ) {
            $armed['database'] = [
                'tables'  => $stash['database']['tables'],
                'options' => $stash['database']['options'],
                'bytes'   => $stash['database']['bytes'],
            ];
        }

        return $armed;
    }

    /**
     * Drops the copy when the update itself did not happen.
     */
    public static function discard( array $stash ) {
        Atarim_Update_Watchdog::remove_tree( $stash['stash'] );
        if ( isset( $stash['database'] ) ) {
            Atarim_Update_Watchdog::remove_tree( $stash['database']['path'] );
        }

        return null;
    }

    /**
     * Copies the bundled watchdog into mu-plugins when it is missing or older,
     * and loads it for this request.
     *
     * @return true|WP_Error
     */
    public static function install_watchdog() {
        $source = AVCF_PLUGIN_DIR . 'doit/mu-plugins/' . self::WATCHDOG;
        $target = WPMU_PLUGIN_DIR . '/' . self::WATCHDOG;

        if ( ! is_file( $target ) || md5_file( $target ) !== md5_file( $source ) ) {
            if ( ! is_dir( WPMU_PLUGIN_DIR ) ) {
                wp_mkdir_p( WPMU_PLUGIN_DIR );
            }
            $temp = $target . '.' . getmypid() . '.tmp';
            if ( ! @copy( $source, $temp ) || ! @rename( $temp, $target ) ) {
                @unlink( $temp );

                return new WP_Error( 'rollback_watchdog_failed', 'Could not install the update watchdog into mu-plugins, so the update cannot be rolled back.' );
            }
        }

        if ( ! class_exists( 'Atarim_Update_Watchdog' ) ) {
            require_once $target;
        }

        return true;
    }

    /**
     * True when the plugin file belongs to this plugin: Atarim's own updates keep
     * their own path (the API's self-update guard), since a reverted connector
     * could not be confirmed.
     */
    public static function is_own_plugin( $plugin_file ) {
        return dirname( $plugin_file ) === basename( rtrim( AVCF_PLUGIN_DIR, '/' ) );
    }

    /**
     * Writes a table's rows to a file, one JSON object per line (see
     * Atarim_Update_Watchdog::decode_row), counting towards DATABASE_BYTES.
     *
     * @return int|false Rows written, or false over the limit or on a write error.
     */
    private static function export_rows( $table, $file, &$bytes ) {
        global $wpdb;

        $handle = fopen( $file, 'w' );
        if ( $handle === false ) {
            return false;
        }

        $count = 0;
        for ( $offset = 0; ; $offset += self::EXPORT_ROWS ) {
            $rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$table}` LIMIT %d OFFSET %d", self::EXPORT_ROWS, $offset ), ARRAY_A );
            foreach ( (array) $rows as $row ) {
                $line = json_encode( [ 'r' => $row ] );
                if ( $line === false ) {
                    $line = json_encode( [ 'b' => array_map( static function ( $value ) {
                        return $value === null ? null : base64_encode( $value );
                    }, $row ) ] );
                }
                $bytes += strlen( $line ) + 1;
                if ( $bytes > self::DATABASE_BYTES || fwrite( $handle, $line . "\n" ) === false ) {
                    fclose( $handle );

                    return false;
                }
                $count++;
            }
            if ( count( (array) $rows ) < self::EXPORT_ROWS ) {
                break;
            }
        }
        fclose( $handle );

        return $count;
    }

    /**
     * @return array<int, array{option_name: string, option_value: string, autoload: string}>
     */
    private static function option_rows( array $names, array $prefixes ) {
        global $wpdb;

        if ( $names === [] && $prefixes === [] ) {
            return [];
        }

        $where = [];
        $args  = [];
        if ( $names !== [] ) {
            $where[] = 'option_name IN (' . implode( ',', array_fill( 0, count( $names ), '%s' ) ) . ')';
            $args    = $names;
        }
        foreach ( $prefixes as $prefix ) {
            $where[] = 'option_name LIKE %s';
            $args[]  = $wpdb->esc_like( $prefix ) . '%';
        }

        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value, autoload FROM {$wpdb->options} WHERE " . implode( ' OR ', $where ), $args ), ARRAY_A );

        return array_values( array_filter( (array) $rows, static function ( $row ) {
            return Atarim_Update_Watchdog::is_own_option( $row['option_name'] );
        } ) );
    }

    private static function protect( $dir ) {
        if ( ! is_dir( $dir ) ) {
            wp_mkdir_p( $dir );
        }
        if ( ! is_file( $dir . '/index.php' ) ) {
            @file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" );
        }
        if ( ! is_file( $dir . '/.htaccess' ) ) {
            @file_put_contents( $dir . '/.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n" );
        }
    }
}