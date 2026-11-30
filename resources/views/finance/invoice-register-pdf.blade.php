@php
    $accent = $seller['accent_color'];
    $ink = '#1f211d';

    // The totals label takes the columns left of the first amount; with an amount first, it gets its own line.
    $lead = 0;
    foreach ($columns as $column) {
        if ($column['money']) {
            break;
        }
        $lead++;
    }
@endphp
<!doctype html>
<html lang="fr">
<head>
<meta charset="utf-8">
<title>Rapport de facturation</title>
<style>
    @page { margin: 11mm 10mm 17mm; }
    * { box-sizing: border-box; }
    body { color: {{ $ink }}; background: #ffffff; font-family: "DejaVu Sans", sans-serif; font-size: 7.5pt; line-height: 1.35; margin: 0; }

    /* Repeated on every page; the page number is stamped on the same line, at the right. */
    .footer { position: fixed; left: 0; right: 45mm; bottom: -12.3mm; font-size: 6.5pt; color: #7a7d73; }
    .footer-rule { position: fixed; left: 0; right: 0; bottom: -7mm; border-top: 0.5px solid #d9dbd3; height: 0; }
    .footer b { color: #4a4d45; }

    table.masthead { width: 100%; border-collapse: collapse; table-layout: fixed; }
    table.masthead td { vertical-align: top; padding: 0; }
    .logo { margin-bottom: 2.5mm; }
    .company-name { font-size: 10.5pt; font-weight: bold; margin-bottom: 1mm; word-wrap: break-word; }
    .company-heading { font-size: 16pt; font-weight: bold; line-height: 1.2; margin-bottom: 1.5mm; word-wrap: break-word; color: {{ $ink }}; }
    .seller-meta { color: #55584f; font-size: 6.8pt; line-height: 1.5; padding-right: 8mm; word-wrap: break-word; }

    .title { text-align: right; white-space: nowrap; font-size: {{ $orientation === 'portrait' ? '12.5pt' : '16pt' }}; font-weight: bold; letter-spacing: .04em; color: {{ $accent }}; margin-bottom: 2mm; }
    table.facts { border-collapse: collapse; margin-left: auto; }
    table.facts td { padding: 0.4mm 0 0.4mm 4mm; font-size: 7pt; text-align: right; vertical-align: top; }
    table.facts td.label { color: #6a6d63; white-space: nowrap; }
    table.facts td.value { font-weight: bold; }

    .divider { border-top: 1.5px solid {{ $accent }}; margin: 3mm 0 2mm; height: 0; }
    .filters { background: #f3f5ef; padding: 1.6mm 2.5mm; margin-bottom: 3mm; font-size: 6.8pt; line-height: 1.6; word-wrap: break-word; }
    .filters .heading { font-weight: bold; color: {{ $accent }}; }
    .filters .name { color: #6a6d63; }

    table.lines { width: 100%; border-collapse: collapse; table-layout: fixed; }
    table.lines thead { display: table-header-group; }
    table.lines tr { page-break-inside: avoid; }
    table.lines th {
        border-top: 1px solid {{ $accent }}; border-bottom: 1px solid {{ $accent }}; background: #eaede5; color: {{ $ink }};
        font-size: 6.6pt; font-weight: bold; text-align: left; vertical-align: bottom; padding: 4px 1.4mm;
    }
    table.lines td { border-bottom: 0.5px solid #d9dbd3; padding: 3.5px 1.4mm; vertical-align: top; overflow: hidden; }
    table.lines tr.alt td { background: #f7f8f4; }
    table.lines .num { text-align: right; }
    table.lines td.fixed { white-space: nowrap; }
    table.lines td.wrap { word-wrap: break-word; }
    table.lines tr.total td { border-top: 1.5px solid {{ $ink }}; border-bottom: 0.5px solid {{ $ink }}; font-weight: bold; font-size: 6.5pt; background: #eaede5; padding-top: 5px; padding-bottom: 5px; }
    table.lines tr.total-label td { border-bottom: none; }
    table.lines tr.total-label + tr.total td { border-top: none; padding-top: 1px; }
</style>
</head>
<body>
    <div class="footer-rule"></div>
    <div class="footer"><b>{{ \Illuminate\Support\Str::limit($seller['legal_name'], 70) }}</b> · Rapport de facturation · Généré par 10xScale ERP</div>

    <table class="masthead">
        <tr>
            <td style="width: 60%;">
                @if ($logo)
                    <img class="logo" src="{{ $logo['src'] }}" style="width: {{ $logo['width'] }}mm; height: {{ $logo['height'] }}mm;" alt="">
                    <div class="company-name">{{ $seller['legal_name'] }}</div>
                @else
                    <div class="company-heading">{{ $seller['legal_name'] }}</div>
                @endif
                <div class="seller-meta">
                    @if ($seller['address']){{ $seller['address'] }}<br>@endif
                    @if ($seller['contacts']){{ implode('   ·   ', $seller['contacts']) }}<br>@endif
                    @if ($seller['identifiers']){{ implode('   ·   ', $seller['identifiers']) }}@endif
                </div>
            </td>
            <td style="width: 40%;">
                <div class="title">RAPPORT DE FACTURATION</div>
                <table class="facts">
                    <tr><td class="label">Mois</td><td class="value">{{ $month }}</td></tr>
                    <tr><td class="label">Magasin</td><td class="value">{{ $store }}</td></tr>
                    <tr><td class="label">Factures</td><td class="value">{{ $count }}</td></tr>
                    <tr><td class="label">{{ count($currencies) > 1 ? 'Devises' : 'Devise' }}</td><td class="value">{{ implode(', ', $currencies) }}</td></tr>
                    <tr><td class="label">Soldes arrêtés au</td><td class="value">{{ $asOf }}</td></tr>
                    <tr><td class="label">Généré le</td><td class="value">{{ $generatedAt }}</td></tr>
                </table>
            </td>
        </tr>
    </table>

    <div class="divider"></div>
    <div class="filters">
        <span class="heading">Filtres appliqués</span>
        @foreach ($scope as [$label, $value])
            {{ $loop->first ? '—' : '·' }} <span class="name">{{ $label }} :</span> <b>{{ $value }}</b>
        @endforeach
    </div>

    <table class="lines">
        <thead>
            <tr>
                @foreach ($columns as $column)
                    <th class="{{ $column['money'] ? 'num' : '' }}" style="width: {{ number_format($widths[$column['key']], 3, '.', '') }}%;">{{ $column['label'] }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @foreach ($rows as $index => $row)
                <tr class="{{ $index % 2 === 1 ? 'alt' : '' }}">
                    @foreach ($columns as $column)
                        <td class="{{ $column['money'] ? 'num fixed' : (in_array($column['key'], ['customer', 'status'], true) ? 'wrap' : 'fixed') }}" style="width: {{ number_format($widths[$column['key']], 3, '.', '') }}%;">{{ $row[$column['key']] }}</td>
                    @endforeach
                </tr>
            @endforeach
            {{-- Rows of the body, not a tfoot: Dompdf would repeat a footer on every page, the totals belong at the end only. --}}
            @foreach ($totals as $currency => $sums)
                @if ($lead === 0)
                    <tr class="total total-label"><td colspan="{{ count($columns) }}">Totaux ({{ $currency }})</td></tr>
                @endif
                <tr class="total">
                    @if ($lead > 0)
                        <td colspan="{{ $lead }}">Totaux ({{ $currency }})</td>
                    @endif
                    @foreach (array_slice($columns, $lead) as $column)
                        <td class="num fixed">{{ $sums[$column['key']] ?? '' }}</td>
                    @endforeach
                </tr>
            @endforeach
        </tbody>
    </table>
</body>
</html>
