<?php

declare(strict_types=1);

namespace App\Modules\Search\Domain;

use App\Shared\Domain\Exception\DomainException;
use Throwable;

final class SearchUnavailable extends DomainException
{
    public static function because(string $detail, ?Throwable $previous = null): self
    {
        return new self(sprintf('Search is unavailable (%s). Retry shortly.', $detail), 0, $previous);
    }

    public function status(): int
    {
        return 503;
    }

    public function type(): string
    {
        return 'search-unavailable';
    }

    public function title(): string
    {
        return 'Search unavailable';
    }

    public function headers(): array
    {
        return ['Retry-After' => '5'];
    }
}
