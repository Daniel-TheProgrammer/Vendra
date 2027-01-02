<?php

declare(strict_types=1);

namespace App\Modules\Identity\Application\Queries;

use App\Modules\Identity\Infrastructure\Models\Membership;
use App\Modules\Identity\Infrastructure\Models\User;

/**
 * The verified e-mail address of a member of the tenant, or null: for an id
 * that is not a user (an API key), a user who left the tenant, or an address
 * not verified yet. Who may be e-mailed tenant data is decided here.
 */
final readonly class MemberEmail
{
    public function __invoke(string $userId, string $tenantId): ?string
    {
        $membership = Membership::query()->with('user')->where('tenant_id', $tenantId)->where('user_id', $userId)->first();
        $user = $membership?->user;

        return $user instanceof User && $user->email_verified_at !== null ? $user->email : null;
    }
}
