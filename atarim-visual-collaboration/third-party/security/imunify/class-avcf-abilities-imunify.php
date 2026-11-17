<?php
/**
 * Imunify Security — MCP abilities.
 *
 * Read-only reporting of Imunify's bot-protection / WAF traffic (blocked,
 * rate-limited and allowed request counts over a period), for site care
 * reports. Reads through Imunify's own public classes:
 *   CloudLinux\Imunify\App\Bot\HourlyStatsStorage  (the in-WP hourly rollup table)
 *   CloudLinux\Imunify\App\Bot\BotTrafficStats     (verdict/total counters)
 * using their static factories only - no Imunify service is hand-constructed.
 *
 * Scan/malware data is intentionally NOT exposed here: it is reached through
 * Imunify's dependency-injected DataStore service, which has no supported
 * public accessor, so reading it would mean reconstructing Imunify's internal
 * wiring. That is deferred rather than built on assumptions.
 *
 * Coupled to Imunify's bot-stats classes (4.x). Registered only when Imunify is
 * active. NOT runtime-tested here.
 *
 * @package atarim-visual-collaboration
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class AVCF_Abilities_Imunify extends AVCF_Abilities_Base {

    const DEFAULT_PERIOD_DAYS = 30;

    const STATS_CLASS   = 'CloudLinux\\Imunify\\App\\Bot\\HourlyStatsStorage';
    const TRAFFIC_CLASS = 'CloudLinux\\Imunify\\App\\Bot\\BotTrafficStats';

    /** @var AVCF_Imunify_Detector */
    private $detector;

    public function __construct() {
        $this->detector = new AVCF_Imunify_Detector();
    }

    public function register() {
        if ( ! $this->detector->avcf_imunify_is_available() ) {
            return;
        }
        $this->register_firewall_status();
        $this->register_traffic_status();
        $this->register_security_overview();
    }

    /* ---------------------------------------------------------------- helpers */

    private function period_days( $input ) {
        $d = isset( $input['days'] ) ? (int) $input['days'] : self::DEFAULT_PERIOD_DAYS;
        if ( $d < 1 ) {
            $d = self::DEFAULT_PERIOD_DAYS;
        }
        return min( $d, 365 );
    }

    /**
     * Read bot-traffic counters for the last $days via Imunify's own classes.
     * Returns null when the stats backend is unavailable (no WP DB, class
     * missing, or no data yet), so callers can report "not available" cleanly.
     *
     * @return array|null { total, blocked, rate_limited, allowed }
     */
    private function traffic_counts( $days ) {
        if ( ! class_exists( self::STATS_CLASS ) || ! class_exists( self::TRAFFIC_CLASS ) ) {
            return null;
        }

        $storage_class = self::STATS_CLASS;
        $traffic_class = self::TRAFFIC_CLASS;

        if ( ! method_exists( $storage_class, 'forGlobalWpdb' )
            || ! method_exists( $storage_class, 'hourBucket' ) ) {
            return null;
        }

        $storage = $storage_class::forGlobalWpdb();
        if ( null === $storage || ! method_exists( $storage, 'fetchSince' ) ) {
            return null;
        }

        $newest = $storage_class::hourBucket( time() );
        $oldest = $storage_class::hourBucket( time() - ( $days * 86400 ) );

        $rows = $storage->fetchSince( $oldest, $newest );
        if ( ! is_array( $rows ) ) {
            $rows = [];
        }

        $stats    = new $traffic_class( $rows );
        $total    = method_exists( $stats, 'totalRequests' ) ? (int) $stats->totalRequests() : 0;
        $verdicts = method_exists( $stats, 'verdictCounters' ) ? (array) $stats->verdictCounters() : [];

        return [
            'total'        => $total,
            'blocked'      => isset( $verdicts['block'] ) ? (int) $verdicts['block'] : 0,
            'rate_limited' => isset( $verdicts['rate_limit'] ) ? (int) $verdicts['rate_limit'] : 0,
            'allowed'      => isset( $verdicts['allow'] ) ? (int) $verdicts['allow'] : 0,
        ];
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

    /* -------------------------------------------------------------- abilities */

    private function register_firewall_status() {
        $self = $this;
        wp_register_ability( 'atarim/imunify-firewall-status', [
            'label'        => 'Imunify Firewall Status',
            'category'     => 'atarim',
            'description'  => 'Report whether Imunify bot protection / firewall is active on this site and the installed Imunify plugin version. "active" here means Imunify is recording traffic (its stats backend is reachable). Read-only.',
            'input_schema' => [ 'type' => 'object', 'properties' => [], 'additionalProperties' => false ],
            'output_schema'=> [
                'type' => 'object',
                'properties' => [
                    'success' => [ 'type' => 'boolean' ],
                    'active'  => [ 'type' => 'boolean', 'description' => 'Whether Imunify traffic recording is available on this site.' ],
                    'version' => [ 'type' => 'string' ],
                    'message' => [ 'type' => 'string' ],
                ],
                'required' => [ 'success', 'active', 'message' ],
            ],
            'execute_callback' => function( $input = [] ) use ( $self ) {
                $counts = $self->traffic_counts_public( self::DEFAULT_PERIOD_DAYS );
                $active = ( null !== $counts );
                return [
                    'success' => true,
                    'active'  => $active,
                    'version' => $self->detector_version(),
                    'message' => $active ? 'Imunify is active and recording traffic.' : 'Imunify is installed but traffic data is not available on this site.',
                ];
            },
            'permission_callback' => function() { return current_user_can( 'manage_options' ); },
            'meta' => $this->ro_meta(),
        ] );
    }

    private function register_traffic_status() {
        $self = $this;
        wp_register_ability( 'atarim/imunify-traffic-status', [
            'label'        => 'Imunify Traffic Status',
            'category'     => 'atarim',
            'description'  => 'Report Imunify bot-protection traffic over a period (default 30 days): total recorded requests, how many were blocked, rate-limited and allowed. For a site care report firewall tile. Read-only.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [ 'days' => $this->period_days_schema() ],
                'additionalProperties' => false,
            ],
            'output_schema'=> [
                'type' => 'object',
                'properties' => [
                    'success'      => [ 'type' => 'boolean' ],
                    'available'    => [ 'type' => 'boolean' ],
                    'period_days'  => [ 'type' => 'integer' ],
                    'total'        => [ 'type' => [ 'integer', 'null' ] ],
                    'blocked'      => [ 'type' => [ 'integer', 'null' ] ],
                    'rate_limited' => [ 'type' => [ 'integer', 'null' ] ],
                    'allowed'      => [ 'type' => [ 'integer', 'null' ] ],
                    'message'      => [ 'type' => 'string' ],
                ],
                'required' => [ 'success', 'available', 'period_days', 'message' ],
            ],
            'execute_callback' => function( $input = [] ) use ( $self ) {
                $days   = $self->period_days_public( is_array( $input ) ? $input : [] );
                $counts = $self->traffic_counts_public( $days );
                if ( null === $counts ) {
                    return [
                        'success'     => true,
                        'available'   => false,
                        'period_days' => $days,
                        'total'       => null,
                        'blocked'     => null,
                        'rate_limited'=> null,
                        'allowed'     => null,
                        'message'     => 'Imunify traffic data is not available on this site.',
                    ];
                }
                return [
                    'success'      => true,
                    'available'    => true,
                    'period_days'  => $days,
                    'total'        => $counts['total'],
                    'blocked'      => $counts['blocked'],
                    'rate_limited' => $counts['rate_limited'],
                    'allowed'      => $counts['allowed'],
                    'message'      => sprintf( '%d request(s) recorded, %d blocked, in the last %d day(s).', $counts['total'], $counts['blocked'], $days ),
                ];
            },
            'permission_callback' => function() { return current_user_can( 'manage_options' ); },
            'meta' => $this->ro_meta(),
        ] );
    }

    private function register_security_overview() {
        $self = $this;
        wp_register_ability( 'atarim/imunify-security-overview', [
            'label'        => 'Imunify Security Overview',
            'category'     => 'atarim',
            'description'  => 'A single roll-up of Imunify for a site care report: whether it is active and its traffic over the period (default 30 days) - total, blocked, rate-limited and allowed requests. Read-only. (Malware scan data is not included; it requires Imunify server-level reporting.)',
            'input_schema' => [
                'type' => 'object',
                'properties' => [ 'days' => $this->period_days_schema() ],
                'additionalProperties' => false,
            ],
            'output_schema'=> [
                'type' => 'object',
                'properties' => [
                    'success'     => [ 'type' => 'boolean' ],
                    'active'      => [ 'type' => 'boolean' ],
                    'version'     => [ 'type' => 'string' ],
                    'period_days' => [ 'type' => 'integer' ],
                    'traffic'     => [ 'type' => [ 'object', 'null' ] ],
                    'message'     => [ 'type' => 'string' ],
                ],
                'required' => [ 'success', 'active', 'message' ],
            ],
            'execute_callback' => function( $input = [] ) use ( $self ) {
                $days   = $self->period_days_public( is_array( $input ) ? $input : [] );
                $counts = $self->traffic_counts_public( $days );
                return [
                    'success'     => true,
                    'active'      => ( null !== $counts ),
                    'version'     => $self->detector_version(),
                    'period_days' => $days,
                    'traffic'     => $counts,
                    'message'     => 'OK.',
                ];
            },
            'permission_callback' => function() { return current_user_can( 'manage_options' ); },
            'meta' => $this->ro_meta(),
        ] );
    }

    /* Public shims for closures. */
    public function traffic_counts_public( $days ) { return $this->traffic_counts( $days ); }
    public function period_days_public( $input ) { return $this->period_days( $input ); }
    public function detector_version() { return $this->detector->avcf_imunify_version(); }
}
