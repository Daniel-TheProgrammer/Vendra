<?php

declare(strict_types=1);

namespace Tests\Feature\Http;

use App\Modules\Tenancy\Infrastructure\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The cross-cutting HTTP contract of docs/api-conventions.md.
 */
final class ApiConventionsTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_get_carries_an_etag_and_a_client_holding_it_gets_304(): void
    {
        $this->actingAsMember(Tenant::factory()->create());

        $first = $this->getJson('/api/v1/tenant')->assertOk();
        $etag = $first->headers->get('ETag');
        self::assertIsString($etag);
        self::assertStringStartsWith('W/"', $etag);
        self::assertStringContainsString('no-cache', (string) $first->headers->get('Cache-Control'));
        self::assertStringContainsString('private', (string) $first->headers->get('Cache-Control'));

        $notModified = $this->getJson('/api/v1/tenant', ['If-None-Match' => $etag]);
        $notModified->assertStatus(304)->assertHeader('ETag', $etag)->assertHeader('RateLimit-Limit', '60');
        self::assertSame('', $notModified->getContent());

        $this->getJson('/api/v1/tenant', ['If-None-Match' => 'W/"stale"'])->assertOk();
    }

    #[Test]
    public function a_version_etag_is_for_writes_and_never_answers_with_304(): void
    {
        $this->actingAsMember(Tenant::factory()->create());
        $id = $this->postJson('/api/v1/products', ['name' => 'Lamp', 'variants' => [['sku' => 'LAMP-1']]])->assertCreated()->json('data.id');
        self::assertIsString($id);

        $this->getJson('/api/v1/products/'.$id)->assertOk()->assertHeader('ETag', '"1"');

        // Stock can move without a new version, so the body is always sent.
        $this->getJson('/api/v1/products/'.$id, ['If-None-Match' => '"1"'])->assertOk()->assertJsonPath('data.id', $id);
    }

    #[Test]
    public function a_client_that_accepts_nothing_the_endpoint_produces_gets_406(): void
    {
        $this->actingAsMember(Tenant::factory()->create());

        $this->get('/api/v1/tenant', ['Accept' => 'application/xml'])
            ->assertStatus(406)
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertJsonPath('type', 'urn:problem-type:not-acceptable');
        $this->get('/api/v1/tenant', ['Accept' => 'application/json;q=0, text/html'])->assertStatus(406);

        $this->get('/api/v1/tenant', ['Accept' => 'text/html, */*;q=0.1'])->assertOk();
        $this->get('/api/v1/tenant', ['Accept' => 'application/*'])->assertOk();
        $this->get('/api/v1/tenant', ['Accept' => 'application/problem+json'])->assertOk();
        $this->get('/api/v1/tenant')->assertOk();

        $this->get('/api/v1/ledger/entries/export', ['Accept' => 'text/csv'])->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $this->get('/api/v1/ledger/entries/export', ['Accept' => 'application/json'])->assertStatus(406)->assertJsonPath('detail', 'This endpoint produces text/csv.');
    }

    #[Test]
    public function a_body_over_the_limit_is_refused_before_anything_reads_it(): void
    {
        config(['api.max_body_kilobytes' => 1]);
        $this->actingAsMember(Tenant::factory()->create());

        $this->postJson('/api/v1/products', ['name' => str_repeat('x', 2048), 'variants' => [['sku' => 'BIG-1']]])
            ->assertStatus(413)
            ->assertJsonPath('type', 'urn:problem-type:content-too-large')
            ->assertJsonPath('title', 'Content Too Large');

        $this->postJson('/api/v1/products', ['name' => 'Small', 'variants' => [['sku' => 'SMALL-1']]])->assertCreated();
    }

    #[Test]
    public function every_response_carries_the_security_headers_and_no_banner(): void
    {
        foreach (['/api/v1/tenant', '/api/v1/no-such-route', '/up'] as $uri) {
            $response = $this->get($uri);

            $response->assertHeader('X-Content-Type-Options', 'nosniff')
                ->assertHeader('X-Frame-Options', 'DENY')
                ->assertHeader('Referrer-Policy', 'no-referrer')
                ->assertHeaderMissing('X-Powered-By')
                ->assertHeaderMissing('Strict-Transport-Security');
            self::assertStringContainsString("frame-ancestors 'none'", (string) $response->headers->get('Content-Security-Policy'), $uri);
        }

        $this->get('https://localhost/api/v1/tenant')->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
    }

    #[Test]
    public function only_the_configured_origins_may_call_the_api_from_a_browser(): void
    {
        config(['cors.allowed_origins' => ['https://app.vendra.test']]);

        $preflight = $this->call('OPTIONS', '/api/v1/products', server: [
            'HTTP_ORIGIN' => 'https://app.vendra.test',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'authorization, content-type, idempotency-key',
        ]);
        $preflight->assertNoContent()
            ->assertHeader('Access-Control-Allow-Origin', 'https://app.vendra.test')
            ->assertHeader('Access-Control-Max-Age', '600')
            ->assertHeaderMissing('Access-Control-Allow-Credentials');

        $this->getJson('/api/v1/tenant', ['Origin' => 'https://app.vendra.test'])
            ->assertHeader('Access-Control-Allow-Origin', 'https://app.vendra.test');
        self::assertStringContainsString('RateLimit-Remaining', (string) $this->getJson('/api/v1/tenant', ['Origin' => 'https://app.vendra.test'])->headers->get('Access-Control-Expose-Headers'));

        // Any other origin is never echoed back, so browsers refuse it.
        $foreign = $this->call('OPTIONS', '/api/v1/products', server: [
            'HTTP_ORIGIN' => 'https://evil.example',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
        ]);
        self::assertNotSame('https://evil.example', $foreign->headers->get('Access-Control-Allow-Origin'));

        config(['cors.allowed_origins' => ['https://app.vendra.test', 'https://admin.vendra.test']]);
        $this->call('OPTIONS', '/api/v1/products', server: [
            'HTTP_ORIGIN' => 'https://evil.example',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
        ])->assertHeaderMissing('Access-Control-Allow-Origin');
    }

    #[Test]
    public function by_default_no_browser_origin_is_allowed(): void
    {
        $this->getJson('/api/v1/tenant', ['Origin' => 'http://localhost:3000'])->assertHeaderMissing('Access-Control-Allow-Origin');
    }
}
