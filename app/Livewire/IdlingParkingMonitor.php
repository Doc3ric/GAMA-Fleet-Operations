<?php

declare(strict_types=1);

namespace App\Livewire;

use App\Models\Device;
use App\Models\TelemetryEvent;
use App\Models\Vehicle;
use App\Services\IdlingParkingDetectionService;
use App\Services\TelemetryEventLocationResolver;
use App\Services\TrackSolidApiService;
use Carbon\Carbon;
use Exception;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\View\View;
use Livewire\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;

class IdlingParkingMonitor extends Component
{
    use WithPagination;

    public string $datePreset = 'today';

    public string $startDate = '';

    public string $endDate = '';

    public ?int $selectedVehicleId = null;

    public string $search = '';

    public string $eventType = 'all';

    public string $statusMode = 'all'; // 'all', 'ongoing', 'completed'

    public string $dataQuality = 'all';

    public ?int $viewingEventId = null;

    public string $locationName = '';

    public ?string $feedbackMessage = null;

    public ?string $errorMessage = null;

    public bool $isScanning = false;

    public function mount(): void
    {
        $this->setDateRange('today');
    }

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function updatingEventType(): void
    {
        $this->resetPage();
    }

    public function updatingStatusMode(): void
    {
        $this->resetPage();
    }

    public function updatingSelectedVehicleId(): void
    {
        $this->resetPage();
    }

    public function updatedStartDate(): void
    {
        if ($this->startDate !== '' && $this->endDate !== '' && $this->startDate > $this->endDate) {
            $this->endDate = $this->startDate;
        }

        $this->datePreset = 'custom';
        $this->resetPage();
    }

    public function updatedEndDate(): void
    {
        if ($this->startDate !== '' && $this->endDate !== '' && $this->startDate > $this->endDate) {
            $this->startDate = $this->endDate;
        }

        $this->datePreset = 'custom';
        $this->resetPage();
    }

    public function updatingDataQuality(): void
    {
        $this->resetPage();
    }

    public function setDateRange(string $preset): void
    {
        $this->datePreset = $preset;
        $today = Carbon::now(config('fleet_reconciliation.reporting_timezone', 'Asia/Manila'))->startOfDay();

        switch ($preset) {
            case 'today':
                $this->startDate = $today->toDateString();
                $this->endDate = $today->toDateString();
                break;
            case 'yesterday':
                $this->startDate = $today->copy()->subDay()->toDateString();
                $this->endDate = $today->copy()->subDay()->toDateString();
                break;
            case '7days':
                $this->startDate = $today->copy()->subDays(6)->toDateString();
                $this->endDate = $today->toDateString();
                break;
            case '30days':
                $this->startDate = $today->copy()->subDays(29)->toDateString();
                $this->endDate = $today->toDateString();
                break;
        }

        $this->resetPage();
    }

    /**
     * Trigger live snapshot scan across all registered fleet devices.
     */
    public function scanLiveFleet(
        TrackSolidApiService $api,
        IdlingParkingDetectionService $detector
    ): void {
        try {
            $locations = $api->getDeviceLocations();
            if (empty($locations)) {
                $this->errorMessage = 'TrackSolid API returned no location records for live scan.';

                return;
            }

            $res = $detector->processTelemetrySnapshot($locations);
            $this->feedbackMessage = "Processed {$res['processed']} live devices: {$res['transitioned']} events transitioned/opened, {$res['updated']} durations updated.";
            $this->errorMessage = null;
        } catch (Exception $e) {
            $this->errorMessage = 'Live fleet scan failed: '.$e->getMessage();
        }
    }

