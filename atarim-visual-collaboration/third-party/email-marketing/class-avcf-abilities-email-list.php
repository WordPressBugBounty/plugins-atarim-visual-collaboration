<?php
/**
 * Mailing list health MCP abilities, shared by every list plugin adapter.
 *
 * The email list health job measures a client's own mailing list and cleans
 * dead and bouncing contacts. Each adapter (FluentCRM, MailPoet) registers
 * the same two abilities under its own prefix:
 *
 *   atarim/<plugin>-list-health            Per list: totals by status, soft bounces,
 *                                          and subscribed contacts who opened nothing
 *                                          they were sent in the last N days.
 *   atarim/<plugin>-update-contact-status  Set up to 200 contacts to unsubscribed,
 *                                          bounced or pending. Never deletes a contact.
 *
 * @package atarim-visual-collaboration
 */

if ( ! defined('ABSPATH') ) {
    exit;
}

abstract class AVCF_Abilities_Email_List extends AVCF_Abilities_Base {

    const UPDATE_LIMIT = 200;

    const NEW_STATUSES = [ 'unsubscribed', 'bounced', 'pending' ];

    const CONTACT_SETS = [ 'never_opened', 'soft_bounced', 'bounced', 'complained' ];

    /** Ability prefix, e.g. "fluentcrm". */
    abstract protected function avcf_slug();

    /** Plugin name for descriptions, e.g. "FluentCRM". */
    abstract protected function avcf_plugin_name();

    /**
     * @param int $days
     * @return array{statuses:string[],all:array,lists:array}
     */
    abstract protected function avcf_health( $days );

    /**
     * Up to $limit contacts in one set, optionally within one list.
     *
     * @param string   $set
     * @param int      $days
     * @param int|null $list_id
     * @param int      $limit
     * @return array<int,array{id:int,email:string,status:string}>|null Null when the plugin does not track the set.
     */
    abstract protected function avcf_contacts( $set, $days, $list_id, $limit );

    /**
     * @param int $id
     * @return string|null Current status, or null when there is no such contact.
     */
    abstract protected function avcf_status_of( $id );

    /**
     * Set one contact's status through the plugin's own code.
     *
     * @param int    $id
     * @param string $status One of NEW_STATUSES.
     */
    abstract protected function avcf_set_status( $id, $status );

    /**
     * The plugin's own name for a requested status.
     *
     * @param string $status One of NEW_STATUSES.
     * @return string
     */
    protected function avcf_target_status( $status ) {
        return $status;
    }

