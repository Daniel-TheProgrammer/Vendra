<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\OpenApi\OpenApiDocument;
use Illuminate\Contracts\View\Factory as ViewFactory;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * The committed docs/openapi.yaml and a page rendering it: what was reviewed
 * in the pull request is exactly what is published, with nothing generated
 * at request time.
 */
final class ApiDocsController
{
    /**
     * The renderer is a pinned build from a CDN, allowed by this page's own
     * Content Security Policy (SecurityHeaders keeps a policy a response
     * brings). The API itself never runs scripts.
     */
    private const CONTENT_SECURITY_POLICY = "default-src 'none'; "
        .'script-src https://unpkg.com; '
        ."style-src https://unpkg.com 'unsafe-inline'; "
        .'font-src https://unpkg.com data:; '
        ."img-src 'self' data: https:; "
        ."connect-src 'self'; "
        ."base-uri 'none'; form-action 'none'; frame-ancestors 'none'";

    public function page(ViewFactory $views): Response
    {
        return new Response(
            $views->make('api-docs', ['document' => route('docs.document')])->render(),
            200,
            [
                'Content-Type' => 'text/html; charset=UTF-8',
                'Content-Security-Policy' => self::CONTENT_SECURITY_POLICY,
                'Cache-Control' => 'no-cache, private',
            ],
        );
    }

    public function document(): BinaryFileResponse
    {
        $response = response()->file(base_path(OpenApiDocument::PATH), ['Content-Type' => 'application/yaml; charset=UTF-8']);

        // Revalidated on every use (Last-Modified), and never kept by shared
        // caches: outside development the document is behind credentials.
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-cache');

        return $response;
    }
}
