<?php

declare(strict_types=1);

namespace Tests\Feature\Http;

use App\Http\OpenApi\OpenApiDocument;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * /docs serves the committed OpenAPI document and a page rendering it: open
 * in development, behind HTTP Basic credentials elsewhere, absent without them.
 */
final class ApiDocsTest extends TestCase
{
    #[Test]
    public function the_document_and_page_are_open_in_development(): void
    {
        $this->get('/docs/openapi.yaml')
            ->assertOk()
            ->assertHeader('Content-Type', 'application/yaml; charset=UTF-8');
        self::assertSame((string) file_get_contents(base_path(OpenApiDocument::PATH)), $this->get('/docs/openapi.yaml')->streamedContent());

        $page = $this->get('/docs')->assertOk()->assertSee(route('docs.document'), false);

        // The page brings its own policy, allowing the pinned renderer only.
        self::assertStringContainsString('script-src https://unpkg.com;', (string) $page->headers->get('Content-Security-Policy'));
        self::assertStringContainsString("frame-ancestors 'none'", (string) $page->headers->get('Content-Security-Policy'));
    }

    #[Test]
    public function elsewhere_the_docs_are_absent_until_credentials_are_configured(): void
    {
        $this->inProduction();

        $this->get('/docs')->assertNotFound();
        $this->get('/docs/openapi.yaml')->assertNotFound();
    }

    #[Test]
    public function elsewhere_the_docs_need_the_configured_credentials(): void
    {
        $this->inProduction();
        config(['api.docs.username' => 'partners', 'api.docs.password' => 'correct-horse-battery']);

        $this->get('/docs')
            ->assertUnauthorized()
            ->assertHeader('WWW-Authenticate', 'Basic realm="Vendra API docs", charset="UTF-8"');
        $this->withBasicAuth('partners', 'wrong')->get('/docs')->assertUnauthorized();
        $this->withBasicAuth('someone', 'correct-horse-battery')->get('/docs')->assertUnauthorized();

        $this->withBasicAuth('partners', 'correct-horse-battery')->get('/docs')->assertOk();
        $this->withBasicAuth('partners', 'correct-horse-battery')->get('/docs/openapi.yaml')->assertOk();
    }

    private function inProduction(): void
    {
        $this->app->detectEnvironment(static fn (): string => 'production');
    }
}
