<?php

declare(strict_types=1);

namespace App\Modules\Identity\Tests\Feature;

use App\Modules\Identity\Application\Services\ApiKeyIssuer;
use App\Modules\Identity\Application\Services\TokenIssuer;
use App\Modules\Identity\Domain\ApiScope;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Tenancy\Infrastructure\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Credentials cannot be guessed and cannot be read back: every secret has at
 * least 238 bits from a CSPRNG (40 characters of [A-Za-z0-9]), no two are
 * alike, and the database holds only their SHA-256 (docs/security-checklist.md).
 */
#[Group('database')]
final class CredentialStrengthTest extends TestCase
{
    use RefreshDatabase;

    private const SAMPLES = 25;

    /** log2(62) bits per character, 40 characters. */
    private const MIN_BITS = 238;

    private function bits(string $secret): float
    {
        self::assertMatchesRegularExpression('/^[A-Za-z0-9]+$/', $secret);

        return strlen($secret) * log(62, 2);
    }

    #[Test]
    public function personal_access_tokens_are_long_random_unique_and_stored_hashed(): void
    {
        $tenant = Tenant::factory()->create();
        $user = User::factory()->create();
        $issuer = $this->app->make(TokenIssuer::class);
        $seen = [];

        for ($i = 0; $i < self::SAMPLES; $i++) {
            $issued = $issuer->issue($user, $tenant->id, 'sample');
            // "<id>|vendra_pat_<40 random><8 crc32>"
            [$id, $secret] = explode('|', $issued->plainTextToken, 2);
            self::assertStringStartsWith('vendra_pat_', $secret);
            $random = substr($secret, strlen('vendra_pat_'), 40);

            self::assertGreaterThanOrEqual(self::MIN_BITS, $this->bits($random));
            $seen[$random] = true;

            $stored = DB::table('personal_access_tokens')->where('id', $id)->value('token');
            self::assertSame(hash('sha256', $secret), $stored);
            self::assertStringNotContainsString($random, (string) json_encode(DB::table('personal_access_tokens')->where('id', $id)->first()));
        }

        self::assertCount(self::SAMPLES, $seen, 'no two tokens alike');
    }

    #[Test]
    public function api_keys_are_long_random_unique_and_stored_hashed(): void
    {
        $tenant = Tenant::factory()->create();
        $issuer = $this->app->make(ApiKeyIssuer::class);
        $seen = [];

        for ($i = 0; $i < self::SAMPLES; $i++) {
            $issued = $issuer->issue($tenant->id, 'sample', [ApiScope::CatalogRead], null, null);
            // "vendra_sk_<8 lookup prefix>_<40 random>"
            self::assertMatchesRegularExpression('/^vendra_sk_[a-z0-9]{8}_[A-Za-z0-9]{40}$/', $issued->plainTextKey);
            $random = substr($issued->plainTextKey, -40);

            self::assertGreaterThanOrEqual(self::MIN_BITS, $this->bits($random));
            $seen[$random] = true;

            $row = DB::table('api_keys')->where('id', $issued->key->id)->first();
            self::assertNotNull($row);
            self::assertSame(hash('sha256', $issued->plainTextKey), $row->secret_hash);
            self::assertStringNotContainsString($random, (string) json_encode($row));
        }

        self::assertCount(self::SAMPLES, $seen, 'no two keys alike');
    }
}
