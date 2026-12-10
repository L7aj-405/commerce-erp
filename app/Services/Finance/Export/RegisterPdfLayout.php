<?php

namespace App\Services\Finance\Export;

use App\Models\Organization;
use Illuminate\Validation\ValidationException;

/**
 * What the printable Finance registers share (view `finance.register-pdf`): the embedded logo, the refusal of scripts the
 * PDF engine cannot lay out, and a legible column layout.
 *
 * Legibility is a rule, not a hope: every column has a minimum width (widened to its longest unbreakable value); a
 * selection that does not fit the page is refused instead of being clipped. A report may declare a denser type size, used
 * only when the normal one does not fit.
 */
class RegisterPdfLayout
{
    /**
     * DejaVu Sans advance widths in millimetres [digit, capital letter, anything else]: table rows are 7.5 pt regular, the
     * totals row 6.5 pt bold. The dense layout prints rows at 6.3 pt and totals at 5.6 pt.
     */
    private const ROW_GLYPHS = [1.69, 2.05, 0.9];

    private const TOTAL_GLYPHS = [1.6, 2.0, 0.9];

    private const DENSE_ROW_GLYPHS = [1.42, 1.72, 0.76];

    private const DENSE_TOTAL_GLYPHS = [1.38, 1.72, 0.78];

    private const PADDING_MM = 2.8;

    /** The logo box in millimetres. */
    private const LOGO_WIDTH_MM = 55;

    private const LOGO_HEIGHT_MM = 19;

    /** Right-to-left scripts the PDF engine cannot lay out (includes the Arabic presentation forms). */
    private const UNSUPPORTED_SCRIPT = '/[\p{Arabic}\p{Hebrew}]/u';

    private const ADVICE = ' Le moteur PDF actuel les afficherait de façon illisible : exportez en Excel';

    public function __construct(private readonly ReportLogoResolver $logos) {}

    /** @return array{src: string, width: string, height: string}|null the embedded logo and its printed size */
    public function logo(Organization $organization): ?array
    {
        $logo = $this->logos->resolve($organization);
        if ($logo === null) {
            return null;
        }
        [$width, $height] = $logo->fit(self::LOGO_WIDTH_MM, self::LOGO_HEIGHT_MM);

        return [
            'src' => 'data:image/png;base64,'.base64_encode($logo->png),
            'width' => number_format($width, 2, '.', ''),
            'height' => number_format($height, 2, '.', ''),
        ];
    }

    public function unsupported(string $text): bool
    {
        return preg_match(self::UNSUPPORTED_SCRIPT, $text) === 1;
    }

    /**
     * The company identity and the report scope, printed on every report. Names are never altered or transliterated.
     *
     * @param  array<string, mixed>  $seller
     * @param  list<array{string, string}>  $scope
     */
    public function refuseUnsupportedHeader(array $seller, array $scope): void
    {
        $header = [$seller['legal_name'], (string) $seller['address'], ...$seller['contacts'], ...$seller['identifiers']];
        if ($this->unsupported(implode(' ', $header))) {
            $this->refuse('Le profil de documents de la société contient des caractères arabes ou hébreux.');
        }
        if ($this->unsupported(implode(' ', array_column($scope, 1)))) {
            $this->refuse('Le nom du magasin ou la recherche contient des caractères arabes ou hébreux.');
        }
    }

    public function refuse(string $reason, string $alternative = ''): never
    {
        throw ValidationException::withMessages(['content' => $reason.self::ADVICE.$alternative.'.']);
    }

    /**
     * Percentages of the page for the chosen columns only: each gets its legible minimum, then the spare room is shared
     * (the `flexible` column takes the largest part).
     *
     * @param  array<string, int>  $minimums  selected column => narrowest legible width in millimetres, in report order
     * @param  list<string>  $wrapping  columns whose text may wrap; every other value must stay on one line
     * @param  array<int, array<string, string>>  $cells
     * @param  array<string, array<string, string>>  $totals
     * @return array{widths: array<string, float>, dense: bool}
     */
    public function columns(array $minimums, array $wrapping, string $flexible, array $cells, array $totals, string $orientation, bool $allowDense = false): array
    {
        $page = InvoiceRegisterColumns::PAGE_WIDTHS[$orientation];
        $dense = false;
        $required = $this->required($minimums, $wrapping, $cells, $totals, self::ROW_GLYPHS, self::TOTAL_GLYPHS);
        if (array_sum($required) > $page && $allowDense) {
            $dense = true;
            // The declared minimums shrink with the type size.
            $required = $this->required(array_map(fn (int $width) => intdiv($width * 84, 100), $minimums), $wrapping, $cells, $totals, self::DENSE_ROW_GLYPHS, self::DENSE_TOTAL_GLYPHS);
        }
        $needed = array_sum($required);
        if ($needed > $page) {
            throw ValidationException::withMessages(['columns' => $orientation === 'portrait'
                ? 'Trop de colonnes pour une page A4 en portrait : choisissez le format paysage ou réduisez la sélection.'
                : 'Trop de colonnes pour une page lisible : réduisez la sélection.']);
        }

        $shares = [];
        foreach (array_keys($required) as $key) {
            $shares[$key] = $key === $flexible ? 4 : 1;
        }
        $spare = $page - $needed;
        $weight = array_sum($shares);
        $widths = [];
        foreach (array_keys($required) as $key) {
            // Millimetres of layout, not money.
            $widths[$key] = ($required[$key] + intdiv($spare * $shares[$key] * 100, $weight) / 100) * 100 / $page;
        }

        return ['widths' => $widths, 'dense' => $dense];
    }

    /**
     * @param  array<string, int>  $minimums
     * @param  list<string>  $wrapping
     * @param  array<int, array<string, string>>  $cells
     * @param  array<string, array<string, string>>  $totals
     * @param  array{float, float, float}  $rowGlyphs
     * @param  array{float, float, float}  $totalGlyphs
     * @return array<string, int>
     */
    private function required(array $minimums, array $wrapping, array $cells, array $totals, array $rowGlyphs, array $totalGlyphs): array
    {
        $required = [];
        foreach ($minimums as $key => $minimum) {
            $required[$key] = $minimum;
            if (in_array($key, $wrapping, true)) {
                continue;
            }
            foreach ([[$rowGlyphs, array_column($cells, $key)], [$totalGlyphs, array_column($totals, $key)]] as [$glyphs, $values]) {
                foreach ($values as $value) {
                    $required[$key] = max($required[$key], $this->textWidth($value, $glyphs));
                }
            }
        }

        return $required;
    }

    /** @param  array{float, float, float}  $glyphs  millimetres of layout (not money), rounded up */
    private function textWidth(string $value, array $glyphs): int
    {
        [$digit, $capital, $other] = $glyphs;
        $digits = preg_match_all('/[0-9]/', $value);
        $capitals = preg_match_all('/[A-Z]/', $value);

        return (int) ceil($digits * $digit + $capitals * $capital + (mb_strlen($value) - $digits - $capitals) * $other + self::PADDING_MM);
    }
}
