<x-app-layout>
    @section('page-title', 'Fleet Reports')
    @section('breadcrumb', 'Fleet Reports')

    <div class="space-y-5">

        {{-- Header bar --}}
        <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
            <div>
                <h2 class="text-lg font-bold text-slate-800">Fleet Reports</h2>
                <p class="text-xs text-slate-500 mt-0.5">Daily long idling reports and GPS incident reports</p>
            </div>
            <a href="{{ route('reports.range') }}"
                   class="inline-flex items-center gap-2 rounded-lg border border-slate-300 bg-white px-3.5 py-2.5 text-sm font-semibold text-slate-700 hover:bg-slate-50 transition-colors shadow-xs">
                    <svg class="h-4 w-4 text-blue-600" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M6.75 3v2.25M17.25 3v2.253M3 18.75V7.5a2.25 2.25 0 0 1 2.25-2.25h13.5A2.25 2.25 0 0 1 21 7.5v11.25m-18 0A2.25 2.25 0 0 0 5.25 21h13.5A2.25 2.25 0 0 0 21 18.75m-18 0v-7.5A2.25 2.25 0 0 1 5.25 9h13.5A2.25 2.25 0 0 1 21 9v7.5" /></svg>
                    Multi-Date Explorer
                </a>
                <a href="{{ route('reports.create') }}"
               class="inline-flex items-center gap-2 rounded-lg bg-blue-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-blue-700 transition-colors shadow-sm">
                <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15" /></svg>
                New Long Idling Report
            </a>
            <a href="{{ route('idling-parking.reports.builder') }}" class="inline-flex items-center rounded-lg bg-amber-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-amber-700">Create Idling &amp; Parking Report</a>
            <a href="{{ route('idling-parking.reports.builder', ['mode' => 'driver']) }}" class="inline-flex items-center rounded-lg border border-amber-300 bg-amber-50 px-4 py-2.5 text-sm font-semibold text-amber-900 hover:bg-amber-100">Create Report for a Specific Driver</a>
            <a href="{{ route('idling-parking.reports.builder', ['mode' => 'company']) }}" class="inline-flex items-center rounded-lg border border-blue-300 bg-blue-50 px-4 py-2.5 text-sm font-semibold text-blue-900 hover:bg-blue-100">Create Company Issued Vehicle Report</a>
        </div>

        {{-- Multi-Date Range Quick Explorer --}}
        <div class="rounded-2xl bg-gradient-to-r from-slate-900 via-indigo-950 to-blue-950 text-white p-4 sm:p-5 shadow-sm border border-slate-800 flex flex-col md:flex-row md:items-center md:justify-between gap-4">
            <div>
                <div class="flex items-center gap-2">
                    <span class="inline-flex items-center justify-center h-7 w-7 rounded-lg bg-blue-600/30 text-blue-400 border border-blue-500/30">
                        <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M6.75 3v2.25M17.25 3v2.253M3 18.75V7.5a2.25 2.25 0 0 1 2.25-2.25h13.5A2.25 2.25 0 0 1 21 7.5v11.25m-18 0A2.25 2.25 0 0 0 5.25 21h13.5A2.25 2.25 0 0 0 21 18.75m-18 0v-7.5A2.25 2.25 0 0 1 5.25 9h13.5A2.25 2.25 0 0 1 21 9v7.5" />
                        </svg>
                    </span>
                    <h3 class="font-bold text-sm text-white">Multi-Date Long Idling Explorer</h3>
                    <span class="inline-flex items-center rounded-full bg-blue-500/20 px-2 py-0.5 text-[10px] font-bold text-blue-300 border border-blue-400/30">
                        Cross-Date Checklist
                    </span>
                </div>
                <p class="text-xs text-slate-300 mt-1 max-w-xl">
                    View, search, and checklist records across different dates (e.g. September 22&ndash;24) in one unified list with selective PDF download.
                </p>
            </div>

            <form method="GET" action="{{ route('reports.range') }}" class="flex items-center gap-2 flex-wrap">
                <div class="flex items-center gap-1.5 bg-slate-800/90 px-3 py-1.5 rounded-xl border border-slate-700 text-xs">
                    <span class="text-slate-400 font-semibold">Vehicle:</span>
                    <select name="device" class="bg-slate-900 border border-slate-700 rounded-lg text-xs text-white px-2 py-1 outline-none focus:border-blue-500 max-w-[150px]">
                        <option value="all">All Vehicles</option>
                        @foreach($vehicles ?? [] as $veh)
                            @php $devName = $veh->device?->device_name ?: ($veh->equipment_code ?: $veh->plate_number); @endphp
                            <option value="{{ $devName }}">
                                {{ $veh->equipment_code }} — {{ $veh->model ?: 'No model' }}
                            </option>
                        @endforeach
                    </select>
                    <span class="text-slate-400 font-semibold ml-1">From:</span>
                    <input type="date" name="start_date" required
                           value="{{ request('start_date', $reports->first()?->report_date?->copy()->subDays(2)->format('Y-m-d') ?? now()->subDays(2)->format('Y-m-d')) }}"
                           class="bg-slate-900 border border-slate-700 rounded-lg text-xs text-white px-2 py-1 outline-none focus:border-blue-500">
                    <span class="text-slate-400 font-semibold ml-1">To:</span>
                    <input type="date" name="end_date" required
                           value="{{ request('end_date', $reports->first()?->report_date?->format('Y-m-d') ?? now()->format('Y-m-d')) }}"
                           class="bg-slate-900 border border-slate-700 rounded-lg text-xs text-white px-2 py-1 outline-none focus:border-blue-500">
                </div>
                <button type="submit"
                        class="inline-flex items-center gap-1.5 rounded-xl bg-blue-600 hover:bg-blue-500 text-white px-4 py-2 text-xs font-bold transition-all shadow-sm cursor-pointer whitespace-nowrap">
                    <span>Explore Dates &rarr;</span>
                </button>
            </form>
        </div>

        {{-- Filter Bar --}}
        <form method="GET" action="{{ route('reports.index') }}" class="flex flex-wrap items-center gap-3">
            <input type="search" name="search" value="{{ request('search') }}" placeholder="Search date, vehicle, or driver" aria-label="Search reports by date, vehicle, or driver"
                   class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm focus:border-blue-500 focus:ring-1 focus:ring-blue-500 outline-none">
            <select name="status" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm focus:border-blue-500 focus:ring-1 focus:ring-blue-500 outline-none">
                <option value="">All Status</option>
                <option value="draft" @selected(request('status') === 'draft')>Saved / Editable</option>
                <option value="completed" @selected(request('status') === 'completed')>Completed</option>
            </select>
            <button type="submit" class="rounded-lg bg-slate-700 px-4 py-2 text-sm font-medium text-white hover:bg-slate-800 transition-colors">Filter</button>
            @if(request()->hasAny(['search', 'status']))
                <a href="{{ route('reports.index') }}" class="text-sm text-slate-500 hover:text-slate-700">Clear</a>
            @endif
        </form>

        {{-- Table --}}
        <div class="rounded-xl bg-white shadow-sm border border-slate-200 overflow-hidden">
            <table class="min-w-full divide-y divide-slate-200">
                <thead class="bg-slate-50">
                    <tr>
                        <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wide text-slate-500">Report Date</th>
                        <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wide text-slate-500">Type</th>
                        <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wide text-slate-500">Records</th>
                        <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wide text-slate-500">Status</th>
                        <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wide text-slate-500">Remarks</th>
                        <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wide text-slate-500">Created</th>
                        <th class="px-6 py-3 text-right text-xs font-semibold uppercase tracking-wide text-slate-500">Actions</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 bg-white">
                    @forelse($reports as $report)
                        <tr class="hover:bg-slate-50 transition-colors">
                            <td class="px-6 py-4 text-sm font-semibold text-slate-800">
                                {{ $report->report_date->format('F j, Y') }}@if($report->end_date && !$report->end_date->isSameDay($report->report_date)) – {{ $report->end_date->format('F j, Y') }}@endif
                                @if($report->report_date->isToday())
                                    <span class="ml-2 inline-flex items-center rounded-full bg-blue-100 px-2 py-0.5 text-[10px] font-medium text-blue-700">Today</span>
                                @endif
                            </td>
                            <td class="px-6 py-4 text-sm text-slate-600">
                                {{ $report->report_type_label }}
                                @if($report->driver_focus_name)<span class="mt-1 block font-semibold text-blue-700">Driver: {{ $report->driver_focus_name }}</span>@endif
                                @if($report->isIdlingParkingReport())
                                    @php
                                        $deviceNames = $report->longIdlingRecords->pluck('device_name')->filter()->unique()->values();
                                    @endphp
                                    <span class="mt-1 block text-xs text-slate-600">
                                        Vehicle{{ $deviceNames->count() === 1 ? '' : 's' }}: {{ $deviceNames->take(4)->join(', ') }}
                                        @if($deviceNames->count() > 4)
                                            +{{ $deviceNames->count() - 4 }} more
                                        @endif
                                    </span>
                                @endif
                            </td>
                            <td class="px-6 py-4 text-sm text-slate-600">{{ $report->long_idling_records_count }}</td>
                            <td class="px-6 py-4">
                                @if($report->isCompleted())
                                    <span class="inline-flex items-center rounded-full bg-emerald-100 px-2.5 py-0.5 text-xs font-medium text-emerald-800">Completed</span>
                                @else
                                    <span class="inline-flex items-center rounded-full {{ $report->isIdlingParkingReport() ? 'bg-blue-100 text-blue-800' : 'bg-amber-100 text-amber-800' }} px-2.5 py-0.5 text-xs font-medium">{{ $report->status_label }}</span>
                                @endif
                            </td>
                            <td class="px-6 py-4 text-sm text-slate-500 max-w-xs truncate">{{ $report->remarks ?? '—' }}</td>
                            <td class="px-6 py-4 text-xs text-slate-400">{{ $report->created_at->format('M j, Y') }}</td>
                            <td class="px-6 py-4 text-right">
                                <div class="flex items-center justify-end gap-2">
                                    <a href="{{ route('reports.show', $report) }}"
                                       class="inline-flex items-center gap-1 rounded-md bg-slate-100 px-2.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-200 transition-colors">
                                        <svg class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M2.036 12.322a1.012 1.012 0 0 1 0-.639C3.423 7.51 7.36 4.5 12 4.5c4.638 0 8.573 3.007 9.963 7.178.07.207.07.431 0 .639C20.577 16.49 16.64 19.5 12 19.5c-4.641 0-8.573-3.007-9.964-7.178Z" /><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 1 1-6 0 3 3 0 0 1 6 0Z" /></svg>
                                        Open
                                    </a>
                                    <a href="{{ route('reports.generatePdf', $report) }}" target="_blank"
                                       class="inline-flex items-center gap-1 rounded-md bg-red-50 px-2.5 py-1.5 text-xs font-medium text-red-700 hover:bg-red-100 transition-colors">
                                        <svg class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M19.5 14.25v-2.625a3.375 3.375 0 0 0-3.375-3.375h-1.5A1.125 1.125 0 0 1 13.5 7.125v-1.5a3.375 3.375 0 0 0-3.375-3.375H8.25m.75 12 3 3m0 0 3-3m-3 3v-6m-1.5-9H5.625c-.621 0-1.125.504-1.125 1.125v17.25c0 .621.504 1.125 1.125 1.125h12.75c.621 0 1.125-.504 1.125-1.125V11.25a9 9 0 0 0-9-9Z" /></svg>
                                        PDF
                                    </a>
                                    <a href="{{ route('reports.exportExcel', $report) }}"
                                       class="inline-flex items-center gap-1 rounded-md bg-emerald-50 px-2.5 py-1.5 text-xs font-medium text-emerald-700 hover:bg-emerald-100 transition-colors">
                                        <svg class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M3 16.5v2.25A2.25 2.25 0 0 0 5.25 21h13.5A2.25 2.25 0 0 0 21 18.75V16.5M16.5 12 12 16.5m0 0L7.5 12m4.5 4.5V3" /></svg>
                                        Excel
                                    </a>
                                    <form method="POST" action="{{ route('reports.destroy', $report) }}"
                                          onsubmit="return confirm('Delete this report and all its records? This cannot be undone.')">
                                        @csrf @method('DELETE')
                                        <button type="submit"
                                            class="inline-flex items-center gap-1 rounded-md bg-red-50 px-2.5 py-1.5 text-xs font-medium text-red-600 hover:bg-red-100 transition-colors cursor-pointer">
                                            <svg class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="m14.74 9-.346 9m-4.788 0L9.26 9m9.968-3.21c.342.052.682.107 1.022.166m-1.022-.165L18.16 19.673a2.25 2.25 0 0 1-2.244 2.077H8.084a2.25 2.25 0 0 1-2.244-2.077L4.772 5.79m14.456 0a48.108 48.108 0 0 0-3.478-.397m-12 .562c.34-.059.68-.114 1.022-.165m0 0a48.11 48.11 0 0 1 3.478-.397m7.5 0v-.916c0-1.18-.91-2.164-2.09-2.201a51.964 51.964 0 0 0-3.32 0c-1.18.037-2.09 1.022-2.09 2.201v.916m7.5 0a48.667 48.667 0 0 0-7.5 0" /></svg>
                                            Delete
                                        </button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="px-6 py-16 text-center">
                                <div class="flex flex-col items-center gap-3">
                                    <svg class="h-12 w-12 text-slate-300" fill="none" viewBox="0 0 24 24" stroke-width="1" stroke="currentColor">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M19.5 14.25v-2.625a3.375 3.375 0 0 0-3.375-3.375h-1.5A1.125 1.125 0 0 1 13.5 7.125v-1.5a3.375 3.375 0 0 0-3.375-3.375H8.25m0 12.75h7.5m-7.5 3H12M10.5 2.25H5.625c-.621 0-1.125.504-1.125 1.125v17.25c0 .621.504 1.125 1.125 1.125h12.75c.621 0 1.125-.504 1.125-1.125V11.25a9 9 0 0 0-9-9Z" />
                                    </svg>
                                    <p class="text-sm font-medium text-slate-400">No reports found</p>
                                    <a href="{{ route('reports.range') }}"
                   class="inline-flex items-center gap-2 rounded-lg border border-slate-300 bg-white px-3.5 py-2.5 text-sm font-semibold text-slate-700 hover:bg-slate-50 transition-colors shadow-xs">
                    <svg class="h-4 w-4 text-blue-600" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M6.75 3v2.25M17.25 3v2.253M3 18.75V7.5a2.25 2.25 0 0 1 2.25-2.25h13.5A2.25 2.25 0 0 1 21 7.5v11.25m-18 0A2.25 2.25 0 0 0 5.25 21h13.5A2.25 2.25 0 0 0 21 18.75m-18 0v-7.5A2.25 2.25 0 0 1 5.25 9h13.5A2.25 2.25 0 0 1 21 9v7.5" /></svg>
                    Multi-Date Explorer
                </a>
                <a href="{{ route('reports.create') }}" class="text-sm text-blue-600 hover:underline">Create your first report &rarr;</a>
                                </div>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        {{-- Pagination --}}
        @if($reports->hasPages())
            <div>{{ $reports->links() }}</div>
        @endif

    </div>
</x-app-layout>
