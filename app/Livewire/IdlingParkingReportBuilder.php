<?php

declare(strict_types=1);

namespace App\Livewire;

use App\Models\Device;
use App\Models\LongIdlingRecord;
use App\Models\Report;
use App\Models\TelemetryEvent;
use App\Models\Vehicle;
use App\Services\IdlingParkingDetectionService;
use App\Services\TelemetryEventLocationResolver;
use App\Services\TrackSolidApiService;
use App\Services\VehicleDeviceLinkService;
use Carbon\Carbon;
use Exception;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

class IdlingParkingReportBuilder extends Component
{
    use WithFileUploads;

    public string $reportDate = '';

    public string $endDate = '';

    public string $mode = 'standard';

    public string $focusDriverName = '';

    public ?int $selectedVehicleId = null;

    public ?int $selectedDeviceId = null;

    public string $deviceLookup = '';

    public ?int $selectedEventId = null;

    public ?int $reportId = null;

    public string $reportStatus = 'draft';

    public ?string $locationFeedback = null;

    public ?string $locationError = null;

    public int $minimumMinutes = 0;

    public string $durationSort = 'longest';

    /** @var array<int|string, array<string, mixed>> */
    public array $rows = [];

    /** @var array<int|string, list<TemporaryUploadedFile>> */
    public array $photos = [];

    public function mount(?int $initialEventId = null): void
    {
        $requestedReportId = request()->integer('report_id');
        if ($requestedReportId > 0) {
            $report = Report::query()
                ->whereIn('report_type', ['idling_parking', 'company_issued_vehicle'])
                ->where('created_by', auth()->id())
                ->findOrFail($requestedReportId);
            $this->reportId = $report->id;
            $this->mode = $report->report_type === 'company_issued_vehicle' ? 'company' : ($report->driver_focus_name ? 'driver' : 'standard');
            $this->focusDriverName = $report->driver_focus_name ?? '';
            $this->reportDate = $report->report_date->toDateString();
            $this->endDate = $report->end_date?->toDateString() ?? $this->reportDate;
            $this->loadExistingRows();

            if ($report->isDraft() && ! $report->driver_focus_name && request()->query('mode') === 'driver') {
                $this->mode = 'driver';
            }

            return;
        }

        $this->mode = in_array(request()->query('mode'), ['driver', 'company'], true) ? request()->query('mode') : 'standard';
        $event = $initialEventId ? TelemetryEvent::with(['vehicle', 'device'])->findOrFail($initialEventId) : null;
        if ($event) {
            abort_unless(in_array($event->event_type, [TelemetryEvent::TYPE_IDLING, TelemetryEvent::TYPE_PARKING], true), 404);
        }

        $requestedDate = (string) request()->query('date', '');
        $this->reportDate = $event?->reportingStartTime()?->toDateString()
            ?? (preg_match('/^\d{4}-\d{2}-\d{2}$/', $requestedDate) ? $requestedDate : now()->setTimezone(config('fleet_reconciliation.reporting_timezone', 'Asia/Manila'))->toDateString());
        $requestedEndDate = (string) request()->query('end_date', '');
        $this->endDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', $requestedEndDate) ? $requestedEndDate : $this->reportDate;
        $this->loadExistingRows();

        if ($event) {
            $this->selectedVehicleId = $event->vehicle_id;
            $this->selectedEventId = $event->id;
            $this->rows[$event->id] ??= $this->rowFromEvent($event);
        }
    }

    public function updatedReportDate(): void
    {
        $this->locationFeedback = null;
        $this->locationError = null;
        $this->endDate = $this->reportDate;
        $this->selectedVehicleId = null;
        $this->selectedDeviceId = null;
        $this->selectedEventId = null;
        $this->photos = [];
        $this->loadExistingRows();
    }

    public function updatedSelectedVehicleId(): void
    {
        $this->selectedDeviceId = null;
        $this->locationFeedback = null;
        $this->locationError = null;
        $this->selectedEventId = null;

        if ($this->selectedVehicleId === null || $this->rows === [] || $this->reportStatus === 'completed') {
            return;
        }

        $vehicleAlreadyAdded = collect($this->rows)->contains(fn (array $row): bool => (int) ($row['vehicle_id'] ?? 0) === $this->selectedVehicleId);
        if ($vehicleAlreadyAdded) {
            return;
        }

        $hasRecordedEvents = TelemetryEvent::query()
            ->where('vehicle_id', $this->selectedVehicleId)
            ->inReportingDateRange($this->reportDate, $this->endDate)
            ->whereIn('event_type', [TelemetryEvent::TYPE_IDLING, TelemetryEvent::TYPE_PARKING])
            ->exists();

        if (! $hasRecordedEvents) {
            $this->addManualRow();
            if (filled(Vehicle::with('device')->find($this->selectedVehicleId)?->device?->imei)
                && Carbon::parse($this->reportDate)->diffInDays(Carbon::parse($this->endDate)) <= 6) {
                $this->loadGpsHistory(app(TrackSolidApiService::class), app(IdlingParkingDetectionService::class));
            } else {
                $this->locationFeedback = 'No recorded GPS stops were found for this vehicle. A manual row was added below; enter its stop times to include it in the report.';
            }
        }
    }

