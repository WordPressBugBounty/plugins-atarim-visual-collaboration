<?php
/**
 * Tags WP Activity Log entries that originate from the Atarim AI agent.
 *
 * When the current request has authenticated as an Atarim AI request (a valid
 * X-Atarim-Token, tracked by AVCF_MCP), every WSAL event written during that
 * request gets an "Agent: Atarim AI" field, so site owners can tell AI-driven
 * changes apart from ones made by a person.
 *
 * Detector-free and safe when WP Activity Log is absent: the wsal_* filter
 * simply never fires, so nothing happens on sites without WPAL.
 *
 * @package atarim-visual-collaboration
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

class AVCF_WPAL_Logger {

    /**
     * Value written into the WSAL event metadata Agent field for AI requests.
     */
    const AGENT_LABEL = 'Atarim AI';

    /**
     * Register the WSAL tagging filter. Called once from the cluster loader.
     */
    public static function boot() {
        $self = new self();
        add_filter( 'wsal_event_data_before_log', [ $self, 'avcf_tag_ai_agent' ], 10, 2 );
    }

    /**
     * Inject the Atarim AI marker into a WSAL event when the current request is
     * an Atarim AI request. Leaves human-initiated events untouched.
     *
     * @param array $event_data Metadata WSAL is about to log.
     * @param mixed $args       WSAL-supplied context (unused).
     * @return array
     */
    public function avcf_tag_ai_agent( $event_data, $args = null ) {
        if ( ! is_array( $event_data ) ) {
            return $event_data;
        }

        if ( class_exists( 'AVCF_MCP' ) && AVCF_MCP::avcf_is_ai_request() ) {
            $event_data['Agent'] = self::AGENT_LABEL;
        }

        return $event_data;
    }
}