    public function register() {
        $slug   = $this->avcf_slug();
        $plugin = $this->avcf_plugin_name();

        wp_register_ability( 'atarim/' . $slug . '-list-health', [
            'label'               => $plugin . ' List Health',
            'description'         => 'Measures the site\'s ' . $plugin . ' mailing lists. For all contacts and for each list: totals by contact status (subscribed, pending, unsubscribed, bounced, complained where tracked), soft bounces where tracked, and never_opened: subscribed contacts who were sent at least one email in the last days (default 90) and opened none of them. Pass contacts (never_opened, soft_bounced, bounced or complained), optionally with list_id, to also get up to 200 of those contacts with their ids, for atarim/' . $slug . '-update-contact-status. Read only.',
            'category'            => 'atarim',
            'input_schema'        => [
                'type'                 => 'object',
                'properties'           => [
                    'days'     => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 730, 'description' => 'Window for never_opened. Default 90.' ],
                    'contacts' => [ 'type' => 'string', 'enum' => self::CONTACT_SETS ],
                    'list_id'  => [ 'type' => 'integer', 'minimum' => 1 ],
                    'limit'    => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => self::UPDATE_LIMIT, 'description' => 'Default 200.' ],
                ],
                'additionalProperties' => false,
            ],
            'output_schema'       => [
                'type'       => 'object',
                'properties' => [
                    'plugin'   => [ 'type' => 'string' ],
                    'days'     => [ 'type' => 'integer' ],
                    'statuses' => [ 'type' => 'array', 'items' => [ 'type' => 'string' ] ],
                    'all'      => [ 'type' => 'object' ],
                    'lists'    => [ 'type' => 'array', 'items' => [ 'type' => 'object' ] ],
                    'contacts' => [ 'type' => [ 'array', 'null' ] ],
                    'note'     => [ 'type' => 'string' ],
                ],
                'required'   => [ 'plugin', 'days', 'statuses', 'all', 'lists' ],
            ],
            'execute_callback'    => function( $input = [] ) {
                return $this->avcf_list_health( is_array( $input ) ? $input : [] );
            },
            'permission_callback' => function() {
                return current_user_can( 'manage_options' );
            },
            'meta' => [
                'mcp'         => [ 'public' => true, 'type' => 'tool' ],
                'annotations' => [ 'readonly' => true, 'destructive' => false, 'idempotent' => true ],
            ],
        ] );

        wp_register_ability( 'atarim/' . $slug . '-update-contact-status', [
            'label'               => 'Update ' . $plugin . ' Contact Status',
            'description'         => 'Sets up to 200 ' . $plugin . ' contacts to unsubscribed, bounced or pending through ' . $plugin . '\'s own code, so its hooks and counts see the change. Never deletes a contact; a status can be changed back. Returns each contact\'s status before and after.',
            'category'            => 'atarim',
            'input_schema'        => [
                'type'                 => 'object',
                'properties'           => [
                    'ids'    => [
                        'type'     => 'array',
                        'items'    => [ 'type' => 'integer', 'minimum' => 1 ],
                        'minItems' => 1,
                        'maxItems' => self::UPDATE_LIMIT,
                    ],
                    'status' => [ 'type' => 'string', 'enum' => self::NEW_STATUSES ],
                ],
                'required'             => [ 'ids', 'status' ],
                'additionalProperties' => false,
            ],
            'output_schema'       => [
                'type'       => 'object',
                'properties' => [
                    'success' => [ 'type' => 'boolean' ],
                    'status'  => [ 'type' => 'string' ],
                    'changed' => [ 'type' => 'integer' ],
                    'results' => [ 'type' => 'array', 'items' => [ 'type' => 'object' ] ],
                    'message' => [ 'type' => 'string' ],
                ],
                'required'   => [ 'success', 'status', 'changed', 'results', 'message' ],
            ],
            'execute_callback'    => function( $input = [] ) {
                return $this->avcf_update_status( is_array( $input ) ? $input : [] );
            },
            'permission_callback' => function() {
                return current_user_can( 'manage_options' );
            },
            'meta' => [
                'mcp'         => [ 'public' => true, 'type' => 'tool' ],
                'annotations' => [ 'readonly' => false, 'destructive' => false, 'idempotent' => true ],
            ],
        ] );
    }

    /**
     * @param array $input
     * @return array
     */
    protected function avcf_list_health( $input ) {
        $days   = isset( $input['days'] ) ? max( 1, min( 730, (int) $input['days'] ) ) : 90;
        $health = $this->avcf_health( $days );
        $result = [
            'plugin'   => $this->avcf_plugin_name(),
            'days'     => $days,
            'statuses' => $health['statuses'],
            'all'      => $health['all'],
            'lists'    => $health['lists'],
        ];

        if ( ! empty( $input['contacts'] ) && in_array( $input['contacts'], self::CONTACT_SETS, true ) ) {
            $limit              = isset( $input['limit'] ) ? max( 1, min( self::UPDATE_LIMIT, (int) $input['limit'] ) ) : self::UPDATE_LIMIT;
            $list_id            = ! empty( $input['list_id'] ) ? (int) $input['list_id'] : null;
            $result['contacts'] = $this->avcf_contacts( $input['contacts'], $days, $list_id, $limit );
            if ( $result['contacts'] === null ) {
                $result['note'] = $this->avcf_plugin_name() . ' does not track ' . $input['contacts'] . '.';
            }
        }

        return $result;
    }

    /**
     * @param array $input
     * @return array
     */
    protected function avcf_update_status( $input ) {
        $status = isset( $input['status'] ) ? (string) $input['status'] : '';
        $ids    = array_slice( array_values( array_unique( array_filter( array_map( 'intval', (array) ( $input['ids'] ?? [] ) ) ) ) ), 0, self::UPDATE_LIMIT );

        if ( ! in_array( $status, self::NEW_STATUSES, true ) || empty( $ids ) ) {
            return [ 'success' => false, 'status' => $status, 'changed' => 0, 'results' => [], 'message' => 'Give ids and one of: ' . implode( ', ', self::NEW_STATUSES ) . '.' ];
        }

        $results = [];
        foreach ( $ids as $id ) {
            $results[] = $this->avcf_update_one( $id, $status );
        }

        $changed = count( array_filter( $results, function( $row ) { return $row['changed']; } ) );
        $failed  = count( array_filter( $results, function( $row ) { return $row['error'] !== null; } ) );

        return [
            'success' => $failed === 0,
            'status'  => $status,
            'changed' => $changed,
            'results' => $results,
            'message' => sprintf( '%s: %d changed, %d already in that state, %d failed.', $status, $changed, count( $ids ) - $changed - $failed, $failed ),
        ];
    }

    /**
     * @param int    $id
     * @param string $status
     * @return array{id:int,before:?string,after:?string,changed:bool,error:?string}
     */
    protected function avcf_update_one( $id, $status ) {
        $before = $this->avcf_status_of( $id );
        if ( $before === null ) {
            return [ 'id' => $id, 'before' => null, 'after' => null, 'changed' => false, 'error' => 'not found' ];
        }

        try {
            $this->avcf_set_status( $id, $status );
        } catch ( \Throwable $e ) {
            return [ 'id' => $id, 'before' => $before, 'after' => $this->avcf_status_of( $id ), 'changed' => false, 'error' => $e->getMessage() ];
        }

        $after = $this->avcf_status_of( $id );

        return [
            'id'      => $id,
            'before'  => $before,
            'after'   => $after,
            'changed' => $before !== $after,
            'error'   => $after === $this->avcf_target_status( $status ) ? null : 'the status did not change',
        ];
    }

    /**
     * Rows of [key, status, count] folded into key => [status => count], with
     * every known status present.
     *
     * @param array    $rows
     * @param string[] $statuses
     * @return array<string,array<string,int>>
     */
    protected function avcf_fold_counts( $rows, $statuses ) {
        $folded = [];
        foreach ( $rows as $row ) {
            $key = (string) $row['k'];
            if ( ! isset( $folded[ $key ] ) ) {
                $folded[ $key ] = array_fill_keys( $statuses, 0 );
            }
            $folded[ $key ][ (string) $row['status'] ] = (int) $row['n'];
        }

        return $folded;
    }
}
