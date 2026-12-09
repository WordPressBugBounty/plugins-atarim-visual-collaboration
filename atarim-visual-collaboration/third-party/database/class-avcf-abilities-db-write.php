<?php
/**
 * Database cluster — the tools that change things.
 *
 *   run-sql, undo-change and cleanup are marked destructive, so Atarim puts
 *   every call to them in front of a person, with its arguments, before it
 *   reaches the site. set-autoload and the slow-query capture switches are
 *   quick to reverse and run directly.
 *
 * Every write needs a read_token from the matching preview and touches only
 * what that preview read (see AVCF_DB_Reads). Everything a write replaces goes
 * to the change log first, so it can be undone with undo-change.
 *
 * @package atarim-visual-collaboration
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class AVCF_Abilities_DB_Write extends AVCF_Abilities_DB_Base {

    public function register() {
        if ( ! $this->available() ) {
            return;
        }

        $this->register_run_sql();
        $this->register_undo_change();
        $this->register_cleanup();
        $this->register_set_autoload();
        $this->register_slow_query_capture();
    }

    private function register_run_sql() {
        $this->add(
            'run-sql',
            'Run SQL Change',
            sprintf(
                'Run one write statement against this WordPress site\'s own tables, after human approval. Preview it first with %1$s and pass the read_token it returns: the statement then changes only the rows (or table, or settings) that preview read, and is refused if any of them has changed since. '
                . 'Allowed: single-table UPDATE and DELETE (at most 5,000 rows; pass expected_rows from the preview), INSERT (not REPLACE or ON DUPLICATE KEY UPDATE), ALTER TABLE, CREATE TABLE, DROP TABLE and TRUNCATE (one table), CREATE INDEX / DROP INDEX, RENAME TABLE, OPTIMIZE / ANALYZE TABLE, and SET GLOBAL for performance settings. '
                . 'Not allowed: comments, several statements, other databases, tables without the site\'s table prefix, users and privileges, files, functions, triggers and procedures. Changing primary key values is refused. '
                . 'What the change replaces is saved first so %2$s can reverse it; when the rows or table are too large to copy the preview says so and allow_no_undo:true is required. Prefer CREATE INDEX and DROP INDEX over ALTER TABLE for indexes: they can be undone on tables of any size. Give a reason — it is shown to the person approving.',
                self::tool( 'preview-sql' ),
                self::tool( 'undo-change' )
            ),
            [
                'sql'           => [ 'type' => 'string', 'description' => 'The statement, exactly as previewed.' ],
                'read_token'    => [ 'type' => 'string', 'description' => 'From preview-sql.' ],
                'expected_rows' => [ 'type' => 'integer', 'minimum' => 0, 'description' => 'UPDATE and DELETE: the row count the preview reported.' ],
                'reason'        => [ 'type' => 'string', 'description' => 'Why, in a sentence, for the person approving and the change log.' ],
                'allow_no_undo' => [ 'type' => 'boolean', 'description' => 'Proceed when the preview said the change cannot be undone.' ],
                'allow_large'   => [ 'type' => 'boolean', 'description' => 'Proceed with rebuilding a table over 256 MB.' ],
            ],
            [ 'sql', 'read_token' ],
            [ 'AVCF_DB_SQL_Runner', 'run' ],
            $this->write_meta( true )
        );
    }

    private function register_undo_change() {
        $this->add(
            'undo-change',
            'Undo Change',
            sprintf( 'Reverse one change made through these tools, by its change_id from %s, after human approval. Rows are put back as they were; rows edited again since are left alone and reported as conflicts, unless force:true. Index changes, renames and settings are reversed; a table rebuilt or emptied is recreated from its saved copy only if nothing has changed it since (or with force:true).', self::tool( 'list-changes' ) ),
            [
                'change_id' => [ 'type' => 'string', 'description' => 'From list-changes or the result of the change.' ],
                'force'     => [ 'type' => 'boolean', 'description' => 'Restore even rows or tables that have been changed since, overwriting those later changes.' ],
            ],
            [ 'change_id' ],
            function ( $input ) {
                return AVCF_DB_Changes::undo( isset( $input['change_id'] ) ? (string) $input['change_id'] : '', ! empty( $input['force'] ) ) + [ 'applied' => true ];
            },
            $this->write_meta( true )
        );
    }

    private function register_cleanup() {
        $this->add(
            'cleanup',
            'Clean Up Database',
            sprintf( 'Delete the clutter that %1$s read for one target, after human approval: expired_transients, revisions (keeps the newest keep_per_post per post), auto_drafts (older than 7 days), trashed_posts, spam_comments, trashed_comments, orphaned_postmeta, orphaned_commentmeta. Only the previewed rows are deleted, and any that no longer match (a post restored from the trash) are skipped. Posts and comments are deleted through WordPress so their meta, terms and replies go with them; all of it is saved first so %2$s can put it back. Runs for up to 20 seconds; if rows remain, call again with the same read_token.', self::tool( 'preview-cleanup' ), self::tool( 'undo-change' ) ),
            [
                'target'        => [ 'type' => 'string', 'enum' => AVCF_DB_Cleanup::TARGETS ],
                'keep_per_post' => [ 'type' => 'integer', 'minimum' => 0, 'maximum' => 100, 'description' => 'revisions only. Must match the preview. Default 5.' ],
                'read_token'    => [ 'type' => 'string', 'description' => 'From preview-cleanup or plan-fixes.' ],
                'allow_no_undo' => [ 'type' => 'boolean', 'description' => 'Proceed when the rows are too large to keep a copy of.' ],
            ],
            [ 'target', 'read_token' ],
            [ 'AVCF_DB_Cleanup', 'run' ],
            $this->write_meta( true )
        );
    }

    private function register_set_autoload() {
        $this->add(
            'set-autoload',
            'Set Option Autoload',
            sprintf( 'Change whether options load on every request. Call it once without read_token to preview (current state, bytes saved) and get a token, then again with the token to apply; it refuses if the options changed in between. autoload:false makes WordPress fetch an option only when code asks for it, which shrinks every page load. Options core reads on every request (siteurl, active_plugins, cron, rewrite_rules and similar) are refused. Logged, and reversible with %s or by setting autoload:true.', self::tool( 'undo-change' ) ),
            [
                'options'    => [ 'type' => 'array', 'items' => [ 'type' => 'string' ], 'minItems' => 1, 'maxItems' => 50, 'description' => 'Option names.' ],
                'autoload'   => [ 'type' => 'boolean', 'description' => 'false to stop loading them on every request, true to restore.' ],
                'read_token' => [ 'type' => 'string', 'description' => 'From the preview call. Omit to preview.' ],
            ],
            [ 'options', 'autoload' ],
            [ 'AVCF_DB_Autoload', 'handle' ],
            $this->write_meta( false )
        );
    }

    private function register_slow_query_capture() {
        $this->add(
            'start-slow-query-capture',
            'Start Slow Query Capture',
            sprintf( 'Start recording this site\'s slow queries, without needing the database\'s own slow query log or any server privilege. For the next minutes (default 60, up to 1,440), on sample_rate of requests (default all), queries slower than threshold_ms (default 50) are grouped by shape and counted. Read them with %s. Adds a little overhead to sampled requests while it runs; stop it early with %s. reset:true clears earlier captures.', self::tool( 'list-slow-queries' ), self::tool( 'stop-slow-query-capture' ) ),
            [
                'minutes'      => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 1440 ],
                'threshold_ms' => [ 'type' => 'number', 'minimum' => 1, 'maximum' => 60000 ],
                'sample_rate'  => [ 'type' => 'number', 'minimum' => 0.01, 'maximum' => 1, 'description' => 'Share of requests timed, 0.01–1.' ],
                'reset'        => [ 'type' => 'boolean' ],
            ],
            [],
            function ( $input ) {
                return AVCF_DB_Slow_Queries::start(
                    isset( $input['minutes'] ) ? $input['minutes'] : 60,
                    isset( $input['threshold_ms'] ) ? $input['threshold_ms'] : 50,
                    isset( $input['sample_rate'] ) ? $input['sample_rate'] : 1,
                    ! empty( $input['reset'] )
                ) + [ 'applied' => true ];
            },
            $this->write_meta( false )
        );

        $this->add(
            'stop-slow-query-capture',
            'Stop Slow Query Capture',
            'Stop recording slow queries. What was captured stays readable for 14 days.',
            [],
            [],
            function () { return AVCF_DB_Slow_Queries::stop() + [ 'applied' => true ]; },
            $this->write_meta( false )
        );
    }
}
