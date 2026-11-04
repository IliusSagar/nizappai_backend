<?php

namespace Tests\Feature;

use App\Models\ChannelConnection;
use App\Models\SocialPost;
use App\Models\SocialPostChannel;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SocialPostTest extends TestCase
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
            'company_name' => 'Acme Social Inc',
        ]);

        $this->user = User::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Social',
            'last_name' => 'Manager',
            'email' => 'social@acme.com',
            'password' => bcrypt('password123'),
            'role' => 'admin',
        ]);

        // Instagram connection
        $this->instagramChannel = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'instagram',
            'name' => 'Acme Instagram Store',
            'status' => 'connected',
            'credentials' => [
                'instagram_business_account_id' => '178414000123456',
                'page_id' => '104829104820192',
                'page_access_token' => 'EAAGb3eSZC_MOCK_TOKEN',
            ],
        ]);

        // Facebook connection
        $this->facebookChannel = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'messenger',
            'name' => 'Acme Facebook Page',
            'status' => 'connected',
            'credentials' => [
                'page_id' => '104829104820192',
                'page_access_token' => 'EAAGb3eSZC_MOCK_TOKEN',
            ],
        ]);

        // WhatsApp connection (should NOT appear in social posts channels)
        $this->whatsappChannel = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'whatsapp_cloud',
            'name' => 'Acme Support Line',
            'status' => 'connected',
            'credentials' => [
                'phone_number_id' => '10982109281',
            ],
        ]);
    }

    public function test_get_channels_returns_only_connected_instagram_and_facebook_channels(): void
    {
        $response = $this->actingAs($this->user)->getJson('/api/social-posts/channels');

        $response->assertStatus(200);
        $channels = $response->json('channels');

        $this->assertCount(2, $channels);
        $types = collect($channels)->pluck('channel_type')->all();
        $this->assertContains('instagram', $types);
        $this->assertContains('messenger', $types);
        $this->assertNotContains('whatsapp_cloud', $types);
    }

    public function test_tenant_can_create_draft_social_post(): void
    {
        $response = $this->actingAs($this->user)->postJson('/api/social-posts', [
            'title' => 'New Year Mega Sale',
            'content' => 'Get 50% off on all items! Use code NEWYEAR50 at checkout.',
            'channel_ids' => [$this->instagramChannel->id, $this->facebookChannel->id],
            'timing_type' => 'draft',
            'media_urls' => ['https://example.com/banner.jpg'],
        ]);

        $response->assertStatus(201);
        $this->assertDatabaseHas('social_posts', [
            'tenant_id' => $this->tenant->id,
            'title' => 'New Year Mega Sale',
            'status' => 'draft',
        ]);

        $this->assertDatabaseCount('social_post_channels', 2);
    }

    public function test_tenant_can_schedule_social_post(): void
    {
        $futureDate = now()->addDays(2)->toIso8601String();

        $response = $this->actingAs($this->user)->postJson('/api/social-posts', [
            'title' => 'Upcoming Webinar Announcement',
            'content' => 'Join us live this Thursday to learn omnichannel marketing secrets.',
            'channel_ids' => [$this->instagramChannel->id],
            'timing_type' => 'scheduled',
            'scheduled_at' => $futureDate,
        ]);

        $response->assertStatus(201);
        $this->assertDatabaseHas('social_posts', [
            'tenant_id' => $this->tenant->id,
            'title' => 'Upcoming Webinar Announcement',
            'status' => 'scheduled',
        ]);
    }

    public function test_post_creation_fails_without_channels(): void
    {
        $response = $this->actingAs($this->user)->postJson('/api/social-posts', [
            'title' => 'Missing Channels Post',
            'content' => 'Hello world',
            'channel_ids' => [],
            'timing_type' => 'draft',
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['channel_ids']);
    }

    public function test_post_creation_fails_with_non_meta_channel(): void
    {
        $response = $this->actingAs($this->user)->postJson('/api/social-posts', [
            'title' => 'Invalid Channel Post',
            'content' => 'Hello world',
            'channel_ids' => [$this->whatsappChannel->id],
            'timing_type' => 'draft',
        ]);

        $response->assertStatus(422);
    }

    public function test_index_returns_paginated_posts_and_telemetry_counts(): void
    {
        SocialPost::create([
            'tenant_id' => $this->tenant->id,
            'title' => 'Post 1',
            'content' => 'Content 1',
            'status' => 'draft',
            'timing_type' => 'draft',
        ]);

        SocialPost::create([
            'tenant_id' => $this->tenant->id,
            'title' => 'Post 2',
            'content' => 'Content 2',
            'status' => 'scheduled',
            'timing_type' => 'scheduled',
            'scheduled_at' => now()->addDay(),
        ]);

        $response = $this->actingAs($this->user)->getJson('/api/social-posts');

        $response->assertStatus(200);
        $response->assertJsonStructure([
            'posts' => ['data', 'total'],
            'counts' => ['total', 'published', 'scheduled', 'draft', 'failed'],
        ]);

        $this->assertEquals(2, $response->json('counts.total'));
        $this->assertEquals(1, $response->json('counts.draft'));
        $this->assertEquals(1, $response->json('counts.scheduled'));
    }

    public function test_tenant_can_generate_ai_copy(): void
    {
        $response = $this->actingAs($this->user)->postJson('/api/social-posts/ai/generate', [
            'prompt' => 'Announce our summer sunglasses collection with high engagement',
            'tone' => 'casual',
            'target_platform' => 'instagram',
        ]);

        $response->assertStatus(200);
        $response->assertJsonStructure([
            'success',
            'data' => ['title', 'caption', 'hashtags'],
        ]);
    }

    public function test_ai_copy_cleans_thinking_tokens_and_extracts_json(): void
    {
        $aiService = app(\App\Services\AIProviderService::class);
        $rawWithThink = '<think>
Thinking Process:
1. Deconstruct the Request:
- Goal: Create a social media post for Diwali sale.
- Tone: Casual.
</think>
{
  "title": "Sparkle & Save this Diwali",
  "caption": "Get ready to light up your celebrations! 🪔✨ Enjoy up to 50% off.",
  "hashtags": ["#DiwaliSale", "#FestiveOffers"],
  "suggested_media_idea": "Sparkler flatlay with festive products"
}';

        $cleaned = $aiService->cleanCompletionText($rawWithThink);
        $this->assertStringNotContainsString('<think>', $cleaned);
        $this->assertStringNotContainsString('</think>', $cleaned);
        $this->assertStringNotContainsString('Thinking Process:', $cleaned);
        $this->assertStringContainsString('Sparkle & Save this Diwali', $cleaned);

        $parsed = json_decode($cleaned, true);
        $this->assertIsArray($parsed);
        $this->assertEquals('Sparkle & Save this Diwali', $parsed['title']);
    }

    public function test_ai_copy_cleans_reasoning_draft_when_unclosed_or_truncated(): void
    {
        $aiService = app(\App\Services\AIProviderService::class);
        $rawTruncatedThought = '<think>
Thinking Process:
1. Deconstruct the Request:
   * Goal: Diwali sale
2. Drafting Content (Mental or rough text draft):
   * Title: Needs to be catchy.
   * Selection: "Sparkle & Save this Diwali"
   * Drafting with emojis:
     ✨ The wait is over! Our Diwali Sale is officially LIVE! 🪔✨

     Ready to upgrade your festive game?

     🛍️ Shop the link in bio before deals vanish!
   * Review Tone: casual
   * Hashtags: Need 5 relevant tags.';

        $cleaned = $aiService->cleanCompletionText($rawTruncatedThought);
        $this->assertStringNotContainsString('<think>', $cleaned);
        $this->assertStringNotContainsString('Thinking Process:', $cleaned);
        $this->assertStringContainsString('The wait is over!', $cleaned);
    }

    public function test_ai_copy_parses_json_with_newlines_and_spaces_cleanly(): void
    {
        $aiService = app(\App\Services\AIProviderService::class);
        $userExactOutput = '{

     "title": "Glow Brighter This Diwali 2026",

     "caption": "Ready to glow up for the festive season? ✨\n\nOur Diwali Sale 2026 is officially here, and we’re keeping it simple: 50% off ALL skincare products. 🧴💖\n\nFrom your favorite serums to hydrating moisturizers, now’s the perfect time to restock and treat your skin to some serious love. 💆♀️✨\n\nTag a friend who needs a glow upgrade, then grab your favorites before they’re gone! 🛒🔥\n\nShop the sale via the link in our bio / below. Happy Diwali! 🪔💫",

     "hashtags": ["#DiwaliSale2026", "#SkincareDeals", "#GlowUpSeason", "#FestivalOfLights", "#SkincareLovers"],

     "suggested_media_idea": "A bright, festive flatlay featuring your best-selling skincare bottles surrounded by marigold petals, tiny diyas, and gold foil accents against a clean pastel background."

   }';

        $method = new \ReflectionMethod($aiService, 'parseSocialPostJson');
        $method->setAccessible(true);
        $parsed = $method->invoke($aiService, $userExactOutput);

        $this->assertIsArray($parsed);
        $this->assertEquals('Glow Brighter This Diwali 2026', $parsed['title']);
        $this->assertStringContainsString('Ready to glow up for the festive season?', $parsed['caption']);
        $this->assertCount(5, $parsed['hashtags']);
        $this->assertEquals('#DiwaliSale2026', $parsed['hashtags'][0]);
    }
}
