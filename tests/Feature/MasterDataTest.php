<?php

namespace Tests\Feature;

use App\Models\BusinessEntity;
use App\Models\Employee;
use App\Models\HrdUser;
use App\Models\ShiftSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MasterDataTest extends TestCase
{
    use RefreshDatabase;

    public function test_hrd_can_create_master_data_and_assign_it_to_an_employee(): void
    {
        $user = $this->createUser(101);
        $employee = $this->createEmployee(101);
        $shift = $this->withSession(['hrd_user_id' => $user->id])->postJson('/api/hrd/master-data/shifts', [
            'shift_name' => 'Shift Malam', 'start_time' => '20:00', 'end_time' => '05:00',
        ])->assertCreated();
        $entity = $this->withSession(['hrd_user_id' => $user->id])->postJson('/api/hrd/master-data/entities', [
            'code' => 'SBY', 'name' => 'Surabaya',
        ])->assertCreated();

        $this->withSession(['hrd_user_id' => $user->id])->putJson("/api/hrd/employees/{$employee->id}/assignment", [
            'shift_snapshot_id' => $shift->json('shift.id'), 'business_entity_id' => $entity->json('entity.id'),
        ])->assertOk();

        $this->assertDatabaseHas('employees', [
            'id' => $employee->id, 'shift_snapshot_id' => $shift->json('shift.id'),
            'business_entity_id' => $entity->json('entity.id'),
        ]);
        $this->assertTrue((bool) ShiftSnapshot::findOrFail($shift->json('shift.id'))->is_overnight);
    }

    public function test_hrd_cannot_assign_master_data_from_another_company(): void
    {
        $user = $this->createUser(201);
        $employee = $this->createEmployee(201);
        $foreignShift = ShiftSnapshot::create([
            'company_id' => 202, 'external_shift_id' => 1, 'shift_name' => 'Shift Asing',
            'start_time' => '08:00', 'end_time' => '17:00',
        ]);

        $this->withSession(['hrd_user_id' => $user->id])->putJson("/api/hrd/employees/{$employee->id}/assignment", [
            'shift_snapshot_id' => $foreignShift->id, 'business_entity_id' => null,
        ])->assertUnprocessable()->assertJsonValidationErrors('shift_snapshot_id');
    }

    public function test_used_master_data_cannot_be_deleted(): void
    {
        $user = $this->createUser(301);
        $employee = $this->createEmployee(301);
        $entity = BusinessEntity::create(['company_id' => 301, 'name' => 'Jakarta']);
        $employee->update(['business_entity_id' => $entity->id]);

        $this->withSession(['hrd_user_id' => $user->id])
            ->deleteJson("/api/hrd/master-data/entities/{$entity->id}")
            ->assertUnprocessable()->assertJsonPath('message', 'Entitas masih digunakan oleh karyawan.');
    }

    private function createUser(int $companyId): HrdUser
    {
        return HrdUser::create([
            'company_id' => $companyId, 'name' => 'HRD Test', 'email' => "hrd-{$companyId}@example.test",
            'password_hash' => bcrypt('password'), 'kiosk_pin_hash' => bcrypt('123456'),
            'role' => 'hrd_company', 'is_active' => true,
        ]);
    }

    private function createEmployee(int $companyId): Employee
    {
        return Employee::create([
            'company_id' => $companyId, 'external_karyawan_id' => $companyId,
            'id_karyawan' => "EMP-{$companyId}", 'nama_karyawan' => 'Karyawan Test', 'status' => 'aktif',
        ]);
    }
}
