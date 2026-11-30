<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Observability;

use App\Shared\Infrastructure\Http\Middleware\AssignRequestId;
use App\Shared\Infrastructure\Logging\LogContext;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Client\Factory as HttpClient;
use Illuminate\Log\Context\Repository as Context;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\ServiceProvider;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\TracerProviderInterface;
use OpenTelemetry\Context\Propagation\TextMapPropagatorInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Log\LoggerInterface;

/**
 * Keeps the correlation fields of LogContext current, so every log line
 * says which request, tenant, job or command it belongs to, and carries the
 * request id across process boundaries: into queued jobs (the framework
 * serialises Context with each job) and outbound HTTP calls.
 */
final class ObservabilityServiceProvider extends ServiceProvider
{
    public const JOB_FAILED = 'queue.job_failed';

    public function register(): void
    {
        // The SDK configures these from OTEL_*; no-ops while tracing is off.
        $this->app->bind(TracerProviderInterface::class, static fn (): TracerProviderInterface => Globals::tracerProvider());
        $this->app->bind(TextMapPropagatorInterface::class, static fn (): TextMapPropagatorInterface => Globals::propagator());
    }

    public function boot(Dispatcher $events, Context $context, HttpClient $http): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([SnapshotOperationsCommand::class]);
        }

        // Counted by the dashboards; the exception itself is reported by the worker.
        $events->listen(JobFailed::class, function (JobFailed $event): void {
            $this->app->make(LoggerInterface::class)->error(self::JOB_FAILED, [
                'queue' => $event->job->getQueue(),
                'connection' => $event->connectionName,
                'reason' => $event->exception->getMessage(),
            ]);
        });

        // A job inherits who and what caused it, not the unit of work it was in.
        $context->dehydrating(static function (Context $dispatched): void {
            $dispatched->forget(LogContext::NOT_INHERITED);
        });

        $events->listen(JobProcessing::class, static function (JobProcessing $event) use ($context): void {
            $context->add(LogContext::JOB, $event->job->resolveName());
        });

        // A job run inline shares the process with whatever dispatched it.
        $events->listen([JobProcessed::class, JobFailed::class, JobExceptionOccurred::class], static function () use ($context): void {
            $context->forget(LogContext::JOB);
        });

        $events->listen(CommandStarting::class, static function (CommandStarting $event) use ($context): void {
            $context->add(LogContext::COMMAND, $event->command);
        });

        // The services we call (and webhook receivers) can quote the id back.
        $http->globalRequestMiddleware(static function (RequestInterface $request) use ($context): RequestInterface {
            $requestId = $context->get(LogContext::REQUEST_ID);

            return is_string($requestId) && ! $request->hasHeader(AssignRequestId::HEADER)
                ? $request->withHeader(AssignRequestId::HEADER, $requestId)
                : $request;
        });
    }
}
