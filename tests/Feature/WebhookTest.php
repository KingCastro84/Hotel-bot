<?php

namespace Tests\Feature;

use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Message;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WebhookTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/whatsapp/webhook';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.whatsapp.verify_token'     => 'secret-token',
            'services.whatsapp.verify_signature' => false,
            'services.whatsapp.send_enabled'     => false,
            'restaurant.name'                    => 'Test Kitchen',
        ]);

        $category = MenuCategory::create(['name' => 'Mains', 'sort_order' => 1]);
        MenuItem::create(['menu_category_id' => $category->id, 'name' => 'Beef Burger', 'price' => 500]);
    }

    private function payload(string $body, string $id, string $type = 'text', string $from = '254700111222'): array
    {
        $message = ['from' => $from, 'id' => $id, 'type' => $type];

        if ($type === 'text') {
            $message['text'] = ['body' => $body];
        }

        return ['entry' => [['changes' => [['value' => [
            'contacts' => [['profile' => ['name' => 'Amina']]],
            'messages' => [$message],
        ]]]]]];
    }

    public function test_handshake_echoes_the_challenge(): void
    {
        $response = $this->get(self::URL . '?hub.mode=subscribe&hub.verify_token=secret-token&hub.challenge=12345');

        $response->assertOk();
        $this->assertSame('12345', $response->getContent());
    }

    public function test_handshake_rejects_a_wrong_token(): void
    {
        $this->get(self::URL . '?hub.mode=subscribe&hub.verify_token=wrong&hub.challenge=1')->assertStatus(403);
    }

    public function test_handshake_without_parameters_is_a_bad_request(): void
    {
        $this->get(self::URL)->assertStatus(400);
    }

    public function test_first_message_always_gets_the_main_menu(): void
    {
        $response = $this->postJson(self::URL, $this->payload('1', 'wamid.A1'));

        $response->assertOk()->assertJsonPath('status', 'success');
        $this->assertStringContainsString('Browse the menu', $response->json('bot_reply'));
    }

    public function test_the_conversation_continues_across_messages(): void
    {
        $this->postJson(self::URL, $this->payload('hi', 'wamid.B1'));
        $response = $this->postJson(self::URL, $this->payload('1', 'wamid.B2'));

        $this->assertStringContainsString('Choose a category', $response->json('bot_reply'));
    }

    public function test_the_same_message_is_never_processed_twice(): void
    {
        $this->postJson(self::URL, $this->payload('hi', 'wamid.C1'))->assertJsonPath('status', 'success');
        $this->postJson(self::URL, $this->payload('hi', 'wamid.C1'))->assertJsonPath('status', 'duplicate');

        $this->assertSame(1, Message::where('direction', 'inbound')->count());
    }

    public function test_status_updates_are_ignored(): void
    {
        $payload = ['entry' => [['changes' => [['value' => ['statuses' => [['id' => 'wamid.X', 'status' => 'read']]]]]]]];

        $this->postJson(self::URL, $payload)->assertOk()->assertJsonPath('status', 'ignored');
    }

    public function test_media_messages_get_a_polite_reply(): void
    {
        $this->postJson(self::URL, $this->payload('hi', 'wamid.D1'));
        $response = $this->postJson(self::URL, $this->payload('', 'wamid.D2', 'image'));

        $this->assertStringContainsString('only read text messages', $response->json('bot_reply'));
    }

    public function test_staff_commands_work_for_staff_numbers_only(): void
    {
        config(['restaurant.staff_numbers' => ['254700999888']]);

        $staff = $this->postJson(self::URL, $this->payload('!orders', 'wamid.S1', 'text', '254700999888'));
        $this->assertStringContainsString('No active orders right now.', $staff->json('bot_reply'));

        $this->postJson(self::URL, $this->payload('hi', 'wamid.N0'));
        $other = $this->postJson(self::URL, $this->payload('!orders', 'wamid.N1'));
        $this->assertStringNotContainsString('No active orders', $other->json('bot_reply'));
    }

    public function test_staff_can_still_order_like_a_customer(): void
    {
        config(['restaurant.staff_numbers' => ['254700999888']]);

        $response = $this->postJson(self::URL, $this->payload('hi', 'wamid.S2', 'text', '254700999888'));

        $this->assertStringContainsString('Browse the menu', $response->json('bot_reply'));
    }
}
