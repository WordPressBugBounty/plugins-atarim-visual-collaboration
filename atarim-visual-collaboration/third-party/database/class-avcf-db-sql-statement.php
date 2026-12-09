<?php
/**
 * Reads one SQL write statement well enough to decide whether run-sql may run
 * it, which table it touches, which rows it targets and how to undo it.
 *
 * This is deliberately not a full parser. It tokenises (strings, quoted
 * identifiers, words, punctuation, parenthesis depth), refuses anything it
 * cannot read with confidence — comments, stacked statements, multi-table
 * writes — and recognises a fixed list of statement shapes. A statement it
 * does not recognise is refused, never guessed at.
 *
 * @package atarim-visual-collaboration
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class AVCF_DB_SQL_Statement {

    const KIND_UPDATE       = 'update';
    const KIND_DELETE       = 'delete';
    const KIND_INSERT       = 'insert';
    const KIND_ALTER        = 'alter';
    const KIND_CREATE_TABLE = 'create_table';
    const KIND_DROP_TABLE   = 'drop_table';
    const KIND_TRUNCATE     = 'truncate';
    const KIND_CREATE_INDEX = 'create_index';
    const KIND_DROP_INDEX   = 'drop_index';
    const KIND_RENAME       = 'rename';
    const KIND_MAINTENANCE  = 'maintenance';
    const KIND_SET_GLOBAL   = 'set_global';

    /** Words that end the WHERE clause of a single-table UPDATE or DELETE. */
    const WHERE_ENDS = [ 'ORDER', 'LIMIT', 'RETURNING' ];

    /** Words after which a name is a table reference. */
    const TABLE_KEYWORDS = [ 'FROM', 'JOIN', 'INTO', 'UPDATE', 'TABLE' ];

    /** Words that start a clause, tracked per parenthesis depth to tell a FROM list from a column list. */
    const CLAUSES = [ 'SELECT', 'FROM', 'WHERE', 'SET', 'GROUP', 'HAVING', 'ORDER', 'LIMIT', 'VALUES', 'UNION', 'ON' ];

    /** Fragments refused anywhere outside a string: file access, and server functions with side effects. */
    const FORBIDDEN = '/\b(INTO\s+(OUTFILE|DUMPFILE)|LOAD_FILE|LOAD\s+DATA|LOAD\s+XML|SYS_EXEC|SYS_EVAL)\b/i';

    /** @var string */
    public $sql;

    /** @var string|null */
    public $error = null;

    /** @var string|null One of the KIND_* constants. */
    public $kind = null;

    /** @var string|null Target table as written, without backticks. */
    public $table = null;

    /** @var string|null Second table, for RENAME. */
    public $new_table = null;

    /** @var string|null Index name, for CREATE/DROP INDEX. */
    public $index = null;

    /** @var string|null The WHERE condition of an UPDATE or DELETE, or null when it has none. */
    public $where = null;

    /** @var string ORDER BY / LIMIT of an UPDATE or DELETE. */
    public $tail = '';

    /** @var string An UPDATE or DELETE up to, not including, its WHERE (or its ORDER BY / LIMIT when it has none). */
    public $head = '';

    /** @var string[] Columns an UPDATE assigns. */
    public $assigned = [];

    /** @var array<string, string> name => value expression, for SET GLOBAL. */
    public $globals = [];

    /** @var array[] */
    private $tokens = [];

    public function __construct( $sql ) {
        $this->sql = rtrim( trim( (string) $sql ), "; \t\r\n" );

        if ( '' === $this->sql ) {
            $this->error = 'sql is required.';
            return;
        }

        $this->error = $this->tokenise();

        if ( null === $this->error && preg_match( self::FORBIDDEN, $this->sql_outside_strings() ) ) {
            $this->error = 'File access and server functions with side effects are not allowed.';
        }

        if ( null === $this->error ) {
            $this->error = $this->classify();
        }
    }

    public function ok() {
        return null === $this->error;
    }

    /** Whether the statement changes rows of an existing table. */
    public function is_row_write() {
        return in_array( $this->kind, [ self::KIND_UPDATE, self::KIND_DELETE ], true );
    }

    /** Credential columns that must never be written through run-sql. */
    const SENSITIVE_WRITE = '/\b(user_pass|user_activation_key|session_tokens|_application_passwords|auth_key|secure_auth_key|logged_in_key|nonce_key|auth_salt|secure_auth_salt|logged_in_salt|nonce_salt)\b/i';

    /** Role / capability keys a write must not set, so run-sql cannot escalate privileges. */
    const ROLE_KEYS = '/\b([a-z0-9_]*capabilities|[a-z0-9_]*user_level|[a-z0-9_]*user_roles)\b/i';

    /**
     * Whether a write statement touches credential columns or role/capability
     * keys. Checked outside string literals so a value that merely contains one
     * of these words does not trip it, while an assignment or a WHERE/VALUES
     * reference to the key does. INSERT does not expose its columns structurally,
     * so the whole statement text (outside strings) is scanned for it.
     *
     * @return string|null The matched sensitive name, or null when clean.
     */
    public function sensitive_write_match() {
        if ( self::KIND_UPDATE !== $this->kind && self::KIND_INSERT !== $this->kind && self::KIND_DELETE !== $this->kind ) {
            return null;
        }

        foreach ( $this->assigned as $col ) {
            if ( preg_match( self::SENSITIVE_WRITE, $col, $m ) || preg_match( self::ROLE_KEYS, $col, $m ) ) {
                return $m[0];
            }
        }

        // Credential COLUMN names appear as bare SQL, so scan outside string
        // literals (a value that merely contains the word must not trip it).
        $bare = $this->sql_outside_strings();
        if ( preg_match( self::SENSITIVE_WRITE, $bare, $m ) ) {
            return $m[0];
        }

        // Role / capability keys are matched as VALUES ('wp_capabilities' in a
        // WHERE or VALUES), so these are scanned across the whole statement,
        // string literals included — a privilege write pins the row by that key.
        if ( preg_match( self::ROLE_KEYS, $this->sql, $m ) ) {
            return $m[0];
        }

        return null;
    }

    /**
     * Every schema named in a table reference (schema.table), lower-cased, so a
     * caller can refuse reaches outside the site's own database. A name counts
     * as a table reference by where it stands — straight after FROM, JOIN, INTO,
     * UPDATE or TABLE, or after a comma in a FROM list — so table-qualified
     * columns (alias.column) are not mistaken for schemas.
     *
     * @return string[]
     */
    public function qualified_schemas() {
        $out    = [];
        $clause = [];
        $n      = count( $this->tokens );

        for ( $i = 0; $i < $n; $i++ ) {
            $t     = $this->tokens[ $i ];
            $depth = $t['depth'];

            if ( 'word' === $t['type'] && in_array( $t['upper'], self::CLAUSES, true ) ) {
                $clause[ $depth ] = $t['upper'];
            }

            if ( ! $this->is_name( $t ) || '.' !== ( $this->tokens[ $i + 1 ]['value'] ?? '' ) || ! isset( $this->tokens[ $i + 2 ] ) || ! $this->is_name( $this->tokens[ $i + 2 ] ) ) {
                continue;
            }

            $before = $i > 0 ? $this->tokens[ $i - 1 ] : null;
            $after_keyword = null !== $before && 'word' === $before['type'] && in_array( $before['upper'], self::TABLE_KEYWORDS, true );
            $in_from_list  = null !== $before && ',' === $before['value'] && 'FROM' === ( $clause[ $depth ] ?? '' );
            $three_part    = '.' === ( $this->tokens[ $i + 3 ]['value'] ?? '' );

            if ( $after_keyword || $in_from_list || $three_part ) {
                $out[] = strtolower( $this->name_of( $t ) );
            }
        }

        return array_values( array_unique( $out ) );
    }

    /* --------------------------------------------------------------------- */

    private function tokenise() {
        $sql   = $this->sql;
        $len   = strlen( $sql );
        $depth = 0;
        $i     = 0;

        while ( $i < $len ) {
            $c = $sql[ $i ];

            if ( ctype_space( $c ) ) {
                $i++;
                continue;
            }

            if ( '#' === $c || ( '-' === $c && '-' === ( $sql[ $i + 1 ] ?? '' ) ) || ( '/' === $c && '*' === ( $sql[ $i + 1 ] ?? '' ) ) ) {
                return 'Comments are not allowed in run-sql statements.';
            }

            if ( ';' === $c ) {
                return 'Only a single statement is allowed.';
            }

            if ( "'" === $c || '"' === $c || '`' === $c ) {
                $end = $this->quoted_end( $sql, $i, $c );
                if ( null === $end ) {
                    return 'Unterminated quoted string or identifier.';
                }
                $this->tokens[] = [ 'type' => '`' === $c ? 'ident' : 'string', 'value' => substr( $sql, $i, $end - $i + 1 ), 'start' => $i, 'end' => $end + 1, 'depth' => $depth ];
                $i              = $end + 1;
                continue;
            }

            if ( preg_match( '/\G[A-Za-z_$@][A-Za-z0-9_$@]*/', $sql, $m, 0, $i ) ) {
                $this->tokens[] = [ 'type' => 'word', 'value' => $m[0], 'upper' => strtoupper( $m[0] ), 'start' => $i, 'end' => $i + strlen( $m[0] ), 'depth' => $depth ];
                $i             += strlen( $m[0] );
                continue;
            }

            if ( preg_match( '/\G[0-9][0-9A-Za-z_.]*/', $sql, $m, 0, $i ) ) {
                $this->tokens[] = [ 'type' => 'number', 'value' => $m[0], 'start' => $i, 'end' => $i + strlen( $m[0] ), 'depth' => $depth ];
                $i             += strlen( $m[0] );
                continue;
            }

            if ( ')' === $c ) {
                $depth--;
                if ( $depth < 0 ) {
                    return 'Unbalanced parentheses.';
                }
            }

            $this->tokens[] = [ 'type' => 'punct', 'value' => $c, 'start' => $i, 'end' => $i + 1, 'depth' => '(' === $c ? $depth : $depth ];

            if ( '(' === $c ) {
                $depth++;
            }
            $i++;
        }

        return 0 === $depth ? null : 'Unbalanced parentheses.';
    }

    private function quoted_end( $sql, $start, $quote ) {
        $len = strlen( $sql );

        for ( $i = $start + 1; $i < $len; $i++ ) {
            if ( '\\' === $sql[ $i ] && '`' !== $quote ) {
                $i++;
                continue;
            }
            if ( $sql[ $i ] === $quote ) {
                if ( ( $sql[ $i + 1 ] ?? '' ) === $quote ) {
                    $i++;
                    continue;
                }
                return $i;
            }
        }

        return null;
    }

    public function sql_outside_strings() {
        $out = '';
        foreach ( $this->tokens as $t ) {
            $out .= ' ' . ( 'string' === $t['type'] ? "''" : $t['value'] );
        }

        return $out;
    }

    private function classify() {
        $verb = $this->word( 0 );

        switch ( $verb ) {
            case 'UPDATE':
                return $this->parse_update();
            case 'DELETE':
                return $this->parse_delete();
            case 'INSERT':
                return $this->parse_insert();
            case 'ALTER':
                return $this->parse_table_verb( 'TABLE', self::KIND_ALTER, 1 );
            case 'CREATE':
                return $this->parse_create();
            case 'DROP':
                return $this->parse_drop();
            case 'TRUNCATE':
                return $this->parse_table_verb( 'TABLE', self::KIND_TRUNCATE, 1, true );
            case 'RENAME':
                return $this->parse_rename();
            case 'OPTIMIZE':
            case 'ANALYZE':
                return $this->parse_table_verb( 'TABLE', self::KIND_MAINTENANCE, 1 );
            case 'SET':
                return $this->parse_set_global();
            case 'SELECT':
            case 'WITH':
            case 'SHOW':
            case 'DESCRIBE':
            case 'EXPLAIN':
                return 'run-sql is for changes. Run reads with atarim/run-select-query.';
            case 'REPLACE':
                return 'REPLACE silently deletes the rows it collides with, so it is not allowed. Use UPDATE for existing rows and INSERT for new ones.';
        }

        return sprintf( '%s statements are not allowed through run-sql.', '' === $verb ? 'These' : $verb );
    }

    private function parse_update() {
        $i = $this->skip_words( 1, [ 'LOW_PRIORITY', 'IGNORE' ] );
        $i = $this->read_table( $i, 'table' );

        if ( null === $i || 'SET' !== $this->word( $i ) ) {
            return 'Only single-table UPDATE … SET … is allowed. To update rows chosen through another table, use WHERE key IN (SELECT …).';
        }

        $where = $this->find_top( 'WHERE', $i + 1 );
        $end   = $this->first_top( self::WHERE_ENDS, null === $where ? $i + 1 : $where + 1 );

        if ( null !== $end && 'RETURNING' === $this->word( $end ) ) {
            return 'RETURNING is not allowed in run-sql.';
        }

        $this->kind     = self::KIND_UPDATE;
        $this->head     = $this->slice( 0, null !== $where ? $where : $end );
        $this->assigned = $this->assigned_columns( $i + 1, null !== $where ? $where : $end );
        $this->where    = null === $where ? null : $this->slice( $where + 1, $end );
        $this->tail     = null === $end ? '' : $this->slice( $end, null );

        return null;
    }

    private function parse_delete() {
        $i = $this->skip_words( 1, [ 'LOW_PRIORITY', 'QUICK', 'IGNORE' ] );

        if ( 'FROM' !== $this->word( $i ) ) {
            return 'Only single-table DELETE FROM … is allowed.';
        }

        $i = $this->read_table( $i + 1, 'table' );

        if ( null === $i ) {
            return 'Could not read the table name.';
        }

        $next = $this->word( $i );

        if ( $i < count( $this->tokens ) && ! in_array( $next, [ 'WHERE', 'ORDER', 'LIMIT' ], true ) ) {
            return 'Only single-table DELETE FROM … is allowed. To delete rows chosen through another table, use WHERE key IN (SELECT …).';
        }

        $where = 'WHERE' === $next ? $i : null;
        $end   = $this->first_top( self::WHERE_ENDS, $i );

        if ( null !== $end && 'RETURNING' === $this->word( $end ) ) {
            return 'RETURNING is not allowed in run-sql.';
        }

        $this->kind  = self::KIND_DELETE;
        $this->head  = $this->slice( 0, null !== $where ? $where : $end );
        $this->where = null === $where ? null : $this->slice( $where + 1, $end );
        $this->tail  = null === $end ? '' : $this->slice( $end, null );

        return null;
    }

    private function parse_insert() {
        $i = $this->skip_words( 1, [ 'LOW_PRIORITY', 'DELAYED', 'HIGH_PRIORITY', 'IGNORE', 'INTO' ] );

        if ( null === $this->read_table( $i, 'table' ) ) {
            return 'Could not read the table name.';
        }

        $on = $this->find_top( 'ON', $i );
        if ( null !== $on && 'DUPLICATE' === $this->word( $on + 1 ) ) {
            return 'ON DUPLICATE KEY UPDATE overwrites existing rows, so it is not allowed. Use INSERT IGNORE for new rows and UPDATE for existing ones.';
        }

        if ( null !== $this->find_top( 'RETURNING', $i ) ) {
            return 'RETURNING is not allowed in run-sql.';
        }

        $this->kind = self::KIND_INSERT;

        return null;
    }

    private function parse_create() {
        $i = $this->skip_words( 1, [ 'UNIQUE', 'FULLTEXT', 'SPATIAL', 'VECTOR' ] );

        if ( 'INDEX' === $this->word( $i ) ) {
            $i = $this->skip_words( $i + 1, [ 'IF', 'NOT', 'EXISTS' ] );
            if ( ! isset( $this->tokens[ $i ] ) || ! $this->is_name( $this->tokens[ $i ] ) || 'ON' !== $this->word( $i + 1 ) ) {
                return 'Use CREATE INDEX name ON table (columns).';
            }
            $this->index = $this->name_of( $this->tokens[ $i ] );
            $this->kind  = self::KIND_CREATE_INDEX;

            return null === $this->read_table( $i + 2, 'table' ) ? 'Could not read the table name.' : null;
        }

        if ( 'TABLE' === $this->word( 1 ) ) {
            $i = $this->skip_words( 2, [ 'IF', 'NOT', 'EXISTS' ] );
            $this->kind = self::KIND_CREATE_TABLE;

            return null === $this->read_table( $i, 'table' ) ? 'Could not read the table name.' : null;
        }

        return 'Only CREATE TABLE and CREATE INDEX are allowed. Functions, procedures, triggers, events, views, users and databases are not.';
    }

    private function parse_drop() {
        if ( 'INDEX' === $this->word( 1 ) ) {
            $i = $this->skip_words( 2, [ 'IF', 'EXISTS' ] );
            if ( ! isset( $this->tokens[ $i ] ) || ! $this->is_name( $this->tokens[ $i ] ) || 'ON' !== $this->word( $i + 1 ) ) {
                return 'Use DROP INDEX name ON table.';
            }
            $this->index = $this->name_of( $this->tokens[ $i ] );
            $this->kind  = self::KIND_DROP_INDEX;

            return null === $this->read_table( $i + 2, 'table', true ) ? 'Could not read the table name.' : null;
        }

        if ( 'TABLE' === $this->word( 1 ) ) {
            $i = $this->skip_words( 2, [ 'IF', 'EXISTS' ] );
            $this->kind = self::KIND_DROP_TABLE;

            return null === $this->read_table( $i, 'table', true ) ? 'Drop one table per statement.' : null;
        }

        return 'Only DROP TABLE (one table) and DROP INDEX are allowed.';
    }

    private function parse_rename() {
        if ( 'TABLE' !== $this->word( 1 ) ) {
            return 'Use RENAME TABLE old TO new.';
        }

        $i = $this->read_table( 2, 'table' );
        if ( null === $i || 'TO' !== $this->word( $i ) ) {
            return 'Use RENAME TABLE old TO new.';
        }

        $this->kind = self::KIND_RENAME;

        return null === $this->read_table( $i + 1, 'new_table', true ) ? 'Rename one table per statement.' : null;
    }

    private function parse_table_verb( $object, $kind, $at, $object_optional = false ) {
        $i = $at;

        if ( $object === $this->word( $i ) ) {
            $i++;
        } elseif ( ! $object_optional ) {
            return sprintf( 'Use %s %s name.', $this->word( 0 ), $object );
        }

        $this->kind = $kind;
        $end        = $this->read_table( $i, 'table' );

        if ( null === $end ) {
            return 'Could not read the table name.';
        }

        $whole = in_array( $kind, [ self::KIND_TRUNCATE, self::KIND_MAINTENANCE ], true );

        return $whole && $end < count( $this->tokens ) ? 'One table per statement.' : null;
    }

    private function parse_set_global() {
        $n = count( $this->tokens );
        $i = 1;

        while ( $i < $n ) {
            if ( 'GLOBAL' !== $this->word( $i ) || ! isset( $this->tokens[ $i + 1 ] ) || ! $this->is_name( $this->tokens[ $i + 1 ] ) || '=' !== ( $this->tokens[ $i + 2 ]['value'] ?? '' ) ) {
                return 'Only SET GLOBAL name = value[, GLOBAL name = value] is allowed.';
            }

            $name  = strtolower( $this->name_of( $this->tokens[ $i + 1 ] ) );
            $start = $i + 3;
            $end   = $this->next_top_comma( $start );

            $this->globals[ $name ] = $this->slice( $start, $end );
            $i                      = null === $end ? $n : $end + 1;
        }

        $this->kind = self::KIND_SET_GLOBAL;

        return empty( $this->globals ) ? 'Name at least one setting.' : null;
    }

    /* ---------------------------- token helpers ---------------------------- */

    private function word( $i ) {
        return isset( $this->tokens[ $i ] ) && 'word' === $this->tokens[ $i ]['type'] ? $this->tokens[ $i ]['upper'] : '';
    }

    private function is_name( array $token ) {
        return 'word' === $token['type'] || 'ident' === $token['type'];
    }

    private function name_of( array $token ) {
        return 'ident' === $token['type'] ? str_replace( '``', '`', substr( $token['value'], 1, -1 ) ) : $token['value'];
    }

    private function skip_words( $i, array $words ) {
        while ( in_array( $this->word( $i ), $words, true ) ) {
            $i++;
        }

        return $i;
    }

    /**
     * Read a table name at token $i into $property. Schema-qualified names are
     * refused: run-sql only works inside the site's own database. Returns the
     * index after the name, or null.
     */
    private function read_table( $i, $property, $must_end = false ) {
        if ( ! isset( $this->tokens[ $i ] ) || ! $this->is_name( $this->tokens[ $i ] ) ) {
            return null;
        }

        if ( '.' === ( $this->tokens[ $i + 1 ]['value'] ?? '' ) ) {
            return null;
        }

        $this->$property = $this->name_of( $this->tokens[ $i ] );

        if ( $must_end && $i + 1 < count( $this->tokens ) ) {
            return null;
        }

        return $i + 1;
    }

    private function find_top( $word, $from ) {
        $n = count( $this->tokens );
        for ( $i = $from; $i < $n; $i++ ) {
            if ( 0 === $this->tokens[ $i ]['depth'] && $word === $this->word( $i ) ) {
                return $i;
            }
        }

        return null;
    }

    private function first_top( array $words, $from ) {
        $n = count( $this->tokens );
        for ( $i = $from; $i < $n; $i++ ) {
            if ( 0 === $this->tokens[ $i ]['depth'] && in_array( $this->word( $i ), $words, true ) ) {
                if ( 'ORDER' === $this->word( $i ) && 'BY' !== $this->word( $i + 1 ) ) {
                    continue;
                }
                return $i;
            }
        }

        return null;
    }

    private function next_top_comma( $from ) {
        $n = count( $this->tokens );
        for ( $i = $from; $i < $n; $i++ ) {
            if ( 0 === $this->tokens[ $i ]['depth'] && ',' === $this->tokens[ $i ]['value'] && 'punct' === $this->tokens[ $i ]['type'] ) {
                return $i;
            }
        }

        return null;
    }

    /** Column names on the left of each top-level assignment in an UPDATE's SET list. */
    private function assigned_columns( $from, $to ) {
        $to      = null === $to ? count( $this->tokens ) : $to;
        $columns = [];
        $expect  = true;

        for ( $i = $from; $i < $to; $i++ ) {
            $t = $this->tokens[ $i ];
            if ( $expect && $this->is_name( $t ) ) {
                $name = $this->name_of( $t );
                if ( '.' === ( $this->tokens[ $i + 1 ]['value'] ?? '' ) && isset( $this->tokens[ $i + 2 ] ) ) {
                    $name = $this->name_of( $this->tokens[ $i + 2 ] );
                }
                $columns[] = $name;
                $expect    = false;
            }
            if ( 0 === $t['depth'] && 'punct' === $t['type'] && ',' === $t['value'] ) {
                $expect = true;
            }
        }

        return $columns;
    }

    /** Source text from token $from up to (not including) token $to; null $to runs to the end. */
    private function slice( $from, $to ) {
        if ( ! isset( $this->tokens[ $from ] ) ) {
            return '';
        }

        $start = $this->tokens[ $from ]['start'];
        $end   = null === $to || ! isset( $this->tokens[ $to ] ) ? strlen( $this->sql ) : $this->tokens[ $to ]['start'];

        return trim( substr( $this->sql, $start, $end - $start ) );
    }
}
