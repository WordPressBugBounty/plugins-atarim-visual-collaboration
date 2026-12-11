<?php
/**
 * Update sandbox MCP ability.
 *
 * Atarim tests a plugin update on a throwaway copy of the site's plugins before
 * applying it. Plugins and themes from WordPress.org are fetched there directly;
 * premium ones exist only on the site, so the site uploads them itself.
 *
 * Exposed abilities:
 *   atarim/upload-package-to-sandbox   Zip an installed plugin or theme, or fetch a
 *                                      plugin's pending update package, and upload
 *                                      it to an upload URL the sandbox issued.
 *
 * The upload URL must be on one of the sandbox's own hosts (filterable through
 * avcf_update_sandbox_hosts), so the ability cannot send a site's code elsewhere.
 *
 * @package atarim-visual-collaboration
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class AVCF_Abilities_Update_Sandbox extends AVCF_Abilities_Base {

    const MAX_BYTES = 104857600;

    const HOSTS = [
        'wp-update-sandbox-production.account-992.workers.dev',
        'wp-update-sandbox-staging.account-992.workers.dev',
    ];

    public function register() {
        wp_register_ability( 'atarim/upload-package-to-sandbox', [
            'label'               => 'Upload Package To Update Sandbox',
            'description'         => 'Used by Atarim before a plugin update: zips an installed plugin or theme, or downloads a plugin\'s pending update package, and uploads it to Atarim\'s update sandbox so the update can be tested on a throwaway site. Only accepts upload URLs issued by the sandbox.',
            'category'            => 'atarim',
            'input_schema'        => [
                'type'       => 'object',
                'properties' => [
                    'type'       => [
                        'type'        => 'string',
                        'enum'        => [ 'plugin', 'theme' ],
                        'description' => 'Whether slug names a plugin (its folder) or a theme (its stylesheet).',
                    ],
                    'slug'       => [
                        'type'        => 'string',
                        'description' => 'Plugin folder name (as in list-plugins) or theme stylesheet.',
                    ],
                    'release'    => [
                        'type'        => 'string',
                        'enum'        => [ 'installed', 'update' ],
                        'description' => 'installed: the copy on the site now. update: the plugin\'s pending update package (plugins only).',
                        'default'     => 'installed',
                    ],
                    'upload_url' => [
                        'type'        => 'string',
                        'description' => 'The upload URL the update sandbox issued.',
                    ],
                ],
                'required'   => [ 'type', 'slug', 'upload_url' ],
            ],
            'output_schema'       => [
                'type'       => 'object',
                'properties' => [
                    'success' => [ 'type' => 'boolean' ],
                    'version' => [ 'type' => 'string' ],
                    'size'    => [ 'type' => 'integer' ],
                    'sha256'  => [ 'type' => 'string' ],
                    'message' => [ 'type' => 'string' ],
                ],
            ],
            'execute_callback'    => [ $this, 'upload' ],
            'permission_callback' => function() {
                return current_user_can( 'update_plugins' );
            },
            'meta'                => [
                'mcp'         => [ 'public' => true, 'type' => 'tool' ],
                'annotations' => [
                    // An action, not a read: it uploads the site's plugin/theme code to
                    // the sandbox. readonly=false keeps it behind the Do It write gate
                    // (hidden when Do It is off) and stops MCP clients treating it as safe.
                    'readonly'    => false,
                    'destructive' => false,
                    'idempotent'  => true,
                ],
            ],
        ] );
    }

    /**
     * @param array $input
     * @return array
     */
    public function upload( $input = [] ) {
        $type       = isset( $input['type'] ) ? (string) $input['type'] : '';
        $slug       = isset( $input['slug'] ) ? (string) $input['slug'] : '';
        $release    = isset( $input['release'] ) ? (string) $input['release'] : 'installed';
        $upload_url = isset( $input['upload_url'] ) ? (string) $input['upload_url'] : '';

        if ( ! $this->is_sandbox_url( $upload_url ) ) {
            return $this->failure( 'upload_url is not an Atarim update sandbox upload URL.' );
        }

        if ( ! preg_match( '/^[A-Za-z0-9][A-Za-z0-9_.-]{0,99}$/', $slug ) ) {
            return $this->failure( 'slug is missing or malformed.' );
        }

        $package = $type === 'theme' ? $this->theme_package( $slug, $release ) : $this->plugin_package( $slug, $release );

        if ( is_wp_error( $package ) ) {
            return $this->failure( $package->get_error_message() );
        }

        $result = $this->send( $package['file'], $upload_url );
        @unlink( $package['file'] );

        if ( is_wp_error( $result ) ) {
            return $this->failure( $result->get_error_message() );
        }

        return [
            'success' => true,
            'version' => $package['version'],
            'size'    => $result['size'],
            'sha256'  => $result['sha256'],
            'message' => 'Uploaded.',
        ];
    }

    /**
     * @return array|WP_Error { file, version }
     */
    private function plugin_package( $slug, $release ) {
        if ( ! function_exists( 'get_plugins' ) ) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        $plugin_file = null;
        $data        = [];
        foreach ( get_plugins() as $file => $plugin ) {
            if ( dirname( $file ) === $slug || ( dirname( $file ) === '.' && basename( $file, '.php' ) === $slug ) ) {
                $plugin_file = $file;
                $data        = $plugin;
                break;
            }
        }

        if ( $plugin_file === null ) {
            return new WP_Error( 'not_installed', 'Plugin not installed: ' . $slug );
        }

        if ( $release === 'update' ) {
            return $this->update_package( $plugin_file );
        }

        $path = dirname( $plugin_file ) === '.' ? WP_PLUGIN_DIR . '/' . $plugin_file : WP_PLUGIN_DIR . '/' . $slug;
        $zip  = $this->zip( $path, $slug );

        return is_wp_error( $zip ) ? $zip : [ 'file' => $zip, 'version' => isset( $data['Version'] ) ? (string) $data['Version'] : '' ];
    }

    /**
     * The package the site itself would install on update, downloaded with the
     * site's own licence (the package URL usually carries it).
     *
     * @return array|WP_Error { file, version }
     */
    private function update_package( $plugin_file ) {
        $updates = get_site_transient( 'update_plugins' );
        $update  = ( $updates && isset( $updates->response[ $plugin_file ] ) ) ? $updates->response[ $plugin_file ] : null;
        $package = $update && ! empty( $update->package ) ? (string) $update->package : '';

        if ( $package === '' ) {
            return new WP_Error( 'no_package', 'No update package is available for ' . $plugin_file . ' (it may need a licence).' );
        }

        if ( ! function_exists( 'download_url' ) ) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }

        $file = download_url( $package, 300 );

        return is_wp_error( $file ) ? $file : [ 'file' => $file, 'version' => (string) $update->new_version ];
    }

    /**
     * @return array|WP_Error { file, version }
     */
    private function theme_package( $slug, $release ) {
        $theme = wp_get_theme( $slug );

        if ( $release !== 'installed' ) {
            return new WP_Error( 'unsupported', 'Only the installed copy of a theme can be uploaded.' );
        }

        if ( ! $theme->exists() ) {
            return new WP_Error( 'not_installed', 'Theme not installed: ' . $slug );
        }

        $zip = $this->zip( $theme->get_stylesheet_directory(), $slug );

        return is_wp_error( $zip ) ? $zip : [ 'file' => $zip, 'version' => (string) $theme->get( 'Version' ) ];
    }

    /**
     * Zips a folder (or a single-file plugin) under a top-level folder named
     * after the slug, the layout WordPress installs from.
     *
     * @return string|WP_Error The zip's path.
     */
    private function zip( $path, $slug ) {
        if ( ! class_exists( 'ZipArchive' ) ) {
            return new WP_Error( 'no_zip', 'The ZipArchive PHP extension is not available.' );
        }

        $file    = wp_tempnam( $slug . '.zip' );
        $archive = new ZipArchive();

        if ( $archive->open( $file, ZipArchive::CREATE | ZipArchive::OVERWRITE ) !== true ) {
            return new WP_Error( 'zip_failed', 'Could not create a zip for ' . $slug );
        }

        if ( is_file( $path ) ) {
            $archive->addFile( $path, basename( $path ) );
        } else {
            $this->add_folder( $archive, $path, $slug );
        }

        if ( ! $archive->close() ) {
            @unlink( $file );

            return new WP_Error( 'zip_failed', 'Could not write the zip for ' . $slug );
        }

        return $file;
    }

    private function add_folder( ZipArchive $archive, $path, $slug ) {
        $root  = rtrim( $path, '/' );
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ),
            RecursiveIteratorIterator::LEAVES_ONLY
        );

        foreach ( $files as $file ) {
            $relative = substr( $file->getPathname(), strlen( $root ) + 1 );
            if ( ! $file->isFile() || strpos( $relative, '.git/' ) === 0 ) {
                continue;
            }
            $archive->addFile( $file->getPathname(), $slug . '/' . $relative );
        }
    }

    /**
     * @return array|WP_Error { size, sha256 }
     */
    private function send( $file, $upload_url ) {
        $size = (int) filesize( $file );

        if ( $size <= 0 || $size > self::MAX_BYTES ) {
            return new WP_Error( 'too_large', sprintf( 'The package is %d bytes; the sandbox accepts up to %d.', $size, self::MAX_BYTES ) );
        }

        $response = wp_remote_request( $upload_url, [
            'method'      => 'PUT',
            'timeout'     => 120,
            // Do not follow redirects: the body is the site's own code, and a redirect
            // from the sandbox host must not forward it to a different host.
            'redirection' => 0,
            'headers'     => [ 'Content-Type' => 'application/zip' ],
            'body'        => file_get_contents( $file ),
        ] );

        if ( is_wp_error( $response ) ) {
            return $response;
        }

        $code = (int) wp_remote_retrieve_response_code( $response );

        if ( $code !== 201 ) {
            return new WP_Error( 'upload_failed', sprintf( 'The sandbox refused the upload (HTTP %d).', $code ) );
        }

        return [ 'size' => $size, 'sha256' => hash_file( 'sha256', $file ) ];
    }

    private function is_sandbox_url( $url ) {
        $parts = wp_parse_url( $url );
        $hosts = (array) apply_filters( 'avcf_update_sandbox_hosts', self::HOSTS );

        return is_array( $parts )
            && ( $parts['scheme'] ?? '' ) === 'https'
            && in_array( $parts['host'] ?? '', $hosts, true )
            && strpos( $parts['path'] ?? '', '/packages/' ) === 0;
    }

    private function failure( $message ) {
        return [ 'success' => false, 'version' => '', 'size' => 0, 'sha256' => '', 'message' => $message ];
    }
}