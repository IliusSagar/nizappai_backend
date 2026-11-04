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

class SocialPostLinkedInPublishingTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;
    protected Tenant $tenant;
    protected ChannelConnection $linkedinConnection;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['company_name' => 'LinkedIn Publishing Org']);
        $this->user = User::create([
            'first_name' => 'LinkedIn',
            'last_name' => 'Publisher',
            'email' => 'publisher@linkedinflow.io',
            'password' => bcrypt('password123'),
            'tenant_id' => $this->tenant->id,
        ]);

        $this->linkedinConnection = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'linkedin',
            'name' => 'WhatsOmni LinkedIn Page',
            'status' => 'connected',
            'credentials' => [
                'author_type' => 'organization',
                'author_urn' => 'urn:li:organization:12345678',
                'author_name' => 'WhatsOmni',
                'handle' => 'WhatsOmni',
                'access_token' => 'mock_linkedin_token',
            ],
        ]);
    }

    /**
     * Test /social-posts/channels endpoint returns LinkedIn channel with platform = linkedin.
     */
    public function test_social_posts_channels_endpoint_includes_linkedin()
    {
        $response = $this->actingAs($this->user)->getJson('/api/social-posts/channels');
        $response->assertStatus(200);

        $response->assertJsonFragment([
            'id' => $this->linkedinConnection->id,
            'name' => 'WhatsOmni LinkedIn Page',
            'channel_type' => 'linkedin',
            'platform' => 'linkedin',
        ]);
    }

    /**
     * Test creating a social post targeting LinkedIn succeeds for text and media.
     */
    public function test_social_post_store_accepts_linkedin_channel()
    {
        $payload = [
            'title' => 'Exciting Product Update',
            'content' => 'We are thrilled to announce our new omnichannel platform capabilities! #b2b #saas',
            'channel_ids' => [$this->linkedinConnection->id],
            'media_urls' => ['https://whatsomni.io/storage/media/banner.png'],
            'timing_type' => 'draft',
        ];

        $response = $this->actingAs($this->user)->postJson('/api/social-posts', $payload);
        $response->assertStatus(201);
        $response->assertJson([
            'post' => [
                'title' => 'Exciting Product Update',
                'status' => 'draft',
            ],
        ]);

        $this->assertDatabaseHas('social_post_channels', [
            'channel_connection_id' => $this->linkedinConnection->id,
            'platform' => 'linkedin',
        ]);
    }

    /**
     * Test immediate publishing to LinkedIn publishes and generates permalink.
     */
    public function test_immediate_publishing_to_linkedin_account()
    {
        $post = SocialPost::create([
            'tenant_id' => $this->tenant->id,
            'title' => 'Q3 Growth Milestone',
            'content' => 'WhatsOmni has scaled to 10k enterprise users globally! Thank you to our partners. #milestone',
            'media_urls' => ['https://whatsomni.io/storage/media/growth.jpg'],
            'post_type' => 'feed_post',
            'timing_type' => 'immediate',
            'status' => 'publishing',
        ]);

        $postChannel = SocialPostChannel::create([
            'social_post_id' => $post->id,
            'channel_connection_id' => $this->linkedinConnection->id,
            'platform' => 'linkedin',
            'status' => 'pending',
            'attempts' => 0,
        ]);

        $service = app(SocialPostPublishingService::class);
        $service->publishPost($post);

        $postChannel->refresh();
        $this->assertEquals('published', $postChannel->status);
        $this->assertNotNull($postChannel->external_post_id);
        $this->assertStringContainsString('linkedin.com/feed/update/', $postChannel->permalink);

        $post->refresh();
        $this->assertEquals('published', $post->status);
    }

    /**
     * Test campaigns endpoint rejects LinkedIn channel connection ID.
     */
    public function test_campaign_creation_rejects_linkedin_connection()
    {
        $payload = [
            'name' => 'Forbidden LinkedIn Campaign',
            'channel_connection_id' => $this->linkedinConnection->id,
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
