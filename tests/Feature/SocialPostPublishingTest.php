<?php

namespace Tests\Feature;

use App\Events\SocialPostStatusUpdatedEvent;
use App\Models\ChannelConnection;
use App\Models\SocialPost;
use App\Models\SocialPostChannel;
use App\Models\Tenant;
use App\Models\User;
use App\Services\SocialPosts\SocialPostPublishingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SocialPostPublishingTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected User $user;
    protected ChannelConnection $instagramChannel;
    protected ChannelConnection $facebookChannel;
    protected ChannelConnection $whatsappChannel;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create([
            'company_name' => 'Acme Global Publishing',
        ]);

        $this->user = User::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Publisher',
            'last_name' => 'Admin',
            'email' => 'publisher@acme.com',
            'password' => bcrypt('password123'),
            'role' => 'admin',
        ]);

        // Instagram Channel Connection
        $this->instagramChannel = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'instagram',
            'name' => 'Acme Global Instagram',
            'status' => 'connected',
            'credentials' => [
                'instagram_business_account_id' => '178414000999999',
                'page_id' => '104829104899999',
                'page_access_token' => 'REAL_OR_MOCK_META_TOKEN_IG',
            ],
        ]);

        // Facebook Channel Connection
        $this->facebookChannel = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'messenger',
            'name' => 'Acme Global Facebook',
            'status' => 'connected',
            'credentials' => [
                'page_id' => '104829104899999',
                'page_access_token' => 'REAL_OR_MOCK_META_TOKEN_FB',
            ],
        ]);

        // WhatsApp Channel (Non-meta social post channel)
        $this->whatsappChannel = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'whatsapp_cloud',
            'name' => 'Acme Support',
            'status' => 'connected',
            'credentials' => [
                'phone_number_id' => '9998887771',
            ],
        ]);
    }

    /**
     * 1. Test tenant can compose and save draft social post.
     */
    public function test_tenant_can_compose_and_save_draft_social_post(): void
    {
        $response = $this->actingAs($this->user)->postJson('/api/social-posts', [
            'title' => 'Draft Winter Collection',
            'content' => 'Cozy winter essentials coming soon! Stay tuned.',
            'channel_ids' => [$this->facebookChannel->id, $this->instagramChannel->id],
            'timing_type' => 'draft',
            'media_urls' => ['https://example.com/winter.jpg'],
        ]);

        $response->assertStatus(201);
        $this->assertDatabaseHas('social_posts', [
            'tenant_id' => $this->tenant->id,
            'title' => 'Draft Winter Collection',
            'status' => 'draft',
            'timing_type' => 'draft',
        ]);

        $this->assertDatabaseCount('social_post_channels', 2);
    }

    /**
     * 2. Test composer rejects non-meta channels (e.g. WhatsApp, Email, etc.)
     */
    public function test_composer_rejects_non_meta_channels(): void
    {
        $response = $this->actingAs($this->user)->postJson('/api/social-posts', [
            'title' => 'Illegal Channel Post',
            'content' => 'This should fail validation',
            'channel_ids' => [$this->whatsappChannel->id],
            'timing_type' => 'draft',
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['channel_ids.0']);
    }

    /**
     * 3. Test immediate publishing to Facebook Page with mocked Meta Graph API.
     */
    public function test_immediate_publishing_to_facebook_page(): void
    {
        Event::fake([SocialPostStatusUpdatedEvent::class]);

        $mockPostId = '104829104899999_777666555';

        Http::fake([
            'https://graph.facebook.com/v21.0/104829104899999/photos' => Http::response([
                'id' => $mockPostId,
                'post_id' => $mockPostId,
            ], 200),
        ]);

        $response = $this->actingAs($this->user)->postJson('/api/social-posts', [
            'title' => 'Flash Sale Live Now',
            'content' => 'Get 40% off today only! #sale #fashion',
            'channel_ids' => [$this->facebookChannel->id],
            'timing_type' => 'immediate',
            'media_urls' => ['https://storage.whatsomni.com/posts/sale.jpg'],
        ]);

        $response->assertStatus(201);

        $post = SocialPost::where('title', 'Flash Sale Live Now')->first();
        $this->assertNotNull($post);
        $this->assertEquals('published', $post->status);
        $this->assertNotNull($post->published_at);

        $postChannel = SocialPostChannel::where('social_post_id', $post->id)->first();
        $this->assertEquals('published', $postChannel->status);
        $this->assertEquals($mockPostId, $postChannel->external_post_id);
        $this->assertEquals("https://www.facebook.com/104829104899999/posts/{$mockPostId}", $postChannel->permalink);

        Event::assertDispatched(SocialPostStatusUpdatedEvent::class);
    }

    /**
     * 4. Test containerized publishing to Instagram account (2-step container workflow).
     */
    public function test_containerized_publishing_to_instagram_account(): void
    {
        Event::fake([SocialPostStatusUpdatedEvent::class]);

        $mockContainerId = '17999888777111';
        $mockMediaId = '18000999888222';
        $mockPermalink = 'https://www.instagram.com/p/C_abc123xyz/';

        Http::fake([
            // Step 1: Create media container
            'https://graph.facebook.com/v21.0/178414000999999/media' => Http::response([
                'id' => $mockContainerId,
            ], 200),

            // Step 2: Poll status
            "https://graph.facebook.com/v21.0/{$mockContainerId}?fields=status_code" => Http::response([
                'status_code' => 'FINISHED',
                'id' => $mockContainerId,
            ], 200),

            // Step 3: Publish container
            'https://graph.facebook.com/v21.0/178414000999999/media_publish' => Http::response([
                'id' => $mockMediaId,
            ], 200),

            // Step 4: Fetch permalink
            "https://graph.facebook.com/v21.0/{$mockMediaId}?fields=permalink" => Http::response([
                'permalink' => $mockPermalink,
                'id' => $mockMediaId,
            ], 200),
        ]);

        $response = $this->actingAs($this->user)->postJson('/api/social-posts', [
            'title' => 'Instagram Aesthetic Launch',
            'content' => 'Aesthetic summer outfits are finally here ✨ #summer #style',
            'channel_ids' => [$this->instagramChannel->id],
            'timing_type' => 'immediate',
            'media_urls' => ['https://storage.whatsomni.com/posts/summer_outfit.jpg'],
        ]);

        $response->assertStatus(201);

        $post = SocialPost::where('title', 'Instagram Aesthetic Launch')->first();
        $this->assertNotNull($post);
        $this->assertEquals('published', $post->status);

        $postChannel = SocialPostChannel::where('social_post_id', $post->id)->first();
        $this->assertEquals('published', $postChannel->status);
        $this->assertEquals($mockMediaId, $postChannel->external_post_id);
        $this->assertEquals($mockPermalink, $postChannel->permalink);

        Event::assertDispatched(SocialPostStatusUpdatedEvent::class);
    }

    /**
     * 5. Test scheduled post dispatched by cron command.
     */
    public function test_scheduled_post_dispatched_by_cron_command(): void
    {
        // Create scheduled post due in past
        $post = SocialPost::create([
            'tenant_id' => $this->tenant->id,
            'title' => 'Automated Scheduled Announcement',
            'content' => 'Scheduled post ready to broadcast.',
            'timing_type' => 'scheduled',
            'scheduled_at' => now()->subMinute(),
            'status' => 'scheduled',
            'media_urls' => ['https://storage.whatsomni.com/posts/auto.jpg'],
        ]);

        SocialPostChannel::create([
            'social_post_id' => $post->id,
            'channel_connection_id' => $this->facebookChannel->id,
            'platform' => 'facebook',
            'status' => 'pending',
        ]);

        Http::fake([
            'https://graph.facebook.com/v21.0/104829104899999/photos' => Http::response([
                'id' => '104829104899999_123456789',
            ], 200),
        ]);

        // Run scheduler command
        $this->artisan('social-posts:dispatch-scheduled')
            ->assertExitCode(0);

        // Since QUEUE_CONNECTION is sync in test/dev, post should be published immediately
        $post->refresh();
        $this->assertEquals('published', $post->status);
        $this->assertNotNull($post->published_at);
    }

    /**
     * 6. Test partial failure handling and retry.
     */
    public function test_partial_failure_handling_and_retry(): void
    {
        $post = SocialPost::create([
            'tenant_id' => $this->tenant->id,
            'title' => 'Multi-Channel Campaign Test',
            'content' => 'Testing partial delivery behavior',
            'timing_type' => 'draft',
            'status' => 'draft',
            'media_urls' => ['https://storage.whatsomni.com/posts/multi.jpg'],
        ]);

        $fbPostChannel = SocialPostChannel::create([
            'social_post_id' => $post->id,
            'channel_connection_id' => $this->facebookChannel->id,
            'platform' => 'facebook',
            'status' => 'pending',
        ]);

        $igPostChannel = SocialPostChannel::create([
            'social_post_id' => $post->id,
            'channel_connection_id' => $this->instagramChannel->id,
            'platform' => 'instagram',
            'status' => 'pending',
        ]);

        // Fake FB success, but Instagram initial failure (code 36003) then success on retry
        Http::fake([
            'https://graph.facebook.com/v21.0/104829104899999/photos' => Http::response([
                'id' => 'fb_success_123',
            ], 200),

            'https://graph.facebook.com/v21.0/178414000999999/media' => Http::sequence()
                ->push([
                    'error' => [
                        'message' => 'The image aspect ratio is not supported.',
                        'type' => 'OAuthException',
                        'code' => 36003,
                    ],
                ], 400)
                ->push([
                    'id' => 'container_retried_999',
                ], 200),

            'https://graph.facebook.com/v21.0/container_retried_999*' => Http::response([
                'status_code' => 'FINISHED',
            ], 200),

            'https://graph.facebook.com/v21.0/178414000999999/media_publish' => Http::response([
                'id' => 'media_retried_888',
            ], 200),

            'https://graph.facebook.com/v21.0/media_retried_888*' => Http::response([
                'permalink' => 'https://www.instagram.com/p/retried_permalink/',
            ], 200),
        ]);

        $service = app(SocialPostPublishingService::class);
        $service->publishPost($post);

        $post->refresh();
        $this->assertEquals('partially_published', $post->status);

        $fbPostChannel->refresh();
        $this->assertEquals('published', $fbPostChannel->status);

        $igPostChannel->refresh();
        $this->assertEquals('failed', $igPostChannel->status);
        $this->assertStringContainsString('aspect ratio invalid', strtolower($igPostChannel->error_message));

        // Now test retry endpoint for failed channel
        $retryResponse = $this->actingAs($this->user)->postJson("/api/social-posts/{$post->id}/retry", [
            'channel_ids' => [$this->instagramChannel->id],
        ]);

        $retryResponse->assertStatus(200);

        $post->refresh();
        $this->assertEquals('published', $post->status);

        $igPostChannel->refresh();
        $this->assertEquals('published', $igPostChannel->status);
        $this->assertEquals('media_retried_888', $igPostChannel->external_post_id);
    }

    /**
     * 7. Test AI copy generation respects operational model.
     */
    public function test_ai_copy_generation_respects_operational_model(): void
    {
        $response = $this->actingAs($this->user)->postJson('/api/social-posts/ai/generate', [
            'prompt' => 'Promote organic handmade soaps with gentle fragrance and eco-packaging',
            'tone' => 'casual',
            'target_platform' => 'both',
        ]);

        $response->assertStatus(200);
        $response->assertJsonStructure([
            'success',
            'data' => ['title', 'caption', 'hashtags'],
        ]);

        $data = $response->json('data');
        $this->assertNotEmpty($data['title']);
        $this->assertNotEmpty($data['caption']);
    }

    /**
     * 8. Test immediate publishing of Instagram Reel container with video media.
     */
    public function test_immediate_publishing_reel_video_to_instagram_account(): void
    {
        Event::fake([SocialPostStatusUpdatedEvent::class]);

        $mockContainerId = '17999888777112';
        $mockMediaId = '18000999888333';
        $mockPermalink = 'https://www.instagram.com/reel/C_reel123xyz/';
        $videoUrl = 'https://storage.whatsomni.com/posts/summer_reel.mp4';

        Http::fake([
            // Step 1: Create media container for REELS
            'https://graph.facebook.com/v21.0/178414000999999/media' => function (\Illuminate\Http\Client\Request $request) use ($mockContainerId, $videoUrl) {
                $payload = $request->data();
                $this->assertEquals('REELS', $payload['media_type'] ?? null);
                $this->assertEquals($videoUrl, $payload['video_url'] ?? null);
                $this->assertTrue($payload['share_to_feed'] ?? false);
                return Http::response(['id' => $mockContainerId], 200);
            },

            // Step 2: Poll status
            "https://graph.facebook.com/v21.0/{$mockContainerId}?fields=status_code" => Http::response([
                'status_code' => 'FINISHED',
                'id' => $mockContainerId,
            ], 200),

            // Step 3: Publish container
            'https://graph.facebook.com/v21.0/178414000999999/media_publish' => Http::response([
                'id' => $mockMediaId,
            ], 200),

            // Step 4: Fetch permalink
            "https://graph.facebook.com/v21.0/{$mockMediaId}?fields=permalink" => Http::response([
                'permalink' => $mockPermalink,
                'id' => $mockMediaId,
            ], 200),
        ]);

        $response = $this->actingAs($this->user)->postJson('/api/social-posts', [
            'title' => 'Trending Summer Reel',
            'content' => 'Watch this epic behind-the-scenes video 🎥 #reel #trending',
            'channel_ids' => [$this->instagramChannel->id],
            'post_type' => 'reel',
            'timing_type' => 'immediate',
            'media_urls' => [$videoUrl],
        ]);

        $response->assertStatus(201);

        $post = SocialPost::where('title', 'Trending Summer Reel')->first();
        $this->assertNotNull($post);
        $this->assertEquals('published', $post->status);
        $this->assertEquals('reel', $post->post_type);

        $postChannel = SocialPostChannel::where('social_post_id', $post->id)->first();
        $this->assertEquals('published', $postChannel->status);
        $this->assertEquals($mockMediaId, $postChannel->external_post_id);
        $this->assertEquals($mockPermalink, $postChannel->permalink);

        Event::assertDispatched(SocialPostStatusUpdatedEvent::class);
    }

    /**
     * 9. Test immediate publishing of video to Facebook Page via /videos endpoint.
     */
    public function test_immediate_publishing_video_to_facebook_page(): void
    {
        Event::fake([SocialPostStatusUpdatedEvent::class]);

        $mockVideoId = '104829104899999_999888777';
        $videoUrl = 'https://storage.whatsomni.com/posts/launch_trailer.mp4';

        Http::fake([
            'https://graph.facebook.com/v21.0/104829104899999/videos' => function (\Illuminate\Http\Client\Request $request) use ($mockVideoId, $videoUrl) {
                $payload = $request->data();
                $this->assertEquals($videoUrl, $payload['file_url'] ?? null);
                $this->assertEquals('Official Product Trailer 🚀', $payload['description'] ?? null);
                $this->assertEquals('Product Trailer', $payload['title'] ?? null);
                return Http::response(['id' => $mockVideoId], 200);
            },
        ]);

        $response = $this->actingAs($this->user)->postJson('/api/social-posts', [
            'title' => 'Product Trailer',
            'content' => 'Official Product Trailer 🚀',
            'channel_ids' => [$this->facebookChannel->id],
            'timing_type' => 'immediate',
            'media_urls' => [$videoUrl],
        ]);

        $response->assertStatus(201);

        $post = SocialPost::where('title', 'Product Trailer')->first();
        $this->assertNotNull($post);
        $this->assertEquals('published', $post->status);

        $postChannel = SocialPostChannel::where('social_post_id', $post->id)->first();
        $this->assertEquals('published', $postChannel->status);
        $this->assertEquals($mockVideoId, $postChannel->external_post_id);
        $this->assertEquals("https://www.facebook.com/104829104899999/videos/{$mockVideoId}", $postChannel->permalink);

        Event::assertDispatched(SocialPostStatusUpdatedEvent::class);
    }

    /**
     * 10. Test media upload endpoint accepts and tags video file.
     */
    public function test_media_upload_accepts_valid_video_file(): void
    {
        Storage::fake('public');

        $videoFile = UploadedFile::fake()->create('sample_reel.mp4', 5000, 'video/mp4');

        $response = $this->actingAs($this->user)->postJson('/api/social-posts/upload-media', [
            'file' => $videoFile,
        ]);

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'media_type' => 'video',
        ]);

        $url = $response->json('url');
        $this->assertNotEmpty($url);
        $this->assertStringContainsString('.mp4', $url);
    }
}
