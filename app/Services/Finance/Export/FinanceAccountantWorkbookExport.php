<?php

namespace App\Services\Finance\Export;

use App\Enums\FinanceObligationCategory;
use App\Models\Organization;
use App\Models\Store;
use App\Services\Finance\CurrencyTotals;
use App\Services\Finance\FinanceAccountingDocumentSelector;
use App\Services\Finance\FinanceCustomerMovementRegister;
use App\Services\Finance\FinanceMonthlyReportService;
use App\Services\Finance\FinancePeriod;
use App\Support\Decimal;
use App\Support\SpreadsheetSafeText;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\DateTimeCell;
use OpenSpout\Common\Entity\Cell\EmptyCell;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Color;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\AutoFilter;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Writer;

/**
 * "Dossier comptable mensuel" — the accountant workbook (FC-03.3-F). Five sheets, each answering ONE question and never
 * mixing the financial concepts of the month:
 *
 *   1. Résumé              period / scope, then the SEPARATE concepts: customer cash flow (gross collections, executed
 *                          refunds, net), invoicing (invoiced, credit notes, net), customer position (receivables, refund
 *                          obligations, unapplied payments, pending instruments).
 *   2. Mouvements clients  machine-readable register, one row per real money movement (payment in / refund out). No merged
 *                          cells, numeric amounts, real dates, auto-filter, frozen header; totals on a separate row below.
 *   3. Factures et avoirs  issued documents of the month plus older documents the month's movements refer to (column "Portée").
 *   4. Avances & instruments  advances received in the month with their unallocated rest, and instruments still pending.
 *   5. Comptes et modes    movement totals by financial account and payment method.
 *
 * Amounts are authoritative decimals summed in PHP (Decimal), written as numeric cells; the workbook never recomputes a total
 * from its own cells. UX-R11: every amount is formatted in the currency of its own record and totals are kept per currency
 * (never added, never converted). When the dossier is not entirely in the platform currency, a « Devise » column is appended. Read-only: nothing is persisted, no document is created.
 */
class FinanceAccountantWorkbookExport
{
    private const MOVEMENT_HEADERS = [
        'Référence', 'Date', 'Type', 'Client', 'Magasin', 'Commande(s)', 'Facture(s)', 'Avoir(s)', 'Paiement d’origine',
        'Mode', 'Compte financier', 'Encaissé', 'Remboursé', 'Statut', 'Motif / référence', 'Note instrument',
    ];

    private const MOVEMENT_WIDTHS = [18, 12, 22, 28, 20, 22, 22, 20, 18, 14, 24, 16, 16, 14, 36, 36];

    public function __construct(
        private readonly FinanceCustomerMovementRegister $register,
        private readonly FinanceMonthlyReportService $report,
        private readonly FinanceAccountingDocumentSelector $documents,
    ) {}

    private bool $withCurrency = false;

    /** @var list<string> currencies of the records in this dossier */
    private array $currencies = [];

    /** @return string raw XLSX file bytes */
    public function build(Organization $organization, FinancePeriod $period, ?Store $store, bool $withDisbursements = false): string
    {
        $totals = $this->register->totals($organization, $period, $store);
        $situation = $this->report->situation($organization, $period, $store);
        $docs = $this->documents->select($organization, $period, $store);
        $pending = $this->register->pendingInstruments($organization, $period, $store);
        $this->currencies = collect($situation['currencies'])
            ->merge(array_keys($totals['net_by_currency']))
            ->merge($docs['invoices']->pluck('currency_code'))
            ->merge($docs['creditNotes']->pluck('currency_code'))
            ->merge(array_column($pending, 'currency_code'))
            ->filter()->unique()->sort()->values()->all() ?: [CurrencyTotals::platformCurrency()];
        $this->withCurrency = $this->currencies !== [CurrencyTotals::platformCurrency()];

        $path = tempnam(sys_get_temp_dir(), 'finance_dossier_').'.xlsx';
        $writer = new Writer;
        $writer->openToFile($path);
        try {
            $this->summarySheet($writer, $organization, $period, $store, $totals, $situation, $pending);
            $this->movementsSheet($writer, $organization, $period, $store, $totals);
            $this->documentsSheet($writer, $period, $docs);
            $this->advancesSheet($writer, $organization, $period, $store, $pending);
            $this->accountsSheet($writer, $totals);
            if ($withDisbursements) {
                $this->disbursementsSheet($writer, $organization, $period, $store);
            }
        } finally {
            $writer->close();
        }
        $bytes = (string) file_get_contents($path);
        @unlink($path);

        return $bytes;
    }