    public function selectVehicle(?string $vehicleId): void
    {
        if (str_starts_with((string) $vehicleId, 'device:')) {
            $deviceId = substr($vehicleId, 7);
            $device = ctype_digit($deviceId) ? Device::query()
                ->where('created_by', auth()->id())
                ->whereNull('vehicle_id')
                ->find((int) $deviceId) : null;
            $this->selectedVehicleId = null;
            $this->selectedDeviceId = $device?->id;
            $this->selectedEventId = null;
            $this->locationFeedback = null;
            $this->locationError = null;

            if ($device && ! collect($this->rows)->contains(fn (array $row): bool => (int) ($row['device_id'] ?? 0) === $device->id)) {
                $this->addManualRow();
            }

            return;
        }

        $this->selectedVehicleId = filled($vehicleId) && ctype_digit($vehicleId) && Vehicle::query()->whereKey((int) $vehicleId)->exists()
            ? (int) $vehicleId
            : null;

        $this->updatedSelectedVehicleId();
    }

    public function syncTrackSolidDevice(TrackSolidApiService $api, VehicleDeviceLinkService $linkService): void
    {
        if ($this->reportStatus === 'completed') {
            return;
        }

        $this->validate(['deviceLookup' => ['required', 'string', 'min:3', 'max:100']]);
        $lookup = preg_replace('/[^a-z0-9]/i', '', $this->deviceLookup);
        $deviceData = collect($api->getDeviceList())->first(fn ($item): bool => is_array($item)
            && (strcasecmp((string) ($item['imei'] ?? ''), trim($this->deviceLookup)) === 0
                || strcasecmp((string) preg_replace('/[^a-z0-9]/i', '', (string) ($item['deviceName'] ?? '')), $lookup) === 0));

        if (! is_array($deviceData) || blank($deviceData['imei'] ?? null)) {
            $this->addError('deviceLookup', 'That device was not found in the connected TrackSolid account.');

            return;
        }

        $imei = trim((string) $deviceData['imei']);
        $device = Device::query()->where('imei', $imei)->first();
        if ($device && $device->created_by !== auth()->id()) {
            $this->addError('deviceLookup', 'That device belongs to another account in this system.');

            return;
        }

        $device ??= new Device(['imei' => $imei, 'created_by' => auth()->id()]);
        $device->fill([
            'device_name' => trim((string) ($deviceData['deviceName'] ?? '')) ?: "GPS-{$imei}",
            'model' => $deviceData['mcType'] ?? $device->model,
            'sim' => $deviceData['sim'] ?? $device->sim,
            'group_name' => $deviceData['deviceGroup'] ?? $device->group_name,
        ]);
        $device->save();
        $linkService->linkDevice($device);

        $this->deviceLookup = $device->device_name;
        $this->selectVehicle($device->vehicle_id ? (string) $device->vehicle_id : 'device:'.$device->id);
        $this->locationFeedback = $device->device_name.' is ready. Confirm the stop times, driver, location, and evidence below.';
        $this->resetValidation('deviceLookup');
    }

    public function updatedEndDate(): void
    {
        $this->locationFeedback = null;
        $this->locationError = null;
        $this->selectedEventId = null;
    }

    public function updatedFocusDriverName(): void
    {
        if (! in_array($this->mode, ['driver', 'company'], true)) {
            return;
        }

        foreach ($this->rows as &$row) {
            $row['driver_name'] = Str::squish($this->focusDriverName);
        }
        unset($row);
    }

    public function setDateRange(string $startDate, string $endDate): void
    {
        Validator::make(
            ['reportDate' => $startDate, 'endDate' => $endDate],
            [
                'reportDate' => ['required', 'date_format:Y-m-d'],
                'endDate' => ['required', 'date_format:Y-m-d', 'after_or_equal:reportDate'],
            ]
        )->validate();

        $this->reportDate = $startDate;
        $this->endDate = $endDate;
        foreach ($this->rows as $row) {
            $rowDate = ($row['source'] ?? 'gps') === 'manual' ? substr((string) ($row['start_at'] ?? ''), 0, 10) : ($row['date'] ?? '');
            if ($rowDate !== '' && $rowDate < $this->reportDate) {
                $this->reportDate = $rowDate;
            }

            if ($rowDate !== '' && $rowDate > $this->endDate) {
                $this->endDate = $rowDate;
            }

            if (($row['source'] ?? 'gps') === 'manual') {
                $rowEndDate = substr((string) ($row['end_at'] ?? ''), 0, 10);
                if ($rowEndDate !== '' && $rowEndDate > $this->endDate) {
                    $this->endDate = $rowEndDate;
                }
            }
        }
        $this->selectedEventId = null;
        $this->locationFeedback = null;
        $this->locationError = null;
        $this->resetValidation(['reportDate', 'endDate']);
    }

    public function addSelectedEvent(): void
    {
        if ($this->reportStatus === 'completed') {
            $this->addError('reportDate', 'This report is complete. Reopen it for editing before adding events.');

            return;
        }

        if (! $this->selectedVehicleId || ! $this->selectedEventId) {
            $this->addError('selectedEventId', 'Choose a vehicle and one of its recorded events.');

            return;
        }

        $event = TelemetryEvent::with(['vehicle', 'device'])
            ->whereKey($this->selectedEventId)
            ->where('vehicle_id', $this->selectedVehicleId)
            ->inReportingDateRange($this->reportDate, $this->endDate)
            ->whereIn('event_type', [TelemetryEvent::TYPE_IDLING, TelemetryEvent::TYPE_PARKING])
            ->first();

        if (! $event) {
            $this->addError('selectedEventId', 'That GPS event does not belong to the selected vehicle and date range.');

            return;
        }

        $this->rows[$event->id] ??= $this->rowFromEvent($event);
        $this->selectedEventId = null;
        $this->resetValidation('selectedEventId');
    }

