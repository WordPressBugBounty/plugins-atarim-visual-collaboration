<?php
/**
 * Read-only floor abilities: filesystem read + read-only SQL.
 *
 * These grant an agent READ access to the WordPress install's files and
 * database. They are powerful (information disclosure risk), so:
 *   - Plugin-side they are guarded by manage_options, the secret protections
 *     below, ABSPATH containment and size/row caps. Opt-in / consent for
 *     invoking them is handled on the AGENT side (the MCP client prompts the
 *     operator), so they are not additionally blocklisted plugin-side.
 *   - Secrets are protected: the FS tool refuses wp-config.php / .env / key
 *     material; the SQL tool redacts credential columns (user_pass, etc.).
 *   - Reads are contained to ABSPATH (no traversal) and size-capped.
 *   - SQL is restricted to a single read-only statement.
 *
 * @package Atarim
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class AVCF_Abilities_ReadOnly {

    /** Max bytes read-file will return inline. Larger files return metadata only. */
    const MAX_READ_BYTES = 1048576; // 1 MB

    /** Max rows run-select-query will return. */
    const MAX_ROWS = 500;

    public function register() {
        if ( ! function_exists( 'wp_register_ability' ) ) {
            return;
        }
        $this->register_read_file();
        $this->register_list_files();
        $this->register_run_select_query();
        $this->register_read_error_log();
        $this->register_read_redirects();
    }

    /* --------------------------------------------------------------------- */
    /* Abilities                                                             */
    /* --------------------------------------------------------------------- */

    private function register_read_file() {
        $self = $this;
        wp_register_ability( 'atarim/read-file', [
            'label'        => 'Read File (read-only floor)',
            'description'  => 'Read a single file from the WordPress installation for inspection. Paths are relative to the WordPress root (ABSPATH) and are realpath-contained — no traversal outside the install. Secret files (wp-config.php, .env, *.key/*.pem and similar credential material) are refused. Text is returned inline (UTF-8); binary is returned base64-encoded with is_binary=true. Files larger than 1 MB return metadata only (size + a note), not content. Read-only.',
            'category'     => 'atarim',
            'input_schema' => [
                'type'       => 'object',
                'properties' => [
                    'path' => [ 'type' => 'string', 'description' => 'File path relative to the WordPress root, e.g. "wp-content/themes/foo/style.css".' ],
                ],
                'required'             => [ 'path' ],
                'additionalProperties' => false,
            ],
            'output_schema' => [
                'type'       => 'object',
                'properties' => [
                    'success'        => [ 'type' => 'boolean' ],
                    'path'           => [ 'type' => 'string' ],
                    'bytes'          => [ 'type' => 'integer' ],
                    'is_binary'      => [ 'type' => 'boolean' ],
                    'truncated'      => [ 'type' => 'boolean' ],
                    'sha1'           => [ 'type' => 'string' ],
                    'content'        => [ 'type' => 'string' ],
                    'content_base64' => [ 'type' => 'string' ],
                    'message'        => [ 'type' => 'string' ],
                ],
                'required' => [ 'success', 'message' ],
            ],
            'execute_callback' => function( $input = [] ) use ( $self ) {
                $rel = isset( $input['path'] ) ? (string) $input['path'] : '';
                $loc = $self->resolve_within_abspath( $rel );
                if ( isset( $loc['error'] ) ) {
                    return [ 'success' => false, 'message' => $loc['error'] ];
                }
                $abs = $loc['abs'];
                if ( is_dir( $abs ) ) {
                    return [ 'success' => false, 'path' => $loc['rel'], 'message' => 'That path is a directory. Use list-files to list its contents.' ];
                }
                if ( $self->is_secret_file( $abs ) ) {
                    return [ 'success' => false, 'path' => $loc['rel'], 'message' => 'Refused: this file may contain credentials or secrets and is not readable through this tool.' ];
                }
                $size = @filesize( $abs );
                if ( false === $size ) {
                    return [ 'success' => false, 'path' => $loc['rel'], 'message' => 'Could not stat the file.' ];
                }
                if ( $size > $self::MAX_READ_BYTES ) {
                    return [
                        'success'   => true,
                        'path'      => $loc['rel'],
                        'bytes'     => (int) $size,
                        'truncated' => true,
                        'message'   => sprintf( 'File is %d bytes, larger than the %d-byte inline limit; content not returned. Read a smaller file or a specific part another way.', (int) $size, $self::MAX_READ_BYTES ),
                    ];
                }
                $content = @file_get_contents( $abs );
                if ( false === $content ) {
                    return [ 'success' => false, 'path' => $loc['rel'], 'message' => 'Could not read the file (permissions?).' ];
                }
                $is_binary = ( strpos( $content, "\0" ) !== false ) || ! mb_check_encoding( $content, 'UTF-8' );
                $out = [
                    'success'   => true,
                    'path'      => $loc['rel'],
                    'bytes'     => strlen( $content ),
                    'is_binary' => $is_binary,
                    'truncated' => false,
                    'sha1'      => sha1( $content ),
                ];
                if ( $is_binary ) {
                    $out['content_base64'] = base64_encode( $content );
                    $out['message']        = 'Binary file returned base64-encoded.';
                } else {
                    $out['content'] = $content;
                    $out['message'] = sprintf( 'Read %d bytes from "%s".', strlen( $content ), $loc['rel'] );
                }
                return $out;
            },
            'permission_callback' => function() { return current_user_can( 'manage_options' ); },
            'meta' => $self->ro_meta(),
        ] );
    }

    private function register_list_files() {
        $self = $this;
        wp_register_ability( 'atarim/list-files', [
            'label'        => 'List Files (read-only floor)',
            'description'  => 'List the immediate contents of a directory within the WordPress installation. Path is relative to the WordPress root (ABSPATH), realpath-contained (no traversal), and defaults to the root. Each entry reports name, type (file|dir), size, and is_secret (true for files read-file will refuse, e.g. wp-config.php). Non-recursive — drill down one directory at a time. Read-only.',
            'category'     => 'atarim',
            'input_schema' => [
                'type'       => 'object',
                'properties' => [
                    'path' => [ 'type' => 'string', 'description' => 'Directory relative to the WordPress root. Omit for the root.' ],
                ],
                'additionalProperties' => false,
            ],
            'output_schema' => [
                'type'       => 'object',
                'properties' => [
                    'success' => [ 'type' => 'boolean' ],
                    'path'    => [ 'type' => 'string' ],
                    'entries' => [ 'type' => 'array' ],
                    'message' => [ 'type' => 'string' ],
                ],
                'required' => [ 'success', 'message' ],
            ],
            'execute_callback' => function( $input = [] ) use ( $self ) {
                $rel = isset( $input['path'] ) ? (string) $input['path'] : '';
                $loc = $self->resolve_within_abspath( $rel === '' ? '.' : $rel );
                if ( isset( $loc['error'] ) ) {
                    return [ 'success' => false, 'message' => $loc['error'] ];
                }
                $abs = $loc['abs'];
                if ( ! is_dir( $abs ) ) {
                    return [ 'success' => false, 'path' => $loc['rel'], 'message' => 'That path is not a directory. Use read-file for files.' ];
                }
                $items = @scandir( $abs );
                if ( false === $items ) {
                    return [ 'success' => false, 'path' => $loc['rel'], 'message' => 'Could not read the directory.' ];
                }
                $entries = [];
                foreach ( $items as $name ) {
                    if ( '.' === $name || '..' === $name ) {
                        continue;
                    }
                    $child = $abs . '/' . $name;
                    $is_dir = is_dir( $child );
                    $entries[] = [
                        'name'      => $name,
                        'type'      => $is_dir ? 'dir' : 'file',
                        'size'      => $is_dir ? null : (int) @filesize( $child ),
                        'is_secret' => $is_dir ? false : $self->is_secret_file( $child ),
                    ];
                }
                return [
                    'success' => true,
                    'path'    => $loc['rel'],
                    'entries' => $entries,
                    'message' => sprintf( '%d entr%s in "%s".', count( $entries ), ( 1 === count( $entries ) ? 'y' : 'ies' ), $loc['rel'] ),
                ];
            },
            'permission_callback' => function() { return current_user_can( 'manage_options' ); },
            'meta' => $self->ro_meta(),
        ] );
    }

    private function register_run_select_query() {
        $self = $this;
        wp_register_ability( 'atarim/run-select-query', [
            'label'        => 'Run Read-only SQL Query (read-only floor)',
            'description'  => 'Run a SINGLE read-only SQL statement against the WordPress database and return the rows. Only one statement is allowed and it must begin with SELECT, SHOW, DESCRIBE, EXPLAIN or WITH; stacked statements, INTO OUTFILE/DUMPFILE and LOAD_FILE are rejected. Queries that reference credential columns (user_pass, user_activation_key), auth meta (session_tokens, application passwords) or the Atarim connection secret are REFUSED outright (aliases, functions and subqueries cannot bypass this); result-level redaction is kept as a backstop. This is validation-based defence-in-depth, not a hard database guarantee. At most 500 rows are returned (truncated=true if more). NOTE: read-only is enforced by statement validation, which is defense-in-depth, not a hard database guarantee.',
            'category'     => 'atarim',
            'input_schema' => [
                'type'       => 'object',
                'properties' => [
                    'query' => [ 'type' => 'string', 'description' => 'A single read-only SQL statement (SELECT/SHOW/DESCRIBE/EXPLAIN/WITH). Use the site table prefix as-is (e.g. wp_posts).' ],
                ],
                'required'             => [ 'query' ],
                'additionalProperties' => false,
            ],
            'output_schema' => [
                'type'       => 'object',
                'properties' => [
                    'success'   => [ 'type' => 'boolean' ],
                    'columns'   => [ 'type' => 'array' ],
                    'rows'      => [ 'type' => 'array' ],
                    'row_count' => [ 'type' => 'integer' ],
                    'truncated' => [ 'type' => 'boolean' ],
                    'message'   => [ 'type' => 'string' ],
                ],
                'required' => [ 'success', 'message' ],
            ],
            'execute_callback' => function( $input = [] ) use ( $self ) {
                global $wpdb;
                $query = isset( $input['query'] ) ? trim( (string) $input['query'] ) : '';
                $guard = $self->validate_select( $query );
                if ( isset( $guard['error'] ) ) {
                    return [ 'success' => false, 'message' => $guard['error'] ];
                }
                $sql = $guard['sql'];

                $rows = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
                if ( $wpdb->last_error ) {
                    return [ 'success' => false, 'message' => 'SQL error: ' . $wpdb->last_error ];
                }
                if ( ! is_array( $rows ) ) {
                    $rows = [];
                }
                $truncated = false;
                if ( count( $rows ) > $self::MAX_ROWS ) {
                    $rows      = array_slice( $rows, 0, $self::MAX_ROWS );
                    $truncated = true;
                }
                $rows    = $self->redact_rows( $rows );
                $columns = ! empty( $rows ) ? array_keys( $rows[0] ) : [];

                return [
                    'success'   => true,
                    'columns'   => $columns,
                    'rows'      => $rows,
                    'row_count' => count( $rows ),
                    'truncated' => $truncated,
                    'message'   => sprintf( '%d row(s) returned%s.', count( $rows ), $truncated ? sprintf( ' (capped at %d)', $self::MAX_ROWS ) : '' ),
                ];
            },
            'permission_callback' => function() { return current_user_can( 'manage_options' ); },
            'meta' => $self->ro_meta(),
        ] );
    }

    /* --------------------------------------------------------------------- */
    /* Helpers                                                               */
    /** Most bytes read from the end of an error log. */
    const MAX_LOG_TAIL_BYTES = 262144; // 256 KB

    /** Most log lines returned. */
    const MAX_LOG_LINES = 500;

    private function register_read_error_log() {
        $self = $this;
        wp_register_ability( 'atarim/read-error-log', [
            'label'        => 'Read Error Log',
            'description'  => 'Find the site\'s PHP error log and return its newest lines. Says whether WordPress debug logging is on (WP_DEBUG, WP_DEBUG_LOG), where the log is (WP_DEBUG_LOG path, wp-content/debug.log, or PHP\'s error_log setting), its size and when it last changed. Pass `lines` for how many of the newest lines to return (default 100, at most 500) and `contains` to keep only lines with that text, e.g. "Fatal" or a plugin folder name. Reads only the end of a large log. Read-only; it never turns logging on.',
            'category'     => 'atarim',
            'input_schema' => [
                'type'       => 'object',
                'properties' => [
                    'lines'    => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_LOG_LINES, 'default' => 100 ],
                    'contains' => [ 'type' => 'string', 'description' => 'Keep only lines containing this text (case-insensitive).' ],
                ],
                'additionalProperties' => false,
            ],
            'output_schema' => [
                'type'       => 'object',
                'properties' => [
                    'success'       => [ 'type' => 'boolean' ],
                    'wp_debug'      => [ 'type' => 'boolean' ],
                    'wp_debug_log'  => [ 'type' => 'boolean' ],
                    'path'          => [ 'type' => 'string' ],
                    'candidates'    => [ 'type' => 'array', 'items' => [ 'type' => 'string' ] ],
                    'bytes'         => [ 'type' => 'integer' ],
                    'modified'      => [ 'type' => 'string' ],
                    'lines'         => [ 'type' => 'array', 'items' => [ 'type' => 'string' ] ],
                    'partial'       => [ 'type' => 'boolean' ],
                    'message'       => [ 'type' => 'string' ],
                ],
                'required' => [ 'success', 'message' ],
            ],
            'execute_callback' => function( $input = [] ) use ( $self ) {
                return $self->read_error_log(
                    isset( $input['lines'] ) ? (int) $input['lines'] : 100,
                    isset( $input['contains'] ) ? (string) $input['contains'] : ''
                );
            },
            'permission_callback' => function() { return current_user_can( 'manage_options' ); },
            'meta' => $self->ro_meta(),
        ] );
    }

    /**
     * Where an error log can be: the path WP_DEBUG_LOG names, wp-content/debug.log,
     * then PHP's own error_log setting. The first readable file wins.
     */
    public function error_log_candidates() {
        $paths = [];
        if ( defined( 'WP_DEBUG_LOG' ) && is_string( WP_DEBUG_LOG ) && WP_DEBUG_LOG !== '' ) {
            $paths[] = WP_DEBUG_LOG;
        }
        $paths[] = WP_CONTENT_DIR . '/debug.log';
        $ini = ini_get( 'error_log' );
        if ( is_string( $ini ) && $ini !== '' && $ini !== 'syslog' ) {
            $paths[] = $ini;
        }
        return array_values( array_unique( $paths ) );
    }

    public function read_error_log( $lines, $contains ) {
        $lines      = max( 1, min( self::MAX_LOG_LINES, (int) $lines ) );
        $candidates = $this->error_log_candidates();
        $status     = [
            'wp_debug'     => defined( 'WP_DEBUG' ) && WP_DEBUG,
            'wp_debug_log' => defined( 'WP_DEBUG_LOG' ) && (bool) WP_DEBUG_LOG,
            'candidates'   => $candidates,
        ];

        $path = null;
        foreach ( $candidates as $candidate ) {
            if ( is_file( $candidate ) && is_readable( $candidate ) ) {
                $path = $candidate;
                break;
            }
        }

        if ( null === $path ) {
            return $status + [
                'success' => true,
                'lines'   => [],
                'message' => $status['wp_debug_log']
                    ? 'Debug logging is on but no log file exists yet: nothing has been logged, or the server writes it elsewhere.'
                    : 'No readable error log was found and WP_DEBUG_LOG is off. Logging has to be switched on in wp-config.php before errors are kept.',
            ];
        }

        $bytes  = (int) filesize( $path );
        $handle = fopen( $path, 'rb' );
        if ( false === $handle ) {
            return $status + [ 'success' => false, 'path' => $path, 'message' => 'The error log exists but could not be opened.' ];
        }
        $start = max( 0, $bytes - self::MAX_LOG_TAIL_BYTES );
        fseek( $handle, $start );
        $tail = (string) stream_get_contents( $handle );
        fclose( $handle );

        $rows = preg_split( '/\r\n|\n|\r/', $tail );
        if ( $start > 0 ) {
            array_shift( $rows );
        }
        $rows = array_values( array_filter( $rows, function( $row ) use ( $contains ) {
            return trim( $row ) !== '' && ( $contains === '' || stripos( $row, $contains ) !== false );
        } ) );
        $rows = array_slice( $rows, -$lines );

        return $status + [
            'success'  => true,
            'path'     => $path,
            'bytes'    => $bytes,
            'modified' => gmdate( 'c', (int) filemtime( $path ) ),
            'lines'    => array_map( function( $row ) { return mb_substr( $row, 0, 2000 ); }, $rows ),
            'partial'  => $start > 0,
            'message'  => sprintf( 'Returned the newest %d line(s)%s from %s.', count( $rows ), $contains === '' ? '' : ' containing "' . $contains . '"', $path ),
        ];
    }

    /** Most redirect rules returned. */
    const MAX_REDIRECTS = 500;

    private function register_read_redirects() {
        $self = $this;
        wp_register_ability( 'atarim/read-redirects', [
            'label'        => 'Read Redirects',
            'description'  => 'List the site\'s redirect rules in one place: Redirect, RedirectMatch and RewriteRule [R] lines in .htaccess, and the rules of the Redirection, Rank Math, Yoast SEO Premium and Simple 301 Redirects plugins. Each rule gives its source, from, to, status code and whether `from` is a regex. Pass `contains` to keep only rules whose from or to includes that text, e.g. a path being traced. Rules set in nginx, at the host or at a CDN (Cloudflare page rules) are not visible here, and `server` names the web server: on nginx, .htaccess rules do not run. Read-only.',
            'category'     => 'atarim',
            'input_schema' => [
                'type'       => 'object',
                'properties' => [
                    'contains' => [ 'type' => 'string', 'description' => 'Keep only rules whose from or to contains this text (case-insensitive).' ],
                ],
                'additionalProperties' => false,
            ],
            'output_schema' => [
                'type'       => 'object',
                'properties' => [
                    'success' => [ 'type' => 'boolean' ],
                    'server'  => [ 'type' => 'string' ],
                    'sources' => [ 'type' => 'object' ],
                    'rules'   => [ 'type' => 'array', 'items' => [ 'type' => 'object' ] ],
                    'partial' => [ 'type' => 'boolean' ],
                    'message' => [ 'type' => 'string' ],
                ],
                'required' => [ 'success', 'message' ],
            ],
            'execute_callback' => function( $input = [] ) use ( $self ) {
                return $self->read_redirects( isset( $input['contains'] ) ? (string) $input['contains'] : '' );
            },
            'permission_callback' => function() { return current_user_can( 'manage_options' ); },
            'meta' => $self->ro_meta(),
        ] );
    }

    public function read_redirects( $contains ) {
        $found = [
            'htaccess'    => $this->htaccess_redirects(),
            'redirection' => $this->redirection_plugin_redirects(),
            'rank_math'   => $this->rank_math_redirects(),
            'yoast'       => $this->yoast_redirects(),
            'simple_301'  => $this->simple_301_redirects(),
        ];

        $sources = [];
        $rules   = [];
        foreach ( $found as $source => $list ) {
            if ( null === $list ) {
                continue;
            }
            $sources[ $source ] = count( $list );
            foreach ( $list as $rule ) {
                if ( $contains === '' || stripos( $rule['from'] . ' ' . $rule['to'], $contains ) !== false ) {
                    $rules[] = [ 'source' => $source ] + $rule;
                }
            }
        }

        $server = isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : '';

        return [
            'success' => true,
            'server'  => $server,
            'sources' => (object) $sources,
            'rules'   => array_slice( $rules, 0, self::MAX_REDIRECTS ),
            'partial' => count( $rules ) > self::MAX_REDIRECTS,
            'message' => sprintf(
                'Found %d rule(s)%s across %s. Rules in nginx, the host or a CDN are not visible here.',
                count( $rules ),
                $contains === '' ? '' : ' matching "' . $contains . '"',
                $sources === [] ? 'no redirect source' : implode( ', ', array_keys( $sources ) )
            ),
        ];
    }

    /** Redirect lines in the .htaccess file at the site root, or null when there is none. */
    private function htaccess_redirects() {
        $path = ABSPATH . '.htaccess';
        if ( ! is_file( $path ) || ! is_readable( $path ) ) {
            return null;
        }
        $rules = [];
        foreach ( preg_split( '/\r\n|\n|\r/', (string) file_get_contents( $path ) ) as $line ) {
            $rule = $this->htaccess_rule( trim( $line ) );
            if ( null !== $rule ) {
                $rules[] = $rule;
            }
        }
        return $rules;
    }

    private function htaccess_rule( $line ) {
        if ( preg_match( '/^Redirect(Match)?\s+(?:(\d{3}|permanent|temp|seeother|gone)\s+)?(\S+)(?:\s+(\S+))?/i', $line, $m ) ) {
            $codes = [ 'permanent' => 301, 'temp' => 302, 'seeother' => 303, 'gone' => 410 ];
            $code  = isset( $m[2] ) && $m[2] !== '' ? ( $codes[ strtolower( $m[2] ) ] ?? (int) $m[2] ) : 302;
            return [ 'from' => $m[3], 'to' => $m[4] ?? '', 'status' => $code, 'regex' => ! empty( $m[1] ) ];
        }
        if ( preg_match( '/^RewriteRule\s+(\S+)\s+(\S+)\s+\[([^\]]*\bR(?:=(\d{3}))?\b[^\]]*)\]/i', $line, $m ) ) {
            return [ 'from' => $m[1], 'to' => $m[2], 'status' => isset( $m[4] ) && $m[4] !== '' ? (int) $m[4] : 302, 'regex' => true ];
        }
        return null;
    }

    /** Enabled rules of the Redirection plugin, or null when it is not installed. */
    private function redirection_plugin_redirects() {
        global $wpdb;
        $table = $wpdb->prefix . 'redirection_items';
        if ( ! $this->table_exists( $table ) ) {
            return null;
        }
        $rows = $wpdb->get_results( "SELECT url, action_data, action_code, regex FROM `{$table}` WHERE status = 'enabled' ORDER BY position LIMIT " . self::MAX_REDIRECTS, ARRAY_A ); // phpcs:ignore
        return array_map( function( $row ) {
            $target = maybe_unserialize( $row['action_data'] );
            return [
                'from'   => (string) $row['url'],
                'to'     => is_array( $target ) ? (string) ( $target['url'] ?? $target['url_from'] ?? '' ) : (string) $target,
                'status' => (int) $row['action_code'],
                'regex'  => (bool) $row['regex'],
            ];
        }, (array) $rows );
    }

    /** Active Rank Math redirections, or null when Rank Math's redirect module has no table. */
    private function rank_math_redirects() {
        global $wpdb;
        $table = $wpdb->prefix . 'rank_math_redirections';
        if ( ! $this->table_exists( $table ) ) {
            return null;
        }
        $rows  = $wpdb->get_results( "SELECT sources, url_to, header_code FROM `{$table}` WHERE status = 'active' LIMIT " . self::MAX_REDIRECTS, ARRAY_A ); // phpcs:ignore
        $rules = [];
        foreach ( (array) $rows as $row ) {
            foreach ( (array) maybe_unserialize( $row['sources'] ) as $source ) {
                $rules[] = [
                    'from'   => (string) ( $source['pattern'] ?? '' ),
                    'to'     => (string) $row['url_to'],
                    'status' => (int) $row['header_code'],
                    'regex'  => ( $source['comparison'] ?? '' ) === 'regex',
                ];
            }
        }
        return $rules;
    }

    /** Yoast SEO Premium redirects, or null when there are none stored. */
    private function yoast_redirects() {
        $stored = get_option( 'wpseo-premium-redirects-base', null );
        if ( ! is_array( $stored ) ) {
            return null;
        }
        return array_values( array_map( function( $row ) {
            return [
                'from'   => (string) ( $row['origin'] ?? '' ),
                'to'     => (string) ( $row['url'] ?? '' ),
                'status' => (int) ( $row['type'] ?? 301 ),
                'regex'  => ( $row['format'] ?? '' ) === 'regex',
            ];
        }, $stored ) );
    }

    /** Simple 301 Redirects rules, or null when the plugin has stored none. */
    private function simple_301_redirects() {
        $stored = get_option( '301_redirects', null );
        if ( ! is_array( $stored ) ) {
            return null;
        }
        $rules = [];
        foreach ( $stored as $from => $to ) {
            $rules[] = [ 'from' => (string) $from, 'to' => (string) $to, 'status' => 301, 'regex' => strpos( (string) $from, '*' ) !== false ];
        }
        return $rules;
    }

    private function table_exists( $table ) {
        global $wpdb;
        return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table;
    }

    /* --------------------------------------------------------------------- */

    /** Read-only ability meta. */
    public function ro_meta() {
        return [
            'mcp'         => [ 'public' => true, 'type' => 'tool' ],
            'annotations' => [ 'readonly' => true, 'destructive' => false, 'idempotent' => true ],
        ];
    }

    /**
     * Resolve an ABSPATH-relative path to a real, contained absolute path.
     * Returns [ 'abs' => ..., 'rel' => ... ] or [ 'error' => ... ].
     */
    public function resolve_within_abspath( $rel ) {
        $root = realpath( ABSPATH );
        if ( false === $root ) {
            return [ 'error' => 'Could not resolve the WordPress root.' ];
        }
        $root = rtrim( str_replace( '\\', '/', $root ), '/' );
        $rel  = ltrim( str_replace( '\\', '/', (string) $rel ), '/' );
        $rel  = preg_replace( '#/+#', '/', $rel );

        $candidate = ( '' === $rel || '.' === $rel ) ? $root : $root . '/' . $rel;
        $real      = realpath( $candidate );
        if ( false === $real ) {
            return [ 'error' => 'Path not found within the WordPress installation.' ];
        }
        $real = str_replace( '\\', '/', $real );
        if ( $real !== $root && strpos( $real, $root . '/' ) !== 0 ) {
            return [ 'error' => 'Refused: path resolves outside the WordPress installation.' ];
        }
        $rel_out = ( $real === $root ) ? '.' : ltrim( substr( $real, strlen( $root ) ), '/' );
        return [ 'abs' => $real, 'rel' => $rel_out ];
    }

    /** Whether a file is credential/secret material that must not be read. */
    public function is_secret_file( $abs ) {
        $base = strtolower( basename( $abs ) );
        $ext  = strtolower( pathinfo( $abs, PATHINFO_EXTENSION ) );

        $secret_names = [
            'wp-config.php', 'wp-config-local.php', 'wp-config-sample.php',
            '.htpasswd', 'auth.json', '.netrc', 'id_rsa', 'id_dsa', 'id_ecdsa', 'id_ed25519',
        ];
        if ( in_array( $base, $secret_names, true ) ) {
            return true;
        }
        if ( in_array( $ext, [ 'key', 'pem', 'p12', 'pfx', 'crt', 'cer', 'ppk', 'keystore', 'jks' ], true ) ) {
            return true;
        }
        // .env and its variants (.env.local, .env.production, etc.)
        if ( 0 === strpos( $base, '.env' ) ) {
            return true;
        }
        return false;
    }

    /**
     * Validate a single read-only statement. Returns [ 'sql' => ... ] or
     * [ 'error' => ... ]. A single statement beginning with a read verb cannot
     * mutate data; we additionally reject stacked statements and file access.
     */
    public function validate_select( $query ) {
        $query = trim( (string) $query );
        if ( '' === $query ) {
            return [ 'error' => 'query is required.' ];
        }
        // Strip a single trailing semicolon; anything after one is a stacked statement.
        $query = rtrim( $query );
        if ( ';' === substr( $query, -1 ) ) {
            $query = rtrim( substr( $query, 0, -1 ) );
        }
        if ( preg_match( '/;\s*\S/', $query ) ) {
            return [ 'error' => 'Only a single statement is allowed (stacked statements are rejected).' ];
        }
        if ( ! preg_match( '/^\s*(SELECT|SHOW|DESCRIBE|DESC|EXPLAIN|WITH)\b/i', $query ) ) {
            return [ 'error' => 'Only read-only statements are allowed: begin with SELECT, SHOW, DESCRIBE, EXPLAIN or WITH.' ];
        }
        if ( preg_match( '/\bINTO\s+(OUTFILE|DUMPFILE)\b/i', $query ) || preg_match( '/\bLOAD_FILE\s*\(/i', $query ) ) {
            return [ 'error' => 'File access via SQL (INTO OUTFILE/DUMPFILE, LOAD_FILE) is not allowed.' ];
        }

        // Reject the whole query if it references secret columns or keys ANYWHERE
        // (column, alias, function arg, subquery, CASE, WHERE). Output redaction
        // alone was bypassable by aliasing/wrapping the column (SELECT user_pass AS
        // t1, CONCAT(user_pass), a subquery, CASE ...), so the robust guard is to
        // refuse reading them at all - every bypass must still name the secret in
        // the SQL text. This is validation-based defence-in-depth, not a database
        // guarantee (a determined query could still obfuscate a column name);
        // a DB user without SELECT on these would be the only hard guarantee.
        $secret_refs = $this->avcf_secret_sql_refs();
        foreach ( $secret_refs as $ref ) {
            if ( preg_match( '/\b' . preg_quote( $ref, '/' ) . '\b/i', $query ) ) {
                return [ 'error' => sprintf( 'Refused: the query references a protected value (%s). Credential columns, auth meta and the Atarim connection secret cannot be read through this tool.', $ref ) ];
            }
        }

        // Generic pattern guard: refuse references to names that look like secrets
        // (third-party passwords, API keys, tokens), which cannot be enumerated by
        // name. Over-blocks some innocent names containing these words - acceptable
        // for a credential-reading tool - and is not exhaustive (a secret stored
        // under an innocuous name will not match). Filterable off if too strict.
        $secret_pattern = apply_filters(
            'avcf_sql_secret_pattern',
            '/\b[a-z0-9_]*(password|passwd|secret|api[_-]?key|apikey|private[_-]?key|client[_-]?secret|access[_-]?token|auth[_-]?token)[a-z0-9_]*\b/i'
        );
        if ( $secret_pattern && preg_match( $secret_pattern, $query, $hit ) ) {
            return [ 'error' => sprintf( 'Refused: the query references a value that looks like a credential (%s). Passwords, API keys, tokens and similar secrets cannot be read through this tool.', $hit[0] ) ];
        }

        return [ 'sql' => $query ];
    }

    /**
     * Names that must never be readable through the SQL tool - credential columns,
     * auth meta keys, and Atarim's own connection secret / sensitive settings.
     * A query referencing any of these (by column, alias, function, subquery, etc.)
     * is refused outright by validate_select. Filterable so a site can extend it.
     */
    protected function avcf_secret_sql_refs() {
        $refs = [
            // User credentials.
            'user_pass',
            'user_activation_key',
            'session_tokens',
            '_application_passwords',
            // Atarim connection secret.
            'avc_atarim_secret_token',
            // WordPress secret keys / salts (forge cookies & nonces).
            'auth_key',
            'auth_salt',
            'logged_in_key',
            'logged_in_salt',
            'nonce_key',
            'nonce_salt',
            // Core mail password, stored in plaintext in options.
            'mailserver_pass',
        ];
        return (array) apply_filters( 'avcf_sql_secret_refs', $refs );
    }

    /** Redact credential columns / auth meta in query results. */
    public function redact_rows( $rows ) {
        $secret_cols   = [ 'user_pass', 'user_activation_key' ];
        $secret_meta   = [ 'session_tokens', '_application_passwords' ];
        $secret_option = [ 'avc_atarim_secret_token' ];
        foreach ( $rows as &$row ) {
            if ( ! is_array( $row ) ) {
                continue;
            }
            foreach ( $row as $col => $val ) {
                if ( in_array( strtolower( (string) $col ), $secret_cols, true ) ) {
                    $row[ $col ] = '[REDACTED]';
                }
            }
            // usermeta-shaped rows: redact auth meta values by key.
            if ( isset( $row['meta_key'], $row['meta_value'] ) && in_array( $row['meta_key'], $secret_meta, true ) ) {
                $row['meta_value'] = '[REDACTED]';
            }
            // options-shaped rows: redact the Atarim connection secret by name.
            if ( isset( $row['option_name'], $row['option_value'] ) && in_array( $row['option_name'], $secret_option, true ) ) {
                $row['option_value'] = '[REDACTED]';
            }
        }
        unset( $row );
        return $rows;
    }
}