    // ----------------------------------------------------------------- sheets

    /** @param array<string, mixed> $totals @param array<string, mixed> $situation @param list<array<string, mixed>> $pending */
    private function summarySheet(Writer $writer, Organization $organization, FinancePeriod $period, ?Store $store, array $totals, array $situation, array $pending): void
    {
        $sheet = $writer->getCurrentSheet();
        $sheet->setName('Résumé');
        $sheet->setColumnWidth(46, 1);
        $sheet->setColumnWidth(20, 2);
        $sheet->setColumnWidth(70, 3);

        $this->line($writer, [$this->text('Dossier comptable — '.$period->label(), $this->title())]);
        $this->line($writer, [$this->text('Organisation'), $this->text($organization->name)]);
        $this->line($writer, [$this->text('Périmètre magasin'), $this->text($store?->name ?? 'Tous les magasins')]);
        $this->line($writer, [$this->text('Période'), $this->text($period->start->format('d/m/Y').' → '.$period->end->format('d/m/Y'))]);
        $this->line($writer, [$this->text('Devise'), $this->text(implode(', ', $this->currencies).(count($this->currencies) > 1 ? ' — montants séparés, sans conversion' : ''))]);
        $this->line($writer, [$this->text('Généré le'), $this->text(now()->format('d/m/Y H:i'))]);
        $this->line($writer, []);

        foreach ($this->currencies as $currency) {
            $flows = [
                'gross' => $totals['gross_by_currency'][$currency] ?? '0.0000',
                'refunds' => $totals['refunds_by_currency'][$currency] ?? '0.0000',
                'net' => $totals['net_by_currency'][$currency] ?? '0.0000',
            ];
            $figures = $situation['by_currency'][$currency] ?? null;
            $figure = fn (string $key) => $figures[$key] ?? '0.0000';
            $pendingTotal = array_reduce($pending, fn (string $sum, array $i) => $i['currency_code'] === $currency ? Decimal::add($sum, $i['amount']) : $sum, '0.0000');
            $suffix = count($this->currencies) > 1 ? ' — '.$currency : '';
            $sections = [
                'A. Flux de trésorerie clients (mouvements réels, date de paiement / remboursement)' => [
                    ['Encaissements bruts', $flows['gross'], 'Somme des paiements comptabilisés du mois (avances incluses).'],
                    ['Remboursements exécutés', $flows['refunds'], 'Sorties d’argent réellement enregistrées dans le mois, sur le compte et le mode réels.'],
                    ['Flux net clients', $flows['net'], 'Encaissements bruts − remboursements exécutés.'],
                ],
                'B. Facturation (date d’émission du document)' => [
                    ['Facturé TTC', $figure('facturation_brute'), 'Factures émises dans le mois.'],
                    ['Avoirs émis TTC', $figure('avoirs'), 'Avoirs émis dans le mois (un avoir n’est pas un remboursement).'],
                    ['Facturation nette', $figure('facturation'), 'Facturé − avoirs.'],
                ],
                'C. Position client (situation à la date indiquée)' => [
                    ['Créances début de période', $figure('creances_debut'), 'Solde des créances au dernier jour du mois précédent.'],
                    ['Créances fin de période', $figure('creances_fin'), 'Solde des créances au dernier jour du mois.'],
                    ['Obligations de remboursement fin de période', $figure('obligations_remboursement'), 'Sommes dues au client et non encore remboursées.'],
                    ['Paiements non rattachés à une facture émise', $figures['reconciliation']['unapplied_payments'] ?? '0.0000', 'Avances / acomptes du mois sur commandes non facturées.'],
                    ['Instruments clients en attente (chèques, effets)', $pendingTotal, 'Non compensés : ce n’est pas de l’argent encaissé.'],
                ],
            ];
            foreach ($sections as $title => $lines) {
                $this->line($writer, [$this->text($title.$suffix, $this->bold())]);
                foreach ($lines as [$label, $value, $note]) {
                    $this->line($writer, [$this->text($label), $this->money($value, $currency), $this->text($note)]);
                }
                $this->line($writer, []);
            }
        }
        $this->line($writer, [$this->text('Lecture', $this->bold())]);
        foreach ([
            'Chaque mouvement figure dans le mois de sa date réelle : un encaissement de novembre reste en novembre même s’il est remboursé en décembre.',
            'Le flux net clients est un flux de trésorerie ; la facturation nette est un chiffre d’affaires facturé. Ils ne sont pas comparables ligne à ligne.',
            'Les créances et obligations sont des positions à une date, pas l’activité du mois.',
        ] as $note) {
            $this->line($writer, [$this->text($note)]);
        }
    }

