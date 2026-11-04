<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\FlowTemplate;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminFlowTemplateTest extends TestCase
{
    use RefreshDatabase;

    protected Admin $admin;
    protected Tenant $tenant;
    protected User $tenantUser;
    protected Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        // Create Admin Role
        $role = \App\Models\AdminRole::firstOrCreate(
            ['name' => 'Super Admin'],
            ['permissions' => ['*']]
        );

        // Create Super Admin
        $this->admin = Admin::firstOrCreate(
            ['email' => 'admin_flow_test@whatsomni.com'],
            [
                'role_id' => $role->id,
                'first_name' => 'Super',
                'last_name' => 'Admin',
                'password' => bcrypt('password123'),
                'status' => 'active',
            ]
        );

        // Create Tenant & User
        $this->plan = Plan::create([
            'id' => 1,
            'name' => 'Enterprise Plan',
            'description' => 'Enterprise',
            'is_active' => true,
            'trial_days' => 14,
            'max_team_members' => 5,
            'max_campaigns' => 5,
            'max_integrations' => 5,
            'own_crm_access' => true,
            'has_flow_templates' => true,
            'max_channels' => 5,
            'max_automations' => 5,
            'price_monthly' => 99,
            'price_yearly' => 990,
        ]);

        $this->tenant = Tenant::create([
            'company_name' => 'Acme Corp',
            'plan_id' => 1,
            'status' => 'active',
            'onboarding_step' => 'complete'
        ]);

        $this->tenantUser = User::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'John',
            'last_name' => 'Doe',
            'email' => 'john@acme.com',
            'password' => bcrypt('password123'),
            'status' => 'active',
            'email_verified_at' => now(),
        ]);
    }

    public function test_superadmin_can_create_flow_template(): void
    {
        $payload = [
            'name' => 'VIP Onboarding Concierge',
            'category' => 'Customer Success',
            'description' => 'Automatically welcomes high-value accounts and initiates onboarding sequences.',
            'trigger_type' => 'contact_created',
            'trigger_keywords' => ['vip', 'onboard'],
            'is_published' => true,
            'sort_order' => 10,
            'definition' => [
                'nodes' => [
                    [
                        'id' => 'node_1',
                        'type' => 'inbound_message',
                        'position' => ['x' => 100, 'y' => 100],
                        'data' => ['title' => 'Trigger']
                    ],
                    [
                        'id' => 'node_2',
                        'type' => 'send_message',
                        'position' => ['x' => 100, 'y' => 250],
                        'data' => ['title' => 'Welcome message', 'body' => 'Welcome aboard!']
                    ]
                ],
                'edges' => [
                    ['id' => 'e1', 'source' => 'node_1', 'target' => 'node_2']
                ]
            ]
        ];

        $response = $this->actingAs($this->admin, 'admin')
            ->postJson('/api/admin/flow-templates', $payload);

        $response->assertStatus(201);
        $response->assertJsonPath('template.name', 'VIP Onboarding Concierge');
        $response->assertJsonPath('template.slug', 'vip-onboarding-concierge');
        $response->assertJsonPath('template.nodes_count', 2);

        $this->assertDatabaseHas('flow_templates', [
            'name' => 'VIP Onboarding Concierge',
            'slug' => 'vip-onboarding-concierge',
            'is_published' => true,
            'nodes_count' => 2,
        ]);
    }

    public function test_superadmin_can_list_search_and_filter_templates(): void
    {
        FlowTemplate::create([
            'slug' => 'sales-lead-flow',
            'name' => 'Sales Lead Qualification',
            'category' => 'Sales & Growth',
            'description' => 'Triage leads based on budget',
            'trigger_type' => 'inbound_message',
            'trigger_keywords' => ['quote', 'sales'],
            'definition' => ['nodes' => [['id' => '1'], ['id' => '2']], 'edges' => []],
            'nodes_count' => 2,
            'is_published' => true,
            'sort_order' => 1,
        ]);

        FlowTemplate::create([
            'slug' => 'support-ticket-flow',
            'name' => 'Support Desk Triage',
            'category' => 'Customer Support',
            'description' => 'Direct complaints to agent queue',
            'trigger_type' => 'inbound_message',
            'trigger_keywords' => ['help', 'broken'],
            'definition' => ['nodes' => [['id' => '1']], 'edges' => []],
            'nodes_count' => 1,
            'is_published' => false,
            'sort_order' => 2,
        ]);

        // 1. Fetch All
        $resAll = $this->actingAs($this->admin, 'admin')
            ->getJson('/api/admin/flow-templates');
        $resAll->assertStatus(200);
        $this->assertCount(2, $resAll->json());

        // 2. Search by Keyword/Name
        $resSearch = $this->actingAs($this->admin, 'admin')
            ->getJson('/api/admin/flow-templates?search=Sales');
        $resSearch->assertStatus(200);
        $this->assertCount(1, $resSearch->json());
        $this->assertEquals('sales-lead-flow', $resSearch->json('0.slug'));

        // 3. Filter by Category
        $resCat = $this->actingAs($this->admin, 'admin')
            ->getJson('/api/admin/flow-templates?category=Customer Support');
        $resCat->assertStatus(200);
        $this->assertCount(1, $resCat->json());
        $this->assertEquals('support-ticket-flow', $resCat->json('0.slug'));

        // 4. Filter by Status (published vs draft)
        $resPub = $this->actingAs($this->admin, 'admin')
            ->getJson('/api/admin/flow-templates?status=published');
        $resPub->assertStatus(200);
        $this->assertCount(1, $resPub->json());

        $resDraft = $this->actingAs($this->admin, 'admin')
            ->getJson('/api/admin/flow-templates?status=draft');
        $resDraft->assertStatus(200);
        $this->assertCount(1, $resDraft->json());
    }

    public function test_superadmin_can_show_single_template_by_id_and_slug(): void
    {
        $template = FlowTemplate::create([
            'slug' => 'cart-recovery-flow',
            'name' => 'Cart Recovery Assistant',
            'category' => 'E-Commerce',
            'description' => 'Recover abandoned checkouts',
            'trigger_type' => 'ecommerceCheckoutAbandoned',
            'definition' => ['nodes' => [['id' => '1']], 'edges' => []],
            'nodes_count' => 1,
            'is_published' => true,
        ]);

        // By ID
        $resById = $this->actingAs($this->admin, 'admin')
            ->getJson("/api/admin/flow-templates/{$template->id}");
        $resById->assertStatus(200)
            ->assertJsonPath('slug', 'cart-recovery-flow');

        // By Slug
        $resBySlug = $this->actingAs($this->admin, 'admin')
            ->getJson('/api/admin/flow-templates/cart-recovery-flow');
        $resBySlug->assertStatus(200)
            ->assertJsonPath('name', 'Cart Recovery Assistant');
    }

    public function test_superadmin_can_update_and_toggle_publish_status(): void
    {
        $template = FlowTemplate::create([
            'slug' => 'lead-capture',
            'name' => 'Lead Capture Flow',
            'category' => 'Sales & Growth',
            'description' => 'Test description',
            'trigger_type' => 'inbound_message',
            'definition' => ['nodes' => [['id' => '1']], 'edges' => []],
            'nodes_count' => 1,
            'is_published' => true,
        ]);

        // Update details
        $updateRes = $this->actingAs($this->admin, 'admin')
            ->putJson("/api/admin/flow-templates/{$template->id}", [
                'name' => 'Updated Lead Capture Flow',
                'category' => 'Marketing',
                'trigger_type' => 'inbound_message',
                'definition' => [
                    'nodes' => [['id' => '1'], ['id' => '2'], ['id' => '3']],
                    'edges' => []
                ]
            ]);

        $updateRes->assertStatus(200);
        $this->assertDatabaseHas('flow_templates', [
            'id' => $template->id,
            'name' => 'Updated Lead Capture Flow',
            'category' => 'Marketing',
            'nodes_count' => 3,
        ]);

        // Toggle publish to draft
        $toggleRes = $this->actingAs($this->admin, 'admin')
            ->postJson("/api/admin/flow-templates/{$template->id}/toggle-publish");

        $toggleRes->assertStatus(200);
        $this->assertFalse($toggleRes->json('is_published'));
        $this->assertDatabaseHas('flow_templates', [
            'id' => $template->id,
            'is_published' => false,
        ]);

        // Tenant does NOT see unpublished draft template
        $tenantTemplatesRes = $this->actingAs($this->tenantUser, 'sanctum')
            ->getJson('/api/flows/templates');
        $tenantTemplatesRes->assertStatus(200);
        $this->assertFalse(collect($tenantTemplatesRes->json())->contains('slug', 'lead-capture'));

        // Superadmin publishes it again
        $this->actingAs($this->admin, 'admin')
            ->postJson("/api/admin/flow-templates/{$template->id}/toggle-publish");

        // Tenant now sees published template
        $tenantTemplatesRes2 = $this->actingAs($this->tenantUser, 'sanctum')
            ->getJson('/api/flows/templates');
        $tenantTemplatesRes2->assertStatus(200);
        $this->assertTrue(collect($tenantTemplatesRes2->json())->contains('slug', 'lead-capture'));
    }

    public function test_superadmin_can_delete_flow_template(): void
    {
        $template = FlowTemplate::create([
            'slug' => 'to-be-deleted',
            'name' => 'Temporary Flow Template',
            'category' => 'General',
            'trigger_type' => 'inbound_message',
            'definition' => ['nodes' => [], 'edges' => []],
            'nodes_count' => 0,
            'is_published' => true,
        ]);

        $delRes = $this->actingAs($this->admin, 'admin')
            ->deleteJson("/api/admin/flow-templates/{$template->id}");

        $delRes->assertStatus(200)
            ->assertJsonPath('message', 'Flow template deleted successfully.');

        $this->assertSoftDeleted('flow_templates', [
            'id' => $template->id,
        ]);
    }

    public function test_tenant_can_instantiate_custom_dynamic_template(): void
    {
        $template = FlowTemplate::create([
            'slug' => 'black-friday-flash-sale',
            'name' => 'Black Friday Flash Sale',
            'category' => 'Marketing',
            'description' => 'Flash promo voucher broadcast and checkout tracker.',
            'trigger_type' => 'inbound_message',
            'trigger_keywords' => ['blackfriday', 'sale'],
            'definition' => [
                'nodes' => [
                    [
                        'id' => 'trig_1',
                        'type' => 'inbound_message',
                        'position' => ['x' => 200, 'y' => 50],
                        'data' => ['title' => 'Keyword Trigger', 'keyword' => 'blackfriday']
                    ],
                    [
                        'id' => 'msg_1',
                        'type' => 'send_message',
                        'position' => ['x' => 200, 'y' => 200],
                        'data' => ['title' => 'Promo code', 'body' => 'Use code BF50 for 50% discount!']
                    ]
                ],
                'edges' => [
                    ['id' => 'e1', 'source' => 'trig_1', 'target' => 'msg_1']
                ]
            ],
            'nodes_count' => 2,
            'is_published' => true,
        ]);

        $instantiateRes = $this->actingAs($this->tenantUser, 'sanctum')
            ->postJson('/api/flows/from-template', [
                'template_id' => $template->slug,
                'name' => 'My Store Flash Sale Campaign',
            ]);

        $instantiateRes->assertStatus(201);
        $instantiateRes->assertJsonPath('name', 'My Store Flash Sale Campaign');
        $instantiateRes->assertJsonPath('trigger_type', 'inbound_message');

        $this->assertDatabaseHas('flows', [
            'tenant_id' => $this->tenant->id,
            'name' => 'My Store Flash Sale Campaign',
        ]);
    }

    public function test_tenant_plan_without_flow_templates_is_blocked(): void
    {
        $this->plan->update(['has_flow_templates' => false]);

        $template = FlowTemplate::create([
            'slug' => 'gated-template',
            'name' => 'Gated Template',
            'category' => 'Marketing',
            'trigger_type' => 'inbound_message',
            'definition' => ['nodes' => [], 'edges' => []],
            'nodes_count' => 0,
            'is_published' => true,
        ]);

        // 1. Browsing templates returns 403
        $getRes = $this->actingAs($this->tenantUser, 'sanctum')
            ->getJson('/api/flows/templates');
        $getRes->assertStatus(403)
            ->assertJsonPath('error_code', 'TEMPLATES_NOT_INCLUDED_IN_PLAN');

        // 2. Instantiating template returns 403
        $instantiateRes = $this->actingAs($this->tenantUser, 'sanctum')
            ->postJson('/api/flows/from-template', [
                'template_id' => $template->slug,
                'name' => 'Attempt Gated Flow',
            ]);
        $instantiateRes->assertStatus(403);
    }
}
