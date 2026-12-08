<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BusinessEntity;
use App\Models\Employee;
use App\Models\HrdUser;
use App\Models\ShiftSnapshot;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class MasterDataController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $companyId = $this->user($request)->company_id;

        return response()->json([
            'shifts' => ShiftSnapshot::where('company_id', $companyId)->withCount('employees')->orderBy('shift_name')->get(),
            'entities' => BusinessEntity::where('company_id', $companyId)->withCount('employees')->orderBy('name')->get(),
        ]);
    }

    public function storeShift(Request $request): JsonResponse
    {
        $companyId = $this->user($request)->company_id;
        $data = $this->validateShift($request, $companyId);

        $shift = DB::transaction(function () use ($companyId, $data): ShiftSnapshot {
            $lastExternalId = ShiftSnapshot::where('company_id', $companyId)->lockForUpdate()->max('external_shift_id');

            return ShiftSnapshot::create($data + [
                'company_id' => $companyId,
                'external_shift_id' => ($lastExternalId ?? 0) + 1,
                'is_overnight' => $data['end_time'] <= $data['start_time'],
            ]);
        });

        return response()->json(['message' => 'Shift berhasil dibuat.', 'shift' => $shift], 201);
    }

    public function updateShift(Request $request, ShiftSnapshot $shiftSnapshot): JsonResponse
    {
        $companyId = $this->user($request)->company_id;
        $this->ensureCompany($shiftSnapshot, $companyId);
        $data = $this->validateShift($request, $companyId, $shiftSnapshot);
        $shiftSnapshot->update($data + ['is_overnight' => $data['end_time'] <= $data['start_time']]);

        return response()->json(['message' => 'Shift berhasil diperbarui.', 'shift' => $shiftSnapshot->fresh()]);
    }

    public function destroyShift(Request $request, ShiftSnapshot $shiftSnapshot): JsonResponse
    {
        $this->ensureCompany($shiftSnapshot, $this->user($request)->company_id);
        if ($shiftSnapshot->employees()->exists()) {
            return response()->json(['message' => 'Shift masih digunakan oleh karyawan.'], 422);
        }
        $shiftSnapshot->delete();

        return response()->json(['message' => 'Shift berhasil dihapus.']);
    }

    public function storeEntity(Request $request): JsonResponse
    {
        $companyId = $this->user($request)->company_id;
        $entity = BusinessEntity::create($this->validateEntity($request, $companyId) + ['company_id' => $companyId]);

        return response()->json(['message' => 'Entitas berhasil dibuat.', 'entity' => $entity], 201);
    }

    public function updateEntity(Request $request, BusinessEntity $businessEntity): JsonResponse
    {
        $companyId = $this->user($request)->company_id;
        $this->ensureCompany($businessEntity, $companyId);
        $businessEntity->update($this->validateEntity($request, $companyId, $businessEntity));

        return response()->json(['message' => 'Entitas berhasil diperbarui.', 'entity' => $businessEntity->fresh()]);
    }

    public function destroyEntity(Request $request, BusinessEntity $businessEntity): JsonResponse
    {
        $this->ensureCompany($businessEntity, $this->user($request)->company_id);
        if ($businessEntity->employees()->exists()) {
            return response()->json(['message' => 'Entitas masih digunakan oleh karyawan.'], 422);
        }
        $businessEntity->delete();

        return response()->json(['message' => 'Entitas berhasil dihapus.']);
    }

    public function assignEmployee(Request $request, Employee $employee): JsonResponse
    {
        $companyId = $this->user($request)->company_id;
        $this->ensureCompany($employee, $companyId);
        $data = $request->validate([
            'shift_snapshot_id' => ['nullable', Rule::exists('shift_snapshots', 'id')->where('company_id', $companyId)],
            'business_entity_id' => ['nullable', Rule::exists('business_entities', 'id')->where('company_id', $companyId)],
        ]);
        $shift = isset($data['shift_snapshot_id']) ? ShiftSnapshot::find($data['shift_snapshot_id']) : null;
        $entity = isset($data['business_entity_id']) ? BusinessEntity::find($data['business_entity_id']) : null;
        $employee->update([
            'shift_snapshot_id' => $shift?->id,
            'shift_id' => $shift?->external_shift_id,
            'business_entity_id' => $entity?->id,
            'entitasshelter_id' => $entity?->external_entity_id ?? $entity?->id,
        ]);

        return response()->json(['message' => 'Penugasan karyawan berhasil diperbarui.']);
    }

    private function validateShift(Request $request, int $companyId, ?ShiftSnapshot $shift = null): array
    {
        return $request->validate([
            'shift_name' => ['required', 'string', 'max:100', Rule::unique('shift_snapshots')->where('company_id', $companyId)->ignore($shift)],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i'],
            'break_start_time' => ['nullable', 'date_format:H:i'],
            'break_end_time' => ['nullable', 'date_format:H:i'],
        ]);
    }

    private function validateEntity(Request $request, int $companyId, ?BusinessEntity $entity = null): array
    {
        return $request->validate([
            'code' => ['nullable', 'string', 'max:50', Rule::unique('business_entities')->where('company_id', $companyId)->ignore($entity)],
            'name' => ['required', 'string', 'max:150', Rule::unique('business_entities')->where('company_id', $companyId)->ignore($entity)],
            'external_entity_id' => ['nullable', 'integer', Rule::unique('business_entities')->where('company_id', $companyId)->ignore($entity)],
            'is_active' => ['sometimes', 'boolean'],
        ]);
    }

    private function user(Request $request): HrdUser
    {
        return HrdUser::findOrFail($request->session()->get('hrd_user_id'));
    }

    private function ensureCompany(Model $model, ?int $companyId): void
    {
        abort_unless($companyId !== null && (int) $model->getAttribute('company_id') === $companyId, 404);
    }
}