    /** @param array<string, mixed> $totals */
    private function movementsSheet(Writer $writer, Organization $organization, FinancePeriod $period, ?Store $store, array $totals): void
    {
        $sheet = $writer->addNewSheetAndMakeItCurrent();
        $sheet->setName('Mouvements clients');
        $headers = $this->withCurrency ? [...self::MOVEMENT_HEADERS, 'Devise'] : self::MOVEMENT_HEADERS;
        foreach (self::MOVEMENT_WIDTHS as $i => $w) {
            $sheet->setColumnWidth($w, $i + 1);
        }
        $writer->addRow(new Row(array_map(fn (string $h) => new StringCell($h, $this->header()), $headers)));
        $sheet->setSheetView((new SheetView)->setFreezeRow(2));

        $count = 0;
        foreach ($this->register->cursor($organization, $period, $store) as $m) {
            $writer->addRow(new Row([
                $this->text($m['reference']),
                $this->date($m['date']),
                $this->text($m['type_label']),
                $this->text($m['customer']),
                $this->text($m['store']),
                $this->text(implode(', ', $m['order_numbers'])),
                $this->text(implode(', ', $m['invoice_numbers'])),
                $this->text(implode(', ', $m['credit_note_numbers'])),
                $this->text((string) ($m['original_payment_reference'] ?? '')),
                $this->text($m['method_label']),
                $this->text($m['account']),
                $this->money($m['incoming'], $m['currency_code']),
                $this->money($m['outgoing'], $m['currency_code']),
                $this->text($m['status_label']),
                $this->text(trim(($m['reason'] ?? '').' '.($m['external_reference'] ?? ''))),
                $this->text((string) ($m['instrument_note'] ?? '')),
                ...$this->code($m['currency_code']),
            ]));
            $count++;
        }
        $sheet->setAutoFilter(new AutoFilter(0, 1, count($headers) - 1, max(2, $count + 1)));
        // Totals sit OUTSIDE the filter range so filtering never hides them or mixes them into the data.
        $writer->addRow(Row::fromValues([]));
        foreach ($this->currencies as $currency) {
            $suffix = count($this->currencies) > 1 ? ' '.$currency : '';
            $writer->addRow(new Row([
                $this->text('TOTAL'.$suffix, $this->bold()), ...array_fill(0, 10, new EmptyCell(null, null)),
                $this->money($totals['gross_by_currency'][$currency] ?? '0.0000', $currency, true),
                $this->money($totals['refunds_by_currency'][$currency] ?? '0.0000', $currency, true),
            ]));
            $writer->addRow(new Row([
                $this->text('FLUX NET'.$suffix, $this->bold()), ...array_fill(0, 10, new EmptyCell(null, null)),
                $this->money($totals['net_by_currency'][$currency] ?? '0.0000', $currency, true),
            ]));
        }
    }

