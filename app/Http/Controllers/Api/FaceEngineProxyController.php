<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use Illuminate\Support\Facades\Cache;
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
        $privatePath = in_array($normalizedPath, ['api/v1/enroll', 'api/v1/cache/sync'], true);
        if (($privatePath || $providedSecret !== '') && ($expectedSecret === '' || ! hash_equals($expectedSecret, $providedSecret))) {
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

            if ($method === 'POST' && $normalizedPath === 'api/v1/cache/sync') {
                $payload = $request->json()->all();
                return Cache::lock('mooding-master-gallery-sync', 600)->block(5, function () use ($payload, $httpRequest, $engineUrl) {
                    if (! is_array($payload['employees'] ?? null) || ($payload['replace_all'] ?? false) !== true) {
                        return response()->json(['message' => 'Snapshot gallery tidak valid.'], 422);
                    }
                    $companies = array_map('intval', config('mooding.company_ids', []));
                    foreach ($payload['employees'] as &$item) {
                        if (! is_array($item) || ! in_array((int) ($item['company_id'] ?? 0), $companies, true)) {
                            return response()->json(['message' => 'Company gallery tidak sesuai konfigurasi VPS.'], 409);
                        }
                        $local = Employee::where('company_id', $item['company_id'])->where('external_karyawan_id', $item['external_karyawan_id'] ?? 0)->first();
                        if (! $local) {
                            return response()->json(['message' => 'Data karyawan baru menunggu sinkronisasi master.'], 409);
                        }
                        $item['employee_id'] = $local->id;
                    }
                    unset($item);
                    $response = $httpRequest->timeout(90)->post($engineUrl, $payload);
                    return response($response->body(), $response->status())->header('Content-Type', $response->header('Content-Type') ?? 'application/json');
                });
            }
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
                $fields = $request->except(array_keys($request->allFiles()));
                if ($normalizedPath === 'api/v1/recognize') {
                    $configured = array_map('intval', config('mooding.company_ids', []));
                    $allowed = json_decode((string) ($fields['allowed_company_ids'] ?? '[]'), true);
                    $allowed = is_array($allowed) ? array_map('intval', $allowed) : [];
                    $company = (int) ($fields['company_id'] ?? 0);
                    if (! in_array($company, $configured, true)) {
                        return response()->json(['message' => 'Company kiosk tidak sesuai konfigurasi.'], 403);
                    }
                    $fields['allowed_company_ids'] = json_encode(array_values(array_intersect($allowed, $configured)));
                }
                $response = $httpRequest->post($engineUrl, $fields);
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
