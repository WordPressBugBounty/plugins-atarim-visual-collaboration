<?php
/**
 * Page cache switch MCP abilities.
 *
 * Most cache plugins turn on only through their own code, which writes files
 * (advanced-cache.php, the WP_CACHE constant, the plugin's own config file),
 * so an option write would store "on" while nothing is cached. These abilities
 * call each supported plugin's own enable or disable routine, then fetch the
 * home page twice and report what the second fetch shows.
 *
 * Supported: Cache Enabler, WP Super Cache, LiteSpeed Cache. Any other page
 * cache is reported as unsupported and nothing is written.
 *
 * Exposed abilities:
 *   atarim/enable-page-cache    Switch the page cache on and read the result back.
 *   atarim/disable-page-cache   Switch it off again (the way back after a broken page).
 *
 * @package atarim-visual-collaboration
 */

if ( ! defined('ABSPATH') ) {
    exit;
}

class AVCF_Abilities_Page_Cache extends AVCF_Abilities_Base {

    const PROVIDERS = [ 'cache_enabler', 'wp_super_cache', 'litespeed' ];

    /**
     * Register the page cache switch abilities.
     */
    public function register() {
        foreach ( [ true, false ] as $enable ) {
            $this->register_switch( $enable );
        }
    }

    /**
     * @param bool $enable
     */
    private function register_switch( $enable ) {
        $name = $enable ? 'atarim/enable-page-cache' : 'atarim/disable-page-cache';

        wp_register_ability( $name, [
            'label'               => $enable ? 'Enable Page Cache' : 'Disable Page Cache',
            'description'         => $enable
                ? 'Switches the site\'s page cache on through the active cache plugin\'s own routine (Cache Enabler, WP Super Cache or LiteSpeed Cache), never a raw option write, then fetches the home page twice and returns what the second fetch shows: the plugin\'s cache header or HTML comment. Returns enabled:false with the reason, and writes nothing, when no supported cache plugin is active. Pass provider to choose one when several are active. Switch it back off with atarim/disable-page-cache.'
                : 'Switches the site\'s page cache off through the active cache plugin\'s own routine (Cache Enabler, WP Super Cache or LiteSpeed Cache), then fetches the home page twice and confirms no cached copy is served. The way back after atarim/enable-page-cache broke a page.',
            'category'            => 'atarim',
            'input_schema'        => [
                'type'                 => 'object',
                'properties'           => [
                    'provider' => [ 'type' => 'string', 'enum' => self::PROVIDERS, 'description' => 'Default: the first active one of cache_enabler, wp_super_cache, litespeed.' ],
                ],
                'additionalProperties' => false,
            ],
            'output_schema'       => [
                'type'       => 'object',
                'properties' => [
                    'success'     => [ 'type' => 'boolean' ],
                    'provider'    => [ 'type' => [ 'string', 'null' ] ],
                    'enabled'     => [ 'type' => 'boolean' ],
                    'verified_by' => [ 'type' => 'string', 'enum' => [ 'header', 'html_comment', 'none' ] ],
                    'evidence'    => [ 'type' => [ 'string', 'null' ] ],
                    'notes'       => [ 'type' => 'array', 'items' => [ 'type' => 'string' ] ],
                    'message'     => [ 'type' => 'string' ],
                ],
                'required'   => [ 'success', 'provider', 'enabled', 'verified_by', 'evidence', 'notes', 'message' ],
            ],
            'execute_callback'    => function( $input = [] ) use ( $enable ) {
                return $this->avcf_switch( $enable, is_array( $input ) ? $input : [] );
            },
            'permission_callback' => function() {
                return current_user_can( 'manage_options' );
            },
            'meta' => [
                'mcp'         => [ 'public' => true, 'type' => 'tool' ],
                'annotations' => [ 'readonly' => false, 'destructive' => true, 'idempotent' => true ],
            ],
        ] );
    }

