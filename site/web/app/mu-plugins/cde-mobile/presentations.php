<?php

declare(strict_types=1);

namespace EspacioSutil\Mobile;

use EspacioSutil\Presentations\Package;
use EspacioSutil\Presentations\Service;

final class Presentations
{
    public static function manifest(int $lesson): array
    {
        if (! Service::publishedRevision($lesson)) {
            return ['schema_version' => 1, 'lesson_id' => $lesson, 'available' => false, 'presentation' => null];
        }

        $data = Service::presentation($lesson);
        $path = "/lessons/$lesson/presentation/" . $data['revision'];

        return Service::model($lesson, $data, false, static fn(int $page, int $width) => "$path/$page/$width");
    }

    public static function image(int $lesson, \WP_REST_Request $request): \WP_REST_Response|\WP_Error
    {
        $params = $request->get_url_params();
        $revision = Service::publishedRevision($lesson);
        if (! $revision) {
            return Access::error('presentation_unavailable', 404);
        }
        if ($params['revision'] !== $revision) {
            return new \WP_Error('presentation_revision_changed', 'La presentación ha cambiado.', ['status' => 409]);
        }
        $reference = Service::references($lesson)[(int) $params['page'] - 1] ?? null;
        if (! $reference) {
            return Access::error('slide_unavailable', 404);
        }

        // La página editorial puede pertenecer a un paquete distinto de la revisión visible.
        $slide = Service::resolve($lesson, $reference);
        foreach ($slide['variants'] as $variant) {
            if ($variant['width'] !== (int) $params['width']) {
                continue;
            }
            $file = Package::verifyImage(Service::directory($lesson, $slide['source_revision']), $variant);

            return self::binary($request, $file, $variant['bytes']);
        }

        return Access::error('slide_unavailable', 404);
    }

    private static function binary(\WP_REST_Request $request, string $file, int $bytes): \WP_REST_Response
    {
        // La ruta privada nunca forma parte de los datos serializables de REST.
        $response = new \WP_REST_Response(null, 200);
        $response->header('Content-Type', 'image/webp');
        $response->header('Content-Length', (string) $bytes);
        $response->header('Cache-Control', 'private, no-store');
        $response->header('Vary', 'Authorization');
        $response->header('X-Content-Type-Options', 'nosniff');
        $response->header('X-Robots-Tag', 'noindex, noarchive');

        add_filter('rest_pre_serve_request', static function ($served, $result, $current) use ($response, $request, $file) {
            if ($served || $current !== $request || $result !== $response || $result->get_status() !== 200) {
                return $served;
            }
            if ($current->get_method() !== 'HEAD') {
                readfile($file);
            }

            return true;
        }, 20, 3);

        return $response;
    }
}
