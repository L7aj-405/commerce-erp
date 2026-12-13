<?php

namespace App\Services\Exports;

use Closure;
use Illuminate\Validation\ValidationException;

/**
 * A normalised export configuration. A request is validated strictly against the member's columns; a stored template is
 * read leniently (a column that no longer exists, or is no longer permitted, is dropped, never shown).
 */
final class ExportConfig
{
    public const FORMATS = ['pdf', 'xlsx'];

    public const MODES = ['professional', 'simple', 'raw'];

    public const BRANDING = ['logo', 'name', 'address', 'contacts', 'identifiers'];

    public const TITLE_MAX = 120;

    /**
     * @param  list<array{key: string, visible: bool, width: int}>  $columns  in display order
     * @param  array<string, bool>  $branding
     */
    private function __construct(
        public readonly string $format,
        public readonly string $mode,
        public readonly ?string $title,
        public readonly array $columns,
        public readonly array $branding,
        public readonly bool $totals,
        public readonly ?string $subtotalBy,
        public readonly string $orientation,
        public readonly float $fontSize,
        public readonly int $margin,
        public readonly bool $pageNumbers,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @param  list<ExportColumn>  $available
     */
    public static function fromInput(array $input, array $available, bool $strict = true): self
    {
        $errors = [];
        $pick = function (string $key, array $allowed, string $default) use ($input, $strict, &$errors): string {
            $value = $input[$key] ?? $default;
            if (is_string($value) && in_array($value, $allowed, true)) {
                return $value;
            }
            if ($strict) {
                $errors[$key] = 'Valeur inconnue.';
            }

            return $default;
        };
        $byKey = [];
        foreach ($available as $column) {
            $byKey[$column->key] = $column;
        }

        $columns = [];
        $requested = is_array($input['columns'] ?? null) ? $input['columns'] : [];
        foreach ($requested as $item) {
            $key = is_array($item) && is_string($item['key'] ?? null) ? $item['key'] : null;
            if ($key === null || ! isset($byKey[$key]) || isset($columns[$key])) {
                if ($strict) {
                    $errors['columns'] = 'Colonne inconnue ou en double.';
                }

                continue;
            }
            $width = is_numeric($item['width'] ?? null) ? (int) $item['width'] : $byKey[$key]->width;
            $columns[$key] = ['key' => $key, 'visible' => filter_var($item['visible'] ?? true, FILTER_VALIDATE_BOOLEAN), 'width' => max(5, min(80, $width))];
        }
        // A column the configuration does not mention stays available, hidden (or visible when nothing was chosen at all).
        foreach ($byKey as $key => $column) {
            $columns[$key] ??= ['key' => $key, 'visible' => $requested === [] && $column->full, 'width' => $column->width];
        }
        if ($strict && array_filter($columns, fn (array $c) => $c['visible']) === []) {
            $errors['columns'] = 'Sélectionnez au moins une colonne.';
        }

        $title = is_string($input['title'] ?? null) ? trim($input['title']) : '';
        if ($strict && mb_strlen($title) > self::TITLE_MAX) {
            $errors['title'] = 'Le titre est limité à '.self::TITLE_MAX.' caractères.';
        }

        $branding = [];
        foreach (self::BRANDING as $key) {
            $branding[$key] = filter_var($input['branding'][$key] ?? true, FILTER_VALIDATE_BOOLEAN);
        }

        $subtotalBy = is_string($input['subtotal_by'] ?? null) && $input['subtotal_by'] !== '' ? $input['subtotal_by'] : null;
        if ($subtotalBy !== null && ! (($byKey[$subtotalBy] ?? null)?->groupable)) {
            if ($strict) {
                $errors['subtotal_by'] = 'Regroupement indisponible pour ce rapport.';
            }
            $subtotalBy = null;
        }

        $mode = $pick('mode', self::MODES, 'professional');
        $format = $pick('format', self::FORMATS, 'pdf');
        $orientation = $pick('orientation', ['landscape', 'portrait'], 'landscape');
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return new self(
            format: $format,
            mode: $mode,
            title: $title === '' ? null : mb_substr($title, 0, self::TITLE_MAX),
            columns: array_values($columns),
            branding: $branding,
            // Raw data is headers and rows only.
            totals: $mode !== 'raw' && filter_var($input['totals'] ?? true, FILTER_VALIDATE_BOOLEAN),
            subtotalBy: $mode === 'raw' ? null : $subtotalBy,
            orientation: $orientation,
            fontSize: max(6.0, min(11.0, is_numeric($input['font_size'] ?? null) ? (float) $input['font_size'] : 7.5)),
            margin: max(5, min(25, is_numeric($input['margin'] ?? null) ? (int) $input['margin'] : 10)),
            pageNumbers: filter_var($input['page_numbers'] ?? true, FILTER_VALIDATE_BOOLEAN),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'format' => $this->format, 'mode' => $this->mode, 'title' => $this->title, 'columns' => $this->columns,
            'branding' => $this->branding, 'totals' => $this->totals, 'subtotal_by' => $this->subtotalBy,
            'orientation' => $this->orientation, 'font_size' => $this->fontSize, 'margin' => $this->margin,
            'page_numbers' => $this->pageNumbers,
        ];
    }

    /**
     * The three templates every report ships with.
     *
     * @param  list<ExportColumn>  $available
     * @return list<array{id: string, name: string, config: array<string, mixed>}>
     */
    public static function builtIns(array $available, string $format): array
    {
        $make = function (string $mode, Closure $visible) use ($available, $format): array {
            $columns = array_map(fn (ExportColumn $c) => ['key' => $c->key, 'visible' => $visible($c), 'width' => $c->width], $available);

            return self::fromInput(['format' => $format, 'mode' => $mode, 'columns' => $columns], $available, false)->toArray();
        };

        return [
            ['id' => 'builtin:full', 'name' => 'Rapport complet', 'config' => $make('professional', fn (ExportColumn $c) => $c->full)],
            ['id' => 'builtin:simple', 'name' => 'Rapport simplifié', 'config' => $make('simple', fn (ExportColumn $c) => $c->simple)],
            ['id' => 'builtin:raw', 'name' => 'Données brutes', 'config' => $make('raw', fn (ExportColumn $c) => $c->full)],
        ];
    }
}
