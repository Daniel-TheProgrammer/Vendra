<?php

declare(strict_types=1);

namespace App\Http\OpenApi;

use LogicException;

/**
 * The one-line summary of every operation, by route name without its
 * version. Generation fails for a route missing here, so a new endpoint is
 * named on purpose rather than after its controller method.
 */
final class OperationSummary
{
    private const SUMMARIES = [
        'api-keys.destroy' => 'Revoke an API key',
        'api-keys.index' => 'List API keys',
        'api-keys.rotate' => 'Rotate an API key',
        'api-keys.store' => 'Create an API key',

        'auth.login' => 'Log in',
        'auth.logout' => 'Log out',
        'auth.password.forgot' => 'Request a password reset',
        'auth.password.reset' => 'Reset a password',
        'auth.register' => 'Register a user and their tenant',
        'auth.switch-tenant' => 'Switch to another tenant',
        'auth.tokens.destroy' => 'Revoke a personal access token',
        'auth.tokens.index' => 'List personal access tokens',
        'auth.tokens.store' => 'Create a personal access token',
        'auth.verification.send' => 'Resend the e-mail verification link',
        'auth.verification.verify' => 'Verify an e-mail address',
        'me' => 'Get the current user',

        'members.destroy' => 'Remove a member',
        'members.index' => 'List members',
        'members.invitations.destroy' => 'Revoke an invitation',
        'members.invitations.index' => 'List pending invitations',
        'members.invitations.store' => 'Invite a member',
        'members.role' => 'Change a member\'s role',
        'invitations.accept' => 'Accept an invitation',
        'roles.index' => 'List roles and their permissions',
        'tenant.show' => 'Get the current tenant',
        'me.features' => 'List the current tenant\'s feature flags',

        'products.archive' => 'Archive a product',
        'products.import' => 'Import products from CSV',
        'imports.show' => 'Get a product import',
        'products.index' => 'List products',
        'products.show' => 'Get a product',
        'products.store' => 'Create a product',
        'products.update' => 'Update a product',
        'products.variants.store' => 'Add a variant to a product',
        'variants.prices.destroy' => 'Remove a variant\'s base price',
        'variants.prices.update' => 'Set a variant\'s base price',
        'variants.scheduled-prices.destroy' => 'Cancel a scheduled price',
        'variants.scheduled-prices.store' => 'Schedule a price',
        'variants.stock.adjust' => 'Adjust stock',
        'variants.stock.movements' => 'List stock movements',
        'variants.stock.show' => 'Get stock levels',

        'orders.cancel' => 'Cancel an order',
        'orders.events' => 'List an order\'s history',
        'orders.fulfil' => 'Fulfil an order',
        'orders.index' => 'List orders',
        'orders.shipping-address' => 'Change an order\'s shipping address',
        'orders.show' => 'Get an order',
        'orders.store' => 'Place an order',

        'ledger.accounts.balance' => 'Get an account balance',
        'ledger.accounts.index' => 'List ledger accounts',
        'ledger.entries.export' => 'Export journal entries as CSV',
        'ledger.entries.index' => 'List journal entries',
        'ledger.entries.reverse' => 'Reverse a journal entry',
        'ledger.entries.show' => 'Get a journal entry',
        'ledger.entries.store' => 'Post a manual journal entry',
        'ledger.trial-balance' => 'Get the trial balance',

        'payment-intents.capture' => 'Capture a payment',
        'payment-intents.refunds.store' => 'Refund a payment',
        'payment-intents.show' => 'Get a payment intent',
        'payment-intents.store' => 'Start paying for an order',
        'payments.account.show' => 'Get the payment account',
        'payments.account.update' => 'Connect a payment account',
        'payments.account.webhook-secret' => 'Set the payment webhook secret',
        'refunds.index' => 'List refunds',
        'refunds.show' => 'Get a refund',

        'events.index' => 'List events',
        'webhooks.deliveries.index' => 'List webhook deliveries',
        'webhooks.deliveries.redeliver' => 'Redeliver a webhook',
        'webhooks.deliveries.show' => 'Get a webhook delivery',
        'webhooks.event-types' => 'List webhook event types',
        'webhooks.subscriptions.destroy' => 'Delete a webhook subscription',
        'webhooks.subscriptions.index' => 'List webhook subscriptions',
        'webhooks.subscriptions.rotate-secret' => 'Rotate a webhook signing secret',
        'webhooks.subscriptions.secret' => 'Reveal a webhook signing secret',
        'webhooks.subscriptions.show' => 'Get a webhook subscription',
        'webhooks.subscriptions.store' => 'Create a webhook subscription',
        'webhooks.subscriptions.test' => 'Send a test webhook',
        'webhooks.subscriptions.update' => 'Update a webhook subscription',

        'search.orders' => 'Search orders',
        'search.products' => 'Search products',

        'reports.exports.show' => 'Get a report export',
        'reports.exports.store' => 'Export a report',
        'reports.ledger-summary' => 'Ledger summary report',
        'reports.sales' => 'Sales report',
        'reports.top-products' => 'Top products report',
    ];

    /**
     * @param  string  $routeName  e.g. "api.v2.orders.show"
     */
    public function for(string $routeName): string
    {
        $name = (string) preg_replace('/^api\.v\d+\./', '', $routeName);

        return self::SUMMARIES[$name] ?? throw new LogicException(sprintf(
            'Route "%s" has no summary. Add one to %s.',
            $name,
            self::class,
        ));
    }
}
