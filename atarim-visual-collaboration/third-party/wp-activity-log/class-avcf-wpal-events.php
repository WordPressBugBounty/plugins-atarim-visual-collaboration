<?php
/**
 * WP Activity Log (WSAL) — event-reading MCP abilities.
 *
 * Read-only access to the activity log for site care and investigation:
 *  - wpal-query-events   : list/filter individual events (time, user, event id,
 *                          object type, IP) with the human-readable message.
 *  - wpal-event-summary  : aggregate counts over a period, grouped by category
 *                          or by user, for care reports.
 *  - wpal-event-types    : the event-id catalogue (code -> label/category), so
 *                          the agent can resolve "logins", "plugin changes" etc.
 *                          into the event ids wpal-query-events filters on.
 *
 * All reads go through WSAL's own public API:
 *   WSAL\Entities\Occurrences_Entity  (get_table_name, get_connection, load_query,
 *                                      get_alert_message)
 *   WSAL\Controllers\Alert_Manager    (get_alerts)
 * Queries are built with $wpdb->prepare via WSAL's own connection, exactly as
 * WSAL does internally. created_on is a unix timestamp in seconds (double).
 *
 * Coupled to WSAL's data layer (5.x). Registered only when WSAL is active.
 * NOT runtime-tested here.
 *
 * @package atarim-visual-collaboration
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class AVCF_WPAL_Events extends AVCF_Abilities_Base {

    const DEFAULT_LIMIT = 20;
    const MAX_LIMIT     = 100;

    const OCC_ENTITY   = '\\WSAL\\Entities\\Occurrences_Entity';
    const ALERT_MANAGER = '\\WSAL\\Controllers\\Alert_Manager';

    /** @var AVCF_WPAL_Detector */
    private $detector;

    public function __construct() {
        $this->detector = class_exists( 'AVCF_WPAL_Detector' ) ? new AVCF_WPAL_Detector() : null;
    }

    public function register() {
        if ( ! $this->is_available() ) {
            return;
        }
        $this->register_query_events();
        $this->register_event_summary();
        $this->register_event_types();
    }

    /* ---------------------------------------------------------------- helpers */

    private function is_available() {
        // WSAL present and its occurrences entity (reading API) is loadable.
        if ( $this->detector && method_exists( $this->detector, 'avcf_wpal_is_available' ) ) {
            if ( ! $this->detector->avcf_wpal_is_available() ) {
                return false;
            }
        }
        return class_exists( self::OCC_ENTITY );
    }

    private function occ_connection() {
        $entity = self::OCC_ENTITY;
        if ( ! class_exists( $entity ) || ! method_exists( $entity, 'get_connection' ) ) {
            return null;
        }
        return $entity::get_connection();
    }

    private function occ_table() {
        $entity = self::OCC_ENTITY;
        return $entity::get_table_name();
    }

    private function clamp_limit( $input ) {
        $l = isset( $input['limit'] ) ? (int) $input['limit'] : self::DEFAULT_LIMIT;
        if ( $l < 1 ) {
            $l = self::DEFAULT_LIMIT;
        }
        return min( $l, self::MAX_LIMIT );
    }

    /**
     * Resolve a time window (seconds, as created_on is stored) from inputs:
     * hours (rolling), or explicit from/to unix timestamps. Returns [from, to].
     */
    private function time_window( $input ) {
        $now = time();
        if ( isset( $input['from'] ) || isset( $input['to'] ) ) {
            $from = isset( $input['from'] ) ? (int) $input['from'] : 0;
            $to   = isset( $input['to'] ) ? (int) $input['to'] : $now;
            return array( $from, $to );
        }
        $hours = isset( $input['hours'] ) ? (int) $input['hours'] : 24;
        if ( $hours < 1 ) {
            $hours = 24;
        }
        $hours = min( $hours, 24 * 366 );
        return array( $now - ( $hours * 3600 ), $now );
    }

    /** Map a raw occurrence row to a readable event record. */
    private function format_event( $row ) {
        $entity  = self::OCC_ENTITY;
        $message = '';
        if ( method_exists( $entity, 'get_alert_message' ) ) {
            $message = (string) $entity::get_alert_message( $row );
        }
        $created = isset( $row['created_on'] ) ? (float) $row['created_on'] : 0;
        return array(
            'id'          => isset( $row['id'] ) ? (int) $row['id'] : ( isset( $row['occurrence_id'] ) ? (int) $row['occurrence_id'] : 0 ),
            'event_id'    => isset( $row['alert_id'] ) ? (int) $row['alert_id'] : 0,
            'message'     => $message,
            'username'    => isset( $row['username'] ) ? (string) $row['username'] : '',
            'user_id'     => isset( $row['user_id'] ) ? (int) $row['user_id'] : 0,
            'ip'          => isset( $row['client_ip'] ) ? (string) $row['client_ip'] : '',
            'object_type' => isset( $row['object_type'] ) ? (string) $row['object_type'] : ( isset( $row['object'] ) ? (string) $row['object'] : '' ),
            'event_type'  => isset( $row['event_type'] ) ? (string) $row['event_type'] : '',
            'when'        => (int) $created,
            'when_iso'    => $created ? gmdate( 'c', (int) $created ) : '',
        );
    }

    private function ro_meta() {
        return array(
            'mcp' => array( 'public' => true, 'type' => 'tool' ),
            'annotations' => array( 'readonly' => true, 'destructive' => false, 'idempotent' => true ),
        );
    }

    /* -------------------------------------------------------------- abilities */

    private function register_query_events() {
        $self = $this;
        wp_register_ability( 'atarim/wpal-query-events', array(
            'label'        => 'Query Activity Log Events',
            'category'     => 'atarim',
            'description'  => 'Read individual WP Activity Log events, newest first, with the human-readable message, who made the change (username/user id), when (unix + ISO time), the IP and object type. Filter by time (hours for a rolling window, or from/to unix timestamps), user (user_id or username), event id (one or several - use wpal-event-types to find the ids for a category like logins or plugin changes), object type, and IP. Read-only.',
            'input_schema' => array(
                'type' => 'object',
                'properties' => array(
                    'hours'       => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'Rolling window in hours (default 24). Ignored if from/to given.' ),
                    'from'        => array( 'type' => 'integer', 'description' => 'Start unix timestamp (seconds).' ),
                    'to'          => array( 'type' => 'integer', 'description' => 'End unix timestamp (seconds).' ),
                    'user_id'     => array( 'type' => 'integer', 'description' => 'Filter to one user id.' ),
                    'username'    => array( 'type' => 'string', 'description' => 'Filter to one username.' ),
                    'event_ids'   => array( 'type' => 'array', 'items' => array( 'type' => 'integer' ), 'description' => 'Filter to these WSAL event ids.' ),
                    'object_type' => array( 'type' => 'string', 'description' => 'Filter by object type (e.g. post, user, plugin).' ),
                    'ip'          => array( 'type' => 'string', 'description' => 'Filter by client IP.' ),
                    'limit'       => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'description' => 'Max events (default 20, max 100).' ),
                ),
                'additionalProperties' => false,
            ),
            'output_schema' => array(
                'type' => 'object',
                'properties' => array(
                    'success' => array( 'type' => 'boolean' ),
                    'count'   => array( 'type' => 'integer' ),
                    'events'  => array( 'type' => 'array', 'items' => array( 'type' => 'object' ) ),
                    'message' => array( 'type' => 'string' ),
                ),
                'required' => array( 'success', 'events', 'message' ),
            ),
            'execute_callback' => function ( $input = array() ) use ( $self ) {
                return $self->do_query_events( is_array( $input ) ? $input : array() );
            },
            'permission_callback' => function () { return current_user_can( 'manage_options' ); },
            'meta' => $this->ro_meta(),
        ) );
    }

    public function do_query_events( $input ) {
        $db = $this->occ_connection();
        if ( null === $db ) {
            return array( 'success' => false, 'events' => array(), 'message' => 'Activity log is not available.' );
        }
        $table = $this->occ_table();
        $limit = $this->clamp_limit( $input );
        list( $from, $to ) = $this->time_window( $input );

        $where  = array( 'created_on >= %d', 'created_on <= %d' );
        $params = array( $from, $to );

        if ( isset( $input['user_id'] ) ) {
            $where[]  = 'user_id = %d';
            $params[] = (int) $input['user_id'];
        }
        if ( ! empty( $input['username'] ) ) {
            $where[]  = 'username = %s';
            $params[] = (string) $input['username'];
        }
        if ( ! empty( $input['object_type'] ) ) {
            $where[]  = 'object_type = %s';
            $params[] = (string) $input['object_type'];
        }
        if ( ! empty( $input['ip'] ) ) {
            $where[]  = 'client_ip = %s';
            $params[] = (string) $input['ip'];
        }
        if ( ! empty( $input['event_ids'] ) && is_array( $input['event_ids'] ) ) {
            $ids = array_values( array_filter( array_map( 'intval', $input['event_ids'] ) ) );
            if ( $ids ) {
                $where[] = 'alert_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')';
                foreach ( $ids as $id ) {
                    $params[] = $id;
                }
            }
        }

        $sql = 'SELECT * FROM ' . $table . ' WHERE ' . implode( ' AND ', $where )
            . ' ORDER BY created_on DESC LIMIT %d';
        $params[] = $limit;

        $prepared = $db->prepare( $sql, $params );
        $entity   = self::OCC_ENTITY;
        $rows     = $entity::load_query( $prepared );
        if ( ! is_array( $rows ) ) {
            $rows = array();
        }

        // Attach each event's metadata (meta_values) so get_alert_message can
        // resolve the human-readable message. Without this it returns ''.
        // get_multi_meta_array takes the rows by reference, re-keys by id and
        // returns them; it needs each row to have an 'id'.
        if ( $rows && method_exists( $entity, 'get_multi_meta_array' ) ) {
            $rows = $entity::get_multi_meta_array( $rows );
            if ( ! is_array( $rows ) ) {
                $rows = array();
            }
        }

        $events = array();
        foreach ( $rows as $row ) {
            $events[] = $this->format_event( $row );
        }

        return array(
            'success' => true,
            'count'   => count( $events ),
            'events'  => $events,
            'message' => sprintf( '%d event(s) returned.', count( $events ) ),
        );
    }

    private function register_event_summary() {
        $self = $this;
        wp_register_ability( 'atarim/wpal-event-summary', array(
            'label'        => 'Activity Log Summary',
            'category'     => 'atarim',
            'description'  => 'Summarise WP Activity Log events over a period (default last 24 hours, or set hours / from-to): the total number of events, and a breakdown by event id and by user. For a site care report. Read-only.',
            'input_schema' => array(
                'type' => 'object',
                'properties' => array(
                    'hours' => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'Rolling window in hours (default 24). Ignored if from/to given.' ),
                    'from'  => array( 'type' => 'integer', 'description' => 'Start unix timestamp (seconds).' ),
                    'to'    => array( 'type' => 'integer', 'description' => 'End unix timestamp (seconds).' ),
                ),
                'additionalProperties' => false,
            ),
            'output_schema' => array(
                'type' => 'object',
                'properties' => array(
                    'success'      => array( 'type' => 'boolean' ),
                    'period_from'  => array( 'type' => 'integer' ),
                    'period_to'    => array( 'type' => 'integer' ),
                    'total'        => array( 'type' => 'integer' ),
                    'by_event'     => array( 'type' => 'array', 'items' => array( 'type' => 'object' ) ),
                    'by_user'      => array( 'type' => 'array', 'items' => array( 'type' => 'object' ) ),
                    'message'      => array( 'type' => 'string' ),
                ),
                'required' => array( 'success', 'total', 'message' ),
            ),
            'execute_callback' => function ( $input = array() ) use ( $self ) {
                return $self->do_event_summary( is_array( $input ) ? $input : array() );
            },
            'permission_callback' => function () { return current_user_can( 'manage_options' ); },
            'meta' => $this->ro_meta(),
        ) );
    }

    public function do_event_summary( $input ) {
        $db = $this->occ_connection();
        if ( null === $db ) {
            return array( 'success' => false, 'total' => 0, 'message' => 'Activity log is not available.' );
        }
        $table = $this->occ_table();
        list( $from, $to ) = $this->time_window( $input );
        $entity = self::OCC_ENTITY;

        $total = (int) $db->get_var( $db->prepare(
            'SELECT COUNT(*) FROM ' . $table . ' WHERE created_on >= %d AND created_on <= %d',
            $from, $to
        ) );

        $by_event = array();
        $rows = $entity::load_query( $db->prepare(
            'SELECT alert_id, COUNT(*) AS c FROM ' . $table
            . ' WHERE created_on >= %d AND created_on <= %d GROUP BY alert_id ORDER BY c DESC LIMIT %d',
            $from, $to, 50
        ) );
        if ( is_array( $rows ) ) {
            foreach ( $rows as $r ) {
                $by_event[] = array(
                    'event_id' => (int) $r['alert_id'],
                    'label'    => $this->event_label( (int) $r['alert_id'] ),
                    'count'    => (int) $r['c'],
                );
            }
        }

        $by_user = array();
        $urows = $entity::load_query( $db->prepare(
            'SELECT user_id, username, COUNT(*) AS c FROM ' . $table
            . ' WHERE created_on >= %d AND created_on <= %d GROUP BY user_id, username ORDER BY c DESC LIMIT %d',
            $from, $to, 50
        ) );
        if ( is_array( $urows ) ) {
            foreach ( $urows as $r ) {
                $by_user[] = array(
                    'user_id'  => (int) $r['user_id'],
                    'username' => (string) $r['username'],
                    'count'    => (int) $r['c'],
                );
            }
        }

        return array(
            'success'     => true,
            'period_from' => $from,
            'period_to'   => $to,
            'total'       => $total,
            'by_event'    => $by_event,
            'by_user'     => $by_user,
            'message'     => sprintf( '%d event(s) in the period.', $total ),
        );
    }

    private function register_event_types() {
        $self = $this;
        wp_register_ability( 'atarim/wpal-event-types', array(
            'label'        => 'Activity Log Event Types',
            'category'     => 'atarim',
            'description'  => 'List the WP Activity Log event-type catalogue: each event id with its short description, category and severity. Use this to find the event ids to pass to wpal-query-events (e.g. which ids are logins or plugin/theme changes). Optionally filter by a text search on the description/category. Read-only.',
            'input_schema' => array(
                'type' => 'object',
                'properties' => array(
                    'search' => array( 'type' => 'string', 'description' => 'Case-insensitive text to match against the description or category.' ),
                ),
                'additionalProperties' => false,
            ),
            'output_schema' => array(
                'type' => 'object',
                'properties' => array(
                    'success' => array( 'type' => 'boolean' ),
                    'count'   => array( 'type' => 'integer' ),
                    'types'   => array( 'type' => 'array', 'items' => array( 'type' => 'object' ) ),
                    'message' => array( 'type' => 'string' ),
                ),
                'required' => array( 'success', 'types', 'message' ),
            ),
            'execute_callback' => function ( $input = array() ) use ( $self ) {
                return $self->do_event_types( is_array( $input ) ? $input : array() );
            },
            'permission_callback' => function () { return current_user_can( 'manage_options' ); },
            'meta' => $this->ro_meta(),
        ) );
    }

    public function do_event_types( $input ) {
        $alerts = $this->all_alerts();
        if ( empty( $alerts ) ) {
            return array( 'success' => true, 'count' => 0, 'types' => array(), 'message' => 'No event catalogue available.' );
        }
        $search = isset( $input['search'] ) ? strtolower( trim( (string) $input['search'] ) ) : '';
        $types  = array();
        foreach ( $alerts as $code => $a ) {
            $desc     = isset( $a['desc'] ) ? (string) $a['desc'] : '';
            $category = isset( $a['category'] ) ? (string) $a['category'] : '';
            if ( $search !== '' ) {
                $hay = strtolower( $desc . ' ' . $category . ' ' . ( isset( $a['subcategory'] ) ? $a['subcategory'] : '' ) );
                if ( strpos( $hay, $search ) === false ) {
                    continue;
                }
            }
            $types[] = array(
                'event_id'    => (int) $code,
                'description' => $desc,
                'category'    => $category,
                'subcategory' => isset( $a['subcategory'] ) ? (string) $a['subcategory'] : '',
                'severity'    => isset( $a['severity'] ) ? $a['severity'] : null,
            );
        }
        return array(
            'success' => true,
            'count'   => count( $types ),
            'types'   => $types,
            'message' => sprintf( '%d event type(s).', count( $types ) ),
        );
    }

    private function all_alerts() {
        $mgr = self::ALERT_MANAGER;
        if ( class_exists( $mgr ) && method_exists( $mgr, 'get_alerts' ) ) {
            $alerts = $mgr::get_alerts();
            if ( is_array( $alerts ) ) {
                return $alerts;
            }
        }
        return array();
    }

    private function event_label( $code ) {
        $alerts = $this->all_alerts();
        if ( isset( $alerts[ $code ]['desc'] ) ) {
            return (string) $alerts[ $code ]['desc'];
        }
        return '';
    }
}
