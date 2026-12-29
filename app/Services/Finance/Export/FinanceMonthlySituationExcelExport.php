<?php

namespace App\Services\Finance\Export;

use App\Models\FinanceRecurringObligationTemplate;
use App\Models\Organization;
use App\Models\Store;
use App\Services\Finance\CurrencyTotals;
use App\Services\Finance\FinanceMonthlySituationService;
use App\Services\Finance\FinanceMonthReviewService;
use App\Services\Finance\FinancePeriod;
use App\Services\Finance\FinanceTreasuryForecastService;
use App\Support\SpreadsheetSafeText;
use DateTimeImmutable;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer;
use RuntimeException;
use Throwable;

class FinanceMonthlySituationExcelExport
{
    public function __construct(
        private readonly FinanceMonthlySituationService $situation,
        private readonly FinanceTreasuryForecastService $treasury,
        private readonly FinanceMonthReviewService $reviews,
    ) {}

    private bool $withCurrency = false;

    /** @var array<string, Style> */
    private array $sharedStyles = [];

    /** @return list<mixed> */
    private function line(array $values, string $currency): array
    {
        return $this->withCurrency ? [...$values, $currency] : $values;
    }

    /** @param array<string,mixed> $detailFilters */
    public function build(Organization $organization, FinancePeriod $period, ?Store $store, array $detailFilters): string
    {
        $base = tempnam(sys_get_temp_dir(), 'finance_monthly_');
        if ($base === false) {
            throw new RuntimeException('Impossible de préparer le fichier Excel.');
        }
        @unlink($base);
        $path = $base.'.xlsx';
        $writer = new Writer;

        try {
            $writer->openToFile($path);
            // UX-R11: a « Devise » column is appended to the registers when records are not all in the platform currency.
            $this->withCurrency = CurrencyTotals::of($organization, CurrencyTotals::SUPPLIER) !== [CurrencyTotals::platformCurrency()];
            $rows = $this->situation->exportRows($organization, $period, $store, $detailFilters);
            $this->situationSheet($writer, $organization, $period, $store, $rows);
            $this->supplierSheet($writer, $organization, $period, $store);
            $this->recurringSheet($writer, $organization, $period, $store);
            $this->futureSheet($writer, $organization, $period, $store);
            $this->expectedSheet($writer, $organization, $period, $store);
            $writer->close();
            $bytes = file_get_contents($path);
            if ($bytes === false) {
                throw new RuntimeException('Impossible de finaliser le fichier Excel.');
            }

            return $bytes;
        } catch (Throwable $exception) {
            try {
                $writer->close();
            } catch (Throwable) {
            }
            throw $exception;
        } finally {
            @unlink($path);
        }
    }

    private function situationSheet(Writer $writer, Organization $organization, FinancePeriod $period, ?Store $store, iterable $rows): void
    {
        $sheet = $writer->getCurrentSheet();
        $sheet->setName('Situation');
        foreach ([18, 16, 18, 20, 24, 20, 16, 16, 16, 18, 20] as $i => $width) {
            $sheet->setColumnWidth($width, $i + 1);
        }
        $sheet->setSheetView(new SheetView(freezeRow: 18));
        $kpis = $this->situation->kpis($organization, $period, $store);
        $forecast = $this->treasury->forecast($organization, $period, $store);
        $review = $this->reviews->state($organization, $period, $store);
        $expected = $this->treasury->expectedRemaining($organization, $period, $store);

        $this->add($writer, ['Situation fin de mois'], $this->title());
        $this->add($writer, ['Organisation', $organization->name]);
        $this->add($writer, ['Période', $period->label()]);
        $this->add($writer, ['Boutique', $store?->name ?? 'Toutes les boutiques']);
        $this->add($writer, ['Exporté le', now()->format('d/m/Y H:i')]);
        $this->add($writer, ['Statut de revue', $this->reviewLabel($review['status']).($review['stale'] ? ' — données modifiées après clôture' : '')]);
        $this->add($writer, []);
        // Same breakdown the page shows (FinanceMonthlySituationService::breakdown), laid out beside the KPI block.
        $breakdown = $this->situation->breakdown($organization, $period, $store);
        // One block per currency; a platform-currency-only organization gets exactly the single block.
        $currencies = CurrencyTotals::named($kpis, $breakdown, $expected, $forecast['available']);
        foreach ($currencies as $index => $currency) {
            $in = fn (string|array|null $value): float => $this->money(CurrencyTotals::amountIn($value, $currency));
            $orNone = fn (string|array|null $value, string $label) => CurrencyTotals::amountIn($value, $currency) === null ? $label : $in($value);
            $bucket = fn (string $label, array $row): array => ['', $label, $in($row['planned']), $in($row['paid']), $in($row['remaining'])];
            $moneyColumns = [1 => $this->moneyStyle($currency), 4 => $this->moneyStyle($currency), 5 => $this->moneyStyle($currency), 6 => $this->moneyStyle($currency)];
            $suffix = count($currencies) > 1 ? ' ('.$currency.')' : '';
            if ($index > 0) {
                $this->add($writer, []);
            }
            $lines = [
                [['Indicateur', 'Montant'.$suffix], ['', 'Répartition des obligations'.$suffix, 'Prévu', 'Payé', 'Reste'], true],
                [['Solde disponible', $orNone($forecast['available'], 'Solde non configuré')], $bucket('Échéances du mois', $breakdown['current_month']), false],
                [['Total prévu (échéances du mois)', $in($kpis['planned'])], $bucket('Reports des périodes précédentes', $breakdown['carried_forward']), false],
                [['Total payé (échéances du mois)', $in($kpis['paid'])], $bucket('Total restant jusqu’à fin de période', $breakdown['inclusive']), false],
                [['Reste à payer (échéances du mois)', $in($kpis['remaining'])], ['', 'Périmètre : '.$period->label().' — échéances du mois = échéance dans le mois ; reports = échéance antérieure avec solde restant.'], false],
                [['En retard', $in($kpis['overdue'])], ['', 'Total jusqu’à fin de période = mois + reports (hors échéances futures et annulées). Payé = paiements validés, hors contrepassés. Reste = prévu − payé − avoirs fournisseurs imputés.'], false],
                [['Encaissements attendus', $in($expected)], [], false],
                [['Prévision fin de mois', $orNone($forecast['projected'], 'Indisponible')], [], false],
                [['Manque', $orNone($forecast['shortage'], 'Indisponible')], [], false],
            ];
            foreach ($lines as [$left, $right, $isHeader]) {
                $this->add($writer, array_merge($left, $right), $isHeader ? $this->header() : null, $isHeader ? [] : $moneyColumns);
            }
        }
        $this->add($writer, []);
        $this->add($writer, $this->line(['Échéance', 'N°', 'Libellé', 'Type', 'Fournisseur / bénéficiaire', 'Référence', 'Prévu', 'Payé', 'Reste', 'Statut', 'Boutique'], 'Devise'), $this->header());
        foreach ($rows as $row) {
            $style = $this->moneyStyle($row['currency_code']);
            $this->add($writer, $this->line([$this->date($row['due_date']), $row['number'], $row['label'], $row['category'], $row['beneficiary'], $row['reference'] ?? '—',
                $this->money($row['planned']), $this->money($row['paid']), $this->money($row['remaining']), $row['status'], $row['store']], $row['currency_code']), null,
                [0 => $this->dateStyle(), 6 => $style, 7 => $style, 8 => $style]);
        }
    }