    /**
     * @param bool  $enable
     * @param array $input
     * @return array
     */
    /**
     * Notes explaining a host-level reason the cache could not be turned on.
     *
     * The cache plugins report these as printed admin notices, but some (e.g.
     * Cache Enabler) print nothing when wp-config.php is read-only, so the enable
     * fails with no reason. These checks name the genuine blocker. Each only
     * fires when the cache is actually blocked right now (constant off AND the
     * file it lives in is not writable), so a normal first enable — where the
     * plugin just wrote the constant and it takes effect on the next request —
     * adds no misleading note.
     *
     * @return string[]
     */
    protected function avcf_cache_blockers() {
        $notes       = [];
        $wp_config    = ABSPATH . 'wp-config.php';
        $content_dir = defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR : ABSPATH . 'wp-content';

        if ( ! ( defined( 'WP_CACHE' ) && WP_CACHE ) && file_exists( $wp_config ) && ! is_writable( $wp_config ) ) {
            $notes[] = 'wp-config.php is not writable, so the WP_CACHE constant that page caching needs could not be set. Make wp-config.php writable and try again, or add "define( \'WP_CACHE\', true );" to it by hand.';
        }

        if ( ! file_exists( $content_dir . '/advanced-cache.php' ) && ! is_writable( $content_dir ) ) {
            $notes[] = 'The wp-content directory is not writable, so the cache plugin could not install its advanced-cache.php drop-in, which is what serves cached pages. Make wp-content writable and re-save the cache plugin\'s settings.';
        }

        return $notes;
    }

    protected function avcf_switch( $enable, $input ) {
        $active    = array_values( array_filter( self::PROVIDERS, [ $this, 'avcf_is_active' ] ) );
        $requested = isset( $input['provider'] ) ? (string) $input['provider'] : null;
        $provider  = $requested ?? ( $active[0] ?? null );

        if ( $provider === null || ! in_array( $provider, $active, true ) ) {
            return $this->avcf_result( false, $provider, false, [ 'none', null ], [], $requested === null
                ? 'No supported page cache plugin is active (Cache Enabler, WP Super Cache or LiteSpeed Cache). Nothing was changed.'
                : $requested . ' is not active on this site. Nothing was changed.' );
        }

        ob_start();
        try {
            $enable ? $this->avcf_enable( $provider ) : $this->avcf_disable( $provider );
        } catch ( \Throwable $e ) {
            ob_end_clean();
            return $this->avcf_result( false, $provider, ! $enable, [ 'none', null ], [], 'The cache plugin\'s own routine failed: ' . $e->getMessage() );
        }
        $notes = $this->avcf_notes( (string) ob_get_clean() );
        if ( $enable && $provider === 'litespeed' && ! $this->avcf_on_litespeed_server() ) {
            $notes[] = 'LiteSpeed Cache serves cached pages only on a LiteSpeed web server or through QUIC.cloud, and this server reports ' . ( $_SERVER['SERVER_SOFTWARE'] ?? 'no server software' ) . '.';
        }
        if ( $enable ) {
            $notes = array_merge( $notes, $this->avcf_cache_blockers() );
        }

        $seen = $this->avcf_read_back( $provider );

        return $enable
            ? $this->avcf_result( $seen[0] !== 'none', $provider, $seen[0] !== 'none', $seen, $notes, $seen[0] !== 'none'
                ? 'Page cache is on: the second fetch of the home page was served from the cache.'
                : 'The plugin was switched on, but the second fetch of the home page shows no cached copy. Check the notes and the plugin\'s own settings page.' )
            : $this->avcf_result( $seen[0] === 'none', $provider, $seen[0] !== 'none', $seen, $notes, $seen[0] === 'none'
                ? 'Page cache is off: the home page is no longer served from the cache.'
                : 'The plugin was switched off, but the home page is still served from a cache.' );
    }

    /**
     * @param string $provider
     * @return bool
     */
    protected function avcf_is_active( $provider ) {
        switch ( $provider ) {
            case 'cache_enabler':
                return class_exists( 'Cache_Enabler' ) && class_exists( 'Cache_Enabler_Disk' );
            case 'wp_super_cache':
                return function_exists( 'wp_cache_enable' ) && function_exists( 'wp_super_cache_enable' );
            case 'litespeed':
                return defined( 'LSCWP_V' ) && has_action( 'litespeed_save_conf' );
        }

        return false;
    }

    /**
     * @return bool
     */
    protected function avcf_on_litespeed_server() {
        $software = isset( $_SERVER['SERVER_SOFTWARE'] ) ? (string) $_SERVER['SERVER_SOFTWARE'] : '';

        return defined( 'LITESPEED_SERVER_TYPE' ) || stripos( $software, 'litespeed' ) !== false;
    }

