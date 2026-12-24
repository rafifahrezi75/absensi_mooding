<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\Response;

class FaceEngineProxyController extends Controller
{
    public function proxy(Request $request, string $path = '')
    {
        $normalizedPath = trim($path, '/');
        $allowedRequests = [
            'GET' => ['health'],
            'POST' => ['api/v1/recognize', 'api/v1/enroll', 'api/v1/cache/sync'],
        ];
        $method = strtoupper($request->method());

        $providedSecret = (string) $request->header('X-Biometric-Secret');
        $expectedSecret = (string) config('biometric.shared_secret');
        if ($providedSecret !== '' && ($expectedSecret === '' || ! hash_equals($expectedSecret, $providedSecret))) {
            return response()->json([
                'status' => 'error',
                'message' => 'Biometric secret tidak valid',
            ], Response::HTTP_UNAUTHORIZED);
        }

        if (! in_array($normalizedPath, $allowedRequests[$method] ?? [], true)) {
            abort(Response::HTTP_NOT_FOUND);
        }

        $engineUrl = rtrim((string) config('biometric.engine_url'), '/').'/'.$normalizedPath;

        try {
            $httpRequest = Http::withHeaders([
                'X-Biometric-Secret' => (string) config('biometric.shared_secret'),
            ])->connectTimeout(5)->timeout(30);

            if ($method === 'GET') {
                $response = $httpRequest->get($engineUrl, $request->query());
            } elseif (count($request->allFiles()) > 0) {
                foreach ($request->allFiles() as $name => $files) {
                    $fileList = is_array($files) ? $files : [$files];
                    foreach ($fileList as $file) {
                        if ($file && $file->isValid()) {
                            $httpRequest->attach(
                                $name,
                                file_get_contents($file->getRealPath()),
                                $file->getClientOriginalName() ?: 'file.bin'
                            );
                        }
                    }
                }
                $response = $httpRequest->post($engineUrl, $request->except(array_keys($request->allFiles())));
            } else {
                $payload = $request->json()->all();
                if (! empty($payload)) {
                    $response = $httpRequest->post($engineUrl, $payload);
                } else {
                    $raw = $request->getContent();
                    $response = $httpRequest
                        ->withBody($raw, $request->header('Content-Type', 'application/json'))
                        ->send($method, $engineUrl);
                }
            }

            return response($response->body(), $response->status())
                ->header('Content-Type', $response->header('Content-Type') ?? 'application/json');
        } catch (\Throwable $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Python Face Engine tidak dapat dihubungi di port 8005',
            ], Response::HTTP_SERVICE_UNAVAILABLE);
        }
    }
}