    private function supplierSheet(Writer $writer, Organization $organization, FinancePeriod $period, ?Store $store): void
    {
        $sheet = $writer->addNewSheetAndMakeItCurrent();
        $sheet->setName('Fournisseurs');
        $sheet->setSheetView(new SheetView(freezeRow: 2));
        foreach ([28, 18, 18, 20, 18, 18, 18, 16] as $i => $width) {
            $sheet->setColumnWidth($width, $i + 1);
        }
        $this->add($writer, $this->line(['Fournisseur', 'Total programmé', 'Payé', 'Engagé chèques/traites', 'Reste', 'En retard', 'Prochaine échéance', 'Nombre d’échéances'], 'Devise'), $this->header());
        foreach ($this->situation->supplierSummary($organization, $period, $store) as $row) {
            $style = $this->moneyStyle($row['currency_code']);
            $this->add($writer, $this->line([$row['beneficiary'], $this->money($row['planned']), $this->money($row['paid']), $this->money($row['committed']), $this->money($row['remaining']), $this->money($row['overdue']), $row['next_due_date'] ? $this->date($row['next_due_date']) : '—', $row['obligation_count']], $row['currency_code']), null,
                [1 => $style, 2 => $style, 3 => $style, 4 => $style, 5 => $style, 6 => $this->dateStyle()]);
        }
    }

    private function recurringSheet(Writer $writer, Organization $organization, FinancePeriod $period, ?Store $store): void
    {
        $sheet = $writer->addNewSheetAndMakeItCurrent();
        $sheet->setName('Charges récurrentes');
        $sheet->setSheetView(new SheetView(freezeRow: 2));
        foreach ([26, 18, 28, 18, 22, 16, 16, 14, 18] as $i => $width) {
            $sheet->setColumnWidth($width, $i + 1);
        }
        $this->add($writer, $this->line(['Libellé', 'Type', 'Fournisseur / bénéficiaire', 'Montant', 'Règle échéance', 'Début', 'Fin', 'Statut', 'Prochaine échéance'], 'Devise'), $this->header());
        FinanceRecurringObligationTemplate::query()->withoutGlobalScopes()->where('organization_id', $organization->id)
            ->when($store, fn ($query) => $query->where('store_id', $store->id))->with('supplier:id,name')->orderBy('id')->lazyById(500)
            ->each(function ($row) use ($writer, $period) {
                $rule = $row->due_day_mode->label().($row->due_day ? ' · jour '.$row->due_day : '');
                $next = $row->active ? $period->start->copy()->day(min((int) ($row->due_day ?: $period->end->day), $period->end->day))->toDateString() : null;
                $this->add($writer, $this->line([$row->label, $row->category->label(), $row->supplier?->name ?: $row->beneficiary_name ?: '—', $this->money((string) $row->planned_amount),
                    $rule, $this->date($row->start_date->toDateString()), $row->end_date ? $this->date($row->end_date->toDateString()) : '—', $row->active ? 'Active' : 'Inactive', $next ? $this->date($next) : '—'], $row->currency_code), null,
                    [3 => $this->moneyStyle($row->currency_code), 5 => $this->dateStyle(), 6 => $this->dateStyle(), 8 => $this->dateStyle()]);
            });
    }