    /**
     * Each plugin's own enable routine: the one its activation or settings
     * screen runs.
     *
     * @param string $provider
     */
    protected function avcf_enable( $provider ) {
        switch ( $provider ) {
            case 'cache_enabler':
                Cache_Enabler::on_activation( false );
                break;
            case 'wp_super_cache':
                if ( function_exists( 'wp_cache_check_global_config' ) ) {
                    wp_cache_check_global_config();
                }
                if ( function_exists( 'wpsc_check_advanced_cache' ) ) {
                    wpsc_check_advanced_cache();
                }
                wp_cache_enable();
                if ( ! defined( 'DISABLE_SUPERCACHE' ) ) {
                    wp_super_cache_enable();
                }
                break;
            case 'litespeed':
                do_action( 'litespeed_save_conf', [ 'cache' => true ] );
                break;
        }
    }

    /**
     * @param string $provider
     */
    protected function avcf_disable( $provider ) {
        switch ( $provider ) {
            case 'cache_enabler':
                Cache_Enabler_Disk::clean();
                Cache_Enabler::clear_complete_cache();
                break;
            case 'wp_super_cache':
                wp_cache_disable();
                if ( function_exists( 'wp_super_cache_disable' ) ) {
                    wp_super_cache_disable();
                }
                if ( function_exists( 'wp_cache_clear_cache' ) ) {
                    wp_cache_clear_cache();
                }
                break;
            case 'litespeed':
                do_action( 'litespeed_save_conf', [ 'cache' => false ] );
                do_action( 'litespeed_purge_all' );
                break;
        }
    }

    /**
     * Fetch the home page twice as a visitor and look for the provider's own
     * hit header or HTML comment on the second response.
     *
     * @param string $provider
     * @return array{0:string,1:?string} [ verified_by, evidence ]
     */
    protected function avcf_read_back( $provider ) {
        $url  = home_url( '/' );
        $args = [
            'timeout'     => 15,
            'redirection' => 3,
            'sslverify'   => false,
            'cookies'     => [],
            'headers'     => [ 'Accept' => 'text/html,application/xhtml+xml' ],
        ];

        wp_remote_get( $url, $args );
        $response = wp_remote_get( $url, $args );

        if ( is_wp_error( $response ) ) {
            return [ 'none', 'The home page could not be fetched: ' . $response->get_error_message() ];
        }

        $header = $this->avcf_hit_header( $provider, $response );
        if ( $header !== null ) {
            return [ 'header', $header ];
        }

        $comment = $this->avcf_hit_comment( $provider, (string) wp_remote_retrieve_body( $response ) );

        return $comment !== null ? [ 'html_comment', $comment ] : [ 'none', null ];
    }

    /**
     * @param string $provider
     * @param array  $response
     * @return string|null
     */
    protected function avcf_hit_header( $provider, $response ) {
        $headers = [
            'cache_enabler'  => [ 'x-cache-handler', 'cache-enabler' ],
            'wp_super_cache' => [ 'x-wp-super-cache', 'served' ],
            'litespeed'      => [ 'x-litespeed-cache', 'hit' ],
        ];
        list( $name, $needle ) = $headers[ $provider ];
        $value = (string) wp_remote_retrieve_header( $response, $name );

        return $value !== '' && stripos( $value, $needle ) !== false ? $name . ': ' . $value : null;
    }

    /**
     * @param string $provider
     * @param string $body
     * @return string|null
     */
    protected function avcf_hit_comment( $provider, $body ) {
        $patterns = [
            'cache_enabler'  => '/<!--\s*Cache Enabler by KeyCDN[^>]*-->/i',
            'wp_super_cache' => '/<!--\s*Cached page generated by WP-Super-Cache[^>]*-->/i',
            'litespeed'      => '/<!--\s*Page (?:cached|generated) by LiteSpeed Cache[^>]*-->/i',
        ];

        return preg_match( $patterns[ $provider ], $body, $match ) ? $match[0] : null;
    }

    /**
     * The plugin routines print admin notices; keep their text as notes.
     *
     * @param string $output
     * @return string[]
     */
    protected function avcf_notes( $output ) {
        $text = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $output ) ) );

        return $text === '' ? [] : [ $text ];
    }

    /**
     * @param bool        $success
     * @param string|null $provider
     * @param bool        $enabled
     * @param array       $seen
     * @param string[]    $notes
     * @param string      $message
     * @return array
     */
    protected function avcf_result( $success, $provider, $enabled, $seen, $notes, $message ) {
        return [
            'success'     => $success,
            'provider'    => $provider,
            'enabled'     => $enabled,
            'verified_by' => $seen[0],
            'evidence'    => $seen[1],
            'notes'       => $notes,
            'message'     => $message,
        ];
    }
}