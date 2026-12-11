<?php
if (! defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

/**
 * Gives the pages a website published from Atarim the tags a search engine or a
 * shared link reads: a description and Open Graph tags. WordPress prints none of
 * these itself, so a new site without an SEO plugin would otherwise have no
 * description at all.
 *
 * Only pages Atarim published (they carry the _atarim_website_page mark) get
 * them, and only while no SEO plugin is active: an SEO plugin owns these tags
 * and printing them twice would contradict it.
 */
class AVCF_Website_Meta {
    const PAGE_META = '_atarim_website_page';

    public function __construct() {
        add_action('wp_head', [$this, 'print_tags'], 1);
    }

    /**
     * Whether an SEO plugin that prints these tags is active.
     *
     * @return bool
     */
    private function seo_plugin_active() {
        $active = defined('WPSEO_VERSION')
            || defined('RANK_MATH_VERSION')
            || defined('AIOSEO_VERSION')
            || defined('SEOPRESS_VERSION')
            || defined('THE_SEO_FRAMEWORK_VERSION')
            || defined('SLIM_SEO_VER')
            || defined('SQ_VERSION')
            || defined('SMARTCRAWL_VERSION')
            // Genesis prints its own description while no SEO plugin does.
            || function_exists('genesis');

        /**
         * Filters whether another plugin already prints the page description and
         * Open Graph tags, so Atarim leaves them to it.
         *
         * @param bool $active
         */
        return (bool) apply_filters('avcf_website_meta_seo_plugin_active', $active);
    }

    public function print_tags() {
        if (! is_singular('page') || $this->seo_plugin_active()) {
            return;
        }

        $post = get_queried_object();
        if (! $post instanceof WP_Post || get_post_meta($post->ID, self::PAGE_META, true) === '') {
            return;
        }

        // A page behind a password, a draft or a preview says nothing about itself.
        if ($post->post_status !== 'publish' || post_password_required($post)) {
            return;
        }

        $description = wp_trim_words(trim(preg_replace('/\s+/', ' ', wp_strip_all_tags((string) $post->post_excerpt))), 40, '...');
        $is_front    = (int) get_option('page_on_front') === (int) $post->ID;
        $site_name   = get_bloginfo('name');
        $title       = $is_front && $site_name !== '' ? $site_name : get_the_title($post);
        $image       = $this->image($post);

        $tags = [];
        if ($description !== '') {
            $tags[] = ['name', 'description', $description];
        }

        // Jetpack prints its own Open Graph tags when a sharing module is on.
        if (apply_filters('jetpack_enable_open_graph', false)) {
            $this->print_meta($tags);
            return;
        }

        $tags[] = ['property', 'og:type', 'website'];
        $tags[] = ['property', 'og:title', $title];
        if ($description !== '') {
            $tags[] = ['property', 'og:description', $description];
        }
        $tags[] = ['property', 'og:url', get_permalink($post)];
        if ($site_name !== '') {
            $tags[] = ['property', 'og:site_name', $site_name];
        }
        if ($image) {
            $tags[] = ['property', 'og:image', $image[0]];
            if (! empty($image[1]) && ! empty($image[2])) {
                $tags[] = ['property', 'og:image:width', (string) $image[1]];
                $tags[] = ['property', 'og:image:height', (string) $image[2]];
            }
        }
        $tags[] = ['name', 'twitter:card', $image ? 'summary_large_image' : 'summary'];

        $this->print_meta($tags);
    }

    /**
     * @param array<int, array{0: string, 1: string, 2: string}> $tags
     */
    private function print_meta($tags) {
        foreach ($tags as $tag) {
            $content = in_array($tag[1], ['og:url', 'og:image'], true) ? esc_url($tag[2]) : esc_attr($tag[2]);
            printf("<meta %s=\"%s\" content=\"%s\" />\n", esc_attr($tag[0]), esc_attr($tag[1]), $content);
        }
    }

    /**
     * The page's featured image, or else the first image from the media library
     * in its content.
     *
     * @param WP_Post $post
     * @return array{0: string, 1: int, 2: int}|null url, width and height
     */
    private function image($post) {
        $id = (int) get_post_thumbnail_id($post);
        if (! $id && preg_match('/<img\b[^>]*\bclass="[^"]*\bwp-image-(\d+)\b/', (string) $post->post_content, $found)) {
            $id = (int) $found[1];
        }
        $image = $id ? wp_get_attachment_image_src($id, 'large') : false;

        return $image ? [(string) $image[0], (int) $image[1], (int) $image[2]] : null;
    }
}

new AVCF_Website_Meta();
