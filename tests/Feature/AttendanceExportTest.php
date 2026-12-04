<?php

namespace Tests\Feature;

use App\Models\AttendanceEvent;
use App\Models\Employee;
use App\Models\HrdUser;
use App\Models\KioskLocation;
use App\Models\ShiftSnapshot;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;
use ZipArchive;

class AttendanceExportTest extends TestCase
{
    use RefreshDatabase;

    public function test_export_requires_hrd_authentication(): void
    {
        $response = $this->getJson('/api/hrd/logs-export?date_from=2026-12-01&date_to=2026-12-04');

        $response->assertUnauthorized();
    }

    public function test_export_rejects_a_period_longer_than_sixty_three_days(): void
    {
        $user = $this->createHrdUser();

        $response = $this->withSession(['hrd_user_id' => $user->id])
            ->getJson('/api/hrd/logs-export?date_from=2026-09-01&date_to=2026-12-04');

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('date_to');
    }

    public function test_location_hrd_cannot_export_another_location(): void
    {
        $companyId = random_int(700000, 799999);
        $ownLocation = $this->createLocation($companyId, 'Lokasi Sendiri');
        $otherLocation = $this->createLocation($companyId, 'Lokasi Lain');
        $user = $this->createHrdUser($companyId, 'hrd_location', $ownLocation->id);

        $response = $this->withSession(['hrd_user_id' => $user->id])
            ->getJson("/api/hrd/logs-export?date_from=2026-12-01&date_to=2026-12-04&location_id={$otherLocation->id}");

        $response->assertNotFound();
    }

    public function test_export_groups_daily_events_and_preserves_the_worksheet_template(): void
    {
        $companyId = random_int(800000, 899999);
        $location = $this->createLocation($companyId, 'HUB SURABAYA');
        $user = $this->createHrdUser($companyId);
        $employee = Employee::create([
            'company_id' => $companyId,
            'external_karyawan_id' => random_int(800000, 899999),
            'id_absensi' => 'SCM-TEST',
            'id_karyawan' => 'SCM-TEST',
            'nomor_induk' => 'SCM0001',
            'nama_karyawan' => 'Karyawan Uji',
            'jabatan' => 'SECURITY',
            'status' => 'aktif',
        ]);
        ShiftSnapshot::create([
            'company_id' => $companyId,
            'external_shift_id' => 91,
            'shift_name' => 'Shift Pagi',
            'start_time' => '08:00:00',
            'end_time' => '16:00:00',
            'break_start_time' => '12:00:00',
            'break_end_time' => '13:00:00',
            'is_overnight' => false,
        ]);
        $this->createEvent($employee, $location, $companyId, 'clock_in', '2026-12-03 07:55:00');
        $this->createEvent($employee, $location, $companyId, 'break_start', '2026-12-03 12:00:00');
        $this->createEvent($employee, $location, $companyId, 'break_end', '2026-12-03 12:30:00');
        $this->createEvent($employee, $location, $companyId, 'clock_out', '2026-12-03 16:05:00');

        $response = $this->withSession(['hrd_user_id' => $user->id])
            ->get('/api/hrd/logs-export?date_from=2026-12-01&date_to=2026-12-04');

        $response->assertOk()
            ->assertDownload('Absensi_2026-12-01_2026-12-04.xlsx');
        $cells = $this->readWorksheetCells($response);
        $this->assertSame('#', $cells['A1']);
        $this->assertSame('Date', $cells['B1']);
        $this->assertSame('SCM0001', $cells['C3']);
        $this->assertSame('Karyawan Uji', $cells['D3']);
        $this->assertSame('SECURITY', $cells['E3']);
        $this->assertSame('HUB SURABAYA', $cells['F3']);
        $this->assertSame('Shift Pagi', $cells['G3']);
        $this->assertSame('07:40:00', $cells['M3']);
        $this->assertSame('PRS', $cells['O3']);
    }

    private function createHrdUser(?int $companyId = null, string $role = 'hrd_company', ?int $locationId = null): HrdUser
    {
        return HrdUser::create([
            'company_id' => $companyId ?? random_int(900000, 999999),
            'name' => 'HRD Export Test',
            'email' => 'export-'.uniqid().'@example.test',
            'password_hash' => bcrypt('password'),
            'kiosk_pin_hash' => bcrypt('123456'),
            'role' => $role,
            'kiosk_location_id' => $locationId,
            'is_active' => true,
        ]);
    }

    private function createLocation(int $companyId, string $name): KioskLocation
    {
        return KioskLocation::create([
            'company_id' => $companyId,
            'location_type' => 'proyek',
            'location_name' => $name,
            'is_active' => true,
        ]);
    }

    private function createEvent(Employee $employee, KioskLocation $location, int $companyId, string $type, string $recordedAt): AttendanceEvent
    {
        return AttendanceEvent::create([
            'idempotency_key' => (string) str()->uuid(),
            'employee_id' => $employee->id,
            'kiosk_location_id' => $location->id,
            'company_id' => $companyId,
            'shift_id' => 91,
            'work_date' => '2026-12-03',
            'attendance_type' => $type,
            'auth_method' => 'face_liveness',
            'recorded_at' => $recordedAt,
            'sync_status' => 'synced',
        ]);
    }

    private function readWorksheetCells(TestResponse $response): array
    {
        $archive = new ZipArchive;
        $archive->open($response->baseResponse->getFile()->getPathname());
        $sharedStringsXml = $archive->getFromName('xl/sharedStrings.xml');
        $sheetXml = $archive->getFromName('xl/worksheets/sheet1.xml');
        $archive->close();

        $sharedStrings = $this->sharedStrings($sharedStringsXml ?: '');
        $document = new DOMDocument;
        $document->loadXML($sheetXml ?: '');
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('x', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
        $cells = [];

        foreach ($xpath->query('//x:c') as $cell) {
            $reference = $cell->attributes?->getNamedItem('r')?->nodeValue;
            $type = $cell->attributes?->getNamedItem('t')?->nodeValue;
            $value = $xpath->evaluate('string(x:v)', $cell);
            if ($type === 'inlineStr') {
                $value = $xpath->evaluate('string(x:is/x:t)', $cell);
            } elseif ($type === 's') {
                $value = $sharedStrings[(int) $value] ?? '';
            }
            if ($reference !== null) {
                $cells[$reference] = $value;
            }
        }

        return $cells;
    }

    private function sharedStrings(string $xml): array
    {
        if ($xml === '') {
            return [];
        }
        $document = new DOMDocument;
        $document->loadXML($xml);
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('x', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');

        return collect($xpath->query('//x:si'))->map(fn ($node): string => $xpath->evaluate('string(.)', $node))->all();
    }
}