    public function addEvent(int $eventId, TelemetryEventLocationResolver $resolver): void
    {
        $this->selectedEventId = $eventId;
        $this->addSelectedEvent();

        if (isset($this->rows[$eventId]) && blank($this->rows[$eventId]['address'])) {
            $this->resolveEventLocation($eventId, $resolver);
        }
    }

    public function addManualRow(): void
    {
        if ($this->reportStatus === 'completed') {
            $this->addError('reportDate', 'This report is complete. Reopen it for editing before adding events.');

            return;
        }

        $vehicle = $this->selectedVehicleId ? Vehicle::with('device')->find($this->selectedVehicleId) : null;
        $device = $vehicle?->device ?? ($this->selectedDeviceId ? Device::query()
            ->where('created_by', auth()->id())
            ->whereNull('vehicle_id')
            ->find($this->selectedDeviceId) : null);
        if ($vehicle === null && $device === null) {
            $this->addError('selectedEventId', 'Choose a vehicle or synced TrackSolid device before adding a manual row.');

            return;
        }

        $this->rows['manual_'.Str::ulid()] = [
            'source' => 'manual',
            'record_id' => null,
            'vehicle_id' => $vehicle?->id,
            'device_id' => $device?->id,
            'device_name' => $device?->device_name ?: ($vehicle?->equipment_code ?: ($vehicle?->plate_number ?: 'Device')),
            'plate_number' => $vehicle?->plate_number,
            'date' => '',
            'state' => '',
            'start_at' => '',
            'end_at' => '',
            'start_time' => null,
            'end_time' => null,
            'end_date' => null,
            'stay_time' => null,
            'is_ongoing' => false,
            'driver_name' => $this->mode !== 'standard' ? Str::squish($this->focusDriverName) : ($vehicle?->operator_driver ?: ''),
            'address' => '',
            'latitude' => null,
            'longitude' => null,
            'location_url' => '',
            'image_urls' => [],
        ];

        $this->resetValidation('selectedEventId');
    }

    public function changeManualRowVehicleDevice(string $rowKey, string $selection): void
    {
        if ($this->reportStatus === 'completed' || ! isset($this->rows[$rowKey]) || ($this->rows[$rowKey]['source'] ?? 'gps') !== 'manual') {
            return;
        }

        $vehicle = null;
        $device = null;
        if (preg_match('/^vehicle:(\d+)$/', $selection, $matches)) {
            $vehicle = Vehicle::with('device')->find((int) $matches[1]);
            $device = $vehicle?->device;
        } elseif (preg_match('/^device:(\d+)$/', $selection, $matches)) {
            $device = Device::query()
                ->where('created_by', auth()->id())
                ->whereNull('vehicle_id')
                ->find((int) $matches[1]);
        }

        if ($vehicle === null && $device === null) {
            $this->addError('rows.'.$rowKey.'.vehicle_device', 'Choose an available vehicle or synced TrackSolid device.');

            return;
        }

        $this->rows[$rowKey]['vehicle_id'] = $vehicle?->id;
        $this->rows[$rowKey]['device_id'] = $device?->id;
        $this->rows[$rowKey]['device_name'] = $device?->device_name ?: ($vehicle?->equipment_code ?: ($vehicle?->plate_number ?: 'Device'));
        $this->rows[$rowKey]['plate_number'] = $vehicle?->plate_number;
        $this->resetValidation('rows.'.$rowKey.'.vehicle_device');
    }

    public function loadGpsHistory(TrackSolidApiService $api, IdlingParkingDetectionService $detector): void
    {
        $this->locationFeedback = null;
        $this->locationError = null;

        $vehicle = Vehicle::with('device')->find($this->selectedVehicleId);
        if ($vehicle === null || blank($vehicle->device?->imei)) {
            $this->locationError = 'This vehicle has no linked GPS device. Use its manual row instead.';

            return;
        }

        $startDate = Carbon::parse($this->reportDate);
        $endDate = Carbon::parse($this->endDate);
        $pointCount = 0;
        $failedDates = [];
        for ($day = $startDate->copy(); $day->lte($endDate); $day->addDay()) {
            set_time_limit(120);
            try {
                $track = $api->getHistoricalTrack(
                    $vehicle->device->imei,
                    $day->copy()->startOfDay()->format('Y-m-d H:i:s'),
                    $day->copy()->endOfDay()->format('Y-m-d H:i:s')
                );
                $pointCount += count($track['points'] ?? []);
                $detector->reconstructFromHistoricalTrack(
                    imei: $vehicle->device->imei,
                    trackPoints: $track['points'] ?? [],
                    vehicleId: $vehicle->id,
                    deviceId: $vehicle->device->id
                );
            } catch (Exception $exception) {
                report($exception);
                $failedDates[] = $day->format('M j, Y');
            }
        }
        if ($failedDates !== []) {
            $this->locationError = 'GPS history could not be loaded for '.implode(', ', $failedDates).'. Other dates were checked; refresh again to retry these dates.';
        }

        $recordedStops = TelemetryEvent::query()
            ->where('vehicle_id', $vehicle->id)
            ->inReportingDateRange($this->reportDate, $this->endDate)
            ->whereIn('event_type', [TelemetryEvent::TYPE_IDLING, TelemetryEvent::TYPE_PARKING])
            ->get()
            ->sortByDesc(fn (TelemetryEvent $event): int => $this->effectiveDurationSeconds($event));

        if ($recordedStops->isEmpty()) {
            $this->locationError ??= $pointCount === 0
                ? 'TrackSolid returned no GPS points for this vehicle and date range. Complete the manual row below.'
                : 'GPS points were found, but no qualifying idling or parking stop was detected. Complete the manual row below.';

            return;
        }

        $emptyManualKey = collect($this->rows)->search(fn (array $row): bool => ($row['source'] ?? 'gps') === 'manual'
            && (int) ($row['vehicle_id'] ?? 0) === $vehicle->id
            && $row['record_id'] === null
            && blank($row['state'])
            && blank($row['start_at'])
            && blank($row['end_at'])
            && blank($row['address']));

        if ($emptyManualKey !== false) {
            unset($this->rows[$emptyManualKey], $this->photos[$emptyManualKey]);
            $event = $recordedStops->first();
            $this->rows[$event->id] ??= $this->rowFromEvent($event);
            $this->locationFeedback = "Found {$recordedStops->count()} recorded stops from {$pointCount} GPS points. The longest stop was added below; review it before saving.";
        } else {
            $this->locationFeedback = "Found {$recordedStops->count()} recorded stops from {$pointCount} GPS points. Choose the stop to add below.";
        }
    }

