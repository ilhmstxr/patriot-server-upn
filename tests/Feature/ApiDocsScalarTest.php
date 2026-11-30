<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class ApiDocsScalarTest extends TestCase
{
    public function test_scalar_docs_page_renders_successfully(): void
    {
        $response = $this->get('/docs');

        $response->assertStatus(200);
        $response->assertSee('@scalar/api-reference', false);
        $response->assertSee(route('api.docs.spec'), false);
    }

    public function test_api_docs_redirects_to_docs(): void
    {
        $response = $this->get('/api/docs');

        $response->assertRedirect('/docs');
    }

    public function test_openapi_spec_is_valid_and_covers_all_api_routes(): void
    {
        $response = $this->get('/docs/openapi.json');

        $response->assertStatus(200);
        $response->assertHeader('content-type', 'application/json');

        $spec = $response->json();

        $this->assertSame('3.1.0', $spec['openapi'] ?? null);
        $this->assertNotEmpty($spec['servers'][0]['url'] ?? null);
        $this->assertArrayHasKey('bearerAuth', $spec['components']['securitySchemes'] ?? []);

        $documentedPaths = array_keys($spec['paths'] ?? []);

        $apiRoutes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => str_starts_with($route->uri(), 'api/'))
            ->map(fn ($route) => '/' . $route->uri())
            ->unique()
            ->values();

        $this->assertNotEmpty($apiRoutes);

        foreach ($apiRoutes as $uri) {
            $this->assertContains($uri, $documentedPaths, "Route API {$uri} belum terdokumentasi di openapi.json");
        }
    }
}
