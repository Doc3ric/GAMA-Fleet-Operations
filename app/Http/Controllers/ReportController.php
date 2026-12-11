<?php

namespace App\Http\Controllers;

use App\Exports\LongIdlingExport;
use App\Exports\LongIdlingTemplateExport;
use App\Http\Requests\StoreReportRequest;
use App\Http\Requests\UpdateReportRequest;
use App\Models\LongIdlingRecord;
use App\Models\Report;
use App\Models\TelemetryEvent;
use App\Models\Vehicle;
use App\Services\LongIdlingImportService;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Maatwebsite\Excel\Facades\Excel;

class ReportController extends Controller
{
    public function index(Request $request): View
    {
        $query = Report::where('created_by', auth()->id())
            ->whereIn('report_type', ['long_idling', 'idling_parking', 'company_issued_vehicle'])
            ->withCount('longIdlingRecords')
            ->orderByDesc('updated_at')
            ->orderByDesc('id');

        if ($request->filled('search')) {
            $search = trim((string) $request->search);
            $deviceSearch = preg_replace('/[^A-Za-z0-9]/', '', $search) ?? '';
            $vehiclePattern = $deviceSearch === '' ? null : '%'.implode('%', str_split($deviceSearch)).'%';
            $query->where(fn ($searchQuery) => $searchQuery
                ->where('report_date', 'like', '%'.$search.'%')
                ->orWhere('end_date', 'like', '%'.$search.'%')
                ->orWhere('driver_focus_name', 'like', '%'.$search.'%')
                ->orWhereHas('longIdlingRecords', fn ($records) => $records
                    ->where('device_name', 'like', '%'.$search.'%')
                    ->when($vehiclePattern !== null, fn ($query) => $query->orWhere('device_name', 'like', $vehiclePattern))
                    ->orWhere('driver_name', 'like', '%'.$search.'%')));
        }
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        $reports = $query->paginate(15)->withQueryString();
        $reports->getCollection()
            ->filter(fn (Report $report): bool => $report->isIdlingParkingReport())
            ->load(['longIdlingRecords' => fn ($records) => $records->reorder()->select('report_id', 'device_name')->distinct()]);
        $vehicles = Vehicle::with('device')->orderBy('equipment_code')->get();

        return view('reports.index', compact('reports', 'vehicles'));
    }

    public function create(): View
    {
        $previousReport = Report::where('created_by', auth()->id())
            ->where('report_type', 'long_idling')
            ->orderByDesc('report_date')
            ->first();

        $vehicles = Vehicle::with('device')->orderBy('equipment_code')->get();

        return view('reports.create', compact('previousReport', 'vehicles'));
    }

    public function createFromTelemetry(TelemetryEvent $event): View
    {
        abort_unless(in_array($event->event_type, [TelemetryEvent::TYPE_IDLING, TelemetryEvent::TYPE_PARKING], true), 404);

        return view('reports.create-from-telemetry', ['initialEventId' => $event->id]);
    }

    public function createIncidentReport(): View
    {
        return view('reports.create-from-telemetry', ['initialEventId' => null]);
    }

