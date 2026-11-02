<?php

namespace App\Http\Controllers;

class DocsController extends Controller
{
    public function __invoke()
    {
        return response()->view('swagger')->withHeaders(['Cache-Control' => 'no-cache']);
    }

    public function apiYaml()
    {
        return response()->file(resource_path('docs/openapi.yaml'), [
            'Content-Type' => 'application/yaml',
            'Cache-Control' => 'no-cache, must-revalidate',
        ]);
    }
}
