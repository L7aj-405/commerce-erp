<?php

namespace Tests\Unit\Exports;

use App\Services\Exports\RtlText;
use PHPUnit\Framework\TestCase;

class RtlTextTest extends TestCase
{
    public function test_letters_are_joined_and_put_in_visual_order(): void
    {
        // محمد: dal final, meem medial, hah medial, meem initial — drawn left to right.
        $this->assertSame("\u{FEAA}\u{FEE4}\u{FEA4}\u{FEE3}", RtlText::visual('محمد'));
        // Lam-alef is one ligature; alef and dal do not join forward.
        $this->assertSame("\u{FEFB}", RtlText::visual('لا'));
        $this->assertSame("\u{FEA9}\u{FE8D}", RtlText::visual('اد'));
        // A vowel mark stays on its letter and does not break the joining.
        $this->assertSame("\u{FE90}\u{FE91}\u{064E}", RtlText::visual("ب\u{064E}ب"));
    }

    public function test_latin_text_numbers_and_brackets_keep_their_reading_order(): void
    {
        $arabic = RtlText::visual('شركة');

        $this->assertSame('ABC 2026 '.$arabic, RtlText::visual('شركة ABC 2026'));
        // Amounts carry a no-break space between thousands, as the formatter writes them.
        $this->assertSame("1\u{202F}250,50 ".$arabic, RtlText::visual("شركة 1\u{202F}250,50"));
        $this->assertSame('FAC-2026-0001 '.$arabic, RtlText::visual('شركة FAC-2026-0001'));
        $this->assertSame('('.$arabic.') '.$arabic, RtlText::visual('شركة (شركة)'));
        $this->assertSame('Société '.$arabic.' SARL', RtlText::visual('Société شركة SARL'));
        $this->assertSame('Total 1 250,50', RtlText::visual('Total 1 250,50'));
        $this->assertSame('םולש', RtlText::visual('שלום'));
    }

    public function test_long_text_is_cut_in_reading_order_and_loses_nothing(): void
    {
        $measure = fn (string $line): float => mb_strlen($line);

        $this->assertSame(
            [RtlText::visual('محمد علي'), RtlText::visual('حسن')],
            RtlText::lines('محمد علي حسن', 8, $measure),
        );
        $cut = RtlText::lines(str_repeat('م', 25), 10, $measure);
        $this->assertSame([10, 10, 5], array_map('mb_strlen', $cut));
    }
}
