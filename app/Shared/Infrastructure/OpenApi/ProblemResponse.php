<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\OpenApi;

use App\Shared\Domain\Exception\DomainException;
use Attribute;

/**
 * Declares a business-rule failure an endpoint can answer with, so the
 * OpenAPI document lists it next to the failures every endpoint shares
 * (authentication, validation, rate limits), which are derived from the
 * route itself:
 *
 *   #[ProblemResponse(InsufficientStock::class)]
 *   public function adjust(...)
 *
 * The status, type and title come from the exception, so the document cannot
 * drift from what the API renders (ProblemRenderer).
 */
#[Attribute(Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
final readonly class ProblemResponse
{
    /**
     * @param  class-string<DomainException>  $exception
     */
    public function __construct(
        public string $exception,
    ) {}
}
