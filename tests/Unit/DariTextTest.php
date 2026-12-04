<?php

namespace Tests\Unit;

use App\Support\DariText;
use PHPUnit\Framework\TestCase;

class DariTextTest extends TestCase
{
    public function test_letters_take_their_joined_shapes_in_visual_order(): void
    {
        // س initial, لا as one final ligature, م isolated after the non-joining alef; drawn right to left.
        $this->assertSame("\u{FEE1}\u{FEFC}\u{FEB3}", DariText::visual('سلام'));
    }

    public function test_dari_letters_and_the_zero_width_non_joiner_are_handled(): void
    {
        // گ initial, ز final; and ه stays unjoined before the non-joiner, which itself is not drawn.
        $this->assertSame("\u{FEB5}\u{FEAD}\u{FE8D}\u{FEB0}\u{FB94}", DariText::visual('گزارش'));
        $this->assertSame("\u{FEAA}\u{FEE7}\u{FE8D}\u{FEE9}\u{FEAA}\u{FEE7}\u{FE8E}\u{FEE3}\u{FEAF}\u{FE8E}\u{FE91}", DariText::visual('بازمانده‌اند'));
    }

    public function test_latin_words_and_numbers_keep_reading_left_to_right(): void
    {
        $this->assertSame("۲۰۲۶ \u{FEAD}\u{FEA9} UN Women \u{FEB5}\u{FEAD}\u{FE8D}\u{FEB0}\u{FB94}", DariText::visual('گزارش UN Women در ۲۰۲۶'));
    }

    public function test_brackets_are_mirrored(): void
    {
        $this->assertSame("(\u{FEDE}\u{FE91}\u{FE8E}\u{FB90})", DariText::visual('(کابل)'));
    }

    public function test_detects_right_to_left_text(): void
    {
        $this->assertTrue(DariText::isRightToLeft('خبر تازه'));
        $this->assertFalse(DariText::isRightToLeft('Breaking news'));
    }
}
