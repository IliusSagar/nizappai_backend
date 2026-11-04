<?php

namespace Tests\Feature;

use App\Events\SocialPostStatusUpdatedEvent;
use App\Models\ChannelConnection;
use App\Models\SocialPost;
use App\Models\SocialPostChannel;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SocialPostSchedulingAndOfficialDocsAuditTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected User $user;
    protected ChannelConnection $fbChannel;
    protected ChannelConnection $fbDirectChannel;
    protected ChannelConnection $igChannel;
    protected ChannelConnection $tikTokChannel;
    protected ChannelConnection $linkedInChannel;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create([
            'company_name' => 'Omni Media Global',
        ]);

        $this->user = User::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Sara',
            'last_name' => 'Publisher',
            'email' => 'sara@omniglobal.com',
            'password' => bcrypt('password123'),
            'role' => 'admin',
        ]);

        // Facebook Page via messenger channel_type
        $this->fbChannel = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'messenger',
            'name' => 'Omni Media Facebook',
            'status' => 'connected',
            'credentials' => [
                'page_id' => 'fb_page_1001',
                'page_access_token' => 'EAAG_FB_ACCESS_TOKEN_REAL',
            ],
        ]);

        // Facebook Page via facebook channel_type alias
        $this->fbDirectChannel = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'facebook',
            'name' => 'Omni Direct Facebook',
            'status' => 'connected',
            'credentials' => [
                'page_id' => 'fb_page_1002',
                'page_access_token' => 'EAAG_FB_DIRECT_TOKEN_REAL',
            ],
        ]);

        // Instagram Business Account
        $this->igChannel = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'instagram',
            'name' => 'Omni Media Instagram',
            'status' => 'connected',
            'credentials' => [
                'instagram_business_account_id' => 'ig_biz_2001',
                'page_id' => 'fb_page_1001',
                'page_access_token' => 'EAAG_IG_ACCESS_TOKEN_REAL',
            ],
        ]);

        // TikTok Account
        $this->tikTokChannel = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'tiktok',
            'name' => 'Omni TikTok Official',
            'status' => 'connected',
            'credentials' => [
                'open_id' => 'tt_open_3001',
                'handle' => '@omnimediatok',
                'access_token' => 'tt_act_live_access_token',
            ],
        ]);

        // LinkedIn Account
        $this->linkedInChannel = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'linkedin',
            'name' => 'Omni Media LinkedIn',
            'status' => 'connected',
            'credentials' => [
                'identifier' => '987654321', // Raw organization ID to test normalization
                'access_token' => 'li_at_live_access_token',
            ],
        ]);
    }

    /**
     * 1. Test post creation as per official documentation across all 4 channels.
     */
    public function test_post_creation_with_all_supported_channels_and_official_doc_validation(): void
    {
        // Channel endpoint should return all connected channels including 'facebook' alias
        $chRes = $this->actingAs($this->user)->getJson('/api/social-posts/channels');
        $chRes->assertStatus(200);
        $chData = $chRes->json('channels');
        $this->assertCount(5, $chData);

        $platforms = array_column($chData, 'platform');
        $this->assertContains('facebook', $platforms);
        $this->assertContains('instagram', $platforms);
        $this->assertContains('tiktok', $platforms);
        $this->assertContains('linkedin', $platforms);

        // Validation: TikTok requires a video attachment per official API docs
        $failRes = $this->actingAs($this->user)->postJson('/api/social-posts', [
            'title' => 'Product Teaser',
            'content' => 'Look at this photo teaser!',
            'channel_ids' => [$this->tikTokChannel->id],
            'timing_type' => 'draft',
            'media_urls' => ['https://storage.whatsomni.com/photo.jpg'],
        ]);
        $failRes->assertStatus(422);
        $failRes->assertJsonFragment(['error_code' => 'TIKTOK_VIDEO_REQUIRED']);

        // Success: Creating multi-channel draft post with video
        $storeRes = $this->actingAs($this->user)->postJson('/api/social-posts', [
            'title' => 'Global Brand Launch Video',
            'content' => 'We are officially live worldwide! 🚀 #launch #omni',
            'channel_ids' => [
                $this->fbChannel->id,
                $this->fbDirectChannel->id,
                $this->igChannel->id,
                $this->tikTokChannel->id,
                $this->linkedInChannel->id,
            ],
            'timing_type' => 'draft',
            'post_type' => 'video',
            'media_urls' => ['https://storage.whatsomni.com/videos/brand_launch.mp4'],
        ]);

        $storeRes->assertStatus(201);
        $this->assertDatabaseHas('social_posts', [
            'tenant_id' => $this->tenant->id,
            'title' => 'Global Brand Launch Video',
            'status' => 'draft',
            'timing_type' => 'draft',
        ]);

        $post = SocialPost::where('title', 'Global Brand Launch Video')->first();
        $this->assertCount(5, $post->postChannels);
    }

    /**
     * 2. Test Facebook Page official multi-photo album workflow (unpublished photos + attached_media).
     */
    public function test_facebook_official_multi_photo_album_publishing(): void
    {
        Event::fake([SocialPostStatusUpdatedEvent::class]);

        $photo1Id = 'photo_fbid_111';
        $photo2Id = 'photo_fbid_222';
        $feedPostId = 'fb_page_1001_album_999';

        Http::fake([
            // Unpublished photo 1
            'https://graph.facebook.com/v21.0/fb_page_1001/photos' => function ($request) use ($photo1Id, $photo2Id) {
                $url = $request['url'] ?? '';
                if (str_contains($url, 'pic1')) {
                    $this->assertFalse((bool)$request['published']);
                    return Http::response(['id' => $photo1Id], 200);
                }
                $this->assertFalse((bool)$request['published']);
                return Http::response(['id' => $photo2Id], 200);
            },
            // Feed publication with attached_media
            'https://graph.facebook.com/v21.0/fb_page_1001/feed' => function ($request) use ($photo1Id, $photo2Id, $feedPostId) {
                $attachedMedia = $request['attached_media'] ?? [];
                $this->assertCount(2, $attachedMedia);
                $this->assertEquals($photo1Id, $attachedMedia[0]['media_fbid']);
                $this->assertEquals($photo2Id, $attachedMedia[1]['media_fbid']);
                $this->assertEquals('Look at our multi-photo summer collection!', $request['message']);
                return Http::response(['id' => $feedPostId], 200);
            },
        ]);

        $res = $this->actingAs($this->user)->postJson('/api/social-posts', [
            'title' => 'Summer Lookbook',
            'content' => 'Look at our multi-photo summer collection!',
            'channel_ids' => [$this->fbChannel->id],
            'timing_type' => 'immediate',
            'media_urls' => [
                'https://storage.whatsomni.com/pic1.jpg',
                'https://storage.whatsomni.com/pic2.jpg',
            ],
        ]);

        $res->assertStatus(201);
        $post = SocialPost::where('title', 'Summer Lookbook')->first();
        $this->assertEquals('published', $post->status);

        $spc = SocialPostChannel::where('social_post_id', $post->id)->first();
        $this->assertEquals('published', $spc->status);
        $this->assertEquals($feedPostId, $spc->external_post_id);
        $this->assertEquals("https://www.facebook.com/fb_page_1001/posts/{$feedPostId}", $spc->permalink);
    }

    /**
     * 3. Test Instagram official Carousel workflow (item containers, parent CAROUSEL, media_publish).
     */
    public function test_instagram_official_carousel_publishing_workflow(): void
    {
        Event::fake([SocialPostStatusUpdatedEvent::class]);

        $item1Container = 'ig_c_item_11';
        $item2Container = 'ig_c_item_22';
        $parentCarouselContainer = 'ig_c_parent_carousel_33';
        $finalMediaId = '18999888222111';

        Http::fake([
            // Step 1: Create item containers with is_carousel_item = true
            'https://graph.facebook.com/v21.0/ig_biz_2001/media' => function ($request) use ($item1Container, $item2Container, $parentCarouselContainer) {
                $data = $request->data();
                if (isset($data['media_type']) && $data['media_type'] === 'CAROUSEL') {
                    $this->assertEquals([$item1Container, $item2Container], $data['children']);
                    $this->assertEquals('Slide to see our gallery! 👉 #carousel', $data['caption']);
                    return Http::response(['id' => $parentCarouselContainer], 200);
                }

                $this->assertTrue((bool)$data['is_carousel_item']);
                if (str_contains($data['image_url'] ?? '', 'item1')) {
                    return Http::response(['id' => $item1Container], 200);
                }
                return Http::response(['id' => $item2Container], 200);
            },

            // Step 2: Poll item containers & parent container
            "https://graph.facebook.com/v21.0/{$item1Container}?fields=status_code" => Http::response(['status_code' => 'FINISHED'], 200),
            "https://graph.facebook.com/v21.0/{$item2Container}?fields=status_code" => Http::response(['status_code' => 'FINISHED'], 200),
            "https://graph.facebook.com/v21.0/{$parentCarouselContainer}?fields=status_code" => Http::response(['status_code' => 'FINISHED'], 200),

            // Step 3: Publish parent carousel container
            'https://graph.facebook.com/v21.0/ig_biz_2001/media_publish' => function ($request) use ($parentCarouselContainer, $finalMediaId) {
                $this->assertEquals($parentCarouselContainer, $request['creation_id']);
                return Http::response(['id' => $finalMediaId], 200);
            },

            // Step 4: Resolve permalink
            "https://graph.facebook.com/v21.0/{$finalMediaId}?fields=permalink" => Http::response([
                'permalink' => 'https://www.instagram.com/p/CAROUSEL_TEST_URL/',
            ], 200),
        ]);

        $res = $this->actingAs($this->user)->postJson('/api/social-posts', [
            'title' => 'Instagram Gallery Carousel',
            'content' => 'Slide to see our gallery! 👉 #carousel',
            'channel_ids' => [$this->igChannel->id],
            'timing_type' => 'immediate',
            'media_urls' => [
                'https://storage.whatsomni.com/item1.jpg',
                'https://storage.whatsomni.com/item2.jpg',
            ],
        ]);

        $res->assertStatus(201);
        $post = SocialPost::where('title', 'Instagram Gallery Carousel')->first();
        $this->assertEquals('published', $post->status);

        $spc = SocialPostChannel::where('social_post_id', $post->id)->first();
        $this->assertEquals('published', $spc->status);
        $this->assertEquals($finalMediaId, $spc->external_post_id);
        $this->assertEquals('https://www.instagram.com/p/CAROUSEL_TEST_URL/', $spc->permalink);
    }

    /**
     * 4. Test Instagram official Stories workflow (media_type = STORIES, no caption).
     */
    public function test_instagram_official_story_publishing_workflow(): void
    {
        Event::fake([SocialPostStatusUpdatedEvent::class]);

        $storyContainerId = 'story_c_555';
        $storyMediaId = '18000999111';

        Http::fake([
            // Container creation: must have media_type = STORIES and NO caption
            'https://graph.facebook.com/v21.0/ig_biz_2001/media' => function ($request) use ($storyContainerId) {
                $data = $request->data();
                $this->assertEquals('STORIES', $data['media_type']);
                $this->assertArrayNotHasKey('caption', $data);
                $this->assertEquals('https://storage.whatsomni.com/story.jpg', $data['image_url']);
                return Http::response(['id' => $storyContainerId], 200);
            },
            "https://graph.facebook.com/v21.0/{$storyContainerId}?fields=status_code" => Http::response(['status_code' => 'FINISHED'], 200),
            'https://graph.facebook.com/v21.0/ig_biz_2001/media_publish' => Http::response(['id' => $storyMediaId], 200),
            "https://graph.facebook.com/v21.0/{$storyMediaId}?fields=permalink" => Http::response(['permalink' => 'https://www.instagram.com/stories/omni/'], 200),
        ]);

        $res = $this->actingAs($this->user)->postJson('/api/social-posts', [
            'title' => 'Flash 24h Story',
            'content' => 'Ignored by Stories API',
            'channel_ids' => [$this->igChannel->id],
            'timing_type' => 'immediate',
            'post_type' => 'story',
            'media_urls' => ['https://storage.whatsomni.com/story.jpg'],
        ]);

        $res->assertStatus(201);
        $post = SocialPost::where('title', 'Flash 24h Story')->first();
        $this->assertEquals('published', $post->status);
    }

    /**
     * 5. Test TikTok Content Posting API v2 with publicly_available_post_id resolution.
     */
    public function test_tiktok_official_content_posting_api_workflow_with_public_post_id(): void
    {
        Event::fake([SocialPostStatusUpdatedEvent::class]);

        $publishId = 'v_pub_url_7123456789';
        $actualTikTokPostId = '7234567890123456789';

        Http::fake([
            // Video init
            'https://open.tiktokapis.com/v2/post/publish/video/init/' => function ($request) use ($publishId) {
                $data = $request->data();
                $this->assertEquals('PULL_FROM_URL', $data['source_info']['source']);
                $this->assertEquals('https://storage.whatsomni.com/clip.mp4', $data['source_info']['video_url']);
                $this->assertEquals('Trending dance challenge 🕺 #dance', $data['post_info']['title']);
                return Http::response(['data' => ['publish_id' => $publishId]], 200);
            },
            // Status fetch with publicly_available_post_id
            'https://open.tiktokapis.com/v2/post/publish/status/fetch/' => function ($request) use ($publishId, $actualTikTokPostId) {
                $this->assertEquals($publishId, $request['publish_id']);
                return Http::response([
                    'data' => [
                        'status' => 'SUCCESS',
                        'publicly_available_post_id' => [$actualTikTokPostId],
                    ],
                ], 200);
            },
        ]);

        $res = $this->actingAs($this->user)->postJson('/api/social-posts', [
            'title' => 'Trending Dance',
            'content' => 'Trending dance challenge 🕺 #dance',
            'channel_ids' => [$this->tikTokChannel->id],
            'timing_type' => 'immediate',
            'post_type' => 'video',
            'media_urls' => ['https://storage.whatsomni.com/clip.mp4'],
        ]);

        $res->assertStatus(201);
        $post = SocialPost::where('title', 'Trending Dance')->first();
        $this->assertEquals('published', $post->status);

        $spc = SocialPostChannel::where('social_post_id', $post->id)->first();
        $this->assertEquals('published', $spc->status);
        $this->assertEquals($actualTikTokPostId, $spc->external_post_id);
        $this->assertEquals("https://www.tiktok.com/@omnimediatok/video/{$actualTikTokPostId}", $spc->permalink);
    }

    /**
     * 6. Test LinkedIn REST Posts API v202401 with URN normalization and 201 Created header.
     */
    public function test_linkedin_official_rest_posts_api_with_author_urn_normalization(): void
    {
        Event::fake([SocialPostStatusUpdatedEvent::class]);

        $expectedUrn = 'urn:li:organization:987654321';
        $createdShareUrn = 'urn:li:share:7123984719283719';

        Http::fake([
            'https://api.linkedin.com/rest/posts' => function ($request) use ($expectedUrn, $createdShareUrn) {
                $this->assertEquals('2.0.0', $request->header('X-Restli-Protocol-Version')[0]);
                $this->assertEquals('202401', $request->header('Linkedin-Version')[0]);

                $body = $request->data();
                $this->assertEquals($expectedUrn, $body['author']);
                $this->assertEquals('PUBLIC', $body['visibility']);
                $this->assertEquals('PUBLISHED', $body['lifecycleState']);
                $this->assertEquals('Big announcement from Omni Media leadership!', $body['commentary']);

                return Http::response([], 201, [
                    'x-restli-id' => $createdShareUrn,
                ]);
            },
        ]);

        $res = $this->actingAs($this->user)->postJson('/api/social-posts', [
            'title' => 'Leadership Announcement',
            'content' => 'Big announcement from Omni Media leadership!',
            'channel_ids' => [$this->linkedInChannel->id],
            'timing_type' => 'immediate',
        ]);

        $res->assertStatus(201);
        $post = SocialPost::where('title', 'Leadership Announcement')->first();
        $this->assertEquals('published', $post->status);

        $spc = SocialPostChannel::where('social_post_id', $post->id)->first();
        $this->assertEquals('published', $spc->status);
        $this->assertEquals($createdShareUrn, $spc->external_post_id);
        $this->assertEquals("https://www.linkedin.com/feed/update/{$createdShareUrn}", $spc->permalink);
    }

    /**
     * 7. Test scheduling a post with ISO8601 UTC timestamp and future verification.
     */
    public function test_scheduled_post_creation_iso_timezone_and_database_persistence(): void
    {
        // Future scheduled time: 2 hours from now
        $futureIso = now()->addHours(2)->toIso8601String();

        $res = $this->actingAs($this->user)->postJson('/api/social-posts', [
            'title' => 'Scheduled Morning Update',
            'content' => 'Good morning everyone! Starting the week strong.',
            'channel_ids' => [$this->fbChannel->id, $this->linkedInChannel->id],
            'timing_type' => 'scheduled',
            'scheduled_at' => $futureIso,
        ]);

        $res->assertStatus(201);
        $post = SocialPost::where('title', 'Scheduled Morning Update')->first();
        $this->assertNotNull($post);
        $this->assertEquals('scheduled', $post->status);
        $this->assertEquals('scheduled', $post->timing_type);
        $this->assertNotNull($post->scheduled_at);

        foreach ($post->postChannels as $spc) {
            $this->assertEquals('pending', $spc->status);
        }

        // Running scheduler command now should NOT dispatch the post because it's not due yet
        $this->artisan('social-posts:dispatch-scheduled')
            ->assertSuccessful();

        $post->refresh();
        $this->assertEquals('scheduled', $post->status);
    }

    /**
     * 8. Test cron scheduler dispatches post at exactly the scheduled time.
     */
    public function test_scheduled_post_cron_dispatch_at_scheduled_time(): void
    {
        Event::fake([SocialPostStatusUpdatedEvent::class]);

        $scheduledTime = now()->addHours(1);

        $post = SocialPost::create([
            'tenant_id' => $this->tenant->id,
            'title' => 'Due Scheduled Post',
            'content' => 'This post is due right now!',
            'timing_type' => 'scheduled',
            'scheduled_at' => $scheduledTime,
            'status' => 'scheduled',
            'media_urls' => [],
        ]);

        SocialPostChannel::create([
            'social_post_id' => $post->id,
            'channel_connection_id' => $this->fbChannel->id,
            'platform' => 'facebook',
            'status' => 'pending',
        ]);

        Http::fake([
            'https://graph.facebook.com/v21.0/fb_page_1001/feed' => Http::response(['id' => 'fb_scheduled_1001_post'], 200),
        ]);

        // Fast-forward time to 1 hour and 1 minute later
        Carbon::setTestNow($scheduledTime->copy()->addMinute());

        // Run the scheduled artisan cron command
        $this->artisan('social-posts:dispatch-scheduled')
            ->expectsOutput("Dispatched scheduled social post ID {$post->id} ('Due Scheduled Post').")
            ->assertSuccessful();

        $post->refresh();
        $this->assertEquals('published', $post->status);
        $this->assertNotNull($post->published_at);

        $spc = SocialPostChannel::where('social_post_id', $post->id)->first();
        $this->assertEquals('published', $spc->status);
        $this->assertEquals('fb_scheduled_1001_post', $spc->external_post_id);

        Event::assertDispatched(SocialPostStatusUpdatedEvent::class);

        // Reset test time
        Carbon::setTestNow();
    }

    /**
     * 9. Test partial failure handling and selective retry of failed channels.
     */
    public function test_partial_failure_and_selective_retry_of_failed_channels(): void
    {
        Event::fake([SocialPostStatusUpdatedEvent::class]);

        $post = SocialPost::create([
            'tenant_id' => $this->tenant->id,
            'title' => 'Partial Launch Post',
            'content' => 'Launching on multi-channels!',
            'timing_type' => 'immediate',
            'status' => 'publishing',
            'media_urls' => [],
        ]);

        // Channel 1: Facebook (already succeeded)
        $spc1 = SocialPostChannel::create([
            'social_post_id' => $post->id,
            'channel_connection_id' => $this->fbChannel->id,
            'platform' => 'facebook',
            'status' => 'published',
            'external_post_id' => 'fb_already_done_123',
            'permalink' => 'https://facebook.com/posts/123',
        ]);

        // Channel 2: LinkedIn (failed due to network/rate-limit)
        $spc2 = SocialPostChannel::create([
            'social_post_id' => $post->id,
            'channel_connection_id' => $this->linkedInChannel->id,
            'platform' => 'linkedin',
            'status' => 'failed',
            'error_message' => 'Rate limit exceeded on LinkedIn API',
        ]);

        $post->update(['status' => 'partially_published']);

        // Mock LinkedIn now succeeding on retry
        Http::fake([
            'https://api.linkedin.com/rest/posts' => Http::response([], 201, [
                'x-restli-id' => 'urn:li:share:retry_success_999',
            ]),
        ]);

        // Trigger retry for failed channel
        $retryRes = $this->actingAs($this->user)->postJson("/api/social-posts/{$post->id}/retry", [
            'channel_ids' => [$this->linkedInChannel->id],
        ]);

        $retryRes->assertStatus(200);

        $post->refresh();
        $this->assertEquals('published', $post->status);

        $spc2->refresh();
        $this->assertEquals('published', $spc2->status);
        $this->assertEquals('urn:li:share:retry_success_999', $spc2->external_post_id);
    }
}
