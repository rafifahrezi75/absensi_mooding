<?php

namespace App\Services;

use App\Models\AttendanceEvent;
use App\Models\Employee;
use App\Models\FaceEmbedding;
use App\Models\ShiftSnapshot;
use App\Models\SyncLog;
use App\Models\SystemSetting;
use Carbon\Carbon;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class MoodingIntegrationService
{
    public function resolveNextType(Employee $employee, Carbon $recordedAt): array
    {
        $path = (string) config('mooding.next_type_path');
        if ($path === '') {
            throw new RuntimeException('MOODING_NEXT_TYPE_PATH belum dikonfigurasi sesuai kontrak Mooding');
        }

        $payload = [
            'company_id' => $employee->company_id,
            'external_karyawan_id' => $employee->external_karyawan_id,
            'recorded_at' => $recordedAt->toIso8601String(),
        ];
        $method = (string) config('mooding.next_type_method', 'POST');
        $response = $method === 'GET'
            ? $this->request('GET', $path, null, $payload)
            : $this->request('POST', $path, $payload);

        $response->throw();
        $attendanceType = $response->json('attendance_type')
            ?? $response->json('data.attendance_type')
            ?? $response->json('next_type')
            ?? $response->json('data.next_type');
        $workDate = $response->json('work_date')
            ?? $response->json('data.work_date')
            ?? $recordedAt->format('Y-m-d');

        if (! in_array($attendanceType, $this->attendanceTypes(), true)) {
            throw new RuntimeException('Respons next-type Mooding tidak memuat attendance_type yang valid');
        }

        return [$attendanceType, $workDate];
    }

    public function pushEvents(iterable $events): array
    {
        $events = collect($events)->values();
        $results = [];

        foreach ($events->chunk(20) as $chunk) {
            $payload = ['events' => $chunk->map(fn(AttendanceEvent $event): array => $this->eventPayload($event))->all()];

            try {
                $response = $this->request('POST', (string) config('mooding.events_path'), $payload);
                $response->throw();
                $responseResults = collect($response->json('results', []))->keyBy('idempotency_key');

                foreach ($chunk as $event) {
                    $result = $responseResults->get($event->idempotency_key);
                    if (! is_array($result)) {
                        $this->markFailed($event, 'Mooding tidak mengembalikan hasil untuk event ini');
                        $results[$event->id] = false;
                        continue;
                    }

                    $status = (string) ($result['status'] ?? 'failed');
                    if (in_array($status, ['synced', 'success', 'accepted', 'duplicate_ignored', 'already_exists'], true)) {
                        $event->update([
                            'sync_status' => $status === 'duplicate_ignored' || $status === 'already_exists' ? 'duplicate_ignored' : 'synced',
                            'external_absensi_id' => $result['absensi_id'] ?? $result['attendance_id'] ?? $event->external_absensi_id,
                            'main_app_status_label' => $result['status_label'] ?? $event->main_app_status_label,
                            'sync_attempts' => $event->sync_attempts + 1,
                            'last_sync_error' => null,
                            'synced_at' => now(),
                        ]);
                        $results[$event->id] = true;
                        continue;
                    }

                    $this->markFailed($event, $result['message'] ?? $result['status_label'] ?? $status);
                    $results[$event->id] = false;
                }
            } catch (\Throwable $exception) {
                foreach ($chunk as $event) {
                    $this->markFailed($event, $exception->getMessage(), true);
                    $results[$event->id] = false;
                }
            }
        }

        return $results;
    }

    public function syncMaster(?array $companyIds = null): array
    {
        $companyIds ??= config('mooding.company_ids', []);
        if ($companyIds === []) {
            throw new RuntimeException('MOODING_COMPANY_IDS belum dikonfigurasi');
        }

        $summary = ['companies' => 0, 'employees' => 0, 'shifts' => 0, 'failed' => 0];
        foreach ($companyIds as $companyId) {
            try {
                $knownSourceVersion = SystemSetting::get('mooding_source_version_' . $companyId);
                $query = ['company_id' => $companyId];
                if ($knownSourceVersion) {
                    $query['source_version'] = $knownSourceVersion;
                }
                $path = str_replace('{company}', (string) $companyId, (string) config('mooding.master_sync_path'));
                $response = $this->request('GET', $path, null, $query);
                if ($response->status() === 304 || $response->json('unchanged') === true) {
                    $summary['companies']++;
                    continue;
                }
                $response->throw();
                $data = $response->json('data', $response->json());
                $employees = collect($data['employees'] ?? $data['karyawans'] ?? []);
                $shifts = collect($data['shifts'] ?? []);
                $sourceVersion = (string) ($data['source_version'] ?? $response->json('source_version', ''));

                DB::transaction(function () use ($companyId, $employees, $shifts): void {
                    $activeExternalIds = [];
                    foreach ($employees as $item) {
                        $externalId = $item['external_karyawan_id'] ?? $item['employee_id'] ?? null;
                        if ($externalId === null) {
                            continue;
                        }
                        $activeExternalIds[] = $externalId;
                        $employee = Employee::updateOrCreate(
                            ['company_id' => $companyId, 'external_karyawan_id' => $externalId],
                            [
                                'id_absensi' => $item['id_absensi'] ?? null,
                                'id_karyawan' => $item['id_karyawan'] ?? (string) $externalId,
                                'nomor_induk' => $item['nomor_induk'] ?? null,
                                'nama_karyawan' => $item['nama_karyawan'] ?? $item['name'] ?? (string) $externalId,
                                'jabatan' => $item['jabatan'] ?? null,
                                'entitasshelter_id' => $item['entitasshelter_id'] ?? null,
                                'cabang_id' => $item['cabang_id'] ?? null,
                                'shift_id' => $item['shift_id'] ?? null,
                                'status' => $item['status'] ?? 'aktif',
                                'biometric_consent_at' => $item['biometric_consent_at'] ?? null,
                                'synced_at' => now(),
                            ]
                        );
                        $this->replaceEmbeddings($employee, $item['embeddings'] ?? []);
                    }

                    Employee::where('company_id', $companyId)
                        ->when($activeExternalIds !== [], fn($query) => $query->whereNotIn('external_karyawan_id', $activeExternalIds))
                        ->update(['status' => 'nonaktif', 'synced_at' => now()]);

                    foreach ($shifts as $shift) {
                        $externalShiftId = $shift['external_shift_id'] ?? $shift['id'] ?? null;
                        if ($externalShiftId === null) {
                            continue;
                        }
                        ShiftSnapshot::updateOrCreate(
                            ['company_id' => $companyId, 'external_shift_id' => $externalShiftId],
                            [
                                'shift_name' => $shift['shift_name'] ?? $shift['name'] ?? 'Shift ' . $externalShiftId,
                                'start_time' => $shift['start_time'],
                                'end_time' => $shift['end_time'],
                                'break_start_time' => $shift['break_start_time'] ?? null,
                                'break_end_time' => $shift['break_end_time'] ?? null,
                                'is_overnight' => $shift['is_overnight'] ?? false,
                                'synced_at' => now(),
                            ]
                        );
                    }
                });

                if ($sourceVersion !== '') {
                    SystemSetting::set('mooding_source_version_' . $companyId, $sourceVersion);
                }
                $summary['companies']++;
                $summary['employees'] += $employees->count();
                $summary['shifts'] += $shifts->count();
                SyncLog::create([
                    'sync_type' => 'pull_master',
                    'company_id' => $companyId,
                    'total_records' => $employees->count() + $shifts->count(),
                    'success_count' => $employees->count() + $shifts->count(),
                    'failed_count' => 0,
                ]);
            } catch (\Throwable $exception) {
                $summary['failed']++;
                SyncLog::create([
                    'sync_type' => 'pull_master',
                    'company_id' => $companyId,
                    'total_records' => 0,
                    'success_count' => 0,
                    'failed_count' => 1,
                    'error_summary' => $exception->getMessage(),
                ]);
            }
        }

        if ($summary['companies'] > 0) {
            $this->syncFaceEngineGallery();
        }

        return $summary;
    }

    public function syncFaceEngineGallery(): array
    {
        $employees = Employee::query()
            ->with(['faceEmbeddings' => fn($query) => $query->where('is_active', true)])
            ->where('status', 'aktif')
            ->whereHas('faceEmbeddings', fn($query) => $query->where('is_active', true))
            ->get();
        $payloadEmployees = $employees->map(function (Employee $employee): array {
            return [
                'employee_id' => $employee->id,
                'external_karyawan_id' => $employee->external_karyawan_id,
                'company_id' => $employee->company_id,
                'entitasshelter_id' => $employee->entitasshelter_id,
                'cabang_id' => $employee->cabang_id,
                'proyek_id' => $employee->proyek_id,
                'id_karyawan' => $employee->id_karyawan,
                'id_absensi' => $employee->id_absensi,
                'nama_karyawan' => $employee->nama_karyawan,
                'embeddings' => $employee->faceEmbeddings->map(fn(FaceEmbedding $embedding): array => [
                    'vector' => json_decode($embedding->embedding_vector, true),
                    'model_name' => $embedding->model_name,
                    'model_version' => $embedding->model_version,
                    'pose_label' => $embedding->pose_label,
                    'quality_score' => $embedding->quality_score ?? 100,
                ])->all(),
            ];
        })->all();
        $sourceVersions = collect(config('mooding.company_ids', []))
            ->map(fn($companyId) => SystemSetting::get('mooding_source_version_' . $companyId))
            ->filter()
            ->sort()
            ->implode('|');
        $sourceVersion = 'mooding_' . hash('sha256', $sourceVersions !== '' ? $sourceVersions : json_encode($payloadEmployees));
        $engineUrl = rtrim((string) config('biometric.engine_url'), '/');
        $response = Http::withHeaders([
            'X-Biometric-Secret' => (string) config('biometric.shared_secret'),
        ])->connectTimeout(5)->timeout(60)->post($engineUrl . '/api/v1/cache/sync', [
            'replace_all' => true,
            'source_version' => $sourceVersion,
            'employees' => $payloadEmployees,
        ]);
        $response->throw();

        return $response->json();
    }

    private function request(string $method, string $path, ?array $payload = null, array $query = []): Response
    {
        $baseUrl = rtrim((string) config('mooding.base_url'), '/');
        $key = (string) config('mooding.integration_key');
        $secret = (string) config('mooding.integration_secret');
        if ($baseUrl === '' || $key === '' || $secret === '') {
            throw new RuntimeException('Konfigurasi koneksi Mooding belum lengkap');
        }

        $path = '/' . ltrim($path, '/');
        $method = strtoupper($method);
        $timestamp = (string) time();
        $rawBody = $payload === null ? '' : json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $signature = hash_hmac('sha256', $method . "\n" . $path . "\n" . $timestamp . "\n" . $rawBody, $secret);
        $request = Http::withHeaders([
            'X-Integration-Key' => $key,
            'X-Timestamp' => $timestamp,
            'X-Signature' => $signature,
            'Accept' => 'application/json',
        ])->connectTimeout((int) config('mooding.connect_timeout'))->timeout((int) config('mooding.timeout'));

        if ($payload !== null) {
            $request = $request->withBody($rawBody, 'application/json');
        }

        return $request->send($method, $baseUrl . $path, ['query' => $query]);
    }

    private function eventPayload(AttendanceEvent $event): array
    {
        $snapshotBase64 = null;
        $snapshotMime = null;
        if ($event->proof_photo_path && Storage::disk('public')->exists($event->proof_photo_path)) {
            $bytes = Storage::disk('public')->get($event->proof_photo_path);
            $snapshotBase64 = base64_encode($bytes);
            if (strlen($snapshotBase64) > (int) config('mooding.snapshot_max_length')) {
                throw new RuntimeException('Foto bukti absensi melebihi batas payload Mooding');
            }
            $snapshotMime = Storage::disk('public')->mimeType($event->proof_photo_path) ?: 'image/jpeg';
        }

        return [
            'idempotency_key' => $event->idempotency_key,
            'company_id' => $event->company_id,
            'external_karyawan_id' => $event->employee->external_karyawan_id,
            'attendance_type' => $event->attendance_type,
            'recorded_at' => $event->recorded_at->toIso8601String(),
            'device_name' => $event->device?->device_name,
            'confidence_score' => $this->toPercent($event->confidence_score),
            'liveness_score' => $event->liveness_passed ? 100 : 0,
            'auth_method' => $event->auth_method,
            'liveness_passed' => $event->liveness_passed,
            'decision' => $event->auth_method === 'face_liveness' ? 'VERIFIED' : null,
            'is_time_suspect' => $event->is_time_suspect,
            'location_name' => $event->location?->location_name,
            'snapshot_base64' => $snapshotBase64,
            'snapshot_mime' => $snapshotMime,
        ];
    }

    private function replaceEmbeddings(Employee $employee, array $embeddings): void
    {
        $employee->faceEmbeddings()->update(['is_active' => false]);
        foreach ($embeddings as $index => $embedding) {
            $vector = $embedding['vector'] ?? $embedding['embedding_vector'] ?? $embedding;
            $modelName = strtolower((string) ($embedding['model_name'] ?? config('biometric.model.name')));
            $expectedDimension = $modelName === 'sface' ? 128 : 512;
            if (! is_array($vector) || count($vector) !== $expectedDimension) {
                continue;
            }
            FaceEmbedding::create([
                'employee_id' => $employee->id,
                'batch_id' => $embedding['batch_id'] ?? null,
                'embedding_vector' => json_encode($vector, JSON_THROW_ON_ERROR),
                'model_name' => $modelName,
                'model_version' => $embedding['model_version'] ?? config('biometric.model.version'),
                'pose_label' => $embedding['pose_label'] ?? 'front',
                'quality_score' => $embedding['quality_score'] ?? 100,
                'is_active' => $embedding['is_active'] ?? true,
            ]);
        }
    }

    private function markFailed(AttendanceEvent $event, string $message, bool $pending = false): void
    {
        $event->update([
            'sync_status' => $pending ? 'pending' : 'failed',
            'sync_attempts' => $event->sync_attempts + 1,
            'last_sync_error' => mb_substr($message, 0, 2000),
            'synced_at' => null,
        ]);
    }

    private function toPercent(?float $score): ?float
    {
        if ($score === null) {
            return null;
        }

        return $score <= 1 ? round($score * 100, 2) : round(min($score, 100), 2);
    }

    private function attendanceTypes(): array
    {
        return ['clock_in', 'clock_out', 'break_start', 'break_end', 'overtime_start', 'overtime_end'];
    }
}