    /** @param array{invoices: Collection, creditNotes: Collection, scopes: array<string, string>} $docs */
    private function documentsSheet(Writer $writer, FinancePeriod $period, array $docs): void
    {
        $sheet = $writer->addNewSheetAndMakeItCurrent();
        $sheet->setName('Factures et avoirs');
        $headers = ['Type', 'Numéro', 'Date', 'Facture liée', 'Client', 'Portée', 'HT', 'TVA', 'TTC', 'TTC signé'];
        foreach ([12, 22, 12, 20, 30, 26, 16, 16, 16, 16] as $i => $w) {
            $sheet->setColumnWidth($w, $i + 1);
        }
        if ($this->withCurrency) {
            $headers[] = 'Devise';
        }
        $writer->addRow(new Row(array_map(fn (string $h) => new StringCell($h, $this->header()), $headers)));
        $sheet->setSheetView((new SheetView)->setFreezeRow(2));

        $scopeLabel = fn (string $scope) => $scope === 'issued' ? 'Émis dans le mois' : 'Référencé par un mouvement du mois';
        $invoicedTotal = $creditTotal = array_fill_keys($this->currencies, '0.0000');
        $count = 0;
        foreach ($docs['invoices'] as $invoice) {
            $writer->addRow(new Row([
                $this->text('Facture'), $this->text((string) $invoice->invoice_number), $this->date($invoice->invoice_date->toDateString()), $this->text(''),
                $this->text(trim($invoice->customer_company ?: $invoice->customer_name ?: '') ?: '—'),
                $this->text($scopeLabel($docs['scopes']['invoice:'.$invoice->id] ?? 'referenced')),
                $this->money((string) $invoice->subtotal_excl_tax, $invoice->currency_code), $this->money((string) $invoice->tax_total, $invoice->currency_code),
                $this->money((string) $invoice->total_incl_tax, $invoice->currency_code), $this->money((string) $invoice->total_incl_tax, $invoice->currency_code),
                ...$this->code($invoice->currency_code),
            ]));
            if (($docs['scopes']['invoice:'.$invoice->id] ?? '') === 'issued') {
                $invoicedTotal[$invoice->currency_code] = Decimal::add($invoicedTotal[$invoice->currency_code], (string) $invoice->total_incl_tax);
            }
            $count++;
        }
        foreach ($docs['creditNotes'] as $note) {
            $writer->addRow(new Row([
                $this->text('Avoir'), $this->text((string) $note->credit_note_number), $this->date($note->credit_note_date->toDateString()),
                $this->text((string) ($note->invoice?->invoice_number ?? '')), $this->text(''),
                $this->text($scopeLabel($docs['scopes']['credit_note:'.$note->id] ?? 'referenced')),
                $this->money((string) $note->subtotal_excl_tax, $note->currency_code), $this->money((string) $note->tax_total, $note->currency_code),
                $this->money((string) $note->total_incl_tax, $note->currency_code), $this->money(Decimal::subtract('0', (string) $note->total_incl_tax), $note->currency_code),
                ...$this->code($note->currency_code),
            ]));
            if (($docs['scopes']['credit_note:'.$note->id] ?? '') === 'issued') {
                $creditTotal[$note->currency_code] = Decimal::add($creditTotal[$note->currency_code], (string) $note->total_incl_tax);
            }
            $count++;
        }
        $sheet->setAutoFilter(new AutoFilter(0, 1, count($headers) - 1, max(2, $count + 1)));
        $writer->addRow(Row::fromValues([]));
        foreach ($this->currencies as $currency) {
            $suffix = count($this->currencies) > 1 ? ' — '.$currency : '';
            foreach ([
                'Factures émises dans le mois (TTC)' => $invoicedTotal[$currency],
                'Avoirs émis dans le mois (TTC)' => $creditTotal[$currency],
                'Facturation nette du mois (TTC)' => Decimal::subtract($invoicedTotal[$currency], $creditTotal[$currency]),
            ] as $label => $value) {
                $writer->addRow(new Row([$this->text($label.$suffix, $this->bold()), ...array_fill(0, 7, new EmptyCell(null, null)), $this->money($value, $currency, true)]));
            }
        }
    }

