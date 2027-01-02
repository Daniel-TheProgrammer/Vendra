<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guards the Horizon dashboard and its API (config horizon.dashboard) with
 * the operators' rule: HttpBasicGate. Horizon shows job payloads from every
 * tenant, so this is operator access, never a tenant login.
 *
 * The dashboard is a script-driven page; it gets its own Content Security
 * Policy (SecurityHeaders keeps a policy a response brings). The API itself
 * never runs scripts.
 */
final readonly class AuthorizeHorizon
{
    private const CONTENT_SECURITY_POLICY = "default-src 'self'; "
        ."script-src 'self' 'unsafe-inline'; "
        ."style-src 'self' 'unsafe-inline'; "
        ."img-src 'self' data:; "
        ."font-src 'self' data:; "
        ."connect-src 'self'; "
        ."base-uri 'none'; form-action 'self'; frame-ancestors 'none'";

    public function __construct(
        private Config $config,
        private HttpBasicGate $gate,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        /** @var list<string> $open */
        $open = $this->config->array('horizon.dashboard.open_environments', []);

        $challenge = $this->gate->challenge(
            $request,
            $open,
            $this->config->get('horizon.dashboard.username'),
            $this->config->get('horizon.dashboard.password'),
            'Vendra Horizon',
        );

        if ($challenge instanceof Response) {
            return $challenge;
        }

        $response = $next($request);
        $response->headers->set('Content-Security-Policy', self::CONTENT_SECURITY_POLICY);

        return $response;
    }
}
