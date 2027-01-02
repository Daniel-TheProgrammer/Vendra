<?php

declare(strict_types=1);

namespace Tests\Feature\Http;

use App\Http\OpenApi\OpenApiDocument;
use App\Modules\Identity\Database\Factories\UserFactory;
use App\Modules\Identity\Domain\MembershipRole;
use App\Modules\Identity\Infrastructure\Models\Membership;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Identity\Infrastructure\Notifications\MemberInvited;
use App\Modules\Ledger\Application\Services\Accounts;
use App\Modules\Ledger\Domain\ChartOfAccounts;
use App\Modules\Payments\Application\Gateway\GatewayAccount;
use App\Modules\Payments\Infrastructure\Gateway\FakeGateway;
use App\Modules\Payments\Infrastructure\Models\PaymentIntent;
use App\Modules\Tenancy\Infrastructure\Models\Tenant;
use App\Modules\Webhooks\Application\Security\HostResolver;
use App\Shared\Domain\Money\Currency;
use App\Shared\Tenancy\TenantContext;
use Closure;
use DateTimeInterface;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Spectator\Spectator;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\FixedHostResolver;
use Tests\TestCase;
use Throwable;

/**
 * Every operation in docs/openapi.yaml, called for real in every version and
 * checked against the document by Spectator: the request it was sent and the
 * response it gave must both match what the document promises.
 *
 * One scenario per operation, keyed by route name without the version. The
 * test fails when the document has an operation without a scenario, so a new
 * endpoint cannot ship undocumented (the CI drift check) or untested against
 * its documentation (this test).
 */
#[Group('database')]
final class ApiContractTest extends TestCase
{
    use RefreshDatabase;

    /** The scenario's payment account; a gateway account belongs to one tenant only. */
    private string $account = '';

    private const RECEIVER = 'https://hooks.example.com/vendra';

    private string $version = 'v1';

    /** The tenant the current scenario acts in; empty until it sets one up. */
    private string $tenantId = '';

