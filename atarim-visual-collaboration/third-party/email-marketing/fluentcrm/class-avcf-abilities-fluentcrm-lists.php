<?php
/**
 * FluentCRM mailing list health abilities.
 *
 * Reads FluentCRM's own tables (fc_subscribers, fc_lists, fc_subscriber_pivot,
 * fc_subscriber_meta, fc_campaign_emails) with bounded aggregate queries, and
 * changes a contact's status through FluentCRM's Subscriber::updateStatus()
 * so its status-change hooks fire.
 *
 * @package atarim-visual-collaboration
 */

if ( ! defined('ABSPATH') ) {
    exit;
}

class AVCF_Abilities_FluentCRM_Lists extends AVCF_Abilities_Email_List {

    const LIST_TYPE = 'FluentCrm\App\Models\Lists';

    protected function avcf_slug() {
        return 'fluentcrm';
    }

    protected function avcf_plugin_name() {
        return 'FluentCRM';
    }

    /**
     * @return string[]
     */
    protected function avcf_statuses() {
        return function_exists( 'fluentcrm_subscriber_statuses' )
            ? array_values( (array) fluentcrm_subscriber_statuses() )
            : [ 'subscribed', 'pending', 'unsubscribed', 'transactional', 'bounced', 'complained', 'spammed' ];
    }

    /**
     * @param string $name
     * @return string
     */
    protected function avcf_table( $name ) {
        global $wpdb;

        return $wpdb->prefix . $name;
    }

    /**
     * Subscribed contacts sent at least one email since $since who opened none.
     *
     * @param string $since
     * @return string
     */
    protected function avcf_never_opened_sql( $since ) {
        global $wpdb;
        $emails = $this->avcf_table( 'fc_campaign_emails' );
        $subs   = $this->avcf_table( 'fc_subscribers' );

        return $wpdb->prepare(
            "SELECT ce.subscriber_id FROM {$emails} ce
             JOIN {$subs} s ON s.id = ce.subscriber_id AND s.status = 'subscribed'
             WHERE ce.status = 'sent' AND COALESCE(ce.scheduled_at, ce.created_at) >= %s
             GROUP BY ce.subscriber_id HAVING MAX(ce.is_open) = 0",
            $since
        );
    }

    /**
     * @param int $days
     * @return array
     */
    protected function avcf_health( $days ) {
        global $wpdb;
        $subs     = $this->avcf_table( 'fc_subscribers' );
        $pivot    = $this->avcf_table( 'fc_subscriber_pivot' );
        $meta     = $this->avcf_table( 'fc_subscriber_meta' );
        $statuses = $this->avcf_statuses();
        $never    = $this->avcf_never_opened_sql( gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) );
        $soft     = "SELECT DISTINCT subscriber_id FROM {$meta} WHERE `key` = '_soft_bounce_count' AND CAST(`value` AS UNSIGNED) > 0";

        $all = $this->avcf_fold_counts(
            $wpdb->get_results( "SELECT 'all' AS k, status, COUNT(*) AS n FROM {$subs} GROUP BY status", ARRAY_A ),
            $statuses
        )['all'] ?? array_fill_keys( $statuses, 0 );

        $per_list = $this->avcf_fold_counts(
            $wpdb->get_results( $wpdb->prepare(
                "SELECT p.object_id AS k, s.status, COUNT(*) AS n FROM {$pivot} p JOIN {$subs} s ON s.id = p.subscriber_id WHERE p.object_type = %s GROUP BY p.object_id, s.status",
                self::LIST_TYPE
            ), ARRAY_A ),
            $statuses
        );
        $soft_by_list  = $this->avcf_count_by_list( $soft );
        $never_by_list = $this->avcf_count_by_list( $never );

        $lists = [];
        foreach ( $wpdb->get_results( 'SELECT id, title FROM ' . $this->avcf_table( 'fc_lists' ) . ' ORDER BY id', ARRAY_A ) as $list ) {
            $counts  = $per_list[ (string) $list['id'] ] ?? array_fill_keys( $statuses, 0 );
            $lists[] = array_merge(
                [ 'id' => (int) $list['id'], 'name' => (string) $list['title'], 'total' => array_sum( $counts ) ],
                $counts,
                [ 'soft_bounced' => $soft_by_list[ (string) $list['id'] ] ?? 0, 'never_opened' => $never_by_list[ (string) $list['id'] ] ?? 0 ]
            );
        }

        return [
            'statuses' => $statuses,
            'all'      => array_merge(
                [ 'total' => array_sum( $all ) ],
                $all,
                [
                    'soft_bounced' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM ({$soft}) t" ),
                    'never_opened' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM ({$never}) t" ),
                ]
            ),
            'lists'    => $lists,
        ];
    }

    /**
     * @param string $subscriber_ids_sql A query selecting subscriber_id.
     * @return array<string,int>
     */
    protected function avcf_count_by_list( $subscriber_ids_sql ) {
        global $wpdb;
        $pivot = $this->avcf_table( 'fc_subscriber_pivot' );
        $rows  = $wpdb->get_results( $wpdb->prepare(
            "SELECT p.object_id AS k, COUNT(*) AS n FROM ({$subscriber_ids_sql}) t JOIN {$pivot} p ON p.subscriber_id = t.subscriber_id AND p.object_type = %s GROUP BY p.object_id",
            self::LIST_TYPE
        ), ARRAY_A );

        return array_column( array_map( function( $row ) { return [ (string) $row['k'], (int) $row['n'] ]; }, $rows ), 1, 0 );
    }

    protected function avcf_contacts( $set, $days, $list_id, $limit ) {
        global $wpdb;
        $subs  = $this->avcf_table( 'fc_subscribers' );
        $pivot = $this->avcf_table( 'fc_subscriber_pivot' );
        $meta  = $this->avcf_table( 'fc_subscriber_meta' );

        switch ( $set ) {
            case 'never_opened':
                $ids = $this->avcf_never_opened_sql( gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) );
                break;
            case 'soft_bounced':
                $ids = "SELECT DISTINCT subscriber_id FROM {$meta} WHERE `key` = '_soft_bounce_count' AND CAST(`value` AS UNSIGNED) > 0";
                break;
            default:
                $ids = $wpdb->prepare( "SELECT id AS subscriber_id FROM {$subs} WHERE status = %s", $set );
        }

        $in_list = $list_id === null ? '' : $wpdb->prepare(
            " JOIN {$pivot} p ON p.subscriber_id = s.id AND p.object_type = %s AND p.object_id = %d",
            self::LIST_TYPE,
            $list_id
        );

        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT s.id, s.email, s.status FROM ({$ids}) t JOIN {$subs} s ON s.id = t.subscriber_id{$in_list} ORDER BY s.id LIMIT %d",
            $limit
        ), ARRAY_A );

        return array_map( function( $row ) {
            return [ 'id' => (int) $row['id'], 'email' => (string) $row['email'], 'status' => (string) $row['status'] ];
        }, $rows );
    }

    protected function avcf_status_of( $id ) {
        global $wpdb;
        $status = $wpdb->get_var( $wpdb->prepare( 'SELECT status FROM ' . $this->avcf_table( 'fc_subscribers' ) . ' WHERE id = %d', $id ) );

        return $status === null ? null : (string) $status;
    }

    protected function avcf_set_status( $id, $status ) {
        $subscriber = \FluentCrm\App\Models\Subscriber::find( $id );
        if ( ! $subscriber ) {
            throw new \RuntimeException( 'not found' );
        }
        $subscriber->updateStatus( $status );
    }
}
