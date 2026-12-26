@php
    $accent = $seller['accent_color'] ?? \App\Services\DocumentSellerProfile::DEFAULT_ACCENT_COLOR;
    $ink = '#1f211d';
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
        table.signatures { width: 100%; border-collapse: separate; border-spacing: 12px 0; margin-top: 24px; page-break-inside: avoid; }
        table.signatures td { width: 50%; height: 60px; border: 1px solid #c9c9c2; padding: 6px; vertical-align: top; }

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
        <span class="r2">Fournisseur : {{ $supplier['name'] }}</span>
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
                        @foreach (['Adresse :' => $supplier['address']] as $label => $value)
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

<table class="meta">
    <thead>
    <tr>
        <th>Numéro</th>
        <th>Statut</th>
        <th>Date de réception</th>
        <th>Commande fournisseur</th>
        <th>Magasin</th>
        <th>Entrepôt</th>
        <th>Réf. livraison fournisseur</th>
    </tr>
    </thead>
    <tbody>
    <tr>
        <td>{{ $document['number'] }}</td>
        <td>{{ $document['status'] }}</td>
        <td>{{ $document['received_on'] ?: '—' }}</td>
        <td>{{ $document['purchase_order_number'] }}</td>
        <td>{{ $document['store_name'] }}</td>
        <td>{{ $document['warehouse'] ?: '—' }}</td>
        <td>{{ $document['supplier_delivery_reference'] ?: '—' }}</td>
    </tr>
    </tbody>
</table>

<table class="items">
    <thead>
    <tr>
        <th style="width: 6%;">N°</th>
        <th style="width: 7%;">Ligne cde</th>
        <th style="width: 30%; text-align: left;">Article commandé</th>
        <th style="width: 27%; text-align: left;">Article reçu / Observations</th>
        <th style="width: 10%;" class="num">Accepté</th>
        <th style="width: 10%;" class="num">Quarantaine</th>
        <th style="width: 10%;" class="num">Rejeté</th>
    </tr>
    </thead>
    <tbody>
    @foreach ($lines as $line)
        <tr>
            <td class="ctr">{{ $line['position'] }}</td>
            <td class="ctr">{{ $line['order_line_position'] }}</td>
            <td>
                {{ $line['ordered']['sku'] }}
                <div>{{ $line['ordered']['name'] }}</div>
            </td>
            <td>
                @if ($line['received'])
                    <strong>Substitution</strong> : {{ $line['received']['sku'] }}
                    <div>{{ $line['received']['name'] }}</div>
                @endif
                @if ($line['rejection_reason'])
                    <div class="des-sub">Motif du rejet : {{ $line['rejection_reason'] }}</div>
                @endif
                @if ($line['note'])
                    <div class="des-sub">Note : {{ $line['note'] }}</div>
                @endif
            </td>
            <td class="num">{{ $line['accepted'] }}</td>
            <td class="num">{{ $line['quarantine'] }}</td>
            <td class="num">{{ $line['rejected'] }}</td>
        </tr>
    @endforeach
        <tr>
            <td colspan="4" class="num"><strong>Total</strong></td>
            <td class="num"><strong>{{ $totals['accepted'] }}</strong></td>
            <td class="num"><strong>{{ $totals['quarantine'] }}</strong></td>
            <td class="num"><strong>{{ $totals['rejected'] }}</strong></td>
        </tr>
    </tbody>
</table>

@if ($document['notes'])
    <div class="notes"><strong>Notes</strong><br>{{ $document['notes'] }}</div>
@endif

<table class="signatures">
    <tr>
        <td><strong>Réceptionné par</strong><br>{{ $document['posted_by'] }}</td>
        <td><strong>Livreur</strong><br>Nom et signature</td>
    </tr>
</table>

@include('documents.partials.stamp', ['stamp' => $stamp ?? null])
@if (! empty($sandbox))
    @include('documents.partials.sandbox-banner', ['diagonalOnly' => true])
@endif
</body>
</html>
