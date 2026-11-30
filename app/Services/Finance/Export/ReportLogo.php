<?php

namespace App\Services\Finance\Export;

/** A verified report logo, normalised to PNG (transparency kept) with its real pixel size. */
final class ReportLogo
{
    public function __construct(
        public readonly string $png,
        public readonly int $width,
        public readonly int $height,
    ) {}

    /**
     * The largest size that fits the box without distortion and without enlarging beyond it.
     *
     * @return array{float, float} width and height, in the unit of the box
     */
    public function fit(int $maxWidth, int $maxHeight): array
    {
        // Image geometry, not money: the same ratio is applied to both sides.
        if ($this->width * $maxHeight >= $this->height * $maxWidth) {
            return [$maxWidth, $maxWidth * $this->height / $this->width];
        }

        return [$maxHeight * $this->width / $this->height, $maxHeight];
    }
}
