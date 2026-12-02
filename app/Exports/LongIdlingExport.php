<?php

namespace App\Exports;

use App\Models\Report;
use Illuminate\Support\Enumerable;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class LongIdlingExport implements FromCollection, WithColumnWidths, WithHeadings, WithStyles, WithTitle
{
    public function __construct(protected Report $report, protected ?string $sort = null) {}

    public function collection(): Enumerable
    {
        $query = $this->report->longIdlingRecords();

        if ($this->sort === 'stay_time_desc') {
            $query->orderByDesc('stay_time');
        } elseif ($this->sort === 'stay_time_asc') {
            $query->orderBy('stay_time');
        } elseif ($this->sort === 'device_asc') {
            $query->orderBy('device_name');
        } elseif ($this->sort === 'device_desc') {
            $query->orderByDesc('device_name');
        } else {
            $query->orderBy('sort_order')->orderBy('id');
        }

        return $query->with('telemetryEvent')->get()->map(fn ($r, $i) => [
            'no' => $i + 1,
            'date' => ($this->report->report_type === 'idling_parking' ? $r->reportingEventDate() : ($r->event_date ?? $this->report->report_date))?->format('Y-m-d'),
            'end_date' => ($this->report->report_type === 'idling_parking' ? $r->reportingEventEndDate() : $r->event_end_date)?->format('Y-m-d'),
            'device_name' => $r->device_name,
            'driver_name' => $r->driver_name,
            'imei' => $r->imei,
            'model' => $r->model,
            'state' => $r->state,
            'start_time' => $this->report->report_type === 'idling_parking' ? $r->reportingStartTimeLabel() : $r->start_time,
            'end_time' => $this->report->report_type === 'idling_parking' ? $r->reportingEndTimeLabel() : $r->end_time,
            'stay_time' => $this->report->report_type === 'idling_parking' ? $r->reportingStayTime() : $r->stay_time,
            'latitude' => $r->latitude,
            'longitude' => $r->longitude,
            'address' => $r->address,
            'remarks' => $r->remarks,
            'image_count' => count($r->getAllImages()),
        ]);
    }

    public function headings(): array
    {
        return [
            '#',
            'Date',
            'End Date',
            'Device Name',
            'Driver Name',
            'IMEI',
            'Model',
            'State',
            'Start Time',
            'End Time',
            'Stay Time',
            'Latitude',
            'Longitude',
            'Address',
            'Remarks',
            'Images',
        ];
    }

    public function styles(Worksheet $sheet): array
    {
        return [
            1 => [
                'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                'fill' => ['fillType' => 'solid', 'startColor' => ['rgb' => '1e40af']],
            ],
        ];
    }

    public function columnWidths(): array
    {
        return [
            'A' => 5,
            'B' => 14,
            'C' => 14,
            'D' => 25,
            'E' => 25,
            'F' => 20,
            'G' => 16,
            'H' => 14,
            'I' => 12,
            'J' => 12,
            'K' => 12,
            'L' => 14,
            'M' => 14,
            'N' => 40,
            'O' => 30,
            'P' => 10,
        ];
    }

    public function title(): string
    {
        if ($this->report->driver_focus_name) {
            $sheetName = Str::squish(str_replace(['\\', '/', '?', '*', '[', ']', ':'], ' ', $this->report->driver_focus_name));

            return 'Driver '.Str::limit($sheetName, 24, '');
        }

        $title = ($this->report->report_type === 'idling_parking' ? 'GPS Incidents ' : 'Long Idling ').$this->report->report_date->format('Y-m-d');

        if ($this->report->end_date && ! $this->report->end_date->isSameDay($this->report->report_date)) {
            return 'GPS '.$this->report->report_date->format('Y-m-d').' to '.$this->report->end_date->format('m-d');
        }

        return $title;
    }
}
