<?php

namespace App\Exports;

use App\Models\AdvancedItinerary;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class FuelPoExport implements FromCollection, WithColumnWidths, WithHeadings, WithStrictNullComparison, WithStyles, WithTitle
{
    /**
     * @param  Builder<AdvancedItinerary>|Collection<int, AdvancedItinerary>|null  $source
     */
    public function __construct(protected mixed $source = null) {}

    public function collection(): Collection
    {
        $records = match (true) {
            $this->source instanceof Builder => $this->source->get(),
            $this->source instanceof Collection => $this->source,
            default => AdvancedItinerary::with([
                'vehicle',
                'legs.destination',
                'creator',
                'poChecker',
            ])->orderByDesc('itinerary_date')->orderByDesc('id')->get(),
        };

        return $records->values()->map(function (AdvancedItinerary $itinerary, int $index): array {
            $vehicle = $itinerary->vehicle;
            $fuelLiters = $itinerary->fuel_liters;

            $eqpt = trim((string) ($vehicle?->equipment_code ?? ''));
            $plate = trim((string) ($vehicle?->plate_number ?? ''));

            if ($eqpt !== '' && $plate !== '') {
                $eqptAndPlate = "{$eqpt} - {$plate}";
            } elseif ($eqpt !== '') {
                $eqptAndPlate = $eqpt;
            } elseif ($plate !== '') {
                $eqptAndPlate = $plate;
            } else {
                $eqptAndPlate = '—';
            }

            return [
                'number' => $index + 1,
                'item_no' => 'NSI07142',
                'item_description' => 'Fuel - Diesel',
                'quantity' => $fuelLiters,
                'discount' => 0,
                'tax_code' => 'IVAT-ND',
                'gross_price_after_discount' => null,
                'total_lc' => null,
                'unit_price' => null,
                'warehouse' => 'CDO-MAIN',
                'distribution_rule' => null,
                'project_code' => $vehicle?->project_code ?? '—',
                'uom_name' => 'Liter',
                'inventory_quantity' => $fuelLiters,
                'uom_code' => 'Manual',
                'consider_quantity' => 'N',
                'blanket_agreement_no' => null,
                'equipment_code' => $eqptAndPlate,
                'driver' => $itinerary->driver_name,
                'purpose_cargo' => $itinerary->purpose_cargo,
            ];
        });
    }

    /**
     * @return array<string>
     */
    public function headings(): array
    {
        return [
            '#',
            'Item No.',
            'Item Description',
            'Quantity',
            'Discount %',
            'Tax Code',
            'Gross Price after Disc.',
            'Total (LC)',
            'Unit Price',
            'Whse',
            'Distr. Rule',
            'Project',
            'UoM Name',
            'Qty(Inventory UoM)',
            'UoM Code',
            'Consider Quantity',
            'Blanket Agreement No.',
            'Specs / Brand',
            'Requestor',
            'Purpose',
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function styles(Worksheet $sheet): array
    {
        $sheet->getStyle('T1:T'.$sheet->getHighestRow())->getAlignment()->setWrapText(true);

        return [
            1 => [
                'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                'fill' => ['fillType' => 'solid', 'startColor' => ['rgb' => '0F172A']],
            ],
        ];
    }

    /**
     * @return array<string, int>
     */
    public function columnWidths(): array
    {
        return [
            'A' => 6,
            'B' => 16,
            'C' => 24,
            'D' => 14,
            'E' => 15,
            'F' => 14,
            'G' => 28,
            'H' => 15,
            'I' => 15,
            'J' => 16,
            'K' => 16,
            'L' => 20,
            'M' => 16,
            'N' => 24,
            'O' => 15,
            'P' => 23,
            'Q' => 28,
            'R' => 30,
            'S' => 30,
            'T' => 65,
        ];
    }

    public function title(): string
    {
        return 'Fuel PO Checklist';
    }
}