    private function futureSheet(Writer $writer, Organization $organization, FinancePeriod $period, ?Store $store): void
    {
        $sheet = $writer->addNewSheetAndMakeItCurrent();
        $sheet->setName('Échéances futures');
        $sheet->setSheetView(new SheetView(freezeRow: 2));
        foreach ([16, 28, 18, 22, 18, 24, 16] as $i => $width) {
            $sheet->setColumnWidth($width, $i + 1);
        }
        $this->add($writer, $this->line(['Date', 'Fournisseur / bénéficiaire', 'Type', 'Référence', 'Montant', 'Source', 'Statut'], 'Devise'), $this->header());
        foreach ($this->situation->futureSupplierObligations($organization, $period, $store, null) as $row) {
            $this->add($writer, $this->line([$this->date($row['due_date']), $row['supplier'], $row['category'], $row['reference'] ?? '—', $this->money($row['amount']), $row['source'], $row['status']], $row['currency_code']), null,
                [0 => $this->dateStyle(), 4 => $this->moneyStyle($row['currency_code'])]);
        }
    }

    private function expectedSheet(Writer $writer, Organization $organization, FinancePeriod $period, ?Store $store): void
    {
        $sheet = $writer->addNewSheetAndMakeItCurrent();
        $sheet->setName('Encaissements attendus');
        $sheet->setSheetView(new SheetView(freezeRow: 2));
        foreach ([16, 26, 18, 20, 18, 18, 18, 18] as $i => $width) {
            $sheet->setColumnWidth($width, $i + 1);
        }
        $this->add($writer, $this->line(['Date prévue', 'Client', 'Sales Order', 'Référence', 'Montant prévu', 'Montant rapproché', 'Reste attendu', 'Statut'], 'Devise'), $this->header());
        foreach ($this->treasury->expectedRows($organization, $period, $store, null) as $row) {
            $style = $this->moneyStyle($row['currency_code']);
            $this->add($writer, $this->line([$this->date($row['expected_date']), $row['customer'], $row['order_number'], $row['reference'] ?? '—',
                $this->money($row['amount']), $this->money($row['matched']), $this->money($row['remaining']), $this->expectedLabel($row['status'])], $row['currency_code']), null,
                [0 => $this->dateStyle(), 4 => $style, 5 => $style, 6 => $style]);
        }
    }

    /** @param array<int,Style> $columnStyles */
    private function add(Writer $writer, array $values, ?Style $style = null, array $columnStyles = []): void
    {
        // A row takes either one style for every cell or per-column styles; no caller combines both.
        $values = SpreadsheetSafeText::row($values);
        $writer->addRow($style === null
            ? Row::fromValuesWithStyles($values, $columnStyles)
            : Row::fromValuesWithStyle($values, $style));
    }

    private function date(string $date): DateTimeImmutable
    {
        return new DateTimeImmutable($date);
    }

    private function money(?string $value): float
    {
        return round((float) ($value ?? '0'), 2);
    }

    /** A cell style renders on its own in OpenSpout 5, so it carries the workbook font unless it sets another. */
    private function base(): Style
    {
        return new Style(fontSize: Options::DEFAULT_FONT_SIZE, fontName: Options::DEFAULT_FONT_NAME);
    }

    /** The writer registers one style per object, so identical looks must share one instance. */
    private function shared(Style $style): Style
    {
        return $this->sharedStyles[serialize($style)] ??= $style;
    }

    private function header(): Style
    {
        return $this->shared($this->base()->withFontBold(true)->withFontColor('FFFFFF')->withBackgroundColor('243B31'));
    }

    private function title(): Style
    {
        return $this->shared($this->base()->withFontBold(true)->withFontSize(14)->withFontColor('243B31'));
    }

    private function total(): Style
    {
        return $this->shared($this->base()->withFontBold(true)->withBackgroundColor('EAF0EC'));
    }

    private function moneyStyle(string $currency): Style
    {
        return $this->shared($this->base()->withFormat('#,##0.00" '.preg_replace('/[^A-Z]/', '', $currency).'"'));
    }

    private function dateStyle(): Style
    {
        return $this->shared($this->base()->withFormat('dd/mm/yyyy'));
    }

    private function reviewLabel(string $status): string
    {
        return ['open' => 'Ouvert', 'reviewed' => 'Vérifié', 'closed' => 'Clôturé'][$status] ?? $status;
    }

    private function expectedLabel(string $status): string
    {
        return ['planned' => 'Planifié', 'partial' => 'Partiellement reçu', 'received' => 'Reçu', 'overdue' => 'En retard', 'cancelled' => 'Annulé'][$status] ?? $status;
    }
}