    /** @param list<array<string, mixed>> $pending */
    private function advancesSheet(Writer $writer, Organization $organization, FinancePeriod $period, ?Store $store, array $pending): void
    {
        $sheet = $writer->addNewSheetAndMakeItCurrent();
        $sheet->setName('Avances et instruments');
        foreach ([26, 20, 12, 28, 20, 20, 18, 18, 18, 30] as $i => $w) {
            $sheet->setColumnWidth($w, $i + 1);
        }
        $this->line($writer, [$this->text('1. Avances clients reçues dans le mois', $this->bold())]);
        $writer->addRow(new Row(array_map(fn (string $h) => new StringCell($h, $this->header()), ['Référence', 'Mode', 'Date', 'Client', 'Compte', 'Commande(s)', 'Montant', 'Non affecté', $this->withCurrency ? 'Devise' : '', 'Remarque'])));
        $advanceTotal = $unallocatedTotal = array_fill_keys($this->currencies, '0.0000');
        foreach ($this->register->cursor($organization, $period, $store, ['type' => 'advance']) as $m) {
            $writer->addRow(new Row([
                $this->text($m['reference']), $this->text($m['method_label']), $this->date($m['date']), $this->text($m['customer']), $this->text($m['account']),
                $this->text(implode(', ', $m['order_numbers'])), $this->money($m['incoming'], $m['currency_code']), $this->money((string) $m['unallocated'], $m['currency_code']),
                $this->withCurrency ? $this->text($m['currency_code']) : new EmptyCell(null, null), $this->text((string) ($m['instrument_note'] ?? '')),
            ]));
            $advanceTotal[$m['currency_code']] = Decimal::add($advanceTotal[$m['currency_code']] ?? '0.0000', $m['incoming']);
            $unallocatedTotal[$m['currency_code']] = Decimal::add($unallocatedTotal[$m['currency_code']] ?? '0.0000', (string) $m['unallocated']);
        }
        foreach ($this->currencies as $currency) {
            $writer->addRow(new Row([$this->text('Total avances'.(count($this->currencies) > 1 ? ' '.$currency : ''), $this->bold()), ...array_fill(0, 5, new EmptyCell(null, null)),
                $this->money($advanceTotal[$currency] ?? '0.0000', $currency, true), $this->money($unallocatedTotal[$currency] ?? '0.0000', $currency, true)]));
        }
        $this->line($writer, [$this->text('Une avance affectée à une commande reste comptée une seule fois : dans l’encaissement du mois où l’argent est reçu.')]);
        $this->line($writer, []);

        $this->line($writer, [$this->text('2. Instruments clients en attente (non compensés au '.$period->end->format('d/m/Y').')', $this->bold())]);
        $writer->addRow(new Row(array_map(fn (string $h) => new StringCell($h, $this->header()), ['Numéro', 'Type', 'Reçu le', 'Client', 'Banque émettrice', 'Commande', 'Montant', 'État', 'Échéance', 'Compte', ...($this->withCurrency ? ['Devise'] : [])])));
        $pendingTotal = array_fill_keys($this->currencies, '0.0000');
        foreach ($pending as $i) {
            $writer->addRow(new Row([
                $this->text($i['number']), $this->text($i['type']), $this->date($i['received_date']), $this->text($i['customer']), $this->text((string) $i['bank']),
                $this->text((string) $i['order_number']), $this->money($i['amount'], $i['currency_code']), $this->text($i['state_label']),
                $i['maturity_date'] ? $this->date($i['maturity_date']) : new EmptyCell(null, null), $this->text($i['account']),
                ...$this->code($i['currency_code']),
            ]));
            $pendingTotal[$i['currency_code']] = Decimal::add($pendingTotal[$i['currency_code']], $i['amount']);
        }
        foreach ($this->currencies as $currency) {
            $writer->addRow(new Row([$this->text('Total en attente'.(count($this->currencies) > 1 ? ' '.$currency : ''), $this->bold()), ...array_fill(0, 5, new EmptyCell(null, null)), $this->money($pendingTotal[$currency], $currency, true)]));
        }
        $this->line($writer, [$this->text('Un instrument en attente n’est pas de l’argent encaissé : il n’apparaît dans les mouvements qu’une fois compensé.')]);
    }

