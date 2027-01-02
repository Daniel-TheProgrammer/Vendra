<?php

declare(strict_types=1);

namespace App\Modules\Webhooks\Application\Queries;

use App\Modules\Webhooks\Domain\DeliveryStatus;
use App\Modules\Webhooks\Infrastructure\Models\WebhookDelivery;
use App\Shared\Application\Query\CursorPage;
use App\Shared\Application\Query\Sort;
use App\Shared\Domain\Exception\EntityNotFound;
use Illuminate\Pagination\CursorPaginator;

final readonly class ListDeliveries
{
    public const MAX_PER_PAGE = 100;

    public const SORTABLE = ['created_at'];

    /**
     * Newest first.
     *
     * @return CursorPaginator<int, WebhookDelivery>
     */
    public function __invoke(?DeliveryStatus $status = null, ?string $subscriptionId = null, ?string $eventType = null, int $perPage = 25, ?string $cursor = null, ?Sort $sort = null): CursorPaginator
    {
        $query = WebhookDelivery::query()
            ->when($status instanceof DeliveryStatus, static fn ($query) => $query->where('status', $status))
            ->when($subscriptionId !== null, static fn ($query) => $query->where('subscription_id', $subscriptionId))
            ->when($eventType !== null, static fn ($query) => $query->where('event_type', $eventType));

        return CursorPage::of(($sort ?? $this->defaultSort())->applyTo($query), $perPage, self::MAX_PER_PAGE, $cursor);
    }

    /**
     * @throws EntityNotFound
     */
    public function find(string $id): WebhookDelivery
    {
        return WebhookDelivery::query()->whereKey($id)->first() ?? throw EntityNotFound::withId('Webhook delivery', $id);
    }

    private function defaultSort(): Sort
    {
        return Sort::parse('-created_at', self::SORTABLE);
    }
}
