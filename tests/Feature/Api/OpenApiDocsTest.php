<?php

use Illuminate\Support\Facades\Route;

function documentedApiPaths(string $body): array
{
    preg_match_all('/^ {2}(\/api\/\S+):/m', $body, $matches);

    return $matches[1];
}

function registeredApiPaths(): array
{
    return collect(Route::getRoutes()->getRoutes())
        ->map(fn ($route) => $route->uri())
        ->filter(fn ($uri) => str_starts_with($uri, 'api/'))
        ->reject(fn ($uri) => $uri === 'api/openapi.yaml')
        ->map(fn ($uri) => '/'.$uri)
        ->unique()
        ->values()
        ->all();
}

it('serves the OpenAPI spec with no-cache headers', function () {
    $spec = file_get_contents(resource_path('docs/openapi.yaml'));

    $response = $this->get('/api/openapi.yaml');

    $response->assertOk();
    $response->assertHeader('Content-Type', 'application/yaml');
    expect($response->headers->get('Cache-Control'))->toContain('no-cache');
    expect($response->streamedContent())->toBe($spec);
});

it('keeps the OpenAPI spec in sync with registered API routes', function () {
    $body = $this->get('/api/openapi.yaml')->assertOk()->streamedContent();

    $documented = documentedApiPaths($body);
    $registered = registeredApiPaths();

    foreach ($registered as $path) {
        expect(str_contains($body, '  '.$path.':'))->toBeTrue();
    }

    foreach ($documented as $path) {
        expect($registered)->toContain($path);
    }
});

it('serves the swagger docs page pointing at the spec', function () {
    $this->get('/docs')
        ->assertOk()
        ->assertSee('/api/openapi.yaml', false);
});
