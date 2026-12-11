<?php
/**
 * Confirm or revert an update made with rollback.
 *
 * Exposed abilities:
 *   atarim/confirm-update   Keep an update: delete the previous copy and stop watching.
 *   atarim/revert-update    Put the previous copy back now.
 *
 * Both report the update's status, including a revert the watchdog has already
 * made (after a fatal error or a missed deadline) and why.
 *
 * @package atarim-visual-collaboration
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class AVCF_Abilities_Update_Rollback extends AVCF_Abilities_Base {

    public function register() {
        $input = [
            'type'                 => 'object',
            'properties'           => [
                'id' => [
                    'type'        => 'string',
                    'description' => 'The rollback id the update returned, e.g. "plugin/akismet" or "theme/astra".',
                ],
            ],
            'required'             => [ 'id' ],
            'additionalProperties' => false,
        ];
        $output = [
            'type'       => 'object',
            'properties' => [
                'success'          => [ 'type' => 'boolean' ],
                'status'           => [ 'type' => 'string', 'description' => 'confirmed, reverted, pending or unknown.' ],
                'id'               => [ 'type' => 'string' ],
                'reason'           => [ 'type' => 'string', 'description' => 'For a revert: fatal, deadline or requested.' ],
                'detail'           => [ 'type' => 'string' ],
                'previous_version' => [ 'type' => 'string' ],
                'new_version'      => [ 'type' => 'string' ],
                'database'         => [ 'type' => 'string', 'description' => 'For a revert of an update that kept the plugin\'s data: restored, or what could not be put back.' ],
                'database_snapshot' => [ 'type' => 'boolean', 'description' => 'Whether update-plugin can keep a copy of the plugin\'s own tables and options.' ],
                'message'          => [ 'type' => 'string' ],
            ],
        ];

        wp_register_ability( 'atarim/confirm-update', [
            'label'               => 'Confirm Update',
            'description'         => 'Keeps a plugin or theme update made with rollback: deletes the copy of the previous version and stops the watchdog from putting it back. If the watchdog already put it back (a fatal error or a missed deadline), says so instead.',
            'category'            => 'atarim',
            'input_schema'        => $input,
            'output_schema'       => $output,
            'execute_callback'    => [ $this, 'confirm' ],
            'permission_callback' => function() {
                return current_user_can( 'update_plugins' ) || current_user_can( 'update_themes' );
            },
            'meta'                => [
                'mcp'         => [ 'public' => true, 'type' => 'tool' ],
                'annotations' => [ 'readonly' => false, 'destructive' => false, 'idempotent' => true ],
            ],
        ] );

        wp_register_ability( 'atarim/revert-update', [
            'label'               => 'Revert Update',
            'description'         => 'Puts back the previous version of a plugin or theme updated with rollback, keeping it switched on or off as it was. Only possible until the update is confirmed.',
            'category'            => 'atarim',
            'input_schema'        => $input,
            'output_schema'       => $output,
            'execute_callback'    => [ $this, 'revert' ],
            'permission_callback' => function() {
                return current_user_can( 'update_plugins' ) || current_user_can( 'update_themes' );
            },
            'meta'                => [
                'mcp'         => [ 'public' => true, 'type' => 'tool' ],
                'annotations' => [ 'readonly' => false, 'destructive' => true, 'idempotent' => true ],
            ],
        ] );
    }

    public function confirm( $input = [] ) {
        $id = $this->id( $input );
        if ( $id === null ) {
            return $this->result( [ 'status' => 'unknown', 'id' => '' ], false, 'id is missing or malformed.' );
        }

        $status = Atarim_Update_Watchdog::confirm( $id );

        return $this->result( $status, $status['status'] === 'confirmed', $this->message( $status ) );
    }

    public function revert( $input = [] ) {
        $id = $this->id( $input );
        if ( $id === null ) {
            return $this->result( [ 'status' => 'unknown', 'id' => '' ], false, 'id is missing or malformed.' );
        }

        Atarim_Update_Watchdog::revert( $id, 'requested' );
        $status = Atarim_Update_Watchdog::status( $id );

        return $this->result( $status, $status['status'] === 'reverted', $this->message( $status ) );
    }

    private function id( $input ) {
        $id = isset( $input['id'] ) ? (string) $input['id'] : '';
        if ( ! preg_match( '#^(plugin|theme)/[A-Za-z0-9._-]+$#', $id ) || strpos( $id, '..' ) !== false ) {
            return null;
        }

        return AVCF_Update_Rollback::install_watchdog() === true ? $id : null;
    }

    private function result( array $status, $success, $message ) {
        return [
            'success'          => $success,
            'status'           => $status['status'],
            'id'               => isset( $status['id'] ) ? $status['id'] : '',
            'reason'           => isset( $status['reason'] ) ? $status['reason'] : '',
            'detail'           => isset( $status['detail'] ) ? $status['detail'] : '',
            'previous_version' => isset( $status['previous_version'] ) ? $status['previous_version'] : '',
            'new_version'      => isset( $status['new_version'] ) ? $status['new_version'] : ( isset( $status['version'] ) ? $status['version'] : '' ),
            'database'         => isset( $status['database'] ) ? $status['database'] : '',
            'database_snapshot' => true,
            'message'          => $message,
        ];
    }

    private function message( array $status ) {
        switch ( $status['status'] ) {
            case 'confirmed':
                return 'Update kept; the previous copy was deleted.';
            case 'reverted':
                return sprintf( 'Put back version %s (%s).', $status['previous_version'], $status['reason'] )
                    . ( ! empty( $status['database'] ) ? sprintf( ' Plugin data: %s.', $status['database'] ) : '' );
            case 'pending':
                return 'The update is still waiting for confirmation.';
            default:
                return 'No update with rollback is known by that id.';
        }
    }
}
