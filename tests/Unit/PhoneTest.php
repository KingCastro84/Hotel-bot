<?php

namespace Tests\Unit;

use App\Support\Phone;
use PHPUnit\Framework\TestCase;

class PhoneTest extends TestCase
{
    public function test_kenyan_numbers_are_normalised_to_international_digits(): void
    {
        $this->assertSame('254712345678', Phone::normalize('0712345678'));
        $this->assertSame('254712345678', Phone::normalize('0712 345 678'));
        $this->assertSame('254712345678', Phone::normalize('+254 712 345 678'));
        $this->assertSame('254712345678', Phone::normalize('712345678'));
        $this->assertSame('254112345678', Phone::normalize('0112345678'));
        $this->assertSame('254712345678', Phone::normalize('254712345678'));
    }

    public function test_garbage_becomes_an_empty_string(): void
    {
        $this->assertSame('', Phone::normalize('abc'));
        $this->assertSame('', Phone::normalize(''));
    }
}
