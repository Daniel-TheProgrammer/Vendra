<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The rule shared by the pages operators open in a browser (the API docs,
 * Horizon): open in development, behind HTTP Basic credentials everywhere
 * else, and absent when no credentials are configured, so a deploy never
 * publishes one by accident.
 *
 * Basic rather than an API token because these are opened in a browser.
 */
final readonly class HttpBasicGate
{
    public function __construct(private Application $app) {}

    /**
     * @param  list<string>  $openEnvironments  where no credentials are asked for
     * @return Response|null the challenge to answer with, or null to let the request through
     *
     * @throws NotFoundHttpException when no credentials are configured
     */
    public function challenge(Request $request, array $openEnvironments, mixed $username, mixed $password, string $realm): ?Response
    {
        if ($this->app->environment($openEnvironments)) {
            return null;
        }

        if (! is_string($username) || $username === '' || ! is_string($password) || $password === '') {
            throw new NotFoundHttpException;
        }

        // Both compared every time, so timing does not tell which one was wrong.
        $userMatches = hash_equals($username, (string) $request->getUser());
        $passwordMatches = hash_equals($password, (string) $request->getPassword());

        if ($userMatches && $passwordMatches) {
            return null;
        }

        return response('Authentication required.', Response::HTTP_UNAUTHORIZED, [
            'WWW-Authenticate' => sprintf('Basic realm="%s", charset="UTF-8"', $realm),
            'Content-Type' => 'text/plain; charset=UTF-8',
        ]);
    }
}