    /**
     * Reconstruct idling and parking intervals from TrackSolid GPS history for selected vehicle and date.
     */
    public function reconstructHistory(
        TrackSolidApiService $api,
        IdlingParkingDetectionService $detector
    ): void {
        if (! $this->selectedVehicleId) {
            $this->errorMessage = 'Please select a specific vehicle to reconstruct historical GPS tracks.';

            return;
        }

        $vehicle = Vehicle::with('device')->find($this->selectedVehicleId);
        if (! $vehicle) {
            $this->errorMessage = 'Selected vehicle not found.';

            return;
        }

        $device = $vehicle->device ?: Device::where('vehicle_id', $vehicle->id)->first();
        if (! $device || empty($device->imei)) {
            $this->errorMessage = "Vehicle '{$vehicle->equipment_code}' has no linked GPS device IMEI.";

            return;
        }

        $fromTime = Carbon::parse($this->startDate)->startOfDay()->format('Y-m-d H:i:s');
        $toTime = Carbon::parse($this->endDate)->endOfDay()->format('Y-m-d H:i:s');

        try {
            $track = $api->getHistoricalTrack($device->imei, $fromTime, $toTime);

            if (empty($track['points'])) {
                $this->errorMessage = "No historical GPS track points returned from TrackSolid for '{$vehicle->equipment_code}' between {$this->startDate} and {$this->endDate}.";

                return;
            }

            $result = $detector->reconstructFromHistoricalTrack(
                imei: $device->imei,
                trackPoints: $track['points'],
                vehicleId: $vehicle->id,
                deviceId: $device->id
            );

            $this->feedbackMessage = "Successfully analyzed {$track['total_points']} GPS track points! Reconstructed {$result['created_count']} stationary and movement event intervals.";
            $this->errorMessage = null;
        } catch (Exception $e) {
            $this->errorMessage = 'Reconstruction failed: '.$e->getMessage();
        }
    }

    public function viewEvent(?int $eventId): void
    {
        $this->viewingEventId = $eventId;
        $this->locationName = $eventId ? (string) TelemetryEvent::findOrFail($eventId)->address : '';
    }

    public function closeEventModal(): void
    {
        $this->viewingEventId = null;
        $this->locationName = '';
        $this->resetValidation('locationName');
    }

    public function saveEventLocation(): void
    {
        $this->locationName = trim($this->locationName);
        $this->validate(['locationName' => ['required', 'string', 'max:255']]);

        $event = TelemetryEvent::findOrFail($this->viewingEventId);
        $event->update(['address' => $this->locationName]);
        $this->feedbackMessage = 'Location name saved for this event and its CSV report.';
        $this->errorMessage = null;
    }

    public function resolveEventLocation(int $eventId, TelemetryEventLocationResolver $resolver): void
    {
        $event = TelemetryEvent::findOrFail($eventId);

        if ($event->address) {
            return;
        }

        if (! $resolver->hasValidGpsFix($event)) {
            $this->errorMessage = 'This event has no valid GPS fix to identify a place.';

            return;
        }

        $locationName = $resolver->resolve($event);
        if ($locationName === null) {
            $this->errorMessage = 'No place name was found for this GPS fix. You can still open it on the map.';

            return;
        }

        if ($this->viewingEventId === $eventId) {
            $this->locationName = $locationName;
        }
        $this->feedbackMessage = "Location identified: {$locationName}";
        $this->errorMessage = null;
    }

    public function closeOngoingEvent(int $eventId): void
    {
        $event = TelemetryEvent::find($eventId);
        if ($event && $event->is_ongoing) {
            $event->update([
                'is_ongoing' => false,
                'end_time' => now(),
                'duration_seconds' => max(0, (int) $event->start_time->diffInSeconds(now())),
            ]);
            $this->feedbackMessage = 'Ongoing event was successfully marked completed.';
        }
    }

    /** @return Builder<TelemetryEvent> */
    private function filteredEvents(): Builder
    {
        $timezone = config('fleet_reconciliation.reporting_timezone', 'Asia/Manila');
        $from = $this->startDate ? Carbon::parse($this->startDate, $timezone)->startOfDay()->setTimezone('UTC')->toDateTimeString() : null;
        $to = $this->endDate ? Carbon::parse($this->endDate, $timezone)->endOfDay()->setTimezone('UTC')->toDateTimeString() : null;

        $query = TelemetryEvent::query()
            ->when($from, fn ($q) => $q->where('start_time', '>=', $from))
            ->when($to, fn ($q) => $q->where('start_time', '<=', $to))
            ->when($this->selectedVehicleId, fn ($q) => $q->where('vehicle_id', $this->selectedVehicleId))
            ->when($this->eventType !== 'all', fn ($q) => $q->where('event_type', $this->eventType))
            ->when($this->statusMode === 'ongoing', fn ($q) => $q->where('is_ongoing', true))
            ->when($this->statusMode === 'completed', fn ($q) => $q->where('is_ongoing', false))
            ->when($this->dataQuality !== 'all', fn ($q) => $q->where('data_quality', $this->dataQuality));

        if ($this->search !== '') {
            $search = $this->search;
            $query->where(function ($q) use ($search) {
                $q->where('imei', 'like', "%{$search}%")
                    ->orWhere('address', 'like', "%{$search}%")
                    ->orWhereHas('vehicle', function ($vq) use ($search) {
                        $vq->where('equipment_code', 'like', "%{$search}%")
                            ->orWhere('plate_number', 'like', "%{$search}%")
                            ->orWhere('operator_driver', 'like', "%{$search}%");
                    })
                    ->orWhereHas('device', function ($dq) use ($search) {
                        $dq->where('device_name', 'like', "%{$search}%");
                    });
            });
        }

        return $query;
    }

