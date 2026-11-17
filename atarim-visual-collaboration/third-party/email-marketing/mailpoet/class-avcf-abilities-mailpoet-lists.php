<?php
/**
 * MailPoet mailing list health abilities.
 *
 * Reads MailPoet's own tables (mailpoet_subscribers, mailpoet_segments,
 * mailpoet_subscriber_segment, mailpoet_statistics_newsletters,
 * mailpoet_statistics_opens) with bounded aggregate queries. Unsubscribes
 * through MailPoet's public API (which records the unsubscribe and leaves the
 * lists); other statuses through MailPoet's own subscribers repository.
 * MailPoet tracks neither soft bounces nor complaints, so those are null.
 * "pending" is MailPoet's "unconfirmed".
 *
 * @package atarim-visual-collaboration
 */

if ( ! defined('ABSPATH') ) {
    exit;
}

class AVCF_Abilities_MailPoet_Lists extends AVCF_Abilities_Email_List {

    const STATUSES = [ 'subscribed', 'unconfirmed', 'unsubscribed', 'inactive', 'bounced' ];

    protected function avcf_slug() {
        return 'mailpoet';
    }

    protected function avcf_plugin_name() {
        return 'MailPoet';
    }

    /**
     * @param string $name
     * @return string
     */
    protected function avcf_table( $name ) {
        global $wpdb;

        return $wpdb->prefix . 'mailpoet_' . $name;
    }

    /**
     * Subscribed contacts sent at least one email since $since who opened nothing since.
     *
     * @param string $since
     * @return string
     */
    protected function avcf_never_opened_sql( $since ) {
        global $wpdb;
        $sent  = $this->avcf_table( 'statistics_newsletters' );
        $opens = $this->avcf_table( 'statistics_opens' );
        $subs  = $this->avcf_table( 'subscribers' );

        return $wpdb->prepare(
            "SELECT sn.subscriber_id FROM {$sent} sn
             JOIN {$subs} s ON s.id = sn.subscriber_id AND s.status = 'subscribed' AND s.deleted_at IS NULL
             WHERE sn.sent_at >= %s
               AND NOT EXISTS (SELECT 1 FROM {$opens} o WHERE o.subscriber_id = sn.subscriber_id AND o.created_at >= %s)
             GROUP BY sn.subscriber_id",
            $since,
            $since
        );
    }

    protected function avcf_health( $days ) {
        global $wpdb;
        $subs    = $this->avcf_table( 'subscribers' );
        $members = $this->avcf_table( 'subscriber_segment' );
        $never   = $this->avcf_never_opened_sql( gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) );

        $all = $this->avcf_fold_counts(
            $wpdb->get_results( "SELECT 'all' AS k, status, COUNT(*) AS n FROM {$subs} WHERE deleted_at IS NULL GROUP BY status", ARRAY_A ),
            self::STATUSES
        )['all'] ?? array_fill_keys( self::STATUSES, 0 );

        $per_list = $this->avcf_fold_counts(
            $wpdb->get_results(
                "SELECT ss.segment_id AS k, s.status, COUNT(*) AS n FROM {$members} ss JOIN {$subs} s ON s.id = ss.subscriber_id AND s.deleted_at IS NULL WHERE ss.status = 'subscribed' GROUP BY ss.segment_id, s.status",
                ARRAY_A
            ),
            self::STATUSES
        );

        $never_rows    = $wpdb->get_results( "SELECT ss.segment_id AS k, COUNT(*) AS n FROM ({$never}) t JOIN {$members} ss ON ss.subscriber_id = t.subscriber_id AND ss.status = 'subscribed' GROUP BY ss.segment_id", ARRAY_A );
        $never_by_list = array_column( array_map( function( $row ) { return [ (string) $row['k'], (int) $row['n'] ]; }, $never_rows ), 1, 0 );

        $lists = [];
        $rows  = $wpdb->get_results( 'SELECT id, name, type FROM ' . $this->avcf_table( 'segments' ) . " WHERE deleted_at IS NULL AND type <> 'dynamic' ORDER BY id", ARRAY_A );
        foreach ( $rows as $list ) {
            $counts  = $per_list[ (string) $list['id'] ] ?? array_fill_keys( self::STATUSES, 0 );
            $lists[] = array_merge(
                [ 'id' => (int) $list['id'], 'name' => (string) $list['name'], 'type' => (string) $list['type'], 'total' => array_sum( $counts ) ],
                $counts,
                [ 'soft_bounced' => null, 'complained' => null, 'never_opened' => $never_by_list[ (string) $list['id'] ] ?? 0 ]
            );
        }

        return [
            'statuses' => self::STATUSES,
            'all'      => array_merge(
                [ 'total' => array_sum( $all ) ],
                $all,
                [ 'soft_bounced' => null, 'complained' => null, 'never_opened' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM ({$never}) t" ) ]
            ),
            'lists'    => $lists,
        ];
    }

    protected function avcf_contacts( $set, $days, $list_id, $limit ) {
        global $wpdb;
        $subs    = $this->avcf_table( 'subscribers' );
        $members = $this->avcf_table( 'subscriber_segment' );

        if ( $set === 'soft_bounced' || $set === 'complained' ) {
            return null;
        }

        $ids = $set === 'never_opened'
            ? $this->avcf_never_opened_sql( gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) )
            : $wpdb->prepare( "SELECT id AS subscriber_id FROM {$subs} WHERE status = %s AND deleted_at IS NULL", $set );

        $in_list = $list_id === null ? '' : $wpdb->prepare(
            " JOIN {$members} ss ON ss.subscriber_id = s.id AND ss.status = 'subscribed' AND ss.segment_id = %d",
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
        $status = $wpdb->get_var( $wpdb->prepare( 'SELECT status FROM ' . $this->avcf_table( 'subscribers' ) . ' WHERE id = %d AND deleted_at IS NULL', $id ) );

        return $status === null ? null : (string) $status;
    }

    protected function avcf_target_status( $status ) {
        return $status === 'pending' ? 'unconfirmed' : $status;
    }

    protected function avcf_set_status( $id, $status ) {
        $target = $this->avcf_target_status( $status );
        if ( $this->avcf_status_of( $id ) === $target ) {
            return;
        }

        if ( $target === 'unsubscribed' ) {
            \MailPoet\API\API::MP( 'v1' )->unsubscribe( $id );
            return;
        }

        $repository = \MailPoet\DI\ContainerWrapper::getInstance()->get( \MailPoet\Subscribers\SubscribersRepository::class );
        $subscriber = $repository->findOneById( $id );
        if ( ! $subscriber ) {
            throw new \RuntimeException( 'not found' );
        }
        $repository->refresh( $subscriber );
        $subscriber->setStatus( $target );
        $repository->persist( $subscriber );
        $repository->flush();
    }
}
