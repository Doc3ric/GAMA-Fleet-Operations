<?php

namespace Tests\Feature;

use App\Exports\LongIdlingExport;
use App\Livewire\IdlingParkingReportBuilder;
use App\Models\Device;
use App\Models\Location;
use App\Models\LongIdlingRecord;
use App\Models\Report;
use App\Models\TelemetryEvent;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\TrackSolidApiService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class IdlingParkingReportBuilderTest extends TestCase
{
    use RefreshDatabase;

    public function test_vehicle_events_become_distinct_rows_in_one_daily_report(): void
    {
        $this->travelTo('2026-11-24 12:00:00');
        $user = User::factory()->create();
        $vehicle = Vehicle::factory()->create(['equipment_code' => 'BT 6', 'operator_driver' => 'Assigned Driver']);
        $device = Device::factory()->create(['vehicle_id' => $vehicle->id, 'device_name' => 'BT 6 GPS']);
        $idling = $this->createEvent($vehicle, $device, TelemetryEvent::TYPE_IDLING, '09:00:00', '09:30:00', 1800);
        $parking = $this->createEvent($vehicle, $device, TelemetryEvent::TYPE_PARKING, '10:00:00', '11:00:00', 3600);

        $builder = Livewire::actingAs($user)->test(IdlingParkingReportBuilder::class)
            ->set('selectedVehicleId', $vehicle->id)
            ->assertSee('BT 6 GPS')
            ->assertSee('Choose report date range')
            ->assertSee('Start date')
            ->assertSee('End date')
            ->assertSee('Apply range')
            ->assertSee('Minimum stay')
            ->assertSee('Longest first')
            ->assertSee('Idling (Engine ON)')
            ->assertSee('Parked (Engine OFF)')
            ->assertSee('Search events by time or location')
            ->assertSee('Add event')
            ->assertSee('No events match these filters.')
            ->call('addEvent', $idling->id)
            ->call('addEvent', $parking->id)
            ->assertDontSee('Why does this stop need review?')
            ->assertDontSee('Requested supervisor action');

        $this->assertCount(2, $builder->get('rows'));
        $this->assertSame('9:00 AM', $builder->get('rows')[$idling->id]['start_time']);
        $this->assertSame('01:00:00', $builder->get('rows')[$parking->id]['stay_time']);

        $builder->set('rows.'.$idling->id.'.driver_name', 'Driver On Shift')
            ->call('save')
            ->assertHasNoErrors();

        $report = Report::where('report_type', 'idling_parking')->firstOrFail();
        $builder->assertRedirect(route('reports.show', $report));
        $this->assertSame(2, $report->longIdlingRecords()->count());
        $this->assertDatabaseHas('long_idling_records', [
            'telemetry_event_id' => $idling->id,
            'driver_name' => 'Driver On Shift',
            'state' => 'Idling',
            'start_time' => '09:00:00',
            'end_time' => '09:30:00',
            'stay_time' => '00:30:00',
            'remarks' => null,
        ]);
        $this->assertDatabaseHas('long_idling_records', [
            'telemetry_event_id' => $parking->id,
            'state' => 'Parking',
            'start_time' => '10:00:00',
            'end_time' => '11:00:00',
            'stay_time' => '01:00:00',
            'remarks' => null,
        ]);
    }

    public function test_tracksolid_utc_stop_uses_philippine_time_in_builder_and_exports(): void
    {
        $this->travelTo('2026-11-20 12:00:00');
        $user = User::factory()->create();
        $vehicle = Vehicle::factory()->create(['equipment_code' => 'BT-06', 'operator_driver' => 'Assigned Driver']);
        $device = Device::factory()->create(['vehicle_id' => $vehicle->id]);
        $event = TelemetryEvent::create([
            'vehicle_id' => $vehicle->id,
            'device_id' => $device->id,
            'imei' => $device->imei,
            'event_type' => TelemetryEvent::TYPE_PARKING,
            'start_time' => '2026-11-20 07:06:10',
            'end_time' => '2026-11-20 08:41:53',
            'duration_seconds' => 5743,
            'address' => 'Sayre Highway',
            'is_ongoing' => false,
            'source' => TelemetryEvent::SOURCE_TRACK_RECONSTRUCTION,
        ]);

        $builder = Livewire::actingAs($user)->test(IdlingParkingReportBuilder::class, ['initialEventId' => $event->id])
            ->assertSet('reportDate', '2026-11-20')
            ->assertSet('rows.'.$event->id.'.start_time', '3:06 PM')
            ->assertSet('rows.'.$event->id.'.end_time', '4:41 PM')
            ->assertSet('rows.'.$event->id.'.stay_time', '01:35:43')
            ->call('save')
            ->assertHasNoErrors();

        $report = Report::where('report_type', 'idling_parking')->firstOrFail();
        $builder->assertRedirect(route('reports.show', $report));
        $record = $report->longIdlingRecords()->firstOrFail();
        $this->assertSame('15:06:10', $record->start_time);
        $this->assertSame('16:41:53', $record->end_time);
        $this->assertSame('3:06 PM', (new LongIdlingExport($report))->collection()->first()['start_time']);
        $this->assertSame('4:41 PM', (new LongIdlingExport($report))->collection()->first()['end_time']);
        $this->actingAs($user)->get(route('reports.show', $report))->assertOk()->assertSee('3:06 PM')->assertSee('4:41 PM');
        $this->get(route('reports.generatePdf', $report))->assertOk();
    }

    public function test_local_report_date_includes_a_stop_from_the_previous_utc_date(): void
    {
        $this->travelTo('2026-11-20 12:00:00');
        $user = User::factory()->create();
        $vehicle = Vehicle::factory()->create(['equipment_code' => 'BT-06']);
        $device = Device::factory()->create(['vehicle_id' => $vehicle->id]);
        $event = TelemetryEvent::create([
            'vehicle_id' => $vehicle->id,
            'device_id' => $device->id,
            'imei' => $device->imei,
            'event_type' => TelemetryEvent::TYPE_PARKING,
            'start_time' => '2026-11-19 17:00:00',
            'end_time' => '2026-11-19 17:30:00',
            'duration_seconds' => 1800,
            'is_ongoing' => false,
            'source' => TelemetryEvent::SOURCE_TRACK_RECONSTRUCTION,
        ]);

        Livewire::actingAs($user)->test(IdlingParkingReportBuilder::class)
            ->set('selectedVehicleId', $vehicle->id)
            ->assertSee('1:00 AM')
            ->call('addEvent', $event->id)
            ->assertSet('rows.'.$event->id.'.date', '2026-11-20')
            ->assertSet('rows.'.$event->id.'.start_time', '1:00 AM');
    }

    public function test_selecting_vehicle_through_dropdown_loads_its_recorded_stops(): void
    {
        $this->travelTo('2026-11-20 12:00:00');
        $user = User::factory()->create();
        $vehicle = Vehicle::factory()->create(['equipment_code' => 'BT 6']);
        $device = Device::factory()->create(['vehicle_id' => $vehicle->id]);
        $event = $this->createEvent($vehicle, $device, TelemetryEvent::TYPE_PARKING, '15:06:10', '16:41:53', 5743, '2026-11-20', '2026-11-20');

        Livewire::actingAs($user)->test(IdlingParkingReportBuilder::class)
            ->assertSee('Choose a vehicle to see its events')
            ->call('selectVehicle', (string) $vehicle->id)
            ->assertSet('selectedVehicleId', $vehicle->id)
            ->assertDontSee('Choose a vehicle to see its events')
            ->assertSee('3:06 PM')
            ->assertSee('4:41 PM')
            ->assertSee('Add event')
            ->call('addEvent', $event->id)
            ->assertSet('rows.'.$event->id.'.start_time', '3:06 PM');
    }

    public function test_vehicle_without_recorded_events_can_be_added_as_a_manual_second_row(): void
    {
        Storage::fake('public');
        $this->travelTo('2026-11-24 12:00:00');
        $user = User::factory()->create();
        $recordedVehicle = Vehicle::factory()->create(['equipment_code' => 'BT-06']);
        $recordedDevice = Device::factory()->create(['vehicle_id' => $recordedVehicle->id, 'device_name' => 'BT-06 GPS']);
        $recordedEvent = $this->createEvent($recordedVehicle, $recordedDevice, TelemetryEvent::TYPE_PARKING, '09:00:00', '10:00:00', 3600);
        $manualVehicle = Vehicle::factory()->create(['equipment_code' => 'CV6', 'operator_driver' => 'CV6 Driver']);
        Device::factory()->create(['vehicle_id' => $manualVehicle->id, 'device_name' => 'CV-06 GPS']);
        $api = $this->mock(TrackSolidApiService::class);
        $api->shouldReceive('getHistoricalTrack')->once()->andReturn(['points' => []]);

        $builder = Livewire::actingAs($user)->test(IdlingParkingReportBuilder::class)
            ->set('selectedVehicleId', $recordedVehicle->id)
            ->call('addEvent', $recordedEvent->id)
            ->set('selectedVehicleId', $manualVehicle->id)
            ->assertSee('0 recorded events')
            ->assertSee('TrackSolid returned no GPS points')
            ->assertSee('Go to vehicle row')
            ->assertSee('Manual entry · Not GPS verified');

        $this->assertCount(2, $builder->get('rows'));
        $builder->set('selectedVehicleId', $recordedVehicle->id)
            ->set('selectedVehicleId', $manualVehicle->id);
        $this->assertCount(2, $builder->get('rows'));
        $manualKey = array_key_last($builder->get('rows'));
        $builder->set('rows.'.$manualKey.'.state', 'Parking')
            ->set('rows.'.$manualKey.'.start_at', '2026-11-20T07:06')
            ->set('rows.'.$manualKey.'.end_at', '2026-11-20T08:40')
            ->set('rows.'.$manualKey.'.address', 'North Warehouse')
            ->set('photos.'.$manualKey, [UploadedFile::fake()->image('cv6-stop.png')])
            ->call('save')
            ->assertHasNoErrors();

        $report = Report::where('report_type', 'idling_parking')->firstOrFail();
        $builder->assertRedirect(route('reports.show', $report));
        $this->assertSame('2026-11-20', $report->report_date->toDateString());
        $this->assertSame('2026-11-24', $report->end_date->toDateString());
        $this->assertSame(2, $report->longIdlingRecords()->count());
        $this->assertDatabaseHas('long_idling_records', [
            'report_id' => $report->id,
            'telemetry_event_id' => null,
            'device_name' => 'CV-06 GPS',
            'driver_name' => 'CV6 Driver',
            'state' => 'Parking',
            'start_time' => '07:06:00',
            'end_time' => '08:40:00',
            'stay_time' => '01:34:00',
            'address' => 'North Warehouse',
            'remarks' => 'Manual entry (not verified by GPS).',
        ]);
        $manualRecord = $report->longIdlingRecords->firstWhere('telemetry_event_id', null);
        $this->assertSame('2026-11-20', $manualRecord->event_date->toDateString());
        $this->assertSame('Manual entry (not verified by GPS).', $manualRecord->remarks);
        $this->assertCount(1, $manualRecord->getAllImages());
        Storage::disk('public')->assertExists($manualRecord->getAllImages()[0]);
        $this->assertSame('Manual entry (not verified by GPS).', (new LongIdlingExport($report))->collection()->firstWhere('device_name', 'CV-06 GPS')['remarks']);
        $this->actingAs($user)->get(route('reports.show', $report))->assertOk()->assertSee('CV-06 GPS')->assertSee('BT-06 GPS');
        $this->get(route('reports.generatePdf', $report))->assertOk();

        $this->travelTo('2026-11-20 12:00:00');
        Livewire::actingAs($user)->test(IdlingParkingReportBuilder::class)
            ->assertSet('rows.manual_record_'.$manualRecord->id.'.start_at', '2026-11-20T07:06')
            ->assertSee('CV-06 GPS')
            ->set('rows.manual_record_'.$manualRecord->id.'.driver_name', 'Updated CV6 Driver')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(2, $report->longIdlingRecords()->count());
        $this->assertSame('Updated CV6 Driver', $manualRecord->fresh()->driver_name);
    }

    public function test_selecting_another_vehicle_loads_tracksolid_history_and_adds_its_longest_stop(): void
    {
        $this->travelTo('2026-11-24 12:00:00');
        $user = User::factory()->create();
        $recordedVehicle = Vehicle::factory()->create(['equipment_code' => 'BT-06']);
        $recordedDevice = Device::factory()->create(['vehicle_id' => $recordedVehicle->id]);
        $recordedEvent = $this->createEvent($recordedVehicle, $recordedDevice, TelemetryEvent::TYPE_PARKING, '09:00:00', '10:00:00', 3600);
        $otherVehicle = Vehicle::factory()->create(['equipment_code' => 'CV6', 'operator_driver' => 'CV6 Driver']);
        Device::factory()->create(['vehicle_id' => $otherVehicle->id]);
        $api = $this->mock(TrackSolidApiService::class);
        $api->shouldReceive('getHistoricalTrack')->times(5)->andReturnUsing(function (string $imei, string $from): array {
            if (! str_starts_with($from, '2026-11-21')) {
                return ['points' => []];
            }

            return ['points' => [
                ['gps_time' => '2026-11-21 07:00:00', 'lat' => 8.48123, 'lng' => 124.65123, 'speed' => 0, 'acc_status' => 'OFF'],
                ['gps_time' => '2026-11-21 08:00:00', 'lat' => 8.48123, 'lng' => 124.65123, 'speed' => 0, 'acc_status' => 'OFF'],
            ]];
        });

        $builder = Livewire::actingAs($user)->test(IdlingParkingReportBuilder::class)
            ->set('selectedVehicleId', $recordedVehicle->id)
            ->call('addEvent', $recordedEvent->id)
            ->call('setDateRange', '2026-11-20', '2026-11-24')
            ->set('selectedVehicleId', $otherVehicle->id)
            ->assertHasNoErrors()
            ->assertSee('The longest stop was added below');

        $this->assertCount(2, $builder->get('rows'));
        $this->assertSame([], array_filter($builder->get('rows'), fn (array $row): bool => $row['source'] === 'manual'));
        $gpsRowKey = array_key_last($builder->get('rows'));
        $builder->assertSet('rows.'.$gpsRowKey.'.source', 'gps')
            ->assertSet('rows.'.$gpsRowKey.'.date', '2026-11-21')
            ->set('rows.'.$gpsRowKey.'.address', 'CV6 Depot')
            ->call('save')
            ->assertHasNoErrors();

        $report = Report::where('report_type', 'idling_parking')->firstOrFail();
        $this->assertDatabaseHas('long_idling_records', ['report_id' => $report->id, 'telemetry_event_id' => $gpsRowKey, 'driver_name' => 'CV6 Driver']);
        $this->assertSame(2, $report->longIdlingRecords()->count());
        $api->shouldHaveReceived('getHistoricalTrack')->times(5);
    }

    public function test_gps_history_loading_asks_for_a_shorter_range_before_calling_tracksolid(): void
    {
        $this->travelTo('2026-11-24 12:00:00');
        $user = User::factory()->create();
        $vehicle = Vehicle::factory()->create();
        Device::factory()->create(['vehicle_id' => $vehicle->id]);
        $api = $this->mock(TrackSolidApiService::class);
        $api->shouldNotReceive('getHistoricalTrack');

        Livewire::actingAs($user)->test(IdlingParkingReportBuilder::class)
            ->set('selectedVehicleId', $vehicle->id)
            ->call('setDateRange', '2026-11-01', '2026-11-24')
            ->call('loadGpsHistory')
            ->assertSet('locationError', 'Load GPS history for up to seven days at a time. Choose a shorter range, then try again.');
    }

    public function test_manual_row_requires_a_state_and_valid_start_and_end_times(): void
    {
        $this->travelTo('2026-11-24 12:00:00');
        $user = User::factory()->create();
        $vehicle = Vehicle::factory()->create(['equipment_code' => 'CV6']);

        $builder = Livewire::actingAs($user)->test(IdlingParkingReportBuilder::class)
            ->set('selectedVehicleId', $vehicle->id)
            ->call('addManualRow');
        $manualKey = array_key_first($builder->get('rows'));
        $builder->set('rows.'.$manualKey.'.driver_name', 'Driver')
            ->set('rows.'.$manualKey.'.address', 'Depot')
            ->call('save')
            ->assertHasErrors([
                'rows.'.$manualKey.'.state',
                'rows.'.$manualKey.'.start_at',
                'rows.'.$manualKey.'.end_at',
            ]);

        $builder->set('rows.'.$manualKey.'.state', 'Idling')
            ->set('rows.'.$manualKey.'.start_at', '2026-11-24T10:00')
            ->set('rows.'.$manualKey.'.end_at', '2026-11-24T09:00')
            ->call('save')
            ->assertHasErrors(['rows.'.$manualKey.'.end_at'])
            ->assertSee('The end time must be after the start time.');

        $this->assertSame(0, Report::count());
    }

    public function test_saved_manual_row_can_be_removed_without_removing_a_recorded_event(): void
    {
        $this->travelTo('2026-11-24 12:00:00');
        $user = User::factory()->create();
        $vehicle = Vehicle::factory()->create(['equipment_code' => 'CV6']);
        $device = Device::factory()->create(['vehicle_id' => $vehicle->id]);
        $event = $this->createEvent($vehicle, $device, TelemetryEvent::TYPE_PARKING, '09:00:00', '10:00:00', 3600);

        $builder = Livewire::actingAs($user)->test(IdlingParkingReportBuilder::class)
            ->set('selectedVehicleId', $vehicle->id)
            ->call('addEvent', $event->id)
            ->call('addManualRow');
        $manualKey = array_key_last($builder->get('rows'));
        $builder->set('rows.'.$manualKey.'.state', 'Idling')
            ->set('rows.'.$manualKey.'.start_at', '2026-11-24T11:00')
            ->set('rows.'.$manualKey.'.end_at', '2026-11-24T11:30')
            ->set('rows.'.$manualKey.'.driver_name', 'CV6 Driver')
            ->set('rows.'.$manualKey.'.address', 'Depot')
            ->call('save')
            ->assertHasNoErrors();

        $report = Report::where('report_type', 'idling_parking')->firstOrFail();
        $manualRecord = $report->longIdlingRecords()->whereNull('telemetry_event_id')->firstOrFail();

        Livewire::actingAs($user)->test(IdlingParkingReportBuilder::class)
            ->call('removeRow', 'manual_record_'.$manualRecord->id)
            ->assertHasNoErrors();

        $this->assertDatabaseMissing('long_idling_records', ['id' => $manualRecord->id]);
        $this->assertDatabaseHas('long_idling_records', ['report_id' => $report->id, 'telemetry_event_id' => $event->id]);
    }

    public function test_existing_report_reopens_with_saved_event_rows_and_can_remove_one(): void
    {
        $this->travelTo('2026-11-24 12:00:00');
        $user = User::factory()->create();
        $vehicle = Vehicle::factory()->create();
        $device = Device::factory()->create(['vehicle_id' => $vehicle->id]);
        $event = $this->createEvent($vehicle, $device, TelemetryEvent::TYPE_IDLING, '09:00:00', '09:30:00', 1800);
        $report = Report::create(['report_type' => 'idling_parking', 'report_date' => '2026-11-24', 'status' => 'draft', 'created_by' => $user->id]);
        LongIdlingRecord::create([
            'report_id' => $report->id,
            'telemetry_event_id' => $event->id,
            'device_name' => 'GPS-1',
            'imei' => $event->imei,
            'model' => 'Model 1',
            'driver_name' => 'Verified Driver',
            'state' => 'Idling',
            'remarks' => "Observation: Unscheduled engine-on stop.\nGPS source: track reconstruction; quality: good.",
        ]);

        $builder = Livewire::actingAs($user)->test(IdlingParkingReportBuilder::class, ['initialEventId' => $event->id])
            ->assertSet('reportId', $report->id)
            ->assertSet('rows.'.$event->id.'.driver_name', 'Verified Driver');

        $builder->call('removeRow', $event->id)->assertSet('rows', []);
        $this->assertDatabaseMissing('long_idling_records', ['report_id' => $report->id, 'telemetry_event_id' => $event->id]);
    }

    public function test_event_from_another_date_cannot_be_added(): void
    {
        $this->travelTo('2026-11-24 12:00:00');
        $user = User::factory()->create();
        $vehicle = Vehicle::factory()->create();
        $device = Device::factory()->create(['vehicle_id' => $vehicle->id]);
        $event = $this->createEvent($vehicle, $device, TelemetryEvent::TYPE_IDLING, '09:00:00', '09:30:00', 1800);

        $builder = Livewire::actingAs($user)->test(IdlingParkingReportBuilder::class)
            ->set('reportDate', '2026-11-23')
            ->set('selectedVehicleId', $vehicle->id)
            ->set('selectedEventId', $event->id)
            ->call('addSelectedEvent')
            ->assertHasErrors(['selectedEventId']);

        $this->assertSame([], $builder->get('rows'));
    }

    public function test_saving_an_existing_report_preserves_its_previous_remarks(): void
    {
        $this->travelTo('2026-11-24 12:00:00');
        $user = User::factory()->create();
        $vehicle = Vehicle::factory()->create();
        $device = Device::factory()->create(['vehicle_id' => $vehicle->id]);
        $event = $this->createEvent($vehicle, $device, TelemetryEvent::TYPE_IDLING, '09:00:00', '09:30:00', 1800);
        $report = Report::create(['report_type' => 'idling_parking', 'report_date' => '2026-11-24', 'status' => 'draft', 'created_by' => $user->id]);
        $record = LongIdlingRecord::create([
            'report_id' => $report->id,
            'telemetry_event_id' => $event->id,
            'device_name' => 'GPS-1',
            'imei' => $event->imei,
            'model' => 'Model 1',
            'driver_name' => 'Verified Driver',
            'state' => 'Idling',
            'remarks' => 'Observation: Previously recorded note.',
        ]);

        Livewire::actingAs($user)->test(IdlingParkingReportBuilder::class)
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect(route('reports.show', $report));

        $this->assertSame('Observation: Previously recorded note.', $record->fresh()->remarks);
    }

    public function test_uploaded_evidence_is_attached_to_the_selected_event(): void
    {
        Storage::fake('public');
        $this->travelTo('2026-11-24 12:00:00');
        $user = User::factory()->create();
        $vehicle = Vehicle::factory()->create();
        $device = Device::factory()->create(['vehicle_id' => $vehicle->id]);
        $event = $this->createEvent($vehicle, $device, TelemetryEvent::TYPE_PARKING, '09:00:00', '10:00:00', 3600);

        $builder = Livewire::actingAs($user)->test(IdlingParkingReportBuilder::class, ['initialEventId' => $event->id])
            ->set('photos.'.$event->id, [UploadedFile::fake()->image('evidence.png')])
            ->call('save')
            ->assertHasNoErrors();

        $record = LongIdlingRecord::where('telemetry_event_id', $event->id)->firstOrFail();
        $this->assertCount(1, $record->getAllImages());
        Storage::disk('public')->assertExists($record->getAllImages()[0]);
        $export = new LongIdlingExport($record->report);
        $this->assertSame('Images', $export->headings()[15]);
        $this->assertSame(1, $export->collection()->first()['image_count']);
        $builder->assertRedirect(route('reports.show', $record->report_id));
    }

    public function test_completed_report_rejects_new_events_and_saving(): void
    {
        $this->travelTo('2026-11-24 12:00:00');
        $user = User::factory()->create();
        $vehicle = Vehicle::factory()->create();
        $device = Device::factory()->create(['vehicle_id' => $vehicle->id]);
        $event = $this->createEvent($vehicle, $device, TelemetryEvent::TYPE_IDLING, '09:00:00', '09:30:00', 1800);
        Report::create(['report_type' => 'idling_parking', 'report_date' => '2026-11-24', 'status' => 'completed', 'created_by' => $user->id]);

        $builder = Livewire::actingAs($user)->test(IdlingParkingReportBuilder::class)
            ->set('selectedVehicleId', $vehicle->id)
            ->set('selectedEventId', $event->id)
            ->call('addSelectedEvent')
            ->assertHasErrors(['reportDate'])
            ->assertSet('rows', []);
    }

    public function test_events_from_multiple_dates_and_overnight_end_are_saved_in_one_report(): void
    {
        $this->travelTo('2026-11-24 12:00:00');
        $user = User::factory()->create();
        $vehicle = Vehicle::factory()->create();
        $device = Device::factory()->create(['vehicle_id' => $vehicle->id]);
        $firstEvent = $this->createEvent($vehicle, $device, TelemetryEvent::TYPE_IDLING, '23:30:00', '00:15:00', 2700, '2026-11-23', '2026-11-24');
        $secondEvent = $this->createEvent($vehicle, $device, TelemetryEvent::TYPE_PARKING, '13:00:00', '14:00:00', 3600);

        $builder = Livewire::actingAs($user)->test(IdlingParkingReportBuilder::class)
            ->set('reportDate', '2026-11-23')
            ->set('endDate', '2026-11-24')
            ->set('selectedVehicleId', $vehicle->id)
            ->assertSee('Nov 23, 2026')
            ->assertSee('Nov 24, 2026')
            ->set('selectedEventId', $firstEvent->id)
            ->call('addSelectedEvent')
            ->set('selectedEventId', $secondEvent->id)
            ->call('addSelectedEvent');

        $this->assertSame('11:30 PM', $builder->get('rows')[$firstEvent->id]['start_time']);
        $this->assertSame('12:15 AM', $builder->get('rows')[$firstEvent->id]['end_time']);
        $this->assertSame('2026-11-24', $builder->get('rows')[$firstEvent->id]['end_date']);

        $builder->call('save')
            ->assertHasNoErrors();

        $report = Report::where('report_type', 'idling_parking')->firstOrFail();
        $this->assertSame('2026-11-23', $report->report_date->toDateString());
        $this->assertSame('2026-11-24', $report->end_date->toDateString());
        $this->assertSame(2, $report->longIdlingRecords()->count());
        $this->assertSame('2026-11-23', $report->longIdlingRecords->first()->event_date->toDateString());
        $this->assertSame('2026-11-24', $report->longIdlingRecords->first()->event_end_date->toDateString());
        $this->assertSame('2026-11-24', $report->longIdlingRecords->last()->event_date->toDateString());

        $export = new LongIdlingExport($report);
        $this->assertSame('2026-11-23', $export->collection()->first()['date']);
        $this->assertSame('11:30 PM', $export->collection()->first()['start_time']);

        $this->actingAs($user)->get(route('reports.show', $report))
            ->assertOk()
            ->assertSee('November 23, 2026')
            ->assertSee('November 24, 2026')
            ->assertSee('11:30 PM')
            ->assertSee('12:15 AM');

        $this->get(route('reports.generatePdf', $report))->assertOk();
        $this->get(route('reports.exportExcel', $report))->assertOk();
    }

    public function test_end_date_must_not_precede_start_date(): void
    {
        $this->travelTo('2026-11-24 12:00:00');
        $user = User::factory()->create();

        Livewire::actingAs($user)->test(IdlingParkingReportBuilder::class)
            ->set('reportDate', '2026-11-24')
            ->set('endDate', '2026-11-23')
            ->call('save')
            ->assertHasErrors(['endDate']);
    }

    public function test_date_range_picker_applies_a_multi_day_or_single_day_selection(): void
    {
        $this->travelTo('2026-11-24 12:00:00');
        $user = User::factory()->create();
        $vehicle = Vehicle::factory()->create();
        $device = Device::factory()->create(['vehicle_id' => $vehicle->id]);
        $olderEvent = $this->createEvent($vehicle, $device, TelemetryEvent::TYPE_IDLING, '09:00:00', '09:30:00', 1800, '2026-11-20', '2026-11-20');
        $newerEvent = $this->createEvent($vehicle, $device, TelemetryEvent::TYPE_PARKING, '10:00:00', '11:00:00', 3600);

        $builder = Livewire::actingAs($user)->test(IdlingParkingReportBuilder::class)
            ->set('selectedVehicleId', $vehicle->id)
            ->call('setDateRange', '2026-11-20', '2026-11-24')
            ->assertSet('reportDate', '2026-11-20')
            ->assertSet('endDate', '2026-11-24');

        $this->assertSame([$newerEvent->id, $olderEvent->id], $builder->viewData('availableEvents')->pluck('id')->all());

        $builder->call('setDateRange', '2026-11-20', '2026-11-20')
            ->assertSet('endDate', '2026-11-20');
        $this->assertSame([$olderEvent->id], $builder->viewData('availableEvents')->pluck('id')->all());

        $builder->call('setDateRange', '2026-11-24', '2026-11-20')->assertHasErrors(['endDate']);
    }

    public function test_expanding_the_range_after_adding_an_event_keeps_the_row_and_allows_other_dates(): void
    {
        $this->travelTo('2026-11-24 12:00:00');
        $user = User::factory()->create();
        $vehicle = Vehicle::factory()->create();
        $device = Device::factory()->create(['vehicle_id' => $vehicle->id]);
        $firstEvent = $this->createEvent($vehicle, $device, TelemetryEvent::TYPE_IDLING, '09:00:00', '09:30:00', 1800);
        $earlierEvent = $this->createEvent($vehicle, $device, TelemetryEvent::TYPE_PARKING, '10:00:00', '11:00:00', 3600, '2026-11-20', '2026-11-20');

        $builder = Livewire::actingAs($user)->test(IdlingParkingReportBuilder::class)
            ->set('selectedVehicleId', $vehicle->id)
            ->call('addEvent', $firstEvent->id)
            ->call('setDateRange', '2026-11-20', '2026-11-24')
            ->assertHasNoErrors()
            ->assertSet('rows.'.$firstEvent->id.'.date', '2026-11-24')
            ->call('addEvent', $earlierEvent->id)
            ->assertSet('rows.'.$earlierEvent->id.'.date', '2026-11-20')
            ->call('save')
            ->assertHasNoErrors();

        $report = Report::where('report_type', 'idling_parking')->firstOrFail();
        $this->assertSame('2026-11-20', $report->report_date->toDateString());
        $this->assertSame('2026-11-24', $report->end_date->toDateString());
        $this->assertSame(2, $report->longIdlingRecords()->count());
        $builder->assertRedirect(route('reports.show', $report));
    }

    public function test_choosing_a_different_date_expands_the_report_range_around_added_events(): void
    {
        $this->travelTo('2026-11-24 12:00:00');
        $user = User::factory()->create();
        $vehicle = Vehicle::factory()->create();
        $device = Device::factory()->create(['vehicle_id' => $vehicle->id]);
        $event = $this->createEvent($vehicle, $device, TelemetryEvent::TYPE_IDLING, '09:00:00', '09:30:00', 1800);

        $builder = Livewire::actingAs($user)->test(IdlingParkingReportBuilder::class)
            ->set('selectedVehicleId', $vehicle->id)
            ->call('addEvent', $event->id)
            ->call('setDateRange', '2026-11-20', '2026-11-23')
            ->assertHasNoErrors()
            ->assertSet('reportDate', '2026-11-20')
            ->assertSet('endDate', '2026-11-24')
            ->assertSet('rows.'.$event->id.'.date', '2026-11-24')
            ->call('setDateRange', '2026-11-25', '2026-11-26')
            ->assertHasNoErrors()
            ->assertSet('reportDate', '2026-11-24')
            ->assertSet('endDate', '2026-11-26')
            ->assertSet('rows.'.$event->id.'.date', '2026-11-24')
            ->assertSee('The report range expands automatically to keep your added events.')
            ->call('save')
            ->assertHasNoErrors();

        $report = Report::where('report_type', 'idling_parking')->firstOrFail();
        $this->assertSame('2026-11-24', $report->report_date->toDateString());
        $this->assertSame('2026-11-26', $report->end_date->toDateString());
        $this->assertSame(1, $report->longIdlingRecords()->count());
        $builder->assertRedirect(route('reports.show', $report));
    }

    public function test_extending_a_saved_report_to_an_earlier_start_keeps_its_identity(): void
    {
        $this->travelTo('2026-11-24 12:00:00');
        $user = User::factory()->create();
        $vehicle = Vehicle::factory()->create();
        $device = Device::factory()->create(['vehicle_id' => $vehicle->id]);
        $event = $this->createEvent($vehicle, $device, TelemetryEvent::TYPE_IDLING, '09:00:00', '09:30:00', 1800);
        $report = Report::create(['report_type' => 'idling_parking', 'report_date' => '2026-11-24', 'status' => 'draft', 'created_by' => $user->id]);
        LongIdlingRecord::create([
            'report_id' => $report->id,
            'telemetry_event_id' => $event->id,
            'device_name' => 'GPS-1',
            'imei' => $event->imei,
            'model' => 'Model 1',
            'driver_name' => 'Verified Driver',
            'state' => 'Idling',
        ]);

        Livewire::actingAs($user)->test(IdlingParkingReportBuilder::class)
            ->call('setDateRange', '2026-11-20', '2026-11-24')
            ->assertSet('rows.'.$event->id.'.date', '2026-11-24')
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect(route('reports.show', $report));

        $this->assertSame(1, Report::count());
        $this->assertSame('2026-11-20', $report->fresh()->report_date->toDateString());
        $this->assertSame('2026-11-24', $report->fresh()->end_date->toDateString());
        $this->assertDatabaseHas('long_idling_records', ['report_id' => $report->id, 'telemetry_event_id' => $event->id]);
    }

    public function test_moving_a_saved_report_to_an_occupied_start_date_shows_a_validation_error(): void
    {
        $this->travelTo('2026-11-24 12:00:00');
        $user = User::factory()->create();
        $vehicle = Vehicle::factory()->create();
        $device = Device::factory()->create(['vehicle_id' => $vehicle->id]);
        $event = $this->createEvent($vehicle, $device, TelemetryEvent::TYPE_IDLING, '09:00:00', '09:30:00', 1800);
        $report = Report::create(['report_type' => 'idling_parking', 'report_date' => '2026-11-24', 'status' => 'draft', 'created_by' => $user->id]);
        Report::create(['report_type' => 'idling_parking', 'report_date' => '2026-11-20', 'status' => 'draft', 'created_by' => $user->id]);
        LongIdlingRecord::create([
            'report_id' => $report->id,
            'telemetry_event_id' => $event->id,
            'device_name' => 'GPS-1',
            'imei' => $event->imei,
            'model' => 'Model 1',
            'driver_name' => 'Verified Driver',
            'state' => 'Idling',
        ]);

        Livewire::actingAs($user)->test(IdlingParkingReportBuilder::class)
            ->call('setDateRange', '2026-11-20', '2026-11-24')
            ->call('save')
            ->assertHasErrors(['reportDate'])
            ->assertSee('You already have a report starting on this date.');

        $this->assertSame('2026-11-24', $report->fresh()->report_date->toDateString());
        $this->assertSame(2, Report::count());
    }

    public function test_duration_filter_and_sort_prioritize_the_longest_stops(): void
    {
        $this->travelTo('2026-11-24 04:00:00');
        $user = User::factory()->create();
        $vehicle = Vehicle::factory()->create();
        $device = Device::factory()->create(['vehicle_id' => $vehicle->id]);
        $shortStop = $this->createEvent($vehicle, $device, TelemetryEvent::TYPE_IDLING, '08:00:00', '08:05:00', 300);
        $longStop = $this->createEvent($vehicle, $device, TelemetryEvent::TYPE_PARKING, '09:00:00', '10:00:00', 3600);
        $newerStop = $this->createEvent($vehicle, $device, TelemetryEvent::TYPE_IDLING, '11:00:00', '11:20:00', 1200);
        $ongoingStop = $this->createEvent($vehicle, $device, TelemetryEvent::TYPE_PARKING, '07:00:00', '07:01:00', 0);
        $ongoingStop->update(['is_ongoing' => true, 'end_time' => null]);

        $builder = Livewire::actingAs($user)->test(IdlingParkingReportBuilder::class)
            ->set('selectedVehicleId', $vehicle->id)
            ->set('minimumMinutes', 15);

        $this->assertSame([$ongoingStop->id, $longStop->id, $newerStop->id], $builder->viewData('availableEvents')->pluck('id')->all());

        $builder->set('durationSort', 'newest');
        $this->assertSame([$newerStop->id, $longStop->id, $ongoingStop->id], $builder->viewData('availableEvents')->pluck('id')->all());

        $builder->call('addEvent', $ongoingStop->id)->assertSet('rows.'.$ongoingStop->id.'.stay_time', '05:00:00');

        $builder->set('minimumMinutes', 360)->assertSee('No events meet the minimum stay')->assertSee('Any duration');
        $this->assertSame([], $builder->viewData('availableEvents')->pluck('id')->all());
    }

    public function test_saved_report_page_shows_each_event_and_its_evidence(): void
    {
        $this->travelTo('2026-11-24 12:00:00');
        $user = User::factory()->create();
        $vehicle = Vehicle::factory()->create();
        $device = Device::factory()->create(['vehicle_id' => $vehicle->id]);
        $event = $this->createEvent($vehicle, $device, TelemetryEvent::TYPE_PARKING, '09:00:00', '10:00:00', 3600);
        $report = Report::create(['report_type' => 'idling_parking', 'report_date' => '2026-11-24', 'status' => 'draft', 'created_by' => $user->id]);
        LongIdlingRecord::create([
            'report_id' => $report->id,
            'telemetry_event_id' => $event->id,
            'device_name' => 'BT 6 GPS',
            'imei' => $event->imei,
            'model' => 'Model 1',
            'driver_name' => 'Driver On Shift',
            'state' => 'Parking',
            'address' => 'Depot Gate',
            'remarks' => 'Observation: Vehicle stopped outside the approved assignment.',
        ]);

        $this->actingAs($user)->get(route('reports.show', $report))
            ->assertOk()
            ->assertSee('Recorded idling and parking events')
            ->assertSee('Driver On Shift')
            ->assertSee('Depot Gate')
            ->assertSee('Vehicle stopped outside the approved assignment.');
    }

    public function test_guest_cannot_open_the_report_builder(): void
    {
        $this->get(route('idling-parking.reports.builder'))->assertRedirect(route('login'));
    }

    public function test_adding_an_event_finds_its_location_name_from_gps(): void
    {
        Http::preventStrayRequests();
        Http::fake(['photon.komoot.io/reverse/*' => Http::response([
            'features' => [[
                'geometry' => ['coordinates' => [124.65123, 8.48123]],
                'properties' => ['name' => 'North Depot Gate', 'city' => 'Cagayan de Oro'],
            ]],
        ])]);
        $this->travelTo('2026-11-24 12:00:00');
        $user = User::factory()->create();
        $vehicle = Vehicle::factory()->create();
        $device = Device::factory()->create(['vehicle_id' => $vehicle->id]);
        $event = $this->createEvent($vehicle, $device, TelemetryEvent::TYPE_IDLING, '09:00:00', '09:30:00', 1800);
        $event->update(['address' => null]);

        $builder = Livewire::actingAs($user)->test(IdlingParkingReportBuilder::class)
            ->set('selectedVehicleId', $vehicle->id)
            ->assertSee('Find place name')
            ->call('addEvent', $event->id)
            ->assertSet('rows.'.$event->id.'.address', 'North Depot Gate, Cagayan de Oro')
            ->assertSee('North Depot Gate, Cagayan de Oro');

        $this->assertSame('North Depot Gate, Cagayan de Oro', $event->fresh()->address);
        Http::assertSentCount(1);

        $builder->call('save')
            ->assertHasNoErrors();
        $this->assertDatabaseHas('long_idling_records', ['telemetry_event_id' => $event->id, 'address' => 'North Depot Gate, Cagayan de Oro']);
    }

    public function test_manual_location_name_is_saved_when_gps_lookup_is_impossible(): void
    {
        Http::preventStrayRequests();
        $this->travelTo('2026-11-24 12:00:00');
        $user = User::factory()->create();
        $vehicle = Vehicle::factory()->create();
        $device = Device::factory()->create(['vehicle_id' => $vehicle->id]);
        $event = $this->createEvent($vehicle, $device, TelemetryEvent::TYPE_PARKING, '09:00:00', '10:00:00', 3600);
        $event->update(['address' => null, 'latitude' => null, 'longitude' => null]);

        $builder = Livewire::actingAs($user)->test(IdlingParkingReportBuilder::class)
            ->set('selectedVehicleId', $vehicle->id)
            ->assertSee('No GPS fix')
            ->call('addEvent', $event->id)
            ->assertSet('locationError', 'This event has no valid GPS fix. Enter a location name in the report row.')
            ->call('save')
            ->assertHasErrors(['rows.'.$event->id.'.address' => 'required'])
            ->assertSee('Enter a location name or use Find from GPS for each event.');

        $builder->set('rows.'.$event->id.'.address', 'East Warehouse')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('East Warehouse', $event->fresh()->address);
        $this->assertDatabaseHas('long_idling_records', ['telemetry_event_id' => $event->id, 'address' => 'East Warehouse']);
        Http::assertNothingSent();
    }

    public function test_known_fleet_site_name_is_used_without_an_external_lookup(): void
    {
        Http::preventStrayRequests();
        $this->travelTo('2026-11-24 12:00:00');
        $user = User::factory()->create();
        $vehicle = Vehicle::factory()->create();
        $device = Device::factory()->create(['vehicle_id' => $vehicle->id]);
        Location::factory()->inactive()->create(['official_name' => 'Closed Depot', 'latitude' => 8.48123, 'longitude' => 124.65123]);
        Location::factory()->active()->create(['official_name' => 'North Depot', 'latitude' => 8.4813, 'longitude' => 124.65123]);
        $event = $this->createEvent($vehicle, $device, TelemetryEvent::TYPE_PARKING, '09:00:00', '10:00:00', 3600);
        $event->update(['address' => null]);

        Livewire::actingAs($user)->test(IdlingParkingReportBuilder::class)
            ->set('selectedVehicleId', $vehicle->id)
            ->call('addEvent', $event->id)
            ->assertSet('rows.'.$event->id.'.address', 'North Depot');

        $this->assertSame('North Depot', $event->fresh()->address);
        Http::assertNothingSent();
    }

    private function createEvent(Vehicle $vehicle, Device $device, string $type, string $start, string $end, int $seconds, string $startDate = '2026-11-24', string $endDate = '2026-11-24'): TelemetryEvent
    {
        return TelemetryEvent::create([
            'vehicle_id' => $vehicle->id,
            'device_id' => $device->id,
            'imei' => $device->imei,
            'event_type' => $type,
            'start_time' => Carbon::parse($startDate.' '.$start, 'Asia/Manila')->setTimezone('UTC'),
            'end_time' => Carbon::parse($endDate.' '.$end, 'Asia/Manila')->setTimezone('UTC'),
            'duration_seconds' => $seconds,
            'latitude' => 8.48123,
            'longitude' => 124.65123,
            'address' => 'Depot Gate',
            'is_ongoing' => false,
            'source' => TelemetryEvent::SOURCE_TRACK_RECONSTRUCTION,
        ]);
    }
}
