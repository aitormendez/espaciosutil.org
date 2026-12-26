<?php

declare(strict_types=1);

namespace EspacioSutil\Mobile;

/** Only the fields visible before the membership gate in content-single-cde. */
final class PublicLessons
{
    private static function visible($post): bool
    {
        return $post && $post->post_type === 'cde' && $post->post_status === 'publish'
            && $post->post_password === '' && trim($post->post_title) !== '';
    }

    public static function active($post): bool
    {
        return self::visible($post) && get_post_meta($post->ID, 'active_lesson', true) === '1';
    }

    public static function heading($post): bool
    {
        return self::visible($post) && get_post_meta($post->ID, 'active_lesson', true) === '0';
    }

    public static function title($post): string
    {
        return trim(wp_strip_all_tags(html_entity_decode($post->post_title, ENT_QUOTES | ENT_HTML5, 'UTF-8'), true));
    }

    /** Never invoke the_content, render blocks, expand shortcodes or pass image/link attributes. */
    private static function introduction(array $blocks): array
    {
        $paragraphs = [];
        foreach ($blocks as $block) {
            $runs = [];
            foreach ($block['content'] ?? [] as $run) {
                $runs[] = [
                    'text' => $run['text'], 'bold' => $run['bold'], 'italic' => $run['italic'],
                    'code' => $run['code'], 'href' => null,
                ];
            }
            if ($runs) {
                $paragraphs[] = ['type'=>'paragraph', 'content'=>$runs];
            }
            foreach ($block['items'] ?? [] as $item) {
                array_push($paragraphs, ...self::introduction($item));
            }
        }
        return $paragraphs;
    }

    public static function lesson(int $id): array|\WP_Error
    {
        $post = get_post($id);
        if (!self::active($post)) {
            return Access::error('lesson_unavailable', 404);
        }
        // Read ACF's stored fields directly, without formatting hooks or embedded players.
        $html = strip_shortcodes((string) get_post_meta($id, 'rich_excerpt', true));
        $introduction = self::introduction((new Study())->document($html));
        $subindex = [];
        $count = (int) get_post_meta($id, 'lesson_subindex_items', true);
        if ($count > 1000) {
            throw new \RuntimeException('Subíndice demasiado grande.');
        }
        for ($i = 0; $i < $count; $i++) {
            $prefix = 'lesson_subindex_items_' . $i . '_';
            $title = trim(wp_strip_all_tags((string) get_post_meta($id, $prefix . 'title', true), true));
            if ($title === '') {
                continue;
            }
            preg_match('/\d+/', (string) get_post_meta($id, $prefix . 'level', true), $match);
            $subindex[] = ['level'=>max(1, min(4, (int) ($match[0] ?? 1))), 'title'=>$title];
        }
        return ['id'=>$id, 'title'=>self::title($post), 'introduction'=>$introduction, 'subindex'=>$subindex];
    }

    public static function indexableText(int $id): ?string
    {
        $lesson = self::lesson($id);
        if (is_wp_error($lesson)) {
            return null;
        }
        $parts = [];
        foreach ($lesson['introduction'] as $paragraph) {
            $parts[] = implode('', array_column($paragraph['content'], 'text'));
        }
        return implode(' ', array_merge($parts, array_column($lesson['subindex'], 'title')));
    }
}
