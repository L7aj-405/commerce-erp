<?php

namespace App\Services\Exports;

/**
 * One column a report offers. `full` / `simple`: visible in the « Rapport complet » and « Rapport simplifié » defaults.
 * `line`: detail of the record (e.g. sold articles): printed on continuation rows, so the record's amounts appear once.
 * `width` is in characters; it sets the Excel column width and the relative PDF width.
 */
final class ExportColumn
{
    public const TEXT = 'text';

    public const WRAP = 'wrap';

    public const DATE = 'date';

    public const MONEY = 'money';

    public const INTEGER = 'integer';

    public const QUANTITY = 'quantity';

    public function __construct(
        public readonly string $key,
        public readonly string $label,
        public readonly string $type = self::TEXT,
        public readonly int $width = 16,
        public readonly bool $full = true,
        public readonly bool $simple = false,
        public readonly bool $summable = false,
        public readonly bool $groupable = false,
        public readonly bool $line = false,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'key' => $this->key, 'label' => $this->label, 'type' => $this->type, 'width' => $this->width,
            'full' => $this->full, 'simple' => $this->simple, 'summable' => $this->summable, 'groupable' => $this->groupable,
        ];
    }
}
