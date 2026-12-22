<?php

declare(strict_types=1);

namespace App\Support;

use EspacioSutil\Cde\FamilyPresentation;

require_once dirname(__DIR__, 4) . '/mu-plugins/cde-families/presentation.php';

final class CdeCourseFamilies
{
    public static function group(array $series): array
    {
        return FamilyPresentation::group($series);
    }
}
