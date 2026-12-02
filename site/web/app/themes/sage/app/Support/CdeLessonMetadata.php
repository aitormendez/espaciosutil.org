<?php

declare(strict_types=1);

namespace App\Support;

use EspacioSutil\Cde\Families;

use function count;
use function is_array;
use function is_int;
use function is_object;
use function is_string;

/** Read-only presentation data. Strings are data, not HTML: escape at render time. */
final class CdeLessonMetadata
{
    private const array PRODUCTION_ICONS = [
        'video_grabado' => 'tabler-robot-off',
        'audio_sintético' => 'tabler-robot',
    ];

    /**
     * @return array{
     *   family: array{slug:string,label:string,icon:?string,icon_id:int,legacy:bool,color_token:string,background_color:?string,text_color:string}|null,
     *   series_name: string|null,
     *   production: array{value:string,label:string,icon:string}|null
     * }
     */
    public static function forLesson(int $postId): array
    {
        $data = ['family' => null, 'series_name' => null, 'production' => null];
        if ($postId < 1 || !function_exists('get_post')) {
            return $data;
        }

        $post = get_post($postId);
        if (!$post || ($post->post_type ?? null) !== 'cde') {
            return $data;
        }

        if (function_exists('cde_lesson_family_presentation')) {
            $data['family'] = \cde_lesson_family_presentation($postId);
        }
        $data['series_name'] = self::seriesName($postId);
        $data['production'] = self::production($postId);

        return $data;
    }

    public static function seriesName(int $postId): ?string
    {
        if (!class_exists(Families::class) || !function_exists('get_term')) {
            return null;
        }

        $resolved = Families::resolveLesson($postId);
        // Only the explicit legacy result certifies a unique root despite a retired code.
        if ($resolved instanceof \WP_Error && $resolved->get_error_code() === 'cde_family_legacy') {
            $resolved = $resolved->get_error_data();
        }
        // An unassigned error may identify the first root before checking other
        // roots. Never reuse error data as a supposedly unambiguous series.
        if (!is_array($resolved) || !is_int($resolved['series_id'] ?? null) || $resolved['series_id'] < 1) {
            return null;
        }

        $root = get_term($resolved['series_id'], 'serie_cde');
        if (!is_object($root)
            || ($root->taxonomy ?? null) !== 'serie_cde'
            || (int) ($root->parent ?? -1) !== 0
            || !is_string($root->name ?? null)
            || trim($root->name) === '') {
            return null;
        }

        return $root->name;
    }

    /** The nearest assigned block is inherited by descendant lessons. The series can exist without a family. */
    public static function archiveItem(int $postId): array
    {
        $series = [];
        $blocks = [];
        foreach ([$postId, ...get_post_ancestors($postId)] as $ancestorId) {
            $terms = get_the_terms($ancestorId, 'serie_cde');
            $localBlocks = [];
            foreach (is_array($terms) ? $terms : [] as $term) {
                $parents = get_ancestors($term->term_id, 'serie_cde', 'taxonomy');
                $root = $parents ? get_term(end($parents), 'serie_cde') : $term;
                if ($root instanceof \WP_Term && !$root->parent) {
                    $series[$root->term_id] = $root->name;
                    if ($term->parent) {
                        $localBlocks[$term->term_id] = $term->name;
                    }
                }
            }
            if (!$blocks) {
                $blocks = $localBlocks;
            }
        }

        return [
            'series' => count($series) === 1 ? reset($series) : null,
            'blocks' => count($series) === 1 ? array_values($blocks) : [],
            'family' => cde_lesson_family_presentation($postId),
            'production' => self::production($postId),
            'tags' => self::tags($postId),
        ];
    }

    public static function tags(int $postId): array
    {
        $terms = get_the_terms($postId, 'etiqueta_cde');
        $tags = [];
        foreach (is_array($terms) ? $terms : [] as $term) {
            $url = get_term_link($term);
            if (!is_wp_error($url)) {
                $tags[] = ['id' => (int) $term->term_id, 'name' => $term->name, 'url' => $url];
            }
        }

        return $tags;
    }

    /** Only the lesson's own single canonical meta value; no ACF defaults/inheritance. */
    private static function production(int $postId): ?array
    {
        if (!function_exists('get_post_meta')) {
            return null;
        }

        $values = get_post_meta($postId, CdeProductionType::FIELD_NAME, false);
        if (!is_array($values) || count($values) !== 1) {
            return null;
        }
        $value = reset($values);
        if (!CdeProductionType::isValid($value) || !isset(self::PRODUCTION_ICONS[$value])) {
            return null;
        }

        return [
            'value' => $value,
            'label' => CdeProductionType::CHOICES[$value],
            'icon' => self::PRODUCTION_ICONS[$value],
        ];
    }
}
