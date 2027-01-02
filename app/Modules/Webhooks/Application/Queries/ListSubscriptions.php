<?php

declare(strict_types=1);

namespace App\Modules\Webhooks\Application\Queries;

use App\Modules\Webhooks\Domain\SubscriptionStatus;
use App\Modules\Webhooks\Infrastructure\Models\WebhookSubscription;
use App\Shared\Application\Query\CursorPage;
use App\Shared\Application\Query\Sort;
use Illuminate\Pagination\CursorPaginator;

final readonly class ListSubscriptions
{
    public const MAX_PER_PAGE = 100;

    public const SORTABLE = ['created_at'];

    /**
     * @return CursorPaginator<int, WebhookSubscription>
     */
    public function __invoke(?SubscriptionStatus $status = null, int $perPage = 25, ?string $cursor = null, ?Sort $sort = null): CursorPaginator
    {
        $query = WebhookSubscription::query()
            ->when($status instanceof SubscriptionStatus, static fn ($query) => $query->where('status', $status));

        return CursorPage::of(($sort ?? $this->defaultSort())->applyTo($query), $perPage, self::MAX_PER_PAGE, $cursor);
    }

    private function defaultSort(): Sort
    {
        return Sort::parse('-created_at', self::SORTABLE);
    }
}
