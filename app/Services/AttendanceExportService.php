<?php

namespace App\Services;

use App\Models\AttendanceEvent;
use App\Models\HrdUser;
use App\Models\ShiftSnapshot;
use Carbon\CarbonImmutable;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use RuntimeException;
use ZipArchive;

class AttendanceExportService
{
    private const SPREADSHEET_NAMESPACE = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    public function export(CarbonImmutable $dateFrom, CarbonImmutable $dateTo, HrdUser $user, ?int $locationId = null): string
    {
        $templatePath = resource_path('templates/attendance-export-template.xlsx');
        if (! is_file($templatePath)) {
            throw new RuntimeException('Template ekspor absensi tidak ditemukan.');
        }

        $events = $this->eventsQuery($dateFrom, $dateTo, $user, $locationId)->get();
        $rows = $this->buildRows($events, $this->loadShifts($events));
        $xlsxPath = $this->temporaryXlsxPath();

        if (! copy($templatePath, $xlsxPath)) {
            throw new RuntimeException('Gagal menyalin template ekspor absensi.');
        }

        $archive = new ZipArchive;
        if ($archive->open($xlsxPath) !== true) {
            throw new RuntimeException('Gagal membuka template ekspor absensi.');
        }

        $sheetXml = $archive->getFromName('xl/worksheets/sheet1.xml');
        if ($sheetXml === false) {
            $archive->close();
            throw new RuntimeException('Data sheet Worksheet tidak ditemukan pada template.');
        }

        $archive->addFromString('xl/worksheets/sheet1.xml', $this->populateSheet($sheetXml, $rows));
        $archive->close();

        return $xlsxPath;
    }

    private function eventsQuery(CarbonImmutable $dateFrom, CarbonImmutable $dateTo, HrdUser $user, ?int $locationId): Builder
    {
        return AttendanceEvent::query()
            ->select([
                'id', 'employee_id', 'kiosk_location_id', 'company_id', 'shift_id',
                'work_date', 'attendance_type', 'recorded_at', 'sync_status',
                'main_app_status_label', 'is_time_suspect', 'is_cross_location',
            ])
            ->with([
                'employee:id,id_karyawan,nomor_induk,nama_karyawan,jabatan',
                'location:id,company_id,location_name,kota',
            ])
            ->whereBetween('work_date', [$dateFrom->toDateString(), $dateTo->toDateString()])
            ->when($user->role !== 'super_admin' && $user->company_id, fn (Builder $query) => $query->where('company_id', $user->company_id))
            ->when($locationId, fn (Builder $query) => $query->where('kiosk_location_id', $locationId))
            ->orderByDesc('work_date')
            ->orderBy('employee_id')
            ->orderBy('recorded_at');
    }

    private function loadShifts(Collection $events): Collection
    {
        $shiftIds = $events->pluck('shift_id')->filter()->unique()->values();
        $companyIds = $events->pluck('company_id')->filter()->unique()->values();

        if ($shiftIds->isEmpty() || $companyIds->isEmpty()) {
            return collect();
        }

        return ShiftSnapshot::query()
            ->whereIn('company_id', $companyIds)
            ->whereIn('external_shift_id', $shiftIds)
            ->get()
            ->keyBy(fn (ShiftSnapshot $shift): string => "{$shift->company_id}:{$shift->external_shift_id}");
    }

