<?php

declare(strict_types=1);

namespace EspacioSutil\Mobile;

use EspacioSutil\Cde\Families;
use EspacioSutil\Cde\FamilyPresentation;

require_once __DIR__ . '/../cde-families/presentation.php';

/** Optional display metadata. Never use family membership to grant access. */
final class MobileFamilies
{
    private const LEGACY_COLORS = [
        '--color-serie-esencial' => '#670000',
        '--color-serie-principal' => '#8e0000',
        '--color-serie-espiritual' => '#775300',
        '--color-serie-complementaria' => '#6e8c01',
    ];

    public static function course(array $items, ?int $continue): ?array
    {
        if (!class_exists(Families::class)) {
            return null;
        }
        try {
            $roots = [];
            foreach ($items as $item) {
                if ($item['kind'] === 'series' && $item['parent_id'] === null) {
                    $roots[] = ['term_id' => substr($item['id'], 5), 'id' => $item['id']];
                }
            }
            $groups = [];
            foreach (FamilyPresentation::group($roots) as $group) {
                $groups[] = [
                    'key' => $group['key'],
                    'code' => $group['legacy'] || $group['key'] === 'unassigned' ? null : $group['key'],
                    'label' => $group['label'],
                    'background_color' => $group['background_color'] ?? self::LEGACY_COLORS[$group['color_token']] ?? null,
                    'text_color' => $group['text_color'],
                    'icon' => self::icon($group['icon_id'], $group['icon']),
                    'series_node_ids' => array_column($group['series'], 'id'),
                ];
            }
            return [
                'series_groups' => $groups,
                'continue_family' => $continue ? self::context(array_column($items, null, 'id'), $continue) : null,
            ];
        } catch (\Throwable) {
            // An unavailable catalogue must not hide an otherwise readable course.
            return null;
        }
    }

    public static function context(array $nodes, int $lesson): ?array
    {
        $node = $nodes['lesson:' . $lesson] ?? null;
        if (!$node || $node['lesson_id'] !== $lesson || !class_exists(Families::class)) {
            return null;
        }
        $seen = [];
        while ($node['parent_id'] !== null) {
            $parent = $node['parent_id'];
            if (isset($seen[$parent]) || !isset($nodes[$parent])) {
                return null;
            }
            $seen[$parent] = true;
            $node = $nodes[$parent];
        }
        if ($node['kind'] !== 'series') {
            return null;
        }
        try {
            // The navigation tree chooses one term. The canonical resolver checks
            // all terms and ancestors, even when two roots share the same family.
            $result = Families::resolveLesson($lesson);
            $display = FamilyPresentation::fromResolution($result);
            if (!$display) {
                return null;
            }
            $data = is_wp_error($result) ? $result->get_error_data() : $result;
            if ('term:' . $data['series_id'] !== $node['id']) {
                return null;
            }
            return ['series_node_id' => $node['id'], 'group_key' => $display['slug']];
        } catch (\Throwable) {
            return null;
        }
    }

    /** Extract numbers and a bounded path only. Never return markup or an attachment URL. */
    private static function icon(int $id, ?string $legacy): ?array
    {
        try {
            if ($legacy !== null && preg_match('/^cdefamily-([a-z-]+)$/D', $legacy, $match)) {
                // Only artwork identifiers returned by the shared legacy adapter.
                $base = get_theme_file_path('resources/images/icons/cde-families');
                $file = $base . '/' . $match[1] . '.svg';
            } elseif ($id > 0 && get_post_type($id) === 'attachment' && get_post_mime_type($id) === 'image/svg+xml') {
                $base = wp_get_upload_dir()['basedir'] ?? '';
                $file = get_attached_file($id, true);
            } else {
                return null;
            }
            if (!$base || !$file || !str_starts_with($file, '/')) {
                return null;
            }
            $root = realpath($base);
            $path = realpath($file);
            if (!$root || !$path || !str_starts_with($path, $root . '/') || !is_file($path) || !is_readable($path)) {
                return null;
            }
            $svg = file_get_contents($path, false, null, 0, 32769);
            if (!$svg || strlen($svg) > 32768 || stripos($svg, '<!') !== false) {
                return null;
            }
            $xml = new \DOMDocument();
            if (!$xml->loadXML($svg, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                return null;
            }
            $shape = $xml->documentElement;
            $line = $shape->firstElementChild;
            if ($shape->localName !== 'svg' || $shape->childElementCount !== 1 || $line->localName !== 'path'
                || $line->childElementCount || $shape->hasAttribute('transform') || $line->hasAttribute('transform')
                || !in_array($line->getAttribute('fill'), ['none', 'currentColor'], true)) {
                return null;
            }
            $box = preg_split('/[\s,]+/', trim($shape->getAttribute('viewBox')));
            $filled = $line->getAttribute('fill') === 'currentColor';
            $width = $filled ? 0 : $line->getAttribute('stroke-width');
            if (count($box) !== 4 || !is_numeric($width) || (!$filled && $width <= 0) || $width > 32) {
                return null;
            }
            foreach ($box as $number) {
                if (!is_numeric($number) || abs((float) $number) > 4096) {
                    return null;
                }
            }
            $d = trim($line->getAttribute('d'));
            if ($box[2] <= 0 || $box[3] <= 0 || strlen($d) > 16384 || !str_starts_with($d, 'M')) {
                return null;
            }
            // Only the absolute segments used by the monochrome editorial symbols.
            $parts = [];
            foreach (preg_split('/(?=[MLCZ])/', $d, -1, PREG_SPLIT_NO_EMPTY) as $segment) {
                $op = $segment[0];
                $coords = preg_split('/[\s,]+/', trim(substr($segment, 1)), -1, PREG_SPLIT_NO_EMPTY);
                if (count($coords) !== ['M' => 2, 'L' => 2, 'C' => 6, 'Z' => 0][$op]) {
                    return null;
                }
                foreach ($coords as $n) {
                    if (!preg_match('/^-?[0-9]{1,4}(?:\.[0-9]{1,6})?$/D', $n) || abs((float) $n) > 4096) {
                        return null;
                    }
                }
                $parts[] = $op . implode(' ', $coords);
            }
            return ['view_box' => array_map('floatval', $box), 'path' => implode('', $parts), 'stroke_width' => (float) $width];
        } catch (\Throwable) {
            return null;
        }
    }
}
