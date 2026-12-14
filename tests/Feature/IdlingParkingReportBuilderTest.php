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
use Barryvdh\DomPDF\Facade\Pdf;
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

    public function test_company_report_syncs_an_unpaired_tracksolid_device_and_reopens_its_manual_stop(): void
    {
        Storage::fake('public');
        $this->travelTo('2026-12-14 12:00:00');
        $user = User::factory()->create();
        $imei = '860000000003931';
        $this->mock(TrackSolidApiService::class)
            ->shouldReceive('getDeviceList')
            ->once()
            ->andReturn([['imei' => $imei, 'deviceName' => 'KBJ-9042', 'mcType' => 'X3', 'deviceGroup' => 'Default group']]);

        $builder = Livewire::actingAs($user)->withQueryParams(['mode' => 'company'])->test(IdlingParkingReportBuilder::class)
            ->set('focusDriverName', 'Aaron Guimare')
            ->set('deviceLookup', 'KBJ-9042')
            ->call('syncTrackSolidDevice')
            ->assertHasNoErrors()
            ->assertSee('KBJ-9042');

        $device = Device::query()->where('imei', $imei)->firstOrFail();
        $this->assertSame($user->id, $device->created_by);
        $this->assertNull($device->vehicle_id);
        $builder->assertSet('selectedDeviceId', $device->id);
        $rowKey = array_key_first($builder->get('rows'));
        $builder->assertSet('rows.'.$rowKey.'.device_id', $device->id)
            ->set('rows.'.$rowKey.'.state', 'Parking')
            ->set('rows.'.$rowKey.'.start_at', '2026-12-14T09:00:00')
            ->set('rows.'.$rowKey.'.end_at', '2026-12-14T10:00:00')
            ->set('rows.'.$rowKey.'.address', 'Depot Gate')
            ->set('rows.'.$rowKey.'.latitude', 8.372976)
            ->set('rows.'.$rowKey.'.longitude', 124.698818)
            ->set('photos.'.$rowKey, [UploadedFile::fake()->image('site.png')])
            ->call('save')
            ->assertHasNoErrors();

        $report = Report::query()->where('report_type', 'company_issued_vehicle')->firstOrFail();
        $record = $report->longIdlingRecords()->firstOrFail();
        $this->assertNull($record->vehicle_id);
        $this->assertSame($imei, $record->imei);
        $this->assertSame('KBJ-9042', $record->device_name);
        $this->assertSame('Aaron Guimare', $record->driver_name);

        Livewire::actingAs($user)->withQueryParams(['report_id' => $report->id])->test(IdlingParkingReportBuilder::class)
            ->assertSet('rows.manual_record_'.$record->id.'.device_id', $device->id)
            ->set('rows.manual_record_'.$record->id.'.address', 'Updated Depot Gate')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('Updated Depot Gate', $record->fresh()->address);
    }

    public function test_company_report_cannot_sync_a_device_missing_from_tracksolid(): void
    {
        $user = User::factory()->create();
        $this->mock(TrackSolidApiService::class)
            ->shouldReceive('getDeviceList')
            ->once()
            ->andReturn([]);

        Livewire::actingAs($user)->withQueryParams(['mode' => 'company'])->test(IdlingParkingReportBuilder::class)
            ->set('deviceLookup', 'KBJ-9042')
            ->call('syncTrackSolidDevice')
            ->assertHasErrors(['deviceLookup']);

        $this->assertSame(0, Device::query()->count());
    }

    public function test_company_report_saves_manual_stops_for_two_different_unpaired_devices(): void
    {
        Storage::fake('public');
        $this->travelTo('2026-12-14 12:00:00');
        $user = User::factory()->create();
        $firstDevice = Device::factory()->create(['created_by' => $user->id, 'vehicle_id' => null, 'device_name' => 'KBJ-9042']);
        $secondDevice = Device::factory()->create(['created_by' => $user->id, 'vehicle_id' => null, 'device_name' => 'CG KDD-599']);

        $builder = Livewire::actingAs($user)->withQueryParams(['mode' => 'company'])->test(IdlingParkingReportBuilder::class)
            ->set('focusDriverName', 'Aaron Guimare')
            ->call('selectVehicle', 'device:'.$firstDevice->id)
            ->call('selectVehicle', 'device:'.$secondDevice->id)
            ->assertCount('rows', 2);

        foreach (array_keys($builder->get('rows')) as $index => $rowKey) {
            $builder->set('rows.'.$rowKey.'.state', 'Parking')
                ->set('rows.'.$rowKey.'.start_at', $index === 0 ? '2026-12-14T09:00:00' : '2026-12-14T11:00:00')
                ->set('rows.'.$rowKey.'.end_at', $index === 0 ? '2026-12-14T10:00:00' : '2026-12-14T12:00:00')
                ->set('rows.'.$rowKey.'.address', 'Depot Gate')
                ->set('rows.'.$rowKey.'.latitude', 8.372976)
                ->set('rows.'.$rowKey.'.longitude', 124.698818)
                ->set('photos.'.$rowKey, [UploadedFile::fake()->image('site-'.$index.'.png')]);
        }

        $builder->call('save')->assertHasNoErrors();

        $report = Report::query()->where('report_type', 'company_issued_vehicle')->firstOrFail();
        $this->assertSame(['KBJ-9042', 'CG KDD-599'], $report->longIdlingRecords()->pluck('device_name')->all());
    }

    public function test_existing_unpaired_device_remains_selectable_only_by_its_owner(): void
    {
        $owner = User::factory()->create();
        $otherUser = User::factory()->create();
        $device = Device::factory()->create([
            'created_by' => $owner->id,
            'vehicle_id' => null,
            'device_name' => 'KBJ-9042',
        ]);

        Livewire::actingAs($owner)->withQueryParams(['mode' => 'company'])->test(IdlingParkingReportBuilder::class)
            ->assertSee('KBJ-9042')
            ->call('selectVehicle', 'device:'.$device->id)
            ->assertSet('selectedDeviceId', $device->id)
            ->assertCount('rows', 1);

        $otherBuilder = Livewire::actingAs($otherUser)->withQueryParams(['mode' => 'company'])->test(IdlingParkingReportBuilder::class);
        $this->assertStringNotContainsString('value="device:'.$device->id.'"', $otherBuilder->html());
        $otherBuilder->call('selectVehicle', 'device:'.$device->id)
            ->assertSet('selectedDeviceId', null)
            ->assertCount('rows', 0);
    }

    public function test_saved_second_manual_stop_can_be_corrected_to_another_synced_device(): void
    {
        Storage::fake('public');
        $this->travelTo('2026-12-14 12:00:00');
        $user = User::factory()->create();
        $firstDevice = Device::factory()->create(['created_by' => $user->id, 'vehicle_id' => null, 'device_name' => 'BT-06 GPS']);
        $correctDevice = Device::factory()->create(['created_by' => $user->id, 'vehicle_id' => null, 'device_name' => 'KBJ-9042']);
        $wrongDevice = Device::factory()->create(['created_by' => $user->id, 'vehicle_id' => null, 'device_name' => 'CG KDD-599']);
        $report = Report::create([
            'report_type' => 'company_issued_vehicle',
            'report_date' => '2026-12-06',
            'end_date' => '2026-12-06',
            'driver_focus_name' => 'Aaron Guimare',
            'driver_focus_key' => 'aaron guimare',
            'status' => 'draft',
            'created_by' => $user->id,
        ]);
        $image = UploadedFile::fake()->image('site.png')->store('report-evidence', 'public');
        foreach ([$firstDevice, $wrongDevice] as $index => $device) {
            $record = LongIdlingRecord::create([
                'report_id' => $report->id,
                'device_name' => $device->device_name,
                'imei' => $device->imei,
                'model' => $device->model,
                'driver_name' => 'Aaron Guimare',
                'state' => 'Parking',
                'event_date' => '2026-12-06',
                'event_end_date' => '2026-12-06',
                'start_time' => $index === 0 ? '09:00:00' : '15:47:58',
                'end_time' => $index === 0 ? '10:00:00' : '19:50:27',
                'stay_time' => $index === 0 ? '01:00:00' : '04:02:29',
                'latitude' => 8.500592,
                'longitude' => 124.640053,
                'address' => 'C-ONE Badminton Courts',
                'images' => [$image],
                'sort_order' => $index,
            ]);
            if ($index === 1) {
                $secondRecord = $record;
            }
        }

        $builder = Livewire::actingAs($user)->withQueryParams(['report_id' => $report->id])->test(IdlingParkingReportBuilder::class)
            ->assertSee('CG KDD-599');
        $this->assertStringContainsString('id="manual-vehicle-device-manual_record_'.$secondRecord->id.'"', $builder->html());
        $builder->call('changeManualRowVehicleDevice', 'manual_record_'.$secondRecord->id, 'device:'.$correctDevice->id)
            ->assertSet('rows.manual_record_'.$secondRecord->id.'.device_name', 'KBJ-9042')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(2, $report->longIdlingRecords()->count());
        $this->assertSame('BT-06 GPS', $report->longIdlingRecords()->firstOrFail()->device_name);
        $this->assertSame('KBJ-9042', $secondRecord->fresh()->device_name);
        $this->assertSame($correctDevice->imei, $secondRecord->fresh()->imei);
        $this->assertSame('04:02:29', $secondRecord->fresh()->stay_time);

        Livewire::actingAs($user)->withQueryParams(['report_id' => $report->id])->test(IdlingParkingReportBuilder::class)
            ->assertSet('rows.manual_record_'.$secondRecord->id.'.device_id', $correctDevice->id)
            ->assertSee('KBJ-9042');
    }

    public function test_manual_stop_cannot_be_changed_to_another_users_device(): void
    {
        $user = User::factory()->create();
        $otherDevice = Device::factory()->create(['device_name' => 'Private Device', 'vehicle_id' => null]);
        $ownDevice = Device::factory()->create(['created_by' => $user->id, 'vehicle_id' => null, 'device_name' => 'KBJ-9042']);

        $builder = Livewire::actingAs($user)->withQueryParams(['mode' => 'company'])->test(IdlingParkingReportBuilder::class)
            ->call('selectVehicle', 'device:'.$ownDevice->id);
        $rowKey = array_key_first($builder->get('rows'));

        $builder->call('changeManualRowVehicleDevice', $rowKey, 'device:'.$otherDevice->id)
            ->assertHasErrors(['rows.'.$rowKey.'.vehicle_device'])
            ->assertSet('rows.'.$rowKey.'.device_id', $ownDevice->id);
    }

    public function test_saved_manual_stop_can_change_to_a_vehicle_without_carrying_the_old_imei(): void
    {
        $this->travelTo('2026-12-14 12:00:00');
        $user = User::factory()->create();
        $device = Device::factory()->create(['created_by' => $user->id, 'vehicle_id' => null, 'device_name' => 'CG KDD-599']);
        $vehicle = Vehicle::factory()->create(['created_by' => $user->id, 'equipment_code' => 'BT-06']);
        $report = Report::create(['report_type' => 'idling_parking', 'report_date' => '2026-12-14', 'status' => 'draft', 'created_by' => $user->id]);
        $record = LongIdlingRecord::create([
            'report_id' => $report->id,
            'device_name' => $device->device_name,
            'imei' => $device->imei,
            'model' => $device->model,
            'driver_name' => 'Aaron Guimare',
            'state' => 'Parking',
            'event_date' => '2026-12-14',
            'event_end_date' => '2026-12-14',
            'start_time' => '09:00:00',
            'end_time' => '10:00:00',
            'stay_time' => '01:00:00',
            'address' => 'Depot Gate',
        ]);

        Livewire::actingAs($user)->withQueryParams(['report_id' => $report->id])->test(IdlingParkingReportBuilder::class)
            ->call('changeManualRowVehicleDevice', 'manual_record_'.$record->id, 'vehicle:'.$vehicle->id)
            ->assertSet('rows.manual_record_'.$record->id.'.vehicle_id', $vehicle->id)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame($vehicle->id, $record->fresh()->vehicle_id);
        $this->assertSame('BT-06', $record->fresh()->device_name);
        $this->assertSame('', $record->fresh()->imei);
    }

    public function test_company_report_stop_driver_name_is_editable_and_updates_all_stops(): void
    {
        $this->travelTo('2026-11-24 12:00:00');
        $user = User::factory()->create();
        $vehicle = Vehicle::factory()->create();
        $device = Device::factory()->create(['vehicle_id' => $vehicle->id]);
        $firstEvent = $this->createEvent($vehicle, $device, TelemetryEvent::TYPE_PARKING, '09:00:00', '10:00:00', 3600);
        $secondEvent = $this->createEvent($vehicle, $device, TelemetryEvent::TYPE_IDLING, '11:00:00', '11:30:00', 1800);

        $builder = Livewire::actingAs($user)->withQueryParams(['mode' => 'company'])->test(IdlingParkingReportBuilder::class)
            ->set('selectedVehicleId', $vehicle->id)
            ->call('addEvent', $firstEvent->id)
            ->call('addEvent', $secondEvent->id);

        $this->assertSame(1, preg_match('/<input id="incident-driver-'.$firstEvent->id.'"[^>]*wire:model.live.debounce.300ms="focusDriverName"[^>]*>/', $builder->html(), $matches));
        $this->assertStringNotContainsString('readonly', $matches[0]);

        $builder->set('focusDriverName', 'Driver On Shift')
            ->assertSet('rows.'.$firstEvent->id.'.driver_name', 'Driver On Shift')
            ->assertSet('rows.'.$secondEvent->id.'.driver_name', 'Driver On Shift');
    }

    public function test_company_issued_vehicle_report_requires_site_evidence_and_exports_stop_details(): void
    {
        Storage::fake('public');
        $this->travelTo('2026-11-24 12:00:00');
        $user = User::factory()->create();
        $vehicle = Vehicle::factory()->create(['operator_driver' => 'Assigned Driver']);
        $device = Device::factory()->create(['vehicle_id' => $vehicle->id]);
        $event = $this->createEvent($vehicle, $device, TelemetryEvent::TYPE_PARKING, '09:00:00', '10:00:00', 3600);

        $builder = Livewire::actingAs($user)->withQueryParams(['mode' => 'company'])->test(IdlingParkingReportBuilder::class)
            ->assertSet('mode', 'company')
            ->assertSee('Company Issued Vehicle Idling & Parked Report')
            ->set('focusDriverName', 'Assigned Driver')
            ->set('selectedVehicleId', $vehicle->id)
            ->call('addEvent', $event->id)
            ->call('save')
            ->assertHasErrors(['photos.'.$event->id]);

        $this->assertSame(0, Report::count());

        $builder->set('photos.'.$event->id, [UploadedFile::fake()->image('site.png')])
            ->call('save')
            ->assertHasNoErrors();

        $report = Report::where('report_type', 'company_issued_vehicle')->firstOrFail();
        $record = $report->longIdlingRecords()->firstOrFail();
        $this->assertSame('Assigned Driver', $report->driver_focus_name);
        $this->assertSame('01:00:00', $record->reportingStayTime());
        $this->assertCount(1, $record->getAllImages());
        $this->assertSame('2026-11-24', (new LongIdlingExport($report))->collection()->first()['date']);
        $this->actingAs($user)->get(route('reports.index'))->assertOk()->assertSee('Company Issued Vehicle Idling &amp; Parking', false);
        $this->get(route('reports.show', $report))->assertOk()->assertSee('9:00 AM')->assertSee('01:00:00')->assertSee('Depot Gate');
        $this->get(route('reports.generatePdf', $report))->assertOk()->assertHeader('content-disposition', 'attachment; filename=Company-Issued-Vehicle-Idling-Parking-Report-2026-11-24-Driver-assigned-driver.pdf');
        $pdfHtml = view('pdf.idling-parking-incident-report', ['report' => $report->load('longIdlingRecords')])->render();
        $this->assertStringContainsString('Company Issued Vehicle Idling &amp; Parking Report', $pdfHtml);
        $this->assertStringContainsString('Report date', $pdfHtml);
        $this->assertStringContainsString('Event Timing &amp; Duration', $pdfHtml);
        $this->assertStringContainsString('Geolocation &amp; Visual Site Evidence', $pdfHtml);
        Livewire::actingAs($user)->withQueryParams(['report_id' => $report->id])->test(IdlingParkingReportBuilder::class)
            ->assertSet('mode', 'company')
            ->assertSet('rows.'.$event->id.'.driver_name', 'Assigned Driver')
            ->call('save')
            ->assertHasNoErrors();

        Livewire::actingAs($user)->withQueryParams(['report_id' => $report->id])->test(IdlingParkingReportBuilder::class)
            ->call('removeSavedImage', (string) $event->id, 0)
            ->call('save')
            ->assertHasErrors(['photos.'.$event->id]);
    }

    public function test_company_issued_vehicle_report_requires_location_and_allows_multiple_vehicles(): void
    {
        Storage::fake('public');
        $this->travelTo('2026-11-24 12:00:00');
        $user = User::factory()->create();
        $firstVehicle = Vehicle::factory()->create();
        $secondVehicle = Vehicle::factory()->create();
        $firstEvent = $this->createEvent($firstVehicle, Device::factory()->create(['vehicle_id' => $firstVehicle->id]), TelemetryEvent::TYPE_IDLING, '09:00:00', '09:30:00', 1800);
        $secondEvent = $this->createEvent($secondVehicle, Device::factory()->create(['vehicle_id' => $secondVehicle->id]), TelemetryEvent::TYPE_PARKING, '10:00:00', '11:00:00', 3600);

        $builder = Livewire::actingAs($user)->withQueryParams(['mode' => 'company'])->test(IdlingParkingReportBuilder::class)
            ->set('focusDriverName', 'Assigned Driver')
            ->set('selectedVehicleId', $firstVehicle->id)
            ->call('addEvent', $firstEvent->id)
            ->set('rows.'.$firstEvent->id.'.latitude', null)
            ->set('rows.'.$firstEvent->id.'.longitude', null)
            ->set('photos.'.$firstEvent->id, [UploadedFile::fake()->image('first.png')])
            ->call('save')
            ->assertHasErrors(['rows.'.$firstEvent->id.'.location_url']);

        $builder->set('rows.'.$firstEvent->id.'.location_url', 'https://maps.example.com/stop')
            ->set('selectedVehicleId', $secondVehicle->id)
            ->call('addEvent', $secondEvent->id)
            ->assertSet('rows.'.$secondEvent->id.'.vehicle_id', $secondVehicle->id);

        $builder->set('photos.'.$secondEvent->id, [UploadedFile::fake()->image('second.png')])
            ->set('rows.'.$secondEvent->id.'.vehicle_id', $firstVehicle->id)
            ->call('save')
            ->assertHasErrors(['rows']);

        $builder->set('rows.'.$secondEvent->id.'.vehicle_id', $secondVehicle->id)
            ->call('save')
            ->assertHasNoErrors();

        $report = Report::query()->where('report_type', 'company_issued_vehicle')->firstOrFail();
        $this->assertSame(2, $report->longIdlingRecords()->count());
        $this->assertSame([$firstVehicle->id, $secondVehicle->id], $report->longIdlingRecords()->pluck('vehicle_id')->all());
    }

    public function test_company_issued_vehicle_manual_stop_records_exact_timing_and_site_evidence(): void
    {
        Storage::fake('public');
        $this->travelTo('2026-11-24 12:00:00');
        $user = User::factory()->create();
        $vehicle = Vehicle::factory()->create();
        $builder = Livewire::actingAs($user)->withQueryParams(['mode' => 'company'])->test(IdlingParkingReportBuilder::class)
            ->set('focusDriverName', 'Assigned Driver')
            ->set('selectedVehicleId', $vehicle->id)
            ->call('addManualRow');
        $rowKey = array_key_first($builder->get('rows'));

        $builder->set('rows.'.$rowKey.'.state', 'Parking')
            ->set('rows.'.$rowKey.'.start_at', '2026-11-24T09:00:00')
            ->set('rows.'.$rowKey.'.end_at', '2026-11-24T09:17:35')
            ->set('rows.'.$rowKey.'.address', 'East Warehouse')
            ->set('rows.'.$rowKey.'.latitude', 8.472287)
            ->set('rows.'.$rowKey.'.longitude', 124.654321)
            ->set('photos.'.$rowKey, [UploadedFile::fake()->image('site.png')])
            ->call('save')
            ->assertHasNoErrors();

        $report = Report::where('report_type', 'company_issued_vehicle')->firstOrFail();
        $record = $report->longIdlingRecords()->firstOrFail();
        $this->assertSame('00:17:35', $record->stay_time);
        $this->assertSame('2026-11-24', $record->event_date->toDateString());
        $this->assertSame('Manual entry (not verified by GPS).', $record->remarks);
        $this->assertCount(1, $record->getAllImages());
    }

    public function test_company_report_reopens_manual_stop_for_same_vehicle_without_a_linked_gps_device(): void
    {
        Storage::fake('public');
        $this->travelTo('2026-11-24 12:00:00');
        $user = User::factory()->create();
        $vehicle = Vehicle::factory()->create();
        $device = Device::factory()->create();
        $event = $this->createEvent($vehicle, $device, TelemetryEvent::TYPE_PARKING, '09:00:00', '09:30:00', 1800);

        $builder = Livewire::actingAs($user)->withQueryParams(['mode' => 'company'])->test(IdlingParkingReportBuilder::class)
            ->set('focusDriverName', 'Assigned Driver')
            ->set('selectedVehicleId', $vehicle->id)
            ->call('addEvent', $event->id)
            ->set('photos.'.$event->id, [UploadedFile::fake()->image('gps.png')])
            ->call('addManualRow');
        $manualKey = array_key_last($builder->get('rows'));
        $builder->set('rows.'.$manualKey.'.state', 'Idling')
            ->set('rows.'.$manualKey.'.start_at', '2026-11-24T10:00:00')
            ->set('rows.'.$manualKey.'.end_at', '2026-11-24T10:17:00')
            ->set('rows.'.$manualKey.'.address', 'East Warehouse')
            ->set('rows.'.$manualKey.'.latitude', 8.472287)
            ->set('rows.'.$manualKey.'.longitude', 124.654321)
            ->set('photos.'.$manualKey, [UploadedFile::fake()->image('manual.png')])
            ->call('save')
            ->assertHasNoErrors();

        $report = Report::where('report_type', 'company_issued_vehicle')->firstOrFail();
        $manualRecord = $report->longIdlingRecords()->whereNull('telemetry_event_id')->firstOrFail();
        $this->assertSame($vehicle->id, $manualRecord->vehicle_id);

        Livewire::actingAs($user)->withQueryParams(['report_id' => $report->id])->test(IdlingParkingReportBuilder::class)
            ->assertSet('rows.manual_record_'.$manualRecord->id.'.vehicle_id', $vehicle->id)
            ->set('rows.manual_record_'.$manualRecord->id.'.vehicle_id', null)
            ->call('save')
            ->assertHasNoErrors();

        $manualRecord->update(['vehicle_id' => null]);
        Livewire::actingAs($user)->withQueryParams(['report_id' => $report->id])->test(IdlingParkingReportBuilder::class)
            ->assertSet('rows.manual_record_'.$manualRecord->id.'.vehicle_id', $vehicle->id)
            ->call('save')
            ->assertHasNoErrors();
    }

    public function test_specific_driver_reports_coexist_with_standard_report_and_other_drivers(): void
    {
        $this->travelTo('2026-11-24 12:00:00');
        $user = User::factory()->create();
        $firstVehicle = Vehicle::factory()->create(['equipment_code' => 'BT 6', 'operator_driver' => 'Current Assignment']);
        $firstDevice = Device::factory()->create(['vehicle_id' => $firstVehicle->id]);
        $secondVehicle = Vehicle::factory()->create(['equipment_code' => 'CV 6', 'operator_driver' => 'Another Assignment']);
        $secondDevice = Device::factory()->create(['vehicle_id' => $secondVehicle->id]);
        $firstEvent = $this->createEvent($firstVehicle, $firstDevice, TelemetryEvent::TYPE_PARKING, '09:00:00', '10:00:00', 3600);
        $secondEvent = $this->createEvent($secondVehicle, $secondDevice, TelemetryEvent::TYPE_IDLING, '11:00:00', '11:30:00', 1800);

        Livewire::actingAs($user)->test(IdlingParkingReportBuilder::class)
            ->set('selectedVehicleId', $firstVehicle->id)
            ->call('addEvent', $firstEvent->id)
            ->call('save')
            ->assertHasNoErrors();

        $focused = Livewire::actingAs($user)->withQueryParams(['mode' => 'driver'])->test(IdlingParkingReportBuilder::class)
            ->assertSet('mode', 'driver')
            ->set('focusDriverName', '  Alex   Santos  ')
            ->set('selectedVehicleId', $firstVehicle->id)
            ->call('addEvent', $firstEvent->id)
            ->set('selectedVehicleId', $secondVehicle->id)
            ->call('addEvent', $secondEvent->id)
            ->call('save')
            ->assertHasNoErrors();

        $driverReport = Report::query()->where('driver_focus_key', 'alex santos')->firstOrFail();
        $focused->assertRedirect(route('reports.show', $driverReport));
        $this->assertSame('Alex Santos', $driverReport->driver_focus_name);
        $this->assertSame(2, $driverReport->longIdlingRecords()->count());
        $this->assertSame(['Alex Santos', 'Alex Santos'], $driverReport->longIdlingRecords()->pluck('driver_name')->all());

        Livewire::actingAs($user)->withQueryParams(['mode' => 'driver'])->test(IdlingParkingReportBuilder::class)
            ->set('focusDriverName', 'Jamie Cruz')
            ->set('selectedVehicleId', $secondVehicle->id)
            ->call('addEvent', $secondEvent->id)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(3, Report::query()->where('report_type', 'idling_parking')->count());
        $this->assertSame('Current Assignment', Report::query()->where('driver_focus_key', '')->firstOrFail()->longIdlingRecords()->firstOrFail()->driver_name);
        $this->actingAs($user)->get(route('reports.show', $driverReport))->assertOk()->assertSee('Driver:')->assertSee('Alex Santos');
        $this->get(route('reports.generatePdf', $driverReport))->assertOk()->assertHeader('content-disposition', 'attachment; filename=Idling-Parking-Incident-Report-2026-11-24-Driver-alex-santos.pdf');
        $this->get(route('reports.exportExcel', $driverReport))->assertOk()->assertDownload('Idling-Parking-Incident-Report-2026-11-24-Driver-alex-santos.xlsx');
        $this->assertSame('Driver Alex Santos', (new LongIdlingExport($driverReport))->title());
    }

    public function test_completed_cv5_report_remains_visible_and_searchable(): void
    {
        $this->travelTo('2026-12-02 09:00:00');
        $user = User::factory()->create();
        $cv5Report = Report::create([
            'report_type' => 'idling_parking',
            'report_date' => '2026-08-10',
            'status' => 'draft',
            'created_by' => $user->id,
        ]);
        LongIdlingRecord::create([
            'report_id' => $cv5Report->id,
            'device_name' => 'CV-05',
            'driver_name' => 'Driver One',
            'imei' => '123456789012345',
            'model' => 'Device Model',
            'state' => 'Parking',
            'event_date' => '2026-10-26',
            'start_time' => '11:51:18',
            'end_time' => '11:57:16',
            'stay_time' => '00:05:58',
            'address' => 'North Depot',
        ]);
        $this->travelTo('2026-12-02 09:01:00');
        Report::create([
            'report_type' => 'idling_parking',
            'report_date' => '2026-11-20',
            'status' => 'draft',
            'created_by' => $user->id,
        ]);

        $this->travelTo('2026-12-02 09:02:00');
        $this->actingAs($user)
            ->from(route('reports.index', ['status' => 'draft']))
            ->patch(route('reports.markComplete', $cv5Report))
            ->assertRedirect(route('reports.show', $cv5Report));

        $this->assertSame('completed', $cv5Report->fresh()->status);
        $this->assertSame(1, $cv5Report->longIdlingRecords()->count());
        $this->get(route('reports.show', $cv5Report))->assertOk()->assertSee('CV-05');
        $this->get(route('reports.index'))
            ->assertOk()
            ->assertSee('Vehicle: CV-05')
            ->assertViewHas('reports', fn ($reports): bool => $reports->first()->id === $cv5Report->id);
        $this->get(route('reports.index', ['search' => 'CV5', 'status' => 'completed']))
            ->assertOk()
            ->assertSee('CV-05')
            ->assertViewHas('reports', fn ($reports): bool => $reports->total() === 1);
    }

    public function test_driver_report_requires_name_and_reopens_only_its_own_rows(): void
    {
        $this->travelTo('2026-11-24 12:00:00');
        $user = User::factory()->create();
        $vehicle = Vehicle::factory()->create(['equipment_code' => 'BT 6']);
        $device = Device::factory()->create(['vehicle_id' => $vehicle->id]);
        $event = $this->createEvent($vehicle, $device, TelemetryEvent::TYPE_PARKING, '09:00:00', '10:00:00', 3600);

        $builder = Livewire::actingAs($user)->withQueryParams(['mode' => 'driver'])->test(IdlingParkingReportBuilder::class)
            ->set('selectedVehicleId', $vehicle->id)
            ->call('addEvent', $event->id)
            ->call('save')
            ->assertHasErrors(['focusDriverName']);

        $builder->set('focusDriverName', 'Alex Santos')->call('save')->assertHasNoErrors();
        $report = Report::query()->where('driver_focus_key', 'alex santos')->firstOrFail();

        $this->actingAs($user)->get(route('reports.index'))->assertOk()->assertSee('Create Report for a Specific Driver');
        $this->get(route('idling-parking.reports.builder', ['report_id' => $report->id]))->assertOk()->assertSee('Alex Santos');

        Livewire::actingAs($user)->withQueryParams(['report_id' => $report->id])->test(IdlingParkingReportBuilder::class)
            ->assertSet('mode', 'driver')
            ->assertSet('focusDriverName', 'Alex Santos')
            ->assertSet('reportId', $report->id)
            ->assertSet('rows.'.$event->id.'.driver_name', 'Alex Santos');

        Livewire::actingAs($user)->withQueryParams(['mode' => 'driver'])->test(IdlingParkingReportBuilder::class)
            ->set('focusDriverName', 'alex santos')
            ->set('selectedVehicleId', $vehicle->id)
            ->call('addEvent', $event->id)
            ->call('save')
            ->assertHasErrors(['focusDriverName']);

        $this->assertSame(1, Report::query()->count());

        $otherUser = User::factory()->create();
        $this->actingAs($otherUser)->get(route('idling-parking.reports.builder', ['report_id' => $report->id]))->assertNotFound();
    }

    public function test_existing_standard_report_can_become_a_specific_driver_report_without_losing_events_or_images(): void
    {
        $this->travelTo('2026-11-24 12:00:00');
        Storage::fake('public');
        $user = User::factory()->create();
        $vehicle = Vehicle::factory()->create(['operator_driver' => 'Previous Driver']);
        $device = Device::factory()->create(['vehicle_id' => $vehicle->id]);
        $event = $this->createEvent($vehicle, $device, TelemetryEvent::TYPE_PARKING, '09:00:00', '10:00:00', 3600);

        Livewire::actingAs($user)->test(IdlingParkingReportBuilder::class)
            ->set('selectedVehicleId', $vehicle->id)
            ->call('addEvent', $event->id)
            ->call('save')
            ->assertHasNoErrors();

        $report = Report::query()->where('driver_focus_key', '')->firstOrFail();
        $imagePath = UploadedFile::fake()->image('evidence.png')->store('report-evidence', 'public');
        $report->longIdlingRecords()->firstOrFail()->update(['images' => [$imagePath]]);

        $this->actingAs($user)->get(route('reports.show', $report))
            ->assertOk()
            ->assertSee('Make specific-driver report');

        Livewire::actingAs($user)->withQueryParams(['report_id' => $report->id, 'mode' => 'driver'])
            ->test(IdlingParkingReportBuilder::class)
            ->assertSet('mode', 'driver')
            ->assertSet('reportId', $report->id)
            ->set('focusDriverName', 'Alex Santos')
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect(route('reports.show', $report));

        $report->refresh();
        $this->assertSame('Alex Santos', $report->driver_focus_name);
        $this->assertSame('alex santos', $report->driver_focus_key);
        $this->assertSame(1, Report::query()->count());
        $this->assertSame($event->id, $report->longIdlingRecords()->firstOrFail()->telemetry_event_id);
        $this->assertSame('Alex Santos', $report->longIdlingRecords()->firstOrFail()->driver_name);
        $this->assertSame([$imagePath], $report->longIdlingRecords()->firstOrFail()->getAllImages());
    }

    public function test_existing_report_cannot_convert_to_a_driver_report_with_the_same_driver_and_date(): void
    {
        $this->travelTo('2026-11-24 12:00:00');
        $user = User::factory()->create();
        $vehicle = Vehicle::factory()->create();
        $device = Device::factory()->create(['vehicle_id' => $vehicle->id]);
        $event = $this->createEvent($vehicle, $device, TelemetryEvent::TYPE_PARKING, '09:00:00', '10:00:00', 3600);
        $standardReport = Report::create(['report_type' => 'idling_parking', 'report_date' => '2026-11-24', 'status' => 'draft', 'created_by' => $user->id]);
        Report::create(['report_type' => 'idling_parking', 'report_date' => '2026-11-24', 'driver_focus_name' => 'Alex Santos', 'driver_focus_key' => 'alex santos', 'status' => 'draft', 'created_by' => $user->id]);
        LongIdlingRecord::create([
            'report_id' => $standardReport->id,
            'telemetry_event_id' => $event->id,
            'device_name' => 'BT-06',
            'imei' => $event->imei,
            'model' => 'VG81U',
            'driver_name' => 'Previous Driver',
            'state' => 'Parking',
            'address' => 'Depot Gate',
        ]);

        Livewire::actingAs($user)->withQueryParams(['report_id' => $standardReport->id, 'mode' => 'driver'])
            ->test(IdlingParkingReportBuilder::class)
            ->set('focusDriverName', 'Alex Santos')
            ->call('save')
            ->assertHasErrors(['reportDate']);

        $this->assertNull($standardReport->fresh()->driver_focus_name);
        $this->assertSame('Previous Driver', $standardReport->longIdlingRecords()->firstOrFail()->driver_name);
    }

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
            ->assertSet('rows.manual_record_'.$manualRecord->id.'.start_at', '2026-11-20T07:06:00')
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

    public function test_gps_history_loading_checks_every_day_in_a_range_longer_than_seven_days(): void
    {
        $this->travelTo('2026-11-24 12:00:00');
        $user = User::factory()->create();
        $vehicle = Vehicle::factory()->create();
        Device::factory()->create(['vehicle_id' => $vehicle->id]);
        $api = $this->mock(TrackSolidApiService::class);
        $api->shouldReceive('getHistoricalTrack')->times(24)->andReturnUsing(function (string $imei, string $from, string $to): array {
            $this->assertSame(substr($from, 0, 10), substr($to, 0, 10));

            return ['points' => []];
        });

        Livewire::actingAs($user)->test(IdlingParkingReportBuilder::class)
            ->set('selectedVehicleId', $vehicle->id)
            ->call('setDateRange', '2026-11-01', '2026-11-24')
            ->call('loadGpsHistory')
            ->assertSet('locationError', 'TrackSolid returned no GPS points for this vehicle and date range. Complete the manual row below.');
    }

    public function test_long_range_refresh_keeps_selected_events_and_continues_after_a_failed_day(): void
    {
        $this->travelTo('2026-11-24 12:00:00');
        $user = User::factory()->create();
        $vehicle = Vehicle::factory()->create();
        $device = Device::factory()->create(['vehicle_id' => $vehicle->id]);
        $selected = $this->createEvent($vehicle, $device, TelemetryEvent::TYPE_PARKING, '09:00:00', '10:00:00', 3600);
        $api = $this->mock(TrackSolidApiService::class);
        $api->shouldReceive('getHistoricalTrack')->times(10)->andReturnUsing(function (string $imei, string $from): array {
            if (str_starts_with($from, '2026-11-16')) {
                throw new \RuntimeException('Temporary history failure');
            }
            if (! str_starts_with($from, '2026-11-23')) {
                return ['points' => []];
            }

            return ['points' => [
                ['gps_time' => '2026-11-23 07:00:00', 'lat' => 8.48123, 'lng' => 124.65123, 'speed' => 0, 'acc_status' => 'OFF'],
                ['gps_time' => '2026-11-23 08:00:00', 'lat' => 8.48123, 'lng' => 124.65123, 'speed' => 0, 'acc_status' => 'OFF'],
            ]];
        });

        $builder = Livewire::actingAs($user)->test(IdlingParkingReportBuilder::class)
            ->set('selectedVehicleId', $vehicle->id)
            ->call('addEvent', $selected->id)
            ->call('setDateRange', '2026-11-15', '2026-11-24')
            ->call('loadGpsHistory')
            ->assertSee('Nov 16, 2026')
            ->assertSet('rows.'.$selected->id.'.source', 'gps');

        $found = TelemetryEvent::where('vehicle_id', $vehicle->id)->whereDate('start_time', '2026-11-23')->firstOrFail();
        $this->assertTrue($builder->viewData('availableEvents')->contains('id', $found->id));
        $builder->call('addEvent', $found->id)->assertSet('rows.'.$found->id.'.source', 'gps');
        $this->assertCount(2, $builder->get('rows'));
    }

    public function test_existing_recorded_events_can_be_refreshed_to_find_a_missing_stop(): void
    {
        $this->travelTo('2026-10-09 12:00:00');
        $user = User::factory()->create();
        $vehicle = Vehicle::factory()->create(['equipment_code' => 'CV5']);
        $device = Device::factory()->create(['vehicle_id' => $vehicle->id]);
        $existingEvent = $this->createEvent($vehicle, $device, TelemetryEvent::TYPE_PARKING, '15:00:00', '15:05:00', 300, '2026-10-08', '2026-10-08');
        $api = $this->mock(TrackSolidApiService::class);
        $api->shouldReceive('getHistoricalTrack')->once()->andReturn(['points' => [
            ['lat' => 8.479430, 'lng' => 124.780142, 'gps_time' => '2026-10-08 03:18:57', 'speed' => 47, 'acc_status' => 'ON'],
            ['lat' => 8.478759, 'lng' => 124.780471, 'gps_time' => '2026-10-08 03:19:17', 'speed' => 12, 'acc_status' => 'ON'],
            ['lat' => 8.478768, 'lng' => 124.780471, 'gps_time' => '2026-10-08 03:25:15', 'speed' => 12, 'acc_status' => 'ON'],
            ['lat' => 8.478916, 'lng' => 124.780667, 'gps_time' => '2026-10-08 03:25:29', 'speed' => 17, 'acc_status' => 'ON'],
        ]]);

        Livewire::actingAs($user)->withQueryParams(['date' => '2026-10-08'])
            ->test(IdlingParkingReportBuilder::class)
            ->set('selectedVehicleId', $vehicle->id)
            ->assertSee('Refresh GPS stops')
            ->call('addEvent', $existingEvent->id)
            ->call('loadGpsHistory')
            ->assertSee('11:19 AM')
            ->assertSee('5m 58s')
            ->assertSee('2 recorded events')
            ->assertSet('rows.'.$existingEvent->id.'.source', 'gps');

        $this->assertSame(1, TelemetryEvent::where('vehicle_id', $vehicle->id)->where('event_type', TelemetryEvent::TYPE_IDLING)->count());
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

    public function test_manual_stop_seconds_are_saved_reopened_and_exported(): void
    {
        $this->travelTo('2026-11-24 12:00:00');
        $user = User::factory()->create();
        $vehicle = Vehicle::factory()->create(['equipment_code' => 'CV5', 'operator_driver' => 'CV5 Driver']);

        $builder = Livewire::actingAs($user)->test(IdlingParkingReportBuilder::class)
            ->set('selectedVehicleId', $vehicle->id)
            ->call('addManualRow')
            ->assertSee('type="datetime-local" step="1"', false)
            ->assertSee('Set the hours, minutes, and seconds');
        $rowKey = array_key_first($builder->get('rows'));

        $builder->set('rows.'.$rowKey.'.state', 'Idling')
            ->set('rows.'.$rowKey.'.start_at', '2026-11-24T11:51:18')
            ->set('rows.'.$rowKey.'.end_at', '2026-11-24T11:57:16')
            ->set('rows.'.$rowKey.'.address', 'Sayre Highway')
            ->call('save')
            ->assertHasNoErrors();

        $report = Report::where('report_type', 'idling_parking')->firstOrFail();
        $record = $report->longIdlingRecords()->firstOrFail();
        $this->assertSame('11:51:18', $record->start_time);
        $this->assertSame('11:57:16', $record->end_time);
        $this->assertSame('00:05:58', $record->stay_time);
        $this->assertSame('11:51:18 AM', (new LongIdlingExport($report))->collection()->first()['start_time']);
        $this->actingAs($user)->get(route('reports.show', $report))->assertSee('11:51:18 AM')->assertSee('11:57:16 AM');
        $pdfHtml = view('pdf.idling-parking-incident-report', [
            'report' => $report->load('longIdlingRecords'),
            'preparedBy' => 'GPS Monitoring Specialist',
            'dateRangeLabel' => 'Nov 24, 2026',
            'dateRangeSubtitle' => 'Tuesday, November 24, 2026',
        ])->render();
        $this->assertStringContainsString('11:51:18 AM', $pdfHtml);
        $this->assertStringContainsString('11:57:16 AM', $pdfHtml);

        Livewire::actingAs($user)->withQueryParams(['report_id' => $report->id])->test(IdlingParkingReportBuilder::class)
            ->assertSet('rows.manual_record_'.$record->id.'.start_at', '2026-11-24T11:51:18')
            ->assertSet('rows.manual_record_'.$record->id.'.end_at', '2026-11-24T11:57:16');
    }

    public function test_manual_stop_rejects_invalid_time_and_an_end_before_the_start(): void
    {
        $this->travelTo('2026-11-24 12:00:00');
        $user = User::factory()->create();
        $vehicle = Vehicle::factory()->create(['operator_driver' => 'CV5 Driver']);
        $builder = Livewire::actingAs($user)->test(IdlingParkingReportBuilder::class)
            ->set('selectedVehicleId', $vehicle->id)
            ->call('addManualRow');
        $rowKey = array_key_first($builder->get('rows'));

        $builder->set('rows.'.$rowKey.'.state', 'Idling')
            ->set('rows.'.$rowKey.'.start_at', '2026-11-24T11:51:60')
            ->set('rows.'.$rowKey.'.end_at', '2026-11-24T11:52:61')
            ->set('rows.'.$rowKey.'.address', 'Sayre Highway')
            ->call('save')
            ->assertHasErrors(['rows.'.$rowKey.'.start_at', 'rows.'.$rowKey.'.end_at']);

        $builder->set('rows.'.$rowKey.'.start_at', '2026-11-24T11:51:18')
            ->set('rows.'.$rowKey.'.end_at', '2026-11-24T11:51:17')
            ->call('save')
            ->assertHasErrors(['rows.'.$rowKey.'.end_at']);

        $this->assertSame(0, Report::count());
    }

    public function test_manual_location_coordinates_and_link_can_be_saved_and_opened(): void
    {
        $user = User::factory()->create();
        $vehicle = Vehicle::factory()->create(['operator_driver' => 'Driver One']);
        $builder = Livewire::actingAs($user)->test(IdlingParkingReportBuilder::class)
            ->set('selectedVehicleId', $vehicle->id)
            ->call('addManualRow');
        $rowKey = array_key_first($builder->get('rows'));

        $builder->set('rows.'.$rowKey.'.state', 'Parking')
            ->set('rows.'.$rowKey.'.start_at', '2026-11-24T11:51:18')
            ->set('rows.'.$rowKey.'.end_at', '2026-11-24T11:57:16')
            ->set('rows.'.$rowKey.'.address', 'North Depot')
            ->set('rows.'.$rowKey.'.latitude', 8.472287)
            ->set('rows.'.$rowKey.'.longitude', 124.654321)
            ->call('save')
            ->assertHasNoErrors();

        $report = Report::where('report_type', 'idling_parking')->firstOrFail();
        $record = $report->longIdlingRecords()->firstOrFail();
        $this->assertSame('https://www.google.com/maps/search/?api=1&query=8.472287,124.654321', $record->locationMapUrl());
        $this->actingAs($user)->get(route('reports.show', $report))
            ->assertOk()
            ->assertSee('Open exact location')
            ->assertSee('target="_blank"', false)
            ->assertSee('Edit report')
            ->assertSee('Mark Complete');

        Livewire::actingAs($user)->withQueryParams(['report_id' => $report->id])->test(IdlingParkingReportBuilder::class)
            ->assertSet('rows.manual_record_'.$record->id.'.latitude', 8.472287)
            ->set('rows.manual_record_'.$record->id.'.latitude', null)
            ->set('rows.manual_record_'.$record->id.'.longitude', null)
            ->set('rows.manual_record_'.$record->id.'.location_url', 'https://maps.app.goo.gl/example')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('https://maps.app.goo.gl/example', $record->fresh()->locationMapUrl());
        $this->assertNull($record->fresh()->latitude);
        $this->assertStringContainsString('https://maps.app.goo.gl/example', view('pdf.idling-parking-incident-report', [
            'report' => $report->fresh()->load('longIdlingRecords'),
            'preparedBy' => 'GPS Monitoring Specialist',
        ])->render());
    }

    public function test_manual_location_rejects_incomplete_coordinates_and_insecure_link(): void
    {
        $user = User::factory()->create();
        $vehicle = Vehicle::factory()->create(['operator_driver' => 'Driver One']);
        $builder = Livewire::actingAs($user)->test(IdlingParkingReportBuilder::class)
            ->set('selectedVehicleId', $vehicle->id)
            ->call('addManualRow');
        $rowKey = array_key_first($builder->get('rows'));

        $builder->set('rows.'.$rowKey.'.state', 'Parking')
            ->set('rows.'.$rowKey.'.start_at', '2026-11-24T11:51:18')
            ->set('rows.'.$rowKey.'.end_at', '2026-11-24T11:57:16')
            ->set('rows.'.$rowKey.'.address', 'North Depot')
            ->set('rows.'.$rowKey.'.latitude', 8.472287)
            ->set('rows.'.$rowKey.'.location_url', 'http://example.com/location')
            ->call('save')
            ->assertHasErrors(['rows.'.$rowKey.'.longitude', 'rows.'.$rowKey.'.location_url']);

        $this->assertSame(0, Report::count());
    }

    public function test_incident_pdf_shows_hours_for_long_stops_and_minutes_for_short_stops(): void
    {
        $user = User::factory()->create();
        $report = Report::create([
            'report_type' => 'idling_parking',
            'report_date' => '2026-11-24',
            'status' => 'draft',
            'created_by' => $user->id,
        ]);
        foreach (['01:35:43', '00:05:58'] as $stayTime) {
            LongIdlingRecord::create([
                'report_id' => $report->id,
                'device_name' => 'CV-05',
                'imei' => '123456789012345',
                'model' => 'GPS Device',
                'driver_name' => 'Driver One',
                'state' => 'Parking',
                'stay_time' => $stayTime,
            ]);
        }

        $html = view('pdf.idling-parking-incident-report', ['report' => $report->load('longIdlingRecords')])->render();

        $this->assertSame(2, substr_count($html, '1 hr 35 min 43 sec'));
        $this->assertSame(2, substr_count($html, '5 min 58 sec'));
        $this->assertStringNotContainsString('95 min 43 sec', $html);
    }

    public function test_incident_pdf_keeps_all_evidence_for_each_event_on_one_page(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();
        $report = Report::create([
            'report_type' => 'idling_parking',
            'report_date' => '2026-11-24',
            'status' => 'completed',
            'created_by' => $user->id,
        ]);
        $images = [];
        foreach (range(1, 5) as $index) {
            $images[] = UploadedFile::fake()->image('evidence-'.$index.'.png', 800, 600)->store('incident-evidence', 'public');
        }
        $record = LongIdlingRecord::create([
            'report_id' => $report->id,
            'device_name' => 'CV-05',
            'driver_name' => 'Driver One',
            'model' => 'Hidden Model',
            'imei' => '123456789012345',
            'state' => 'Parking',
            'event_date' => '2026-11-24',
            'start_time' => '11:51:18',
            'end_time' => '11:57:16',
            'stay_time' => '00:05:58',
            'address' => 'North Depot',
            'remarks' => 'Hidden remark',
            'latitude' => 8.472287,
            'longitude' => 124.654321,
            'images' => array_slice($images, 0, 2),
        ]);

        $render = function () use ($report): int {
            $pdf = Pdf::loadView('pdf.idling-parking-incident-report', [
                'report' => $report->fresh()->load('longIdlingRecords'),
                'preparedBy' => 'GPS Monitoring Specialist',
            ])->setPaper('a4', 'portrait')
                ->setOption('fontDir', storage_path('framework/cache'))
                ->setOption('fontCache', storage_path('framework/cache'));
            $pdf->render();

            return $pdf->getDomPDF()->getCanvas()->get_page_count();
        };

        $this->assertSame(2, $render());
        $record->update(['images' => array_slice($images, 0, 3)]);
        $this->assertSame(2, $render());
        $record->update(['images' => $images]);
        $this->assertSame(2, $render());

        $html = view('pdf.idling-parking-incident-report', [
            'report' => $report->fresh()->load('longIdlingRecords'),
            'preparedBy' => 'GPS Monitoring Specialist',
        ])->render();
        $this->assertSame(5, substr_count($html, 'alt="Attached evidence"'));
        $this->assertStringNotContainsString('Image 5 of 5', $html);
        $this->assertStringNotContainsString('section-note', $html);
        $this->assertStringNotContainsString('Prepared by', $html);
        $this->assertStringContainsString('Evidence #1', $html);
        $this->assertStringContainsString('Driver Summary', $html);
        $this->assertStringContainsString('5 min 58 sec', $html);
        $this->assertStringContainsString('>Evidence</span>', $html);
        $this->assertStringNotContainsString('Fleet Telemetry Compliance', $html);
        $this->assertStringNotContainsString('Total stay time', $html);
        $this->assertStringNotContainsString('Total stop time', $html);
        $this->assertLessThan(strpos($html, 'Evidence #1'), strpos($html, '>Driver Summary<'));
        $this->assertStringContainsString('stay-value', $html);
        $this->assertStringNotContainsString('MANUAL EVENT', $html);
        $this->assertStringNotContainsString('GPS EVENT', $html);
        $this->assertStringNotContainsString('Hidden Model', $html);
        $this->assertStringNotContainsString('123456789012345', $html);
        $this->assertStringNotContainsString('Hidden remark', $html);

        LongIdlingRecord::create([
            'report_id' => $report->id,
            'device_name' => 'BT-06',
            'driver_name' => 'Driver Two',
            'imei' => '123456789012346',
            'model' => 'Hidden Model',
            'state' => 'Idling',
            'event_date' => '2026-11-24',
            'start_time' => '12:00:00',
            'end_time' => '12:15:00',
            'stay_time' => '00:15:00',
            'address' => 'South Depot',
            'sort_order' => 1,
        ]);
        $this->assertSame(4, $render());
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

    public function test_new_image_can_be_removed_before_saving_without_removing_other_uploads(): void
    {
        Storage::fake('public');
        $this->travelTo('2026-11-24 12:00:00');
        $user = User::factory()->create();
        $vehicle = Vehicle::factory()->create();
        $device = Device::factory()->create(['vehicle_id' => $vehicle->id]);
        $event = $this->createEvent($vehicle, $device, TelemetryEvent::TYPE_PARKING, '09:00:00', '10:00:00', 3600);

        $builder = Livewire::actingAs($user)->test(IdlingParkingReportBuilder::class, ['initialEventId' => $event->id])
            ->set('photos.'.$event->id, [UploadedFile::fake()->image('first.png'), UploadedFile::fake()->image('second.png')])
            ->assertSee('Remove new image 1')
            ->call('removePendingImage', (string) $event->id, 0)
            ->assertHasNoErrors();

        $this->assertCount(1, $builder->get('photos')[$event->id]);
        $builder->call('save')->assertHasNoErrors();
        $this->assertCount(1, LongIdlingRecord::where('telemetry_event_id', $event->id)->firstOrFail()->getAllImages());
    }

    public function test_saved_image_can_be_removed_without_deleting_the_event_or_other_evidence(): void
    {
        Storage::fake('public');
        $this->travelTo('2026-11-24 12:00:00');
        $user = User::factory()->create();
        $vehicle = Vehicle::factory()->create();
        $device = Device::factory()->create(['vehicle_id' => $vehicle->id]);
        $event = $this->createEvent($vehicle, $device, TelemetryEvent::TYPE_IDLING, '09:00:00', '09:30:00', 1800);

        Livewire::actingAs($user)->test(IdlingParkingReportBuilder::class, ['initialEventId' => $event->id])
            ->call('save')->assertHasNoErrors();
        $record = LongIdlingRecord::where('telemetry_event_id', $event->id)->firstOrFail();
        $firstImage = UploadedFile::fake()->image('first.png')->store('report-evidence', 'public');
        $secondImage = UploadedFile::fake()->image('second.png')->store('report-evidence', 'public');
        $record->update(['image' => $firstImage, 'images' => [$firstImage, $secondImage]]);

        $builder = Livewire::actingAs($user)->withQueryParams(['report_id' => $record->report_id])
            ->test(IdlingParkingReportBuilder::class)
            ->assertSee('Remove saved image 1')
            ->call('removeSavedImage', (string) $event->id, 0)
            ->assertHasNoErrors();

        $this->assertSame([$secondImage], $record->fresh()->getAllImages());
        $this->assertSame($secondImage, $record->fresh()->image);
        Storage::disk('public')->assertMissing($firstImage);
        Storage::disk('public')->assertExists($secondImage);
        $builder->assertSet('rows.'.$event->id.'.image_urls', [Storage::disk('public')->url($secondImage)]);

        $record->report->update(['status' => 'completed']);
        $builder->call('removeSavedImage', (string) $event->id, 0);
        Storage::disk('public')->assertExists($secondImage);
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
            ->assertSee('Saved')
            ->assertDontSee('Revert to Draft')
            ->assertSee('Recorded idling and parking events')
            ->assertSee('Driver On Shift')
            ->assertSee('Depot Gate')
            ->assertDontSee('Vehicle stopped outside the approved assignment.');

        $this->get(route('reports.index'))->assertOk()->assertSee('Saved');
        Livewire::actingAs($user)->withQueryParams(['report_id' => $report->id])
            ->test(IdlingParkingReportBuilder::class)
            ->assertSee('Saved report')
            ->assertSee('Save report');
    }

    public function test_incident_pdf_keeps_all_attached_images_and_report_details(): void
    {
        $this->travelTo('2026-11-24 12:00:00');
        Storage::fake('public');
        $user = User::factory()->create();
        $report = Report::create(['report_type' => 'idling_parking', 'report_date' => '2026-11-24', 'status' => 'draft', 'created_by' => $user->id]);
        $imagePaths = [];

        foreach (range(1, 3) as $number) {
            $imagePaths[] = UploadedFile::fake()->image("evidence-{$number}.png")->store('report-evidence', 'public');
        }

        LongIdlingRecord::create([
            'report_id' => $report->id,
            'device_name' => 'BT-06',
            'imei' => '864122050061396',
            'model' => 'VG81U',
            'driver_name' => 'Driver On Shift',
            'state' => 'Parking',
            'address' => 'Depot Gate',
            'start_time' => '15:06:00',
            'end_time' => '16:41:00',
            'images' => $imagePaths,
        ]);

        $html = view('pdf.idling-parking-incident-report', [
            'report' => $report->load('longIdlingRecords'),
            'preparedBy' => 'GPS Monitoring Specialist',
            'dateRangeLabel' => 'Nov 24, 2026',
            'dateRangeSubtitle' => 'Tuesday, November 24, 2026',
        ])->render();

        $this->assertSame(3, substr_count($html, '<img class="evidence-image"'));
        $this->assertStringNotContainsString('Complete Telemetry Log', $html);
        $this->assertStringContainsString('>Saved</span>', $html);
        $this->assertStringNotContainsString('>draft</span>', $html);
        $this->assertStringContainsString('Depot Gate', $html);
        $this->assertStringContainsString('Driver On Shift', $html);
        $this->actingAs($user)->get(route('reports.generatePdf', $report))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');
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