    private function buildRows(Collection $events, Collection $shifts): Collection
    {
        return $events
            ->groupBy(fn (AttendanceEvent $event): string => implode(':', [
                $event->work_date->toDateString(), $event->employee_id, $event->kiosk_location_id ?? 'none',
            ]))
            ->map(function (Collection $dailyEvents) use ($shifts): array {
                /** @var AttendanceEvent $first */
                $first = $dailyEvents->first();
                $shift = $shifts->get("{$first->company_id}:{$first->shift_id}");
                $clockIn = $this->eventTime($dailyEvents, 'clock_in', true);
                $clockOut = $this->eventTime($dailyEvents, 'clock_out', false);
                $breakStart = $this->eventTime($dailyEvents, 'break_start', true);
                $breakEnd = $this->eventTime($dailyEvents, 'break_end', false);
                $overtimeStart = $this->eventTime($dailyEvents, 'overtime_start', true);
                $overtimeEnd = $this->eventTime($dailyEvents, 'overtime_end', false);
                $actualSeconds = $this->durationSeconds($clockIn, $clockOut) - $this->durationSeconds($breakStart, $breakEnd);

                return [
                    'work_date' => CarbonImmutable::parse($first->work_date),
                    'employee_number' => $first->employee?->nomor_induk ?: $first->employee?->id_karyawan,
                    'employee_name' => $first->employee?->nama_karyawan,
                    'position' => $first->employee?->jabatan,
                    'branch_name' => $first->location?->location_name,
                    'shift_name' => $shift?->shift_name ?? 'Non Shift',
                    'shift_time' => $shift ? $this->timeRange($shift->start_time, $shift->end_time) : null,
                    'clock_in' => $clockIn,
                    'clock_out' => $clockOut,
                    'time_in_delta' => $this->timeDelta($first, $shift?->start_time, $clockIn, true),
                    'time_out_delta' => $this->timeDelta($first, $shift?->end_time, $clockOut, false),
                    'actual_work_time' => $this->formatDuration(max(0, $actualSeconds)),
                    'status' => $clockIn || $clockOut ? 'PRS' : null,
                    'break_start' => $breakStart,
                    'break_end' => $breakEnd,
                    'day_type' => CarbonImmutable::parse($first->work_date)->isWeekend() ? 'Weekend' : 'Workday',
                    'overtime' => $this->formatDuration($this->durationSeconds($overtimeStart, $overtimeEnd)),
                    'other_status' => $dailyEvents->pluck('sync_status')->contains(fn (string $status): bool => $status !== 'synced')
                        ? $dailyEvents->pluck('sync_status')->unique()->implode(', ')
                        : null,
                    'remark' => $this->remark($dailyEvents),
                    'reference' => $dailyEvents->pluck('id')->implode(','),
                ];
            })
            ->sortBy([
                fn (array $left, array $right): int => $right['work_date'] <=> $left['work_date'],
                fn (array $left, array $right): int => strcmp((string) $left['employee_number'], (string) $right['employee_number']),
            ])
            ->values();
    }

    private function populateSheet(string $sheetXml, Collection $rows): string
    {
        $document = new DOMDocument;
        $document->preserveWhiteSpace = false;
        $document->formatOutput = false;
        $document->loadXML($sheetXml);
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('x', self::SPREADSHEET_NAMESPACE);
        $sheetData = $xpath->query('//x:sheetData')->item(0);
        $templateRow = $xpath->query('//x:sheetData/x:row[@r="3"]')->item(0);

        if (! $sheetData instanceof DOMElement || ! $templateRow instanceof DOMElement) {
            throw new RuntimeException('Baris template data tidak ditemukan.');
        }

        foreach ($xpath->query('//x:sheetData/x:row[number(@r) >= 3]') as $existingRow) {
            $sheetData->removeChild($existingRow);
        }

        $outputRows = $rows->isEmpty() ? collect([[]]) : $rows->values();
        foreach ($outputRows as $index => $data) {
            $rowNumber = $index + 3;
            /** @var DOMElement $row */
            $row = $templateRow->cloneNode(true);
            $row->setAttribute('r', (string) $rowNumber);
            $this->writeXmlRow($document, $xpath, $row, $rowNumber, $data, $index + 1);
            $sheetData->appendChild($row);
        }

        $lastRow = max(3, $outputRows->count() + 2);
        $dimension = $xpath->query('//x:dimension')->item(0);
        if ($dimension instanceof DOMElement) {
            $dimension->setAttribute('ref', "A1:AD{$lastRow}");
        }
        $autoFilter = $xpath->query('//x:autoFilter')->item(0);
        if ($autoFilter instanceof DOMElement) {
            $autoFilter->setAttribute('ref', "A2:AD{$lastRow}");
        }

        return $document->saveXML() ?: throw new RuntimeException('Gagal menyusun data worksheet.');
    }

