<?php

namespace Tests\Unit;

use App\Support\WhatsAppErrors;
use PHPUnit\Framework\TestCase;

class WhatsAppErrorsTest extends TestCase
{
    public function test_common_meta_errors_are_explained_in_plain_language(): void
    {
        $this->assertStringContainsString('expired or invalid', WhatsAppErrors::explain(190));
        $this->assertStringContainsString('test recipient list', WhatsAppErrors::explain(131030));
        $this->assertStringContainsString('24 hours', WhatsAppErrors::explain(131047));
        $this->assertStringContainsString('country code', WhatsAppErrors::explain(131026));
        $this->assertStringContainsString('WHATSAPP_PHONE_ID', WhatsAppErrors::explain(100));
    }

    public function test_unknown_errors_get_a_safe_fallback(): void
    {
        $this->assertStringContainsString('Meta returned an error', WhatsAppErrors::explain(999999));
        $this->assertStringContainsString('Meta returned an error', WhatsAppErrors::explain(null));
    }
}