    public function resolveEventLocation(int $eventId, TelemetryEventLocationResolver $resolver): void
    {
        $event = TelemetryEvent::findOrFail($eventId);
        $isSelectedVehicleEvent = $this->selectedVehicleId !== null
            && (int) $event->vehicle_id === $this->selectedVehicleId
            && $event->reportingStartTime()->toDateString() >= $this->reportDate
            && $event->reportingStartTime()->toDateString() <= $this->endDate;
        abort_unless($isSelectedVehicleEvent || isset($this->rows[$eventId]), 404);

        $this->locationFeedback = null;
        $this->locationError = null;

        if (! $resolver->hasValidGpsFix($event) && blank($event->address)) {
            $this->locationError = 'This event has no valid GPS fix. Enter a location name in the report row.';

            return;
        }

        $locationName = $resolver->resolve($event);
        if ($locationName === null) {
            $this->locationError = 'A place name could not be found from this GPS fix. Enter a location name in the report row.';

            return;
        }

        if (isset($this->rows[$eventId]) && blank($this->rows[$eventId]['address'])) {
            $this->rows[$eventId]['address'] = $locationName;
        }

        $this->locationFeedback = 'Location identified: '.$locationName;
    }

    public function removeRow(string $rowKey): void
    {
        if ($this->reportStatus === 'completed') {
            return;
        }

        if (($this->rows[$rowKey]['record_id'] ?? null) !== null) {
            $report = Report::query()
                ->whereKey($this->reportId)
                ->where('created_by', auth()->id())
                ->where('report_type', $this->mode === 'company' ? 'company_issued_vehicle' : 'idling_parking')
                ->first();

            if (! $report || $report->isCompleted()) {
                return;
            }

            $record = $report->longIdlingRecords()
                ->whereKey($this->rows[$rowKey]['record_id']);

            if (($this->rows[$rowKey]['source'] ?? 'gps') === 'manual') {
                $record->whereNull('telemetry_event_id');
            } else {
                $record->where('telemetry_event_id', (int) $rowKey);
            }

            $record = $record->first();

            if (! $record) {
                return;
            }

            $record->deleteAllImages();
            $record->delete();
        }

        unset($this->rows[$rowKey], $this->photos[$rowKey]);
    }

    public function removePendingImage(string $rowKey, int $imageIndex): void
    {
        if ($this->reportStatus === 'completed' || ! isset($this->rows[$rowKey], $this->photos[$rowKey][$imageIndex])) {
            return;
        }

        unset($this->photos[$rowKey][$imageIndex]);
        $this->photos[$rowKey] = array_values($this->photos[$rowKey]);
        $this->resetValidation('photos.'.$rowKey);
    }

    public function removeSavedImage(string $rowKey, int $imageIndex): void
    {
        if ($this->reportStatus === 'completed' || ! isset($this->rows[$rowKey]['record_id']) || $this->reportId === null) {
            return;
        }

        $report = Report::query()
            ->whereKey($this->reportId)
            ->where('created_by', auth()->id())
            ->where('report_type', $this->mode === 'company' ? 'company_issued_vehicle' : 'idling_parking')
            ->first();

        if (! $report || $report->isCompleted()) {
            return;
        }

        $recordQuery = $report->longIdlingRecords()->whereKey($this->rows[$rowKey]['record_id']);
        if (($this->rows[$rowKey]['source'] ?? 'gps') === 'manual') {
            $recordQuery->whereNull('telemetry_event_id');
        } else {
            $recordQuery->where('telemetry_event_id', (int) $rowKey);
        }

        $record = $recordQuery->first();
        $images = $record?->getAllImages() ?? [];
        if (! isset($images[$imageIndex])) {
            return;
        }

        $removedImage = $images[$imageIndex];
        unset($images[$imageIndex]);
        $images = array_values($images);
        $record->update(['images' => $images, 'image' => $images[0] ?? null]);
        Storage::disk('public')->delete($removedImage);
        $this->rows[$rowKey]['image_urls'] = $record->getAllImageUrls();
        $this->resetValidation('photos.'.$rowKey);
    }

