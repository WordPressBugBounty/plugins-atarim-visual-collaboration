<?php
/**
 * Test-mode form submission, shared by the per-plugin *-test-submit abilities.
 *
 * A test submit runs the form plugin's real submission path for one request,
 * with three guards around it:
 *
 * - Mail: every wp_mail() call is either swallowed (suppress) or sent only to a
 *   tester address with a "[Test]" subject (redirect). Each message is recorded
 *   with its original recipients so the caller can see who would have been
 *   emailed. When a plugin has replaced wp_mail() itself the guard cannot be
 *   relied on, so redirect is refused and suppress falls back to the form
 *   plugin's own skip-mail switch.
 * - Integrations: callbacks on the plugin's post-submission hooks (CRMs,
 *   newsletter providers, webhooks, analytics, entry backups) are detached for
 *   the request unless allow_integrations is set, and listed either way.
 * - Entries: the stored entry is removed afterwards unless keep_entry is set.
 *
 * Everything is restored when the submission returns or throws.
 *
 * @package atarim-visual-collaboration
 */

if ( ! defined('ABSPATH') ) {
    exit;
}

class AVCF_Form_Test_Submit {

    const SUPPRESS = 'suppress';
    const REDIRECT = 'redirect';

    const KEEP        = 'keep';
    const DROP        = 'drop';
    const INTEGRATION = 'integration';

    /** @var string */
    private $mode;

    /** @var string */
    private $redirect_to;

    /** @var array */
    private $mails = [];

    /** @var array */
    private $detached = [];

    public function __construct( $mode, $redirect_to = '' ) {
        $this->mode        = $mode;
        $this->redirect_to = (string) $redirect_to;
    }

    public static function input_properties() {
        return [
            'fields'             => [ 'type' => 'object', 'description' => 'Field values keyed by the form\'s field name or id.' ],
            'mail'               => [ 'type' => 'string', 'enum' => [ self::SUPPRESS, self::REDIRECT ], 'default' => self::SUPPRESS, 'description' => 'suppress: no email leaves the site; each one is returned in intercepted_mail. redirect: emails go only to redirect_to, subject prefixed "[Test]".' ],
            'redirect_to'        => [ 'type' => 'string', 'format' => 'email', 'description' => 'Tester address for mail:"redirect".' ],
            'keep_entry'         => [ 'type' => 'boolean', 'default' => false, 'description' => 'Keep the stored entry instead of deleting it after the test.' ],
            'allow_integrations' => [ 'type' => 'boolean', 'default' => false, 'description' => 'Let CRM, newsletter, webhook and other integrations hooked on submission run. Off by default: they are detached for the test and listed in skipped_integrations.' ],
        ];
    }

    public static function output_schema() {
        return [ 'type' => 'object', 'properties' => [
            'success'              => [ 'type' => 'boolean' ],
            'status'               => [ 'type' => 'string' ],
            'errors'               => [ 'type' => 'object' ],
            'intercepted_mail'     => [ 'type' => 'array' ],
            'entry_id'             => [ 'type' => 'integer' ],
            'entry_deleted'        => [ 'type' => 'boolean' ],
            'skipped_integrations' => [ 'type' => 'array' ],
            'integrations_ran'     => [ 'type' => 'array' ],
            'message'              => [ 'type' => 'string' ],
        ], 'required' => [ 'success', 'message' ] ];
    }

    /**
     * Builds a guard from ability input, or returns an error message.
     *
     * @return self|string
     */
    public static function from_input( $input ) {
        $mode = isset( $input['mail'] ) ? (string) $input['mail'] : self::SUPPRESS;
        if ( ! in_array( $mode, [ self::SUPPRESS, self::REDIRECT ], true ) ) {
            return 'mail must be "suppress" or "redirect".';
        }
        if ( self::REDIRECT !== $mode ) {
            return new self( $mode );
        }
        $to = isset( $input['redirect_to'] ) ? sanitize_email( (string) $input['redirect_to'] ) : '';
        if ( ! is_email( $to ) ) {
            return 'mail:"redirect" needs a valid redirect_to address.';
        }
        if ( ! self::wp_mail_is_core() ) {
            return 'This site replaces wp_mail() with its own mailer, so redirected mail cannot be guaranteed to reach only redirect_to. Use mail:"suppress".';
        }
        return new self( $mode, $to );
    }