    public function storeFromTelemetry(Request $request, TelemetryEvent $event): RedirectResponse
    {
        abort_unless(in_array($event->event_type, [TelemetryEvent::TYPE_IDLING, TelemetryEvent::TYPE_PARKING], true), 404);

        $details = $request->validate([
            'driver_name' => ['required', 'string', 'max:255'],
            'location_name' => ['nullable', 'string', 'max:500'],
            'observation' => ['required', 'string', 'min:10', 'max:1000'],
            'requested_action' => ['nullable', 'string', 'max:500'],
        ]);

        $event->load(['vehicle.device', 'device']);
        $device = $event->device ?? $event->vehicle?->device;
        $duration = max(0, $event->duration_seconds);
        $eventDate = $event->reportingStartTime()->toDateString();

        [$report, $created] = DB::transaction(function () use ($event, $device, $details, $duration, $eventDate): array {
            $report = Report::query()
                ->where('report_type', 'idling_parking')
                ->where('driver_focus_key', '')
                ->where('created_by', auth()->id())
                ->whereDate('report_date', $eventDate)
                ->first();

            if ($report === null) {
                $report = Report::create([
                    'report_type' => 'idling_parking',
                    'report_date' => $eventDate,
                    'end_date' => $eventDate,
                    'created_by' => auth()->id(),
                    'status' => 'draft',
                ]);
            }

            if ($report->isCompleted()) {
                throw ValidationException::withMessages([
                    'report' => 'This date’s incident report is completed. Reopen it for editing before adding another event.',
                ]);
            }

            $remarks = 'Observation: '.trim($details['observation']);
            if (! empty($details['requested_action'])) {
                $remarks .= "\nRequested action: ".trim($details['requested_action']);
            }
            $remarks .= "\nGPS source: ".str_replace('_', ' ', $event->source).'; quality: '.$event->data_quality.'.';
            if ($event->is_ongoing) {
                $remarks .= ' Event was ongoing when reported; duration reflects the last scan.';
            }

            $record = LongIdlingRecord::firstOrCreate(
                ['report_id' => $report->id, 'telemetry_event_id' => $event->id],
                [
                    'device_name' => $device?->device_name ?: ($event->vehicle?->equipment_code ?: $event->imei),
                    'driver_name' => trim($details['driver_name']),
                    'imei' => $event->imei,
                    'model' => $device?->model ?: ($event->vehicle?->model ?: 'Unspecified'),
                    'state' => $event->event_type === TelemetryEvent::TYPE_IDLING ? 'Idling' : 'Parking',
                    'event_date' => $eventDate,
                    'event_end_date' => $event->is_ongoing ? null : $event->reportingEndTime()?->toDateString(),
                    'start_time' => $event->reportingStartTime()->format('H:i:s'),
                    'end_time' => $event->is_ongoing ? null : $event->reportingEndTime()?->format('H:i:s'),
                    'stay_time' => sprintf('%02d:%02d:%02d', intdiv($duration, 3600), intdiv($duration % 3600, 60), $duration % 60),
                    'latitude' => $event->latitude,
                    'longitude' => $event->longitude,
                    'address' => trim((string) ($details['location_name'] ?? '')) ?: null,
                    'remarks' => $remarks,
                    'sort_order' => ($report->longIdlingRecords()->max('sort_order') ?? -1) + 1,
                ]
            );

            return [$report, $record->wasRecentlyCreated];
        });

        return redirect()->route('reports.show', $report)
            ->with('success', $created ? 'Incident added to your saved report. Review it, then download the PDF for your supervisor.' : 'This GPS event is already in the report.');
    }

    public function store(StoreReportRequest $request): RedirectResponse
    {
        $report = Report::create([
            'report_type' => 'long_idling',
            'report_date' => $request->report_date,
            'remarks' => $request->remarks,
            'status' => 'draft',
            'created_by' => auth()->id(),
        ]);

        if ($request->filled('vehicle_id')) {
            $vehicle = Vehicle::with('device')->find($request->vehicle_id);
            if ($vehicle) {
                $deviceName = $vehicle->device?->device_name ?: ($vehicle->equipment_code ?: $vehicle->plate_number);
                $imei = $vehicle->device?->imei ?: '';
                $model = $vehicle->device?->model ?: ($vehicle->model ?: '');
                $driverName = $vehicle->operator_driver ?: '';
                $location = $vehicle->location ?: '';

                LongIdlingRecord::create([
                    'report_id' => $report->id,
                    'device_name' => $deviceName,
                    'driver_name' => $driverName,
                    'imei' => $imei,
                    'model' => $model,
                    'state' => 'Idling',
                    'address' => $location,
                    'sort_order' => 0,
                ]);

                return redirect()->route('reports.show', $report)
                    ->with('success', "Report created focusing on vehicle {$vehicle->equipment_code}. Add idling times and details below.");
            }
        }

        if ($request->filled('duplicate_from')) {
            $source = Report::with('longIdlingRecords')->find($request->duplicate_from);
            if ($source && $source->created_by === auth()->id()) {
                foreach ($source->longIdlingRecords as $index => $record) {
                    LongIdlingRecord::create([
                        'report_id' => $report->id,
                        'device_name' => $record->device_name,
                        'imei' => $record->imei,
                        'model' => $record->model,
                        'sort_order' => $index,
                    ]);
                }
            }
        }

        return redirect()->route('reports.show', $report)
            ->with('success', 'Report created successfully. Add your Long Idling records below.');
    }