    public function save(): void
    {
        $this->validate([
            'mode' => ['required', 'in:standard,driver,company'],
            'focusDriverName' => ['required_if:mode,driver,company', 'string', 'max:255'],
        ], [
            'focusDriverName.required_if' => 'Enter the driver name before saving this report.',
        ]);

        $this->focusDriverName = $this->mode !== 'standard' ? Str::squish($this->focusDriverName) : '';
        if ($this->mode !== 'standard' && $this->focusDriverName === '') {
            throw ValidationException::withMessages(['focusDriverName' => 'Enter the driver name before saving this report.']);
        }

        if ($this->mode !== 'standard') {
            $this->updatedFocusDriverName();
        }

        $focusDriverKey = $this->mode !== 'standard' ? Str::lower($this->focusDriverName) : '';
        $reportType = $this->mode === 'company' ? 'company_issued_vehicle' : 'idling_parking';
        if ($this->mode === 'company' && $this->reportId !== null) {
            $report = Report::query()
                ->whereKey($this->reportId)
                ->where('created_by', auth()->id())
                ->where('report_type', 'company_issued_vehicle')
                ->first();
            foreach ($this->rows as &$row) {
                if (($row['source'] ?? 'gps') !== 'manual' || filled($row['vehicle_id'] ?? null) || filled($row['device_id'] ?? null) || blank($row['record_id'] ?? null)) {
                    continue;
                }

                $record = $report?->longIdlingRecords()->whereKey($row['record_id'])->whereNull('telemetry_event_id')->first();
                if ($record) {
                    $row['vehicle_id'] = $this->rowFromManualRecord($record)['vehicle_id'];
                }
            }
            unset($row);
        }
        $this->validate([
            'reportDate' => ['required', 'date_format:Y-m-d'],
            'endDate' => ['required', 'date_format:Y-m-d', 'after_or_equal:reportDate'],
            'rows' => ['required', 'array', 'min:1'],
            'rows.*.vehicle_id' => ['nullable', 'integer', 'exists:vehicles,id'],
            'rows.*.device_id' => ['nullable', 'integer', 'exists:devices,id'],
            'rows.*.driver_name' => ['required', 'string', 'max:255'],
            'rows.*.address' => ['required', 'string', 'max:500'],
            'photos.*' => ['array', 'max:5'],
            'photos.*.*' => ['image', 'mimes:jpeg,jpg,png,webp', 'max:10240'],
        ], [
            'endDate.after_or_equal' => 'The end date must be on or after the start date.',
            'rows.required' => 'Add at least one recorded event or manual row.',
            'rows.min' => 'Add at least one recorded event or manual row.',
            'rows.*.vehicle_id.required' => 'A saved stop has no identifiable vehicle. Remove and add that stop again.',
            'rows.*.driver_name.required' => 'Enter the driver name for each event.',
            'rows.*.address.required' => 'Enter a location name or use Find from GPS for each event.',
            'photos.*.max' => 'Add no more than five images to each event.',
            'photos.*.*.max' => 'Each image must be 10 MB or smaller.',
        ]);

        $manualErrors = [];
        foreach ($this->rows as $rowKey => $row) {
            $rules = [
                'latitude' => ['nullable', 'required_with:longitude', 'numeric', 'between:-90,90'],
                'longitude' => ['nullable', 'required_with:latitude', 'numeric', 'between:-180,180'],
                'location_url' => ['nullable', 'url', 'starts_with:https://', 'max:2048'],
            ];
            if (($row['source'] ?? 'gps') === 'manual') {
                $rules += [
                    'state' => ['required', 'in:Idling,Parking'],
                    'start_at' => ['required', 'date_format:Y-m-d\TH:i:s,Y-m-d\TH:i'],
                    'end_at' => ['required', 'date_format:Y-m-d\TH:i:s,Y-m-d\TH:i'],
                ];
            }
            $validator = Validator::make($row, $rules, [
                'state.required' => 'Choose Idling or Parking for the manual row.',
                'start_at.required' => 'Enter the manual row start date and time.',
                'end_at.required' => 'Enter the manual row end date and time.',
                'latitude.required_with' => 'Enter latitude and longitude together.',
                'longitude.required_with' => 'Enter latitude and longitude together.',
                'location_url.starts_with' => 'Use an HTTPS location link.',
            ]);

            foreach ($validator->errors()->messages() as $field => $messages) {
                $manualErrors['rows.'.$rowKey.'.'.$field] = $messages;
            }

            if (($row['source'] ?? 'gps') === 'manual' && ! $validator->fails()) {
                $start = $this->manualDateTime($row, 'start_at');
                $end = $this->manualDateTime($row, 'end_at');
                if ($end->lessThanOrEqualTo($start)) {
                    $manualErrors['rows.'.$rowKey.'.end_at'] = 'The end time must be after the start time.';
                } elseif ($start->diffInSeconds($end) > 3599999) {
                    $manualErrors['rows.'.$rowKey.'.end_at'] = 'A manual stop must be shorter than 1,000 hours.';
                }

                $this->reportDate = min($this->reportDate, $start->toDateString());
                $this->endDate = max($this->endDate, $end->toDateString());
            }

            if ($this->mode === 'company') {
                if (($row['source'] ?? 'gps') !== 'manual' && blank($row['end_time'] ?? null)) {
                    $manualErrors['rows.'.$rowKey.'.end_time'] = 'Choose a completed stop with an end time.';
                }
                if (! ((filled($row['latitude'] ?? null) && filled($row['longitude'] ?? null)) || filled($row['location_url'] ?? null))) {
                    $manualErrors['rows.'.$rowKey.'.location_url'] = 'Provide GPS coordinates or an HTTPS location link.';
                }
                $savedImages = $this->reportId && filled($row['record_id'] ?? null)
                    ? LongIdlingRecord::query()->where('report_id', $this->reportId)->whereKey($row['record_id'])->first()?->getAllImages() ?? []
                    : [];
                if (count($savedImages) + count($this->photos[$rowKey] ?? []) === 0) {
                    $manualErrors['photos.'.$rowKey] = 'Attach at least one site evidence image for this stop.';
                }
            }
        }

        if ($this->mode === 'company' && collect($this->rows)->contains(fn (array $row): bool => $this->rowIdentity($row) === null)) {
            $manualErrors['rows'] = 'Choose a vehicle or device for every stop in this company report.';
        }

        if ($manualErrors !== []) {
            throw ValidationException::withMessages($manualErrors);
        }

        $eventIds = array_map('intval', array_keys(array_filter($this->rows, fn (array $row): bool => ($row['source'] ?? 'gps') !== 'manual')));
        $events = TelemetryEvent::with(['vehicle.device', 'device'])
            ->whereKey($eventIds)
            ->inReportingDateRange($this->reportDate, $this->endDate)
            ->whereIn('event_type', [TelemetryEvent::TYPE_IDLING, TelemetryEvent::TYPE_PARKING])
            ->get()
            ->keyBy('id');

        if ($events->count() !== count($eventIds)) {
            throw ValidationException::withMessages(['rows' => 'One or more selected GPS events are outside this report date range.']);
        }
        if ($this->mode === 'company' && $events->contains(fn (TelemetryEvent $event): bool => $event->is_ongoing || $event->reportingEndTime() === null)) {
            throw ValidationException::withMessages(['rows' => 'Choose completed GPS stops with start and end times.']);
        }
        if ($this->mode === 'company' && $events->contains(fn (TelemetryEvent $event): bool => (int) ($this->rows[$event->id]['vehicle_id'] ?? 0) !== $event->vehicle_id)) {
            throw ValidationException::withMessages(['rows' => 'A selected GPS stop belongs to a different vehicle. Reload the report.']);
        }

        $savedRecordIds = [];
        $report = DB::transaction(function () use ($events, $focusDriverKey, $reportType, &$savedRecordIds): Report {
            $report = Report::query()
                ->where('report_type', $reportType)
                ->where('created_by', auth()->id())
                ->when($this->reportId, fn ($query) => $query->whereKey($this->reportId))
                ->unless($this->reportId, fn ($query) => $query->whereDate('report_date', $this->reportDate)->where('driver_focus_key', $focusDriverKey))
                ->first();

            if ($this->reportId && $report === null) {
                throw ValidationException::withMessages(['reportDate' => 'This report is no longer available. Reload the page before saving.']);
            }
            if ($this->reportId && $report->report_type === 'company_issued_vehicle' && $this->mode !== 'company') {
                throw ValidationException::withMessages(['mode' => 'A company issued vehicle report must keep its report type.']);
            }
            if ($this->reportId && filled($report->driver_focus_name) && $this->mode === 'standard') {
                throw ValidationException::withMessages(['mode' => 'This specific-driver report must keep a driver name.']);
            }

            if (! $this->reportId && $this->mode !== 'standard' && $report !== null) {
                throw ValidationException::withMessages(['focusDriverName' => 'A report for this driver and start date already exists. Open it from Fleet Reports.']);
            }

            if ($report === null) {
                $report = Report::create([
                    'report_type' => $reportType,
                    'report_date' => $this->reportDate,
                    'end_date' => $this->endDate,
                    'driver_focus_name' => $this->mode !== 'standard' ? $this->focusDriverName : null,
                    'driver_focus_key' => $focusDriverKey,
                    'status' => 'draft',
                    'created_by' => auth()->id(),
                ]);
            }

            if ($report->isCompleted()) {
                throw ValidationException::withMessages(['reportDate' => 'This report is complete. Reopen it for editing before adding events.']);
            }

            if (Report::query()
                ->where('report_type', $reportType)
                ->where('created_by', auth()->id())
                ->whereDate('report_date', $this->reportDate)
                ->where('driver_focus_key', $focusDriverKey)
                ->where('id', '!=', $report->id)
                ->exists()) {
                throw ValidationException::withMessages(['reportDate' => $this->mode === 'driver'
                    ? 'You already have a report for this driver and start date. Choose another start date or open that report.'
                    : 'You already have a report starting on this date. Choose another start date.']);
            }

            $report->update([
                'report_date' => $this->reportDate,
                'end_date' => $this->endDate,
                'driver_focus_name' => $this->mode !== 'standard' ? $this->focusDriverName : null,
                'driver_focus_key' => $focusDriverKey,
            ]);

            foreach (array_keys($this->rows) as $index => $eventId) {
                $row = $this->rows[$eventId];
                if (($row['source'] ?? 'gps') === 'manual') {
                    $record = $row['record_id']
                        ? $report->longIdlingRecords()->whereKey($row['record_id'])->whereNull('telemetry_event_id')->firstOrFail()
                        : new LongIdlingRecord(['report_id' => $report->id]);
                    $vehicle = filled($row['vehicle_id'] ?? null) ? Vehicle::with('device')->findOrFail($row['vehicle_id']) : null;
                    $device = $vehicle?->device ?? (filled($row['device_id'] ?? null) ? Device::query()
                        ->where('created_by', auth()->id())
                        ->findOrFail($row['device_id']) : null);
                    if ($vehicle === null && $device === null) {
                        throw ValidationException::withMessages(['rows' => 'Choose a vehicle or synced TrackSolid device for each manual stop.']);
                    }
                    $start = $this->manualDateTime($row, 'start_at');
                    $end = $this->manualDateTime($row, 'end_at');
                    $duration = (int) $start->diffInSeconds($end);
                    $record->fill([
                        'vehicle_id' => $vehicle?->id,
                        'device_name' => $device?->device_name ?: ($vehicle?->equipment_code ?: ($vehicle?->plate_number ?: ($record->device_name ?: 'Device'))),
                        'driver_name' => trim($row['driver_name']),
                        'imei' => $device?->imei ?: '',
                        'model' => $device?->model ?: ($vehicle?->model ?: 'Unspecified'),
                        'state' => $row['state'],
                        'event_date' => $start->toDateString(),
                        'event_end_date' => $end->toDateString(),
                        'start_time' => $start->format('H:i:s'),
                        'end_time' => $end->format('H:i:s'),
                        'stay_time' => sprintf('%02d:%02d:%02d', intdiv($duration, 3600), intdiv($duration % 3600, 60), $duration % 60),
                        'latitude' => filled($row['latitude'] ?? null) ? (float) $row['latitude'] : null,
                        'longitude' => filled($row['longitude'] ?? null) ? (float) $row['longitude'] : null,
                        'location_url' => trim((string) ($row['location_url'] ?? '')) ?: null,
                        'address' => trim($row['address']),
                        'remarks' => 'Manual entry (not verified by GPS).',
                        'sort_order' => $index,
                    ]);
                    $record->save();
                    $savedRecordIds[$eventId] = $record->id;

                    continue;
                }

                $event = $events->get((int) $eventId);
                if (blank($event->address) && filled($row['address'] ?? null)) {
                    $event->update(['address' => trim($row['address'])]);
                }
                $device = $event->device ?? $event->vehicle?->device;
                $duration = $this->effectiveDurationSeconds($event);
                $record = LongIdlingRecord::updateOrCreate(
                    ['report_id' => $report->id, 'telemetry_event_id' => $event->id],
                    [
                        'vehicle_id' => $event->vehicle_id,
                        'device_name' => $device?->device_name ?: ($event->vehicle?->equipment_code ?: $event->imei),
                        'driver_name' => trim($row['driver_name']),
                        'imei' => $event->imei,
                        'model' => $device?->model ?: ($event->vehicle?->model ?: 'Unspecified'),
                        'state' => $event->event_type === TelemetryEvent::TYPE_IDLING ? 'Idling' : 'Parking',
                        'event_date' => $event->reportingStartTime()->toDateString(),
                        'event_end_date' => $event->is_ongoing ? null : $event->reportingEndTime()?->toDateString(),
                        'start_time' => $event->reportingStartTime()->format('H:i:s'),
                        'end_time' => $event->is_ongoing ? null : $event->reportingEndTime()?->format('H:i:s'),
                        'stay_time' => sprintf('%02d:%02d:%02d', intdiv($duration, 3600), intdiv($duration % 3600, 60), $duration % 60),
                        'latitude' => filled($row['latitude'] ?? null) ? (float) $row['latitude'] : null,
                        'longitude' => filled($row['longitude'] ?? null) ? (float) $row['longitude'] : null,
                        'location_url' => trim((string) ($row['location_url'] ?? '')) ?: null,
                        'address' => trim((string) ($row['address'] ?? '')) ?: null,
                        'sort_order' => $index,
                    ]
                );
                $savedRecordIds[$eventId] = $record->id;
            }

            return $report;
        });

        foreach ($this->photos as $eventId => $uploads) {
            $record = LongIdlingRecord::where('report_id', $report->id)->whereKey($savedRecordIds[$eventId] ?? 0)->first();
            if (! $record) {
                continue;
            }

            $paths = $record->getAllImages();
            foreach ($uploads as $upload) {
                $paths[] = $upload->store('screenshots/'.$report->id, 'public');
            }
            $record->update(['images' => $paths, 'image' => $paths[0] ?? null]);
        }

        $this->redirectRoute('reports.show', ['report' => $report->id]);
    }

