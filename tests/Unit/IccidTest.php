<?php

namespace Tests\Unit;

use App\Inventory\Iccid;
use PHPUnit\Framework\TestCase;

class IccidTest extends TestCase
{
    public function test_luhn_check_digit(): void
    {
        $this->assertSame(3, Iccid::luhnDigit('7992739871')); // the textbook example
        $this->assertSame(6, Iccid::luhnDigit('890126000000000123'));
    }

    public function test_clean_keeps_digits_and_refuses_non_iccids(): void
    {
        $this->assertSame('8901260000000001236', Iccid::clean(' 8901 2600-0000 0001 236 '));
        $this->assertNull(Iccid::clean('1234567890123456789'));  // must start with 89
        $this->assertNull(Iccid::clean('89012600'));             // too short
        $this->assertNull(Iccid::clean(''));
    }

    public function test_candidates_cover_with_and_without_check_digit(): void
    {
        // Written with its check digit: also try without it (and with one more, harmless).
        $this->assertContains('890126000000000123', Iccid::candidates('8901260000000001236'));
        $this->assertContains('8901260000000001236', Iccid::candidates('8901260000000001236'));

        // Written without: also try with the check digit added.
        $this->assertContains('8901260000000001236', Iccid::candidates('890126000000000123'));

        // Last digit is not a valid check digit: do not drop it.
        $this->assertNotContains('890126000000000123', Iccid::candidates('8901260000000001230'));

        $this->assertSame([], Iccid::candidates('not an iccid'));
    }
}
