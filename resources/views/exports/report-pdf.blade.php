@php
    $raw = $config->mode === 'raw';
    $pro = $config->mode === 'professional';
    $accent = $pro ? $document->accent : '#1f211d';
    $margin = $config->margin;
    $numeric = ['money', 'quantity', 'integer'];
@endphp
<!doctype html>
<html lang="fr">
<head>
<meta charset="utf-8">
<title>{{ $document->title }}</title>
<style>
    @page { margin: {{ $margin }}mm {{ $margin }}mm {{ $margin + 6 }}mm; }
    * { box-sizing: border-box; }
    body { margin: 0; color: #1f211d; font-family: "DejaVu Sans", sans-serif; font-size: {{ $fontSize }}pt; line-height: 1.35; }
    .footer { position: fixed; left: 0; right: 45mm; bottom: -6mm; font-size: 6.5pt; color: #7a7d73; }
    table.head { width: 100%; border-collapse: collapse; table-layout: fixed; margin-bottom: 3mm; }
    table.head td { vertical-align: top; padding: 0; }
    .company { font-size: 11pt; font-weight: bold; word-wrap: break-word; }
    .meta { color: #55584f; font-size: 6.8pt; line-height: 1.5; padding-right: 8mm; word-wrap: break-word; }
    .title { text-align: right; font-size: 13pt; font-weight: bold; color: {{ $accent }}; margin-bottom: 1.5mm; word-wrap: break-word; }
    .fact { text-align: right; font-size: 7pt; word-wrap: break-word; }
    .fact span { color: #6a6d63; }
    .rule { border-top: {{ $pro ? '1.5px' : '0.5px' }} solid {{ $accent }}; margin-bottom: 3mm; height: 0; }
    table.lines { width: 100%; border-collapse: collapse; table-layout: fixed; }
    table.lines thead { display: table-header-group; }
    table.lines tr { page-break-inside: avoid; }
    table.lines th, table.lines td { padding: 3px 1.4mm; vertical-align: top; text-align: left; word-wrap: break-word; overflow: hidden; }
    table.lines th { font-weight: bold; vertical-align: bottom; }
    table.lines .num { text-align: right; }
    .rtl, .bidi { white-space: nowrap; }
    table.lines td .rtl, table.lines th .rtl { display: block; text-align: right; }
@if ($pro)
    table.lines th { background: {{ $accent }}; color: #ffffff; }
    table.lines td { border-bottom: 0.5px solid #d9dbd3; }
    table.lines tr.alt td { background: #f5f6f2; }
    table.lines tr.group td { background: #eaede5; font-weight: bold; }
    table.lines tr.subtotal td { border-top: 0.8px solid #1f211d; font-weight: bold; }
    table.lines tr.total td, table.lines tr.total_label td { background: #e9ede5; font-weight: bold; }
    table.lines tr.total td { border-top: 1.5px solid #1f211d; }
@elseif (! $raw)
    table.lines th { border-bottom: 1px solid #1f211d; }
    table.lines tr.group td, table.lines tr.subtotal td, table.lines tr.total td, table.lines tr.total_label td { font-weight: bold; }
    table.lines tr.total td { border-top: 1px solid #1f211d; }
@endif
    .note { margin-top: 3mm; color: #6a6d63; font-size: 6.5pt; }
</style>
</head>
<body>
    @if ($pro)
        <div class="footer">{{ \App\Services\Exports\RtlText::visual(\Illuminate\Support\Str::limit((string) $document->identity['name'], 70)) }}{{ $document->identity['name'] ? ' · ' : '' }}{{ \App\Services\Exports\RtlText::visual(\Illuminate\Support\Str::limit($document->title, 60)) }} · {{ $document->generatedAt }}</div>
    @endif

    @if (! $raw)
        <table class="head">
            <tr>
                <td style="width: 55%;">
                    @if ($document->logo)
                        @php([$logoWidth, $logoHeight] = $document->logo->fit(50, 18))
                        <img src="data:image/png;base64,{{ base64_encode($document->logo->png) }}" style="width: {{ number_format($logoWidth, 2, '.', '') }}mm; height: {{ number_format($logoHeight, 2, '.', '') }}mm; margin-bottom: 2mm;" alt="">
                    @endif
                    @if ($document->identity['name'])<div class="company">{{ $text($document->identity['name'], $available * 0.55, 11, true) }}</div>@endif
                    <div class="meta">@foreach ($document->identity['lines'] as $line){{ $text($line, $available * 0.55 - 8, 6.8) }}<br>@endforeach</div>
                </td>
                <td style="width: 45%;">
                    <div class="title">{{ $text($document->title, $available * 0.45, 13, true) }}</div>
                    @foreach ($document->facts as [$name, $value])
                        <div class="fact"><span>{{ $name }} :</span> <b>{{ $text((string) $value, $available * 0.3, 7, true) }}</b></div>
                    @endforeach
                    <div class="fact"><span>Généré le :</span> {{ $document->generatedAt }}</div>
                </td>
            </tr>
        </table>
        <div class="rule"></div>
    @endif

    <table class="lines">
        <thead>
            <tr>
                @foreach ($document->columns as $index => $column)
                    <th class="{{ in_array($column['type'], $numeric, true) ? 'num' : '' }}" style="width: {{ number_format($widths[$index], 3, '.', '') }}%;">{{ $text($column['label'], $available * $widths[$index] / 100 - 2.8, $fontSize, true) }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @php($stripe = false)
            @foreach ($rows as $row)
                @php($stripe = $row['kind'] === 'row' ? ! $stripe : $stripe)
                <tr class="{{ $row['kind'] }}{{ in_array($row['kind'], ['row', 'line'], true) && ! $stripe ? ' alt' : '' }}">
                    @if ($row['kind'] === 'group' || $row['kind'] === 'total_label')
                        <td colspan="{{ count($document->columns) }}">{{ $text((string) $row['label'], $available - 2.8, $fontSize, true) }}</td>
                    @else
                        @foreach ($document->columns as $index => $column)
                            <td class="{{ in_array($column['type'], $numeric, true) ? 'num' : '' }}" style="width: {{ number_format($widths[$index], 3, '.', '') }}%;">{{ $text((string) ($index === 0 && $row['label'] !== null ? $row['label'] : $row['text'][$index]), $available * $widths[$index] / 100 - 2.8, $fontSize, ! in_array($row['kind'], ['row', 'line'], true)) }}</td>
                        @endforeach
                    @endif
                </tr>
            @endforeach
        </tbody>
    </table>

    @foreach ($document->notes as $note)
        <div class="note">{{ $text($note, $available, 6.5) }}</div>
    @endforeach
</body>
</html>