    /** @return array<string, mixed> */
    private function rowFromEvent(TelemetryEvent $event, ?LongIdlingRecord $record = null): array
    {
        $device = $event->device ?? $event->vehicle?->device;
        $duration = $this->effectiveDurationSeconds($event);

        return [
            'source' => 'gps',
            'record_id' => $record?->id,
            'vehicle_id' => $event->vehicle_id,
            'device_id' => $device?->id,
            'device_name' => $device?->device_name ?: ($event->vehicle?->equipment_code ?: $event->imei),
            'plate_number' => $event->vehicle?->plate_number,
            'date' => $event->reportingStartTime()->toDateString(),
            'state' => $event->event_type === TelemetryEvent::TYPE_IDLING ? 'Idling' : 'Parked',
            'start_time' => $event->reportingStartTime()->format('g:i A'),
            'end_time' => $event->is_ongoing ? null : $event->reportingEndTime()?->format('g:i A'),
            'end_date' => $event->is_ongoing ? null : $event->reportingEndTime()?->toDateString(),
            'stay_time' => sprintf('%02d:%02d:%02d', intdiv($duration, 3600), intdiv($duration % 3600, 60), $duration % 60),
            'is_ongoing' => $event->is_ongoing,
            'driver_name' => $this->mode !== 'standard' ? ($this->focusDriverName ?: ($record?->driver_name ?? '')) : ($record?->driver_name ?: ($event->vehicle?->operator_driver ?: '')),
            'address' => $record?->address ?: ($event->address ?: ''),
            'latitude' => $record?->latitude ?? $event->latitude,
            'longitude' => $record?->longitude ?? $event->longitude,
            'location_url' => $record?->location_url ?? '',
            'image_urls' => $record?->getAllImageUrls() ?? [],
        ];
    }

