<?php
/**
 * Fusion Builder shortcode parser.
 *
 * Fusion stores content as standard WordPress shortcodes. Because Fusion uses
 * distinct tag names for nested structures (fusion_builder_row_inner /
 * fusion_builder_column_inner), a shortcode never contains another of the SAME
 * tag, so open/close matching for a given tag is unambiguous.
 *
 * This parser records each element's EXACT byte offsets in the original string,
 * so edit/delete can splice a single element's span and leave every other byte
 * untouched (byte-faithful round-trip). It never re-serialises content it was
 * not asked to change.
 *
 * Each parsed node:
 *   tag          string   e.g. 'fusion_title'
 *   atts         array    parsed attributes (via shortcode_parse_atts)
 *   atts_raw     string   the raw attribute text, exactly as written
 *   content      string   inner content (between tags), exactly as written
 *   self_closing bool     true for [tag /] with no closing tag
 *   start        int      byte offset of the opening '['
 *   end          int      byte offset just AFTER the closing ']' (exclusive)
 *   content_start int     byte offset where inner content begins (or -1)
 *   content_end   int     byte offset where inner content ends (or -1)
 *   children     array    child nodes parsed from content (same shape)
 *
 * @package atarim-visual-collaboration
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class AVCF_Fusion_Parser {

    /**
     * Parse a shortcode string into a flat-with-children node tree, scanning only
     * the given tag names at this level. Offsets in returned nodes are absolute
     * (relative to the start of $full, using $base as the offset of $text within it).
     *
     * @param string   $text  The text to scan.
     * @param string[] $tags  Tag names valid at this level (empty = any Fusion tag).
     * @param int      $base  Absolute offset of $text within the whole document.
     * @return array[] Nodes in document order.
     */
    public function parse( $text, $tags = [], $base = 0 ) {
        $nodes = [];
        $len   = strlen( $text );
        $i     = 0;

        while ( $i < $len ) {
            // Find the next '[' that opens a shortcode we care about.
            $open = strpos( $text, '[', $i );
            if ( false === $open ) {
                break;
            }

            $parsed = $this->match_shortcode_at( $text, $open, $tags );
            if ( null === $parsed ) {
                $i = $open + 1;
                continue;
            }

            // Absolute offsets.
            $node = [
                'tag'           => $parsed['tag'],
                'atts_raw'      => $parsed['atts_raw'],
                'atts'          => $parsed['atts_raw'] !== '' ? (array) shortcode_parse_atts( $parsed['atts_raw'] ) : [],
                'content'       => $parsed['content'],
                'self_closing'  => $parsed['self_closing'],
                'start'         => $base + $parsed['start'],
                'end'           => $base + $parsed['end'],
                'content_start' => $parsed['content_start'] >= 0 ? $base + $parsed['content_start'] : -1,
                'content_end'   => $parsed['content_end'] >= 0 ? $base + $parsed['content_end'] : -1,
                'children'      => [],
            ];

            // Recurse into inner content for the next level's tags.
            if ( ! $parsed['self_closing'] && $parsed['content'] !== '' ) {
                $child_tags = $this->child_tags( $parsed['tag'] );
                if ( false !== $child_tags ) {
                    $node['children'] = $this->parse(
                        $parsed['content'],
                        $child_tags,
                        $base + $parsed['content_start']
                    );
                }
            }

            $nodes[] = $node;
            $i       = $parsed['end'];
        }

        return $nodes;
    }

    /**
     * Try to match a single shortcode beginning at $open in $text.
     * Returns null if $open is not the start of a wanted shortcode.
     *
     * Offsets returned are relative to $text.
     */
    private function match_shortcode_at( $text, $open, $tags ) {
        // Shortcode opening: [tag atts] or [tag atts /]  (tag = word chars / hyphen)
        if ( ! preg_match( '/\G\[([a-zA-Z0-9_]+)((?:[^\]\[]*))\]/', $text, $m, 0, $open ) ) {
            return null;
        }
        $tag      = $m[1];
        $after_op = $open + strlen( $m[0] );

        // Only tags we care about at this level (empty $tags = any Fusion tag).
        if ( ! empty( $tags ) && ! in_array( $tag, $tags, true ) ) {
            return null;
        }
        if ( empty( $tags ) && strpos( $tag, 'fusion_' ) !== 0 && strpos( $tag, 'awb_' ) !== 0 ) {
            return null;
        }

        $raw_inside = $m[2];

        // Self-closing form: [tag ... /]
        if ( preg_match( '#/\s*$#', $raw_inside ) ) {
            $atts_raw = preg_replace( '#\s*/\s*$#', '', $raw_inside );
            return [
                'tag'           => $tag,
                'atts_raw'      => trim( $atts_raw ),
                'content'       => '',
                'self_closing'  => true,
                'start'         => $open,
                'end'           => $after_op,
                'content_start' => -1,
                'content_end'   => -1,
            ];
        }

        // Paired form: find the MATCHING [/tag]. Fusion guarantees no same-tag
        // self-nesting, so the next [/tag] is the correct close.
        $close_needle = '[/' . $tag . ']';
        $close        = strpos( $text, $close_needle, $after_op );
        if ( false === $close ) {
            // No closing tag: treat as a bare/self-contained open (rare; e.g. a
            // malformed or atomic use). Record just the opening span.
            return [
                'tag'           => $tag,
                'atts_raw'      => trim( $raw_inside ),
                'content'       => '',
                'self_closing'  => true,
                'start'         => $open,
                'end'           => $after_op,
                'content_start' => -1,
                'content_end'   => -1,
            ];
        }

        $content     = substr( $text, $after_op, $close - $after_op );
        $end         = $close + strlen( $close_needle );

        return [
            'tag'           => $tag,
            'atts_raw'      => trim( $raw_inside ),
            'content'       => $content,
            'self_closing'  => false,
            'start'         => $open,
            'end'           => $end,
            'content_start' => $after_op,
            'content_end'   => $close,
        ];
    }

    /**
     * Which tags are valid inside a given parent tag. Returns false when we
     * should not recurse (atomic element content is not Fusion structure).
     */
    private function child_tags( $parent ) {
        switch ( $parent ) {
            case 'fusion_builder_container':
                return [ 'fusion_builder_row' ];
            case 'fusion_builder_row':
                return [ 'fusion_builder_column' ];
            case 'fusion_builder_column':
                // Columns hold elements, plus nested rows via the _inner variant.
                return []; // empty = any Fusion/awb element (incl. row_inner)
            case 'fusion_builder_column_inner':
                return [];
            case 'fusion_builder_row_inner':
                return [ 'fusion_builder_column_inner' ];
            default:
                // Atomic element: do not treat its inner HTML as Fusion structure.
                return false;
        }
    }

    /**
     * Rebuild a node's exact original shortcode string from its recorded parts.
     * Used by the round-trip self-test to prove byte-faithful parsing.
     */
    public function emit( $node ) {
        $atts = $node['atts_raw'] !== '' ? ' ' . $node['atts_raw'] : '';
        if ( $node['self_closing'] ) {
            // We do not know if the original was "[tag /]" vs "[tag]"; emit is only
            // used for identity checks on paired nodes. Self-closing identity is
            // checked via span compare instead (see the test harness).
            return '[' . $node['tag'] . $atts . ']';
        }
        return '[' . $node['tag'] . $atts . ']' . $node['content'] . '[/' . $node['tag'] . ']';
    }
}
