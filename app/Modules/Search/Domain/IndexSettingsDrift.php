<?php

declare(strict_types=1);

namespace App\Modules\Search\Domain;

use RuntimeException;

/**
 * The settings in the code and those applied to the engine disagree in a way
 * search:configure must not resolve on its own.
 */
final class IndexSettingsDrift extends RuntimeException
{
    public static function changedWithoutVersion(string $index, int $version): self
    {
        return new self(sprintf(
            'The settings of index "%s" changed but its version is still %d. Bump "version" in config/search.php so every environment applies the change.',
            $index,
            $version,
        ));
    }

    public static function ahead(string $index, int $applied, int $declared): self
    {
        return new self(sprintf(
            'Index "%s" has settings v%d applied, newer than the v%d this code declares. Deploy the newer code, or re-apply with --force.',
            $index,
            $applied,
            $declared,
        ));
    }
}