    public function show(Report $report): View
    {
        $this->authorizeReport($report);

        $report->load('longIdlingRecords.telemetryEvent');

        return view('reports.show', compact('report'));
    }

    public function edit(Report $report): View
    {
        $this->authorizeReport($report);

        return view('reports.edit', compact('report'));
    }

    public function update(UpdateReportRequest $request, Report $report): RedirectResponse
    {
        $this->authorizeReport($report);

        $report->update([
            'report_date' => $request->report_date,
            'remarks' => $request->remarks,
        ]);

        return redirect()->route('reports.show', $report)
            ->with('success', 'Report updated successfully.');
    }

    public function destroy(Report $report): RedirectResponse
    {
        $this->authorizeReport($report);

        $report->longIdlingRecords->each(function ($record) {
            $record->deleteAllImages();
        });

        $report->delete();

        return redirect()->route('reports.index')
            ->with('success', 'Report deleted successfully.');
    }

    public function markComplete(Report $report): RedirectResponse
    {
        $this->authorizeReport($report);

        $report->update(['status' => 'completed']);

        return redirect()->route('reports.show', $report)->with('success', 'Report marked as completed.');
    }

    public function markDraft(Report $report): RedirectResponse
    {
        $this->authorizeReport($report);

        $report->update(['status' => 'draft']);

        return back()->with('success', $report->isIdlingParkingReport() ? 'Report reopened for editing.' : 'Report reverted to draft.');
    }

    public function rangeView(Request $request): View
    {
        $userId = auth()->id();
        $reports = Report::where('created_by', $userId)
            ->where('report_type', 'long_idling')
            ->orderByDesc('report_date')
            ->get();

        $latestDate = $reports->first()?->report_date?->format('Y-m-d') ?? now()->toDateString();
        $earliestDate = $reports->count() > 1 ? $reports->slice(0, 3)->last()?->report_date?->format('Y-m-d') : $latestDate;

        $startDate = $request->query('start_date', $earliestDate);
        $endDate = $request->query('end_date', $latestDate);

        if ($startDate > $endDate) {
            [$startDate, $endDate] = [$endDate, $startDate];
        }

        $device = $request->query('device', 'all');
        $vehicles = Vehicle::with('device')->orderBy('equipment_code')->get();

        return view('reports.range', compact('startDate', 'endDate', 'reports', 'device', 'vehicles'));
    }

    public function generateRangePdf(Request $request)
    {
        return $this->generatePdf(null);
    }