    /**
     * True when wp_mail() is WordPress's own, so its filters are guaranteed to run.
     */
    public static function wp_mail_is_core() {
        if ( ! function_exists( 'wp_mail' ) ) {
            return false;
        }
        $file = ( new ReflectionFunction( 'wp_mail' ) )->getFileName();
        return wp_normalize_path( (string) $file ) === wp_normalize_path( ABSPATH . WPINC . '/pluggable.php' );
    }

    /**
     * Whether the form plugin should skip building its notifications itself.
     * Only needed when wp_mail() is replaced and the mail guard can't be trusted.
     */
    public function plugin_should_skip_mail() {
        return self::SUPPRESS === $this->mode && ! self::wp_mail_is_core();
    }

    /**
     * Runs $submit with mail guarded and the given hooks' callbacks detached.
     *
     * $classify( $callback, $hook ) returns KEEP (left attached, not listed), DROP
     * (always detached, not listed) or INTEGRATION (listed; detached unless
     * $allow_integrations).
     *
     * @param callable $submit             The submission; its return value is passed back.
     * @param string[] $hooks              Post-submission hooks to inspect.
     * @param callable $classify           fn( $callback, string $hook ): string.
     * @param bool     $allow_integrations Leave integrations attached.
     * @return array { result, integrations: string[] }
     */
    public function run( $submit, array $hooks, $classify, $allow_integrations ) {
        $labels = $this->detach( $hooks, $classify, $allow_integrations );
        $this->guard_mail();

        try {
            $result = $submit();
        } finally {
            $this->unguard_mail();
            $this->reattach();
        }

        return [ 'result' => $result, 'integrations' => $labels ];
    }

    public function mails() {
        return $this->mails;
    }

    public function integration_keys( array $labels, $allow_integrations ) {
        return $allow_integrations
            ? [ 'skipped_integrations' => [], 'integrations_ran' => $labels ]
            : [ 'skipped_integrations' => $labels, 'integrations_ran' => [] ];
    }

    public function mail_summary() {
        $count = count( $this->mails );
        if ( self::REDIRECT === $this->mode ) {
            return sprintf( '%d email(s) redirected to %s.', $count, $this->redirect_to );
        }
        if ( $this->plugin_should_skip_mail() ) {
            return 'Notifications skipped (this site replaces wp_mail(), so they were not built).';
        }
        return sprintf( '%d email(s) intercepted; none sent.', $count );
    }

    /* ------------------------------- mail ------------------------------ */

    private function guard_mail() {
        add_filter( 'wp_mail', [ $this, 'filter_wp_mail' ], PHP_INT_MAX );
        add_filter( 'pre_wp_mail', [ $this, 'filter_pre_wp_mail' ], PHP_INT_MAX );
        add_action( 'phpmailer_init', [ $this, 'filter_phpmailer' ], PHP_INT_MAX );
    }

    private function unguard_mail() {
        remove_filter( 'wp_mail', [ $this, 'filter_wp_mail' ], PHP_INT_MAX );
        remove_filter( 'pre_wp_mail', [ $this, 'filter_pre_wp_mail' ], PHP_INT_MAX );
        remove_action( 'phpmailer_init', [ $this, 'filter_phpmailer' ], PHP_INT_MAX );
    }

