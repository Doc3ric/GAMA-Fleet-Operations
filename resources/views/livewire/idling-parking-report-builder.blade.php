<div class="space-y-6">
    <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm sm:p-6">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <div>
                <p class="text-xs font-bold uppercase tracking-widest text-blue-700">Supervisor report</p>
                <h1 class="mt-1 text-2xl font-bold tracking-tight text-slate-900">{{ $reportId ? 'Edit ' : 'Create ' }}{{ $mode === 'company' ? 'Company Issued Vehicle Idling & Parked Report' : ($mode === 'driver' ? 'Driver Idling & Parked Report' : 'Long Idling & Parked Report') }}</h1>
                <p class="mt-1 max-w-2xl text-sm text-slate-600">Pick the GPS stops to include, confirm their driver and location, then save the report for your supervisor.</p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                @if($reportId)
                    <span class="rounded-full px-3 py-1 text-xs font-bold {{ $reportStatus === 'completed' ? 'bg-emerald-50 text-emerald-800' : 'bg-blue-50 text-blue-800' }}">{{ $reportStatus === 'completed' ? 'Completed' : 'Saved' }} report</span>
                    <a href="{{ route('reports.exportExcel', $reportId) }}" class="rounded-lg border border-slate-200 px-3 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50">Excel</a>
                    <a href="{{ route('reports.generatePdf', $reportId) }}" class="rounded-lg border border-slate-200 px-3 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50">PDF</a>
                @endif
                <a href="{{ route('idling-parking.index') }}" class="rounded-lg border border-slate-200 px-3 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50">Back to GPS events</a>
            </div>
        </div>
    </div>

    @if($reportId)
        <div class="rounded-xl border border-blue-200 bg-blue-50 px-4 py-3 text-sm text-blue-950">
            <span class="font-bold">{{ $mode === 'company' ? 'Company issued vehicle report' : ($mode === 'driver' ? 'Specific-driver report' : 'Standard report') }}</span>
            @if($mode === 'standard' && $reportStatus === 'draft')
                <a href="{{ route('idling-parking.reports.builder', ['report_id' => $reportId, 'mode' => 'driver']) }}" class="ml-2 font-bold text-blue-800 underline underline-offset-2 hover:text-blue-950">Make this a specific-driver report</a>
            @endif
        </div>
    @else
        <div class="grid gap-3 sm:grid-cols-3" aria-label="Report type">
            <a href="{{ route('idling-parking.reports.builder', ['date' => $reportDate, 'end_date' => $endDate]) }}" class="rounded-2xl border p-4 shadow-sm {{ $mode === 'standard' ? 'border-blue-500 bg-blue-50 text-blue-900' : 'border-slate-200 bg-white text-slate-700 hover:border-blue-300' }}">
                <span class="block text-sm font-bold">Long Idling &amp; Parked Report</span>
                <span class="mt-1 block text-xs">Choose the driver for each event.</span>
            </a>
            <a href="{{ route('idling-parking.reports.builder', ['mode' => 'driver', 'date' => $reportDate, 'end_date' => $endDate]) }}" class="rounded-2xl border p-4 shadow-sm {{ $mode === 'driver' ? 'border-blue-500 bg-blue-50 text-blue-900' : 'border-slate-200 bg-white text-slate-700 hover:border-blue-300' }}">
                <span class="block text-sm font-bold">Report for a Specific Driver</span>
                <span class="mt-1 block text-xs">Enter one driver first, then choose dates and vehicles.</span>
            </a>
            <a href="{{ route('idling-parking.reports.builder', ['mode' => 'company', 'date' => $reportDate, 'end_date' => $endDate]) }}" class="rounded-2xl border p-4 shadow-sm {{ $mode === 'company' ? 'border-blue-500 bg-blue-50 text-blue-900' : 'border-slate-200 bg-white text-slate-700 hover:border-blue-300' }}">
                <span class="block text-sm font-bold">Company Issued Vehicle Report</span>
                <span class="mt-1 block text-xs">One driver; each stop can use a different vehicle or device. Stop times, geolocation, and site images are required.</span>
            </a>
        </div>
    @endif

    @if(in_array($mode, ['driver', 'company'], true))
        <section class="rounded-2xl border border-blue-200 bg-white p-5 shadow-sm sm:p-6" aria-labelledby="focus-driver-heading">
            <h2 id="focus-driver-heading" class="text-base font-bold text-slate-900">{{ $mode === 'company' ? 'Assigned driver' : 'Specific driver' }}</h2>
            <p class="mt-1 text-xs text-slate-600">Confirm that this driver was responsible for every event in the report. Saving applies the name to all included rows.</p>
            <label for="focus-driver-name" class="mt-4 block text-sm font-semibold text-slate-700">Driver name <span class="text-red-600">*</span></label>
            <input id="focus-driver-name" type="text" wire:model.live.debounce.300ms="focusDriverName" maxlength="255" autocomplete="off" placeholder="Enter the driver's full name" class="mt-1.5 w-full rounded-xl border-slate-300 text-sm focus:border-blue-500 focus:ring-blue-500" @disabled($reportStatus === 'completed')>
            @error('focusDriverName') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
        </section>
    @endif

    @if($reportStatus === 'completed')
        <div class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">This report is complete. <a href="{{ route('reports.show', $reportId) }}" class="font-bold underline">Open the report</a> and choose Reopen for editing to make changes.</div>
    @endif

    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm sm:p-6" aria-labelledby="report-period-heading">
        <div class="mb-5 flex items-start gap-3">
            <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-blue-600 text-sm font-bold text-white">1</span>
            <div>
                <h2 id="report-period-heading" class="text-base font-bold text-slate-900">Choose dates and vehicle</h2>
                <p class="text-sm text-slate-500">Events can come from more than one day.</p>
            </div>
        </div>
        <div class="grid gap-4 md:grid-cols-3">
            <div wire:key="incident-range-picker-{{ $reportDate }}-{{ $endDate }}"
                 x-data="{
                    open: false,
                    start: @js($reportDate),
                    end: @js($endDate),
                    cursorYear: 0,
                    cursorMonth: 0,
                    today: @js(now()->setTimezone(config('fleet_reconciliation.reporting_timezone', 'Asia/Manila'))->toDateString()),
                    init() { this.moveTo(this.start || this.today) },
                    moveTo(value) { const selected = new Date(value + 'T00:00:00'); const date = new Date(selected.getFullYear(), selected.getMonth() - 1, 1); this.cursorYear = date.getFullYear(); this.cursorMonth = date.getMonth() },
                    month(offset) { return new Date(this.cursorYear, this.cursorMonth + offset, 1) },
                    monthLabel(offset) { return this.month(offset).toLocaleDateString('en-US', { month: 'long', year: 'numeric' }) },
                    dateKey(date) { return date.getFullYear() + '-' + String(date.getMonth() + 1).padStart(2, '0') + '-' + String(date.getDate()).padStart(2, '0') },
                    days(offset) {
                        const first = this.month(offset);
                        const count = new Date(first.getFullYear(), first.getMonth() + 1, 0).getDate();
                        const days = [];
                        for (let blank = 0; blank < first.getDay(); blank++) days.push({ date: null, day: '' });
                        for (let day = 1; day <= count; day++) days.push({ date: this.dateKey(new Date(first.getFullYear(), first.getMonth(), day)), day });
                        while (days.length < 42) days.push({ date: null, day: '' });
                        return days;
                    },
                    shift(months) { const date = new Date(this.cursorYear, this.cursorMonth + months, 1); this.cursorYear = date.getFullYear(); this.cursorMonth = date.getMonth() },
                    choose(date) {
                        if (!date) return;
                        if (!this.start || this.end) { this.start = date; this.end = ''; return }
                        if (date < this.start) { this.end = this.start; this.start = date } else { this.end = date }
                    },
                    preset(days) { const last = new Date(this.today + 'T00:00:00'); const first = new Date(last); first.setDate(first.getDate() - days + 1); this.start = this.dateKey(first); this.end = this.dateKey(last); this.moveTo(this.start) },
                    label(date) { return date ? new Date(date + 'T00:00:00').toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' }) : '' },
                    openPicker() { this.start = this.$wire.get('reportDate'); this.end = this.$wire.get('endDate'); this.moveTo(this.start); this.open = true },
                    async apply() {
                        if (!this.start) return;
                        const end = this.end || this.start;
                        await this.$wire.setDateRange(this.start, end);
                        if (this.$wire.get('reportDate') <= this.start && this.$wire.get('endDate') >= end) this.open = false;
                    }
                 }"
                 @click.outside="open = false" @keydown.escape.window="open = false"
                 class="relative md:col-span-2">
                <label for="incident-range" class="mb-1.5 block text-sm font-semibold text-slate-700">Date range</label>
                <button id="incident-range" type="button" @click="open ? open = false : openPicker()" :aria-expanded="open.toString()" aria-haspopup="dialog"
                        class="flex w-full items-center justify-between gap-3 rounded-xl border border-slate-300 bg-white px-4 py-2.5 text-left text-sm hover:border-blue-400 focus:outline-none focus:ring-2 focus:ring-blue-200">
                    <span class="flex items-center gap-3"><svg class="h-4 w-4 text-blue-600" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M8 2v4m8-4v4M3 10h18M5 4h14a2 2 0 0 1 2 2v13a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2Z" /></svg><span>{{ $reportDate === $endDate ? \Carbon\Carbon::parse($reportDate)->format('M j, Y') : \Carbon\Carbon::parse($reportDate)->format('M j, Y').' – '.\Carbon\Carbon::parse($endDate)->format('M j, Y') }}</span></span>
                    <span class="text-xs font-semibold text-blue-700">Change</span>
                </button>
                <div x-show="open" x-cloak style="display: none" role="dialog" aria-label="Choose report date range"
                     class="absolute left-0 top-full z-50 mt-2 max-h-[80vh] w-[calc(100vw-3rem)] max-w-2xl overflow-y-auto rounded-2xl border border-slate-200 bg-white p-4 shadow-xl sm:p-5">
                    <div class="mb-4 flex flex-wrap items-center gap-2">
                        <button type="button" @click="preset(1)" class="rounded-lg bg-slate-100 px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-200">Today</button>
                        <button type="button" @click="preset(7)" class="rounded-lg bg-slate-100 px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-200">Last 7 days</button>
                        <button type="button" @click="preset(30)" class="rounded-lg bg-slate-100 px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-200">Last 30 days</button>
                        <span class="ml-auto text-xs text-slate-500">Choose a start and end day</span>
                    </div>
                    <div class="mb-4 grid gap-3 sm:grid-cols-2">
                        <label class="text-xs font-semibold text-slate-700">Start date
                            <input type="date" x-model="start" @change="if (start) moveTo(start); if (end && end < start) end = ''" class="mt-1 block w-full rounded-lg border-slate-300 text-sm focus:border-blue-500 focus:ring-blue-500">
                        </label>
                        <label class="text-xs font-semibold text-slate-700">End date
                            <input type="date" x-model="end" :min="start || null" class="mt-1 block w-full rounded-lg border-slate-300 text-sm focus:border-blue-500 focus:ring-blue-500">
                        </label>
                    </div>
                    <div class="grid gap-5 sm:grid-cols-2">
                        <template x-for="offset in [0, 1]" :key="offset">
                            <div>
                                <div class="mb-3 flex items-center justify-between">
                                    <button type="button" x-show="offset === 0" @click="shift(-1)" aria-label="Previous month" class="rounded-lg px-2 py-1 text-slate-600 hover:bg-slate-100">‹</button>
                                    <span x-show="offset === 1" class="w-7"></span>
                                    <span x-text="monthLabel(offset)" class="text-sm font-bold text-slate-800"></span>
                                    <button type="button" x-show="offset === 1" @click="shift(1)" aria-label="Next month" class="rounded-lg px-2 py-1 text-slate-600 hover:bg-slate-100">›</button>
                                    <span x-show="offset === 0" class="w-7"></span>
                                </div>
                                <div class="grid grid-cols-7 text-center text-[11px] font-semibold text-slate-400">
                                    <template x-for="weekday in ['Su', 'Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa']" :key="weekday"><span x-text="weekday" class="py-1"></span></template>
                                </div>
                                <div class="grid grid-cols-7 gap-0.5">
                                    <template x-for="(day, index) in days(offset)" :key="index">
                                        <button type="button" @click="choose(day.date)" :disabled="!day.date" x-text="day.day" :aria-label="day.date || undefined"
                                                :class="day.date && (day.date === start || day.date === end) ? 'bg-blue-600 text-white font-bold' : day.date && end && day.date > start && day.date < end ? 'bg-blue-50 text-blue-800' : 'text-slate-700 hover:bg-slate-100'"
                                                class="h-9 rounded-lg text-xs disabled:cursor-default"></button>
                                    </template>
                                </div>
                            </div>
                        </template>
                    </div>
                    <div class="mt-4 flex flex-wrap items-center justify-between gap-3 border-t border-slate-100 pt-4">
                        <p class="text-xs text-slate-600"><span x-text="label(start)"></span><span x-show="end && end !== start"> – <span x-text="label(end)"></span></span></p>
                        <div class="flex gap-2">
                            <button type="button" @click="open = false" class="rounded-lg border border-slate-200 px-4 py-2 text-xs font-semibold text-slate-600">Cancel</button>
                            <button type="button" @click="apply()" :disabled="!start || (end && end < start)" class="rounded-lg bg-blue-600 px-4 py-2 text-xs font-bold text-white hover:bg-blue-700 disabled:opacity-50">Apply range</button>
                        </div>
                    </div>
                </div>
                @error('reportDate') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                @error('endDate') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                @if(count($rows) > 0)<p class="mt-1 text-xs text-slate-500">Choose any date. The report range expands automatically to keep your added events.</p>@endif
            </div>
            <div>
                <label for="incident-vehicle" class="mb-1.5 block text-sm font-semibold text-slate-700">Vehicle or device</label>
                <select id="incident-vehicle" wire:key="incident-vehicle-{{ $selectedVehicleId ?? 'none' }}-{{ $selectedDeviceId ?? 'none' }}-{{ $reportDate }}-{{ $endDate }}"
                        wire:change="selectVehicle($event.target.value)"
                        x-init="$nextTick(() => { if ($el.value && !$wire.get('selectedVehicleId') && !$wire.get('selectedDeviceId')) $wire.selectVehicle($el.value) })"
                        @focus="if ($el.value && !$wire.get('selectedVehicleId') && !$wire.get('selectedDeviceId')) $wire.selectVehicle($el.value)"
                        class="w-full rounded-xl border-slate-300 text-sm focus:border-blue-500 focus:ring-blue-500" @disabled($reportStatus === 'completed')>
                    <option value="">Select a vehicle or device</option>
                    @foreach($vehicles as $vehicle)
                        <option value="{{ $vehicle->id }}" @selected($selectedVehicleId === $vehicle->id)>{{ $vehicle->equipment_code ?: $vehicle->plate_number }} · {{ $vehicle->device?->device_name ?: 'No GPS device' }}</option>
                    @endforeach
                    @foreach($unmappedDevices as $device)
                        <option value="device:{{ $device->id }}" @selected($selectedDeviceId === $device->id)>{{ $device->device_name }} · Unpaired TrackSolid device</option>
                    @endforeach
                </select>
                <p wire:loading wire:target="selectVehicle" class="mt-1 text-xs font-semibold text-blue-700">Checking this vehicle’s recorded GPS stops...</p>
                <p class="mt-1 text-xs text-slate-500">Choose an existing vehicle or device. Unpaired devices can be reported with manually entered stop details.</p>
                @if($reportStatus !== 'completed')
                    <div class="mt-3 flex flex-wrap gap-2">
                        <input type="text" wire:model="deviceLookup" maxlength="100" autocomplete="off" placeholder="TrackSolid device name or IMEI, e.g. KBJ-9042" aria-label="TrackSolid device name or IMEI" class="min-w-48 flex-1 rounded-xl border-slate-300 text-sm focus:border-blue-500 focus:ring-blue-500">
                        <button type="button" wire:click="syncTrackSolidDevice" wire:loading.attr="disabled" wire:target="syncTrackSolidDevice" class="rounded-xl border border-blue-200 bg-blue-50 px-4 py-2 text-xs font-bold text-blue-800 hover:bg-blue-100 disabled:opacity-50">Sync device from TrackSolid</button>
                    </div>
                    @error('deviceLookup') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                @endif
            </div>
        </div>
    </section>

    <section class="rounded-2xl border border-slate-200 bg-white shadow-sm" aria-labelledby="available-events-heading">
        <div class="flex flex-wrap items-start justify-between gap-3 border-b border-slate-100 px-5 py-5 sm:px-6">
            <div class="flex items-start gap-3">
                <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-blue-600 text-sm font-bold text-white">2</span>
                <div>
                    <h2 id="available-events-heading" class="text-base font-bold text-slate-900">Add recorded events</h2>
                    <p class="text-sm text-slate-500">Select the exact stops to include in the report.</p>
                </div>
            </div>
            @if($selectedVehicleId || $selectedDeviceId)
                <div class="flex flex-wrap items-center gap-2">
                    <span class="rounded-full bg-slate-100 px-3 py-1 text-xs font-semibold text-slate-600">{{ $availableEvents->count() }} recorded events</span>
                    @if($availableEvents->isNotEmpty() && $reportStatus !== 'completed')
                        <button type="button" wire:click="loadGpsHistory" wire:loading.attr="disabled" wire:target="loadGpsHistory" class="rounded-lg border border-blue-200 bg-white px-3 py-2 text-xs font-bold text-blue-800 hover:bg-blue-50 disabled:opacity-50"><span wire:loading.remove wire:target="loadGpsHistory">Refresh GPS stops</span><span wire:loading wire:target="loadGpsHistory">Checking TrackSolid...</span></button>
                    @endif
                    <button type="button" wire:click="addManualRow" @disabled($reportStatus === 'completed') class="rounded-lg border border-blue-200 bg-blue-50 px-3 py-2 text-xs font-bold text-blue-800 hover:bg-blue-100 disabled:opacity-50">{{ $selectedVehicleHasRow || $selectedDeviceHasRow ? 'Add another manual stop' : 'Add manual stop' }}</button>
                </div>
            @endif
        </div>

        @if($locationFeedback)
            <p class="mx-5 mt-4 rounded-lg bg-emerald-50 px-4 py-3 text-xs font-semibold text-emerald-800 sm:mx-6">{{ $locationFeedback }}</p>
        @endif
        @if($locationError)
            <p class="mx-5 mt-4 rounded-lg bg-amber-50 px-4 py-3 text-xs text-amber-800 sm:mx-6">{{ $locationError }}</p>
        @endif

        @if($selectedVehicleId)
            <div class="flex flex-wrap items-center gap-3 border-b border-slate-100 px-5 py-3 sm:px-6">
                <label class="flex items-center gap-2 text-xs font-semibold text-slate-600">
                    Minimum stay
                    <select wire:model.live="minimumMinutes" class="rounded-lg border-slate-200 py-1.5 text-xs focus:border-blue-500 focus:ring-blue-500">
                        <option value="0">Any duration</option>
                        <option value="5">5+ minutes</option>
                        <option value="10">10+ minutes</option>
                        <option value="15">15+ minutes</option>
                        <option value="30">30+ minutes</option>
                        <option value="60">1+ hour</option>
                        <option value="120">2+ hours</option>
                        <option value="360">6+ hours</option>
                    </select>
                </label>
                <label class="flex items-center gap-2 text-xs font-semibold text-slate-600">
                    Order
                    <select wire:model.live="durationSort" class="rounded-lg border-slate-200 py-1.5 text-xs focus:border-blue-500 focus:ring-blue-500">
                        <option value="longest">Longest first</option>
                        <option value="newest">Newest first</option>
                    </select>
                </label>
                <span class="text-xs text-slate-400">Applies to both idling and parking events</span>
            </div>
        @endif

        @if(! $selectedVehicleId && ! $selectedDeviceId)
            <div class="px-5 py-10 text-center sm:px-6">
                <div class="mx-auto flex h-10 w-10 items-center justify-center rounded-full bg-blue-50 text-blue-700"><svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6l4 2m5-2a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z" /></svg></div>
                <p class="mt-3 text-sm font-semibold text-slate-800">Choose a vehicle or device to add stops</p>
                <p class="mt-1 text-xs text-slate-500">The list will show idling and parking stops in your date range.</p>
            </div>
        @elseif($selectedDeviceId)
            <div class="px-5 py-8 text-center sm:px-6">
                <p class="text-sm font-semibold text-slate-800">Unpaired TrackSolid device selected</p>
                <p class="mt-1 text-xs text-slate-500">Enter the stop times, driver, location, and evidence in the manual row below. Manual entries are labelled as unverified by GPS.</p>
                @if(! $selectedDeviceHasRow && $reportStatus !== 'completed')
                    <button type="button" wire:click="addManualRow" class="mt-3 rounded-lg border border-blue-200 bg-blue-50 px-4 py-2 text-xs font-bold text-blue-800">Add manual stop</button>
                @endif
            </div>
        @elseif($availableEvents->isEmpty())
            <div class="px-5 py-10 text-center sm:px-6">
                <p class="text-sm font-semibold text-slate-800">{{ $minimumMinutes > 0 ? 'No events meet the minimum stay' : 'No idling or parking events found' }}</p>
                <p class="mt-1 text-xs text-slate-500">{{ $minimumMinutes > 0 ? 'Choose a shorter minimum stay to see more events.' : 'No stops have been loaded for this vehicle in the selected dates. Check its TrackSolid GPS history or enter the stop manually.' }}</p>
                @if($minimumMinutes === 0 && $reportStatus !== 'completed')
                    <div class="mt-3 flex flex-wrap items-center justify-center gap-2">
                        <button type="button" wire:click="loadGpsHistory" wire:loading.attr="disabled" wire:target="loadGpsHistory" class="rounded-lg bg-blue-600 px-4 py-2 text-xs font-bold text-white hover:bg-blue-700 disabled:opacity-50"><span wire:loading.remove wire:target="loadGpsHistory">Load GPS stops from TrackSolid</span><span wire:loading wire:target="loadGpsHistory">Loading GPS history...</span></button>
                        @if($selectedVehicleHasRow)
                            <a href="#report-events-heading" class="rounded-lg border border-slate-200 px-4 py-2 text-xs font-bold text-slate-700 hover:bg-slate-50">Go to vehicle row</a>
                        @else
                            <button type="button" wire:click="addManualRow" class="rounded-lg border border-slate-200 px-4 py-2 text-xs font-bold text-slate-700 hover:bg-slate-50">Add manual row</button>
                        @endif
                    </div>
                @endif
            </div>
        @else
            <div x-data="{ query: '', state: 'all', matches(card) { return (this.state === 'all' || card.dataset.eventState === this.state) && card.dataset.eventSearch.includes(this.query.trim().toLowerCase()) } }" class="p-5 sm:p-6">
                <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <label class="block flex-1 sm:max-w-md">
                        <span class="sr-only">Search recorded events</span>
                        <input type="search" x-model="query" placeholder="Search events by time or location" class="w-full rounded-xl border-slate-300 text-sm focus:border-blue-500 focus:ring-blue-500">
                    </label>
                    <div class="inline-flex w-fit rounded-xl bg-slate-100 p-1 text-xs font-semibold" aria-label="Filter events by state">
                        <button type="button" @click="state = 'all'" :class="state === 'all' ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-600'" class="rounded-lg px-3 py-1.5">All ({{ $availableEvents->count() }})</button>
                        <button type="button" @click="state = 'idling'" :class="state === 'idling' ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-600'" class="rounded-lg px-3 py-1.5">Idling ({{ $availableEvents->where('event_type', 'idling')->count() }})</button>
                        <button type="button" @click="state = 'parking'" :class="state === 'parking' ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-600'" class="rounded-lg px-3 py-1.5">Parked ({{ $availableEvents->where('event_type', 'parking')->count() }})</button>
                    </div>
                </div>
                <div x-ref="eventList" class="mt-4 grid max-h-96 gap-3 overflow-y-auto overscroll-contain pr-1 md:grid-cols-2">
                    @foreach($availableEvents as $event)
                        @php($hasGpsFix = $event->latitude !== null && $event->longitude !== null && abs($event->latitude) <= 90 && abs($event->longitude) <= 180 && ! ($event->latitude == 0.0 && $event->longitude == 0.0))
                        <article wire:key="available-event-{{ $event->id }}" data-event-card data-event-state="{{ $event->event_type }}"
                                 data-event-search="{{ strtolower($event->reportingStartTime()->format('M j, Y g:i A').' '.$event->event_type_label.' '.$event->formatted_duration.' '.($event->address ?? '').' '.$event->latitude.' '.$event->longitude) }}"
                                 x-show="matches($el)" class="flex min-w-0 flex-col justify-between gap-3 rounded-xl border border-slate-200 p-4 hover:border-blue-200 hover:bg-blue-50/30">
                            <div class="flex items-start justify-between gap-3">
                                <div class="min-w-0">
                                    <p class="font-semibold text-slate-900">{{ $event->reportingStartTime()->format('M j, Y') }} <span class="font-normal text-slate-400">·</span> {{ $event->reportingStartTime()->format('g:i A') }}</p>
                                    @if($event->address)
                                        <p class="mt-1 truncate text-xs text-slate-600" title="{{ $event->address }}">{{ $event->address }}</p>
                                    @elseif($hasGpsFix)
                                        <p class="mt-1 text-xs text-slate-600">GPS: {{ round($event->latitude, 5) }}, {{ round($event->longitude, 5) }}</p>
                                        <button type="button" wire:click="resolveEventLocation({{ $event->id }})" wire:loading.attr="disabled" wire:target="resolveEventLocation" class="mt-1 text-xs font-semibold text-blue-700 hover:underline disabled:opacity-50">Find place name</button>
                                    @else
                                        <p class="mt-1 text-xs text-amber-700">No GPS fix · Add the event to enter a location</p>
                                    @endif
                                </div>
                                <span class="shrink-0 rounded-full px-2 py-1 text-[11px] font-bold {{ $event->event_type === 'idling' ? 'bg-amber-50 text-amber-800' : 'bg-blue-50 text-blue-800' }}">{{ $event->event_type_label }}</span>
                            </div>
                            <div class="flex items-end justify-between gap-3">
                                <p class="text-xs text-slate-500">{{ $event->is_ongoing ? 'Ongoing' : 'Ended '.($event->reportingEndTime()?->format('g:i A') ?? '') }} <span class="mx-1">·</span> <strong class="text-slate-700">{{ $event->formatted_duration }}</strong></p>
                                @if(isset($rows[$event->id]))
                                    <span class="shrink-0 rounded-lg bg-emerald-50 px-3 py-1.5 text-xs font-bold text-emerald-700">Added</span>
                                @else
                                    <button type="button" wire:click="addEvent({{ $event->id }})" wire:loading.attr="disabled" wire:target="addEvent" @disabled($reportStatus === 'completed') class="shrink-0 rounded-lg bg-blue-600 px-3 py-1.5 text-xs font-bold text-white hover:bg-blue-700 disabled:opacity-50">Add event</button>
                                @endif
                            </div>
                        </article>
                    @endforeach
                </div>
                <p x-show="(query.trim() || state !== 'all') && ![...$root.querySelectorAll('[data-event-card]')].some(card => matches(card))" style="display: none" class="mt-4 rounded-lg bg-slate-50 px-4 py-5 text-center text-sm text-slate-500">No events match these filters.</p>
            </div>
        @endif
        @error('selectedEventId') <p class="px-6 pb-4 text-xs text-red-600">{{ $message }}</p> @enderror
    </section>

    <section class="space-y-4" aria-labelledby="report-events-heading">
        <div class="flex flex-wrap items-end justify-between gap-2">
            <div class="flex items-start gap-3">
                <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-blue-600 text-sm font-bold text-white">3</span>
                <div>
                    <h2 id="report-events-heading" class="text-base font-bold text-slate-900">Review events <span class="font-normal text-slate-500">({{ count($rows) }})</span></h2>
                    <p class="text-sm text-slate-500">Recorded GPS times are automatic. Enter the times for manual rows, then confirm each driver and location.</p>
                </div>
            </div>
        </div>
        @error('rows') <p class="rounded-xl bg-red-50 px-4 py-3 text-sm text-red-700">{{ $message }}</p> @enderror

        @forelse($rows as $eventId => $row)
            <article wire:key="incident-row-{{ $eventId }}" class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
                <div class="flex flex-wrap items-start justify-between gap-3 border-b border-slate-100 bg-slate-50/70 px-5 py-4 sm:px-6">
                    <div>
                        <div class="flex flex-wrap items-center gap-2">
                            <h3 class="font-bold text-slate-900">{{ $row['device_name'] }}</h3>
                            @if(($row['source'] ?? 'gps') === 'manual')<span class="rounded-full bg-violet-100 px-2 py-0.5 text-[11px] font-bold text-violet-800">Manual entry · Not GPS verified</span>@endif
                            @if($row['state'])<span class="rounded-full px-2 py-0.5 text-[11px] font-bold {{ $row['state'] === 'Idling' ? 'bg-amber-100 text-amber-800' : 'bg-blue-100 text-blue-800' }}">{{ $row['state'] }}</span>@endif
                            @if($row['record_id'])<span class="text-[11px] font-semibold text-emerald-700">Saved</span>@endif
                        </div>
                        <p class="mt-1 text-xs text-slate-500">{{ $row['plate_number'] ?: 'No plate' }} · {{ $row['date'] ?: 'Set date and time below' }}</p>
                    </div>
                    @if($reportStatus !== 'completed')
                        @if($row['record_id'])
                            <button type="button" @click="if (confirm('Remove this event and its saved images from the report?')) $wire.removeRow('{{ $eventId }}')" class="rounded-lg px-2 py-1 text-xs font-semibold text-red-600 hover:bg-red-50">Remove</button>
                        @else
                            <button type="button" wire:click="removeRow('{{ $eventId }}')" class="rounded-lg px-2 py-1 text-xs font-semibold text-red-600 hover:bg-red-50">Remove</button>
                        @endif
                    @endif
                </div>

                <div class="grid gap-5 px-5 py-5 sm:px-6">
                    <div class="space-y-4">
                        @if(($row['source'] ?? 'gps') === 'manual')
                            <div>
                                <label for="manual-vehicle-device-{{ $eventId }}" class="mb-1.5 block text-sm font-semibold text-slate-700">Vehicle or device <span class="text-red-600">*</span></label>
                                <select id="manual-vehicle-device-{{ $eventId }}" wire:key="manual-vehicle-device-{{ $eventId }}-{{ $row['vehicle_id'] ?? 'none' }}-{{ $row['device_id'] ?? 'none' }}" wire:change="changeManualRowVehicleDevice('{{ $eventId }}', $event.target.value)" class="w-full rounded-xl border-slate-300 text-sm focus:border-blue-500 focus:ring-blue-500" @disabled($reportStatus === 'completed')>
                                    <option value="" @selected(blank($row['vehicle_id'] ?? null) && blank($row['device_id'] ?? null))>Choose the correct vehicle or device</option>
                                    @foreach($vehicles as $vehicle)
                                        <option value="vehicle:{{ $vehicle->id }}" @selected((int) ($row['vehicle_id'] ?? 0) === $vehicle->id)>{{ $vehicle->equipment_code ?: $vehicle->plate_number }} · {{ $vehicle->device?->device_name ?: 'No GPS device' }}</option>
                                    @endforeach
                                    @foreach($unmappedDevices as $device)
                                        <option value="device:{{ $device->id }}" @selected(blank($row['vehicle_id'] ?? null) && (int) ($row['device_id'] ?? 0) === $device->id)>{{ $device->device_name }} · Unpaired TrackSolid device</option>
                                    @endforeach
                                </select>
                                <p class="mt-1 text-xs text-slate-500">Save the report to apply this correction to its PDF and Excel files.</p>
                                @error('rows.'.$eventId.'.vehicle_device') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                            </div>
                            <div class="grid gap-3 rounded-xl bg-violet-50 p-3 sm:grid-cols-3">
                                <label class="text-xs font-semibold text-slate-700">State <span class="text-red-600">*</span>
                                    <select wire:model="rows.{{ $eventId }}.state" class="mt-1 block w-full rounded-lg border-slate-300 text-sm focus:border-blue-500 focus:ring-blue-500" @disabled($reportStatus === 'completed')>
                                        <option value="">Select state</option><option value="Idling">Idling</option><option value="Parking">Parking</option>
                                    </select>
                                    @error('rows.'.$eventId.'.state') <span class="mt-1 block text-xs text-red-600">{{ $message }}</span> @enderror
                                </label>
                                <div class="text-xs font-semibold text-slate-700">
                                    <label for="manual-start-{{ $eventId }}">Start date and time <span class="text-red-600">*</span></label>
                                    <input id="manual-start-{{ $eventId }}" type="datetime-local" step="1" wire:model="rows.{{ $eventId }}.start_at" class="mt-1 block w-full rounded-lg border-slate-300 text-sm focus:border-blue-500 focus:ring-blue-500" @disabled($reportStatus === 'completed')>
                                    @error('rows.'.$eventId.'.start_at') <span class="mt-1 block text-xs text-red-600">{{ $message }}</span> @enderror
                                </div>
                                <div class="text-xs font-semibold text-slate-700">
                                    <label for="manual-end-{{ $eventId }}">End date and time <span class="text-red-600">*</span></label>
                                    <input id="manual-end-{{ $eventId }}" type="datetime-local" step="1" wire:model="rows.{{ $eventId }}.end_at" class="mt-1 block w-full rounded-lg border-slate-300 text-sm focus:border-blue-500 focus:ring-blue-500" @disabled($reportStatus === 'completed')>
                                    @error('rows.'.$eventId.'.end_at') <span class="mt-1 block text-xs text-red-600">{{ $message }}</span> @enderror
                                </div>
                                <p class="text-xs text-violet-800 sm:col-span-3">Set the hours, minutes, and seconds in each date-time field. Duration is calculated from those exact times when you save. Manual entries are identified in PDF and Excel.</p>
                            </div>
                        @else
                        <div class="grid grid-cols-3 gap-2 rounded-xl bg-slate-50 p-3 text-xs">
                            <div><span class="block text-slate-500">Start</span><strong class="mt-1 block text-slate-900">{{ $row['start_time'] }}</strong></div>
                            <div><span class="block text-slate-500">End</span><strong class="mt-1 block text-slate-900">{{ $row['end_time'] ?: 'Ongoing' }}</strong>@if($row['end_date'] && $row['end_date'] !== $row['date'])<span class="block text-[10px] text-slate-500">{{ $row['end_date'] }}</span>@endif</div>
                            <div><span class="block text-slate-500">Stay</span><strong class="mt-1 block text-slate-900">{{ $row['stay_time'] }}</strong>@if($row['is_ongoing'])<span class="block text-[10px] text-amber-700">Ongoing estimate</span>@endif</div>
                        </div>
                        @endif
                        <div>
                            <label for="incident-driver-{{ $eventId }}" class="mb-1.5 block text-sm font-semibold text-slate-700">Driver name <span class="text-red-600">*</span></label>
                            @if($mode !== 'standard')
                                <input id="incident-driver-{{ $eventId }}" type="text" wire:model.live.debounce.300ms="focusDriverName" maxlength="255" autocomplete="off" placeholder="Enter the driver's full name" class="w-full rounded-xl border-slate-300 text-sm focus:border-blue-500 focus:ring-blue-500" @disabled($reportStatus === 'completed')>
                            @else
                                <input id="incident-driver-{{ $eventId }}" type="text" wire:model="rows.{{ $eventId }}.driver_name" maxlength="255" placeholder="Driver at the time of the event" class="w-full rounded-xl border-slate-300 text-sm focus:border-blue-500 focus:ring-blue-500" @disabled($reportStatus === 'completed')>
                            @endif
                            @error('rows.'.$eventId.'.driver_name') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label for="incident-address-{{ $eventId }}" class="mb-1.5 block text-sm font-semibold text-slate-700">Location name <span class="text-red-600">*</span></label>
                            <input id="incident-address-{{ $eventId }}" type="text" wire:model="rows.{{ $eventId }}.address" maxlength="500" placeholder="Site, street, or landmark" class="w-full rounded-xl border-slate-300 text-sm focus:border-blue-500 focus:ring-blue-500" @disabled($reportStatus === 'completed')>
                            @if(blank($row['address']) && $row['latitude'] !== null && $row['longitude'] !== null && ! ($row['latitude'] == 0.0 && $row['longitude'] == 0.0))
                                <div class="mt-1 flex flex-wrap items-center gap-3 text-xs">
                                    <button type="button" wire:click="resolveEventLocation({{ $eventId }})" wire:loading.attr="disabled" wire:target="resolveEventLocation" class="font-semibold text-blue-700 hover:underline disabled:opacity-50" @disabled($reportStatus === 'completed')>Find from GPS</button>
                                    <a href="https://www.google.com/maps?q={{ $row['latitude'] }},{{ $row['longitude'] }}" target="_blank" rel="noopener noreferrer" class="text-slate-500 hover:underline">View GPS point</a>
                                </div>
                            @endif
                            @error('rows.'.$eventId.'.address') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div class="grid gap-3 rounded-xl border border-slate-200 bg-slate-50 p-4 sm:grid-cols-2">
                            <div class="sm:col-span-2">
                                <p class="text-sm font-semibold text-slate-800">Exact map location <span class="font-normal text-slate-500">{{ $mode === 'company' ? 'Required' : 'Optional' }}</span></p>
                                <p class="mt-1 text-xs text-slate-500">Paste a Google Maps link or enter both coordinates. The report will open the exact point in a new tab.</p>
                            </div>
                            <div>
                                <label for="incident-latitude-{{ $eventId }}" class="mb-1 block text-xs font-semibold text-slate-700">Latitude</label>
                                <input id="incident-latitude-{{ $eventId }}" type="number" step="any" min="-90" max="90" wire:model="rows.{{ $eventId }}.latitude" placeholder="8.472287" class="w-full rounded-lg border-slate-300 text-sm focus:border-blue-500 focus:ring-blue-500" @disabled($reportStatus === 'completed')>
                                @error('rows.'.$eventId.'.latitude') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                            </div>
                            <div>
                                <label for="incident-longitude-{{ $eventId }}" class="mb-1 block text-xs font-semibold text-slate-700">Longitude</label>
                                <input id="incident-longitude-{{ $eventId }}" type="number" step="any" min="-180" max="180" wire:model="rows.{{ $eventId }}.longitude" placeholder="124.654321" class="w-full rounded-lg border-slate-300 text-sm focus:border-blue-500 focus:ring-blue-500" @disabled($reportStatus === 'completed')>
                                @error('rows.'.$eventId.'.longitude') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                            </div>
                            <div class="sm:col-span-2">
                                <label for="incident-location-url-{{ $eventId }}" class="mb-1 block text-xs font-semibold text-slate-700">Location link</label>
                                <input id="incident-location-url-{{ $eventId }}" type="url" wire:model="rows.{{ $eventId }}.location_url" maxlength="2048" placeholder="https://maps.app.goo.gl/..." class="w-full rounded-lg border-slate-300 text-sm focus:border-blue-500 focus:ring-blue-500" @disabled($reportStatus === 'completed')>
                                @error('rows.'.$eventId.'.location_url') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                            </div>
                        </div>
                    </div>

                </div>

                <div x-data="{ hint: '', upload(file) { if (file) this.$wire.$uploadMultiple('photos.{{ $eventId }}', [file]); }, fromPaste(event) { const item = [...event.clipboardData.items].find(item => item.type.startsWith('image/')); if (item) { event.preventDefault(); this.upload(item.getAsFile()); this.hint = ''; } }, async paste() { if (navigator.clipboard?.read) { try { const items = await navigator.clipboard.read(); for (const item of items) { const type = item.types.find(type => type.startsWith('image/')); if (type) { const blob = await item.getType(type); this.upload(new File([blob], 'screenshot-' + Date.now() + '.png', { type })); this.hint = ''; return; } } } catch (error) {} } this.hint = 'Click here and press Ctrl+V to paste your screenshot.'; this.$refs.pasteTarget.focus(); } }"
                     class="border-t border-slate-100 px-5 py-4 sm:px-6">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <p class="text-sm font-semibold text-slate-700">Screenshot evidence <span class="font-normal text-slate-400">{{ $mode === 'company' ? 'Required for each stop' : 'Optional' }}</span></p>
                            <p class="text-xs text-slate-500">Images will appear in the PDF report.</p>
                        </div>
                        <div class="flex gap-2">
                            <input id="incident-photo-{{ $eventId }}" type="file" wire:model="photos.{{ $eventId }}" accept="image/jpeg,image/png,image/webp" multiple class="hidden" @disabled($reportStatus === 'completed')>
                            <label for="incident-photo-{{ $eventId }}" class="cursor-pointer rounded-lg border border-slate-200 px-3 py-2 text-xs font-semibold text-blue-700 hover:bg-blue-50">Upload images</label>
                            <button type="button" @click="paste()" class="rounded-lg border border-slate-200 px-3 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50" @disabled($reportStatus === 'completed')>Paste screenshot</button>
                        </div>
                    </div>
                    <div x-ref="pasteTarget" tabindex="0" @paste="fromPaste($event)" class="mt-3 rounded-lg focus:outline-none focus:ring-2 focus:ring-blue-200">
                        <div class="flex flex-wrap gap-2">
                            @foreach($row['image_urls'] as $imageIndex => $imageUrl)
                                <div wire:key="saved-evidence-{{ $eventId }}-{{ $imageIndex }}" class="w-14">
                                    <img src="{{ $imageUrl }}" alt="Saved evidence" class="h-14 w-14 rounded-lg border border-slate-200 object-cover">
                                    @if($reportStatus !== 'completed')
                                        <button type="button" wire:click="removeSavedImage('{{ $eventId }}', {{ $imageIndex }})" wire:loading.attr="disabled" wire:target="removeSavedImage" aria-label="Remove saved image {{ $imageIndex + 1 }}" class="mt-1 text-[10px] font-semibold text-red-600 hover:underline">Remove</button>
                                    @endif
                                </div>
                            @endforeach
                            @foreach($photos[$eventId] ?? [] as $imageIndex => $photo)
                                <div wire:key="pending-evidence-{{ $eventId }}-{{ $imageIndex }}" class="w-14">
                                    <img src="{{ $photo->temporaryUrl() }}" alt="New evidence" class="h-14 w-14 rounded-lg border border-blue-200 object-cover">
                                    @if($reportStatus !== 'completed')
                                        <button type="button" wire:click="removePendingImage('{{ $eventId }}', {{ $imageIndex }})" aria-label="Remove new image {{ $imageIndex + 1 }}" class="mt-1 text-[10px] font-semibold text-red-600 hover:underline">Remove</button>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                        <p x-show="hint" x-text="hint" style="display: none" class="mt-2 text-xs text-blue-700"></p>
                    </div>
                    <p wire:loading wire:target="photos.{{ $eventId }}" class="mt-2 text-xs text-blue-700">Uploading image...</p>
                    @error('photos.'.$eventId) <p class="mt-2 text-xs text-red-600">{{ $message }}</p> @enderror
                </div>
            </article>
        @empty
            <div class="rounded-2xl border border-dashed border-slate-300 bg-white px-6 py-10 text-center">
                <p class="text-sm font-semibold text-slate-800">No events added yet</p>
                <p class="mt-1 text-xs text-slate-500">Use “Add event” above to build the report.</p>
            </div>
        @endforelse

        <div class="rounded-2xl border border-slate-200 bg-white px-5 py-4 shadow-sm sm:px-6">
            @if($errors->any())
                <div role="alert" class="mb-4 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
                    <p class="font-bold">Report was not saved. Please fix these fields:</p>
                    <ul class="mt-1 list-inside list-disc">
                        @foreach(array_unique($errors->all()) as $message)
                            <li>{{ $message }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif
            <div class="flex flex-wrap items-center justify-between gap-3">
                <p class="text-xs text-slate-500">{{ count($rows) === 0 ? 'Add at least one event before saving.' : 'Save the report to review and download the PDF or Excel file. You can edit it until you mark it complete.' }}</p>
                <button type="button" wire:click="save" wire:loading.attr="disabled" wire:target="save" @disabled($reportStatus === 'completed' || count($rows) === 0) class="rounded-xl bg-blue-600 px-5 py-2.5 text-sm font-bold text-white hover:bg-blue-700 disabled:cursor-not-allowed disabled:opacity-50">Save report</button>
            </div>
        </div>
    </section>
</div>