    public function generatePdf(?Report $report = null)
    {
        if ($report) {
            $this->authorizeReport($report);
        }

        ini_set('memory_limit', '512M');
        set_time_limit(180);

        $userId = auth()->id();
        $sort = request()->input('sort');
        $search = trim((string) request()->input('search', ''));
        $device = trim((string) request()->input('device', ''));
        $idsInput = request()->input('ids');
        $startDate = request()->input('start_date');
        $endDate = request()->input('end_date');

        $ids = [];
        if (! empty($idsInput)) {
            if (is_string($idsInput)) {
                $ids = array_filter(array_map('intval', explode(',', $idsInput)));
            } elseif (is_array($idsInput)) {
                $ids = array_filter(array_map('intval', $idsInput));
            }
        }

        $filterLabel = null;
        $suffix = '';

        if (! empty($ids)) {
            $recordsQuery = LongIdlingRecord::whereIn('id', $ids)
                ->whereHas('report', fn ($q) => $q->where('created_by', $userId))
                ->with('report');

            $count = count($ids);
            $filterLabel = "Selected ({$count} ".Str::plural('record', $count).')';
            $suffix = "-Selected-{$count}";
        } elseif ($startDate && $endDate) {
            $start = min($startDate, $endDate);
            $end = max($startDate, $endDate);

            $recordsQuery = LongIdlingRecord::whereHas('report', function ($q) use ($userId, $start, $end) {
                $q->where('created_by', $userId)
                    ->where('report_type', 'long_idling')
                    ->whereDate('report_date', '>=', $start)
                    ->whereDate('report_date', '<=', $end);
            })->with('report');

            if ($device && $device !== 'all') {
                $variants = self::getDeviceNameVariants($device);
                if (count($variants) > 1) {
                    $recordsQuery->whereIn('device_name', $variants);
                } else {
                    $recordsQuery->where('device_name', $device);
                }
                $filterLabel = "Device: {$device}";
                $cleanDevice = preg_replace('/[^A-Za-z0-9\-]/', '', str_replace(' ', '-', $device));
                $suffix = "-{$cleanDevice}";
            }

            if ($search) {
                $q = $search;
                $recordsQuery->where(function ($query) use ($q) {
                    $query->where('device_name', 'like', "%{$q}%")
                        ->orWhere('imei', 'like', "%{$q}%")
                        ->orWhere('address', 'like', "%{$q}%")
                        ->orWhere('model', 'like', "%{$q}%")
                        ->orWhere('driver_name', 'like', "%{$q}%");
                });

                $filterLabel = $filterLabel ? "{$filterLabel}, Search: \"{$search}\"" : "Search: \"{$search}\"";
                if (empty($suffix)) {
                    $cleanSearch = preg_replace('/[^A-Za-z0-9\-]/', '', str_replace(' ', '-', $search));
                    $suffix = "-{$cleanSearch}";
                }
            }
        } elseif ($report) {
            $recordsQuery = $report->longIdlingRecords()->with('report');

            if ($device && $device !== 'all') {
                $variants = self::getDeviceNameVariants($device);
                if (count($variants) > 1) {
                    $recordsQuery->whereIn('device_name', $variants);
                } else {
                    $recordsQuery->where('device_name', $device);
                }
                $filterLabel = "Device: {$device}";
                $cleanDevice = preg_replace('/[^A-Za-z0-9\-]/', '', str_replace(' ', '-', $device));
                $suffix = "-{$cleanDevice}";
            }

            if ($search) {
                $q = $search;
                $recordsQuery->where(function ($query) use ($q) {
                    $query->where('device_name', 'like', "%{$q}%")
                        ->orWhere('imei', 'like', "%{$q}%")
                        ->orWhere('address', 'like', "%{$q}%")
                        ->orWhere('model', 'like', "%{$q}%")
                        ->orWhere('driver_name', 'like', "%{$q}%");
                });

                $filterLabel = $filterLabel ? "{$filterLabel}, Search: \"{$search}\"" : "Search: \"{$search}\"";
                if (empty($suffix)) {
                    $cleanSearch = preg_replace('/[^A-Za-z0-9\-]/', '', str_replace(' ', '-', $search));
                    $suffix = "-{$cleanSearch}";
                }
            }
        } else {
            abort(404, 'No report or date range specified.');
        }

        if ($sort === 'stay_time_desc') {
            $recordsQuery->orderByDesc('stay_time');
        } elseif ($sort === 'stay_time_asc') {
            $recordsQuery->orderBy('stay_time');
        } elseif ($sort === 'device_asc') {
            $recordsQuery->orderBy('device_name');
        } elseif ($sort === 'device_desc') {
            $recordsQuery->orderByDesc('device_name');
        } else {
            $recordsQuery->orderBy('sort_order')->orderBy('id');
        }

        $records = $recordsQuery->with('telemetryEvent')->get();

        $dates = $records->map(fn ($r) => $report?->isIdlingParkingReport() ? $r->reportingEventDate() : ($r->event_date ?? $r->report?->report_date))->filter()->unique()->sort();
        $isDateRangeRequested = ($startDate && $endDate && $startDate !== $endDate);
        $hasReportDateRange = $report?->end_date && ! $report->end_date->isSameDay($report->report_date);
        $isMultiDate = $dates->count() > 1 || $isDateRangeRequested || $hasReportDateRange;

        if ($hasReportDateRange && ! $isDateRangeRequested) {
            $firstDate = $report->report_date;
            $lastDate = $report->end_date;
            $dateRangeLabel = $firstDate->format('M j, Y').' – '.$lastDate->format('M j, Y');
            $dateRangeSubtitle = $firstDate->format('F j, Y').' — '.$lastDate->format('F j, Y');
            $fileDatePrefix = $firstDate->format('Y-m-d').'-to-'.$lastDate->format('Y-m-d');
        } elseif ($isDateRangeRequested) {
            $firstDate = Carbon::parse(min($startDate, $endDate));
            $lastDate = Carbon::parse(max($startDate, $endDate));
            $dateRangeLabel = $firstDate->format('M j, Y').' – '.$lastDate->format('M j, Y');
            $dateRangeSubtitle = $firstDate->format('F j, Y').' — '.$lastDate->format('F j, Y');
            $fileDatePrefix = $firstDate->format('Y-m-d').'-to-'.$lastDate->format('Y-m-d');
        } elseif ($dates->count() > 1) {
            $firstDate = $dates->first();
            $lastDate = $dates->last();
            $dateRangeLabel = $firstDate->format('M j, Y').' – '.$lastDate->format('M j, Y');
            $dateRangeSubtitle = $firstDate->format('F j, Y').' — '.$lastDate->format('F j, Y');
            $fileDatePrefix = $firstDate->format('Y-m-d').'-to-'.$lastDate->format('Y-m-d');
        } elseif ($dates->isNotEmpty()) {
            $singleDate = $dates->first();
            $dateRangeLabel = $singleDate->format('M j, Y');
            $dateRangeSubtitle = $singleDate->format('l, F j, Y');
            $fileDatePrefix = $singleDate->format('Y-m-d');
        } else {
            $fallback = $report?->report_date ?? now();
            $dateRangeLabel = $fallback->format('M j, Y');
            $dateRangeSubtitle = $fallback->format('l, F j, Y');
            $fileDatePrefix = $fallback->format('Y-m-d');
        }

        $reportModel = $report ?? new Report([
            'report_type' => 'long_idling',
            'report_date' => $dates->first() ?? now(),
            'status' => 'completed',
            'created_by' => $userId,
        ]);
        $reportModel->setRelation('longIdlingRecords', $records);

        $pdfView = $reportModel->isIdlingParkingReport()
            ? 'pdf.idling-parking-incident-report'
            : 'pdf.long-idling-report';

        $pdf = Pdf::loadView($pdfView, [
            'report' => $reportModel,
            'company' => config('foms.company_name'),
            'tagline' => config('foms.company_tagline'),
            'preparedBy' => config('foms.prepared_by'),
            'searchFilter' => $search,
            'filterLabel' => $filterLabel,
            'deviceFilter' => $device,
            'isMultiDate' => $isMultiDate,
            'dateRangeLabel' => $dateRangeLabel,
            'dateRangeSubtitle' => $dateRangeSubtitle,
        ])
            ->setPaper('a4', 'portrait')
            ->setOption('isRemoteEnabled', false)
            ->setOption('fontDir', storage_path('framework/cache'))
            ->setOption('fontCache', storage_path('framework/cache'))
            ->setOption('isHtml5ParserEnabled', true)
            ->setOption('isFontSubsettingEnabled', true);

        $driverSuffix = $reportModel->driver_focus_name ? '-Driver-'.Str::slug($reportModel->driver_focus_name) : '';
        $filename = match ($reportModel->report_type) {
            'company_issued_vehicle' => 'Company-Issued-Vehicle-Idling-Parking',
            'idling_parking' => 'Idling-Parking-Incident',
            default => 'Long-Idling',
        }.'-Report-'.$fileDatePrefix.$driverSuffix.$suffix.'.pdf';

        return $pdf->download($filename);
    }