    private function writeXmlRow(DOMDocument $document, DOMXPath $xpath, DOMElement $row, int $rowNumber, array $data, int $number): void
    {
        $values = $data === [] ? [] : [
            'A' => $number.'.', 'B' => $data['work_date']->format('Y-m-d 00:00:00'), 'C' => $data['employee_number'],
            'D' => $data['employee_name'], 'E' => $data['position'], 'F' => $data['branch_name'],
            'G' => $data['shift_name'], 'H' => $data['shift_time'], 'I' => $data['clock_in']?->format('Y-m-d H:i:s'),
            'J' => $data['clock_out']?->format('Y-m-d H:i:s'), 'K' => $data['time_in_delta'], 'L' => $data['time_out_delta'],
            'M' => $data['actual_work_time'], 'O' => $data['status'], 'Q' => $data['break_start']?->format('Y-m-d H:i:s'),
            'R' => $data['break_end']?->format('Y-m-d H:i:s'), 'S' => $data['day_type'], 'T' => $data['actual_work_time'],
            'U' => $data['overtime'], 'Z' => $data['other_status'], 'AA' => $data['remark'],
            'AC' => $data['reference'], 'AD' => $data['work_date']->format('Y-m-d'),
        ];

        $styles = [];
        foreach ($xpath->query('.//x:c', $row) as $existingCell) {
            if ($existingCell instanceof DOMElement && $existingCell->hasAttribute('s')) {
                $styles[preg_replace('/\d+/', '', $existingCell->getAttribute('r'))] = $existingCell->getAttribute('s');
            }
        }
        while ($row->firstChild) {
            $row->removeChild($row->firstChild);
        }

        foreach ($values as $column => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            $cell = $document->createElementNS(self::SPREADSHEET_NAMESPACE, 'c');
            $cell->setAttribute('r', $column.$rowNumber);
            if (isset($styles[$column])) {
                $cell->setAttribute('s', $styles[$column]);
            }
            $row->appendChild($cell);

            if (is_int($value) || is_float($value)) {
                $cell->appendChild($document->createElementNS(self::SPREADSHEET_NAMESPACE, 'v', (string) $value));

                continue;
            }

            $cell->setAttribute('t', 'inlineStr');
            $inlineString = $document->createElementNS(self::SPREADSHEET_NAMESPACE, 'is');
            $text = $document->createElementNS(self::SPREADSHEET_NAMESPACE, 't');
            $text->appendChild($document->createTextNode((string) $value));
            $inlineString->appendChild($text);
            $cell->appendChild($inlineString);
        }
    }

    private function temporaryXlsxPath(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'attendance-export-');
        if ($path === false) {
            throw new RuntimeException('Gagal membuat file ekspor sementara.');
        }
        $xlsxPath = $path.'.xlsx';
        rename($path, $xlsxPath);

        return $xlsxPath;
    }

    private function eventTime(Collection $events, string $type, bool $first): ?CarbonImmutable
    {
        $matching = $events->where('attendance_type', $type)->sortBy('recorded_at');
        $event = $first ? $matching->first() : $matching->last();

        return $event?->recorded_at ? CarbonImmutable::parse($event->recorded_at) : null;
    }

    private function durationSeconds(?CarbonImmutable $start, ?CarbonImmutable $end): int
    {
        return $start && $end && $end->greaterThanOrEqualTo($start) ? (int) $start->diffInSeconds($end) : 0;
    }

    private function formatDuration(int $seconds): ?string
    {
        return $seconds > 0 ? sprintf('%02d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60) : null;
    }

    private function timeRange(string $start, string $end): string
    {
        return substr($start, 0, 8).' - '.substr($end, 0, 8);
    }

    private function timeDelta(AttendanceEvent $event, ?string $scheduledTime, ?CarbonImmutable $actual, bool $arrival): ?string
    {
        if ($scheduledTime === null || $actual === null) {
            return null;
        }
        $scheduled = CarbonImmutable::parse($event->work_date->toDateString().' '.$scheduledTime);
        $seconds = (int) $scheduled->diffInSeconds($actual, false);
        if ($arrival) {
            $seconds *= -1;
        }

        return ($seconds >= 0 ? '(+) ' : '(-) ').$this->formatDuration(abs($seconds));
    }

    private function remark(Collection $events): ?string
    {
        $remarks = $events
            ->filter(fn (AttendanceEvent $event): bool => $event->is_time_suspect || $event->is_cross_location || filled($event->main_app_status_label))
            ->map(fn (AttendanceEvent $event): string => collect([
                $event->is_time_suspect ? 'Waktu suspek' : null,
                $event->is_cross_location ? 'Lintas lokasi' : null,
                $event->main_app_status_label,
            ])->filter()->implode(' - '))
            ->unique()->implode('; ');

        return $remarks !== '' ? $remarks : null;
    }
}
