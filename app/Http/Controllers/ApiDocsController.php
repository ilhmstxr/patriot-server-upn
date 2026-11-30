<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ApiDocsController extends Controller
{
    /**
     * Menampilkan halaman dokumentasi API interaktif menggunakan Scalar.
     */
    public function index(): View
    {
        $scalarConfig = [
            'theme' => 'saturn',
            'layout' => 'modern',
            'showSidebar' => true,
            'hideDownloadButton' => false,
            'searchHotKey' => 'k',
            'defaultHttpClient' => [
                'targetKey' => 'js',
                'clientKey' => 'fetch',
            ],
            'authentication' => [
                'preferredSecurityScheme' => 'bearerAuth',
            ],
        ];

        return view('docs.scalar', [
            'specUrl' => route('api.docs.spec'),
            'scalarConfig' => $scalarConfig,
        ]);
    }

    /**
     * Mengembalikan spesifikasi OpenAPI 3.1.0 dengan server URL dinamis sesuai environment.
     */
    public function spec(Request $request): JsonResponse
    {
        $specPath = resource_path('docs/openapi.json');

        if (!is_file($specPath)) {
            abort(404, 'File spesifikasi OpenAPI tidak ditemukan.');
        }

        $spec = json_decode((string) file_get_contents($specPath), true);

        if (!is_array($spec)) {
            abort(500, 'Format spesifikasi OpenAPI tidak valid.');
        }

        $currentOrigin = rtrim($request->getSchemeAndHttpHost(), '/');
        $configuredUrl = rtrim((string) config('app.url'), '/');

        $servers = [
            [
                'url' => $currentOrigin,
                'description' => 'Server Aktif Saat Ini',
            ],
        ];

        if ($configuredUrl !== '' && $configuredUrl !== $currentOrigin) {
            $servers[] = [
                'url' => $configuredUrl,
                'description' => 'APP_URL (.env)',
            ];
        }

        $spec['servers'] = $servers;

        return response()
            ->json($spec, 200, [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            ->header('Cache-Control', 'no-cache, no-store, must-revalidate');
    }
}
