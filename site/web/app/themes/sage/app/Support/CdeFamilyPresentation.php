<?php

declare(strict_types=1);

namespace App\Support;

use EspacioSutil\Cde\FamilyPresentation;

require_once dirname(__DIR__, 4) . '/mu-plugins/cde-families/presentation.php';

final class CdeFamilyPresentation
{
    public static function fromResolution(mixed $result, bool $collection = false): ?array
    {
        return FamilyPresentation::fromResolution($result, $collection);
    }

    public static function legacyOrder(): array
    {
        return FamilyPresentation::legacyOrder();
    }
}