    /**
     * GF-07: what left the company in the month — supplier payments and expenses. One row per POSTED outgoing payment (a payment
     * settling several obligations is listed once, with every obligation it settles), so nothing is counted twice. Only built for
     * members who may also read the month-end obligations; the customer-side sheets above are unchanged.
     */
    private function disbursementsSheet(Writer $writer, Organization $organization, FinancePeriod $period, ?Store $store): void
    {
        $sheet = $writer->addNewSheetAndMakeItCurrent();
        $sheet->setName('Décaissements et charges');
        foreach ([18, 12, 28, 22, 24, 16, 44, 22, 18] as $i => $w) {
            $sheet->setColumnWidth($w, $i + 1);
        }
        $sheet->setSheetView((new SheetView)->setFreezeRow(2));
        $writer->addRow(new Row(array_map(fn (string $h) => new StringCell($h, $this->header()), ['Paiement', 'Date', 'Bénéficiaire / fournisseur', 'Mode', 'Compte financier', 'Montant', 'Charges / obligations réglées', 'Référence', $this->withCurrency ? 'Devise' : ''])));
        $payments = DB::table('finance_outgoing_payments as p')
            ->leftJoin('financial_accounts as fa', fn ($join) => $join->on('fa.id', '=', 'p.financial_account_id')->on('fa.organization_id', '=', 'p.organization_id'))
            ->leftJoin('suppliers as s', fn ($join) => $join->on('s.id', '=', 'p.supplier_id')->on('s.organization_id', '=', 'p.organization_id'))
            ->where('p.organization_id', $organization->getKey())->where('p.status', 'posted')
            ->when($store, fn ($query) => $query->where('p.store_id', $store->getKey()))
            ->whereDate('p.payment_date', '>=', $period->start->toDateString())->whereDate('p.payment_date', '<=', $period->end->toDateString())
            ->orderBy('p.payment_date')->orderBy('p.id')
            ->get(['p.id', 'p.payment_number', 'p.payment_date', 'p.payment_method', 'p.amount', 'p.currency_code', 'p.reference', 'p.beneficiary_name', 's.name as supplier', 'fa.name as account']);
        $labels = $payments->isEmpty() ? collect() : DB::table('finance_outgoing_payment_allocations as a')
            ->join('finance_obligations as o', fn ($join) => $join->on('o.id', '=', 'a.obligation_id')->on('o.organization_id', '=', 'a.organization_id'))
            ->where('a.organization_id', $organization->getKey())->whereIn('a.outgoing_payment_id', $payments->pluck('id')->all())
            ->orderBy('o.due_date')->get(['a.outgoing_payment_id', 'o.category', 'o.label', 'o.obligation_number'])->groupBy('outgoing_payment_id');
        $total = array_fill_keys($this->currencies, '0.0000');
        foreach ($payments as $payment) {
            $settled = collect($labels[$payment->id] ?? [])->map(fn ($row) => FinanceObligationCategory::tryFrom((string) $row->category)?->label().' — '.$row->label.' ('.$row->obligation_number.')')->implode(' ; ');
            $writer->addRow(new Row([
                $this->text((string) $payment->payment_number), $this->date(substr((string) $payment->payment_date, 0, 10)), $this->text((string) ($payment->supplier ?: $payment->beneficiary_name ?: '—')),
                $this->text((string) $payment->payment_method), $this->text((string) ($payment->account ?? '')), $this->money((string) $payment->amount, (string) $payment->currency_code),
                $this->text($settled), $this->text((string) ($payment->reference ?? '')), ...$this->code((string) $payment->currency_code),
            ]));
            $total[$payment->currency_code] = Decimal::add($total[$payment->currency_code] ?? '0.0000', (string) $payment->amount);
        }
        foreach ($this->currencies as $currency) {
            $writer->addRow(new Row([$this->text('Total décaissé'.(count($this->currencies) > 1 ? ' '.$currency : ''), $this->bold()), ...array_fill(0, 4, new EmptyCell(null, null)), $this->money($total[$currency] ?? '0.0000', $currency, true)]));
        }
        $this->line($writer, [$this->text('Paiements sortants enregistrés dans le mois, à leur date de paiement. Les paiements inversés n’y figurent pas. Ce n’est ni un coût ni un bénéfice : c’est de l’argent sorti.')]);
    }

