<?php
/**
 * Fusion Builder (Avada) — MCP content abilities.
 *
 * Fusion stores content as standard WordPress shortcodes in post_content. These
 * abilities read the structure and create new elements. Edit and delete (a
 * separate pass) splice an element's exact byte span so untouched content is
 * never altered; create is additive and inserts a built shortcode at a chosen
 * position without changing any existing bytes.
 *
 * Built on AVCF_Fusion_Parser (byte-offset parser). Writes keep
 * fusion_builder_status = active and verify the change by read-back.
 * NOT runtime-tested here.
 *
 * @package atarim-visual-collaboration
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class AVCF_Abilities_Fusion extends AVCF_Abilities_Base {

    /** @var AVCF_Avada_Detector */
    private $detector;

    /** @var AVCF_Fusion_Parser */
    private $parser;

    public function __construct() {
        $this->detector = new AVCF_Avada_Detector();
        $this->parser   = new AVCF_Fusion_Parser();
    }

    public function register() {
        if ( ! $this->detector->avcf_avada_is_available() ) {
            return;
        }
        $this->register_get_content();
        $this->register_create_element();
    }

    /* ---------------------------------------------------------------- helpers */

    /** A post is a Fusion page when its builder status is active. */
    private function is_fusion_page( $post_id ) {
        return 'active' === get_post_meta( (int) $post_id, 'fusion_builder_status', true );
    }

    private function can_edit( $post_id ) {
        return current_user_can( 'edit_post', (int) $post_id );
    }

    /** Build a flat, readable outline of the parsed tree for the agent. */
    private function outline( $nodes, $path = '' ) {
        $out = [];
        $idx = 0;
        foreach ( $nodes as $node ) {
            $here = ( $path === '' ) ? (string) $idx : $path . '.' . $idx;
            $entry = [
                'path' => $here,
                'tag'  => $node['tag'],
            ];
            if ( ! empty( $node['atts'] ) ) {
                $entry['atts'] = $node['atts'];
            }
            // Only include inline content for atomic (childless) elements, trimmed.
            if ( empty( $node['children'] ) && ! $node['self_closing'] && $node['content'] !== '' ) {
                $text = trim( wp_strip_all_tags( $node['content'] ) );
                if ( $text !== '' ) {
                    $entry['text'] = mb_substr( $text, 0, 300 );
                }
            }
            if ( ! empty( $node['children'] ) ) {
                $entry['children'] = $this->outline( $node['children'], $here );
            }
            $out[] = $entry;
            $idx++;
        }
        return $out;
    }

    /**
     * Build a single element's shortcode string from type + attrs + content.
     * Emits only the attributes given (Fusion fills the rest with defaults).
     * element_content (if provided) becomes the inner content, not an attribute.
     */
    private function build_shortcode( $type, $atts, $content ) {
        $type = preg_replace( '/[^a-z0-9_]/', '', (string) $type );
        $pairs = '';
        foreach ( (array) $atts as $k => $v ) {
            $k = preg_replace( '/[^a-z0-9_]/', '', (string) $k );
            if ( $k === '' || $k === 'element_content' ) {
                continue;
            }
            // Values are written raw inside double quotes, matching Fusion's
            // serializer. A double-quote in a value would break the attribute, so
            // it is stripped (Fusion does not store raw double quotes in attrs).
            $val = str_replace( '"', '', (string) $v );
            $pairs .= ' ' . $k . '="' . $val . '"';
        }
        $content = (string) $content;
        if ( $content === '' ) {
            // Self-close atomic empties, except the two that always keep a close tag.
            if ( in_array( $type, [ 'fusion_text', 'fusion_code' ], true ) ) {
                return '[' . $type . $pairs . '][/' . $type . ']';
            }
            return '[' . $type . $pairs . ' /]';
        }
        return '[' . $type . $pairs . ']' . $content . '[/' . $type . ']';
    }

    /** Wrap an element shortcode in a full container/row/column section. */
    private function wrap_section( $element_sc, $column_type = '1_1' ) {
        $column_type = preg_replace( '/[^0-9_]/', '', (string) $column_type );
        if ( $column_type === '' ) {
            $column_type = '1_1';
        }
        return '[fusion_builder_container type="flex"]'
            . '[fusion_builder_row]'
            . '[fusion_builder_column type="' . $column_type . '" layout="' . $column_type . '"]'
            . $element_sc
            . '[/fusion_builder_column]'
            . '[/fusion_builder_row]'
            . '[/fusion_builder_container]';
    }

    private function save_content( $post_id, $new_content ) {
        $result = wp_update_post( wp_slash( [ 'ID' => (int) $post_id, 'post_content' => $new_content ] ), true );
        if ( is_wp_error( $result ) ) {
            return $result;
        }
        if ( 'active' !== get_post_meta( (int) $post_id, 'fusion_builder_status', true ) ) {
            update_post_meta( (int) $post_id, 'fusion_builder_status', 'active' );
        }
        return true;
    }

    private function rw_meta( $destructive ) {
        return [
            'mcp' => [ 'public' => true, 'type' => 'tool' ],
            'annotations' => [ 'readonly' => false, 'destructive' => (bool) $destructive, 'idempotent' => false ],
        ];
    }

    private function ro_meta() {
        return [
            'mcp' => [ 'public' => true, 'type' => 'tool' ],
            'annotations' => [ 'readonly' => true, 'destructive' => false, 'idempotent' => true ],
        ];
    }

    /* -------------------------------------------------------------- abilities */

    private function register_get_content() {
        $self = $this;
        wp_register_ability( 'atarim/fusion-get-content', [
            'label'        => 'Get Fusion (Avada) Content',
            'category'     => 'atarim',
            'description'  => 'Read the Fusion Builder structure of a page: its containers, rows, columns and elements as a nested outline, each with a path (e.g. "0.0.0.1"), tag, attributes and (for text elements) the text. Use the path/text to target fusion-edit-element or fusion-delete-element. Read-only.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'post_id' => [ 'type' => 'integer', 'description' => 'The page/post id.' ],
                ],
                'required' => [ 'post_id' ],
                'additionalProperties' => false,
            ],
            'output_schema'=> [
                'type' => 'object',
                'properties' => [
                    'success'  => [ 'type' => 'boolean' ],
                    'is_fusion'=> [ 'type' => 'boolean' ],
                    'outline'  => [ 'type' => 'array' ],
                    'message'  => [ 'type' => 'string' ],
                ],
                'required' => [ 'success', 'message' ],
            ],
            'execute_callback' => function( $input = [] ) use ( $self ) {
                $post_id = isset( $input['post_id'] ) ? (int) $input['post_id'] : 0;
                $post = $post_id ? get_post( $post_id ) : null;
                if ( ! $post ) {
                    return [ 'success' => false, 'message' => 'A valid post_id is required.' ];
                }
                if ( ! $self->can_edit_public( $post_id ) ) {
                    return [ 'success' => false, 'message' => 'Permission denied.' ];
                }
                if ( ! $self->is_fusion_page_public( $post_id ) ) {
                    return [ 'success' => true, 'is_fusion' => false, 'outline' => [], 'message' => 'This page is not built with Fusion Builder (fusion_builder_status is not active).' ];
                }
                $nodes = $self->parse_public( $post->post_content );
                return [
                    'success'   => true,
                    'is_fusion' => true,
                    'outline'   => $self->outline_public( $nodes ),
                    'message'   => 'OK.',
                ];
            },
            'permission_callback' => function() { return current_user_can( 'edit_posts' ); },
            'meta' => $this->ro_meta(),
        ] );
    }

    private function register_create_element() {
        $self = $this;
        wp_register_ability( 'atarim/fusion-create-element', [
            'label'        => 'Create Fusion (Avada) Element',
            'category'     => 'atarim',
            'description'  => 'Add a new Fusion element to a page. Provide the element type (e.g. fusion_title, fusion_button, fusion_text), its attributes, and optional content (the text/HTML between the tags). By default a full container/row/column section is created and appended to the end of the page; set as_section:false to insert the bare element at the end of the first column instead. Existing content is never changed - the new element is inserted, nothing else is touched. Call fusion-get-content first to see the page.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'post_id'     => [ 'type' => 'integer', 'description' => 'The page/post id.' ],
                    'type'        => [ 'type' => 'string', 'description' => 'Fusion element tag, e.g. fusion_title, fusion_button, fusion_text, fusion_imageframe.' ],
                    'attributes'  => [ 'type' => 'object', 'description' => 'Element attributes as key/value pairs. Only the ones you set are written; Fusion fills the rest with its defaults.' ],
                    'content'     => [ 'type' => 'string', 'description' => 'Inner content (text or HTML) for elements that take it, e.g. the heading text for fusion_title.' ],
                    'as_section'  => [ 'type' => 'boolean', 'default' => true, 'description' => 'true (default): wrap in a new container/row/column appended to the page. false: insert the bare element at the end of the first column.' ],
                    'column_type' => [ 'type' => 'string', 'default' => '1_1', 'description' => 'Column width for the new section (e.g. 1_1, 1_2, 1_3). Only used when as_section is true.' ],
                ],
                'required' => [ 'post_id', 'type' ],
                'additionalProperties' => false,
            ],
            'output_schema'=> [
                'type' => 'object',
                'properties' => [
                    'success'  => [ 'type' => 'boolean' ],
                    'inserted' => [ 'type' => 'string', 'description' => 'The shortcode that was inserted.' ],
                    'verified' => [ 'type' => 'boolean' ],
                    'message'  => [ 'type' => 'string' ],
                ],
                'required' => [ 'success', 'message' ],
            ],
            'execute_callback' => function( $input = [] ) use ( $self ) {
                $post_id = isset( $input['post_id'] ) ? (int) $input['post_id'] : 0;
                $type    = isset( $input['type'] ) ? (string) $input['type'] : '';
                $post    = $post_id ? get_post( $post_id ) : null;

                if ( ! $post || $type === '' ) {
                    return [ 'success' => false, 'message' => 'A valid post_id and element type are required.' ];
                }
                if ( ! $self->can_edit_public( $post_id ) ) {
                    return [ 'success' => false, 'message' => 'Permission denied.' ];
                }
                if ( ! $self->is_fusion_page_public( $post_id ) ) {
                    return [ 'success' => false, 'message' => 'This page is not built with Fusion Builder, so a Fusion element cannot be added. Convert the page in Avada first.' ];
                }

                $atts       = isset( $input['attributes'] ) && is_array( $input['attributes'] ) ? $input['attributes'] : [];
                $content    = isset( $input['content'] ) ? (string) $input['content'] : '';
                $as_section = ! isset( $input['as_section'] ) || (bool) $input['as_section'];
                $col_type   = isset( $input['column_type'] ) ? (string) $input['column_type'] : '1_1';

                $element_sc = $self->build_shortcode_public( $type, $atts, $content );
                $existing   = (string) $post->post_content;

                if ( $as_section ) {
                    // Append a whole new section. Purely additive.
                    $new_content = $existing . $self->wrap_section_public( $element_sc, $col_type );
                } else {
                    // Insert at the end of the first column (before its closing tag).
                    $nodes = $self->parse_public( $existing );
                    $col   = $self->first_column( $nodes );
                    if ( null === $col ) {
                        return [ 'success' => false, 'message' => 'No column found to insert into. Use as_section:true to append a new section instead.' ];
                    }
                    // Splice the element in just before the column content ends.
                    $at = $col['content_end'];
                    $new_content = substr( $existing, 0, $at ) . $element_sc . substr( $existing, $at );
                }

                $saved = $self->save_content_public( $post_id, $new_content );
                if ( is_wp_error( $saved ) ) {
                    return [ 'success' => false, 'message' => 'Could not save: ' . $saved->get_error_message() ];
                }

                $after    = get_post( $post_id );
                $verified = $after && strpos( (string) $after->post_content, $element_sc ) !== false;

                return [
                    'success'  => true,
                    'inserted' => $element_sc,
                    'verified' => $verified,
                    'message'  => $verified ? 'Element created.' : 'Element written but could not be confirmed in the saved content.',
                ];
            },
            'permission_callback' => function() { return current_user_can( 'edit_posts' ); },
            'meta' => $this->rw_meta( false ),
        ] );
    }

    /** Find the first column node (depth-first) to insert into. */
    private function first_column( $nodes ) {
        foreach ( $nodes as $node ) {
            if ( in_array( $node['tag'], [ 'fusion_builder_column', 'fusion_builder_column_inner' ], true ) ) {
                return $node;
            }
            if ( ! empty( $node['children'] ) ) {
                $found = $this->first_column( $node['children'] );
                if ( null !== $found ) {
                    return $found;
                }
            }
        }
        return null;
    }

    /* Public shims so the closures can reach private helpers without $this binding issues. */
    public function can_edit_public( $id ) { return $this->can_edit( $id ); }
    public function is_fusion_page_public( $id ) { return $this->is_fusion_page( $id ); }
    public function parse_public( $content ) { return $this->parser->parse( (string) $content ); }
    public function outline_public( $nodes ) { return $this->outline( $nodes ); }
    public function build_shortcode_public( $type, $atts, $content ) { return $this->build_shortcode( $type, $atts, $content ); }
    public function wrap_section_public( $sc, $col ) { return $this->wrap_section( $sc, $col ); }
    public function save_content_public( $id, $content ) { return $this->save_content( $id, $content ); }
}
