@php
    ini_set('memory_limit', '512M');
    set_time_limit(300);

    $totalStaySeconds = $report->longIdlingRecords->sum(function ($record): int {
        $parts = array_map('intval', explode(':', (string) ($record->reportingStayTime() ?? '00:00:00')));

        return (($parts[0] ?? 0) * 3600) + (($parts[1] ?? 0) * 60) + ($parts[2] ?? 0);
    });
    $totalStay = sprintf('%02d:%02d:%02d', intdiv($totalStaySeconds, 3600), intdiv($totalStaySeconds % 3600, 60), $totalStaySeconds % 60);
    $reportNumber = 'INC-'.$report->report_date->format('Y-md').'-'.str_pad((string) $report->id, 4, '0', STR_PAD_LEFT);

    $imageForPdf = function (string $diskPath, int $canvasWidth, int $canvasHeight): array {
        $mime = mime_content_type($diskPath) ?: 'image/jpeg';
        $original = file_get_contents($diskPath);
        if ($original === false) {
            return ['mime' => $mime, 'data' => ''];
        }

        if (! extension_loaded('gd')) {
            return ['mime' => $mime, 'data' => base64_encode($original)];
        }

        try {
            $source = imagecreatefromstring($original);
            if (! $source) {
                return ['mime' => $mime, 'data' => base64_encode($original)];
            }

            $width = imagesx($source);
            $height = imagesy($source);
            $ratio = min($canvasWidth / $width, $canvasHeight / $height);
            $targetWidth = max(1, (int) round($width * $ratio));
            $targetHeight = max(1, (int) round($height * $ratio));
            $target = imagecreatetruecolor($canvasWidth, $canvasHeight);
            imagefill($target, 0, 0, imagecolorallocate($target, 255, 255, 255));
            imagecopyresampled($target, $source, intdiv($canvasWidth - $targetWidth, 2), intdiv($canvasHeight - $targetHeight, 2), 0, 0, $targetWidth, $targetHeight, $width, $height);
            imagedestroy($source);
            ob_start();
            imagejpeg($target, null, 70);
            $jpeg = ob_get_clean();
            imagedestroy($target);

            return ['mime' => 'image/jpeg', 'data' => base64_encode($jpeg ?: $original)];
        } catch (\Throwable) {
            return ['mime' => $mime, 'data' => base64_encode($original)];
        }
    };
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Idling &amp; Parking Incident Report - {{ $dateRangeLabel ?? $report->report_date->format('F j, Y') }}</title>
    <style>
        @font-face { font-family: Archivo; src: url('data:font/truetype;base64,{{ base64_encode(file_get_contents(resource_path('fonts/Archivo.ttf'))) }}') format('truetype'); font-weight: normal; }
        @font-face { font-family: Archivo; src: url('data:font/truetype;base64,{{ base64_encode(file_get_contents(resource_path('fonts/Archivo.ttf'))) }}') format('truetype'); font-weight: bold; }
        @font-face { font-family: RedditSans; src: url('data:font/truetype;base64,{{ base64_encode(file_get_contents(resource_path('fonts/RedditSans.ttf'))) }}') format('truetype'); font-weight: normal; }
        @font-face { font-family: RedditSans; src: url('data:font/truetype;base64,{{ base64_encode(file_get_contents(resource_path('fonts/RedditSans.ttf'))) }}') format('truetype'); font-weight: bold; }
        * { box-sizing: border-box; }
        @page { margin: 12mm 12mm 16mm 12mm; }
        body { margin: 0; color: #17243a; background: #fff; font: 10px RedditSans, DejaVu Sans, sans-serif; }
        h1, h2, h3, p { margin: 0; }
        .accent { height: 5px; background: #00236f; margin: -12mm -12mm 14px; }
        .kicker { color: #34445d; font-size: 8px; font-weight: bold; letter-spacing: 1px; text-transform: uppercase; }
        .report-code { color: #243b60; font: bold 9px DejaVu Sans Mono, monospace; text-align: right; }
        .topline, .summary, .cards, .detail-grid { width: 100%; border-collapse: separate; }
        .topline td { vertical-align: middle; }
        .header { border-bottom: 1px solid #c5c5d3; padding-bottom: 16px; margin-bottom: 18px; }
        .title { margin-top: 15px; color: #00236f; font: bold 22px Archivo, DejaVu Sans, sans-serif; letter-spacing: -.2px; text-transform: uppercase; line-height: 1.15; }
        .subtitle { color: #263b5a; font-size: 11px; margin-top: 7px; }
        .focus-driver { color: #00236f; font-size: 10px; font-weight: bold; margin-top: 6px; }
        .summary { border-spacing: 7px 0; margin: 0 -7px 18px; }
        .summary td { width: 25%; padding: 11px 10px; background: #f1f5fb; border: 1px solid #a9bad2; border-radius: 4px; vertical-align: top; }
        .label { display: block; color: #34445d; font-size: 9px; font-weight: bold; letter-spacing: .4px; text-transform: uppercase; }
        .summary-value { display: block; margin-top: 7px; font: bold 13px Archivo, DejaVu Sans, sans-serif; color: #17243a; }
        .summary-value.blue { color: #00236f; }
        .summary-note { display: block; margin-top: 3px; color: #34445d; font-size: 9px; }
        .status { display: inline-block; padding: 3px 6px; border: 1px solid #94b7ed; border-radius: 3px; color: #123a75; background: #eaf2ff; font-size: 9px; font-weight: bold; text-transform: uppercase; }
        .status.completed { background: #ecfdf5; border-color: #10b981; color: #065f46; }
        .event { margin-bottom: 12px; page-break-inside: avoid; }
        .event.new-page { page-break-before: always; }
        .event-intro, .location-block { page-break-inside: avoid; }
        .event-bar { width: 100%; background: #00236f; color: #fff; border-radius: 4px; margin-bottom: 10px; border-collapse: collapse; }
        .event-bar td { padding: 9px 11px; vertical-align: middle; }
        .event-title { color: #fff; font: bold 13px Archivo, DejaVu Sans, sans-serif; }
        .event-state { display: inline-block; padding: 4px 8px; border-radius: 3px; background: #ecfdf5; color: #065f46; font-size: 8px; font-weight: bold; text-transform: uppercase; }
        .event-state.idling { background: #fef3c7; color: #92400e; }
        .cards { border-spacing: 7px 0; margin: 0 -7px 12px; }
        .cards > tbody > tr > td { width: 50%; border: 1px solid #a9bad2; border-radius: 4px; padding: 11px; vertical-align: top; }
        .card-title, .section-title { font: bold 11px Archivo, DejaVu Sans, sans-serif; color: #17243a; }
        .card-title { border-bottom: 1px solid #c5c5d3; padding-bottom: 7px; margin-bottom: 9px; }
        .detail-grid { border-spacing: 0 8px; }
        .detail-grid td { width: 50%; padding-right: 8px; vertical-align: top; }
        .detail-value { display: block; margin-top: 4px; color: #17243a; font-size: 10px; overflow-wrap: break-word; }
        .mono { font-family: DejaVu Sans Mono, monospace; font-weight: bold; color: #142b4d; }
        .blue { color: #00236f; }
        .section-title { margin: 12px 0 7px; }
        .section-note { float: right; color: #34445d; font-size: 9px; font-weight: normal; }
        .location { border: 1px solid #a9bad2; border-radius: 4px; padding: 10px; margin: 7px 0 11px; }
        .location-name { font-weight: bold; margin-top: 4px; }
        .coordinates { color: #34445d; margin-top: 4px; font-size: 9px; }
        .evidence-grid { width: 100%; border-spacing: 7px 7px; margin: 0 -7px; table-layout: fixed; page-break-inside: avoid; }
        .evidence-grid td { width: 50%; padding: 0; vertical-align: top; border: 1px solid #c5c5d3; }
        .evidence-frame { width: 100%; }
        .evidence-frame.centered { width: 50%; margin: 0 auto; }
        .evidence-image { width: 100%; height: auto; display: block; }
        .evidence-caption { border-top: 1px solid #a9bad2; background: #f1f5fb; padding: 5px 7px; color: #263b5a; font-size: 8px; }
        .empty-evidence { color: #757682; font-size: 9px; padding: 10px; border: 1px dashed #c5c5d3; border-radius: 4px; }
        .stay-label, .stay-value { font-weight: bold; font-size: 11px; }
        .map-link { display: inline-block; margin-top: 5px; color: #00236f; font-weight: bold; text-decoration: underline; }
        .footer { position: fixed; bottom: -12mm; left: 0; right: 0; border-top: 1px solid #c5c5d3; padding-top: 6px; color: #444651; font-size: 7px; }
        .footer table { width: 100%; border-collapse: collapse; }
        .footer td:last-child { text-align: right; font-family: DejaVu Sans Mono, monospace; }
        .page-number:before { content: counter(page); }
    </style>
</head>
<body>
    <div class="accent"></div>
    <div class="footer">
        <table><tr><td>Prepared by {{ $preparedBy }}</td><td>Page <span class="page-number"></span></td></tr></table>
    </div>

    <header class="header">
        <table class="topline"><tr><td class="kicker">Fleet Telemetry Compliance</td><td class="report-code">{{ $reportNumber }}</td></tr></table>
        <h1 class="title">{{ $report->report_type === 'company_issued_vehicle' ? 'Company Issued Vehicle Idling & Parking Report' : 'Idling & Parking Incident Report' }}</h1>
        <p class="subtitle">{{ $dateRangeSubtitle ?? $report->report_date->format('l, F j, Y') }}</p>
        @if($report->driver_focus_name)<p class="focus-driver">Specific driver: {{ $report->driver_focus_name }}</p>@endif
    </header>

    <table class="summary"><tr>
        <td><span class="label">Report date</span><span class="summary-value">{{ $dateRangeLabel ?? $report->report_date->format('M j, Y') }}</span></td>
        <td><span class="label">Events</span><span class="summary-value blue">{{ $report->longIdlingRecords->count() }}</span></td>
        <td><span class="label">Total stay time</span><span class="summary-value blue mono">{{ $totalStay }}</span></td>
        <td><span class="label">Status</span><span class="summary-value"><span class="status {{ $report->isCompleted() ? 'completed' : '' }}">{{ $report->status_label }}</span></span></td>
    </tr></table>

    @forelse($report->longIdlingRecords as $index => $record)
        @php
            $eventDate = $record->reportingEventDate();
            $endDate = $record->reportingEventEndDate();
            $start = $record->reportingStartTimeLabel() ?? '-';
            $end = $record->reportingEndTimeLabel() ?? 'Ongoing';
            $stay = $record->reportingStayTime() ?? '-';
            $coordinates = $record->latitude !== null && $record->longitude !== null
                ? number_format((float) $record->latitude, 6, '.', '').', '.number_format((float) $record->longitude, 6, '.', '')
                : '-';
            $images = [];
            foreach ($record->getAllImages() as $imagePath) {
                $diskPath = \Illuminate\Support\Facades\Storage::disk('public')->path($imagePath);
                if (is_file($diskPath)) {
                    $images[] = $diskPath;
                }
            }
            $imageCount = count($images);
            $imageHeight = $imageCount <= 2 ? 500 : ($imageCount <= 4 ? 300 : 190);
            $preparedImages = [];
            foreach ($images as $diskPath) {
                $preparedImages[] = $imageForPdf($diskPath, $imageCount === 1 ? 1100 : 700, $imageHeight);
            }
        @endphp
        <section class="event {{ $index > 0 ? 'new-page' : '' }}">
            <div class="event-intro">
            <table class="event-bar"><tr>
                <td><h2 class="event-title">Event #{{ $index + 1 }} - {{ $record->device_name }}</h2></td>
                <td style="text-align:right"><span class="event-state {{ $record->state === 'Idling' ? 'idling' : '' }}">{{ $record->state ?: 'Unspecified' }}</span></td>
            </tr></table>

            <table class="cards"><tr>
                <td>
                    <h3 class="card-title">Vehicle &amp; Driver Identification</h3>
                    <table class="detail-grid"><tr><td><span class="label">Device name</span><span class="detail-value">{{ $record->device_name ?: '-' }}</span></td><td><span class="label">Driver name</span><span class="detail-value">{{ $record->driver_name ?: '-' }}</span></td></tr></table>
                </td>
                <td>
                    <h3 class="card-title">Event Timing &amp; Duration</h3>
                    <table class="detail-grid"><tr><td><span class="label">Start time</span><span class="detail-value mono">{{ $start }}</span></td><td><span class="label">End time</span><span class="detail-value mono">{{ $end }}@if($endDate && $eventDate && !$endDate->isSameDay($eventDate)) ({{ $endDate->format('M j') }})@endif</span></td></tr>
                    <tr><td><span class="label stay-label">Stay time</span><span class="detail-value mono blue stay-value">{{ $stay }}</span></td><td><span class="label">Date</span><span class="detail-value">{{ $eventDate?->format('M j, Y') ?? '-' }}</span></td></tr></table>
                </td>
            </tr></table>
            </div>

            <div class="location-block">
                <h3 class="section-title">Geolocation &amp; Visual Site Evidence <span class="section-note">{{ $imageCount }} {{ \Illuminate\Support\Str::plural('image', $imageCount) }}</span></h3>
                <div class="location"><span class="label">Location</span><div class="location-name">{{ $record->address ?: 'Location not provided' }}</div>@if($coordinates !== '-')<div class="coordinates mono">{{ $coordinates }}</div>@endif
                    @if($record->locationMapUrl())<a class="map-link" href="{{ $record->locationMapUrl() }}" target="_blank" rel="noopener noreferrer">Open exact location</a>@endif
                </div>
            </div>
            @if($preparedImages === [])
                <div class="empty-evidence">No screenshot evidence attached to this event.</div>
            @else
                <table class="evidence-grid"><tbody>
                    @foreach(array_chunk($preparedImages, 2) as $rowIndex => $imageRow)
                        <tr>
                            @foreach($imageRow as $columnIndex => $image)
                                <td @if(count($imageRow) === 1) colspan="2" @endif>
                                    <div class="evidence-frame {{ count($imageRow) === 1 && $imageCount > 1 ? 'centered' : '' }}">
                                        <img class="evidence-image" src="data:{{ $image['mime'] }};base64,{{ $image['data'] }}" alt="Evidence image {{ $rowIndex * 2 + $columnIndex + 1 }}">
                                        <div class="evidence-caption">Image {{ $rowIndex * 2 + $columnIndex + 1 }} of {{ $imageCount }}</div>
                                    </div>
                                </td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody></table>
            @endif
        </section>
    @empty
        <div class="empty-evidence">No events have been added to this report.</div>
    @endforelse
</body>
</html>
