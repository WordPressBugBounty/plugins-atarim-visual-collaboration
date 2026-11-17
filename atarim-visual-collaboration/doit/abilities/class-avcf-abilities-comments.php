<?php
/**
 * Comment moderation MCP abilities.
 *
 * Lets the comment moderation and spam clean-up jobs act on what they read:
 * list the queue, change a comment's status through WordPress's own status
 * functions (so Akismet, counts and caches see the change), and permanently
 * empty what is already in spam or the bin.
 *
 * Exposed abilities:
 *   atarim/list-comments                  Read comments by status, type, post and date.
 *   atarim/moderate-comments              Approve, hold, spam, trash, untrash or unspam up to 100 comments.
 *   atarim/empty-comment-spam-and-trash   Permanently delete comments already in spam or the bin.
 *
 * @package atarim-visual-collaboration
 */

if ( ! defined('ABSPATH') ) {
    exit;
}

class AVCF_Abilities_Comments extends AVCF_Abilities_Base {

    const MODERATE_LIMIT = 100;

    const EMPTY_BATCH = 200;

    const STATUSES = [ 'hold', 'approve', 'spam', 'trash' ];

    const ACTIONS = [ 'approve', 'hold', 'spam', 'trash', 'untrash', 'unspam' ];

    /**
     * Register all comment abilities.
     */
    public function register() {
        $this->register_list_comments();
        $this->register_moderate_comments();
        $this->register_empty_spam_and_trash();
    }