    public function exportExcel(Report $report)
    {
        $this->authorizeReport($report);

        $sort = request()->query('sort');
        $fileDates = $report->report_date->format('Y-m-d');
        if ($report->end_date && ! $report->end_date->isSameDay($report->report_date)) {
            $fileDates .= '-to-'.$report->end_date->format('Y-m-d');
        }
        $driverSuffix = $report->driver_focus_name ? '-Driver-'.Str::slug($report->driver_focus_name) : '';
        $filename = match ($report->report_type) {
            'company_issued_vehicle' => 'Company-Issued-Vehicle-Idling-Parking',
            'idling_parking' => 'Idling-Parking-Incident',
            default => 'Long-Idling',
        }.'-Report-'.$fileDates.$driverSuffix.'.xlsx';

        return Excel::download(new LongIdlingExport($report, $sort), $filename);
    }

    public function downloadTemplate()
    {
        return Excel::download(new LongIdlingTemplateExport, 'Long-Idling-Import-Template.xlsx');
    }

    public function importData(Request $request, Report $report, LongIdlingImportService $importService): RedirectResponse
    {
        $this->authorizeReport($report);
        abort_unless($report->report_type === 'long_idling', 404);

        $request->validate([
            'file' => ['required', 'file', 'max:10240'],
            'mode' => ['nullable', 'string', 'in:append,replace'],
        ]);

        $file = $request->file('file');
        $ext = strtolower($file->getClientOriginalExtension());
        if (! in_array($ext, ['xlsx', 'xls', 'csv', 'txt'], true)) {
            return redirect()->route('reports.show', $report)
                ->with('error', 'Invalid file type. Please upload an Excel (.xlsx, .xls) or CSV (.csv) file.');
        }

        $mode = $request->input('mode', 'append');
        $result = $importService->import($report, $file, $mode);

        if ($result['success'] && $result['count'] > 0) {
            return redirect()->route('reports.show', $report)
                ->with('success', $result['message']);
        }

        return redirect()->route('reports.show', $report)
            ->with('error', $result['message']);
    }

    private function authorizeReport(Report $report): void
    {
        if ($report->created_by !== auth()->id()) {
            abort(403);
        }
    }

    public static function normalizeDeviceCode(?string $code): string
    {
        if (! $code) {
            return '';
        }

        $clean = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $code));

        return preg_replace('/(?<=[a-z])0+([0-9]+)/', '$1', $clean);
    }

    public static function getDeviceNameVariants(string $device): array
    {
        $norm = self::normalizeDeviceCode($device);
        if (empty($norm)) {
            return [$device];
        }

        $allNames = LongIdlingRecord::distinct()->pluck('device_name')->filter()->toArray();
        $matches = [];
        foreach ($allNames as $name) {
            if (self::normalizeDeviceCode($name) === $norm) {
                $matches[] = $name;
            }
        }

        if (empty($matches)) {
            $matches = [$device];
        }

        return array_values(array_unique($matches));
    }
}
