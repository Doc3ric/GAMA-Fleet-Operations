<x-app-layout>
    @section('page-title', 'Create Idling & Parking Report')
    @section('breadcrumb', 'Fleet Reports / Idling & Parking / Create')

    <livewire:idling-parking-report-builder :initial-event-id="$initialEventId" />
</x-app-layout>