    public function exportCsv(): StreamedResponse
    {
        $query = $this->filteredEvents()->with(['vehicle', 'device'])->orderByDesc('start_time');
        $filename = 'idling-parking-events-'.($this->startDate ?: 'all').'-'.($this->endDate ?: 'all').'.csv';

        return response()->streamDownload(function () use ($query): void {
            $output = fopen('php://output', 'w');
            fputcsv($output, ['Event Type', 'Vehicle', 'Plate', 'Driver / Operator', 'IMEI', 'Start Time', 'End Time', 'Duration (minutes)', 'Status', 'Location Name', 'Latitude', 'Longitude', 'Source', 'Data Quality']);

            $safe = static function (?string $value): string {
                $value = (string) $value;

                return preg_match('/^[\s]*[=+\-@]/u', $value) ? "'".$value : $value;
            };

            foreach ($query->lazy(500) as $event) {
                fputcsv($output, [
                    $safe($event->event_type_label),
                    $safe($event->vehicle?->equipment_code),
                    $safe($event->vehicle?->plate_number),
                    $safe($event->vehicle?->operator_driver),
                    $safe($event->imei),
                    $event->reportingStartTime()?->format('Y-m-d H:i:s'),
                    $event->is_ongoing ? '' : $event->reportingEndTime()?->format('Y-m-d H:i:s'),
                    round($event->duration_seconds / 60, 1),
                    $event->is_ongoing ? 'Ongoing' : 'Completed',
                    $safe($event->address),
                    $event->latitude,
                    $event->longitude,
                    $safe($event->source),
                    $safe($event->data_quality),
                ]);
            }

            fclose($output);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function render(): View
    {
        $query = $this->filteredEvents();
        $summary = (clone $query)->toBase()
            ->selectRaw("SUM(CASE WHEN event_type = 'idling' AND is_ongoing = 1 THEN 1 ELSE 0 END) AS ongoing_idling")
            ->selectRaw("SUM(CASE WHEN event_type = 'parking' AND is_ongoing = 1 THEN 1 ELSE 0 END) AS ongoing_parking")
            ->selectRaw("SUM(CASE WHEN event_type = 'moving' AND is_ongoing = 1 THEN 1 ELSE 0 END) AS ongoing_moving")
            ->selectRaw("SUM(CASE WHEN event_type = 'idling' THEN 1 ELSE 0 END) AS total_idling_events")
            ->selectRaw("SUM(CASE WHEN event_type = 'parking' THEN 1 ELSE 0 END) AS total_parking_events")
            ->selectRaw("SUM(CASE WHEN event_type = 'idling' THEN duration_seconds ELSE 0 END) AS total_idling_seconds")
            ->selectRaw("SUM(CASE WHEN event_type = 'parking' THEN duration_seconds ELSE 0 END) AS total_parking_seconds")
            ->first();
        $stats = [
            'ongoing_idling' => (int) $summary->ongoing_idling,
            'ongoing_parking' => (int) $summary->ongoing_parking,
            'ongoing_moving' => (int) $summary->ongoing_moving,
            'total_idling_events' => (int) $summary->total_idling_events,
            'total_parking_events' => (int) $summary->total_parking_events,
            'total_idling_hours' => round((int) $summary->total_idling_seconds / 3600, 1),
            'total_parking_hours' => round((int) $summary->total_parking_seconds / 3600, 1),
        ];

        $events = $query->with(['vehicle.vehicleType', 'device'])->orderByDesc('start_time')->paginate(20);

        $vehicles = Vehicle::query()
            ->whereNotNull('equipment_code')
            ->orderBy('equipment_code')
            ->get(['id', 'equipment_code', 'plate_number']);

        $viewingEvent = $this->viewingEventId ? TelemetryEvent::with(['vehicle', 'device'])->find($this->viewingEventId) : null;

        return view('livewire.idling-parking-monitor', [
            'events' => $events,
            'stats' => $stats,
            'vehicles' => $vehicles,
            'viewingEvent' => $viewingEvent,
        ]);
    }
}