    private function register_list_comments() {
        wp_register_ability( 'atarim/list-comments', [
            'label'               => 'List Comments',
            'description'         => 'Returns comments with their author name, email, URL and IP, date, status, type, content and the number of links in the content. Filter by status (hold = pending, approve, spam, trash), type (comment, pingback, trackback), post_id and since (comments on or after this date), with paging. Newest first.',
            'category'            => 'atarim',
            'input_schema'        => [
                'type'                 => 'object',
                'properties'           => [
                    'status'   => [ 'type' => 'string', 'enum' => self::STATUSES, 'description' => 'Default: every status except spam and trash.' ],
                    'type'     => [ 'type' => 'string', 'enum' => [ 'comment', 'pingback', 'trackback' ] ],
                    'post_id'  => [ 'type' => 'integer', 'minimum' => 1 ],
                    'since'    => [ 'type' => 'string', 'description' => 'A date, e.g. 2026-10-01. Only comments on or after it.' ],
                    'per_page' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'description' => 'Default 50.' ],
                    'page'     => [ 'type' => 'integer', 'minimum' => 1, 'description' => 'Default 1.' ],
                ],
                'additionalProperties' => false,
            ],
            'output_schema'       => [
                'type'       => 'object',
                'properties' => [
                    'total'    => [ 'type' => 'integer' ],
                    'page'     => [ 'type' => 'integer' ],
                    'per_page' => [ 'type' => 'integer' ],
                    'comments' => [ 'type' => 'array', 'items' => [ 'type' => 'object' ] ],
                ],
                'required'   => [ 'total', 'page', 'per_page', 'comments' ],
            ],
            'execute_callback'    => function( $input = [] ) {
                return $this->avcf_list_comments( is_array( $input ) ? $input : [] );
            },
            'permission_callback' => function() {
                return current_user_can( 'moderate_comments' );
            },
            'meta' => [
                'mcp'         => [ 'public' => true, 'type' => 'tool' ],
                'annotations' => [ 'readonly' => true, 'destructive' => false, 'idempotent' => true ],
            ],
        ] );
    }

    private function register_moderate_comments() {
        wp_register_ability( 'atarim/moderate-comments', [
            'label'               => 'Moderate Comments',
            'description'         => 'Changes the status of up to 100 comments: approve, hold (back to pending), spam, trash, untrash or unspam. Runs through WordPress\'s own comment status functions, so Akismet, comment counts and caches see the change. Every action can be reversed (untrash, unspam, or a status change back). Returns each comment\'s status before and after. To delete permanently, use atarim/empty-comment-spam-and-trash.',
            'category'            => 'atarim',
            'input_schema'        => [
                'type'                 => 'object',
                'properties'           => [
                    'ids'    => [
                        'type'     => 'array',
                        'items'    => [ 'type' => 'integer', 'minimum' => 1 ],
                        'minItems' => 1,
                        'maxItems' => self::MODERATE_LIMIT,
                    ],
                    'action' => [ 'type' => 'string', 'enum' => self::ACTIONS ],
                ],
                'required'             => [ 'ids', 'action' ],
                'additionalProperties' => false,
            ],
            'output_schema'       => [
                'type'       => 'object',
                'properties' => [
                    'success' => [ 'type' => 'boolean' ],
                    'action'  => [ 'type' => 'string' ],
                    'changed' => [ 'type' => 'integer' ],
                    'results' => [ 'type' => 'array', 'items' => [ 'type' => 'object' ] ],
                    'message' => [ 'type' => 'string' ],
                ],
                'required'   => [ 'success', 'action', 'changed', 'results', 'message' ],
            ],
            'execute_callback'    => function( $input = [] ) {
                return $this->avcf_moderate_comments( is_array( $input ) ? $input : [] );
            },
            'permission_callback' => function() {
                return current_user_can( 'moderate_comments' );
            },
            'meta' => [
                'mcp'         => [ 'public' => true, 'type' => 'tool' ],
                'annotations' => [ 'readonly' => false, 'destructive' => false, 'idempotent' => true ],
            ],
        ] );
    }

    private function register_empty_spam_and_trash() {
        wp_register_ability( 'atarim/empty-comment-spam-and-trash', [
            'label'               => 'Empty Comment Spam and Trash',
            'description'         => 'Permanently deletes comments that are already in spam, in the bin, or both, optionally only those older than older_than_days. Deletes through WordPress (wp_delete_comment with force), so each comment\'s meta goes with it. Cannot be undone except from a site backup. Runs for up to 20 seconds; if comments remain, the response says how many, and calling again continues.',
            'category'            => 'atarim',
            'input_schema'        => [
                'type'                 => 'object',
                'properties'           => [
                    'statuses'         => [
                        'type'     => 'array',
                        'items'    => [ 'type' => 'string', 'enum' => [ 'spam', 'trash' ] ],
                        'minItems' => 1,
                        'description' => 'Default both.',
                    ],
                    'older_than_days'  => [ 'type' => 'integer', 'minimum' => 0, 'description' => 'Only comments older than this many days. Default 0 (all).' ],
                ],
                'additionalProperties' => false,
            ],
            'output_schema'       => [
                'type'       => 'object',
                'properties' => [
                    'success'   => [ 'type' => 'boolean' ],
                    'deleted'   => [ 'type' => 'object' ],
                    'remaining' => [ 'type' => 'integer' ],
                    'failed'    => [ 'type' => 'array', 'items' => [ 'type' => 'integer' ] ],
                    'message'   => [ 'type' => 'string' ],
                ],
                'required'   => [ 'success', 'deleted', 'remaining', 'failed', 'message' ],
            ],
            'execute_callback'    => function( $input = [] ) {
                return $this->avcf_empty_spam_and_trash( is_array( $input ) ? $input : [] );
            },
            'permission_callback' => function() {
                return current_user_can( 'moderate_comments' );
            },
            'meta' => [
                'mcp'         => [ 'public' => true, 'type' => 'tool' ],
                'annotations' => [ 'readonly' => false, 'destructive' => true, 'idempotent' => true ],
            ],
        ] );
    }

    /**
     * @param array $input
     * @return array
     */
    protected function avcf_list_comments( $input ) {
        $per_page = isset( $input['per_page'] ) ? max( 1, min( 100, (int) $input['per_page'] ) ) : 50;
        $page     = isset( $input['page'] ) ? max( 1, (int) $input['page'] ) : 1;
        $args     = [
            'status'  => isset( $input['status'] ) && in_array( $input['status'], self::STATUSES, true ) ? $input['status'] : 'all',
            'orderby' => 'comment_date_gmt',
            'order'   => 'DESC',
        ];

        if ( ! empty( $input['type'] ) ) {
            $args['type'] = sanitize_key( $input['type'] );
        }
        if ( ! empty( $input['post_id'] ) ) {
            $args['post_id'] = (int) $input['post_id'];
        }
        if ( ! empty( $input['since'] ) && strtotime( (string) $input['since'] ) ) {
            $args['date_query'] = [ [ 'after' => (string) $input['since'], 'inclusive' => true ] ];
        }

        $total    = (int) get_comments( array_merge( $args, [ 'count' => true ] ) );
        $comments = get_comments( array_merge( $args, [ 'number' => $per_page, 'offset' => ( $page - 1 ) * $per_page ] ) );

        return [
            'total'    => $total,
            'page'     => $page,
            'per_page' => $per_page,
            'comments' => array_map( [ $this, 'avcf_comment_row' ], $comments ),
        ];
    }

    /**
     * @param WP_Comment $comment
     * @return array
     */
    protected function avcf_comment_row( $comment ) {
        $content = (string) $comment->comment_content;

        return [
            'id'           => (int) $comment->comment_ID,
            'post_id'      => (int) $comment->comment_post_ID,
            'post_title'   => get_the_title( (int) $comment->comment_post_ID ),
            'author_name'  => (string) $comment->comment_author,
            'author_email' => (string) $comment->comment_author_email,
            'author_url'   => (string) $comment->comment_author_url,
            'author_ip'    => (string) $comment->comment_author_IP,
            'user_id'      => (int) $comment->user_id,
            'date'         => (string) $comment->comment_date_gmt,
            'status'       => (string) wp_get_comment_status( $comment ),
            'type'         => $comment->comment_type === '' ? 'comment' : (string) $comment->comment_type,
            'content'      => $content,
            'link_count'   => (int) preg_match_all( '#https?://#i', $content ),
        ];
    }

    /**
     * @param array $input
     * @return array
     */
    protected function avcf_moderate_comments( $input ) {
        $action = isset( $input['action'] ) ? (string) $input['action'] : '';
        $ids    = array_slice( array_values( array_unique( array_filter( array_map( 'intval', (array) ( $input['ids'] ?? [] ) ) ) ) ), 0, self::MODERATE_LIMIT );

        if ( ! in_array( $action, self::ACTIONS, true ) || empty( $ids ) ) {
            return [ 'success' => false, 'action' => $action, 'changed' => 0, 'results' => [], 'message' => 'Give ids and one of: ' . implode( ', ', self::ACTIONS ) . '.' ];
        }

        $results = [];
        $changed = 0;

        foreach ( $ids as $id ) {
            $result    = $this->avcf_moderate_one( $id, $action );
            $results[] = $result;
            if ( $result['changed'] ) {
                $changed++;
            }
        }

        $failed = count( array_filter( $results, function( $result ) { return $result['error'] !== null; } ) );

        return [
            'success' => $failed === 0,
            'action'  => $action,
            'changed' => $changed,
            'results' => $results,
            'message' => sprintf( '%s: %d changed, %d already in that state, %d failed.', $action, $changed, count( $ids ) - $changed - $failed, $failed ),
        ];
    }

    /**
     * @param int    $id
     * @param string $action
     * @return array{id:int,before:?string,after:?string,changed:bool,error:?string}
     */
    protected function avcf_moderate_one( $id, $action ) {
        $comment = get_comment( $id );
        if ( ! $comment ) {
            return [ 'id' => $id, 'before' => null, 'after' => null, 'changed' => false, 'error' => 'not found' ];
        }

        $before = (string) wp_get_comment_status( $comment );
        $ok     = $this->avcf_apply_action( $id, $action, $before );
        $after  = (string) wp_get_comment_status( $id );

        return [
            'id'      => $id,
            'before'  => $before,
            'after'   => $after,
            'changed' => $before !== $after,
            'error'   => $ok || $before === $after ? null : 'WordPress refused the change',
        ];
    }

    /**
     * Each action through the function WordPress itself uses for it, so the
     * hooks Akismet and caches listen on fire.
     *
     * @param int    $id
     * @param string $action
     * @param string $before
     * @return bool
     */
    protected function avcf_apply_action( $id, $action, $before ) {
        switch ( $action ) {
            case 'spam':
                return $before === 'spam' || (bool) wp_spam_comment( $id );
            case 'unspam':
                return $before !== 'spam' || (bool) wp_unspam_comment( $id );
            case 'trash':
                return $before === 'trash' || (bool) wp_trash_comment( $id );
            case 'untrash':
                return $before !== 'trash' || (bool) wp_untrash_comment( $id );
            default:
                $target = $action === 'approve' ? 'approved' : 'unapproved';
                return $before === $target || true === wp_set_comment_status( $id, $action, true );
        }
    }

    /**
     * @param array $input
     * @return array
     */
    protected function avcf_empty_spam_and_trash( $input ) {
        $statuses = array_values( array_intersect( [ 'spam', 'trash' ], (array) ( $input['statuses'] ?? [ 'spam', 'trash' ] ) ) );
        $days     = isset( $input['older_than_days'] ) ? max( 0, (int) $input['older_than_days'] ) : 0;
        $deadline = microtime( true ) + 20;
        $deleted  = array_fill_keys( $statuses, 0 );
        $failed   = [];

        foreach ( $statuses as $status ) {
            do {
                $ids = $this->avcf_comment_ids( $status, $days, $failed );
                foreach ( $ids as $id ) {
                    if ( wp_delete_comment( $id, true ) ) {
                        $deleted[ $status ]++;
                    } else {
                        $failed[] = $id;
                    }
                }
            } while ( ! empty( $ids ) && microtime( true ) < $deadline );
        }

        $remaining = 0;
        foreach ( $statuses as $status ) {
            $remaining += count( $this->avcf_comment_ids( $status, $days, $failed, 0 ) );
        }

        return [
            'success'   => empty( $failed ),
            'deleted'   => $deleted,
            'remaining' => $remaining,
            'failed'    => $failed,
            'message'   => sprintf(
                'Deleted %d comment(s) permanently. %d remaining%s.',
                array_sum( $deleted ),
                $remaining,
                $remaining > 0 ? '; call again to continue' : ''
            ),
        ];
    }

    /**
     * Ids of comments in one status, oldest first, skipping ids that already
     * failed so a stuck comment can't hold the loop.
     *
     * @param string $status
     * @param int    $days
     * @param int[]  $skip
     * @param int    $limit 0 for no limit.
     * @return int[]
     */
    protected function avcf_comment_ids( $status, $days, $skip, $limit = self::EMPTY_BATCH ) {
        $args = [
            'status'         => $status,
            'fields'         => 'ids',
            'orderby'        => 'comment_ID',
            'order'          => 'ASC',
            'comment__not_in' => $skip,
            'number'         => $limit,
            'no_found_rows'  => true,
        ];

        if ( $days > 0 ) {
            $args['date_query'] = [ [ 'before' => gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ), 'column' => 'comment_date_gmt' ] ];
        }

        return array_map( 'intval', get_comments( $args ) );
    }
}
