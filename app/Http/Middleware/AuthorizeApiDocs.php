<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Guards /docs (config api.docs): open in development, behind HTTP Basic
 * credentials everywhere else, and absent when no credentials are set, so a
 * production deploy never publishes the docs by accident.
 *
 * Basic rather than an API token because the page is opened in a browser.
 * Failed attempts count towards the per-IP limit for anonymous clients.
 */
final readonly class AuthorizeApiDocs
{
    public function __construct(
        private Config $config,
        private Application $app,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->app->environment($this->config->array('api.docs.open_environments', []))) {
            return $next($request);
        }

        $username = $this->config->get('api.docs.username');
        $password = $this->config->get('api.docs.password');

        if (! is_string($username) || $username === '' || ! is_string($password) || $password === '') {
            throw new NotFoundHttpException;
        }

        // Both compared every time, so timing does not tell which one was wrong.
        $userMatches = hash_equals($username, (string) $request->getUser());
        $passwordMatches = hash_equals($password, (string) $request->getPassword());

        if (! $userMatches || ! $passwordMatches) {
            return response('Authentication required.', Response::HTTP_UNAUTHORIZED, [
                'WWW-Authenticate' => 'Basic realm="Vendra API docs", charset="UTF-8"',
                'Content-Type' => 'text/plain; charset=UTF-8',
            ]);
        }

        return $next($request);
    }
}
