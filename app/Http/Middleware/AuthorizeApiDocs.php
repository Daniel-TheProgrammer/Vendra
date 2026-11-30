<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guards /docs (config api.docs) with the operators' rule: HttpBasicGate.
 * Failed attempts count towards the per-IP limit for anonymous clients.
 */
final readonly class AuthorizeApiDocs
{
    public function __construct(
        private Config $config,
        private HttpBasicGate $gate,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        /** @var list<string> $open */
        $open = $this->config->array('api.docs.open_environments', []);

        return $this->gate->challenge(
            $request,
            $open,
            $this->config->get('api.docs.username'),
            $this->config->get('api.docs.password'),
            'Vendra API docs',
        ) ?? $next($request);
    }
}
