<?php

declare(strict_types=1);

use App\Modules\Catalog\CatalogServiceProvider;
use App\Modules\Identity\IdentityServiceProvider;
use App\Modules\Ledger\LedgerServiceProvider;
use App\Modules\Orders\OrdersServiceProvider;
use App\Modules\Payments\PaymentsServiceProvider;
use App\Modules\Reporting\ReportingServiceProvider;
use App\Modules\Search\SearchServiceProvider;
use App\Modules\Tenancy\TenancyServiceProvider;
use App\Modules\Webhooks\WebhooksServiceProvider;
use App\Providers\AppServiceProvider;
use App\Shared\Infrastructure\Observability\ObservabilityServiceProvider;
use App\Shared\SharedServiceProvider;

return [
    AppServiceProvider::class,
    SharedServiceProvider::class,
    ObservabilityServiceProvider::class,

    // Modules, in dependency order.
    TenancyServiceProvider::class,
    IdentityServiceProvider::class,
    CatalogServiceProvider::class,
    OrdersServiceProvider::class,
    LedgerServiceProvider::class,
    PaymentsServiceProvider::class,
    WebhooksServiceProvider::class,
    SearchServiceProvider::class,
    ReportingServiceProvider::class,
];
