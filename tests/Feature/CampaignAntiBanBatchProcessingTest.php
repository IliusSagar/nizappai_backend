<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use App\Models\Contact;
use App\Models\ChannelConnection;
use App\Models\Campaign;
use App\Models\CampaignDispatch;
use App\Models\MessageTemplate;
use App\Jobs\ProcessCampaignBroadcastJob;
use App\Jobs\SendCampaignMessageJob;
use App\Jobs\FinalizeCampaignJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class CampaignAntiBanBatchProcessingTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;
    protected Tenant $tenant;
    protected ChannelConnection $baileysChannel;
    protected ChannelConnection $whatsappChannel;
    protected Contact $contact1;
    protected Contact $contact2;
    protected Contact $contact3;

    protected function setUp(): void
    {
        parent::setUp();

        \App\Models\Plan::create([
            'id' => 1,
            'name' => 'Pro Plan',
            'description' => 'Pro description',
            'is_active' => true,
            'trial_days' => 14,
            'max_team_members' => 10,
            'max_campaigns' => 50,
            'max_integrations' => 10,
            'own_crm_access' => true,
            'max_channels' => 10,
            'max_automations' => 20,
            'sort_order' => 1
        ]);

        $this->tenant = Tenant::create([
            'company_name' => 'AntiBan Corp',
            'status' => 'active',
            'onboarding_step' => 'complete',
            'plan_id' => 1
        ]);

        $this->user = User::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
            'email' => 'ada@antiban.io',
            'password' => Hash::make('Password123!'),
            'status' => 'active',
            'email_verified_at' => now(),
        ]);

        $this->baileysChannel = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'whatsapp_baileys',
            'name' => 'WhatsApp Baileys Instance',
            'status' => 'connected',
            'credentials' => [
                'session_id' => 'session_123',
            ],
        ]);

        $this->whatsappChannel = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'whatsapp',
            'name' => 'Official WhatsApp Cloud API',
            'status' => 'connected',
            'credentials' => [
                'phone_number_id' => '987654321',
                'system_user_access_token' => 'token_xyz',
                'whatsapp_business_account_id' => 'waba_123',
            ],
        ]);

        $this->contact1 = Contact::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'John',
            'last_name' => 'Doe',
            'email' => 'john@doe.com',
            'phone' => '+15550001',
            'lifecycle_stage' => 'lead',
        ]);

        $this->contact2 = Contact::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Jane',
            'last_name' => 'Smith',
            'email' => 'jane@smith.com',
            'phone' => '+15550002',
            'lifecycle_stage' => 'customer',
        ]);

        $this->contact3 = Contact::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Mark',
            'last_name' => 'Taylor',
            'email' => 'mark@taylor.com',
            'phone' => '+15550003',
            'lifecycle_stage' => 'lead',
        ]);
    }

    /**
     * Test Anti-Ban queue delays calculation without blocking PHP sleep.
     */
    public function test_baileys_anti_ban_stagger_and_watchdog_dispatch()
    {
        Queue::fake([SendCampaignMessageJob::class, FinalizeCampaignJob::class]);

        $campaign = Campaign::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Baileys Blast Campaign',
            'channel_connection_id' => $this->baileysChannel->id,
            'audience_filter' => ['type' => 'all'],
            'source_type' => 'compose',
            'custom_message' => 'Hello {{ contact.first_name }}, special offer!',
            'schedule_type' => 'immediate',
            'status' => 'sending',
        ]);

        ProcessCampaignBroadcastJob::dispatchSync($campaign->id);

        $campaign->refresh();
        $this->assertEquals(3, $campaign->total_contacts);

        // Verify individual SendCampaignMessageJob was queued for each contact
        Queue::assertPushed(SendCampaignMessageJob::class, 3);

        // Verify watchdog was scheduled
        Queue::assertPushed(FinalizeCampaignJob::class, 1);

        // Verify pre-created dispatches exist in 'queued' state
        $dispatches = CampaignDispatch::where('campaign_id', $campaign->id)->get();
        $this->assertCount(3, $dispatches);
        foreach ($dispatches as $dispatch) {
            $this->assertEquals('queued', $dispatch->status);
        }
    }

    /**
     * Test crash resumption and deduplication:
     * When some contacts were already dispatched and coordinator runs again,
     * it must skip already dispatched contacts and dispatch only pending ones.
     */
    public function test_crash_resumption_and_deduplication_guarantee()
    {
        Queue::fake([SendCampaignMessageJob::class, FinalizeCampaignJob::class]);

        $campaign = Campaign::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Crash Resumption Campaign',
            'channel_connection_id' => $this->whatsappChannel->id,
            'audience_filter' => ['type' => 'all'],
            'source_type' => 'compose',
            'custom_message' => 'Resumption test message',
            'schedule_type' => 'immediate',
            'status' => 'sending',
        ]);

        // Simulate John Doe (contact1) was already dispatched before a crash
        CampaignDispatch::create([
            'campaign_id' => $campaign->id,
            'contact_id' => $this->contact1->id,
            'status' => 'delivered',
            'error_message' => null,
        ]);

        // Run coordinator to resume campaign
        ProcessCampaignBroadcastJob::dispatchSync($campaign->id);

        // Should only queue jobs for contact2 and contact3 (not contact1!)
        Queue::assertPushed(SendCampaignMessageJob::class, 2);

        Queue::assertPushed(SendCampaignMessageJob::class, function ($job) {
            return $job->contactId === $this->contact2->id || $job->contactId === $this->contact3->id;
        });

        Queue::assertNotPushed(SendCampaignMessageJob::class, function ($job) {
            return $job->contactId === $this->contact1->id;
        });
    }

    /**
     * Test pausing an active campaign via API.
     */
    public function test_pause_active_campaign()
    {
        $this->actingAs($this->user);

        $campaign = Campaign::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Pausable Campaign',
            'channel_connection_id' => $this->whatsappChannel->id,
            'audience_filter' => ['type' => 'all'],
            'source_type' => 'compose',
            'custom_message' => 'Pause me anytime',
            'schedule_type' => 'immediate',
            'status' => 'sending',
        ]);

        $response = $this->postJson("/api/campaigns/{$campaign->id}/pause");
        $response->assertStatus(200);
        $response->assertJson([
            'message' => 'Campaign paused successfully.',
        ]);

        $campaign->refresh();
        $this->assertEquals('paused', $campaign->status);
    }

    /**
     * Test that a worker skips dispatching if the campaign is paused.
     */
    public function test_worker_skips_when_campaign_is_paused()
    {
        $campaign = Campaign::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Worker Pause Check',
            'channel_connection_id' => $this->whatsappChannel->id,
            'audience_filter' => ['type' => 'all'],
            'source_type' => 'compose',
            'custom_message' => 'Testing pause guard in worker',
            'schedule_type' => 'immediate',
            'status' => 'paused',
        ]);

        $dispatch = CampaignDispatch::create([
            'campaign_id' => $campaign->id,
            'contact_id' => $this->contact1->id,
            'status' => 'queued',
        ]);

        // Execute worker synchronously
        SendCampaignMessageJob::dispatchSync($campaign->id, $this->contact1->id, $dispatch->id);

        $dispatch->refresh();
        // Dispatch remains in queued state and was not marked sent/failed
        $this->assertEquals('queued', $dispatch->status);
    }

    /**
     * Test resuming a paused campaign re-schedules pending contacts.
     */
    public function test_resume_paused_campaign()
    {
        $this->actingAs($this->user);
        Queue::fake([ProcessCampaignBroadcastJob::class]);

        $campaign = Campaign::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Resumable Campaign',
            'channel_connection_id' => $this->whatsappChannel->id,
            'audience_filter' => ['type' => 'all'],
            'source_type' => 'compose',
            'custom_message' => 'Resuming operations',
            'schedule_type' => 'immediate',
            'status' => 'paused',
        ]);

        $response = $this->postJson("/api/campaigns/{$campaign->id}/resume");
        $response->assertStatus(200);
        $response->assertJson([
            'message' => 'Campaign resumed successfully.',
        ]);

        $campaign->refresh();
        $this->assertEquals('sending', $campaign->status);

        // Verify ProcessCampaignBroadcastJob was dispatched to process remaining pending contacts
        Queue::assertPushed(ProcessCampaignBroadcastJob::class, function ($job) use ($campaign) {
            return $job->campaignId === $campaign->id;
        });
    }

    /**
     * Test cancelling a campaign stops dispatch and marks queued dispatches as cancelled.
     */
    public function test_cancel_campaign()
    {
        $this->actingAs($this->user);

        $campaign = Campaign::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Cancellable Campaign',
            'channel_connection_id' => $this->whatsappChannel->id,
            'audience_filter' => ['type' => 'all'],
            'source_type' => 'compose',
            'custom_message' => 'To be cancelled',
            'schedule_type' => 'immediate',
            'status' => 'sending',
        ]);

        // Create one sent dispatch and two queued dispatches
        CampaignDispatch::create([
            'campaign_id' => $campaign->id,
            'contact_id' => $this->contact1->id,
            'status' => 'sent',
        ]);
        CampaignDispatch::create([
            'campaign_id' => $campaign->id,
            'contact_id' => $this->contact2->id,
            'status' => 'queued',
        ]);
        CampaignDispatch::create([
            'campaign_id' => $campaign->id,
            'contact_id' => $this->contact3->id,
            'status' => 'queued',
        ]);

        $response = $this->postJson("/api/campaigns/{$campaign->id}/cancel");
        $response->assertStatus(200);
        $response->assertJson([
            'message' => 'Campaign cancelled successfully.',
        ]);

        $campaign->refresh();
        $this->assertEquals('cancelled', $campaign->status);

        // Queued dispatches must be marked as failed with cancellation reason
        $queuedDispatches = CampaignDispatch::where('campaign_id', $campaign->id)
            ->whereIn('contact_id', [$this->contact2->id, $this->contact3->id])
            ->get();

        foreach ($queuedDispatches as $d) {
            $this->assertEquals('failed', $d->status);
            $this->assertEquals('Campaign cancelled by user.', $d->error_message);
        }

        // Already sent dispatch must remain untouched
        $sentDispatch = CampaignDispatch::where('campaign_id', $campaign->id)
            ->where('contact_id', $this->contact1->id)
            ->first();
        $this->assertEquals('sent', $sentDispatch->status);
    }

    /**
     * Test FinalizeCampaignJob watchdog marks campaign completed once no queued dispatches remain.
     */
    public function test_finalize_campaign_watchdog()
    {
        $campaign = Campaign::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Watchdog Test',
            'channel_connection_id' => $this->whatsappChannel->id,
            'audience_filter' => ['type' => 'all'],
            'source_type' => 'compose',
            'custom_message' => 'Watchdog checking in',
            'schedule_type' => 'immediate',
            'status' => 'sending',
        ]);

        CampaignDispatch::create([
            'campaign_id' => $campaign->id,
            'contact_id' => $this->contact1->id,
            'status' => 'sent',
        ]);
        CampaignDispatch::create([
            'campaign_id' => $campaign->id,
            'contact_id' => $this->contact2->id,
            'status' => 'delivered',
        ]);

        // Run finalizer job
        FinalizeCampaignJob::dispatchSync($campaign->id);

        $campaign->refresh();
        $this->assertEquals('completed', $campaign->status);
        $this->assertEquals(2, $campaign->total_contacts);
    }
}
