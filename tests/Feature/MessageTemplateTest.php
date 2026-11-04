<?php

namespace Tests\Feature;

use App\Contracts\ChannelProviderInterface;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Role;
use App\Models\ChannelConnection;
use App\Models\MessageTemplate;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Services\Channels\ChannelManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class MessageTemplateTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected User $user;
    protected ChannelConnection $waCloudChannel;
    protected ChannelConnection $waBaileysChannel;
    protected ChannelConnection $emailChannel;
    protected $mockDriver;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([
            \App\Events\MessageReceived::class,
            \App\Events\MessageStatusUpdated::class,
        ]);

        $this->tenant = Tenant::create([
            'company_name' => 'Template Corp',
            'status' => 'active',
        ]);

        $role = Role::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'owner',
            'display_name' => 'Owner',
            'permissions' => ['*'],
        ]);

        $this->user = User::create([
            'tenant_id' => $this->tenant->id,
            'role_id' => $role->id,
            'first_name' => 'Alice',
            'last_name' => 'Smith',
            'email' => 'alice@template.test',
            'password' => bcrypt('password123'),
            'status' => 'active',
        ]);

        $this->waCloudChannel = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'whatsapp_cloud',
            'name' => 'Official WhatsApp',
            'status' => 'connected',
            'credentials' => [
                'whatsapp_business_account_id' => 'mock_waba_123',
                'system_user_access_token' => 'mock_token_abc',
                'phone_number_id' => '1000999888',
            ],
        ]);

        $this->waBaileysChannel = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'whatsapp_baileys',
            'name' => 'Baileys WhatsApp',
            'status' => 'connected',
            'credentials' => [
                'status' => 'mock',
            ],
        ]);

        $this->emailChannel = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'email',
            'name' => 'Corporate Email',
            'status' => 'connected',
            'credentials' => [
                'provider' => 'sandbox',
            ],
        ]);

        $this->mockDriver = new class implements ChannelProviderInterface {
            public function sendMessage(array $credentials, array $messageData): array
            {
                return [
                    'external_message_id' => 'msg_mock_' . uniqid(),
                    'delivery_status' => 'sent',
                    'error_message' => null,
                ];
            }
            public function normalizeInboundPayload(array $payload): array { return []; }
            public function normalizeStatusPayload(array $payload): array { return []; }
            public function verifyWebhookSignature(array $headers, string $payload, array $credentials): bool { return true; }
        };

        app(ChannelManager::class)->registerDriver('whatsapp_cloud', $this->mockDriver);
        app(ChannelManager::class)->registerDriver('whatsapp_baileys', $this->mockDriver);
        app(ChannelManager::class)->registerDriver('email', $this->mockDriver);
    }

    public function test_can_create_and_list_message_templates(): void
    {
        $response = $this->actingAs($this->user, 'sanctum')->postJson('/api/templates', [
            'name' => 'order_status_update',
            'type' => 'whatsapp',
            'category' => 'utility',
            'language' => 'en_US',
            'channel_connection_id' => $this->waCloudChannel->id,
            'content' => [
                'body' => ['text' => 'Hello {{1}}, your order {{2}} has been confirmed.']
            ]
        ]);

        $response->assertStatus(201);
        $this->assertDatabaseHas('message_templates', [
            'tenant_id' => $this->tenant->id,
            'name' => 'order_status_update',
            'type' => 'whatsapp',
            'status' => 'draft',
        ]);

        $listResponse = $this->actingAs($this->user, 'sanctum')->getJson('/api/templates');
        $listResponse->assertStatus(200);
        $this->assertCount(1, $listResponse->json());
    }

    public function test_sanitizes_meta_slug_and_normalizes_language_and_category(): void
    {
        $template = new MessageTemplate([
            'name' => '   __Weekend---Flash Sale 2026!__   ',
            'language' => 'hi',
            'category' => 'marketing',
        ]);

        $this->assertEquals('weekend_flash_sale_2026', $template->getCleanMetaName());
        $this->assertEquals('hi_IN', $template->getNormalizedMetaLanguage());
        $this->assertEquals('MARKETING', $template->getNormalizedMetaCategory());
    }

    public function test_builds_meta_components_with_strict_example_parameters(): void
    {
        $template = MessageTemplate::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'shipping_notice',
            'type' => 'whatsapp',
            'category' => 'utility',
            'language' => 'en_US',
            'status' => 'draft',
            'content' => [
                'header' => [
                    'format' => 'TEXT',
                    'text' => 'Tracking: {{1}}',
                    'example' => 'TRK-9901'
                ],
                'body' => [
                    'text' => 'Hi {{1}}, package #{{2}} is on the way.'
                ],
                'footer' => [
                    'text' => 'Delivery Team'
                ],
                'buttons' => [
                    ['type' => 'url', 'text' => 'Track', 'url' => 'https://whatsomni.io/track/{{1}}'],
                    ['type' => 'quick_reply', 'text' => 'Thanks']
                ]
            ]
        ]);

        $components = $template->buildMetaComponents([1 => 'Alice', 2 => 'PKG-123']);

        $this->assertCount(4, $components);
        $header = collect($components)->firstWhere('type', 'HEADER');
        $this->assertEquals(['header_text' => ['TRK-9901']], $header['example']);

        $body = collect($components)->firstWhere('type', 'BODY');
        $this->assertEquals([['Alice', 'PKG-123']], $body['example']['body_text']);

        $footer = collect($components)->firstWhere('type', 'FOOTER');
        $this->assertEquals('Delivery Team', $footer['text']);

        $buttons = collect($components)->firstWhere('type', 'BUTTONS');
        $this->assertCount(2, $buttons['buttons']);
        $this->assertEquals(['https://whatsomni.io/sample'], $buttons['buttons'][0]['example']);
    }

    public function test_submits_whatsapp_template_to_meta_with_sandbox_bypass(): void
    {
        $template = MessageTemplate::create([
            'tenant_id' => $this->tenant->id,
            'channel_connection_id' => $this->waCloudChannel->id,
            'name' => 'appointment_booking',
            'type' => 'whatsapp',
            'category' => 'utility',
            'language' => 'en_US',
            'status' => 'draft',
            'content' => [
                'body' => ['text' => 'Hello {{1}}, appointment booked for {{2}}.']
            ]
        ]);

        $response = $this->actingAs($this->user, 'sanctum')->postJson("/api/templates/{$template->id}/submit-whatsapp");
        $response->assertStatus(200);

        $template->refresh();
        $this->assertEquals('approved', $template->status);
        $this->assertNotNull($template->meta_template_id);
    }

    public function test_can_sync_templates_from_meta(): void
    {
        $response = $this->actingAs($this->user, 'sanctum')->postJson('/api/templates/sync-from-meta');
        $response->assertStatus(200);
        $this->assertGreaterThanOrEqual(3, $response->json('synced_count'));

        $this->assertDatabaseHas('message_templates', [
            'tenant_id' => $this->tenant->id,
            'name' => 'order_confirmation',
            'status' => 'approved',
        ]);
    }

    public function test_compiles_whatsapp_text_with_interpolated_contact_variables(): void
    {
        $contact = Contact::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Thomas',
            'last_name' => 'Jefferson',
            'phone' => '+15559998877',
            'email' => 'thomas@example.com',
            'company_name' => 'Monticello Estate',
        ]);

        $template = MessageTemplate::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'vip_greeting',
            'type' => 'whatsapp',
            'category' => 'marketing',
            'language' => 'en_US',
            'status' => 'approved',
            'content' => [
                'header' => ['format' => 'TEXT', 'text' => 'VIP Invitation'],
                'body' => ['text' => 'Greetings {{1}}! Welcome to {{ company }}. Your email is {{ contact.email }}.'],
                'footer' => ['text' => 'Executive Office'],
                'buttons' => [
                    ['type' => 'url', 'text' => 'RSVP Now', 'url' => 'https://whatsomni.io/rsvp'],
                ]
            ]
        ]);

        $compiled = $template->compileWhatsAppText($contact, $this->user);

        $this->assertStringContainsString('*VIP Invitation*', $compiled);
        $this->assertStringContainsString('Greetings Thomas!', $compiled);
        $this->assertStringContainsString('Welcome to Monticello Estate', $compiled);
        $this->assertStringContainsString('thomas@example.com', $compiled);
        $this->assertStringContainsString('🔗 [RSVP Now]: https://whatsomni.io/rsvp', $compiled);
    }

    public function test_compiles_email_html_blocks_and_sends_test_email(): void
    {
        $template = MessageTemplate::create([
            'tenant_id' => $this->tenant->id,
            'channel_connection_id' => $this->emailChannel->id,
            'name' => 'newsletter_product_launch',
            'type' => 'email',
            'category' => 'marketing',
            'language' => 'en',
            'status' => 'ready',
            'content' => [
                'subject' => 'Exciting news from {{ company }}',
                'blocks' => [
                    ['type' => 'header', 'content' => 'Hello {{ contact.first_name }}!'],
                    ['type' => 'paragraph', 'content' => 'Check out our new launch.'],
                    ['type' => 'button', 'content' => 'View Store', 'url' => 'https://whatsomni.io/shop'],
                    ['type' => 'divider', 'content' => ''],
                ]
            ]
        ]);

        $contact = Contact::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'George',
            'email' => 'george@example.com',
            'company_name' => 'Mount Vernon',
        ]);

        $html = $template->compileHtml($contact, $this->user);
        $this->assertStringContainsString('<h2', $html);
        $this->assertStringContainsString('Hello George!', $html);
        $this->assertStringContainsString('https://whatsomni.io/shop', $html);

        $testResponse = $this->actingAs($this->user, 'sanctum')->postJson("/api/templates/{$template->id}/test-send-email", [
            'email' => 'test-recipient@example.com',
        ]);
        $testResponse->assertStatus(200);
        $this->assertEquals('Test email dispatched successfully.', $testResponse->json('message'));
    }

    public function test_can_dispatch_whatsapp_and_email_templates_via_send_api(): void
    {
        $contact = Contact::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'James',
            'phone' => '+15553332211',
            'email' => 'james@example.com',
        ]);

        $waTemplate = MessageTemplate::create([
            'tenant_id' => $this->tenant->id,
            'channel_connection_id' => $this->waCloudChannel->id,
            'name' => 'order_delivery',
            'type' => 'whatsapp',
            'category' => 'utility',
            'language' => 'en_US',
            'status' => 'approved',
            'content' => [
                'body' => ['text' => 'Hello {{1}}, your order is ready!']
            ]
        ]);

        $resWa = $this->actingAs($this->user, 'sanctum')->postJson("/api/templates/{$waTemplate->id}/send", [
            'contact_id' => $contact->id,
            'channel_connection_id' => $this->waCloudChannel->id,
            'variables' => [1 => 'James']
        ]);
        $resWa->assertStatus(200);
        $this->assertDatabaseHas('messages', [
            'direction' => 'outbound',
            'delivery_status' => 'sent',
            'sender_identifier' => 'Template: ' . $waTemplate->name,
        ]);

        $emailTemplate = MessageTemplate::create([
            'tenant_id' => $this->tenant->id,
            'channel_connection_id' => $this->emailChannel->id,
            'name' => 'email_statement',
            'type' => 'email',
            'category' => 'utility',
            'language' => 'en',
            'status' => 'ready',
            'content' => [
                'subject' => 'Your Monthly Statement',
                'blocks' => [
                    ['type' => 'header', 'content' => 'Monthly Account Statement'],
                    ['type' => 'paragraph', 'content' => 'Hi {{ contact.first_name }}, your statement is ready.'],
                ]
            ]
        ]);

        $resEmail = $this->actingAs($this->user, 'sanctum')->postJson("/api/templates/{$emailTemplate->id}/send", [
            'contact_id' => $contact->id,
            'channel_connection_id' => $this->emailChannel->id,
        ]);
        $resEmail->assertStatus(200);
        $this->assertDatabaseHas('messages', [
            'direction' => 'outbound',
            'message_type' => 'email',
            'delivery_status' => 'sent',
        ]);
    }
}
