<?php
if (! defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

/**
 * Connects the site to Atarim from WP-CLI, for hosts and agencies that set up
 * sites from a script.
 */
class AVCF_CLI {

    // A key Atarim approved ahead of time should redeem at once; "pending" is
    // a blip on the way, so ask again a few times before giving up.
    const REDEEM_ATTEMPTS = 3;

    /**
     * Connects this site to Atarim with a connect key that Atarim has already approved.
     *
     * The key is single use and expires 10 minutes after Atarim issues it.
     * Hosting partners get one from the partner API: POST /v1/sites/{id}/connect-key
     * for an SMB site, or POST /v1/licenses/{id}/connect-key for an agency's site.
     * Integrations with an Atarim API key use POST /third-party/wp/connect-sessions, and
     * signed-in Atarim users POST /wp/connect-sessions; both take the workspace_id.
     * Running this on a site that is already connected does nothing and exits 0.
     *
     * ## OPTIONS
     *
     * <connect-key>
     * : The approved key from Atarim, starting "wp_read_".
     *
     * [--as=<user>]
     * : Administrator (ID, login or email) recorded as the site's webmaster.
     * Defaults to WP-CLI's --user, otherwise the oldest administrator.
     *
     * [--force]
     * : Connect again even if the site is already connected.
     *
     * ## EXAMPLES
     *
     *     wp plugin install atarim-visual-collaboration --activate
     *     wp atarim connect wp_read_AbC123... --as=admin
     *
     * @when after_wp_load
     */
    public function connect($args, $assoc_args) {
        $key = trim($args[0]);
        if (! AVCF_Connect::is_connect_key($key)) {
            WP_CLI::error('That is not an Atarim connect key. It starts "wp_read_".');
        }

        $function = new AVCF_Functions();
        $site_id = $function->avcf_get_setting_data('avc_site_id');
        if ('valid' === $function->avcf_get_setting_data('avc_license') && $site_id
            && ! WP_CLI\Utils\get_flag_value($assoc_args, 'force', false)
        ) {
            WP_CLI::success("Already connected to Atarim (site {$site_id}). Pass --force to connect again.");
            return;
        }

        $user = $this->webmaster($assoc_args['as'] ?? '');
        wp_set_current_user($user->ID);

        $connect = new AVCF_Connect();

        $described = $connect->describe($key);
        if (is_wp_error($described)) {
            WP_CLI::error($this->message($described));
        }
        WP_CLI::log(sprintf(
            'Connecting as %s to Atarim account %s <%s>%s.',
            $user->user_login,
            $described['account']['name'],
            $described['account']['email'],
            $described['workspace'] ? ', workspace ' . $described['workspace']['name'] : ''
        ));

        for ($attempt = 1; $attempt <= self::REDEEM_ATTEMPTS; $attempt++) {
            $result = $connect->redeem($key, false);
            if ('pending' !== $result) {
                break;
            }
            if ($attempt < self::REDEEM_ATTEMPTS) {
                sleep(2 * $attempt);
            }
        }

        if ('pending' === $result) {
            WP_CLI::error('Atarim did not answer. Run the command again with the same key while it is still valid.');
        }
        if (is_wp_error($result)) {
            WP_CLI::error($this->message($result));
        }

        WP_CLI::success('Connected to Atarim (site ' . $function->avcf_get_setting_data('avc_site_id') . ').');
    }

    /**
     * AVCF_Connect words some errors for the settings page; say what to do
     * from a terminal instead.
     */
    private function message(WP_Error $error) {
        switch ($error->get_error_code()) {
            case 'avcf_connect_expired':
                return 'This connect key has expired or was already used. Get a new key from Atarim and run the command again.';
            case 'avcf_connect_unfinished':
                return 'Atarim did not answer while finishing the connection. Get a new key and run the command again to finish; it joins up with the site Atarim may already have recorded.';
            default:
                return $error->get_error_message();
        }
    }

    /**
     * The administrator to connect as: --as, else WP-CLI's --user, else the
     * oldest administrator.
     *
     * @return WP_User
     */
    private function webmaster($as) {
        if ('' !== $as) {
            $field = is_numeric($as) ? 'id' : (is_email($as) ? 'email' : 'login');
            $user = get_user_by($field, $as);
            if (! $user) {
                WP_CLI::error("No user matches --as={$as}.");
            }
        } elseif (get_current_user_id()) {
            $user = wp_get_current_user();
        } else {
            $admins = get_users(['role' => 'administrator', 'orderby' => 'ID', 'order' => 'ASC', 'number' => 1]);
            if (empty($admins)) {
                WP_CLI::error('This site has no administrator to connect as. Pass --as=<user>.');
            }
            $user = $admins[0];
        }

        if (! user_can($user, 'manage_options')) {
            WP_CLI::error("{$user->user_login} is not an administrator, so cannot connect the site.");
        }

        return $user;
    }
}

WP_CLI::add_command('atarim', 'AVCF_CLI');
