<?php

/**
 * Theme filters.
 */

namespace App;

/**
 * Add "… Continued" to the excerpt.
 *
 * @return string
 */
add_filter('excerpt_more', function () {
    return sprintf(' &hellip; <a href="%s">%s</a>', get_permalink(), __('Continued', 'sage'));
});

/** Los feeds temáticos solo distribuyen la presentación pública de cada lección. */
function cde_tag_feed_summary(string $content): string
{
    if (!is_tax('etiqueta_cde') || get_post_type() !== 'cde') {
        return $content;
    }

    return wp_kses_post((string) get_post_meta(get_the_ID(), 'rich_excerpt', true));
}

add_filter('the_content_feed', __NAMESPACE__ . '\\cde_tag_feed_summary');
add_filter('the_excerpt_rss', __NAMESPACE__ . '\\cde_tag_feed_summary');