    /** What the webhook receiver answers. */
    private int $receiverStatus = 200;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'spectator.sources.local.base_path' => base_path(dirname(OpenApiDocument::PATH)),
            'spectator.path_prefix' => 'api',
        ]);
        Spectator::using(basename(OpenApiDocument::PATH));

        Notification::fake();
        Storage::fake('local');
        $this->app->instance(HostResolver::class, new FixedHostResolver(['hooks.example.com' => ['93.184.216.34']]));
        // Fakes stack and the first match wins, so one fake reads the status.
        Http::fake(['hooks.example.com/*' => fn () => Http::response($this->receiverStatus >= 400 ? 'down' : 'ok', $this->receiverStatus)]);
    }

    #[Test]
    public function every_documented_operation_answers_as_documented(): void
    {
        $operations = $this->documentedOperations();
        $scenarios = $this->scenarios();

        $documented = array_values(array_unique(array_column($operations, 'name')));
        self::assertSame([], array_values(array_diff($documented, array_keys($scenarios))), 'Documented operations without a contract scenario.');
        self::assertSame([], array_values(array_diff(array_keys($scenarios), $documented)), 'Scenarios for operations the document does not have.');

        foreach ($operations as ['version' => $version, 'name' => $name, 'method' => $method, 'path' => $path]) {
            $this->version = $version;
            $this->tenantId = '';
            // Every scenario comes from 127.0.0.1: reset the per-IP limits on
            // the authentication routes (an array store in tests).
            Cache::flush();
            [$response, $status] = $scenarios[$name]();
            $label = sprintf('%s %s (%s)', $method, $path, $name);

            self::assertSame('api.'.$version.'.'.$name, Route::currentRouteName(), $label.' was not the route called.');
            self::assertSame($status, $response->getStatusCode(), $label.' answered '.$response->getStatusCode().': '.$response->getContent());

            try {
                $response->assertValidRequest()->assertValidResponse($status);
            } catch (Throwable $mismatch) {
                self::fail($label.' does not match the document: '.$mismatch->getMessage());
            }
        }
    }

    /**
     * @return list<array{version: string, name: string, method: string, path: string}>
     */
    private function documentedOperations(): array
    {
        $document = Yaml::parseFile(base_path(OpenApiDocument::PATH));
        $operations = [];

        foreach ($document['paths'] as $path => $pathItem) {
            foreach ($pathItem as $method => $operation) {
                [$version, $name] = explode('.', $operation['operationId'], 2);
                $operations[] = ['version' => $version, 'name' => $name, 'method' => strtoupper($method), 'path' => $path];
            }
        }

        return $operations;
    }

    /**
     * @return array<string, Closure(): array{TestResponse<Response>, int}>
     */
    private function scenarios(): array
    {
        return [
            // Identity: authentication
            'auth.register' => fn (): array => [$this->anonymous()->postJson($this->url('auth/register'), [
                'name' => 'Ada Lovelace',
                'email' => $this->unique('ada').'@example.com',
                'password' => 'analytical-engine-1843',
                'password_confirmation' => 'analytical-engine-1843',
                'tenant_name' => 'Analytical '.$this->unique('co'),
            ]), 201],
            'auth.login' => function (): array {
                $user = User::factory()->create();
                Membership::factory()->create(['tenant_id' => Tenant::factory()->create()->id, 'user_id' => $user->id, 'role' => MembershipRole::Owner]);

                return [$this->anonymous()->postJson($this->url('auth/login'), ['email' => $user->email, 'password' => UserFactory::PASSWORD]), 200];
            },
            'auth.logout' => fn (): array => [$this->asOwner()->postJson($this->url('auth/logout')), 204],
            'auth.switch-tenant' => function (): array {
                $user = $this->asOwnerUser();
                $other = Tenant::factory()->create();
                Membership::factory()->create(['tenant_id' => $other->id, 'user_id' => $user->id, 'role' => MembershipRole::Staff]);

                return [$this->postJson($this->url('auth/switch-tenant'), ['tenant' => $other->slug]), 200];
            },
            'auth.tokens.index' => fn (): array => [$this->asOwner()->getJson($this->url('auth/tokens')), 200],
            'auth.tokens.store' => fn (): array => [$this->asOwner()->postJson($this->url('auth/tokens'), ['name' => 'CI', 'expires_in_days' => 30]), 201],
            'auth.tokens.destroy' => function (): array {
                $id = $this->asOwner()->postJson($this->url('auth/tokens'), ['name' => 'Spare'])->json('data.id');

                return [$this->deleteJson($this->url('auth/tokens/'.$id)), 204];
            },
            'auth.verification.send' => function (): array {
                $this->actingAsMember(Tenant::factory()->create(), MembershipRole::Owner, User::factory()->unverified()->create());

                return [$this->postJson($this->url('auth/email/verification-notification')), 202];
            },
            'auth.verification.verify' => function (): array {
                $user = User::factory()->unverified()->create();
                $link = URL::temporarySignedRoute('api.'.$this->version.'.auth.verification.verify', now()->addHour(), ['id' => $user->id, 'hash' => sha1($user->email)]);

                return [$this->anonymous()->getJson($link), 200];
            },
            'auth.password.forgot' => fn (): array => [$this->anonymous()->postJson($this->url('auth/password/forgot'), ['email' => User::factory()->create()->email]), 202],
            'auth.password.reset' => function (): array {
                $user = User::factory()->create();
                $broker = Password::broker();
                self::assertInstanceOf(PasswordBroker::class, $broker);

                return [$this->anonymous()->postJson($this->url('auth/password/reset'), [
                    'email' => $user->email,
                    'token' => $broker->createToken($user),
                    'password' => 'difference-engine-1822',
                    'password_confirmation' => 'difference-engine-1822',
                ]), 204];
            },
            'me' => fn (): array => [$this->asOwner()->getJson($this->url('me')), 200],

            // Identity: API keys, members, invitations
            'api-keys.index' => fn (): array => [$this->asOwner()->getJson($this->url('api-keys')), 200],
            'api-keys.store' => fn (): array => [$this->asOwner()->postJson($this->url('api-keys'), ['name' => 'Warehouse', 'scopes' => ['orders:read'], 'requests_per_minute' => 30]), 201],
            'api-keys.rotate' => fn (): array => [$this->asOwner()->postJson($this->url('api-keys/'.$this->apiKey().'/rotate')), 201],
            'api-keys.destroy' => fn (): array => [$this->asOwner()->deleteJson($this->url('api-keys/'.$this->apiKey())), 204],
            'members.index' => fn (): array => [$this->asOwner()->getJson($this->url('members')), 200],
            'members.role' => fn (): array => [$this->asOwner()->patchJson($this->url('members/'.$this->member(MembershipRole::Staff).'/role'), ['role' => 'admin']), 200],
            'members.destroy' => fn (): array => [$this->asOwner()->deleteJson($this->url('members/'.$this->member(MembershipRole::Staff))), 204],
            'members.invitations.index' => fn (): array => [$this->asOwner()->getJson($this->url('members/invitations')), 200],
            'members.invitations.store' => fn (): array => [$this->asOwner()->postJson($this->url('members/invitations'), ['email' => $this->unique('hire').'@example.com', 'role' => 'staff']), 201],
            'members.invitations.destroy' => function (): array {
                $id = $this->asOwner()->postJson($this->url('members/invitations'), ['email' => $this->unique('hire').'@example.com', 'role' => 'staff'])->json('data.id');

                return [$this->deleteJson($this->url('members/invitations/'.$id)), 204];
            },
            'invitations.accept' => function (): array {
                $email = $this->unique('hire').'@example.com';
                $this->asOwner()->postJson($this->url('members/invitations'), ['email' => $email, 'role' => 'staff']);

                return [$this->anonymous()->postJson($this->url('invitations/accept'), [
                    'token' => $this->invitationToken($email),
                    'name' => 'New Hire',
                    'password' => 'analytical-engine-1843',
                    'password_confirmation' => 'analytical-engine-1843',
                ]), 200];
            },
            'roles.index' => fn (): array => [$this->asOwner()->getJson($this->url('roles')), 200],
            'tenant.show' => fn (): array => [$this->asOwner()->getJson($this->url('tenant')), 200],
            'me.features' => fn (): array => [$this->asOwner()->getJson($this->url('me/features')), 200],

            // Catalog
            'products.index' => fn (): array => [$this->withProduct()->getJson($this->url('products?sort=-name&per_page=5')), 200],
            'products.show' => fn (): array => [$this->getJson($this->url('products/'.$this->product()['id'])), 200],
            'products.store' => fn (): array => [$this->asOwner()->postJson($this->url('products'), $this->productPayload()), 201],
            'products.update' => fn (): array => [$this->patchJson($this->url('products/'.$this->product()['id']), ['name' => 'Renamed'], ['If-Match' => '"1"']), 200],
            'products.archive' => fn (): array => [$this->postJson($this->url('products/'.$this->product()['id'].'/archive')), 200],
            'products.variants.store' => fn (): array => [$this->postJson($this->url('products/'.$this->product()['id'].'/variants'), [
                'sku' => $this->unique('SKU'),
                'prices' => [['currency' => 'USD', 'amount' => '9.50']],
            ]), 201],
            'variants.prices.update' => fn (): array => [$this->putJson($this->url('variants/'.$this->product()['variant'].'/prices/EUR'), ['amount' => '18.00']), 200],
            'variants.prices.destroy' => fn (): array => [$this->deleteJson($this->url('variants/'.$this->product()['variant'].'/prices/USD')), 200],
            'variants.scheduled-prices.store' => fn (): array => [$this->scheduledPrice($this->product()['variant']), 201],
            'variants.scheduled-prices.destroy' => function (): array {
                $variant = $this->product()['variant'];
                $price = $this->scheduledPrice($variant)->assertCreated()->json('data.variants.0.scheduled_prices.0.id');

                return [$this->deleteJson($this->url('variants/'.$variant.'/scheduled-prices/'.$price)), 200];
            },
            'variants.stock.show' => fn (): array => [$this->getJson($this->url('variants/'.$this->product()['variant'].'/stock')), 200],
            'variants.stock.movements' => function (): array {
                $variant = $this->stockedVariant();

                return [$this->getJson($this->url('variants/'.$variant.'/stock-movements')), 200];
            },
            'variants.stock.adjust' => fn (): array => [$this->postJson($this->url('variants/'.$this->product()['variant'].'/stock-adjustments'), ['quantity' => 10, 'reason' => 'received']), 201],
            'products.import' => fn (): array => [$this->asOwner()->importCsv(), 202],
            'imports.show' => fn (): array => [$this->getJson($this->url('imports/'.$this->asOwner()->importCsv()->json('data.id'))), 200],

            // Orders
            'orders.index' => function (): array {
                $this->order();

                return [$this->getJson($this->url('orders?status=pending')), 200];
            },
            'orders.show' => fn (): array => [$this->getJson($this->url('orders/'.$this->order())), 200],
            'orders.store' => fn (): array => [$this->placeOrder($this->stockedVariant()), 201],
            'orders.events' => fn (): array => [$this->getJson($this->url('orders/'.$this->order().'/events')), 200],
            'orders.cancel' => fn (): array => [$this->postJson($this->url('orders/'.$this->order().'/cancel'), ['reason' => 'Customer asked']), 200],
            'orders.fulfil' => fn (): array => [$this->postJson($this->url('orders/'.$this->paidOrder()['order'].'/fulfil'), ['tracking_reference' => '1Z999']), 200],
            'orders.shipping-address' => fn (): array => [$this->putJson($this->url('orders/'.$this->order().'/shipping-address'), [
                'name' => 'Ada Lovelace',
                'line1' => '12 St James\'s Square',
                'city' => 'London',
                'postal_code' => 'SW1Y 4JH',
                'country' => 'GB',
            ]), 200],

            // Payments
            'payments.account.update' => fn (): array => [$this->asOwner()->putJson($this->url('payments/account'), ['account_id' => $this->newAccount()]), 201],
            'payments.account.show' => fn (): array => [$this->asConnectedOwner()->getJson($this->url('payments/account')), 200],
            'payments.account.webhook-secret' => fn (): array => [$this->asConnectedOwner()->putJson($this->url('payments/account/webhook-secret'), ['secret' => 'whsec_'.Str::random(32)]), 200],
            'payment-intents.store' => function (): array {
                $order = $this->asConnectedOwner()->placeOrder($this->stockedVariant())->json('data.id');

                return [$this->postJson($this->url('orders/'.$order.'/payment-intents')), 201];
            },
            'payment-intents.show' => fn (): array => [$this->getJson($this->url('payment-intents/'.$this->paidOrder()['intent'])), 200],
            'payment-intents.capture' => function (): array {
                $order = $this->asConnectedOwner()->placeOrder($this->stockedVariant())->json('data.id');
                $intent = $this->postJson($this->url('orders/'.$order.'/payment-intents'))->json('data.id');
                $this->authorise($intent);

                return [$this->postJson($this->url('payment-intents/'.$intent.'/capture')), 200];
            },
            'payment-intents.refunds.store' => fn (): array => [$this->postJson($this->url('payment-intents/'.$this->paidOrder()['intent'].'/refunds'), ['amount' => '5.00', 'reason' => 'Damaged']), 201],
            'refunds.index' => function (): array {
                $this->refund();

                return [$this->getJson($this->url('refunds')), 200];
            },
            'refunds.show' => fn (): array => [$this->getJson($this->url('refunds/'.$this->refund())), 200],

            // Ledger
            'ledger.accounts.index' => fn (): array => [$this->withLedger()->getJson($this->url('ledger/accounts')), 200],
            'ledger.accounts.balance' => fn (): array => [$this->getJson($this->url('ledger/accounts/'.$this->ledgerAccounts()['cash'].'/balance')), 200],
            'ledger.entries.index' => function (): array {
                $this->journalEntry();

                return [$this->getJson($this->url('ledger/entries?sort=-posted_at')), 200];
            },
            'ledger.entries.show' => fn (): array => [$this->getJson($this->url('ledger/entries/'.$this->journalEntry())), 200],
            'ledger.entries.store' => fn (): array => [$this->postJournalEntry($this->ledgerAccounts()), 201],
            'ledger.entries.reverse' => fn (): array => [$this->postJson($this->url('ledger/entries/'.$this->journalEntry().'/reverse'), ['reason' => 'Posted twice']), 201],
            'ledger.entries.export' => function (): array {
                $this->journalEntry();

                return [$this->get($this->url('ledger/entries/export'), ['Accept' => 'text/csv']), 200];
            },
            'ledger.trial-balance' => fn (): array => [$this->withLedger()->getJson($this->url('ledger/trial-balance')), 200],

            // Webhooks
            'webhooks.event-types' => fn (): array => [$this->asOwner()->getJson($this->url('webhooks/event-types')), 200],
            'webhooks.subscriptions.index' => function (): array {
                $this->subscription();

                return [$this->getJson($this->url('webhooks/subscriptions')), 200];
            },
            'webhooks.subscriptions.store' => fn (): array => [$this->asOwner()->postJson($this->url('webhooks/subscriptions'), $this->subscriptionPayload()), 201],
            'webhooks.subscriptions.show' => fn (): array => [$this->getJson($this->url('webhooks/subscriptions/'.$this->subscription())), 200],
            'webhooks.subscriptions.update' => fn (): array => [$this->patchJson($this->url('webhooks/subscriptions/'.$this->subscription()), [...$this->subscriptionPayload(), 'status' => 'paused']), 200],
            'webhooks.subscriptions.destroy' => fn (): array => [$this->deleteJson($this->url('webhooks/subscriptions/'.$this->subscription())), 204],
            'webhooks.subscriptions.secret' => fn (): array => [$this->getJson($this->url('webhooks/subscriptions/'.$this->subscription().'/secret')), 200],
            'webhooks.subscriptions.rotate-secret' => fn (): array => [$this->postJson($this->url('webhooks/subscriptions/'.$this->subscription().'/rotate-secret'), ['previous_valid_hours' => 24]), 200],
            'webhooks.subscriptions.test' => fn (): array => [$this->postJson($this->url('webhooks/subscriptions/'.$this->subscription().'/test')), 200],
            'webhooks.deliveries.index' => function (): array {
                $this->delivery();

                return [$this->getJson($this->url('webhooks/deliveries')), 200];
            },
            'webhooks.deliveries.show' => fn (): array => [$this->getJson($this->url('webhooks/deliveries/'.$this->delivery())), 200],
            'webhooks.deliveries.redeliver' => fn (): array => [$this->postJson($this->url('webhooks/deliveries/'.$this->deadDelivery().'/redeliver')), 202],
            'events.index' => fn (): array => [$this->withProduct()->getJson($this->url('events')), 200],

            // Search
            'search.products' => fn (): array => [$this->withProduct()->getJson($this->url('search/products?q=tee')), 200],
            'search.orders' => function (): array {
                $this->order();

                return [$this->getJson($this->url('search/orders?q=example.com')), 200];
            },

            // Reporting
            'reports.sales' => fn (): array => [$this->asOwner()->getJson($this->url('reports/sales?from=2026-11-01&to=2026-11-30&group_by=week')), 200],
            'reports.top-products' => fn (): array => [$this->asOwner()->getJson($this->url('reports/top-products?from=2026-11-01&to=2026-11-30&currency=USD')), 200],
            'reports.ledger-summary' => fn (): array => [$this->asOwner()->getJson($this->url('reports/ledger-summary?from=2026-11-01&to=2026-11-30')), 200],
            'reports.exports.store' => fn (): array => [$this->asOwner()->requestExport(), 202],
            'reports.exports.show' => fn (): array => [$this->getJson($this->url('reports/exports/'.$this->asOwner()->requestExport()->assertAccepted()->json('data.id'))), 200],
        ];
    }

    // ---------------------------------------------------------------------
    // Principals
    // ---------------------------------------------------------------------

    private function asOwner(): self
    {
        $this->asOwnerUser();

        return $this;
    }

    private function asOwnerUser(): User
    {
        $tenant = Tenant::factory()->create();
        $this->tenantId = $tenant->id;

        return $this->actingAsMember($tenant, MembershipRole::Owner);
    }

    private function asConnectedOwner(): self
    {
        $this->asOwner()->putJson($this->url('payments/account'), ['account_id' => $this->newAccount()])->assertCreated();

        return $this;
    }

    private function newAccount(): string
    {
        return $this->account = 'acct_'.Str::random(16);
    }

    private function anonymous(): self
    {
        $this->withoutToken();
        $this->forgetAuthenticatedUser();

        return $this;
    }

    // ---------------------------------------------------------------------
    // Fixtures, built through the API where it can build them
    // ---------------------------------------------------------------------

    private function url(string $path): string
    {
        return '/api/'.$this->version.'/'.$path;
    }

    private function unique(string $prefix): string
    {
        return $prefix.'-'.Str::lower(Str::random(8));
    }

    private function apiKey(): string
    {
        return (string) $this->postJson($this->url('api-keys'), ['name' => 'Spare', 'scopes' => ['orders:read']])->assertCreated()->json('data.id');
    }

    private function member(MembershipRole $role): string
    {
        return Membership::factory()->create([
            'tenant_id' => $this->tenantId,
            'user_id' => User::factory()->create()->id,
            'role' => $role,
        ])->id;
    }

    private function invitationToken(string $email): string
    {
        $token = null;

        Notification::assertSentTo(
            new AnonymousNotifiable,
            MemberInvited::class,
            function (MemberInvited $notification, array $channels, AnonymousNotifiable $notifiable) use ($email, &$token): bool {
                if (($notifiable->routes['mail'] ?? null) !== $email) {
                    return false;
                }

                $token = $notification->token;

                return true;
            },
        );

        self::assertIsString($token);

        return $token;
    }

    /**
     * @return array<string, mixed>
     */
    private function productPayload(): array
    {
        return [
            'name' => 'Organic Tee',
            'description' => 'Heavyweight, garment dyed.',
            'status' => 'active',
            'variants' => [[
                'sku' => $this->unique('TEE'),
                'name' => 'Red / M',
                'options' => ['colour' => 'red', 'size' => 'M'],
                'prices' => [['currency' => 'USD', 'amount' => '20.00']],
            ]],
        ];
    }

    private function withProduct(): self
    {
        $this->product();

        return $this;
    }

    /**
     * A product of a fresh tenant, whose owner the following requests act as.
     *
     * @return array{id: string, variant: string}
     */
    private function product(): array
    {
        $product = $this->asOwner()->postJson($this->url('products'), $this->productPayload())->assertCreated();

        return ['id' => (string) $product->json('data.id'), 'variant' => (string) $product->json('data.variants.0.id')];
    }

    /**
     * A variant with stock, in the scenario's tenant (a fresh one if it has
     * none yet), so a tenant already set up, with a connected payment
     * account say, is kept.
     */
    private function stockedVariant(): string
    {
        if ($this->tenantId === '') {
            $this->asOwner();
        }

        $variant = (string) $this->postJson($this->url('products'), $this->productPayload())->assertCreated()->json('data.variants.0.id');
        $this->postJson($this->url('variants/'.$variant.'/stock-adjustments'), ['quantity' => 50, 'reason' => 'received'])->assertCreated();

        return $variant;
    }

    /**
     * @return TestResponse<Response>
     */
    private function placeOrder(string $variant): TestResponse
    {
        return $this->postJson($this->url('orders'), [
            'currency' => 'USD',
            'customer' => ['email' => 'buyer@example.com', 'name' => 'Ada Buyer'],
            'lines' => [['variant_id' => $variant, 'quantity' => 2]],
        ]);
    }

    private function order(): string
    {
        return (string) $this->placeOrder($this->stockedVariant())->assertCreated()->json('data.id');
    }

    /**
     * @return array{order: string, intent: string}
     */
    private function paidOrder(): array
    {
        $order = (string) $this->asConnectedOwner()->placeOrder($this->stockedVariant())->assertCreated()->json('data.id');
        $intent = (string) $this->postJson($this->url('orders/'.$order.'/payment-intents'))->assertCreated()->json('data.id');
        $this->authorise($intent);
        $this->postJson($this->url('payment-intents/'.$intent.'/capture'))->assertOk();

        return ['order' => $order, 'intent' => $intent];
    }

    private function authorise(string $intent): void
    {
        $reference = $this->app->make(TenantContext::class)->runAs(
            $this->tenantId,
            static fn (): string => PaymentIntent::query()->whereKey($intent)->valueOrFail('gateway_ref'),
        );

        $this->app->make(FakeGateway::class)->authorise(new GatewayAccount($this->account), $reference);
    }

    private function refund(): string
    {
        return (string) $this->postJson($this->url('payment-intents/'.$this->paidOrder()['intent'].'/refunds'), ['amount' => '5.00'])->assertCreated()->json('data.id');
    }

    /**
     * @return TestResponse<Response>
     */
    private function scheduledPrice(string $variant): TestResponse
    {
        return $this->postJson($this->url('variants/'.$variant.'/scheduled-prices'), [
            'currency' => 'USD',
            'amount' => '15.00',
            'valid_from' => now()->addDay()->toIso8601String(),
            'valid_to' => now()->addDays(8)->toIso8601String(),
        ]);
    }

    /**
     * @return TestResponse<Response>
     */
    private function importCsv(): TestResponse
    {
        $csv = "handle,name,description,status,sku,variant_name,options,price_usd,price_jpy\r\n"
            .'mug,Enamel Mug,,active,'.$this->unique('MUG').",,,12.50,\r\n";

        return $this->post($this->url('products/import'), [
            'file' => UploadedFile::fake()->createWithContent('catalog.csv', $csv),
        ], ['Accept' => 'application/json', 'Content-Type' => 'multipart/form-data']);
    }

    private function withLedger(): self
    {
        $this->ledgerAccounts();

        return $this;
    }

    /**
     * @return array{cash: string, equity: string}
     */
    private function ledgerAccounts(): array
    {
        $this->asOwner();

        return $this->app->make(TenantContext::class)->runAs($this->tenantId, function (): array {
            $accounts = $this->app->make(Accounts::class);
            $accounts->seed(Currency::USD);

            return [
                'cash' => $accounts->get(ChartOfAccounts::CASH_CLEARING, Currency::USD)->id,
                'equity' => $accounts->get(ChartOfAccounts::OWNER_EQUITY, Currency::USD)->id,
            ];
        });
    }

    /**
     * @param  array{cash: string, equity: string}  $accounts
     * @return TestResponse<Response>
     */
    private function postJournalEntry(array $accounts): TestResponse
    {
        return $this->postJson($this->url('ledger/entries'), [
            'currency' => 'USD',
            'description' => 'Opening cash float',
            'reason' => 'Till opened with the owner\'s cash',
            'lines' => [
                ['account_id' => $accounts['cash'], 'side' => 'debit', 'amount' => '100.00'],
                ['account_id' => $accounts['equity'], 'side' => 'credit', 'amount' => '100.00', 'memo' => 'Owner contribution'],
            ],
        ]);
    }

    private function journalEntry(): string
    {
        return (string) $this->postJournalEntry($this->ledgerAccounts())->assertCreated()->json('data.id');
    }

    /**
     * @return array<string, mixed>
     */
    private function subscriptionPayload(): array
    {
        return ['url' => self::RECEIVER, 'event_types' => ['catalog.product_created'], 'description' => 'Warehouse sync'];
    }

    private function subscription(): string
    {
        return (string) $this->asOwner()->postJson($this->url('webhooks/subscriptions'), $this->subscriptionPayload())->assertCreated()->json('data.id');
    }

    private function delivery(): string
    {
        return (string) $this->postJson($this->url('webhooks/subscriptions/'.$this->subscription().'/test'))->assertOk()->json('data.id');
    }

    private function deadDelivery(): string
    {
        config(['webhooks.retry_schedule' => []]);
        $this->receiverStatus = 503;

        try {
            $subscription = $this->subscription();
            $this->postJson($this->url('products'), $this->productPayload())->assertCreated();

            $deliveries = $this->getJson($this->url('webhooks/deliveries?status=dead&subscription_id='.$subscription))->assertOk();

            return (string) $deliveries->json('data.0.id');
        } finally {
            $this->receiverStatus = 200;
        }
    }

    /**
     * @return TestResponse<Response>
     */
    private function requestExport(): TestResponse
    {
        config(['reports.exports.disk' => 's3', 'reports.exports.public_endpoint' => null]);
        $disk = Storage::fake('s3');
        self::assertInstanceOf(FilesystemAdapter::class, $disk);
        $disk->buildTemporaryUrlsUsing(fn (string $path, DateTimeInterface $expires): string => 'https://exports.test/'.$path.'?expires='.$expires->getTimestamp());

        return $this->postJson($this->url('reports/exports'), ['report' => 'sales', 'from' => '2026-11-01', 'to' => '2026-11-30']);
    }
}
