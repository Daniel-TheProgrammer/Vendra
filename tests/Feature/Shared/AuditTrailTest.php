<?php

declare(strict_types=1);

namespace Tests\Feature\Shared;

use App\Shared\Application\Audit\AuditTrail;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The audit trail is evidence: written once, never changed or removed, even
 * with the application's own database credentials.
 */
#[Group('database')]
final class AuditTrailTest extends TestCase
{
    use RefreshDatabase;

    private function recorded(): string
    {
        $this->app->make(AuditTrail::class)->record('auth.login_failed', metadata: ['email' => 'grace@example.com']);

        return (string) DB::table('audit_logs')->where('action', 'auth.login_failed')->value('id');
    }

    /**
     * @param  Closure(): int  $statement
     */
    private function assertRefused(Closure $statement, string $operation): void
    {
        try {
            // A savepoint: the refusal must not poison the test's transaction.
            DB::transaction($statement);
            self::fail(sprintf('%s on audit_logs must be refused.', $operation));
        } catch (QueryException $refused) {
            self::assertStringContainsString('audit_logs is append-only: '.$operation.' is not allowed', $refused->getMessage());
        }
    }

    #[Test]
    public function a_record_cannot_be_changed(): void
    {
        $id = $this->recorded();

        $this->assertRefused(static fn (): int => DB::table('audit_logs')->where('id', $id)->update(['action' => 'auth.login']), 'UPDATE');

        self::assertSame('auth.login_failed', DB::table('audit_logs')->where('id', $id)->value('action'));
    }

    #[Test]
    public function a_record_cannot_be_removed(): void
    {
        $id = $this->recorded();

        $this->assertRefused(static fn (): int => DB::table('audit_logs')->where('id', $id)->delete(), 'DELETE');

        self::assertSame(1, DB::table('audit_logs')->where('id', $id)->count());
    }

    #[Test]
    public function records_keep_being_added(): void
    {
        $this->recorded();
        $this->recorded();

        self::assertSame(2, DB::table('audit_logs')->where('action', 'auth.login_failed')->count());
    }
}
