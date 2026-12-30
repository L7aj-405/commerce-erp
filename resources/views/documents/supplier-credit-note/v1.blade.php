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
        .internal-note { text-align: center; color: #555; font-size: 8px; margin: 0 0 8px; }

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
                        @foreach (['Adresse :' => $supplier['address'], 'ICE :' => $supplier['ice']] as $label => $value)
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
<div class="internal-note">Document interne d’enregistrement d’un avoir reçu. Il ne remplace pas l’avoir du fournisseur et n’en constitue pas une réémission.</div>

<table class="meta">
    <thead>
    <tr>
        <th>N° interne</th>
        <th>N° avoir fournisseur</th>
        <th>Date de l’avoir</th>
        <th>Statut</th>
        <th>Magasin</th>
        <th>Devise</th>
    </tr>
    </thead>
    <tbody>
    <tr>
        <td>{{ $document['number'] }}</td>
        <td>{{ $document['supplier_number'] }}</td>
        <td>{{ $document['credit_note_date'] }}</td>
        <td>{{ $document['status'] }}</td>
        <td>{{ $document['store_name'] }}</td>
        <td>{{ $document['currency'] }}@if ($document['exchange_rate']) (taux {{ $document['exchange_rate'] }})@endif</td>
    </tr>
    </tbody>
</table>

<table class="meta">
    <thead>
    <tr>
        <th>Retour fournisseur</th>
        <th>Commande fournisseur</th>
        <th>Facture fournisseur</th>
    </tr>
    </thead>
    <tbody>
    <tr>
        <td>{{ $document['supplier_return_number'] ?: '—' }}</td>
        <td>{{ $document['purchase_order_number'] ?: '—' }}</td>
        <td>{{ $document['supplier_invoice_number'] ?: '—' }}</td>
    </tr>
    </tbody>
</table>

<table class="items" style="margin-top: 10px;">
    <thead>
    <tr>
        <th style="width: 5%;">N°</th>
        <th style="width: 24%; text-align: left;">Désignation</th>
        <th style="width: 11%; text-align: left;">Nature</th>
        <th style="width: 9%;" class="num">Quantité</th>
        <th style="width: 12%;" class="num">P.U. HT</th>
        <th style="width: 7%;" class="num">TVA %</th>
        <th style="width: 11%;" class="num">Total HT</th>
        <th style="width: 10%;" class="num">TVA</th>
        <th style="width: 11%;" class="num">Total TTC</th>
    </tr>
    </thead>
    <tbody>
    @foreach ($lines as $line)
        <tr>
            <td class="ctr">{{ $line['position'] }}</td>
            <td>{{ $line['description'] }}@if ($line['sku'])<div class="des-sub">{{ $line['sku'] }}</div>@endif</td>
            <td>{{ $line['kind'] }}</td>
            <td class="num">{{ $line['quantity'] }}</td>
            <td class="num">{{ $line['unit_price_ht'] }}</td>
            <td class="num">{{ $line['tax_rate'] }}</td>
            <td class="num">{{ $line['line_ht'] }}</td>
            <td class="num">{{ $line['line_tva'] }}</td>
            <td class="num">{{ $line['line_ttc'] }}</td>
        </tr>
    @endforeach
    <tr>
        <td colspan="8" class="num">Total HT</td>
        <td class="num">{{ $totals['ht'] }}</td>
    </tr>
    <tr>
        <td colspan="8" class="num">Total TVA</td>
        <td class="num">{{ $totals['tva'] }}</td>
    </tr>
    <tr>
        <td colspan="8" class="num"><strong>Total TTC ({{ $document['currency'] }})</strong></td>
        <td class="num"><strong>{{ $totals['ttc'] }}</strong></td>
    </tr>
    </tbody>
</table>

@if (count($allocations) > 0)
    <table class="meta" style="margin-top: 12px;">
        <thead>
        <tr>
            <th>Échéance imputée</th>
            <th>Date d’imputation</th>
            <th>Montant ({{ $document['currency'] }})</th>
        </tr>
        </thead>
        <tbody>
        @foreach ($allocations as $allocation)
            <tr>
                <td>{{ $allocation['obligation_number'] }}@if ($allocation['reversed']) (imputation annulée)@endif</td>
                <td>{{ $allocation['allocated_on'] }}</td>
                <td>{{ $allocation['amount'] }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>
@endif

<div class="notes">
    Total imputé : {{ $allocated }} {{ $document['currency'] }}
    @if ($available !== null)
        <br><strong>Solde disponible : {{ $available }} {{ $document['currency'] }}</strong>
    @endif
</div>

<div class="notes">
    Saisi par : {{ $document['created_by'] ?: '—' }}
    @if ($document['approved_on'])
        <br>Approuvé le {{ $document['approved_on'] }} par {{ $document['approved_by'] ?: '—' }}
    @endif
    @if ($document['voided_on'])
        <br>Annulé le {{ $document['voided_on'] }}@if ($document['void_reason']) — {{ $document['void_reason'] }}@endif
    @endif
</div>

@if ($document['notes'])
    <div class="notes"><strong>Notes</strong><br>{{ $document['notes'] }}</div>
@endif

@include('documents.partials.stamp', ['stamp' => $stamp ?? null])
@if (! empty($sandbox))
    @include('documents.partials.sandbox-banner', ['diagonalOnly' => true])
@endif
</body>
</html>
