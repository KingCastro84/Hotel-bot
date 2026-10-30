<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WhatsAppDiagnosticsTest extends TestCase
{
    private function configure(array $overrides = []): void
    {
        config(array_merge([
            'services.whatsapp.verify_token'     => 'a-long-random-token',
            'services.whatsapp.access_token'     => 'test-token',
            'services.whatsapp.phone_number_id'  => '123456789',
            'services.whatsapp.app_secret'       => 'secret',
            'services.whatsapp.send_enabled'     => true,
            'services.whatsapp.verify_signature' => true,
            'restaurant.name'                    => 'Test Kitchen',
            'restaurant.staff_numbers'           => ['254711111111'],
        ], $overrides));
    }

    private function metaAccepts(): void
    {
        Http::fake([
            'graph.facebook.com/*/messages' => Http::response(['messages' => [['id' => 'wamid.T1']]], 200),
            'graph.facebook.com/*'          => Http::response([
                'display_phone_number' => '+1 555 000 1111',
                'verified_name'        => 'Test Kitchen',
                'quality_rating'       => 'GREEN',
            ], 200),
        ]);
    }

    private function metaRejects(int $code, string $message): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => $message, 'code' => $code]], 400)]);
    }

    /* ---------------------------- whatsapp:check --------------------------- */

    public function test_a_complete_setup_has_no_blocking_problems(): void
    {
        $this->configure();

        $this->artisan('whatsapp:check')
            ->expectsOutputToContain('Sending: ON')
            ->expectsOutputToContain('Signature check: ON')
            ->expectsOutputToContain('Phone number ID: 123456789')
            ->expectsOutputToContain('No blocking problems found.')
            ->assertExitCode(0);
    }

    public function test_a_missing_verify_token_is_reported(): void
    {
        $this->configure(['services.whatsapp.verify_token' => null]);

        $this->artisan('whatsapp:check')
            ->expectsOutputToContain('WHATSAPP_VERIFY_TOKEN is missing')
            ->assertExitCode(1);
    }

    public function test_the_signature_check_needs_an_app_secret(): void
    {
        $this->configure(['services.whatsapp.app_secret' => null]);

        $this->artisan('whatsapp:check')
            ->expectsOutputToContain('WHATSAPP_APP_SECRET is missing')
            ->assertExitCode(1);
    }

    public function test_switching_sending_off_is_only_a_warning(): void
    {
        $this->configure(['services.whatsapp.send_enabled' => false]);

        $this->artisan('whatsapp:check')
            ->expectsOutputToContain('Sending: OFF')
            ->expectsOutputToContain('Sending is OFF, so the bot will not reply')
            ->assertExitCode(0);
    }

    public function test_the_live_check_confirms_a_working_connection(): void
    {
        $this->configure();
        $this->metaAccepts();

        $this->artisan('whatsapp:check', ['--live' => true])
            ->expectsOutputToContain('Connected to WhatsApp number +1 555 000 1111')
            ->assertExitCode(0);

        Http::assertSent(fn ($request) => $request->method() === 'GET'
            && str_contains($request->url(), '/123456789')
            && $request->hasHeader('Authorization', 'Bearer test-token'));
    }

    public function test_the_live_check_explains_an_expired_token(): void
    {
        $this->configure();
        $this->metaRejects(190, 'Error validating access token: Session has expired');

        $this->artisan('whatsapp:check', ['--live' => true])
            ->expectsOutputToContain('Meta rejected the credentials')
            ->expectsOutputToContain('expired or invalid')
            ->assertExitCode(1);
    }

    /* -------------------------- whatsapp:send-test ------------------------- */

    public function test_send_test_refuses_to_run_while_sending_is_off(): void
    {
        $this->configure(['services.whatsapp.send_enabled' => false]);
        Http::fake();

        $this->artisan('whatsapp:send-test', ['phone' => '0712345678'])
            ->expectsOutputToContain('Sending is switched off')
            ->assertExitCode(1);

        Http::assertNothingSent();
    }

    public function test_send_test_sends_a_text_message(): void
    {
        $this->configure();
        $this->metaAccepts();

        $this->artisan('whatsapp:send-test', ['phone' => '0712345678', 'message' => 'Hello there'])
            ->expectsOutputToContain('Sent. WhatsApp message id: wamid.T1')
            ->assertExitCode(0);

        Http::assertSent(fn ($request) => $request['to'] === '254712345678'
            && $request['type'] === 'text'
            && $request['text']['body'] === 'Hello there');
    }

    public function test_send_test_can_send_the_hello_world_template(): void
    {
        $this->configure();
        $this->metaAccepts();

        $this->artisan('whatsapp:send-test', ['phone' => '+254 712 345 678', '--template' => true])
            ->expectsOutputToContain('Sent. WhatsApp message id: wamid.T1')
            ->assertExitCode(0);

        Http::assertSent(fn ($request) => $request['to'] === '254712345678'
            && $request['type'] === 'template'
            && $request['template']['name'] === 'hello_world'
            && $request['template']['language']['code'] === 'en_US');
    }

    public function test_send_test_explains_a_recipient_that_is_not_on_the_list(): void
    {
        $this->configure();
        $this->metaRejects(131030, '(#131030) Recipient phone number not in allowed list');

        $this->artisan('whatsapp:send-test', ['phone' => '0712345678', '--template' => true])
            ->expectsOutputToContain('Meta did not accept the message: (#131030) Recipient phone number not in allowed list')
            ->expectsOutputToContain('test recipient list')
            ->assertExitCode(1);
    }

    public function test_send_test_rejects_something_that_is_not_a_phone_number(): void
    {
        $this->configure();
        Http::fake();

        $this->artisan('whatsapp:send-test', ['phone' => 'abc'])
            ->expectsOutputToContain('does not look like a phone number')
            ->assertExitCode(1);

        Http::assertNothingSent();
    }
}
