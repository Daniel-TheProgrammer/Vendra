<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Logging;

use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

/**
 * Names the route of the request being handled on every log line. Read
 * from the request when the line is written rather than kept in Context:
 * a job run inline replaces the Context, and would take the route with it.
 */
final readonly class AddRoute implements ProcessorInterface
{
    public function __construct(
        private Container $container,
    ) {}

    public function __invoke(LogRecord $record): LogRecord
    {
        if (! $this->container->bound('request')) {
            return $record;
        }

        $request = $this->container->make('request');
        $route = $request instanceof Request ? $request->route() : null;

        if (! $route instanceof Route) {
            return $record;
        }

        $record->extra[LogContext::ROUTE] = $route->getName() ?? $request->getMethod().' '.$route->uri();

        return $record;
    }
}