    public function filter_wp_mail( $atts ) {
        $headers = isset( $atts['headers'] ) ? $atts['headers'] : [];
        $lines   = is_array( $headers ) ? $headers : preg_split( "/\r\n|\n/", (string) $headers );
        $copies  = [];
        $kept    = [];
        foreach ( (array) $lines as $line ) {
            if ( preg_match( '/^\s*(cc|bcc)\s*:\s*(.+)$/i', (string) $line, $m ) ) {
                $copies[] = trim( $m[2] );
                continue;
            }
            $kept[] = $line;
        }

        $this->mails[] = [
            'to'      => array_values( array_filter( array_map( 'trim', is_array( $atts['to'] ) ? $atts['to'] : explode( ',', (string) $atts['to'] ) ) ) ),
            'cc_bcc'  => $copies,
            'subject' => isset( $atts['subject'] ) ? (string) $atts['subject'] : '',
        ];

        if ( self::REDIRECT === $this->mode ) {
            $atts['to']      = $this->redirect_to;
            $atts['subject'] = '[Test] ' . ( isset( $atts['subject'] ) ? $atts['subject'] : '' );
            $atts['headers'] = $kept;
        }

        return $atts;
    }

    public function filter_pre_wp_mail( $short_circuit ) {
        return self::SUPPRESS === $this->mode ? true : $short_circuit;
    }

    public function filter_phpmailer( $phpmailer ) {
        $phpmailer->clearAllRecipients();
        if ( self::REDIRECT === $this->mode ) {
            $phpmailer->addAddress( $this->redirect_to );
        }
    }

    /* ---------------------------- integrations ------------------------- */

    private function detach( array $hooks, $classify, $allow_integrations ) {
        global $wp_filter;

        $labels = [];
        foreach ( $hooks as $hook ) {
            if ( empty( $wp_filter[ $hook ] ) || ! ( $wp_filter[ $hook ] instanceof WP_Hook ) ) {
                continue;
            }
            foreach ( $wp_filter[ $hook ]->callbacks as $priority => $callbacks ) {
                foreach ( $callbacks as $cb ) {
                    $kind = $classify( $cb['function'], $hook );
                    if ( self::KEEP === $kind ) {
                        continue;
                    }
                    if ( self::INTEGRATION === $kind ) {
                        $labels[] = $hook . ': ' . self::describe( $cb['function'] );
                        if ( $allow_integrations ) {
                            continue;
                        }
                    }
                    remove_filter( $hook, $cb['function'], $priority );
                    $this->detached[] = [ $hook, $cb['function'], $priority, (int) $cb['accepted_args'] ];
                }
            }
        }

        return array_values( array_unique( $labels ) );
    }

    private function reattach() {
        foreach ( $this->detached as $d ) {
            add_filter( $d[0], $d[1], $d[2], $d[3] );
        }
        $this->detached = [];
    }

    /**
     * Readable name for a callback, with the plugin or theme it comes from.
     */
    public static function describe( $callback ) {
        try {
            if ( is_string( $callback ) && false === strpos( $callback, '::' ) ) {
                $ref  = new ReflectionFunction( $callback );
                $name = $callback;
            } elseif ( is_array( $callback ) || is_string( $callback ) ) {
                list( $class, $method ) = is_array( $callback ) ? $callback : explode( '::', $callback, 2 );
                $ref  = new ReflectionMethod( $class, $method );
                $name = ( is_object( $class ) ? get_class( $class ) : $class ) . '::' . $method;
            } else {
                $ref  = new ReflectionFunction( Closure::fromCallable( $callback ) );
                $name = $callback instanceof Closure ? 'closure' : get_class( $callback ) . '::__invoke';
            }
        } catch ( ReflectionException $e ) {
            return 'unknown callback';
        }

        return $name . ' (' . self::source( (string) $ref->getFileName() ) . ')';
    }

    private static function source( $file ) {
        $file = wp_normalize_path( $file );
        foreach ( [ WP_PLUGIN_DIR => 'plugin', WPMU_PLUGIN_DIR => 'mu-plugin', get_theme_root() => 'theme' ] as $dir => $kind ) {
            $dir = trailingslashit( wp_normalize_path( $dir ) );
            if ( 0 === strpos( $file, $dir ) ) {
                return $kind . ' ' . strtok( substr( $file, strlen( $dir ) ), '/' );
            }
        }
        $root = wp_normalize_path( ABSPATH );
        return 0 === strpos( $file, $root ) ? substr( $file, strlen( $root ) ) : $file;
    }
}
