<?php
/**
 * Wordfence Security — MCP abilities.
 *
 * Read-only reporting of Wordfence firewall, scan and blocking data, for site
 * care reports and security review. All reads go through Wordfence's own public
 * config getter (wfConfig::get) and its data tables (wfHits, wfBlocks7,
 * wfIssues, wfBlockedIPLog), with IPs converted via wfUtils::inet_ntop. No
 * Wordfence setting is changed. 2FA/login-security is intentionally not here
 * (already exposed by atarim/get-2fa-status).
 *
 * Coupled to Wordfence's data layer (9.x). Registered only when Wordfence is
 * active. NOT runtime-tested here.
 *
 * @package atarim-visual-collaboration
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class AVCF_Abilities_Wordfence extends AVCF_Abilities_Base {

    const DEFAULT_PERIOD_DAYS = 30;
    const MAX_ROWS            = 100;

    /** @var AVCF_Wordfence_Detector */
    private $detector;

    public function __construct() {
        $this->detector = new AVCF_Wordfence_Detector();
    }

    public function register() {
        if ( ! $this->detector->avcf_wordfence_is_available() ) {
            return;
        }
        $this->register_firewall_status();
        $this->register_blocked_activity();
        $this->register_scan_status();
        $this->register_scan_issues();
        $this->register_blocked_ips();
        $this->register_live_traffic_summary();
        $this->register_security_overview();
    }

    /* ---------------------------------------------------------------- helpers */

    private function cfg( $key, $default = null ) {
        if ( ! class_exists( 'wfConfig' ) ) {
            return $default;
        }
        $val = wfConfig::get( $key, $default );
        return ( null === $val ) ? $default : $val;
    }

    /** Normalise the WAF status config into a readable state. */
    private function firewall_state() {
        $waf = (string) $this->cfg( 'wafStatus', '' );
        if ( in_array( $waf, [ 'enabled', 'learning-mode', 'disabled' ], true ) ) {
            return $waf;
        }
        // Fall back to the firewallEnabled flag if wafStatus is unset.
        return $this->cfg( 'firewallEnabled' ) ? 'enabled' : 'disabled';
    }

    /** Clamp a caller-supplied period to a sane day count. */
    private function period_days( $input ) {
        $d = isset( $input['days'] ) ? (int) $input['days'] : self::DEFAULT_PERIOD_DAYS;
        if ( $d < 1 ) {
            $d = self::DEFAULT_PERIOD_DAYS;
        }
        return min( $d, 365 );
    }

    private function wfdb() {
        return class_exists( 'wfDB' ) ? new wfDB() : null;
    }

    /** Readable IP from Wordfence's binary(16) storage. */
    private function ip_to_string( $binary ) {
        if ( class_exists( 'wfUtils' ) && method_exists( 'wfUtils', 'inet_ntop' ) ) {
            $s = @wfUtils::inet_ntop( $binary );
            if ( is_string( $s ) && $s !== '' ) {
                return $s;
            }
        }
        return '';
    }

    private function severity_label( $severity ) {
        $s = (int) $severity;
        if ( $s >= 100 ) { return 'critical'; }
        if ( $s >= 75 )  { return 'high'; }
        if ( $s >= 50 )  { return 'medium'; }
        if ( $s >= 25 )  { return 'low'; }
        return 'none';
    }

    private function ro_meta() {
        return [
            'mcp' => [ 'public' => true, 'type' => 'tool' ],
            'annotations' => [ 'readonly' => true, 'destructive' => false, 'idempotent' => true ],
        ];
    }

    private function period_days_schema() {
        return [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 365, 'description' => 'Reporting period in days. Default 30.' ];
    }

    /** Count blocked hits in wfHits over the last N days. */
    private function count_blocked_hits( $days ) {
        $db = $this->wfdb();
        if ( null === $db ) {
            return null;
        }
        $table     = wfDB::networkTable( 'wfHits' );
        $threshold = microtime( true ) - ( $days * 86400 );
        $count     = $db->querySingle(
            "SELECT COUNT(*) FROM {$table} WHERE ctime > %f AND action LIKE %s",
            sprintf( '%.6f', $threshold ),
            'blocked:%'
        );
        return ( null === $count ) ? null : (int) $count;
    }

    /* -------------------------------------------------------------- abilities */

    private function register_firewall_status() {
        $self = $this;
        wp_register_ability( 'atarim/wordfence-firewall-status', [
            'label'        => 'Wordfence Firewall Status',
            'category'     => 'atarim',
            'description'  => 'Report the Wordfence Web Application Firewall (WAF) state: enabled, learning-mode or disabled, plus whether the firewall is turned on and the installed Wordfence version. Read-only.',
            'input_schema' => [ 'type' => 'object', 'properties' => [], 'additionalProperties' => false ],
            'output_schema'=> [
                'type' => 'object',
                'properties' => [
                    'success'          => [ 'type' => 'boolean' ],
                    'firewall_status'  => [ 'type' => 'string', 'description' => 'enabled | learning-mode | disabled' ],
                    'firewall_enabled' => [ 'type' => 'boolean' ],
                    'version'          => [ 'type' => 'string' ],
                    'message'          => [ 'type' => 'string' ],
                ],
                'required' => [ 'success', 'firewall_status', 'message' ],
            ],
            'execute_callback' => function( $input = [] ) use ( $self ) {
                return [
                    'success'          => true,
                    'firewall_status'  => $self->firewall_state_public(),
                    'firewall_enabled' => (bool) $self->cfg_public( 'firewallEnabled' ),
                    'version'          => $self->detector_version(),
                    'message'          => 'OK.',
                ];
            },
            'permission_callback' => function() { return current_user_can( 'manage_options' ); },
            'meta' => $this->ro_meta(),
        ] );
    }

    private function register_blocked_activity() {
        $self = $this;
        wp_register_ability( 'atarim/wordfence-blocked-activity', [
            'label'        => 'Wordfence Blocked Activity',
            'category'     => 'atarim',
            'description'  => 'Report how many requests Wordfence blocked over a period (default 30 days): the total blocked count, for use in a site care report. Read-only.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [ 'days' => $this->period_days_schema() ],
                'additionalProperties' => false,
            ],
            'output_schema'=> [
                'type' => 'object',
                'properties' => [
                    'success'       => [ 'type' => 'boolean' ],
                    'period_days'   => [ 'type' => 'integer' ],
                    'blocked_count' => [ 'type' => [ 'integer', 'null' ], 'description' => 'Requests blocked in the period, or null if unavailable.' ],
                    'message'       => [ 'type' => 'string' ],
                ],
                'required' => [ 'success', 'period_days', 'message' ],
            ],
            'execute_callback' => function( $input = [] ) use ( $self ) {
                $days  = $self->period_days_public( is_array( $input ) ? $input : [] );
                $count = $self->count_blocked_hits_public( $days );
                return [
                    'success'       => true,
                    'period_days'   => $days,
                    'blocked_count' => $count,
                    'message'       => ( null === $count ) ? 'Blocked count unavailable.' : sprintf( '%d request(s) blocked in the last %d day(s).', $count, $days ),
                ];
            },
            'permission_callback' => function() { return current_user_can( 'manage_options' ); },
            'meta' => $this->ro_meta(),
        ] );
    }

    private function register_scan_status() {
        $self = $this;
        wp_register_ability( 'atarim/wordfence-scan-status', [
            'label'        => 'Wordfence Scan Status',
            'category'     => 'atarim',
            'description'  => 'Report the Wordfence malware/vulnerability scan state: when the last scan completed and how many issues it found, grouped by severity (critical/high/medium/low). Use wordfence-scan-issues for the individual findings. Read-only.',
            'input_schema' => [ 'type' => 'object', 'properties' => [], 'additionalProperties' => false ],
            'output_schema'=> [
                'type' => 'object',
                'properties' => [
                    'success'              => [ 'type' => 'boolean' ],
                    'last_scan_completed'  => [ 'type' => [ 'integer', 'null' ], 'description' => 'Unix timestamp, or null if never run.' ],
                    'issue_counts'         => [ 'type' => 'object', 'description' => 'Counts of new issues by severity label.' ],
                    'total_new_issues'     => [ 'type' => 'integer' ],
                    'message'              => [ 'type' => 'string' ],
                ],
                'required' => [ 'success', 'message' ],
            ],
            'execute_callback' => function( $input = [] ) use ( $self ) {
                $last    = $self->cfg_public( 'lastScanCompleted' );
                $last    = ( is_numeric( $last ) ) ? (int) $last : null;
                $counts  = $self->scan_issue_counts();
                $total   = array_sum( $counts );
                return [
                    'success'             => true,
                    'last_scan_completed' => $last,
                    'issue_counts'        => $counts,
                    'total_new_issues'    => $total,
                    'message'             => ( null === $last ) ? 'No completed scan found.' : sprintf( '%d new issue(s) from the last scan.', $total ),
                ];
            },
            'permission_callback' => function() { return current_user_can( 'manage_options' ); },
            'meta' => $this->ro_meta(),
        ] );
    }

    private function register_scan_issues() {
        $self = $this;
        wp_register_ability( 'atarim/wordfence-scan-issues', [
            'label'        => 'Wordfence Scan Issues',
            'category'     => 'atarim',
            'description'  => 'List the individual new issues Wordfence found in its last scan: type, severity, short name and when detected. Returns up to 100, newest first. Read-only.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [ 'limit' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'description' => 'Max issues to return. Default 100.' ] ],
                'additionalProperties' => false,
            ],
            'output_schema'=> [
                'type' => 'object',
                'properties' => [
                    'success' => [ 'type' => 'boolean' ],
                    'issues'  => [ 'type' => 'array', 'items' => [ 'type' => 'object' ] ],
                    'message' => [ 'type' => 'string' ],
                ],
                'required' => [ 'success', 'issues', 'message' ],
            ],
            'execute_callback' => function( $input = [] ) use ( $self ) {
                $limit  = isset( $input['limit'] ) ? max( 1, min( 100, (int) $input['limit'] ) ) : 100;
                $issues = $self->scan_issues_list( $limit );
                return [
                    'success' => true,
                    'issues'  => $issues,
                    'message' => sprintf( '%d issue(s) returned.', count( $issues ) ),
                ];
            },
            'permission_callback' => function() { return current_user_can( 'manage_options' ); },
            'meta' => $this->ro_meta(),
        ] );
    }

    private function register_blocked_ips() {
        $self = $this;
        wp_register_ability( 'atarim/wordfence-blocked-ips', [
            'label'        => 'Wordfence Blocked IPs',
            'category'     => 'atarim',
            'description'  => 'List IP addresses Wordfence is currently blocking: the IP, the block reason, how many hits it blocked, and when the block expires (0 = permanent). Returns up to 100, most recently blocked first. Read-only.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [ 'limit' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'description' => 'Max rows. Default 100.' ] ],
                'additionalProperties' => false,
            ],
            'output_schema'=> [
                'type' => 'object',
                'properties' => [
                    'success' => [ 'type' => 'boolean' ],
                    'blocks'  => [ 'type' => 'array', 'items' => [ 'type' => 'object' ] ],
                    'message' => [ 'type' => 'string' ],
                ],
                'required' => [ 'success', 'blocks', 'message' ],
            ],
            'execute_callback' => function( $input = [] ) use ( $self ) {
                $limit  = isset( $input['limit'] ) ? max( 1, min( 100, (int) $input['limit'] ) ) : 100;
                $blocks = $self->blocked_ips_list( $limit );
                return [
                    'success' => true,
                    'blocks'  => $blocks,
                    'message' => sprintf( '%d block(s) returned.', count( $blocks ) ),
                ];
            },
            'permission_callback' => function() { return current_user_can( 'manage_options' ); },
            'meta' => $this->ro_meta(),
        ] );
    }

    private function register_live_traffic_summary() {
        $self = $this;
        wp_register_ability( 'atarim/wordfence-live-traffic-summary', [
            'label'        => 'Wordfence Traffic Summary',
            'category'     => 'atarim',
            'description'  => 'Summarise recent Wordfence-logged traffic over a period (default 30 days): total logged hits and how many were blocked, for a site care report. Read-only.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [ 'days' => $this->period_days_schema() ],
                'additionalProperties' => false,
            ],
            'output_schema'=> [
                'type' => 'object',
                'properties' => [
                    'success'       => [ 'type' => 'boolean' ],
                    'period_days'   => [ 'type' => 'integer' ],
                    'total_hits'    => [ 'type' => [ 'integer', 'null' ] ],
                    'blocked_hits'  => [ 'type' => [ 'integer', 'null' ] ],
                    'message'       => [ 'type' => 'string' ],
                ],
                'required' => [ 'success', 'period_days', 'message' ],
            ],
            'execute_callback' => function( $input = [] ) use ( $self ) {
                $days    = $self->period_days_public( is_array( $input ) ? $input : [] );
                $totals  = $self->traffic_totals( $days );
                return [
                    'success'      => true,
                    'period_days'  => $days,
                    'total_hits'   => $totals['total'],
                    'blocked_hits' => $totals['blocked'],
                    'message'      => ( null === $totals['total'] ) ? 'Traffic data unavailable.' : sprintf( '%d hit(s) logged, %d blocked, in the last %d day(s).', $totals['total'], (int) $totals['blocked'], $days ),
                ];
            },
            'permission_callback' => function() { return current_user_can( 'manage_options' ); },
            'meta' => $this->ro_meta(),
        ] );
    }

    private function register_security_overview() {
        $self = $this;
        wp_register_ability( 'atarim/wordfence-security-overview', [
            'label'        => 'Wordfence Security Overview',
            'category'     => 'atarim',
            'description'  => 'A single roll-up of the Wordfence security posture for a site care report: firewall status, blocked requests in the period (default 30 days), last scan time and new-issue counts by severity. Read-only.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [ 'days' => $this->period_days_schema() ],
                'additionalProperties' => false,
            ],
            'output_schema'=> [
                'type' => 'object',
                'properties' => [
                    'success'         => [ 'type' => 'boolean' ],
                    'version'         => [ 'type' => 'string' ],
                    'firewall_status' => [ 'type' => 'string' ],
                    'period_days'     => [ 'type' => 'integer' ],
                    'blocked_count'   => [ 'type' => [ 'integer', 'null' ] ],
                    'last_scan_completed' => [ 'type' => [ 'integer', 'null' ] ],
                    'issue_counts'    => [ 'type' => 'object' ],
                    'message'         => [ 'type' => 'string' ],
                ],
                'required' => [ 'success', 'firewall_status', 'message' ],
            ],
            'execute_callback' => function( $input = [] ) use ( $self ) {
                $days   = $self->period_days_public( is_array( $input ) ? $input : [] );
                $last   = $self->cfg_public( 'lastScanCompleted' );
                $last   = ( is_numeric( $last ) ) ? (int) $last : null;
                return [
                    'success'             => true,
                    'version'             => $self->detector_version(),
                    'firewall_status'     => $self->firewall_state_public(),
                    'period_days'         => $days,
                    'blocked_count'       => $self->count_blocked_hits_public( $days ),
                    'last_scan_completed' => $last,
                    'issue_counts'        => $self->scan_issue_counts(),
                    'message'             => 'OK.',
                ];
            },
            'permission_callback' => function() { return current_user_can( 'manage_options' ); },
            'meta' => $this->ro_meta(),
        ] );
    }

    /* ----------------------------------------------------- data readers */

    private function scan_issue_counts() {
        $counts = [ 'critical' => 0, 'high' => 0, 'medium' => 0, 'low' => 0 ];
        $db = $this->wfdb();
        if ( null === $db ) {
            return $counts;
        }
        $table = wfDB::networkTable( 'wfIssues' );
        $rows  = $db->querySelect( "SELECT severity, COUNT(*) AS c FROM {$table} WHERE status = 'new' GROUP BY severity" );
        if ( is_array( $rows ) ) {
            foreach ( $rows as $row ) {
                $label = $this->severity_label( $row['severity'] );
                if ( isset( $counts[ $label ] ) ) {
                    $counts[ $label ] += (int) $row['c'];
                }
            }
        }
        return $counts;
    }

    private function scan_issues_list( $limit ) {
        $out = [];
        $db = $this->wfdb();
        if ( null === $db ) {
            return $out;
        }
        $table = wfDB::networkTable( 'wfIssues' );
        $rows  = $db->querySelect( "SELECT type, severity, shortMsg, time FROM {$table} WHERE status = 'new' ORDER BY severity DESC, time DESC LIMIT %d", $limit );
        if ( is_array( $rows ) ) {
            foreach ( $rows as $row ) {
                $out[] = [
                    'type'        => (string) ( $row['type'] ?? '' ),
                    'severity'    => $this->severity_label( $row['severity'] ?? 0 ),
                    'description' => (string) ( $row['shortMsg'] ?? '' ),
                    'detected'    => (int) ( $row['time'] ?? 0 ),
                ];
            }
        }
        return $out;
    }

    private function blocked_ips_list( $limit ) {
        $out = [];
        $db = $this->wfdb();
        if ( null === $db ) {
            return $out;
        }
        $table = wfDB::networkTable( 'wfBlocks7' );
        $rows  = $db->querySelect( "SELECT IP, reason, blockedHits, blockedTime, expiration FROM {$table} ORDER BY blockedTime DESC LIMIT %d", $limit );
        if ( is_array( $rows ) ) {
            foreach ( $rows as $row ) {
                $out[] = [
                    'ip'           => $this->ip_to_string( $row['IP'] ?? '' ),
                    'reason'       => (string) ( $row['reason'] ?? '' ),
                    'blocked_hits' => (int) ( $row['blockedHits'] ?? 0 ),
                    'blocked_time' => (int) ( $row['blockedTime'] ?? 0 ),
                    'expiration'   => (int) ( $row['expiration'] ?? 0 ),
                ];
            }
        }
        return $out;
    }

    private function traffic_totals( $days ) {
        $result = [ 'total' => null, 'blocked' => null ];
        $db = $this->wfdb();
        if ( null === $db ) {
            return $result;
        }
        $table     = wfDB::networkTable( 'wfHits' );
        $threshold = sprintf( '%.6f', microtime( true ) - ( $days * 86400 ) );
        $total     = $db->querySingle( "SELECT COUNT(*) FROM {$table} WHERE ctime > %f", $threshold );
        $blocked   = $db->querySingle( "SELECT COUNT(*) FROM {$table} WHERE ctime > %f AND action LIKE %s", $threshold, 'blocked:%' );
        $result['total']   = ( null === $total ) ? null : (int) $total;
        $result['blocked'] = ( null === $blocked ) ? null : (int) $blocked;
        return $result;
    }

    /* Public shims for closures. */
    public function cfg_public( $key, $default = null ) { return $this->cfg( $key, $default ); }
    public function firewall_state_public() { return $this->firewall_state(); }
    public function period_days_public( $input ) { return $this->period_days( $input ); }
    public function count_blocked_hits_public( $days ) { return $this->count_blocked_hits( $days ); }
    public function detector_version() { return $this->detector->avcf_wordfence_version(); }
}
