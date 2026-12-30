<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <title>{{ $title }} {{ $session['number'] }}</title>
    <style>
        @page { margin: 14mm 11mm 16mm; }
        body { color: #1f211d; font-family: "DejaVu Sans", sans-serif; font-size: 8.5px; line-height: 1.4; }
        h1 { font-size: 16px; margin: 4px 0 2px; color: {{ $identity['accent_color'] }}; }
        .muted { color: #666; }
        table { width: 100%; border-collapse: collapse; margin-top: 10px; }
        thead { display: table-header-group; }
        tr { page-break-inside: avoid; }
        th { background: {{ $identity['accent_color'] }}; color: #fff; font-size: 7.5px; padding: 5px 4px; text-align: left; }
        td { border: 1px solid #c9c9c2; padding: 6px 4px; vertical-align: top; word-wrap: break-word; }
        .num { text-align: right; white-space: nowrap; }
        .blank { height: 14px; }
        .sign { margin-top: 18px; }
    </style>
</head>
<body>
<strong>{{ $identity['legal_name'] }}</strong>
<h1>{{ $title }} {{ $session['number'] }}</h1>
<div class="muted">
    Entrepôt : {{ $session['warehouse'] }} · Date d’inventaire : {{ $session['count_date'] }} · Mode : {{ $session['mode'] }}
    @if ($session['title']) · {{ $session['title'] }} @endif
    @if ($blind) · Comptage à l’aveugle @endif
</div>

<table>
    <thead>
    <tr>
        <th style="width: 14%;">SKU / Réf.</th>
        <th style="width: 14%;">Code-barres</th>
        <th>Article</th>
        @unless ($blind)
            <th style="width: 9%;" class="num">Théorique</th>
            <th style="width: 9%;" class="num">Quarantaine (info)</th>
        @endunless
        <th style="width: 12%;">Quantité comptée</th>
        <th style="width: 14%;">Note</th>
    </tr>
    </thead>
    <tbody>
    @foreach ($rows as $row)
        <tr>
            <td>{{ $row['sku'] ?: '—' }}@if ($row['reference'])<br><span class="muted">{{ $row['reference'] }}</span>@endif</td>
            <td>{{ $row['barcode'] }}</td>
            <td>{{ $row['product'] }}@if ($row['variant'])<br><span class="muted">{{ $row['variant'] }}</span>@endif</td>
            @unless ($blind)
                <td class="num">{{ $row['theoretical'] }}</td>
                <td class="num">{{ $row['quarantine'] }}</td>
            @endunless
            <td class="blank"></td>
            <td></td>
        </tr>
    @endforeach
    </tbody>
</table>

<div class="sign">Compteur : ______________________ &nbsp; Signature : ______________________ &nbsp; Date : ____________</div>
</body>
</html>
