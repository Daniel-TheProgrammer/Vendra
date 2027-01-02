<?php

declare(strict_types=1);

return [
    // "stripe" talks to Stripe (test mode only, see docs/payments.md);
    // "fake" keeps intents in the cache, for tests and offline work.
    'gateway' => env('PAYMENTS_GATEWAY', 'fake'),

    // POST /test-helpers/payment-intents/{id}/authorise: the customer's side
    // of a payment, for smoke tests against a deployed environment. Only with
    // the fake gateway and never in production (EnableTestHelpers).
    'test_helpers' => (bool) env('PAYMENTS_TEST_HELPERS', false),

    'stripe' => [
        // The platform's test-mode secret key; tenants' accounts are reached
        // through it with the Stripe-Account header. A live key is refused.
        'secret' => env('STRIPE_SECRET'),
        'base_url' => env('STRIPE_API_BASE', 'https://api.stripe.com'),
        'timeout' => (int) env('STRIPE_TIMEOUT', 10),
    ],
];
