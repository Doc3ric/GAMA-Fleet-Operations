<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Livewire\IdlingParkingMonitor;
use App\Models\Device;
use App\Models\LongIdlingRecord;
use App\Models\Report;
use App\Models\TelemetryEvent;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\IdlingParkingDetectionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class IdlingParkingDetectionTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $response = $this->get(route('idling-parking.index'));
        $response->assertRedirect(route('login'));
    }

    public function test_authenticated_user_can_access_idling_parking_page(): void
    {
        $response = $this->actingAs($this->user)->get(route('idling-parking.index'));
        $response->assertStatus(200);
        $response->assertSeeLivewire(IdlingParkingMonitor::class);
        $response->assertSee('Idling & Parking Detection');
    }

    public function test_service_classifies_operational_states_correctly(): void
    {
        $service = app(IdlingParkingDetectionService::class);

        // 1. Moving: speed >= 3 km/h
        $stateMoving = $service->classifyState(isOnline: true, isIgnitionOn: true, speedKmh: 45.0);
        $this->assertEquals(TelemetryEvent::TYPE_MOVING, $stateMoving);

        // 2. Idling: speed < 3 km/h, ignition ON
        $stateIdling = $service->classifyState(isOnline: true, isIgnitionOn: true, speedKmh: 0.0);
        $this->assertEquals(TelemetryEvent::TYPE_IDLING, $stateIdling);

        // 3. Parked: speed < 3 km/h, ignition OFF
        $stateParked = $service->classifyState(isOnline: true, isIgnitionOn: false, speedKmh: 0.0);
        $this->assertEquals(TelemetryEvent::TYPE_PARKING, $stateParked);

        // 4. Offline: disconnected
        $stateOffline = $service->classifyState(isOnline: false, isIgnitionOn: false, speedKmh: 0.0);
        $this->assertEquals(TelemetryEvent::TYPE_OFFLINE, $stateOffline);

        // 5. Zero speed does not mean offline if connected
        $stateConnectedZeroSpeed = $service->classifyState(isOnline: true, isIgnitionOn: false, speedKmh: 0.0);
        $this->assertNotEquals(TelemetryEvent::TYPE_OFFLINE, $stateConnectedZeroSpeed);
        $this->assertEquals(TelemetryEvent::TYPE_PARKING, $stateConnectedZeroSpeed);
    }

    public function test_service_tracks_and_transitions_telemetry_events(): void
    {
        $service = app(IdlingParkingDetectionService::class);

        $vehicle = Vehicle::factory()->create([
            'equipment_code' => 'TEST-VH-01',
            'plate_number' => 'ABC-1234',
        ]);

        $device = Device::factory()->create([
            'vehicle_id' => $vehicle->id,
            'imei' => '865000000000001',
            'device_name' => 'TRACK-01',
        ]);

        // Snapshot 1: Vehicle starts idling (speed 0, ACC ON)
        $locations1 = [
            $device->imei => [
                'lat' => 14.5995,
                'lng' => 120.9842,
                'speed' => 0.0,
                'accStatus' => 1,
                'status' => 1,
            ],
        ];

        $res1 = $service->processTelemetrySnapshot($locations1);
        $this->assertEquals(1, $res1['transitioned']);

        $event1 = TelemetryEvent::where('imei', $device->imei)->where('is_ongoing', true)->first();
        $this->assertNotNull($event1);
        $this->assertEquals(TelemetryEvent::TYPE_IDLING, $event1->event_type);
        $this->assertTrue($event1->is_ongoing);

        // Snapshot 2: Same state (ongoing continues)
        $locations2 = [
            $device->imei => [
                'lat' => 14.5995,
                'lng' => 120.9842,
                'speed' => 0.0,
                'accStatus' => 1,
                'status' => 1,
            ],
        ];

        $res2 = $service->processTelemetrySnapshot($locations2);
        $this->assertEquals(1, $res2['updated']);

        // Snapshot 3: Vehicle begins moving at 40 km/h (closes idling event and creates moving event)
        $locations3 = [
            $device->imei => [
                'lat' => 14.6050,
                'lng' => 120.9900,
                'speed' => 40.0,
                'accStatus' => 1,
                'status' => 1,
            ],
        ];

        $res3 = $service->processTelemetrySnapshot($locations3);
        $this->assertEquals(1, $res3['transitioned']);

        // Check that the previous idling event was closed
        $event1Fresh = TelemetryEvent::find($event1->id);
        $this->assertFalse($event1Fresh->is_ongoing);

        // Check that a new moving event is ongoing
        $movingEvent = TelemetryEvent::where('imei', $device->imei)->where('is_ongoing', true)->first();
        $this->assertNotNull($movingEvent);
        $this->assertEquals(TelemetryEvent::TYPE_MOVING, $movingEvent->event_type);
    }

    public function test_reconstruction_from_historical_track_points(): void
    {
        $service = app(IdlingParkingDetectionService::class);

        $vehicle = Vehicle::factory()->create();
        $device = Device::factory()->create(['vehicle_id' => $vehicle->id, 'imei' => '865000000000099']);

        $trackPoints = [
            // Moving leg 1 (speed 30-35 km/h)
            ['lat' => 14.1, 'lng' => 121.1, 'gps_time' => '2026-10-23 09:00:00', 'speed' => 30.0, 'acc_status' => 'ON'],
            ['lat' => 14.2, 'lng' => 121.2, 'gps_time' => '2026-10-23 09:10:00', 'speed' => 35.0, 'acc_status' => 'ON'],

            // Idling cluster (speed 0, ACC ON) for 10 minutes
            ['lat' => 14.25, 'lng' => 121.25, 'gps_time' => '2026-10-23 09:15:00', 'speed' => 0.0, 'acc_status' => 'ON'],
            ['lat' => 14.25, 'lng' => 121.25, 'gps_time' => '2026-10-23 09:20:00', 'speed' => 0.0, 'acc_status' => 'ON'],
            ['lat' => 14.25, 'lng' => 121.25, 'gps_time' => '2026-10-23 09:25:00', 'speed' => 0.0, 'acc_status' => 'ON'],

            // Parking cluster (speed 0, ACC OFF) for 20 minutes
            ['lat' => 14.25, 'lng' => 121.25, 'gps_time' => '2026-10-23 09:30:00', 'speed' => 0.0, 'acc_status' => 'OFF'],
            ['lat' => 14.25, 'lng' => 121.25, 'gps_time' => '2026-10-23 09:50:00', 'speed' => 0.0, 'acc_status' => 'OFF'],
        ];

        $result = $service->reconstructFromHistoricalTrack(
            imei: $device->imei,
            trackPoints: $trackPoints,
            vehicleId: $vehicle->id,
            deviceId: $device->id
        );

        $this->assertGreaterThanOrEqual(2, $result['created_count']);

        // Check that idling event was recorded
        $hasIdling = TelemetryEvent::where('vehicle_id', $vehicle->id)
            ->where('event_type', TelemetryEvent::TYPE_IDLING)
            ->where('duration_seconds', '>=', 600)
            ->exists();
        $this->assertTrue($hasIdling);

        // Check that parking event was recorded
        $hasParking = TelemetryEvent::where('vehicle_id', $vehicle->id)
            ->where('event_type', TelemetryEvent::TYPE_PARKING)
            ->where('duration_seconds', '>=', 1200)
            ->exists();
        $this->assertTrue($hasParking);

        $secondRun = $service->reconstructFromHistoricalTrack(
            imei: $device->imei,
            trackPoints: $trackPoints,
            vehicleId: $vehicle->id,
            deviceId: $device->id
        );

        $this->assertSame(0, $secondRun['created_count']);
        $this->assertSame([], $secondRun['events']);
    }

    public function test_reconstruction_uses_the_next_state_point_to_close_a_short_gps_gap(): void
    {
        $vehicle = Vehicle::factory()->create();
        $device = Device::factory()->create(['vehicle_id' => $vehicle->id]);
        $points = [
            ['lat' => 8.48123, 'lng' => 124.65123, 'gps_time' => '2026-11-20 07:06:10', 'speed' => 0, 'acc_status' => 'OFF'],
            ['lat' => 8.48123, 'lng' => 124.65123, 'gps_time' => '2026-11-20 08:40:51', 'speed' => 0, 'acc_status' => 'OFF'],
            ['lat' => 8.48123, 'lng' => 124.65123, 'gps_time' => '2026-11-20 08:41:53', 'speed' => 0, 'acc_status' => 'ON'],
        ];
        $detector = app(IdlingParkingDetectionService::class);
        $detector->reconstructFromHistoricalTrack($device->imei, $points, $vehicle->id, $device->id);

        $event = TelemetryEvent::where('vehicle_id', $vehicle->id)->where('event_type', TelemetryEvent::TYPE_PARKING)->firstOrFail();
        $this->assertSame('2026-11-20 08:41:53', $event->end_time->format('Y-m-d H:i:s'));
        $this->assertSame(5743, $event->duration_seconds);

        $event->update(['end_time' => '2026-11-20 08:40:51', 'duration_seconds' => 5681]);
        $detector->reconstructFromHistoricalTrack($device->imei, $points, $vehicle->id, $device->id);

        $this->assertSame('2026-11-20 08:41:53', $event->fresh()->end_time->format('Y-m-d H:i:s'));
        $this->assertSame(5743, $event->fresh()->duration_seconds);
    }

    public function test_reconstruction_detects_a_stationary_gap_even_when_endpoint_speed_is_stale(): void
    {
        $vehicle = Vehicle::factory()->create();
        $device = Device::factory()->create(['vehicle_id' => $vehicle->id]);
        $points = [
            ['lat' => 8.479430, 'lng' => 124.780142, 'gps_time' => '2026-10-08 03:18:57', 'speed' => 47, 'acc_status' => 'ON'],
            ['lat' => 8.478832, 'lng' => 124.780676, 'gps_time' => '2026-10-08 03:19:07', 'speed' => 10, 'acc_status' => 'ON'],
            ['lat' => 8.478759, 'lng' => 124.780471, 'gps_time' => '2026-10-08 03:19:17', 'speed' => 12, 'acc_status' => 'ON'],
            ['lat' => 8.478768, 'lng' => 124.780471, 'gps_time' => '2026-10-08 03:25:15', 'speed' => 12, 'acc_status' => 'ON'],
            ['lat' => 8.478916, 'lng' => 124.780667, 'gps_time' => '2026-10-08 03:25:29', 'speed' => 17, 'acc_status' => 'ON'],
            ['lat' => 8.479647, 'lng' => 124.779964, 'gps_time' => '2026-10-08 03:25:39', 'speed' => 57, 'acc_status' => 'ON'],
        ];
        $detector = app(IdlingParkingDetectionService::class);
        $existingMovement = TelemetryEvent::create([
            'vehicle_id' => $vehicle->id,
            'device_id' => $device->id,
            'imei' => $device->imei,
            'event_type' => TelemetryEvent::TYPE_MOVING,
            'start_time' => '2026-10-08 03:18:57',
            'end_time' => '2026-10-08 03:25:39',
            'duration_seconds' => 402,
            'is_ongoing' => false,
            'source' => TelemetryEvent::SOURCE_TRACK_RECONSTRUCTION,
        ]);

        $detector->reconstructFromHistoricalTrack($device->imei, $points, $vehicle->id, $device->id);

        $stop = TelemetryEvent::where('vehicle_id', $vehicle->id)->where('event_type', TelemetryEvent::TYPE_IDLING)->firstOrFail();
        $this->assertSame('2026-10-08 03:19:17', $stop->start_time->format('Y-m-d H:i:s'));
        $this->assertSame('2026-10-08 03:25:15', $stop->end_time->format('Y-m-d H:i:s'));
        $this->assertSame(358, $stop->duration_seconds);
        $this->assertSame('5m 58s', $stop->formatted_duration);
        $this->assertSame('2026-10-08 03:19:07', $existingMovement->fresh()->end_time->format('Y-m-d H:i:s'));
        $this->assertSame(2, TelemetryEvent::where('vehicle_id', $vehicle->id)->where('event_type', TelemetryEvent::TYPE_MOVING)->count());

        $detector->reconstructFromHistoricalTrack($device->imei, $points, $vehicle->id, $device->id);

        $this->assertSame(3, TelemetryEvent::where('vehicle_id', $vehicle->id)->count());
    }

    public function test_reconstruction_does_not_infer_a_stop_when_a_gps_gap_covers_travel(): void
    {
        $vehicle = Vehicle::factory()->create();
        $device = Device::factory()->create(['vehicle_id' => $vehicle->id]);
        $points = [
            ['lat' => 8.478759, 'lng' => 124.780471, 'gps_time' => '2026-10-08 03:19:17', 'speed' => 12, 'acc_status' => 'ON'],
            ['lat' => 8.488759, 'lng' => 124.790471, 'gps_time' => '2026-10-08 03:25:15', 'speed' => 12, 'acc_status' => 'ON'],
        ];

        app(IdlingParkingDetectionService::class)->reconstructFromHistoricalTrack($device->imei, $points, $vehicle->id, $device->id);

        $this->assertSame(0, TelemetryEvent::where('vehicle_id', $vehicle->id)->where('event_type', TelemetryEvent::TYPE_IDLING)->count());
    }

    public function test_livewire_component_filters_and_resolves_events(): void
    {
        $vehicle = Vehicle::factory()->create([
            'equipment_code' => 'VH-MONITOR-01',
            'plate_number' => 'XYZ-9988',
        ]);

        $ongoingIdling = TelemetryEvent::create([
            'vehicle_id' => $vehicle->id,
            'imei' => '865000000000077',
            'event_type' => TelemetryEvent::TYPE_IDLING,
            'start_time' => now()->subMinutes(25),
            'end_time' => now(),
            'duration_seconds' => 1500,
            'is_ongoing' => true,
            'latitude' => 14.3,
            'longitude' => 121.1,
            'source' => TelemetryEvent::SOURCE_LIVE_SYNC,
        ]);

        $completedParking = TelemetryEvent::create([
            'vehicle_id' => $vehicle->id,
            'imei' => '865000000000077',
            'event_type' => TelemetryEvent::TYPE_PARKING,
            'start_time' => now()->subHours(2),
            'end_time' => now()->subHour(),
            'duration_seconds' => 3600,
            'is_ongoing' => false,
            'latitude' => 14.3,
            'longitude' => 121.1,
            'source' => TelemetryEvent::SOURCE_TRACK_RECONSTRUCTION,
        ]);

        Livewire::actingAs($this->user)
            ->test(IdlingParkingMonitor::class)
            ->assertSee('VH-MONITOR-01')
            ->assertSee('XYZ-9988')
            ->set('eventType', 'idling')
            ->assertSee('Idling')
            ->set('statusMode', 'ongoing')
            ->assertSee('Ongoing')
            ->call('closeOngoingEvent', $ongoingIdling->id);

        $this->assertFalse($ongoingIdling->fresh()->is_ongoing);
    }

    public function test_report_summaries_and_csv_follow_the_same_filters(): void
    {
        $this->travelTo('2026-11-24 12:00:00');
        $vehicle = Vehicle::factory()->create(['equipment_code' => 'UNIT-101', 'operator_driver' => '=2+2']);
        $otherVehicle = Vehicle::factory()->create(['equipment_code' => 'UNIT-202']);

        foreach ([
            [$vehicle, TelemetryEvent::TYPE_IDLING, 1800, TelemetryEvent::QUALITY_GOOD],
            [$vehicle, TelemetryEvent::TYPE_PARKING, 3600, TelemetryEvent::QUALITY_GOOD],
            [$otherVehicle, TelemetryEvent::TYPE_IDLING, 7200, TelemetryEvent::QUALITY_STALE],
        ] as [$eventVehicle, $type, $seconds, $quality]) {
            TelemetryEvent::create([
                'vehicle_id' => $eventVehicle->id,
                'imei' => '865000000000077',
                'event_type' => $type,
                'start_time' => now()->subHours(2),
                'end_time' => now()->subHour(),
                'duration_seconds' => $seconds,
                'is_ongoing' => false,
                'data_quality' => $quality,
                'source' => TelemetryEvent::SOURCE_TRACK_RECONSTRUCTION,
            ]);
        }

        $report = Livewire::actingAs($this->user)->test(IdlingParkingMonitor::class)
            ->set('search', 'UNIT-101')
            ->set('eventType', TelemetryEvent::TYPE_IDLING);

        $this->assertSame(1, $report->viewData('stats')['total_idling_events']);
        $this->assertSame(0, $report->viewData('stats')['total_parking_events']);
        $this->assertSame(0.5, $report->viewData('stats')['total_idling_hours']);
        $this->assertSame(1, $report->viewData('events')->total());

        $report->call('exportCsv')->assertFileDownloaded('idling-parking-events-2026-11-24-2026-11-24.csv');
        $csv = base64_decode($report->effects['download']['content']);
        $this->assertStringContainsString('UNIT-101', $csv);
        $this->assertStringContainsString("'=2+2", $csv);
        $this->assertStringNotContainsString('UNIT-202', $csv);
        $this->assertStringNotContainsString('Parked (Engine OFF)', $csv);

        $report->set('dataQuality', TelemetryEvent::QUALITY_STALE);
        $this->assertSame(0, $report->viewData('events')->total());
        $this->assertSame(0, $report->viewData('stats')['total_idling_events']);
    }

    public function test_custom_date_range_corrects_reversed_dates(): void
    {
        $this->travelTo('2026-11-25 12:00:00');
        $report = Livewire::actingAs($this->user)->test(IdlingParkingMonitor::class)
            ->set('startDate', '2026-11-27');

        $report->assertSet('datePreset', 'custom')
            ->assertSet('endDate', '2026-11-27')
            ->set('endDate', '2026-11-20')
            ->assertSet('startDate', '2026-11-20');
    }

    public function test_today_filter_uses_philippine_calendar_date(): void
    {
        $this->travelTo('2026-11-19 18:00:00');

        Livewire::actingAs($this->user)->test(IdlingParkingMonitor::class)
            ->call('setDateRange', 'today')
            ->assertSet('startDate', '2026-11-20')
            ->assertSet('endDate', '2026-11-20')
            ->call('setDateRange', 'yesterday')
            ->assertSet('startDate', '2026-11-19');
    }

    public function test_event_location_name_is_saved_searchable_and_exported(): void
    {
        $this->travelTo('2026-11-24 12:00:00');
        Http::preventStrayRequests();
        Http::fake([
            'photon.komoot.io/reverse/*' => Http::response([
                'features' => [[
                    'geometry' => ['coordinates' => [124.65123, 8.48123]],
                    'properties' => ['name' => 'Gaisano City', 'city' => 'Cagayan de Oro'],
                ]],
            ]),
        ]);
        $event = TelemetryEvent::create([
            'imei' => '865000000000077',
            'event_type' => TelemetryEvent::TYPE_IDLING,
            'start_time' => now()->subMinutes(30),
            'end_time' => now()->subMinutes(10),
            'duration_seconds' => 1200,
            'is_ongoing' => false,
            'latitude' => 8.48123,
            'longitude' => 124.65123,
            'source' => TelemetryEvent::SOURCE_TRACK_RECONSTRUCTION,
        ]);

        $report = Livewire::actingAs($this->user)->test(IdlingParkingMonitor::class)
            ->assertSee('Place name unavailable')
            ->call('resolveEventLocation', $event->id)
            ->assertSee('Gaisano City, Cagayan de Oro')
            ->set('search', 'Gaisano City');

        $this->assertSame('Gaisano City, Cagayan de Oro', $event->fresh()->address);
        $this->assertSame(1, $report->viewData('events')->total());

        $report->call('exportCsv')->assertFileDownloaded();
        $this->assertStringContainsString('Gaisano City, Cagayan de Oro', base64_decode($report->effects['download']['content']));
        Http::assertSentCount(1);
    }

    public function test_location_lookup_requires_a_valid_gps_fix(): void
    {
        Http::preventStrayRequests();
        $event = TelemetryEvent::create([
            'imei' => '865000000000077',
            'event_type' => TelemetryEvent::TYPE_PARKING,
            'start_time' => now()->subMinutes(30),
            'duration_seconds' => 0,
            'is_ongoing' => true,
            'source' => TelemetryEvent::SOURCE_LIVE_SYNC,
        ]);

        Livewire::actingAs($this->user)->test(IdlingParkingMonitor::class)
            ->call('resolveEventLocation', $event->id)
            ->assertSet('errorMessage', 'This event has no valid GPS fix to identify a place.');

        $this->assertNull($event->fresh()->address);
        Http::assertNothingSent();
    }

    public function test_operator_can_name_an_event_when_geocoding_is_unavailable(): void
    {
        $event = TelemetryEvent::create([
            'imei' => '865000000000077',
            'event_type' => TelemetryEvent::TYPE_PARKING,
            'start_time' => now()->subMinutes(30),
            'duration_seconds' => 0,
            'is_ongoing' => true,
            'source' => TelemetryEvent::SOURCE_LIVE_SYNC,
        ]);

        $report = Livewire::actingAs($this->user)->test(IdlingParkingMonitor::class)
            ->call('viewEvent', $event->id)
            ->set('locationName', '   ')
            ->call('saveEventLocation')
            ->assertHasErrors(['locationName' => 'required']);

        $this->assertNull($event->fresh()->address);

        $report->set('locationName', ' North Depot Gate ')
            ->call('saveEventLocation')
            ->assertHasNoErrors()
            ->assertSee('North Depot Gate');

        $this->assertSame('North Depot Gate', $event->fresh()->address);
    }

    public function test_location_lookup_failure_keeps_the_event_available_for_manual_naming(): void
    {
        $this->travelTo('2026-11-24 12:00:00');
        Http::preventStrayRequests();
        Http::fake(['photon.komoot.io/reverse/*' => Http::response(['features' => []])]);
        $event = TelemetryEvent::create([
            'imei' => '865000000000077',
            'event_type' => TelemetryEvent::TYPE_IDLING,
            'start_time' => now()->subMinutes(30),
            'duration_seconds' => 0,
            'is_ongoing' => true,
            'latitude' => 8.48123,
            'longitude' => 124.65123,
            'source' => TelemetryEvent::SOURCE_LIVE_SYNC,
        ]);

        Livewire::actingAs($this->user)->test(IdlingParkingMonitor::class)
            ->call('resolveEventLocation', $event->id)
            ->assertSet('errorMessage', 'No place name was found for this GPS fix. You can still open it on the map.')
            ->assertSee('Place name unavailable');

        $this->assertNull($event->fresh()->address);
    }

    public function test_idling_event_can_be_added_to_a_supervisor_report_with_gps_evidence(): void
    {
        $this->travelTo('2026-11-24 12:00:00');
        $vehicle = Vehicle::factory()->create(['equipment_code' => 'UNIT-101', 'operator_driver' => 'Current Driver']);
        $device = Device::factory()->create(['vehicle_id' => $vehicle->id, 'imei' => '865000000000077', 'device_name' => 'GPS-101']);
        $event = TelemetryEvent::create([
            'vehicle_id' => $vehicle->id,
            'device_id' => $device->id,
            'imei' => $device->imei,
            'event_type' => TelemetryEvent::TYPE_IDLING,
            'start_time' => '2026-11-24 09:00:00',
            'end_time' => '2026-11-24 09:30:00',
            'duration_seconds' => 1800,
            'is_ongoing' => false,
            'latitude' => 8.48123,
            'longitude' => 124.65123,
            'address' => 'North Depot Gate',
            'source' => TelemetryEvent::SOURCE_TRACK_RECONSTRUCTION,
        ]);

        $this->actingAs($this->user)->get(route('idling-parking.reports.create', $event))
            ->assertOk()
            ->assertSee('UNIT-101')
            ->assertSee('North Depot Gate')
            ->assertSee('Create Long Idling &amp; Parked Report', false);

        $response = $this->post(route('idling-parking.reports.store', $event), [
            'driver_name' => 'Driver On Shift',
            'location_name' => 'North Depot Gate',
            'observation' => 'Engine remained on while parked outside the assigned stop.',
            'requested_action' => 'Please verify the route assignment.',
        ]);

        $report = Report::where('report_type', 'idling_parking')->firstOrFail();
        $response->assertRedirect(route('reports.show', $report));
        $this->assertSame('draft', $report->status);
        $this->assertSame($this->user->id, $report->created_by);
        $this->assertDatabaseHas('long_idling_records', [
            'report_id' => $report->id,
            'telemetry_event_id' => $event->id,
            'driver_name' => 'Driver On Shift',
            'state' => 'Idling',
            'start_time' => '17:00:00',
            'end_time' => '17:30:00',
            'stay_time' => '00:30:00',
            'address' => 'North Depot Gate',
        ]);
        $record = LongIdlingRecord::where('telemetry_event_id', $event->id)->firstOrFail();
        $this->assertStringContainsString('Engine remained on', $record->remarks);
        $this->assertStringContainsString('Please verify', $record->remarks);

        $this->get(route('reports.index'))->assertSee('Idling &amp; Parking Incident', false);
        $this->get(route('reports.show', $report))
            ->assertSee('Idling &amp; Parking Incident', false)
            ->assertSee('Driver On Shift')
            ->assertSee('Mark Complete')
            ->assertSee('PDF');
        $this->get(route('reports.generatePdf', $report))->assertOk()->assertHeader('content-disposition', 'attachment; filename=Idling-Parking-Incident-Report-2026-11-24.pdf');
        $this->post(route('reports.importData', $report), [])->assertNotFound();
    }

    public function test_parking_event_reuses_the_daily_incident_report_without_duplicate_records(): void
    {
        $this->travelTo('2026-11-24 12:00:00');
        $event = TelemetryEvent::create([
            'imei' => '865000000000077',
            'event_type' => TelemetryEvent::TYPE_PARKING,
            'start_time' => now()->subHour(),
            'end_time' => now(),
            'duration_seconds' => 3600,
            'is_ongoing' => false,
            'source' => TelemetryEvent::SOURCE_TRACK_RECONSTRUCTION,
        ]);
        $secondEvent = TelemetryEvent::create([
            'imei' => '865000000000088',
            'event_type' => TelemetryEvent::TYPE_IDLING,
            'start_time' => now()->subHours(2),
            'end_time' => now()->subHour(),
            'duration_seconds' => 3600,
            'is_ongoing' => false,
            'source' => TelemetryEvent::SOURCE_TRACK_RECONSTRUCTION,
        ]);
        $details = [
            'driver_name' => 'Driver On Shift',
            'observation' => 'Vehicle stopped away from its scheduled destination.',
        ];

        $this->actingAs($this->user)->post(route('idling-parking.reports.store', $event), $details)->assertRedirect();
        $this->post(route('idling-parking.reports.store', $event), $details)->assertRedirect();
        $this->post(route('idling-parking.reports.store', $secondEvent), $details)->assertRedirect();

        $this->assertSame(1, Report::where('report_type', 'idling_parking')->count());
        $this->assertSame(1, LongIdlingRecord::where('telemetry_event_id', $event->id)->count());
        $this->assertSame(2, LongIdlingRecord::count());
        $this->assertSame('Parking', LongIdlingRecord::where('telemetry_event_id', $event->id)->value('state'));
    }

    public function test_supervisor_report_requires_a_driver_and_observation(): void
    {
        $event = TelemetryEvent::create([
            'imei' => '865000000000077',
            'event_type' => TelemetryEvent::TYPE_IDLING,
            'start_time' => now()->subHour(),
            'duration_seconds' => 3600,
            'is_ongoing' => true,
            'source' => TelemetryEvent::SOURCE_LIVE_SYNC,
        ]);

        $this->actingAs($this->user)->post(route('idling-parking.reports.store', $event), [])
            ->assertSessionHasErrors(['driver_name', 'observation']);

        $this->assertSame(0, Report::count());
    }

    public function test_movement_event_cannot_be_reported_as_an_idling_or_parking_incident(): void
    {
        $event = TelemetryEvent::create([
            'imei' => '865000000000077',
            'event_type' => TelemetryEvent::TYPE_MOVING,
            'start_time' => now()->subHour(),
            'duration_seconds' => 3600,
            'is_ongoing' => false,
            'source' => TelemetryEvent::SOURCE_LIVE_SYNC,
        ]);

        $this->actingAs($this->user)->get(route('idling-parking.reports.create', $event))->assertNotFound();
        $this->post(route('idling-parking.reports.store', $event), ['driver_name' => 'Test', 'observation' => 'A possible issue requiring review.'])->assertNotFound();
        $this->assertSame(0, Report::count());
    }

    public function test_completed_incident_report_is_not_changed_by_another_event(): void
    {
        $this->travelTo('2026-11-25 12:00:00');
        $event = TelemetryEvent::create([
            'imei' => '865000000000077',
            'event_type' => TelemetryEvent::TYPE_IDLING,
            'start_time' => now()->subHour(),
            'duration_seconds' => 3600,
            'is_ongoing' => false,
            'source' => TelemetryEvent::SOURCE_TRACK_RECONSTRUCTION,
        ]);
        $report = Report::create([
            'report_type' => 'idling_parking',
            'report_date' => $event->reportingStartTime()->toDateString(),
            'status' => 'completed',
            'created_by' => $this->user->id,
        ]);

        $this->actingAs($this->user)->post(route('idling-parking.reports.store', $event), [
            'driver_name' => 'Driver On Shift',
            'observation' => 'The engine remained on for an unexpected stop.',
        ])->assertSessionHasErrors(['report']);

        $this->assertSame('completed', $report->fresh()->status);
        $this->assertSame(0, $report->longIdlingRecords()->count());
    }

    public function test_guest_cannot_create_a_supervisor_report(): void
    {
        $event = TelemetryEvent::create([
            'imei' => '865000000000077',
            'event_type' => TelemetryEvent::TYPE_IDLING,
            'start_time' => now()->subHour(),
            'duration_seconds' => 3600,
            'is_ongoing' => false,
            'source' => TelemetryEvent::SOURCE_TRACK_RECONSTRUCTION,
        ]);

        $this->get(route('idling-parking.reports.create', $event))->assertRedirect(route('login'));
        $this->post(route('idling-parking.reports.store', $event), [])->assertRedirect(route('login'));
        $this->assertSame(0, Report::count());
    }
}
