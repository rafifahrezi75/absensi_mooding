<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\HrdUser;
use App\Services\AttendanceExportService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class AttendanceExportController extends Controller
{
    public function __invoke(Request $request, AttendanceExportService $exporter): BinaryFileResponse
    {
        $validated = $request->validate([
            'date_from' => ['required', 'date'],
            'date_to' => ['required', 'date', 'after_or_equal:date_from'],
            'location_id' => ['nullable', 'integer', 'exists:kiosk_locations,id'],
        ]);

        $dateFrom = CarbonImmutable::parse($validated['date_from'])->startOfDay();
        $dateTo = CarbonImmutable::parse($validated['date_to'])->startOfDay();

        if ($dateFrom->diffInDays($dateTo) > 62) {
            throw ValidationException::withMessages([
                'date_to' => 'Rentang ekspor maksimal 63 hari.',
            ]);
        }

        $user = HrdUser::findOrFail($request->session()->get('hrd_user_id'));
        $locationId = isset($validated['location_id']) ? (int) $validated['location_id'] : null;

        if ($user->role === 'hrd_location') {
            if ($locationId !== null && $locationId !== $user->kiosk_location_id) {
                abort(404);
            }

            $locationId = $user->kiosk_location_id;
        }

        $path = $exporter->export($dateFrom, $dateTo, $user, $locationId);
        $filename = "Absensi_{$dateFrom->format('Y-m-d')}_{$dateTo->format('Y-m-d')}.xlsx";

        return response()->download($path, $filename)->deleteFileAfterSend(true);
    }
}
