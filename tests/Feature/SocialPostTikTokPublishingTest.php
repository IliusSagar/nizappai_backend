<?php

namespace Tests\Feature;

use App\Models\ChannelConnection;
use App\Models\SocialPost;
use App\Models\SocialPostChannel;
use App\Models\Tenant;
use App\Models\User;
use App\Services\SocialPosts\SocialPostPublishingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SocialPostTikTokPublishingTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;
    protected Tenant $tenant;
    protected ChannelConnection $tiktokConnection;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['company_name' => 'TikTok Publishing Org']);
        $this->user = User::create([
            'first_name' => 'TikTok',
            'last_name' => 'Publisher',
            'email' => 'publisher@tiktokflow.io',
            'password' => bcrypt('password123'),
            'tenant_id' => $this->tenant->id,
        ]);

        $this->tiktokConnection = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'tiktok',
            'name' => 'WhatsOmni Official TikTok',
            'identifier' => 'open_id_whatsomni',
            'status' => 'connected',
            'credentials' => [
                'handle' => '@whatsomni_official',
                'username' => 'whatsomni_official',
                'open_id' => 'open_id_whatsomni',
                'access_token' => 'mock_tiktok_token',
            ],
        ]);
    }

    /**
     * Test /social-posts/channels returns TikTok channel with platform = tiktok.
     */
    public function test_social_posts_channels_endpoint_includes_tiktok()
    {
        $response = $this->actingAs($this->user)->getJson('/api/social-posts/channels');
        $response->assertStatus(200);

        $response->assertJsonFragment([
            'id' => $this->tiktokConnection->id,
            'name' => 'WhatsOmni Official TikTok',
            'channel_type' => 'tiktok',
            'platform' => 'tiktok',
            'handle' => '@whatsomni_official',
        ]);
    }

    /**
     * Test creating a social post targeting TikTok without a video file is rejected.
     */
    public function test_social_post_store_rejects_tiktok_without_video()
    {
        $payload = [
            'title' => 'Text Only Post',
            'content' => 'This should fail for TikTok because it has no video.',
            'channel_ids' => [$this->tiktokConnection->id],
            'media_urls' => ['https://whatsomni.io/sample.jpg'], // Image only, no video
            'timing_type' => 'draft',
        ];

        $response = $this->actingAs($this->user)->postJson('/api/social-posts', $payload);
        $response->assertStatus(422);
        $response->assertJson([
            'error_code' => 'TIKTOK_VIDEO_REQUIRED',
        ]);
    }

    /**
     * Test immediate publishing of a video post to TikTok creates a published record and permalink.
     */
    public function test_immediate_publishing_video_to_tiktok_account()
    {
        $post = SocialPost::create([
            'tenant_id' => $this->tenant->id,
            'title' => 'Viral TikTok Launch Video',
            'content' => 'Check out our new omnichannel release! #viral #tech',
            'media_urls' => ['https://whatsomni.io/storage/media/demo_reel.mp4'],
            'post_type' => 'reel',
            'timing_type' => 'immediate',
            'status' => 'publishing',
        ]);

        $postChannel = SocialPostChannel::create([
            'social_post_id' => $post->id,
            'channel_connection_id' => $this->tiktokConnection->id,
            'platform' => 'tiktok',
            'status' => 'pending',
            'attempts' => 0,
        ]);

        $service = app(SocialPostPublishingService::class);
        $service->publishPost($post);

        $postChannel->refresh();
        $this->assertEquals('published', $postChannel->status);
        $this->assertNotNull($postChannel->external_post_id);
        $this->assertStringContainsString('tiktok.com/@whatsomni_official/video/', $postChannel->permalink);

        $post->refresh();
        $this->assertEquals('published', $post->status);
    }

    /**
     * Test campaigns endpoint rejects TikTok channel connection ID.
     */
    public function test_campaign_creation_rejects_tiktok_connection()
    {
        $payload = [
            'name' => 'Forbidden TikTok Campaign',
            'channel_connection_id' => $this->tiktokConnection->id,
            'audience_filter' => ['type' => 'all'],
            'source_type' => 'compose',
            'custom_message' => 'This should be blocked.',
            'schedule_type' => 'immediate',
        ];

        $response = $this->actingAs($this->user)->postJson('/api/campaigns', $payload);
        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['channel_connection_id']);
    }
}
