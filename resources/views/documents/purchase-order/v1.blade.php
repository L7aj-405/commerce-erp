@php
    $accent = $seller['accent_color'] ?? \App\Services\DocumentSellerProfile::DEFAULT_ACCENT_COLOR;
    $ink = '#1f211d';
    $currency = $document['currency'];
    $showDocumentHeader = filter_var($seller['show_document_header'] ?? true, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true;
    $legal = collect([
        ($seller['registration_number'] ?? null) ? 'RC N° : '.$seller['registration_number'] : null,
        ($seller['patente_number'] ?? null) ? 'TP : '.$seller['patente_number'] : null,
        ($seller['tax_identifier'] ?? null) ? 'ICE : '.$seller['tax_identifier'] : null,
    ])->merge(collect($seller['additional_identifiers'] ?? [])->map(fn ($item) => $item['label'].' : '.$item['value']))->filter();
@endphp
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <title>{{ $title }} {{ $document['number'] }}</title>
    <style>
        * { box-sizing: border-box; }
        body { color: {{ $ink }}; font-family: "DejaVu Sans", sans-serif; font-size: 9px; line-height: 1.42; }
        .masthead { width: 100%; border-collapse: collapse; }
        .masthead td { vertical-align: top; }
        h1.title { margin: 18px 0 4px; text-align: center; font-size: 22px; font-weight: bold; }
        .revision { text-align: center; margin-bottom: 10px; color: {{ $accent }}; font-weight: bold; }
        .draft-banner { border: 2px solid #b45309; background: #fef3c7; color: #7c2d12; text-align: center; font-weight: bold; font-size: 11px; padding: 6px 8px; margin: 0 0 10px; }
        table.meta { width: 100%; border-collapse: collapse; margin: 8px 0 10px; }
        table.meta th, table.meta td { border: 1px solid #c9c9c2; padding: 5px 6px; text-align: center; }
        table.meta th { font-size: 8px; font-weight: normal; color: #555; }
        table.items { width: 100%; border-collapse: collapse; table-layout: fixed; }
        table.items thead { display: table-header-group; }
        table.items tr { page-break-inside: avoid; }
        table.items th { background: {{ $accent }}; color: #fff; font-size: 7.5px; text-transform: uppercase; padding: 6px 5px; }
        table.items td { border-bottom: 1px solid #e2e2da; padding: 5px; vertical-align: top; word-wrap: break-word; }
        .num { text-align: right; white-space: nowrap; }
        .ctr { text-align: center; }
        .des-sub { color: #777; font-size: 8px; }
        .notes { margin-top: 12px; white-space: pre-line; page-break-inside: avoid; }
        table.totals { border-collapse: collapse; width: 45%; margin: 14px 0 0 55%; page-break-inside: avoid; }
        table.totals td { padding: 3px 4px; text-align: right; }
        table.totals tr.grand td { border-top: 1px solid {{ $ink }}; font-weight: bold; font-size: 11px; }

        @include('documents.partials.commercial-style', ['accent' => $accent, 'ink' => $ink])
    </style>
</head>
<body>
@if (! empty($sandbox))
    @include('documents.partials.sandbox-banner')
@endif

@if ($watermark)
    <div class="watermark-text">{{ $watermark }}</div>
@endif

@if ($showDocumentHeader)
    <div class="runhead">
        <span class="r1">
            <span class="who">{{ $seller['legal_name'] }}</span>
            <span class="doc">{{ $title }} {{ $document['number'] }}</span>
        </span>
        <span class="r2">
            Fournisseur : {{ $supplier['name'] }}
            @if ($document['revision'])
                <span class="sep">·</span> {{ $document['revision'] }}
            @endif
        </span>
    </div>
@endif

<div class="runfoot">
    {{ collect([$seller['address'] ?? null, ($seller['phone'] ?? null) ? 'Tél : '.$seller['phone'] : null, $seller['email'] ?? null])->filter()->implode('   ') }}
    @if ($legal->isNotEmpty())
        <br>{{ $legal->implode(' ; ') }}
    @endif
    @if ($seller['footer_text'] ?? null)
        <br>{{ $seller['footer_text'] }}
    @endif
</div>

@if ($banner)
    <div class="draft-banner">{{ $banner }}</div>
@endif

<table class="masthead">
    <tr>
        <td style="width: 60%; padding-right: 16px;">
            @if ($seller['logo'] ?? null)
                <img class="logo" src="{{ $seller['logo'] }}" alt="">
            @endif
            <div class="company-name">{{ ($seller['trade_name'] ?? null) ?: $seller['legal_name'] }}</div>
            <div class="seller">
                <table class="info-kv company-info-table">
                    <tbody>
                    @foreach (['Adresse :' => $seller['address'] ?? null, 'ICE :' => $seller['tax_identifier'] ?? null, 'RC :' => $seller['registration_number'] ?? null, 'Tél :' => $seller['phone'] ?? null, 'Email :' => $seller['email'] ?? null] as $label => $value)
                        @if ($value)
                            @include('documents.partials.information-row', ['label' => $label, 'value' => $value])
                        @endif
                    @endforeach
                    </tbody>
                </table>
            </div>
        </td>
        <td style="width: 40%; padding-top: 40px;">
            <div class="dest">
                <div class="lbl">FOURNISSEUR</div>
                <div class="name">{{ $supplier['name'] }}</div>
                <div class="dest-details">
                    <table class="info-kv recipient-info-table">
                        <tbody>
                        @foreach (['Adresse :' => $supplier['address'], 'ICE :' => $supplier['ice'], 'Tél :' => $supplier['phone'], 'Email :' => $supplier['email']] as $label => $value)
                            @if ($value)
                                @include('documents.partials.information-row', ['label' => $label, 'value' => $value])
                            @endif
                        @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        </td>
    </tr>
</table>

<h1 class="title">{{ $title }}</h1>
@if ($document['revision'])
    <div class="revision">{{ $document['revision'] }}</div>
@endif

<table class="meta">
    <thead>
    <tr>
        <th>Numéro</th>
        <th>Magasin</th>
        <th>Date de commande</th>
        <th>Livraison prévue</th>
        <th>Devise</th>
    </tr>
    </thead>
    <tbody>
    <tr>
        <td>{{ $document['number'] }}</td>
        <td>{{ $document['store_name'] }}</td>
        <td>{{ $document['order_date'] ?: '—' }}</td>
        <td>{{ $document['expected_delivery_date'] ?: '—' }}</td>
        <td>{{ $currency }}</td>
    </tr>
    </tbody>
</table>

<table class="items">
    <thead>
    <tr>
        <th style="width: 15%; text-align: left;">Référence</th>
        <th style="width: 34%; text-align: left;">Désignation</th>
        <th style="width: 9%;">Qté</th>
        <th style="width: 13%;" class="num">P.U. HT</th>
        <th style="width: 8%;" class="num">Remise</th>
        <th style="width: 8%;" class="num">TVA</th>
        <th style="width: 13%;" class="num">Total HT</th>
    </tr>
    </thead>
    <tbody>
    @foreach ($lines as $line)
        <tr>
            <td>
                {{ $line['sku'] }}
                @if ($line['supplier_sku'])
                    <div class="des-sub">Réf. fournisseur : {{ $line['supplier_sku'] }}</div>
                @endif
            </td>
            <td>
                {{ $line['name'] }}
                @if ($line['closed_quantity'])
                    <div class="des-sub">Reliquat soldé : {{ $line['closed_quantity'] }}</div>
                @endif
            </td>
            <td class="ctr">{{ $line['quantity'] }}</td>
            <td class="num">{{ $line['unit_price'] ?? '—' }}</td>
            <td class="num">{{ $line['discount_rate'] }}</td>
            <td class="num">{{ $line['tax_rate'] }}</td>
            <td class="num">{{ $line['line_total_ht'] ?? '—' }}</td>
        </tr>
    @endforeach
    </tbody>
</table>

<table class="totals">
    @if ($totals['total_ttc'] === null)
        <tr><td>Commande non chiffrée (prix manquants)</td></tr>
    @else
        <tr><td>Sous-total HT</td><td class="num">{{ $totals['subtotal_ht'] }} {{ $currency }}</td></tr>
        @if ($totals['discount_total'])
            <tr><td>Remise</td><td class="num">- {{ $totals['discount_total'] }} {{ $currency }}</td></tr>
        @endif
        @if ($totals['freight_ht'])
            <tr><td>Frais de port HT</td><td class="num">{{ $totals['freight_ht'] }} {{ $currency }}</td></tr>
        @endif
        <tr><td>TVA</td><td class="num">{{ $totals['tax_total'] }} {{ $currency }}</td></tr>
        <tr class="grand"><td>Total TTC</td><td class="num">{{ $totals['total_ttc'] }} {{ $currency }}</td></tr>
    @endif
</table>

@if ($document['notes'])
    <div class="notes"><strong>Notes</strong><br>{{ $document['notes'] }}</div>
@endif

@include('documents.partials.stamp', ['stamp' => $stamp ?? null])
@if (! empty($sandbox))
    @include('documents.partials.sandbox-banner', ['diagonalOnly' => true])
@endif
</body>
</html>