    /** @return array<string, mixed> */
    private function rowFromManualRecord(LongIdlingRecord $record): array
    {
        $date = $record->event_date?->toDateString() ?? $this->reportDate;
        $endDate = $record->event_end_date?->toDateString() ?? $date;

        return [
            'source' => 'manual',
            'record_id' => $record->id,
            'vehicle_id' => $record->vehicle_id
                ?? (filled($record->imei) ? Device::query()->where('imei', $record->imei)->value('vehicle_id') : null)
                ?? Device::query()->where('device_name', $record->device_name)->value('vehicle_id')
                ?? Vehicle::query()->where('equipment_code', $record->device_name)->orWhere('plate_number', $record->device_name)->value('id'),
            'device_id' => filled($record->imei) ? Device::query()->where('imei', $record->imei)->where('created_by', auth()->id())->value('id') : null,
            'device_name' => $record->device_name,
            'plate_number' => null,
            'date' => $date,
            'state' => $record->state,
            'start_at' => $date.'T'.$record->start_time,
            'end_at' => $endDate.'T'.$record->end_time,
            'start_time' => $record->start_time ? Carbon::parse($record->start_time)->format('g:i:s A') : null,
            'end_time' => $record->end_time ? Carbon::parse($record->end_time)->format('g:i:s A') : null,
            'end_date' => $endDate,
            'stay_time' => $record->stay_time,
            'is_ongoing' => false,
            'driver_name' => $record->driver_name ?? '',
            'address' => $record->address ?? '',
            'latitude' => $record->latitude,
            'longitude' => $record->longitude,
            'location_url' => $record->location_url ?? '',
            'image_urls' => $record->getAllImageUrls(),
        ];
    }

