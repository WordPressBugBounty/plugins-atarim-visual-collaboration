<?php
/**
 * Plugin Name: Atarim Update Watchdog
 * Description: Puts back the previous copy of a plugin or theme Atarim has just updated when the new one causes a fatal error, or when Atarim does not confirm the update before its deadline. Does nothing while no update is waiting.
 * Version: 1.1.0
 * Author: Atarim
 *
 * Installed by the Atarim plugin and independent of it: an update that breaks
 * the Atarim plugin (or the site) must still be put back. It decides from a state
 * file, never the database, and puts files back with plain PHP file operations.
 * When the update kept a copy of the plugin's own tables and options, putting it
 * back restores those too, through $wpdb.
 *
 * State lives in wp-content/atarim-rollback/:
 *   pending.json   Updates waiting for confirmation, keyed by id ("plugin/akismet").
 *   reverted.json  The last updates put back, with the reason, so Atarim can learn
 *                  what happened to an update it never confirmed.
 *   <type>-<name>  The previous copy of each pending update.
 *   <type>-<name>.database
 *                  The plugin's own tables and options from before the update, when
 *                  it kept them: manifest.json, options.json and <table>.jsonl.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

if ( ! class_exists( 'Atarim_Update_Watchdog' ) ) {

    final class Atarim_Update_Watchdog {

        const VERSION = '1.1.0';

        const LOG_SIZE = 50;

        const FATAL_TYPES = [ E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR ];

        const CORE_TABLES = [ 'options', 'posts', 'postmeta', 'users', 'usermeta', 'terms', 'term_taxonomy', 'term_relationships', 'termmeta', 'comments', 'commentmeta', 'links', 'blogs', 'blogmeta', 'site', 'sitemeta', 'signups', 'registration_log' ];

        const SITE_OPTIONS = [ 'siteurl', 'home', 'active_plugins', 'template', 'stylesheet', 'db_version', 'cron', 'rewrite_rules', 'admin_email', 'users_can_register', 'default_role', 'recently_activated', 'uninstall_plugins', 'auto_update_plugins', 'auto_update_themes' ];

        const INSERT_ROWS = 200;

        public static function dir() {
            return WP_CONTENT_DIR . '/atarim-rollback';
        }

        /**
         * Runs on every request before regular plugins load: puts back any update
         * past its deadline, then watches the rest of the request for a fatal error.
         */
        public static function boot() {
            if ( ! is_file( self::dir() . '/pending.json' ) ) {
                return;
            }

            foreach ( self::pending() as $id => $entry ) {
                if ( time() > (int) $entry['deadline'] ) {
                    self::revert( $id, 'deadline' );
                }
            }

            if ( self::pending() !== [] ) {
                register_shutdown_function( [ __CLASS__, 'on_shutdown' ] );
            }
        }

        public static function on_shutdown() {
            $error = error_get_last();

            if ( ! is_array( $error ) || ! in_array( $error['type'], self::FATAL_TYPES, true ) ) {
                return;
            }

            $file = str_replace( '\\', '/', (string) $error['file'] );

            foreach ( self::pending() as $id => $entry ) {
                $live = str_replace( '\\', '/', $entry['live'] );
                if ( $file === $live || strpos( $file, rtrim( $live, '/' ) . '/' ) === 0 ) {
                    self::revert( $id, 'fatal', (string) $error['message'] );
                }
            }
        }

        /**
         * @return array<string, array> Pending updates keyed by id.
         */
        public static function pending() {
            $pending = json_decode( (string) @file_get_contents( self::dir() . '/pending.json' ), true );

            return is_array( $pending ) ? $pending : [];
        }

        /**
         * @param string $id    "plugin/<folder>" or "theme/<stylesheet>".
         * @param array  $entry live, stash (absolute paths), previous_version, new_version, deadline (unix).
         */
        public static function add( $id, array $entry ) {
            return self::locked( function () use ( $id, $entry ) {
                $pending        = self::pending();
                $pending[ $id ] = $entry;
                self::write( 'pending.json', $pending );

                return true;
            } );
        }

        /**
         * Keeps the update: deletes the previous copy and stops watching.
         *
         * @return array The update's status afterwards.
         */
        public static function confirm( $id ) {
            $entry = self::locked( function () use ( $id ) {
                $pending = self::pending();
                if ( ! isset( $pending[ $id ] ) ) {
                    return null;
                }
                $entry = $pending[ $id ];
                unset( $pending[ $id ] );
                self::write( 'pending.json', $pending );

                return $entry;
            } );

            if ( $entry === null ) {
                return self::status( $id );
            }

            self::remove_tree( $entry['stash'] );
            if ( ! empty( $entry['database'] ) ) {
                self::remove_tree( $entry['database'] );
            }

            return [ 'status' => 'confirmed', 'id' => $id, 'version' => $entry['new_version'] ];
        }

        /**
         * Puts the previous copy back in place of the update. The plugin or theme
         * keeps its path, so its on/off state is unchanged. A kept copy of the
         * plugin's own tables and options replaces what the update left there;
         * the copy is kept when it could not all be put back.
         *
         * @return bool Whether an update was put back.
         */
        public static function revert( $id, $reason, $detail = '' ) {
            $trash = self::locked( function () use ( $id, $reason, $detail ) {
                $pending = self::pending();
                if ( ! isset( $pending[ $id ] ) || ! file_exists( $pending[ $id ]['stash'] ) ) {
                    return null;
                }
                $entry = $pending[ $id ];
                $trash = $entry['live'] . '.atarim-failed-' . time();

                if ( file_exists( $entry['live'] ) && ! @rename( $entry['live'], $trash ) ) {
                    return null;
                }
                if ( ! self::move( $entry['stash'], $entry['live'] ) ) {
                    @rename( $trash, $entry['live'] );

                    return null;
                }

                $database = empty( $entry['database'] ) ? '' : self::restore_database( $entry['database'] );
                if ( $database === 'restored' ) {
                    self::remove_tree( $entry['database'] );
                }

                unset( $pending[ $id ] );
                self::write( 'pending.json', $pending );
                self::log( [
                    'id'               => $id,
                    'reason'           => $reason,
                    'detail'           => substr( $detail, 0, 1000 ),
                    'previous_version' => $entry['previous_version'],
                    'new_version'      => $entry['new_version'],
                    'database'         => $database,
                    'at'               => time(),
                ] );

                return $trash;
            } );

            if ( $trash === null ) {
                return false;
            }

            self::remove_tree( $trash );
            if ( function_exists( 'opcache_reset' ) ) {
                @opcache_reset();
            }

            return true;
        }

        /**
         * @return array status: pending (with deadline), reverted (with reason), or unknown.
         */
        public static function status( $id ) {
            $pending = self::pending();
            if ( isset( $pending[ $id ] ) ) {
                return [ 'status' => 'pending', 'id' => $id, 'deadline' => (int) $pending[ $id ]['deadline'] ];
            }

            $log = json_decode( (string) @file_get_contents( self::dir() . '/reverted.json' ), true );
            foreach ( array_reverse( is_array( $log ) ? $log : [] ) as $revert ) {
                if ( $revert['id'] === $id ) {
                    return [ 'status' => 'reverted' ] + $revert;
                }
            }

            return [ 'status' => 'unknown', 'id' => $id ];
        }

        /**
         * True for a table the update may have its own copy of: one with the site's
         * prefix that WordPress itself does not use.
         */
        public static function is_own_table( $table ) {
            global $wpdb;

            if ( ! is_string( $table ) || ! preg_match( '/^[A-Za-z0-9_]+$/', $table ) || ! is_object( $wpdb ) || strpos( $table, $wpdb->base_prefix ) !== 0 ) {
                return false;
            }

            $name = preg_replace( '/^\d+_/', '', substr( $table, strlen( $wpdb->base_prefix ) ) );

            return $name !== '' && ! in_array( $name, self::CORE_TABLES, true );
        }

        /**
         * True for an option a plugin's data may include: not a transient, and not
         * one of the settings that decide which plugins and theme run or where the
         * site is.
         */
        public static function is_own_option( $name ) {
            global $wpdb;

            return is_string( $name )
                && $name !== ''
                && strpos( $name, '_transient' ) !== 0
                && strpos( $name, '_site_transient' ) !== 0
                && ! in_array( $name, self::SITE_OPTIONS, true )
                && ! ( is_object( $wpdb ) && $name === $wpdb->prefix . 'user_roles' );
        }

        /**
         * True for an option-name prefix specific enough to stand for one plugin's
         * options: at least three characters, not starting with an underscore.
         */
        public static function is_option_prefix( $prefix ) {
            return is_string( $prefix ) && preg_match( '/^[A-Za-z0-9][A-Za-z0-9_-]{2,}$/', $prefix ) === 1;
        }

        /**
         * Replaces the plugin's own tables and options with the copy taken before
         * the update: a table that did not exist then is dropped, an option that
         * did not exist then is deleted.
         *
         * @return string "restored", or what could not be put back.
         */
        private static function restore_database( $path ) {
            global $wpdb;

            $manifest = json_decode( (string) @file_get_contents( $path . '/manifest.json' ), true );
            if ( ! is_object( $wpdb ) || ! is_array( $manifest ) ) {
                return 'not restored: the copy of the plugin\'s data could not be read';
            }

            if ( function_exists( 'set_time_limit' ) ) {
                @set_time_limit( 0 );
            }
            $wpdb->query( 'SET FOREIGN_KEY_CHECKS = 0' );
            $failed = [];
            foreach ( (array) $manifest['tables'] as $table => $create ) {
                if ( self::is_own_table( $table ) && ! self::restore_table( $table, $create, $path . '/' . $table . '.jsonl' ) ) {
                    $failed[] = $table;
                }
            }
            if ( ! self::restore_options( $manifest, $path . '/options.json' ) ) {
                $failed[] = $wpdb->options;
            }
            $wpdb->query( 'SET FOREIGN_KEY_CHECKS = 1' );

            if ( function_exists( 'wp_cache_flush' ) ) {
                wp_cache_flush();
            }

            return $failed === [] ? 'restored' : 'not restored: ' . implode( ', ', $failed );
        }

        private static function restore_table( $table, $create, $rows ) {
            global $wpdb;

            if ( $wpdb->query( "DROP TABLE IF EXISTS `{$table}`" ) === false ) {
                return false;
            }
            if ( ! is_string( $create ) ) {
                return true;
            }
            if ( $wpdb->query( $create ) === false ) {
                return false;
            }

            $file = @fopen( $rows, 'r' );
            if ( $file === false ) {
                return ! file_exists( $rows );
            }

            $ok    = true;
            $batch = [];
            while ( ( $line = fgets( $file ) ) !== false ) {
                $row = self::decode_row( $line );
                if ( $row === null ) {
                    $ok = false;
                    continue;
                }
                $batch[] = $row;
                if ( count( $batch ) >= self::INSERT_ROWS ) {
                    $ok    = self::insert_rows( $table, $batch ) && $ok;
                    $batch = [];
                }
            }
            fclose( $file );

            return ( $batch === [] || self::insert_rows( $table, $batch ) ) && $ok;
        }

        private static function restore_options( array $manifest, $file ) {
            global $wpdb;

            $names    = array_values( array_filter( (array) $manifest['options'], [ __CLASS__, 'is_own_option' ] ) );
            $prefixes = array_values( array_filter( (array) $manifest['option_prefixes'], [ __CLASS__, 'is_option_prefix' ] ) );
            $current  = [];
            if ( $names !== [] ) {
                $current = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name IN (" . implode( ',', array_fill( 0, count( $names ), '%s' ) ) . ')', $names ) );
            }
            foreach ( $prefixes as $prefix ) {
                $current = array_merge( $current, $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $prefix ) . '%' ) ) );
            }

            $ok = true;
            foreach ( array_unique( array_filter( $current, [ __CLASS__, 'is_own_option' ] ) ) as $name ) {
                $ok = $wpdb->delete( $wpdb->options, [ 'option_name' => $name ] ) !== false && $ok;
            }

            $rows = json_decode( (string) @file_get_contents( $file ), true );
            foreach ( is_array( $rows ) ? $rows : [] as $row ) {
                if ( self::is_own_option( $row['option_name'] ?? null ) ) {
                    $ok = $wpdb->replace( $wpdb->options, [ 'option_name' => $row['option_name'], 'option_value' => $row['option_value'], 'autoload' => $row['autoload'] ] ) !== false && $ok;
                }
            }

            return $ok;
        }

        private static function insert_rows( $table, array $rows ) {
            global $wpdb;

            $columns = '`' . implode( '`,`', array_map( static function ( $column ) {
                return str_replace( '`', '', $column );
            }, array_keys( $rows[0] ) ) ) . '`';
            $values  = array_map( static function ( $row ) use ( $wpdb ) {
                return '(' . implode( ',', array_map( static function ( $value ) use ( $wpdb ) {
                    return $value === null ? 'NULL' : "'" . $wpdb->_real_escape( (string) $value ) . "'";
                }, array_values( $row ) ) ) . ')';
            }, $rows );

            return $wpdb->query( "INSERT INTO `{$table}` ({$columns}) VALUES " . implode( ',', $values ) ) !== false;
        }

        /**
         * One exported row: {"r": row}, or {"b": row} with each value base64
         * encoded when the row was not valid UTF-8.
         */
        private static function decode_row( $line ) {
            $line = json_decode( $line, true );
            if ( isset( $line['r'] ) && is_array( $line['r'] ) ) {
                return $line['r'];
            }
            if ( isset( $line['b'] ) && is_array( $line['b'] ) ) {
                return array_map( static function ( $value ) {
                    return $value === null ? null : base64_decode( $value );
                }, $line['b'] );
            }

            return null;
        }

        private static function log( array $revert ) {
            $log   = json_decode( (string) @file_get_contents( self::dir() . '/reverted.json' ), true );
            $log   = is_array( $log ) ? $log : [];
            $log[] = $revert;
            self::write( 'reverted.json', array_slice( $log, -self::LOG_SIZE ) );
        }

        private static function write( $name, array $data ) {
            $path = self::dir() . '/' . $name;
            if ( $name === 'pending.json' && $data === [] ) {
                @unlink( $path );

                return;
            }
            $temp = $path . '.' . getmypid() . '.tmp';
            file_put_contents( $temp, json_encode( $data ) );
            rename( $temp, $path );
        }

        private static function locked( callable $callback ) {
            if ( ! is_dir( self::dir() ) ) {
                @mkdir( self::dir(), 0755, true );
            }
            $lock = fopen( self::dir() . '/.lock', 'c' );
            if ( $lock === false ) {
                return $callback();
            }
            flock( $lock, LOCK_EX );
            try {
                return $callback();
            } finally {
                flock( $lock, LOCK_UN );
                fclose( $lock );
            }
        }

        private static function move( $from, $to ) {
            if ( @rename( $from, $to ) ) {
                return true;
            }
            if ( ! self::copy_tree( $from, $to ) ) {
                return false;
            }
            self::remove_tree( $from );

            return true;
        }

        public static function copy_tree( $from, $to ) {
            if ( is_file( $from ) ) {
                return @copy( $from, $to );
            }
            if ( ! is_dir( $to ) && ! @mkdir( $to, 0755, true ) ) {
                return false;
            }
            foreach ( scandir( $from ) as $item ) {
                if ( $item === '.' || $item === '..' ) {
                    continue;
                }
                $source = $from . '/' . $item;
                if ( is_link( $source ) ) {
                    continue;
                }
                if ( ! self::copy_tree( $source, $to . '/' . $item ) ) {
                    return false;
                }
            }

            return true;
        }

        public static function remove_tree( $path ) {
            if ( is_link( $path ) || is_file( $path ) ) {
                @unlink( $path );

                return;
            }
            if ( ! is_dir( $path ) ) {
                return;
            }
            foreach ( scandir( $path ) as $item ) {
                if ( $item !== '.' && $item !== '..' ) {
                    self::remove_tree( $path . '/' . $item );
                }
            }
            @rmdir( $path );
        }
    }

    Atarim_Update_Watchdog::boot();
}
