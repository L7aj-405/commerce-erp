<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <title>{{ $title }} {{ $session['number'] }}</title>
    <style>
        @page { margin: 14mm 11mm 16mm; }
        body { color: #1f211d; font-family: "DejaVu Sans", sans-serif; font-size: 8px; line-height: 1.4; }
        h1 { font-size: 16px; margin: 4px 0 2px; color: {{ $identity['accent_color'] }}; }
        .muted { color: #666; }
        table { width: 100%; border-collapse: collapse; margin-top: 10px; }
        thead { display: table-header-group; }
        tr { page-break-inside: avoid; }
        th { background: {{ $identity['accent_color'] }}; color: #fff; font-size: 7px; padding: 5px 4px; text-align: left; }
        td { border-bottom: 1px solid #e2e2da; padding: 4px; vertical-align: top; word-wrap: break-word; }
        .num { text-align: right; white-space: nowrap; }
        .note { margin-top: 10px; }
    </style>
</head>
<body>
<strong>{{ $identity['legal_name'] }}</strong>
<h1>{{ $title }} {{ $session['number'] }}</h1>
<div class="muted">
    Entrepôt : {{ $session['warehouse'] }} · Date d’inventaire : {{ $session['count_date'] }} · Mode : {{ $session['mode'] }} · Statut : {{ $session['status'] }}
    @if ($session['title']) · {{ $session['title'] }} @endif
</div>

<table>
    <thead><tr><th>Étape</th><th>Utilisateur</th><th>Date</th></tr></thead>
    <tbody>
    @foreach ($session['steps'] as [$step, $user, $date])
        <tr><td>{{ $step }}</td><td>{{ $user ?: '—' }}</td><td>{{ $date }}</td></tr>
    @endforeach
    </tbody>
</table>

<div class="note"><strong>Compteurs :</strong> {{ $counters === [] ? '—' : implode(', ', $counters) }}</div>

<table>
    <thead><tr><th>Lignes inventoriées</th><th>Lignes avec écart</th><th class="num">Écart positif</th><th class="num">Écart négatif</th><th class="num">Écart net</th>
        @if ($costs)<th class="num">Valeur connue des écarts</th><th class="num">Lignes à valeur inconnue</th>@endif
    </tr></thead>
    <tbody><tr>
        <td>{{ $totals['lines'] }}</td><td>{{ $totals['variance_lines'] }}</td>
        <td class="num">{{ $totals['positive_quantity'] }}</td><td class="num">{{ $totals['negative_quantity'] }}</td><td class="num">{{ $totals['net_quantity'] }}</td>
        @if ($costs)<td class="num">{{ $totals['known_value'] }}</td><td class="num">{{ $totals['unknown_value_lines'] }}</td>@endif
    </tr></tbody>
</table>

<table>
    <thead>
    <tr>
        <th style="width: 10%;">SKU</th>
        <th>Article</th>
        <th class="num">Attendu</th>
        <th class="num">Compté</th>
        <th class="num">Écart</th>
        @if ($costs)<th class="num">Coût unit.</th><th class="num">Valeur</th>@endif
        <th class="num">Quarant. (info)</th>
        <th style="width: 14%;">Approuvé par</th>
        <th>Mouvement</th>
    </tr>
    </thead>
    <tbody>
    @forelse ($rows as $row)
        <tr>
            <td>{{ $row['sku'] ?: '—' }}</td>
            <td>{{ $row['product'] }}@if ($row['variant'])<br><span class="muted">{{ $row['variant'] }}</span>@endif</td>
            <td class="num">{{ $row['expected'] }}</td>
            <td class="num">{{ $row['counted'] }}</td>
            <td class="num">{{ $row['variance'] }}</td>
            @if ($costs)<td class="num">{{ $row['unit_cost'] ?? 'Inconnu' }}</td><td class="num">{{ $row['value'] ?? 'Inconnu' }}</td>@endif
            <td class="num">{{ $row['quarantine'] }}</td>
            <td>{{ $row['approvers'] ?: '—' }}</td>
            <td>{{ $row['movement_id'] ? '#'.$row['movement_id'] : '—' }}</td>
        </tr>
    @empty
        <tr><td colspan="{{ $costs ? 10 : 8 }}">Aucun écart.</td></tr>
    @endforelse
    </tbody>
</table>

@if ($omitted > 0)
    <div class="note">{{ $omitted }} ligne(s) supplémentaire(s) avec écart non imprimée(s) : le détail complet est disponible dans l’export Excel du rapport des écarts.</div>
@endif
</body>
</html>
