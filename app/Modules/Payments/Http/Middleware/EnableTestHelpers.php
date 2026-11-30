<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Middleware;

use Closure;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The test helpers exist only where all three hold: they were switched on
 * (payments.test_helpers), payments go to the fake gateway, and this is not
 * production. Anywhere else their routes answer 404, as if they did not exist.
 */
final readonly class EnableTestHelpers
{
    public function __construct(
        private Config $config,
        private Application $app,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $enabled = $this->config->boolean('payments.test_helpers')
            && $this->config->get('payments.gateway') === 'fake'
            && ! $this->app->isProduction();

        if (! $enabled) {
            throw new NotFoundHttpException;
        }

        return $next($request);
    }
}
