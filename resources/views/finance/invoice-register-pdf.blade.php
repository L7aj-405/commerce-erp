@php
    $accent = $seller['accent_color'] ?? \App\Services\DocumentSellerProfile::DEFAULT_ACCENT_COLOR;
    $ink = '#1f211d';

    $contact = collect([
        ($seller['phone'] ?? null) ? 'Tél : '.$seller['phone'] : null,
        ($seller['fax'] ?? null) ? 'Fax : '.$seller['fax'] : null,
        $seller['email'] ?? null,
        $seller['website'] ?? null,
    ])->filter()->implode('   ·   ');

    $legal = collect([
        ($seller['tax_identifier'] ?? null) ? 'ICE : '.$seller['tax_identifier'] : null,
        ($seller['registration_number'] ?? null) ? 'RC : '.$seller['registration_number'] : null,
        ($seller['patente_number'] ?? null) ? 'TP : '.$seller['patente_number'] : null,
    ])->merge(collect($seller['additional_identifiers'] ?? [])->map(fn ($item) => $item['label'].' : '.$item['value']))
        ->filter()->implode('   ·   ');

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
    @page { margin: 11mm 10mm 15mm; }
    * { box-sizing: border-box; }
    body { color: {{ $ink }}; background: #ffffff; font-family: "DejaVu Sans", sans-serif; font-size: 7.5pt; line-height: 1.35; margin: 0; }

    table.masthead { width: 100%; border-collapse: collapse; margin-bottom: 7px; }
    table.masthead td { vertical-align: top; padding: 0; }
    .logo { max-height: 44px; max-width: 170px; margin-bottom: 4px; }
    .company-name { font-size: 11pt; font-weight: bold; margin-bottom: 2px; }
    .seller-meta { color: #55584f; font-size: 6.8pt; line-height: 1.5; }
    .title { text-align: right; white-space: nowrap; font-size: {{ $orientation === 'portrait' ? '12.5pt' : '15pt' }}; font-weight: bold; letter-spacing: .03em; color: {{ $accent }}; }
    .subtitle { text-align: right; color: #55584f; font-size: 7pt; margin-top: 2px; }

    table.scope { border-collapse: collapse; margin: 0 0 8px; width: 100%; border-top: 1.5px solid {{ $accent }}; }
    table.scope td { padding: 2px 10px 0 0; vertical-align: top; font-size: 7pt; }
    table.scope td.label { color: #6a6d63; width: 105px; white-space: nowrap; }
    table.scope td.value { font-weight: bold; word-wrap: break-word; }

    table.lines { width: 100%; border-collapse: collapse; table-layout: fixed; }
    table.lines thead { display: table-header-group; }
    table.lines tr { page-break-inside: avoid; }
    table.lines th {
        border-top: 1px solid {{ $ink }}; border-bottom: 1px solid {{ $ink }}; background: #eef0ea;
        font-size: 6.6pt; font-weight: bold; text-align: left; vertical-align: bottom; padding: 4px 1.4mm;
    }
    table.lines td { border-bottom: 0.5px solid #d9dbd3; padding: 3.5px 1.4mm; vertical-align: top; overflow: hidden; }
    table.lines tr.alt td { background: #f7f8f4; }
    table.lines .num { text-align: right; }
    table.lines td.fixed { white-space: nowrap; }
    table.lines td.wrap { word-wrap: break-word; }
    table.lines tr.total td { border-top: 1.5px solid {{ $ink }}; border-bottom: none; font-weight: bold; font-size: 6.5pt; background: #ffffff; padding-top: 5px; }
    table.lines tr.total-label td { border-bottom: none; }
    table.lines tr.total-label + tr.total td { border-top: none; padding-top: 1px; }
</style>
</head>
<body>
    <table class="masthead">
        <tr>
            <td style="width: 60%;">
                @if ($seller['logo'] ?? null)
                    <img class="logo" src="{{ $seller['logo'] }}" alt="">
                @endif
                <div class="company-name">{{ $seller['legal_name'] }}</div>
                <div class="seller-meta">
                    @if ($seller['address'] ?? null){{ $seller['address'] }}<br>@endif
                    @if ($contact !== ''){{ $contact }}<br>@endif
                    @if ($legal !== ''){{ $legal }}@endif
                </div>
            </td>
            <td style="width: 40%;">
                <div class="title">RAPPORT DE FACTURATION</div>
                <div class="subtitle">Généré le {{ $generatedAt }}</div>
                <div class="subtitle">Soldes arrêtés au {{ $asOf }}</div>
            </td>
        </tr>
    </table>

    <table class="scope">
        @foreach ($scope as [$label, $value])
            <tr><td class="label">{{ $label }}</td><td class="value">{{ $value }}</td></tr>
        @endforeach
        <tr><td class="label">Nombre de factures</td><td class="value">{{ $count }}</td></tr>
        <tr><td class="label">{{ count($currencies) > 1 ? 'Devises' : 'Devise' }}</td><td class="value">{{ implode(', ', $currencies) }}</td></tr>
    </table>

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
