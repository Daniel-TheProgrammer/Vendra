<?php

declare(strict_types=1);

namespace App\Modules\Payments;

use App\Modules\Orders\Domain\Events\OrderCancelled;
use App\Modules\Payments\Application\Gateway\PaymentGateway;
use App\Modules\Payments\Console\ReconcilePaymentsCommand;
use App\Modules\Payments\Domain\Events\PaymentCaptured;
use App\Modules\Payments\Domain\Events\PaymentDisputed;
use App\Modules\Payments\Domain\Events\PaymentFailed;
use App\Modules\Payments\Domain\Events\RefundIssued;
use App\Modules\Payments\Http\Controllers\TestHelperController;
use App\Modules\Payments\Http\Middleware\EnableTestHelpers;
use App\Modules\Payments\Infrastructure\Gateway\FakeGateway;
use App\Modules\Payments\Infrastructure\Gateway\Stripe\StripeGateway;
use App\Modules\Payments\Infrastructure\Listeners\ReleasePaymentsOfCancelledOrder;
use App\Shared\Infrastructure\Module\ModuleServiceProvider;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;

final class PaymentsServiceProvider extends ModuleServiceProvider
{
    protected function moduleName(): string
    {
        return 'Payments';
    }

    protected function moduleCommands(): array
    {
        return [ReconcilePaymentsCommand::class];
    }

    protected function moduleEvents(): array
    {
        return [PaymentCaptured::class, PaymentFailed::class, PaymentDisputed::class, RefundIssued::class];
    }

    public function register(): void
    {
        $this->app->singleton(PaymentGateway::class, static function (Application $app): PaymentGateway {
            $config = $app->make(Config::class);
            $driver = $config->string('payments.gateway');

            return match ($driver) {
                'fake' => $app->make(FakeGateway::class),
                'stripe' => new StripeGateway(
                    $app->make(Http::class),
                    $app->make(LoggerInterface::class),
                    (string) $config->get('payments.stripe.secret', ''),
                    $config->string('payments.stripe.base_url'),
                    $config->integer('payments.stripe.timeout'),
                ),
                default => throw new InvalidArgumentException(sprintf('Unknown payment gateway "%s" (payments.gateway).', $driver)),
            };
        });
    }

    public function boot(): void
    {
        parent::boot();

        Event::listen(OrderCancelled::class, ReleasePaymentsOfCancelledOrder::class);

        // Outside api/: not a versioned endpoint, not in the OpenAPI document.
        Route::middleware(['api', 'auth:sanctum,api-key', 'tenant', 'permission:payments.manage', EnableTestHelpers::class])
            ->prefix('test-helpers')
            ->name('test-helpers.')
            ->group(static function (): void {
                Route::post('payment-intents/{paymentIntent}/authorise', [TestHelperController::class, 'authorise'])
                    ->whereUuid('paymentIntent')
                    ->name('payment-intents.authorise');
            });
    }
}
