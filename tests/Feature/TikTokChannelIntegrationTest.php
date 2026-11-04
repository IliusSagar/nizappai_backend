<?php

namespace Tests\Feature;

use App\Models\ChannelConnection;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Channels\Drivers\TikTokDriver;
use App\Services\Channels\ChannelManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TikTokChannelIntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;
    protected Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['company_name' => 'TikTok Test Org']);
        $this->user = User::create([
            'first_name' => 'TikTok',
            'last_name' => 'Tester',
            'email' => 'tester@tiktokflow.io',
            'password' => bcrypt('password123'),
            'tenant_id' => $this->tenant->id,
        ]);
    }

    /**
     * Test querying status without authentication.
     */
    public function test_tiktok_status_requires_auth()
    {
        $response = $this->getJson('/api/integrations/tiktok/status');
        $response->assertStatus(401);
    }

    /**
     * Test status endpoint returns correct connection details.
     */
    public function test_tiktok_status_returns_details()
    {
        // 1. Initially disconnected
        $response = $this->actingAs($this->user)->getJson('/api/integrations/tiktok/status');
        $response->assertStatus(200);
        $response->assertJson(['connected' => false]);

        // 2. Connected
        ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'tiktok',
            'name' => 'Brand TikTok Creator',
            'identifier' => 'open_id_12345',
            'status' => 'connected',
            'credentials' => [
                'handle' => '@brand_creator',
                'username' => 'brand_creator',
                'open_id' => 'open_id_12345',
                'access_token' => 'mock_tiktok_token',
            ],
        ]);

        $response = $this->actingAs($this->user)->getJson('/api/integrations/tiktok/status');
        $response->assertStatus(200);
        $response->assertJson([
            'connected' => true,
            'name' => 'Brand TikTok Creator',
            'handle' => '@brand_creator',
            'open_id' => 'open_id_12345',
        ]);
    }

    /**
     * Test manual connect creates a new TikTok channel connection.
     */
    public function test_tiktok_connect_manually()
    {
        $payload = [
            'name' => 'Official Brand Account',
            'handle' => '@official_brand',
            'open_id' => 'open_id_999888',
            'access_token' => 'mock_tiktok_token_secret',
        ];

        $response = $this->actingAs($this->user)->postJson('/api/integrations/tiktok/connect', $payload);
        $response->assertStatus(200);
        $response->assertJson([
            'message' => 'TikTok account connected successfully.',
            'connection' => [
                'name' => 'Official Brand Account',
                'handle' => '@official_brand',
                'open_id' => 'open_id_999888',
                'status' => 'connected',
            ],
        ]);

        $this->assertDatabaseHas('channel_connections', [
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'tiktok',
            'name' => 'Official Brand Account',
        ]);
    }

    /**
     * Test plan limits block TikTok when channel is disabled or capped in plan.
     */
    public function test_tiktok_plan_limits_enforced()
    {
        $plan = Plan::create([
            'name' => 'Starter Plan',
            'slug' => 'starter',
            'max_channels' => 5,
            'allowed_channels' => [
                'whatsapp' => true,
                'tiktok' => false, // explicitly disabled
            ],
        ]);

        $this->tenant->update(['plan_id' => $plan->id]);

        $payload = [
            'name' => 'Gated TikTok Account',
            'handle' => '@gated_account',
            'open_id' => 'open_id_restricted',
            'access_token' => 'mock_token',
        ];

        $response = $this->actingAs($this->user)->postJson('/api/integrations/tiktok/connect', $payload);
        $response->assertStatus(403);
        $response->assertJson([
            'error_code' => 'CHANNEL_NOT_ALLOWED_IN_PLAN',
        ]);
    }

    /**
     * Test TikTok driver sendMessage with mock token.
     */
    public function test_tiktok_driver_send_message_with_mock_token()
    {
        $driver = new TikTokDriver();
        $credentials = [
            'access_token' => 'mock_tiktok_token',
            'open_id' => 'open_id_sender',
        ];

        $res = $driver->sendMessage($credentials, [
            'external_chat_id' => 'open_id_recipient',
            'body' => 'Hello from WhatsOmni TikTok integration!',
        ]);

        $this->assertEquals('sent', $res['delivery_status']);
        $this->assertNotEmpty($res['external_message_id']);
        $this->assertNull($res['error_message']);
    }

    /**
     * Test TikTok driver normalize inbound payload.
     */
    public function test_tiktok_driver_normalize_inbound()
    {
        $driver = new TikTokDriver();
        $rawPayload = [
            'event' => 'im.message.receive',
            'content' => [
                'from_user_id' => 'user_open_id_abc',
                'message_id' => 'msg_778899',
                'message_type' => 'text',
                'message_content' => [
                    'text' => 'Interested in your product!',
                ],
            ],
        ];

        $normalized = $driver->normalizeInboundPayload($rawPayload);

        $this->assertEquals('user_open_id_abc', $normalized['external_chat_id']);
        $this->assertEquals('msg_778899', $normalized['external_message_id']);
        $this->assertEquals('text', $normalized['message_type']);
        $this->assertEquals('Interested in your product!', $normalized['body']);
    }

    /**
     * Test disconnecting TikTok connection.
     */
    public function test_tiktok_disconnect()
    {
        $conn = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'tiktok',
            'name' => 'To Be Disconnected',
            'identifier' => 'open_id_disconnect',
            'status' => 'connected',
            'credentials' => [
                'access_token' => 'mock_token',
            ],
        ]);

        $response = $this->actingAs($this->user)->deleteJson("/api/integrations/tiktok/disconnect/{$conn->id}");
        $response->assertStatus(200);

        $this->assertDatabaseMissing('channel_connections', [
            'id' => $conn->id,
        ]);
    }
}
