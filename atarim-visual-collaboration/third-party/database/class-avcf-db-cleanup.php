<?php
/**
 * WordPress-aware deletion of database clutter, with read-before-write and undo.
 *
 * Kept as its own operation rather than left to run-sql because WordPress has
 * to do the deleting: wp_delete_post and wp_delete_comment remove the meta,
 * term relationships and child rows that belong to what is deleted, fire the
 * hooks plugins rely on, and clear caches. Everything those calls are about to
 * remove is saved to the change log first, so undo can put it back.
 *
 * @package atarim-visual-collaboration
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class AVCF_DB_Cleanup {

    const TOOL = 'cleanup';

    const TARGETS = [
        'expired_transients', 'revisions', 'auto_drafts', 'trashed_posts',
        'spam_comments', 'trashed_comments', 'orphaned_postmeta', 'orphaned_commentmeta',
    ];

    /** Keys one preview can cover; a larger backlog is cleaned in several rounds. */
    const MAX_KEYS = 20000;

    /** Keys deleted per round. */
    const ROUND = 100;

    /** Seconds one call keeps deleting before it reports what remains. */
    const SECONDS = 20;

    /**
     * @return array{success: bool, applied: bool, message: string, data: array}
     */
    public static function preview( $target, $keep ) {
        if ( ! in_array( $target, self::TARGETS, true ) ) {
            return self::fail( 'Unknown target. Use one of: ' . implode( ', ', self::TARGETS ) . '.' );
        }

        $rows = AVCF_DB::select( self::target_sql( $target, $keep, null, self::MAX_KEYS + 1 ) );

        if ( null === $rows ) {
            return self::fail( 'Could not read the rows for ' . $target . ': ' . AVCF_DB::last_error() );
        }

        $keys  = array_column( $rows, 'id' );
        $more  = count( $keys ) > self::MAX_KEYS;
        $keys  = array_slice( $keys, 0, self::MAX_KEYS );
        $token = $keys ? AVCF_DB_Reads::issue( self::TOOL, self::subject( $target, $keep ), null, $keys, hash( 'sha256', (string) wp_json_encode( $keys ) ), count( $keys ) ) : null;

        if ( $keys && null === $token ) {
            return self::fail( 'Could not record the read: ' . AVCF_DB::last_error() );
        }

        return [
            'success' => true,
            'applied' => false,
            'message' => sprintf( '%d row(s) would be deleted for %s%s. Nothing changed.', count( $keys ), $target, $more ? sprintf( ' (the first %d; preview again afterwards for the rest)', self::MAX_KEYS ) : '' ),
            'data'    => [
                'target'       => $target,
                'would_delete' => count( $keys ),
                'more'         => $more,
                'read_token'   => $token,
                'call'         => $token ? [ 'target' => $target, 'keep_per_post' => $keep, 'read_token' => $token ] : null,
            ],
        ];
    }

    /**
     * Delete what a preview read. Rows that no longer match the target (a post
     * restored from the trash, a transient refreshed) are skipped, and nothing
     * outside the preview is touched.
     *
     * @return array{success: bool, applied: bool, message: string, data: array}
     */
    public static function run( array $input ) {
        $target = isset( $input['target'] ) ? (string) $input['target'] : '';
        $keep   = self::keep( $input );

        if ( ! in_array( $target, self::TARGETS, true ) ) {
            return self::fail( 'Unknown target. Use one of: ' . implode( ', ', self::TARGETS ) . '.' );
        }

        $claim = AVCF_DB_Reads::claim( isset( $input['read_token'] ) ? $input['read_token'] : null, self::TOOL, self::subject( $target, $keep ) );

        if ( isset( $claim['error'] ) ) {
            return self::fail( $claim['error'] );
        }
        if ( ! AVCF_DB_Changes::ensure_table() ) {
            return self::fail( 'Could not create the change log: ' . AVCF_DB::last_error() );
        }

        $change_id = AVCF_DB_Changes::new_change_id();
        $deadline  = microtime( true ) + self::SECONDS;
        $deleted   = 0;
        $skipped   = 0;
        $error     = '';

        foreach ( array_chunk( $claim['read']['row_keys'], self::ROUND ) as $chunk ) {
            if ( microtime( true ) >= $deadline ) {
                break;
            }

            $round = self::round( $target, $keep, $chunk, $change_id, ! empty( $input['allow_no_undo'] ) );
            $deleted += $round['deleted'];
            $skipped += $round['skipped'];

            if ( '' !== $round['error'] ) {
                $error = $round['error'];
                break;
            }
        }

        $remaining = self::still_matching( $target, $keep, $claim['read']['row_keys'] );

        if ( 0 === $remaining ) {
            AVCF_DB_Reads::consume( $input['read_token'] );
        }

        $message = sprintf( 'Deleted %d for %s; %d of the previewed rows remain%s.', $deleted, $target, $remaining, $remaining ? ' — call again with the same read_token to continue' : '' );

        return [
            'success' => '' === $error,
            'applied' => $deleted > 0,
            'message' => '' === $error ? $message : $message . ' Stopped: ' . $error,
            'data'    => [ 'target' => $target, 'deleted' => $deleted, 'skipped_no_longer_matching' => $skipped, 'remaining' => $remaining, 'change_id' => $deleted ? $change_id : null ],
        ];
    }

    /* ------------------------------------------------------------------------ */

    private static function subject( $target, $keep ) {
        return (string) wp_json_encode( [ 'target' => $target, 'keep_per_post' => 'revisions' === $target ? (int) $keep : null ] );
    }

    public static function keep( array $input ) {
        return isset( $input['keep_per_post'] ) ? max( 0, min( 100, (int) $input['keep_per_post'] ) ) : 5;
    }

    /** Delete one round: keys from the read that still match, after saving what will go. */
    private static function round( $target, $keep, array $chunk, $change_id, $allow_no_undo ) {
        $rows  = AVCF_DB::select( self::target_sql( $target, $keep, $chunk, null ) );
        $ids   = array_column( (array) $rows, 'id' );
        $empty = [ 'deleted' => 0, 'skipped' => count( $chunk ), 'error' => '' ];

        if ( null === $rows ) {
            return [ 'deleted' => 0, 'skipped' => 0, 'error' => 'Could not re-read the rows: ' . AVCF_DB::last_error() ];
        }
        if ( empty( $ids ) ) {
            return $empty;
        }

        $sets = self::related_rows( $target, $ids );

        if ( null === $sets ) {
            return [ 'deleted' => 0, 'skipped' => 0, 'error' => 'Could not save the rows before deleting them: ' . AVCF_DB::last_error() ];
        }

        $bytes = AVCF_DB_Snapshot::bytes( $sets );

        if ( $bytes > AVCF_DB_Changes::MAX_SNAPSHOT_BYTES && ! $allow_no_undo ) {
            return [ 'deleted' => 0, 'skipped' => 0, 'error' => 'These rows are too large to keep a copy of. Pass allow_no_undo:true to delete them without undo.' ];
        }

        $undo = $bytes <= AVCF_DB_Changes::MAX_SNAPSHOT_BYTES;
        AVCF_DB_Changes::record( $change_id, self::TOOL, $undo ? AVCF_DB_Changes::KIND_ROWS_RESTORE : AVCF_DB_Changes::KIND_NONE, self::main_table( $target ), $target, null, count( $ids ), $undo ? [ 'sets' => $sets ] : null );

        return [ 'deleted' => self::delete( $target, $ids ), 'skipped' => count( $chunk ) - count( $ids ), 'error' => '' ];
    }

    private static function still_matching( $target, $keep, array $keys ) {
        $count = 0;
        foreach ( array_chunk( $keys, 1000 ) as $chunk ) {
            $count += count( (array) AVCF_DB::select( self::target_sql( $target, $keep, $chunk, null ) ) );
        }

        return $count;
    }

    private static function main_table( $target ) {
        global $wpdb;

        $tables = [
            'expired_transients'   => $wpdb->options,
            'orphaned_postmeta'    => $wpdb->postmeta,
            'orphaned_commentmeta' => $wpdb->commentmeta,
            'spam_comments'        => $wpdb->comments,
            'trashed_comments'     => $wpdb->comments,
        ];

        return isset( $tables[ $target ] ) ? $tables[ $target ] : $wpdb->posts;
    }

    /**
     * The keys a target covers, as a SELECT of one column named id, optionally
     * narrowed to some keys.
     */
    public static function target_sql( $target, $keep, $only, $limit ) {
        global $wpdb;

        $tail = null === $limit ? '' : ' LIMIT ' . (int) $limit;
        $in   = function ( $column ) use ( $only ) {
            return null === $only ? '' : ' AND ' . $column . ' IN (' . implode( ', ', array_map( [ 'AVCF_DB', 'literal' ], $only ) ) . ')';
        };

        switch ( $target ) {
            case 'expired_transients':
                return "SELECT option_name AS id FROM {$wpdb->options}
                    WHERE (option_name LIKE '\\_transient\\_timeout\\_%' OR option_name LIKE '\\_site\\_transient\\_timeout\\_%')
                    AND CAST(option_value AS UNSIGNED) < UNIX_TIMESTAMP()" . $in( 'option_name' ) . $tail;
            case 'revisions':
                return self::revisions_sql( $keep, $in( 'ID' ), $tail );
            case 'auto_drafts':
                return "SELECT ID AS id FROM {$wpdb->posts} WHERE post_status = 'auto-draft' AND post_date < NOW() - INTERVAL 7 DAY" . $in( 'ID' ) . $tail;
            case 'trashed_posts':
                return "SELECT ID AS id FROM {$wpdb->posts} WHERE post_status = 'trash' AND post_type <> 'revision'" . $in( 'ID' ) . $tail;
            case 'spam_comments':
                return "SELECT comment_ID AS id FROM {$wpdb->comments} WHERE comment_approved = 'spam'" . $in( 'comment_ID' ) . $tail;
            case 'trashed_comments':
                return "SELECT comment_ID AS id FROM {$wpdb->comments} WHERE comment_approved = 'trash'" . $in( 'comment_ID' ) . $tail;
            case 'orphaned_postmeta':
                return "SELECT pm.meta_id AS id FROM {$wpdb->postmeta} pm LEFT JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE p.ID IS NULL" . $in( 'pm.meta_id' ) . $tail;
            case 'orphaned_commentmeta':
                return "SELECT cm.meta_id AS id FROM {$wpdb->commentmeta} cm LEFT JOIN {$wpdb->comments} c ON c.comment_ID = cm.comment_id WHERE c.comment_ID IS NULL" . $in( 'cm.meta_id' ) . $tail;
        }

        return null;
    }

    /**
     * Revisions beyond the newest $keep of each post. Ranked with a window
     * function where the database has them; otherwise by counting each
     * revision's newer siblings, which the post_parent index keeps cheap.
     */
    private static function revisions_sql( $keep, $only, $tail ) {
        global $wpdb;

        if ( AVCF_DB::dbms()->window_functions_supported() ) {
            return "SELECT ID AS id FROM (
                    SELECT ID, ROW_NUMBER() OVER (PARTITION BY post_parent ORDER BY post_date DESC, ID DESC) AS position
                    FROM {$wpdb->posts} WHERE post_type = 'revision'
                ) ranked WHERE position > " . (int) $keep . $only . $tail;
        }

        return "SELECT r.ID AS id FROM {$wpdb->posts} r
            WHERE r.post_type = 'revision' AND (
                SELECT COUNT(*) FROM {$wpdb->posts} n
                WHERE n.post_type = 'revision' AND n.post_parent = r.post_parent
                    AND (n.post_date > r.post_date OR (n.post_date = r.post_date AND n.ID > r.ID))
            ) >= " . (int) $keep . str_replace( ' ID IN', ' r.ID IN', $only ) . $tail;
    }

    /**
     * Every row the deletion will remove, table by table.
     *
     * @return array[]|null
     */
    private static function related_rows( $target, array $ids ) {
        global $wpdb;

        $list = implode( ', ', array_map( [ 'AVCF_DB', 'literal' ], $ids ) );

        switch ( $target ) {
            case 'expired_transients':
                $names = [];
                foreach ( $ids as $timeout ) {
                    $names[] = $timeout;
                    $names[] = str_replace( '_timeout_', '_', $timeout );
                }
                return self::sets( [ [ $wpdb->options, 'option_name IN (' . implode( ', ', array_map( [ 'AVCF_DB', 'literal' ], $names ) ) . ')' ] ] );
            case 'orphaned_postmeta':
                return self::sets( [ [ $wpdb->postmeta, "meta_id IN ({$list})" ] ] );
            case 'orphaned_commentmeta':
                return self::sets( [ [ $wpdb->commentmeta, "meta_id IN ({$list})" ] ] );
            case 'spam_comments':
            case 'trashed_comments':
                return self::sets( [
                    [ $wpdb->comments, "comment_ID IN ({$list})" ],
                    [ $wpdb->commentmeta, "comment_id IN ({$list})" ],
                ] );
        }

        return self::post_rows( $ids );
    }

    /** A post's row plus its revisions, meta, term relationships, comments and comment meta. */
    private static function post_rows( array $ids ) {
        global $wpdb;

        $list     = implode( ', ', array_map( 'intval', $ids ) );
        $children = array_map( 'intval', array_column( (array) AVCF_DB::select( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'revision' AND post_parent IN ({$list})" ), 'ID' ) );
        $all      = implode( ', ', array_merge( array_map( 'intval', $ids ), $children ) );
        $comments = "SELECT comment_ID FROM {$wpdb->comments} WHERE comment_post_ID IN ({$all})";

        $sets = self::sets( [
            [ $wpdb->posts, "ID IN ({$all})" ],
            [ $wpdb->postmeta, "post_id IN ({$all})" ],
            [ $wpdb->term_relationships, "object_id IN ({$all})" ],
            [ $wpdb->comments, "comment_post_ID IN ({$all})" ],
            [ $wpdb->commentmeta, "comment_id IN ({$comments})" ],
        ] );

        if ( null !== $sets ) {
            foreach ( $sets as $i => $set ) {
                if ( $set['table'] === $wpdb->term_relationships ) {
                    $sets[ $i ]['term_taxonomy_ids'] = array_values( array_unique( array_column( $set['rows'], 'term_taxonomy_id' ) ) );
                }
            }
        }

        return $sets;
    }

    private static function sets( array $specs ) {
        $sets = [];
        foreach ( $specs as $spec ) {
            $snapshot = AVCF_DB_Snapshot::rows( $spec[0], $spec[1] );
            if ( null === $snapshot ) {
                return null;
            }
            if ( $snapshot['rows'] ) {
                $sets[] = [ 'table' => $spec[0] ] + $snapshot;
            }
        }

        return $sets;
    }

    private static function delete( $target, array $ids ) {
        global $wpdb;

        switch ( $target ) {
            case 'expired_transients':
                $names = [];
                foreach ( $ids as $timeout ) {
                    $names[] = $timeout;
                    $names[] = str_replace( '_timeout_', '_', $timeout );
                }
                $result = AVCF_DB::execute( "DELETE FROM {$wpdb->options} WHERE option_name IN (" . implode( ', ', array_map( [ 'AVCF_DB', 'literal' ], $names ) ) . ')', AVCF_DB::WRITE_TIMEOUT );
                wp_cache_delete( 'alloptions', 'options' );
                return $result['ok'] ? count( $ids ) : 0;
            case 'revisions':
                return self::each( $ids, 'wp_delete_post_revision' );
            case 'auto_drafts':
            case 'trashed_posts':
                return self::each( $ids, function ( $id ) { return wp_delete_post( (int) $id, true ); } );
            case 'spam_comments':
            case 'trashed_comments':
                return self::each( $ids, function ( $id ) { return wp_delete_comment( (int) $id, true ); } );
            case 'orphaned_postmeta':
                return AVCF_DB::execute( "DELETE FROM {$wpdb->postmeta} WHERE meta_id IN (" . implode( ', ', array_map( 'intval', $ids ) ) . ')', AVCF_DB::WRITE_TIMEOUT )['affected'];
            case 'orphaned_commentmeta':
                return AVCF_DB::execute( "DELETE FROM {$wpdb->commentmeta} WHERE meta_id IN (" . implode( ', ', array_map( 'intval', $ids ) ) . ')', AVCF_DB::WRITE_TIMEOUT )['affected'];
        }

        return 0;
    }

    private static function each( array $ids, $callback ) {
        $deleted = 0;
        foreach ( $ids as $id ) {
            $result = call_user_func( $callback, (int) $id );
            if ( $result && ! is_wp_error( $result ) ) {
                $deleted++;
            }
        }

        return $deleted;
    }

    private static function fail( $message ) {
        return [ 'success' => false, 'applied' => false, 'message' => $message, 'data' => [] ];
    }
}
