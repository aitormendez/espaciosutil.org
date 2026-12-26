<?php

declare(strict_types=1);

namespace EspacioSutil\Mobile;

final class LessonSearch
{
    private const PAGE_SIZE = 10;
    private const STOP = ['de', 'del', 'el', 'la', 'las', 'los', 'en', 'un', 'una'];

    private static function fold(string $text): string
    {
        return strtr(mb_strtolower($text, 'UTF-8'), [
            'á'=>'a', 'é'=>'e', 'í'=>'i', 'ó'=>'o', 'ú'=>'u', 'ü'=>'u',
            "n\u{0303}"=>'ñ', "\u{0301}"=>'', "\u{0308}"=>'',
        ]);
    }

    private static function words(string $text): string
    {
        return trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', self::fold($text)));
    }

    // La posición se expresa en caracteres para poder recortar el fragmento original.
    private static function position(string $text, string $term): int|false
    {
        if (mb_strlen($term) !== 2) {
            return mb_strpos($text, $term);
        }
        $pattern = '/(?<![\p{L}\p{N}])' . preg_quote($term, '/') . '(?![\p{L}\p{N}])/u';
        if (!preg_match($pattern, $text, $match, PREG_OFFSET_CAPTURE)) {
            return false;
        }
        return mb_strlen(substr($text, 0, $match[0][1]));
    }

    // Mismo contenido legible que en el visor. No buscar en atributos, enlaces ni metadatos de bloques.
    private static function text(array $blocks): string
    {
        $parts = [];
        foreach ($blocks as $block) {
            if (isset($block['content'])) {
                $parts[] = implode('', array_column($block['content'], 'text'));
            }
            foreach ($block['items'] ?? [] as $item) {
                $parts[] = self::text($item);
            }
        }
        return implode(' ', $parts);
    }

    private static function studyText(object $post): string
    {
        $parser = new Study();
        $parts = [];
        foreach ([get_post_meta($post->ID, 'rich_excerpt', true), $post->post_excerpt, $post->post_content] as $html) {
            $parts[] = self::text($parser->document((string) $html));
        }
        return implode(' ', $parts);
    }

    private static function snippet(string $text, array $missing, string $phrase): ?string
    {
        $plain = trim(preg_replace('/\s+/u', ' ', $text));
        $plain = strtr($plain, ["n\u{0303}"=>'ñ', "N\u{0303}"=>'Ñ']);
        $plain = str_replace(["\u{0301}", "\u{0308}"], '', $plain);
        $folded = self::fold($plain);
        $first = null;
        $short = null;
        foreach ($missing as $term) {
            $position = self::position($folded, $term);
            if ($position === false) {
                return null;
            }
            $first ??= $position;
            if (mb_strlen($term) === 2) {
                $short ??= $position;
            }
        }
        $at = $short ?? mb_strpos($folded, $phrase);
        if ($at === false) {
            $at = $first;
        }
        $length = mb_strlen($plain);
        if ($length <= 200) {
            return $plain;
        }
        $start = min($length - 198, max(0, $at - 55));
        if ($start && ($space = mb_strpos($plain, ' ', $start)) !== false && $space < $at) {
            $start = $space + 1;
        }
        $slice = mb_substr($plain, $start, 198);
        return ($start ? '…' : '') . trim($slice) . ($length > $start + 198 ? '…' : '');
    }

    // La sesión y la membresía ya se han validado en API::dispatch.
    public static function read(int $user, array $body): array|\WP_Error
    {
        return self::page($user, $body);
    }

    public static function publicPage(array $body): array|\WP_Error
    {
        return self::page(null, $body);
    }

    private static function page(?int $user, array $body): array|\WP_Error
    {
        $public = $user === null;
        $phrase = self::words($body['query']);
        $terms = array_unique(array_filter(explode(' ', $phrase),
            static fn($term) => mb_strlen($term) >= 2 && !in_array($term, self::STOP, true)));
        if (!$terms) {
            return Access::error('invalid_request', 422);
        }
        $posts = get_posts([
            'post_type'=>'cde', 'post_status'=>'publish', 'posts_per_page'=>-1,
            'orderby'=>['menu_order'=>'ASC', 'ID'=>'ASC'], 'suppress_filters'=>$public,
        ]);
        $results = [];
        foreach ($posts as $post) {
            $id = (int) $post->ID;
            if ($public ? !PublicLessons::active($post) : Access::lesson($id, $user, false) !== true) {
                continue;
            }
            $title = self::words($public ? PublicLessons::title($post) : html_entity_decode(wp_strip_all_tags(get_the_title($id)), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $missing = array_filter($terms, static fn($term) => self::position($title, $term) === false);
            $snippet = null;
            if ($missing) {
                $text = $public ? PublicLessons::indexableText($id) : self::studyText($post);
                $snippet = $text === null ? null : self::snippet($text, $missing, $phrase);
            }
            if ($missing && $snippet === null) {
                continue;
            }
            $rank = $missing ? 2 : (str_contains($title, $phrase) ? 0 : 1);
            $results[$id] = ['rank'=>$rank, 'order'=>(int) $post->menu_order, 'lesson_id'=>$id, 'snippet'=>$snippet];
        }
        usort($results, static fn($a, $b) => $a['rank'] <=> $b['rank'] ?: $a['order'] <=> $b['order']
            ?: strcmp((string) $a['lesson_id'], (string) $b['lesson_id']));
        $page = (int) $body['page'];
        $total = count($results);
        $slice = $page > $total ? [] : array_slice($results, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE);
        $items = array_map(static fn($row) => ['lesson_id'=>$row['lesson_id'], 'snippet'=>$row['snippet']], $slice);
        return compact('total', 'page', 'items');
    }
}