    /** @param array<string, mixed> $row */
    private function manualDateTime(array $row, string $field): Carbon
    {
        return Carbon::parse($row[$field]);
    }

    /** @param array<string, mixed> $row */
    private function rowIdentity(array $row): ?string
    {
        if (filled($row['vehicle_id'] ?? null)) {
            return 'vehicle:'.(int) $row['vehicle_id'];
        }

        return filled($row['device_id'] ?? null) ? 'device:'.(int) $row['device_id'] : null;
    }

    private function loadExistingRows(bool $restoreEndDate = true): void
    {
        $this->rows = [];
        if ($this->mode !== 'standard' && $this->reportId === null) {
            $this->reportStatus = 'draft';

            return;
        }

        $report = Report::query()
            ->where('report_type', $this->mode === 'company' ? 'company_issued_vehicle' : 'idling_parking')
            ->where('created_by', auth()->id())
            ->when($this->reportId, fn ($query) => $query->whereKey($this->reportId))
            ->unless($this->reportId, fn ($query) => $query->whereDate('report_date', $this->reportDate)->where('driver_focus_key', ''))
            ->first();

        $this->reportId = $report?->id;
        $this->reportStatus = $report?->status ?? 'draft';

        if ($report && $restoreEndDate && $this->endDate === $this->reportDate) {
            $this->endDate = $report->end_date?->toDateString() ?? $this->reportDate;
        }

        if ($report) {
            foreach ($report->longIdlingRecords()->with('telemetryEvent.vehicle.device', 'telemetryEvent.device')->get() as $record) {
                if ($record->telemetryEvent) {
                    $this->rows[$record->telemetry_event_id] = $this->rowFromEvent($record->telemetryEvent, $record);
                } elseif ($record->telemetry_event_id === null) {
                    $this->rows['manual_record_'.$record->id] = $this->rowFromManualRecord($record);
                }
            }
        }
    }

    public function render(): View
    {
        $vehicles = Vehicle::with('device')->orderBy('equipment_code')->get();
        $unmappedDevices = Device::query()->where('created_by', auth()->id())->whereNull('vehicle_id')->orderBy('device_name')->get();
        $availableEvents = $this->selectedVehicleId
            ? TelemetryEvent::query()
                ->where('vehicle_id', $this->selectedVehicleId)
                ->inReportingDateRange($this->reportDate, $this->endDate)
                ->whereIn('event_type', [TelemetryEvent::TYPE_IDLING, TelemetryEvent::TYPE_PARKING])
                ->orderByDesc('start_time')
                ->get()
            : collect();

        $minimumSeconds = max(0, $this->minimumMinutes) * 60;
        $availableEvents = $availableEvents
            ->filter(fn (TelemetryEvent $event): bool => $this->effectiveDurationSeconds($event) >= $minimumSeconds);

        if ($this->durationSort === 'longest') {
            $availableEvents = $availableEvents
                ->sortByDesc(fn (TelemetryEvent $event): int => $this->effectiveDurationSeconds($event));
        }

        $availableEvents = $availableEvents->values();

        $selectedVehicleHasRow = $this->selectedVehicleId !== null
            && collect($this->rows)->contains(fn (array $row): bool => (int) ($row['vehicle_id'] ?? 0) === $this->selectedVehicleId);
        $selectedDeviceHasRow = $this->selectedDeviceId !== null
            && collect($this->rows)->contains(fn (array $row): bool => (int) ($row['device_id'] ?? 0) === $this->selectedDeviceId);

        return view('livewire.idling-parking-report-builder', compact('vehicles', 'unmappedDevices', 'availableEvents', 'selectedVehicleHasRow', 'selectedDeviceHasRow'));
    }

    private function effectiveDurationSeconds(TelemetryEvent $event): int
    {
        if ($event->is_ongoing) {
            return max(0, (int) $event->start_time->diffInSeconds(now()));
        }

        return max(0, $event->duration_seconds);
    }
}
