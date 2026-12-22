<?php

declare(strict_types=1);

namespace EspacioSutil\Cde;

/** Display adapter only. These historical designs are not catalog entries or assignments. */
final class FamilyPresentation
{
    private const LEGACY_ART = [
        'espirituales-esenciales' => ['Serie esencial', 'Series esenciales', 'mercaba', '--color-serie-esencial'],
        'otras-principales' => ['Serie principal', 'Series principales', 'torus', '--color-serie-principal'],
        'otras-espirituales' => ['Serie espiritual', 'Series espirituales', 'triangle-spiral', '--color-serie-espiritual'],
        'informacion-complementaria' => ['Serie complementaria', 'Series complementarias', 'cubes', '--color-serie-complementaria'],
    ];

    public static function fromResolution(mixed $result, bool $collection = false): ?array
    {
        if ($result instanceof \WP_Error && $result->get_error_code() === 'cde_family_legacy') {
            $slug = $result->get_error_data()['legacy_value'] ?? null;
            if (!is_string($slug) || !isset(self::LEGACY_ART[$slug])) {
                return null;
            }
            [$single, $plural, $symbol, $color] = self::LEGACY_ART[$slug];
            return ['slug' => $slug, 'label' => $collection ? $plural : $single,
                'icon' => 'cdefamily-' . $symbol, 'icon_id' => 0, 'color_token' => $color, 'background_color' => null,
                'text_color' => $slug === 'informacion-complementaria' ? 'black' : 'white', 'legacy' => true];
        }

        if (!is_array($result) || !is_string($result['familia_serie'] ?? null) || $result['familia_serie'] === ''
            || !is_string($result['label'] ?? null) || trim($result['label']) === '') {
            return null;
        }
        // No presentation guesses from the code, position, series title or icon absence.
        return ['slug' => $result['familia_serie'], 'label' => $result['label'], 'icon' => null,
            'icon_id' => $result['icon_id'] ?? 0, 'color_token' => '--color-cde',
            'background_color' => is_string($result['background_color'] ?? null) && preg_match('/^#[0-9a-f]{6}$/iD', $result['background_color']) ? $result['background_color'] : null,
            'text_color' => ($result['text_color'] ?? '') === 'black' ? 'black' : 'white', 'legacy' => false];
    }

    /** Historical groups retain their display order only while series still have old metadata. */
    public static function legacyOrder(): array
    {
        return array_keys(self::LEGACY_ART);
    }

    /**
     * Families follow the editable catalog order; series retain their relative order.
     * Every input record (including its blocks and unknown properties) is kept
     * verbatim. Unresolvable records share one neutral group, always at the end.
     * Strings remain data: escape them at render time.
     *
     * @return list<array{key:string,label:string,icon:?string,icon_id:int,legacy:bool,color_token:string,background_color:?string,text_color:string,series:array}>
     */
    public static function group(array $series): array
    {
        if ($series === []) {
            return [];
        }

        $groups = [];
        $unassigned = [];
        $canResolve = class_exists(Families::class) && is_callable([Families::class, 'resolveSeries']);

        foreach ($series as $entry) {
            $id = is_array($entry) ? ($entry['term_id'] ?? null) : null;
            // WP term IDs are integers; tolerate canonical decimal strings only.
            // Never coerce bools, floats, names or numeric prefixes into term IDs.
            if (is_string($id) && ctype_digit($id)) {
                $id = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            }
            $resolved = $canResolve && is_int($id) && $id > 0 ? Families::resolveSeries($id) : null;
            $display = self::fromResolution($resolved, true);
            if ($display === null) {
                $unassigned[] = $entry;
                continue;
            }
            $slug = $display['slug'];
            if (!isset($groups[$slug])) {
                unset($display['slug']);
                $groups[$slug] = ['key' => $slug] + $display + ['series' => []];
            }
            $groups[$slug]['series'][] = $entry;
        }

        $ordered = [];
        $order = $canResolve ? array_column(Families::catalog(), 'slug') : [];
        foreach (array_merge($order, self::legacyOrder()) as $slug) {
            if (isset($groups[$slug])) {
                $ordered[] = $groups[$slug];
            }
        }

        if ($unassigned !== []) {
            $closesGradient = $ordered !== [];
            $ordered[] = [
                'key' => 'unassigned',
                'label' => 'Otras series',
                'icon' => null, 'icon_id' => 0, 'legacy' => false,
                'color_token' => '--color-cde',
                'background_color' => $closesGradient ? '#abc500' : null,
                'text_color' => $closesGradient ? 'black' : 'white',
                'series' => $unassigned,
            ];
        }

        return $ordered;
    }
}
