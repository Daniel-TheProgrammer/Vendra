<?php

declare(strict_types=1);

namespace Tests\Feature\Http;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Horizon shows every tenant's jobs: open in development, behind the
 * operators' HTTP Basic credentials elsewhere, absent without them.
 */
final class HorizonAccessTest extends TestCase
{
    private function inProduction(): void
    {
        $this->app->detectEnvironment(static fn (): string => 'production');
    }

    #[Test]
    public function the_dashboard_is_open_in_development_with_its_own_content_security_policy(): void
    {
        $page = $this->get('/horizon')->assertOk();

        self::assertStringContainsString("script-src 'self' 'unsafe-inline'", (string) $page->headers->get('Content-Security-Policy'));
        self::assertStringContainsString("frame-ancestors 'none'", (string) $page->headers->get('Content-Security-Policy'));
    }

    #[Test]
    public function elsewhere_it_is_absent_until_credentials_are_configured(): void
    {
        $this->inProduction();

        $this->get('/horizon')->assertNotFound();
        $this->get('/horizon/api/stats')->assertNotFound();
    }

    #[Test]
    public function elsewhere_it_needs_the_configured_credentials(): void
    {
        $this->inProduction();
        config(['horizon.dashboard.username' => 'ops', 'horizon.dashboard.password' => 'correct-horse-battery']);

        $this->get('/horizon')
            ->assertUnauthorized()
            ->assertHeader('WWW-Authenticate', 'Basic realm="Vendra Horizon", charset="UTF-8"');
        $this->withBasicAuth('ops', 'wrong')->get('/horizon/api/stats')->assertUnauthorized();
        $this->withBasicAuth('ops', 'correct-horse-battery')->get('/horizon')->assertOk();
    }
}
