<?php
/**
 * Code source MCP ability.
 *
 * Reports the facts that decide whether this site's code (plugins, themes,
 * core) can be changed on the live site or is deployed from a repository:
 * whether file modifications are allowed, whether Composer installs the code,
 * whether the site or theme is a git checkout, whether the active theme is
 * compiled from source, which directories WordPress can write, and which host
 * the site runs on. Atarim uses the report to send code changes to the linked
 * repository instead of the live site. Only booleans and names are returned,
 * never server paths.
 *
 * Exposed abilities:
 *   atarim/get-code-source   Report where this site's code is managed (read-only).
 *
 * @package atarim-visual-collaboration
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class AVCF_Abilities_Code_Source extends AVCF_Abilities_Base {

    const MAX_COMPOSER_FILE_BYTES = 5242880;

    const COMPOSER_TYPES = [
        'wordpress-core'   => 'manages_core',
        'wordpress-plugin' => 'manages_plugins',
        'wordpress-theme'  => 'manages_themes',
    ];

    const CORE_PACKAGES = [
        'roots/wordpress',
        'roots/wordpress-full',
        'roots/wordpress-no-content',
        'johnpbloch/wordpress',
        'johnpbloch/wordpress-core',
    ];

    const PLUGIN_VENDORS = [ 'wpackagist-plugin/', 'wpackagist-muplugin/', 'wp-plugin/' ];

    const THEME_VENDORS = [ 'wpackagist-theme/', 'wp-theme/' ];

    public function register() {

        wp_register_ability( 'atarim/get-code-source', [
            'label'               => 'Get Code Source',
            'description'         => 'Reports whether this site\'s code can be changed on the live site or is deployed from a repository: file modifications allowed (DISALLOW_FILE_MODS / DISALLOW_FILE_EDIT), Composer-managed core/plugins/themes (e.g. Roots Bedrock), git checkouts of the site, wp-content or active theme, whether the active theme is compiled from source (Blade/Acorn, e.g. Roots Sage), which code directories are writable, and the host. Read-only; returns booleans and names, never paths.',
            'category'            => 'atarim',
            'input_schema'        => [
                'type'                 => 'object',
                'properties'           => new \stdClass(),
                'additionalProperties' => false,
            ],
            'output_schema'       => [
                'type'       => 'object',
                'properties' => [
                    'file_mods_allowed' => [ 'type' => 'boolean' ],
                    'file_edit_allowed' => [ 'type' => 'boolean' ],
                    'composer'          => [
                        'type'       => 'object',
                        'properties' => [
                            'present'         => [ 'type' => 'boolean' ],
                            'manages_core'    => [ 'type' => 'boolean' ],
                            'manages_plugins' => [ 'type' => 'boolean' ],
                            'manages_themes'  => [ 'type' => 'boolean' ],
                        ],
                    ],
                    'git'               => [
                        'type'       => 'object',
                        'properties' => [
                            'site'    => [ 'type' => 'boolean' ],
                            'content' => [ 'type' => 'boolean' ],
                            'theme'   => [ 'type' => 'boolean' ],
                        ],
                    ],
                    'theme'             => [
                        'type'       => 'object',
                        'properties' => [
                            'slug'       => [ 'type' => 'string' ],
                            'build_step' => [ 'type' => 'boolean' ],
                            'bundler'    => [ 'type' => 'boolean' ],
                            'framework'  => [ 'type' => [ 'string', 'null' ] ],
                        ],
                    ],
                    'writable'          => [
                        'type'       => 'object',
                        'properties' => [
                            'core'    => [ 'type' => 'boolean' ],
                            'plugins' => [ 'type' => 'boolean' ],
                            'themes'  => [ 'type' => 'boolean' ],
                        ],
                    ],
                    'host'              => [
                        'type'       => 'object',
                        'properties' => [
                            'name'           => [ 'type' => [ 'string', 'null' ] ],
                            'code_read_only' => [ 'type' => 'boolean' ],
                        ],
                    ],
                    'environment'       => [ 'type' => 'string' ],
                ],
                'required' => [ 'file_mods_allowed', 'file_edit_allowed', 'composer', 'git', 'theme', 'writable', 'host' ],
            ],
            'execute_callback'    => function( $input = [] ) {
                $file_mods_allowed = wp_is_file_mod_allowed( 'atarim_code_source' );
                $file_edit_allowed = $file_mods_allowed && ! ( defined( 'DISALLOW_FILE_EDIT' ) && DISALLOW_FILE_EDIT );
                $site_roots        = $this->avcf_site_roots();
                $theme_dir         = get_stylesheet_directory();

                return [
                    'file_mods_allowed' => (bool) $file_mods_allowed,
                    'file_edit_allowed' => (bool) $file_edit_allowed,
                    'composer'          => $this->avcf_composer_report( $site_roots ),
                    'git'               => [
                        'site'    => $this->avcf_any_git( $site_roots ),
                        'content' => $this->avcf_is_git( WP_CONTENT_DIR ),
                        'theme'   => $this->avcf_is_git( $theme_dir ),
                    ],
                    'theme'             => $this->avcf_theme_report( $theme_dir ),
                    'writable'          => [
                        'core'    => (bool) wp_is_writable( ABSPATH ),
                        'plugins' => (bool) wp_is_writable( WP_PLUGIN_DIR ),
                        'themes'  => (bool) wp_is_writable( get_theme_root() ),
                    ],
                    'host'              => $this->avcf_host_report(),
                    'environment'       => (string) wp_get_environment_type(),
                ];
            },
            'permission_callback' => function() {
                return current_user_can( 'manage_options' );
            },
            'meta' => [
                'mcp'         => [ 'public' => true, 'type' => 'tool' ],
                'annotations' => [ 'readonly' => true, 'destructive' => false, 'idempotent' => true ],
            ],
        ] );
    }

    /**
     * ABSPATH and the two directories above it. Bedrock serves WordPress from
     * web/wp/, so its project root (composer.json, .git) is two levels up.
     *
     * @return string[]
     */
    protected function avcf_site_roots() {
        $abspath = untrailingslashit( ABSPATH );

        return array_values( array_unique( [ $abspath, dirname( $abspath ), dirname( dirname( $abspath ) ) ] ) );
    }

    /**
     * @param string[] $roots
     * @return array
     */
    protected function avcf_composer_report( $roots ) {
        $report = [ 'present' => false, 'manages_core' => false, 'manages_plugins' => false, 'manages_themes' => false ];

        foreach ( $roots as $root ) {
            $found = $this->avcf_composer_report_for( $root );
            if ( $found === null ) {
                continue;
            }
            foreach ( $found as $key => $value ) {
                $report[ $key ] = $report[ $key ] || $value;
            }
        }

        return $report;
    }

    /**
     * A composer.json counts only when it installs WordPress code, so an
     * unrelated composer.json in a parent directory is ignored.
     *
     * @param string $root
     * @return array|null
     */
    protected function avcf_composer_report_for( $root ) {
        $manifest = $this->avcf_read_json( $root . '/composer.json' );
        if ( ! is_array( $manifest ) ) {
            return null;
        }

        $report  = $this->avcf_report_from_lock( $this->avcf_read_json( $root . '/composer.lock' ) );
        $require = array_keys( array_merge(
            is_array( $manifest['require'] ?? null ) ? $manifest['require'] : [],
            is_array( $manifest['require-dev'] ?? null ) ? $manifest['require-dev'] : []
        ) );

        foreach ( $require as $package ) {
            $package = strtolower( (string) $package );
            $report['manages_core']    = $report['manages_core'] || in_array( $package, self::CORE_PACKAGES, true );
            $report['manages_plugins'] = $report['manages_plugins'] || $this->avcf_has_vendor( $package, self::PLUGIN_VENDORS );
            $report['manages_themes']  = $report['manages_themes'] || $this->avcf_has_vendor( $package, self::THEME_VENDORS );
        }

        $report['present'] = $report['manages_core'] || $report['manages_plugins'] || $report['manages_themes'];

        return $report['present'] ? $report : null;
    }

    /**
     * @param array|null $lock
     * @return array
     */
    protected function avcf_report_from_lock( $lock ) {
        $report = [ 'present' => false, 'manages_core' => false, 'manages_plugins' => false, 'manages_themes' => false ];
        if ( ! is_array( $lock ) ) {
            return $report;
        }

        $packages = array_merge(
            is_array( $lock['packages'] ?? null ) ? $lock['packages'] : [],
            is_array( $lock['packages-dev'] ?? null ) ? $lock['packages-dev'] : []
        );

        foreach ( $packages as $package ) {
            $key = self::COMPOSER_TYPES[ is_array( $package ) ? (string) ( $package['type'] ?? '' ) : '' ] ?? null;
            if ( $key !== null ) {
                $report[ $key ] = true;
            }
        }

        return $report;
    }

    /**
     * @param string   $package
     * @param string[] $vendors
     * @return bool
     */
    protected function avcf_has_vendor( $package, $vendors ) {
        foreach ( $vendors as $vendor ) {
            if ( strpos( $package, $vendor ) === 0 ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Blade views or Acorn mean the theme is compiled from source (Roots Sage
     * and similar), so its PHP files are not the source to edit. A bundler on
     * its own only builds assets and is reported for information.
     *
     * @param string $theme_dir
     * @return array
     */
    protected function avcf_theme_report( $theme_dir ) {
        $manifest  = $this->avcf_read_json( $theme_dir . '/composer.json' );
        $require   = is_array( $manifest['require'] ?? null ) ? $manifest['require'] : [];
        $acorn     = isset( $require['roots/acorn'] );
        $blade     = (bool) @glob( $theme_dir . '/resources/views/*.blade.php' );
        $bundlers  = [ 'vite.config.js', 'vite.config.ts', 'vite.config.mjs', 'bud.config.js', 'bud.config.ts', 'webpack.config.js', 'webpack.mix.js' ];
        $bundler   = false;

        foreach ( $bundlers as $file ) {
            $bundler = $bundler || @file_exists( $theme_dir . '/' . $file );
        }

        return [
            'slug'       => (string) get_stylesheet(),
            'build_step' => $acorn || $blade,
            'bundler'    => $bundler,
            'framework'  => $acorn ? 'Sage (Acorn)' : null,
        ];
    }

    /**
     * Only a host that never lets the live file system change is marked
     * read-only; on the others the writable report already says what can be
     * written.
     *
     * @return array
     */
    protected function avcf_host_report() {
        if ( defined( 'VIP_GO_APP_ENVIRONMENT' ) || defined( 'WPCOM_IS_VIP_ENV' ) ) {
            return [ 'name' => 'WordPress VIP', 'code_read_only' => true ];
        }

        $name = null;
        if ( getenv( 'PANTHEON_ENVIRONMENT' ) !== false ) {
            $name = 'Pantheon';
        } elseif ( function_exists( 'is_wpe' ) ) {
            $name = 'WP Engine';
        } elseif ( defined( 'KINSTAMU_VERSION' ) ) {
            $name = 'Kinsta';
        }

        return [ 'name' => $name, 'code_read_only' => false ];
    }

    /**
     * @param string[] $dirs
     * @return bool
     */
    protected function avcf_any_git( $dirs ) {
        foreach ( $dirs as $dir ) {
            if ( $this->avcf_is_git( $dir ) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * A .git directory, or a .git file for a worktree or submodule.
     *
     * @param string $dir
     * @return bool
     */
    protected function avcf_is_git( $dir ) {
        return @file_exists( untrailingslashit( $dir ) . '/.git' );
    }

    /**
     * Suppressed reads: a directory above ABSPATH can sit outside open_basedir.
     *
     * @param string $path
     * @return array|null
     */
    protected function avcf_read_json( $path ) {
        if ( ! @is_readable( $path ) || @filesize( $path ) > self::MAX_COMPOSER_FILE_BYTES ) {
            return null;
        }

        $decoded = json_decode( (string) @file_get_contents( $path ), true );

        return is_array( $decoded ) ? $decoded : null;
    }
}
