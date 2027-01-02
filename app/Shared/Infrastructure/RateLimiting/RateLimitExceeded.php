<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\RateLimiting;

use App\Shared\Domain\Exception\DomainException;

final class RateLimitExceeded extends DomainException
{
    public function __construct(public readonly Decision $decision)
    {
        parent::__construct(sprintf(
            'Too many requests for this %s. Retry in %d second%s.',
            str_replace('_', ' ', $decision->scope),
            $decision->retryAfter,
            $decision->retryAfter === 1 ? '' : 's',
        ));
    }

    public function status(): int
    {
        return 429;
    }

    public function type(): string
    {
        return 'rate-limited';
    }

    public function title(): string
    {
        return 'Too many requests';
    }

    public function extensions(): array
    {
        return ['limit_scope' => $this->decision->scope];
    }

    public function headers(): array
    {
        return $this->decision->headers();
    }
}
