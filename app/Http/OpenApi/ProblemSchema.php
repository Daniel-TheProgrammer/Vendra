<?php

declare(strict_types=1);

namespace App\Http\OpenApi;

use App\Shared\Infrastructure\Http\Problem\ProblemDetails;

/**
 * The schema of every error body: RFC 9457 Problem Details as ProblemDetails
 * renders it. Problems may carry further members (extensions), so the schema
 * is open.
 */
final class ProblemSchema
{
    /**
     * @return array<string, mixed>
     */
    public static function definition(): array
    {
        return [
            'type' => 'object',
            'description' => 'RFC 9457 Problem Details. Branch on `type`, never on `title` or `detail`; a problem may carry further members specific to its type.',
            'required' => ['type', 'title', 'status'],
            'properties' => [
                'type' => [
                    'type' => 'string',
                    'description' => 'Stable identifier of the kind of problem.',
                    'pattern' => '^'.preg_quote(ProblemDetails::TYPE_PREFIX, '/').'[a-z0-9-]+$',
                    'examples' => [ProblemDetails::TYPE_PREFIX.'validation-failed'],
                ],
                'title' => ['type' => 'string', 'description' => 'Short, human-readable summary of the type.'],
                'status' => ['type' => 'integer', 'minimum' => 400, 'maximum' => 599],
                'detail' => ['type' => 'string', 'description' => 'Explanation of this occurrence, safe to show to a user.'],
                'instance' => ['type' => 'string', 'description' => 'Path of the request that failed.'],
                'request_id' => ['type' => 'string', 'description' => 'Correlation id; quote it when contacting support. Same as the X-Request-Id header.'],
                'errors' => [
                    'type' => 'object',
                    'description' => 'Only on `validation-failed`: messages per invalid field.',
                    'additionalProperties' => ['type' => 'array', 'items' => ['type' => 'string']],
                ],
            ],
            'additionalProperties' => true,
        ];
    }
}
