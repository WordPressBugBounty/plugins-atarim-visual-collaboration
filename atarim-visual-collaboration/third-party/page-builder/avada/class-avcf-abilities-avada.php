<?php
/**
 * Avada — MCP abilities (theme options).
 *
 * Read and update Avada's global theme options, which Avada stores as one
 * serialized blob (the fusion_options option) and exposes through its own
 * Fusion_Settings API. We go through that API's get()/set() rather than
 * writing the option directly: set() loads the full saved options, changes
 * only the target key and writes the whole array back, so other settings are
 * never clobbered.
 *
 * NOT runtime-tested here. Coupled to Avada's Fusion_Settings API (Avada 7.x).
 *
 * @package atarim-visual-collaboration
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class AVCF_Abilities_Avada extends AVCF_Abilities_Base {

    /** @var AVCF_Avada_Detector */
    private $detector;

    public function __construct() {
        $this->detector = new AVCF_Avada_Detector();
    }

    public function register() {
        if ( ! $this->detector->avcf_avada_is_available() ) {
            return;
        }
        $this->register_check_setup();
        $this->register_get_setting();
        $this->register_update_setting();
    }

    /**
     * The Fusion settings instance, or null if Avada is not present.
     */
    private function settings() {
        if ( ! class_exists( 'Fusion_Settings' ) ) {
            return null;
        }
        return Fusion_Settings::get_instance();
    }

    private function register_check_setup() {
        $d = $this->detector;
        wp_register_ability( 'atarim/avada-check-setup', [
            'label'        => 'Check Avada Setup',
            'category'     => 'atarim',
            'description'  => 'Call first before other Avada abilities. Reports whether the Avada theme (Fusion settings) is active and its version.',
            'input_schema' => [ 'type' => 'object', 'properties' => [], 'additionalProperties' => false ],
            'output_schema'=> [
                'type' => 'object',
                'properties' => [
                    'success' => [ 'type' => 'boolean' ],
                    'active'  => [ 'type' => 'boolean' ],
                    'version' => [ 'type' => 'string' ],
                    'message' => [ 'type' => 'string' ],
                ],
                'required' => [ 'success', 'active', 'message' ],
            ],
            'execute_callback' => function( $input = [] ) use ( $d ) {
                return [
                    'success' => true,
                    'active'  => $d->avcf_avada_is_available(),
                    'version' => $d->avcf_avada_version(),
                    'message' => 'OK.',
                ];
            },
            'permission_callback' => function() { return current_user_can( 'edit_posts' ); },
            'meta' => [
                'mcp' => [ 'public' => true, 'type' => 'tool' ],
                'annotations' => [ 'readonly' => true, 'destructive' => false, 'idempotent' => true ],
            ],
        ] );
    }

    private function register_get_setting() {
        $self = $this;
        wp_register_ability( 'atarim/avada-get-setting', [
            'label'        => 'Get Avada Setting',
            'category'     => 'atarim',
            'description'  => 'Read the current value of one Avada theme option by its id (e.g. site_width, header_bg_color, body_typography). Returns the stored value. Use avada-update-setting to change it.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'setting' => [ 'type' => 'string', 'description' => 'The Avada option id to read.' ],
                ],
                'required' => [ 'setting' ],
                'additionalProperties' => false,
            ],
            'output_schema'=> [
                'type' => 'object',
                'properties' => [
                    'success' => [ 'type' => 'boolean' ],
                    'setting' => [ 'type' => 'string' ],
                    'value'   => [ 'description' => 'The current stored value (string, number, array or boolean).' ],
                    'message' => [ 'type' => 'string' ],
                ],
                'required' => [ 'success', 'message' ],
            ],
            'execute_callback' => function( $input = [] ) use ( $self ) {
                $setting = isset( $input['setting'] ) ? (string) $input['setting'] : '';
                if ( $setting === '' ) {
                    return [ 'success' => false, 'message' => 'A setting id is required.' ];
                }
                $settings = $self->settings();
                if ( null === $settings ) {
                    return [ 'success' => false, 'message' => 'Avada (Fusion settings) is not active.' ];
                }
                return [
                    'success' => true,
                    'setting' => $setting,
                    'value'   => $settings->get( $setting ),
                    'message' => 'OK.',
                ];
            },
            'permission_callback' => function() { return current_user_can( 'edit_posts' ); },
            'meta' => [
                'mcp' => [ 'public' => true, 'type' => 'tool' ],
                'annotations' => [ 'readonly' => true, 'destructive' => false, 'idempotent' => true ],
            ],
        ] );
    }

    private function register_update_setting() {
        $self = $this;
        wp_register_ability( 'atarim/avada-update-setting', [
            'label'        => 'Update Avada Setting',
            'category'     => 'atarim',
            'description'  => 'Change one Avada theme option by its id (e.g. site_width, header_bg_color). This is a site-wide change that affects every page. The value is passed through to Avada and the result is read back to confirm it was stored. Use avada-get-setting first to see the current value and the shape it expects.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'setting' => [ 'type' => 'string', 'description' => 'The Avada option id to change.' ],
                    'value'   => [ 'description' => 'The new value (string, number, array or boolean), in the shape Avada stores for this option.' ],
                ],
                'required' => [ 'setting', 'value' ],
                'additionalProperties' => false,
            ],
            'output_schema'=> [
                'type' => 'object',
                'properties' => [
                    'success'   => [ 'type' => 'boolean' ],
                    'setting'   => [ 'type' => 'string' ],
                    'old_value' => [ 'description' => 'The value before the change.' ],
                    'new_value' => [ 'description' => 'The value after the change, read back from Avada.' ],
                    'verified'  => [ 'type' => 'boolean', 'description' => 'Whether the stored value matches what was sent.' ],
                    'message'   => [ 'type' => 'string' ],
                ],
                'required' => [ 'success', 'message' ],
            ],
            'execute_callback' => function( $input = [] ) use ( $self ) {
                $setting = isset( $input['setting'] ) ? (string) $input['setting'] : '';
                if ( $setting === '' || ! array_key_exists( 'value', $input ) ) {
                    return [ 'success' => false, 'message' => 'Both setting and value are required.' ];
                }
                $settings = $self->settings();
                if ( null === $settings ) {
                    return [ 'success' => false, 'message' => 'Avada (Fusion settings) is not active.' ];
                }

                $value     = $input['value'];
                $old_value = $settings->get( $setting );

                $settings->set( $setting, $value );

                // Clear Avada's per-setting cache so the read-back is fresh.
                if ( method_exists( $settings, 'reset_option' ) ) {
                    $settings->reset_option( $setting );
                }
                $new_value = $settings->get( $setting );
                $verified  = ( $new_value === $value );

                return [
                    'success'   => true,
                    'setting'   => $setting,
                    'old_value' => $old_value,
                    'new_value' => $new_value,
                    'verified'  => $verified,
                    'message'   => $verified
                        ? 'Setting updated.'
                        : 'Setting written, but the stored value does not exactly match what was sent (Avada may have normalised it). Check new_value.',
                ];
            },
            'permission_callback' => function() { return current_user_can( 'manage_options' ); },
            'meta' => [
                'mcp' => [ 'public' => true, 'type' => 'tool' ],
                'annotations' => [ 'readonly' => false, 'destructive' => true, 'idempotent' => false ],
            ],
        ] );
    }
}
