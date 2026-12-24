<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AttendanceButtonConfig;
use App\Models\AttendanceEvent;
use App\Models\Employee;
use App\Models\FaceVerificationAttempt;
use App\Models\HrdUser;
use App\Models\KioskDevice;
use App\Models\KioskLocation;
use App\Models\ShiftSnapshot;
use App\Models\SystemSetting;
use App\Services\MoodingIntegrationService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class KioskController extends Controller
{
    public function __construct(private readonly MoodingIntegrationService $moodingIntegration)
    {
    }

    public function config(Request $request): JsonResponse
    {
        $device = $this->resolveKioskDevice($request);
        $device?->update(['last_seen_at' => now()]);

        $location = $device ? $device->location : KioskLocation::first();

        $buttonConfigs = AttendanceButtonConfig::where(function ($query) use ($location) {
            $query->whereNull('kiosk_location_id');
            if ($location) {
                $query->orWhere('kiosk_location_id', $location->id);
            }
        })
            ->where('is_enabled', true)
            ->orderBy('sort_order', 'asc')
            ->get();

        $allLocations = KioskLocation::where('is_active', true)->get();
        $allDevices = KioskDevice::where('is_active', true)->get();

        return response()->json([
            'server_time' => Carbon::now()->toIso8601String(),
            'allowed_company_ids' => $this->allowedCompanyIds($device),
            'device' => $device?->makeHidden('device_token'),
            'location' => $location,
            'all_locations' => $allLocations,
            'all_devices' => $allDevices->makeHidden('device_token'),
            'buttons' => $buttonConfigs,
            'settings' => [
                'similarity_threshold' => (float) SystemSetting::get('similarity_threshold', (string) config('biometric.match_threshold', 0.65)),
                'ambiguity_margin' => (float) SystemSetting::get('ambiguity_margin', (string) config('biometric.margin_threshold', 0.08)),
                'capture_frame_count' => (int) config('biometric.capture_frame_count', 5),
                'min_consistent_frames' => (int) config('biometric.min_consistent_frames', 4),
                'allowed_challenges' => config('biometric.liveness.allowed_challenges', ['HEAD_TURN']),
                'challenge_timeout_seconds' => (int) config('biometric.liveness.challenge_timeout_seconds', 8),
                'passive_anti_spoof_enabled' => (bool) config('biometric.liveness.passive_anti_spoof_enabled', true),
                'active_liveness_enabled' => (bool) config('biometric.liveness.active_liveness_enabled', true),
                'max_failed_scans' => (int) SystemSetting::get('max_failed_scans', '3'),
                'auto_lock_seconds' => (int) SystemSetting::get('auto_lock_seconds', '120'),
            ],
        ]);
    }

    public function verifyHrdPin(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'pin' => 'required|string',
        ]);

        $hrdUsers = HrdUser::where('is_active', true)->get();

        foreach ($hrdUsers as $user) {
            if (Hash::check($validated['pin'], $user->kiosk_pin_hash)) {
                $request->session()->regenerate();
                $token = bin2hex(random_bytes(32));
                $request->session()->put([
                    'hrd_user_id' => $user->id,
                    'hrd_token' => $token,
                ]);
                Cache::put("hrd_token:{$token}", $user->id, now()->addHours(8));

                return response()->json([
                    'success' => true,
                    'token' => $token,
                    'user' => [
                        'id' => $user->id,
                        'name' => $user->name,
                        'email' => $user->email,
                        'role' => $user->role,
                        'company_id' => $user->company_id,
                    ],
                ]);
            }
        }

        return response()->json([
            'success' => false,
            'message' => 'PIN HRD tidak valid',
        ], 401);
    }

    public function employeesCache(Request $request): JsonResponse
    {
        $device = $this->resolveKioskDevice($request);
        $companyIds = $this->allowedCompanyIds($device);

        $employees = Employee::query()
            ->select([
                'id',
                'external_karyawan_id',
                'id_karyawan',
                'id_absensi',
                'nama_karyawan',
                'jabatan',
                'company_id',
                'cabang_id',
                'proyek_id',
                'shift_id',
            ])
            ->withCount(['faceEmbeddings as biometric_template_count' => function ($query) {
                $query->where('is_active', true)
                    ->where('model_name', config('biometric.model.name', 'buffalo_s'));
            }])
            ->where('status', 'aktif')
            ->whereIn('company_id', $companyIds)
            ->orderBy('id')
            ->get();

        $formatted = $employees->map(function ($emp) {
            return [
                'id' => $emp->id,
                'external_karyawan_id' => $emp->external_karyawan_id,
                'id_karyawan' => $emp->id_karyawan,
                'id_absensi' => $emp->id_absensi,
                'nama_karyawan' => $emp->nama_karyawan,
                'jabatan' => $emp->jabatan,
                'company_id' => $emp->company_id,
                'cabang_id' => $emp->cabang_id,
                'proyek_id' => $emp->proyek_id,
                'gudang_id' => $emp->gudang_id ?? null,
                'shift_id' => $emp->shift_id,
                'has_biometric' => $emp->biometric_template_count > 0,
                'biometric_template_count' => $emp->biometric_template_count,
            ];
        });

        return response()->json([
            'server_time' => Carbon::now()->toIso8601String(),
            'employees' => $formatted,
        ]);
    }

    public function recordTap(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'idempotency_key' => 'required|string',
            'employee_id' => 'required|integer|exists:employees,id',
            'kiosk_device_id' => 'nullable|integer',
            'kiosk_location_id' => 'nullable|integer',
            'work_date' => 'required|date_format:Y-m-d',
            'attendance_type' => 'nullable|in:clock_in,clock_out,break_start,break_end,overtime_start,overtime_end',
            'auth_method' => 'required|in:face_liveness',
            'recorded_at' => 'required|string',
            'is_time_suspect' => 'nullable|boolean',
            'is_cross_location' => 'nullable|boolean',
            'confidence_score' => 'nullable|numeric',
            'liveness_passed' => 'required_if:auth_method,face_liveness|boolean',
            'proof_photo_base64' => 'nullable|string',
            'proof_photo_left_base64' => 'nullable|string',
            'proof_photo_right_base64' => 'nullable|string',
            'session_id' => 'nullable|string',
            'decision' => 'required_if:auth_method,face_liveness|nullable|in:VERIFIED,RETRY,UNKNOWN,AMBIGUOUS,SPOOF_REJECTED,QUALITY_REJECTED',
            'reject_reason' => 'nullable|string',
            'top1_employee_id' => 'nullable|integer',
            'top1_score' => 'nullable|numeric',
            'top2_employee_id' => 'nullable|integer',
            'top2_score' => 'nullable|numeric',
            'score_margin' => 'nullable|numeric',
            'quality_score' => 'nullable|numeric',
            'brightness_score' => 'nullable|numeric',
            'blur_score' => 'nullable|numeric',
            'pose_yaw' => 'nullable|numeric',
            'pose_pitch' => 'nullable|numeric',
            'pose_roll' => 'nullable|numeric',
            'passive_spoof_score' => 'nullable|numeric',
            'active_liveness_type' => 'nullable|string',
            'captured_frames' => 'nullable|integer',
            'consistent_frames' => 'nullable|integer',
            'attestation_token' => 'nullable|string',
            'attestation_timestamp' => 'nullable|integer',
        ]);

        if ($validated['auth_method'] === 'face_liveness') {
            $decision = $validated['decision'] ?? null;
            if ($decision !== 'VERIFIED') {
                $failedDecision = $decision ?? 'UNKNOWN';
                FaceVerificationAttempt::create([
                    'session_id' => $validated['session_id'] ?? Str::uuid()->toString(),
                    'employee_id' => $validated['employee_id'],
                    'top1_employee_id' => $validated['top1_employee_id'] ?? null,
                    'top1_score' => $validated['top1_score'] ?? null,
                    'top2_employee_id' => $validated['top2_employee_id'] ?? null,
                    'top2_score' => $validated['top2_score'] ?? null,
                    'score_margin' => $validated['score_margin'] ?? null,
                    'quality_score' => $validated['quality_score'] ?? null,
                    'brightness_score' => $validated['brightness_score'] ?? null,
                    'blur_score' => $validated['blur_score'] ?? null,
                    'pose_yaw' => $validated['pose_yaw'] ?? null,
                    'pose_pitch' => $validated['pose_pitch'] ?? null,
                    'pose_roll' => $validated['pose_roll'] ?? null,
                    'passive_spoof_score' => $validated['passive_spoof_score'] ?? null,
                    'active_liveness_type' => $validated['active_liveness_type'] ?? null,
                    'active_liveness_passed' => (bool) ($validated['liveness_passed'] ?? false),
                    'captured_frames' => (int) ($validated['captured_frames'] ?? 1),
                    'consistent_frames' => (int) ($validated['consistent_frames'] ?? 1),
                    'result' => $failedDecision,
                    'reject_reason' => $validated['reject_reason'] ?? 'NOT_VERIFIED',
                    'model_name' => config('biometric.model.name', 'buffalo_s'),
                    'model_version' => config('biometric.model.version', 'arcface_r50_v1'),
                    'kiosk_device_id' => $validated['kiosk_device_id'] ?? null,
                    'kiosk_location_id' => $validated['kiosk_location_id'] ?? null,
                ]);

                return response()->json([
                    'status' => strtolower($failedDecision),
                    'decision' => $failedDecision,
                    'reject_reason' => $validated['reject_reason'] ?? 'NOT_VERIFIED',
                    'message' => 'Verifikasi biometrik belum memenuhi kriteria valid',
                ], 422);
            }

            if (($validated['top1_employee_id'] ?? null) !== $validated['employee_id']) {
                return response()->json([
                    'status' => 'identity_mismatch',
                    'decision' => 'RETRY',
                    'reject_reason' => 'TOP1_EMPLOYEE_MISMATCH',
                    'message' => 'Identitas hasil verifikasi tidak sesuai dengan data absensi',
                ], 422);
            }

            if (! ($validated['liveness_passed'] ?? false)) {
                return response()->json([
                    'status' => 'liveness_failed',
                    'decision' => 'RETRY',
                    'reject_reason' => 'ACTIVE_LIVENESS_REQUIRED',
                    'message' => 'Bukti liveness wajib lolos sebelum absensi dicatat',
                ], 422);
            }

            if (empty($validated['attestation_token']) || empty($validated['attestation_timestamp'])) {
                return response()->json([
                    'status' => 'invalid_attestation',
                    'decision' => 'RETRY',
                    'reject_reason' => 'ATTESTATION_REQUIRED',
                    'message' => 'Bukti otentikasi biometrik wajib disertakan',
                ], 422);
            }

            $sharedSecret = config('biometric.shared_secret', 'mooding_biometric_secure_secret_2026');
            $token = $validated['attestation_token'];
            $ts = (int) $validated['attestation_timestamp'];
            $now = time();

            if (abs($now - $ts) > 60) {
                return response()->json([
                    'status' => 'expired_attestation',
                    'decision' => 'RETRY',
                    'reject_reason' => 'ATTESTATION_EXPIRED',
                    'message' => 'Sesi verifikasi biometrik kedaluwarsa, silakan scan ulang',
                ], 422);
            }

            $expectedToken = hash_hmac('sha256', "{$validated['employee_id']}:{$ts}:VERIFIED", $sharedSecret);
            if (! hash_equals($expectedToken, $token)) {
                return response()->json([
                    'status' => 'invalid_attestation',
                    'decision' => 'RETRY',
                    'reject_reason' => 'ATTESTATION_SIGNATURE_INVALID',
                    'message' => 'Bukti otentikasi biometrik tidak sah',
                ], 422);
            }

            if (Cache::has("used_attestation_token:{$token}")) {
                return response()->json([
                    'status' => 'invalid_attestation',
                    'decision' => 'RETRY',
                    'reject_reason' => 'ATTESTATION_TOKEN_REPLAYED',
                    'message' => 'Token otentikasi biometrik sudah pernah digunakan',
                ], 422);
            }
            Cache::put("used_attestation_token:{$token}", true, 120);

            FaceVerificationAttempt::create([
                'session_id' => $validated['session_id'] ?? Str::uuid()->toString(),
                'employee_id' => $validated['employee_id'],
                'top1_employee_id' => $validated['top1_employee_id'] ?? $validated['employee_id'],
                'top1_score' => $validated['top1_score'] ?? $validated['confidence_score'] ?? null,
                'top2_employee_id' => $validated['top2_employee_id'] ?? null,
                'top2_score' => $validated['top2_score'] ?? null,
                'score_margin' => $validated['score_margin'] ?? null,
                'quality_score' => $validated['quality_score'] ?? null,
                'brightness_score' => $validated['brightness_score'] ?? null,
                'blur_score' => $validated['blur_score'] ?? null,
                'pose_yaw' => $validated['pose_yaw'] ?? null,
                'pose_pitch' => $validated['pose_pitch'] ?? null,
                'pose_roll' => $validated['pose_roll'] ?? null,
                'passive_spoof_score' => $validated['passive_spoof_score'] ?? null,
                'active_liveness_type' => $validated['active_liveness_type'] ?? null,
                'active_liveness_passed' => (bool) ($validated['liveness_passed'] ?? true),
                'captured_frames' => (int) ($validated['captured_frames'] ?? 1),
                'consistent_frames' => (int) ($validated['consistent_frames'] ?? 1),
                'result' => 'VERIFIED',
                'reject_reason' => null,
                'model_name' => config('biometric.model.name', 'buffalo_s'),
                'model_version' => config('biometric.model.version', 'arcface_r50_v1'),
                'kiosk_device_id' => $validated['kiosk_device_id'] ?? null,
                'kiosk_location_id' => $validated['kiosk_location_id'] ?? null,
            ]);
        }

        $employee = Employee::whereIn('company_id', $this->allowedCompanyIds($this->resolveKioskDevice($request)))
            ->where('status', 'aktif')->findOrFail($validated['employee_id']);

        $existingKey = AttendanceEvent::where('idempotency_key', $validated['idempotency_key'])->first();
        if ($existingKey) {
            return response()->json([
                'status' => in_array($existingKey->sync_status, ['synced', 'duplicate_ignored'], true) ? 'duplicate_ignored' : $existingKey->sync_status,
                'message' => in_array($existingKey->sync_status, ['synced', 'duplicate_ignored'], true) ? 'Event sudah tercatat sebelumnya' : 'Event sebelumnya belum dikonfirmasi Mooding.',
                'event' => $existingKey,
                'status_label' => $existingKey->main_app_status_label,
            ]);
        }

        $recordedTime = Carbon::parse($validated['recorded_at'])->setTimezone(config('app.timezone'));
        try {
            [$attendanceType, $workDate] = $this->moodingIntegration->resolveNextType($employee, $recordedTime);
        } catch (\DomainException $exception) {
            return response()->json([
                'status' => 'attendance_not_due',
                'message' => $exception->getMessage(),
            ], 422);
        } catch (\Illuminate\Http\Client\RequestException $exception) {
            report($exception);
            $status = $exception->response->status();
            $message = match ($status) {
                401, 403 => 'Autentikasi integrasi Mooding gagal. Hubungi administrator.',
                404 => 'Endpoint jenis absensi Mooding tidak ditemukan.',
                422 => 'Mooding menolak data karyawan atau waktu absensi.',
                429 => 'Mooding menerima terlalu banyak permintaan. Tunggu sebentar.',
                default => 'Mooding gagal memproses jenis absensi (HTTP '.$status.').',
            };
            return response()->json(['status' => 'next_type_unavailable', 'message' => $message], 503);
        } catch (\Throwable $exception) {
            report($exception);
            return response()->json([
                'status' => 'next_type_unavailable',
                'message' => 'Koneksi atau respons jenis absensi Mooding bermasalah. Hubungi administrator.',
            ], 503);
        }
        $validated['attendance_type'] = $attendanceType;
        $shift = ShiftSnapshot::where('company_id', $employee->company_id)
            ->where('external_shift_id', $employee->shift_id)
            ->first();

        if ($validated['attendance_type'] === 'clock_in') {
            $alreadyClockedIn = AttendanceEvent::where('employee_id', $employee->id)
                ->where('work_date', $workDate)
                ->where('attendance_type', 'clock_in')
                ->first();

            if ($alreadyClockedIn && !in_array($alreadyClockedIn->sync_status, ['synced', 'duplicate_ignored'], true)) {
                return response()->json(['status' => 'attendance_pending', 'message' => 'Absensi masuk sebelumnya belum dikonfirmasi Mooding. Hubungi administrator.'], 409);
            }
            if ($alreadyClockedIn) {
                $alreadyTime = Carbon::parse($alreadyClockedIn->recorded_at)->setTimezone(config('app.timezone'));

                return response()->json([
                    'status' => 'already_clocked_in',
                    'message' => 'Sudah tercatat Masuk pukul '.$alreadyTime->format('H:i').' WIB',
                    'recorded_time' => $alreadyTime->format('H:i:s').' WIB',
                    'employee' => [
                        'nama_karyawan' => $employee->nama_karyawan,
                        'id_karyawan' => $employee->id_karyawan,
                    ],
                ]);
            }
        }

        $statusLabel = 'Tercatat '.$recordedTime->format('H:i').' WIB';

        if ($validated['attendance_type'] === 'clock_in') {
            if ($shift && $shift->start_time) {
                $shiftStart = Carbon::parse($workDate.' '.$shift->start_time);
                if ($recordedTime->greaterThan($shiftStart)) {
                    $diffSeconds = $shiftStart->diffInSeconds($recordedTime);
                    $lateStr = AttendanceEvent::formatLateDuration($diffSeconds);
                    $statusLabel = 'Masuk Berhasil — Terlambat '.$lateStr;
                } else {
                    $statusLabel = 'Masuk Berhasil — Tepat Waktu';
                }
            } else {
                $statusLabel = 'Masuk Berhasil';
            }
        } elseif ($validated['attendance_type'] === 'clock_out') {
            $statusLabel = 'Pulang Berhasil';
        } elseif ($validated['attendance_type'] === 'break_start') {
            $statusLabel = 'Istirahat Mulai Tercatat';
        } elseif ($validated['attendance_type'] === 'break_end') {
            $statusLabel = 'Istirahat Selesai Tercatat';
        } elseif ($validated['attendance_type'] === 'overtime_start') {
            $statusLabel = 'Lembur Mulai Tercatat';
        } elseif ($validated['attendance_type'] === 'overtime_end') {
            $statusLabel = 'Lembur Selesai Tercatat';
        }

        $slugKey = Str::slug($validated['idempotency_key']);
        $photoPath = $this->storeBase64ProofImage($validated['proof_photo_base64'] ?? null, 'proof_'.$slugKey);
        $photoLeftPath = $this->storeBase64ProofImage($validated['proof_photo_left_base64'] ?? null, 'proof_'.$slugKey.'_left');
        $photoRightPath = $this->storeBase64ProofImage($validated['proof_photo_right_base64'] ?? null, 'proof_'.$slugKey.'_right');

        $event = AttendanceEvent::create([
            'idempotency_key' => $validated['idempotency_key'],
            'employee_id' => $employee->id,
            'kiosk_device_id' => $validated['kiosk_device_id'] ?? null,
            'kiosk_location_id' => $validated['kiosk_location_id'] ?? null,
            'device_mode' => 'kiosk',
            'company_id' => $employee->company_id,
            'entitasshelter_id' => $employee->entitasshelter_id,
            'proyek_id' => $employee->proyek_id,
            'shift_id' => $employee->shift_id,
            'work_date' => $workDate,
            'attendance_type' => $validated['attendance_type'],
            'auth_method' => $validated['auth_method'],
            'recorded_at' => $recordedTime,
            'proof_photo_path' => $photoPath,
            'proof_photo_left_path' => $photoLeftPath,
            'proof_photo_right_path' => $photoRightPath,
            'is_time_suspect' => $validated['is_time_suspect'] ?? false,
            'is_cross_location' => $validated['is_cross_location'] ?? false,
            'confidence_score' => $validated['confidence_score'] ?? null,
            'liveness_passed' => $validated['liveness_passed'] ?? true,
            'sync_status' => 'pending',
            'main_app_status_label' => $statusLabel,
            'synced_at' => null,
            'sync_attempts' => 0,
        ]);

        $syncSucceeded = $this->moodingIntegration->pushEvents([$event])[$event->id] ?? false;
        $event->refresh();

        return response()->json([
            'status' => $event->sync_status,
            'message' => $syncSucceeded ? ($event->main_app_status_label ?? $statusLabel) : ($event->sync_status === 'failed' ? 'Mooding menolak absensi. Hubungi administrator.' : 'Absensi tersimpan dan menunggu sinkronisasi ke Mooding'),
            'status_label' => $syncSucceeded ? $statusLabel : 'Menunggu konfirmasi Mooding',
            'recorded_time' => $recordedTime->format('H:i:s').' WIB',
            'proof_photo_url' => $photoPath ? '/storage/'.$photoPath : null,
            'employee' => [
                'id' => $employee->id,
                'id_karyawan' => $employee->id_karyawan,
                'nama_karyawan' => $employee->nama_karyawan,
                'jabatan' => $employee->jabatan,
            ],
            'event' => $event,
        ]);
    }

    public function recordFallbackTap(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'idempotency_key' => 'required|uuid',
            'id_karyawan' => 'required|string',
            'pin' => 'required|string|regex:/^\d{6,8}$/',
            'kiosk_device_id' => 'nullable|integer',
            'kiosk_location_id' => 'nullable|integer',
            'work_date' => 'required|date_format:Y-m-d',
            'attendance_type' => 'nullable|in:clock_in,clock_out,break_start,break_end,overtime_start,overtime_end',
            'recorded_at' => 'required|string',
            'proof_photo_base64' => 'nullable|string',
        ]);

        $matches = Employee::whereIn('company_id', $this->allowedCompanyIds($this->resolveKioskDevice($request)))
            ->where('id_karyawan', $validated['id_karyawan'])->limit(2)->get();
        $employee = $matches->count() === 1 ? $matches->first() : null;
        if (! $employee) {
            return response()->json([
                'success' => false,
                'message' => 'ID Karyawan tidak ditemukan',
            ], 404);
        }

        if (strtolower($employee->status) !== 'aktif') {
            return response()->json([
                'success' => false,
                'message' => 'Status karyawan tidak aktif',
            ], 403);
        }

        $existing=AttendanceEvent::where('idempotency_key',$validated['idempotency_key'])->first();
        if($existing)return response()->json(['success'=>false,'message'=>'Permintaan PIN ini sudah diproses.'],409);
        try{
            $pinProof=$this->moodingIntegration->verifyPin($employee,$validated['pin'],$validated['idempotency_key']);
        }catch(\DomainException $e){
            return response()->json(['success'=>false,'message'=>$e->getMessage()],422);
        }catch(\Throwable){
            return response()->json(['success'=>false,'message'=>'Verifikasi PIN Mooding tidak tersedia.'],503);
        }
        unset($validated['pin']);
        $recordedTime=Carbon::now(config('app.timezone'));
        try {
            [$attendanceType, $workDate] = $this->moodingIntegration->resolveNextType($employee, $recordedTime);
        } catch (\DomainException $exception) {
            return response()->json([
                'status' => 'attendance_not_due',
                'message' => $exception->getMessage(),
            ], 422);
        } catch (\Illuminate\Http\Client\RequestException $exception) {
            report($exception);
            $status = $exception->response->status();
            $message = match ($status) {
                401, 403 => 'Autentikasi integrasi Mooding gagal. Hubungi administrator.',
                404 => 'Endpoint jenis absensi Mooding tidak ditemukan.',
                422 => 'Mooding menolak data karyawan atau waktu absensi.',
                429 => 'Mooding menerima terlalu banyak permintaan. Tunggu sebentar.',
                default => 'Mooding gagal memproses jenis absensi (HTTP '.$status.').',
            };
            return response()->json(['status' => 'next_type_unavailable', 'message' => $message], 503);
        } catch (\Throwable $exception) {
            report($exception);
            return response()->json([
                'status' => 'next_type_unavailable',
                'message' => 'Koneksi atau respons jenis absensi Mooding bermasalah. Hubungi administrator.',
            ], 503);
        }
        $validated['attendance_type'] = $attendanceType;
        $statusLabel = 'Jalur Darurat (PIN) — '.ucfirst(str_replace('_', ' ', $validated['attendance_type'])).' '.$recordedTime->format('H:i').' WIB';

        if ($validated['attendance_type'] === 'clock_in') {
            $shift = ShiftSnapshot::where('company_id', $employee->company_id)
                ->where('external_shift_id', $employee->shift_id)
                ->first();

            if ($shift && $shift->start_time) {
                $shiftStart = Carbon::parse($workDate.' '.$shift->start_time);
                if ($recordedTime->greaterThan($shiftStart)) {
                    $diffSeconds = $shiftStart->diffInSeconds($recordedTime);
                    $lateStr = AttendanceEvent::formatLateDuration($diffSeconds);
                    $statusLabel = 'Jalur Darurat (PIN) — Masuk Berhasil — Terlambat '.$lateStr;
                } else {
                    $statusLabel = 'Jalur Darurat (PIN) — Masuk Berhasil — Tepat Waktu';
                }
            } else {
                $statusLabel = 'Jalur Darurat (PIN) — Masuk Berhasil';
            }
        }

        $fileName=$this->storeBase64ProofImage($validated['proof_photo_base64']??null,'proof_'.Str::slug($validated['idempotency_key']));
        $event = AttendanceEvent::create([
            'idempotency_key' => $validated['idempotency_key'],
            'employee_id' => $employee->id,
            'kiosk_device_id' => $validated['kiosk_device_id'] ?? null,
            'kiosk_location_id' => $validated['kiosk_location_id'] ?? null,
            'device_mode' => 'kiosk',
            'company_id' => $employee->company_id,
            'entitasshelter_id' => $employee->entitasshelter_id,
            'proyek_id' => $employee->proyek_id,
            'shift_id' => $employee->shift_id,
            'work_date' => $workDate,
            'attendance_type' => $validated['attendance_type'],
            'auth_method' => 'fallback_pin',
            'pin_proof'=>$pinProof,
            'liveness_passed'=>false,
            'recorded_at' => $recordedTime,
            'proof_photo_path' => $fileName,
            'sync_status' => 'pending',
            'main_app_status_label' => $statusLabel,
            'synced_at' => null,
            'sync_attempts' => 0,
        ]);

        $syncSucceeded = $this->moodingIntegration->pushEvents([$event])[$event->id] ?? false;
        $event->refresh();

        return response()->json([
            'success' => $syncSucceeded,
            'status' => $event->sync_status,
            'message' => $syncSucceeded ? 'Absensi darurat berhasil dicatat' : 'Absensi darurat tersimpan dan menunggu sinkronisasi',
            'status_label' => $syncSucceeded ? $statusLabel : 'Menunggu konfirmasi Mooding',
            'recorded_time' => $recordedTime->format('H:i:s').' WIB',
            'employee' => [
                'id' => $employee->id,
                'id_karyawan' => $employee->id_karyawan,
                'nama_karyawan' => $employee->nama_karyawan,
                'jabatan' => $employee->jabatan,
            ],
            'event' => $event,
        ]);
    }

    private function storeBase64ProofImage(?string $base64Data, string $baseName): ?string
    {
        if (empty($base64Data)) {
            return null;
        }

        $photoData = $base64Data;
        if (preg_match('/^data:image\/(\w+);base64,/', $photoData, $type)) {
            $photoData = substr($photoData, strpos($photoData, ',') + 1);
            $type = strtolower($type[1]);
            if (! in_array($type, ['jpg', 'jpeg', 'png', 'webp'], true)) {
                $type = 'jpg';
            }
        } else {
            $type = 'jpg';
        }

        $decoded = base64_decode($photoData);
        if ($decoded === false) {
            return null;
        }

        $fileName = 'proofs/'.$baseName.'.'.$type;
        Storage::disk('public')->put($fileName, $decoded);

        return $fileName;
    }

    private function resolveKioskDevice(Request $request): ?KioskDevice
    {
        $deviceToken = $request->header('X-Kiosk-Device-Token') ?? $request->query('device_token');

        if ($deviceToken) {
            $device = KioskDevice::with('location')
                ->where('device_token', $deviceToken)
                ->where('is_active', true)
                ->first();

            if ($device) {
                return $device;
            }
        }

        return KioskDevice::with('location')->where('is_active', true)->first();
    }

    private function allowedCompanyIds(?KioskDevice $device): array
    {
        $configured = collect(config('mooding.company_ids', []))->map(fn ($id) => (int) $id)->filter(fn ($id) => $id > 0)->unique()->values();
        if (! $device) return $configured->all();
        $assigned = collect($device->allowed_company_ids ?? [])->push($device->location?->company_id)->map(fn ($id) => (int) $id)->filter(fn ($id) => $id > 0);
        return $assigned->isEmpty() ? $configured->all() : $configured->intersect($assigned)->values()->all();
    }

    public function masterStatus(Request $request): JsonResponse
    {
        abort_if($this->allowedCompanyIds($this->resolveKioskDevice($request))===[],422,'Company kiosk belum dikonfigurasi.');
        return response()->json(['version'=>SystemSetting::get('mooding_applied_version')])->header('Cache-Control','no-store');
    }
    public function syncMaster(Request $request): JsonResponse
    {
        if ($this->allowedCompanyIds($this->resolveKioskDevice($request)) === []) {
            return response()->json(['message' => 'Company kiosk belum dikonfigurasi.'], 422);
        }
        try {
            $summary = Cache::lock('kiosk-master-refresh', 600)->block(5, function () {
                return $this->moodingIntegration->syncMaster();
            });
            if ($summary['failed'] > 0) {
                return response()->json(['message' => 'Sinkronisasi master Mooding belum lengkap. Periksa log integrasi.'], 503);
            }
            return response()->json(['synced' => true, 'summary' => $summary,'version'=>SystemSetting::get('mooding_applied_version')]);
        } catch (\Throwable $exception) {
            report($exception);
            return response()->json(['message' => 'Sinkronisasi Mooding atau Face Engine belum berhasil. Kiosk akan mencoba lagi.'], 503);
        }
    }
}