    /** @param array<string, mixed> $totals */
    private function accountsSheet(Writer $writer, array $totals): void
    {
        $sheet = $writer->addNewSheetAndMakeItCurrent();
        $sheet->setName('Comptes et modes');
        foreach ([30, 18, 18, 18, 18] as $i => $w) {
            $sheet->setColumnWidth($w, $i + 1);
        }
        foreach ([
            ['Par compte financier', 'by_account', fn (array $r) => [$r['account']]],
            ['Par mode de paiement', 'by_method', fn (array $r) => [$r['method_label']]],
            ['Par compte et mode', 'by_account_method', fn (array $r) => [$r['account'].' · '.$r['method_label']]],
        ] as [$title, $key, $label]) {
            $this->line($writer, [$this->text($title, $this->bold())]);
            $writer->addRow(new Row(array_map(fn (string $h) => new StringCell($h, $this->header()), ['Libellé', 'Encaissé', 'Remboursé', 'Net', $this->withCurrency ? 'Devise' : ''])));
            foreach ($totals[$key] as $r) {
                $currency = $r['currency_code'];
                $writer->addRow(new Row([$this->text($label($r)[0]), $this->money($r['incoming'], $currency), $this->money($r['outgoing'], $currency), $this->money($r['net'], $currency), ...$this->code($currency)]));
            }
            foreach ($this->currencies as $currency) {
                $writer->addRow(new Row([$this->text('TOTAL'.(count($this->currencies) > 1 ? ' '.$currency : ''), $this->bold()),
                    $this->money($totals['gross_by_currency'][$currency] ?? '0.0000', $currency, true),
                    $this->money($totals['refunds_by_currency'][$currency] ?? '0.0000', $currency, true),
                    $this->money($totals['net_by_currency'][$currency] ?? '0.0000', $currency, true), ...$this->code($currency)]));
            }
            $this->line($writer, []);
        }
    }

    // ---------------------------------------------------------------- helpers

    /** @return list<Cell> the « Devise » cell of a register row, when the dossier carries that column */
    private function code(string $currency): array
    {
        return $this->withCurrency ? [$this->text($currency)] : [];
    }

    /** @param list<Cell> $cells */
    private function line(Writer $writer, array $cells): void
    {
        $writer->addRow($cells === [] ? Row::fromValues([]) : new Row($cells));
    }

    private function text(string $value, ?Style $style = null): Cell
    {
        return new StringCell((string) SpreadsheetSafeText::escape($value), $style);
    }

    private function date(string $iso): Cell
    {
        return new DateTimeCell(new DateTimeImmutable($iso, new DateTimeZone('UTC')), (new Style)->setFormat('dd/mm/yyyy'));
    }

    private function money(string $decimal, string $currency, bool $bold = false): Cell
    {
        $style = (new Style)->setFormat('#,##0.00" '.preg_replace('/[^A-Z]/', '', $currency).'"');
        if ($bold) {
            $style->setFontBold();
        }

        // Output boundary only (reviewed exception in financial-precision-exceptions.php): the exact decimal string is converted once
        // because an XLSX numeric cell stores a double; totals are summed in decimals beforehand and the float is never read back.
        return new NumericCell((float) $decimal, $style);
    }

    private function title(): Style
    {
        return (new Style)->setFontBold()->setFontSize(14);
    }

    private function bold(): Style
    {
        return (new Style)->setFontBold();
    }

    private function header(): Style
    {
        return (new Style)->setFontBold()->setFontColor(Color::WHITE)->setBackgroundColor('1F2937');
    }
}
