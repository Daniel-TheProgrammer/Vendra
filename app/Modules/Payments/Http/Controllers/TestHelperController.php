<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers;

use App\Modules\Payments\Application\Queries\FindPaymentIntent;
use App\Modules\Payments\Application\Services\PaymentAccounts;
use App\Modules\Payments\Infrastructure\Gateway\FakeGateway;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * What a customer does in their browser, for a deployed environment that has
 * no browser: the smoke tests confirm a payment here, then capture it
 * through the API like a client would. Stripe's test helpers, for the fake
 * gateway. Guarded by EnableTestHelpers; not part of the public API or its
 * OpenAPI document.
 */
final class TestHelperController
{
    public function authorise(string $paymentIntent, FindPaymentIntent $find, PaymentAccounts $accounts, FakeGateway $gateway): Response
    {
        $intent = $find($paymentIntent);
        $reference = $intent->gateway_ref ?? throw new ConflictHttpException('This payment intent has not reached the provider yet.');

        $gateway->authorise($accounts->current(), $reference);

        return new Response(status: Response::HTTP_NO_CONTENT);
    }
}
