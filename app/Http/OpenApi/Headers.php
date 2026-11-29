<?php

declare(strict_types=1);

namespace App\Http\OpenApi;

/**
 * Response headers several operations share, documented once under
 * components.headers.
 */
final class Headers
{
    /**
     * @return array<string, string>
     */
    public static function ref(string $name): array
    {
        return ['$ref' => '#/components/headers/'.$name];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function definitions(): array
    {
        $integer = ['type' => 'integer', 'minimum' => 0];

        return [
            'Deprecation' => [
                'description' => 'RFC 9745: when this endpoint was deprecated, as @<unix seconds>.',
                'schema' => ['type' => 'string', 'examples' => ['@1795824000']],
            ],
            'ETag' => [
                'description' => 'Weak validator of the representation; send it back in If-None-Match to get a 304 when nothing changed.',
                'schema' => ['type' => 'string', 'examples' => ['W/"5d41402abc4b2a76b9719d911017c592"']],
            ],
            'Link' => [
                'description' => 'The endpoint replacing this one, rel="successor-version".',
                'schema' => ['type' => 'string', 'examples' => ['<https://api.example.com/api/v2/tenant>; rel="successor-version"']],
            ],
            'RateLimit-Limit' => [
                'description' => 'Requests the binding bucket (tenant plan or API key) holds when full.',
                'schema' => $integer,
            ],
            'RateLimit-Remaining' => [
                'description' => 'Requests left in the binding bucket.',
                'schema' => $integer,
            ],
            'RateLimit-Reset' => [
                'description' => 'Seconds until the binding bucket is full again.',
                'schema' => $integer,
            ],
            'Retry-After' => [
                'description' => 'Seconds to wait before retrying.',
                'schema' => ['type' => 'integer', 'minimum' => 1],
            ],
            'Sunset' => [
                'description' => 'RFC 8594: when this endpoint stops working (HTTP-date); from then on it answers 410.',
                'schema' => ['type' => 'string', 'examples' => ['Mon, 31 May 2027 00:00:00 GMT']],
            ],
        ];
    }
}
