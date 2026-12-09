<?php
/**
 * Shared plumbing for the database cluster's abilities: tool names prefixed by
 * the database system (atarim/<slug>-<tool>), schemas, meta and the permission
 * check. Every database ability is limited to administrators.
 *
 * @package atarim-visual-collaboration
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

abstract class AVCF_Abilities_DB_Base extends AVCF_Abilities_Base {

    /** @var AVCF_DBMS|null */
    protected $dbms;

    public function __construct() {
        $this->dbms = AVCF_DB::dbms();
    }

    /** Full ability name for a database tool, e.g. tool( 'run-sql' ) → atarim/mariadb-run-sql. */
    public static function tool( $name ) {
        $dbms = AVCF_DB::dbms();

        return 'atarim/' . ( $dbms ? $dbms->slug() : 'db' ) . '-' . $name;
    }

    public function can() {
        return current_user_can( 'manage_options' );
    }

    protected function available() {
        return function_exists( 'wp_register_ability' ) && null !== $this->dbms;
    }

    /**
     * Register one tool.
     *
     * @param array    $properties Input schema properties.
     * @param string[] $required
     * @param callable $callback   Receives the input array.
     */
    protected function add( $name, $label, $description, array $properties, array $required, $callback, array $meta ) {
        $schema = [ 'type' => 'object', 'properties' => $properties, 'additionalProperties' => false ];
        if ( $required ) {
            $schema['required'] = $required;
        }

        wp_register_ability( self::tool( $name ), [
            'label'               => $this->dbms->name() . ': ' . $label,
            'description'         => $description,
            'category'            => 'atarim',
            'input_schema'        => $schema,
            'output_schema'       => [
                'type'       => 'object',
                'properties' => [
                    'success' => [ 'type' => 'boolean' ],
                    'applied' => [ 'type' => 'boolean' ],
                    'message' => [ 'type' => 'string' ],
                    'data'    => [ 'type' => 'object' ],
                ],
                'required'   => [ 'success', 'message' ],
            ],
            'execute_callback'    => function ( $input = [] ) use ( $callback ) {
                return call_user_func( $callback, is_array( $input ) ? $input : [] );
            },
            'permission_callback' => [ $this, 'can' ],
            'meta'                => $meta,
        ] );
    }

    protected function read_meta() {
        return [ 'mcp' => [ 'public' => true, 'type' => 'tool' ], 'annotations' => [ 'readonly' => true, 'destructive' => false, 'idempotent' => true ] ];
    }

    /** Destructive tools are the ones Atarim puts in front of a person before they run. */
    protected function write_meta( $destructive ) {
        return [ 'mcp' => [ 'public' => true, 'type' => 'tool' ], 'annotations' => [ 'readonly' => false, 'destructive' => (bool) $destructive, 'idempotent' => false ] ];
    }

    protected function ok( $message, array $data = [] ) {
        return [ 'success' => true, 'applied' => false, 'message' => $message, 'data' => $data ];
    }

    protected function fail( $message, array $data = [] ) {
        return [ 'success' => false, 'applied' => false, 'message' => $message, 'data' => $data ];
    }
}
