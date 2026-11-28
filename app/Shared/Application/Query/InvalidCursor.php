<?php

declare(strict_types=1);

namespace App\Shared\Application\Query;

use App\Shared\Domain\Exception\DomainException;

final class InvalidCursor extends DomainException
{
    public function status(): int
    {
        return 400;
    }

    public function type(): string
    {
        return 'invalid-cursor';
    }

    public function title(): string
    {
        return 'Invalid cursor';
    }
}
